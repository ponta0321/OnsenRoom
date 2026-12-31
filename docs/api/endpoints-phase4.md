# エンドポイント詳細 Phase 4 (#64-84)

本ファイルは [README.md](README.md) の Phase 5 で統合予定の作業用素材です (エンドポイント #64〜#84 の詳細仕様、最終バッチ)。

対象:
- セーフティ一時停止 (safety-pause): #64-66 (3本)
- ボードスロット (board-slots): #67-71 (5本)
- ルーム設定 (room-config): #72-73 (2本)
- GM 専用 KV (gm_store) + settings: #74-80 (7本)
- キャラ一覧 / ボード / イベント: #81-84 (4本)

共通仕様 (書込認証、冪等キー、一時停止、レート制限、共通エラー) は [endpoints-phase2.md](endpoints-phase2.md) の冒頭を参照。

---

## セーフティ一時停止 (#64-66) 共通仕様

TRPG Xカードの概念を移植した安全弁。**誰でも匿名で・理由なく・即座にセッションを一時停止** できる。

- **データ**: `gm_store.sqlite.kv["safety_pause:state"]` に JSON
- **連動**: 発動時 `meta.sqlite.rooms.ai_gm_paused=1` に set、全書込 API が `423 gm_paused` を返す
- **匿名性**: `requested_by` は gm_store 内部に hint として保持するが、API レスポンスには含めない。発動者本人の UI では `am_i_requester=true` を個別に返す
- **ホワイトリスト**: 本エンドポイント群は一時停止中も常に許可 (停止中にアクセス不能ではデッドロックするため)

---

## #64 GET /rooms/{room_id}/safety-pause

現在のセーフティ状態を取得する (匿名化済)。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### リクエスト
- クエリ / ボディ: なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `active` | `bool` | 発動中か |
| `requested_at` | `?ISO8601` | 発動時刻 (解除中は null) |
| `released_at` | `?ISO8601` | 直近解除時刻 |
| `request_count` | `int` | 累計発動回数 |
| `am_i_requester` | `bool` | **常に false** (Bearer 経路では匿名性維持のため個人判定を返さない) |
| `version` | `int` | gm_store version |

### 副作用
- なし

---

## #65 POST /rooms/{room_id}/safety-pause

セーフティを発動する (匿名、冪等)。

### 認証
- Bearer `write` or `pl_proxy` + ルーム一致

### リクエスト
- ボディ: なし (冪等操作)

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `state` | `object` | 発動後の状態 (#64 と同スキーマ、`active=true`) |
| `is_newly_activated` | `bool` | この呼出で初発動されたか (既に active なら false、冪等応答) |
| `seq` | `?int` | events seq (初発動時のみ) |

### 副作用 (初発動時のみ)
- `gm_store.sqlite.kv["safety_pause:state"]` UPSERT (`request_count++`、`requested_by_hint` 記録)
- `meta.sqlite.rooms.ai_gm_paused = 1` に連動 set
- `events.sqlite` に `safety_pause_requested` INSERT (payload: `{requested_at, actor_mode}` — `requested_by` は含めない)

### 発火イベント
- `safety_pause_requested`

### 影響範囲
発動後は書込系 API のほとんどが `423 gm_paused` を返す。例外 (ホワイトリスト):
- GET 系すべて
- `POST /gm-status` (状態報告)
- `GET`/`POST`/`DELETE /safety-pause` (本エンドポイント群)

---

## #66 DELETE /rooms/{room_id}/safety-pause

セーフティを解除する (冪等)。

### 認証
- Bearer `write` or `pl_proxy` + ルーム一致
- **解除権限**:
  - AI GM Bearer (`pl_proxy` を含まない) — 常に可
  - `pl_proxy` で発動者本人 (`actor_pid == requested_by_hint`) — 可
  - ホスト — 本 Bearer 経路からは判定困難、実用上は AI GM か発動者本人のみ
- 権限なしの `pl_proxy` → `403 forbidden_release`

### リクエスト
- ボディ: なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `state` | `object` | 解除後の状態 (`active=false`) |
| `is_newly_released` | `bool` | この呼出で初解除されたか (既に非 active なら false、冪等) |
| `seq` | `?int` | events seq (初解除時のみ) |

### 主なエラー
- `403 forbidden_release`: 発動者本人・ホスト・AI GM のいずれでもない

### 副作用 (初解除時のみ)
- `gm_store` 更新 (`active=false`、`released_at` スタンプ、`requested_by_hint` を忘却)
- `meta.sqlite.rooms.ai_gm_paused = 0` に戻す → 書込 API 再開
- `events.sqlite` に `safety_pause_released` INSERT (payload: `{released_at, released_by_role, actor_mode}`)
  - `released_by_role`: `"ai_gm"` / `"host"` / `"requester"`

### 発火イベント
- `safety_pause_released`

---

## ボードスロット (#67-71) 共通仕様

既存の `/bs` `/bl` スラッシュコマンド (localStorage) をサーバスロット化。ラベル付き複数スロット保持可能。

### 保存対象フィールド
`data.xml.head` の以下 8 フィールド:
- `map_data`, `game_mapping`, `game_mapchip`, `game_backimage`, `game_boardwidth`, `game_boardheight`, `game_grid`, `game_syncboardsize`

### データ
- `gm_store.sqlite.kv["board_slot:<slot_id>"]` に JSON
- `slot_id`: `slot_default` (無名の既存 /bs /bl 互換) or `slot_<8hex>` (ラベル付き)

### パスパラメータ共通

| 名前 | 型 | 制約 |
|---|---|---|
| `slot_id` | `string` | `^slot_(default\|[a-f0-9]+)$` |

---

## #67 POST /rooms/{room_id}/board-slots

現在のボード状態 (data.xml の 8 フィールド) を新規スロットに保存する。

### 認証
- Bearer `write` or `pl_proxy` + ルーム一致

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `label` | `?string` | 任意 | `null` → `slot_default` | ラベル (50 文字以内)。省略時は `slot_default` に上書き (既存 /bs 互換) |

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `slot_id` | `string` | 割り当てられた ID (`slot_default` or `slot_<8hex>`) |
| `label` | `?string` | 入力そのまま |
| `saved_by` | `string` | actor |
| `saved_at` | `ISO8601` | 保存時刻 |
| `seq` | `?int` | events seq |

### 副作用
- `gm_store.sqlite.kv["board_slot:<slot_id>"]` に INSERT (または UPSERT = slot_default のとき上書き)
- 保存内容: 上記 8 フィールド + `slot_id`, `label`, `saved_by`, `saved_at`
- `events.sqlite` に `board_slot_saved` INSERT

### 発火イベント
- `board_slot_saved`

---

## #68 GET /rooms/{room_id}/board-slots

スロット一覧を取得する (メタ情報のみ、本体データは含まない)。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `slots` | `array<object>` | スロット配列 |
| `slots[].slot_id` | `string` | スロット ID |
| `slots[].label` | `?string` | ラベル |
| `slots[].saved_by` | `?string` | 保存者 actor |
| `slots[].saved_at` | `?ISO8601` | 保存時刻 |
| `slots[].map_data_size` | `int` | map_data の文字数 |
| `slots[].has_background` | `bool` | 背景画像設定ありか |
| `slots[].has_mapchip` | `bool` | マップチップ設定ありか |
| `slots[].board_width` | `int` | `game_boardwidth` |
| `slots[].board_height` | `int` | `game_boardheight` |
| `total` | `int` | 件数 |

### ソート順
1. `slot_default` が最初
2. 次に `label` 昇順
3. 最後に `saved_at` 昇順

---

## #69 GET /rooms/{room_id}/board-slots/{slot_id}

スロット 1 件の詳細 (本体データ含む) を取得する。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `slot_id` | `string` | 入力そのまま |
| `label` | `?string` | ラベル |
| `saved_by` | `?string` | 保存者 actor |
| `saved_at` | `?ISO8601` | 保存時刻 |
| `map_data_size` | `int` | #68 と同じ |
| `has_background` / `has_mapchip` / `board_width` / `board_height` | 同上 | 同上 |
| `map_data` | `string` | コマ配置データ (保存時の値) |
| `game_mapping` | `string` | マッピングデータ |
| `game_mapchip` | `string` | マップチップ URL |
| `game_backimage` | `string` | 背景画像 URL |
| `game_boardwidth` | `string` | 幅 (文字列、既定 "17") |
| `game_boardheight` | `string` | 高さ (文字列、既定 "20") |
| `game_grid` | `string` | グリッドサイズ (文字列、既定 "32") |
| `game_syncboardsize` | `string` | サイズ同期フラグ |

### 主なエラー
- `400 validation_error`: `slot_id` 形式不正
- `404 not_found`: スロットなし

---

## #70 POST /rooms/{room_id}/board-slots/{slot_id}/restore

スロットで現ボードを一括復元する (破壊的操作、既存データ上書き)。

### 認証
- Bearer `write` or `pl_proxy` + ルーム一致

### リクエスト
- ボディ: なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `restored` | `bool` | 常に `true` |
| `slot_id` | `string` | 入力そのまま |
| `seq` | `?int` | events seq |

### 主なエラー
- `404 not_found`: スロットなし

### 副作用
- `data.xml.head` の 8 フィールド全てをスロット内容で上書き (既存データ全削除)
- `events.sqlite` に `board_slot_restored` INSERT

### 発火イベント
- `board_slot_restored`

### 注意
- 既存 `/bs` `/bl` との互換のため **2 段階確認なし**。クライアント UI 側で `confirm()` 実装推奨

---

## #71 DELETE /rooms/{room_id}/board-slots/{slot_id}

スロットを削除する。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `deleted` | `bool` | 常に `true` |
| `slot_id` | `string` | 入力そのまま |
| `seq` | `?int` | events seq |

### 主なエラー
- `404 not_found`: スロットなし

### 副作用
- `gm_store` レコード削除
- `events.sqlite` に `board_slot_deleted` INSERT

### 発火イベント
- `board_slot_deleted`

---

## #72 GET /rooms/{room_id}/room-config

ルーム共通設定 (ダイスボット・ボード寸法・背景・BGM・ルーム名) を取得する。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `dicebot` | `string` | `game_dicebot` (例 `"bac_Cthulhu7th"`) |
| `board_width` | `int` | `game_boardwidth` (既定 17) |
| `board_height` | `int` | `game_boardheight` (既定 20) |
| `grid` | `int` | `game_grid` (既定 32) |
| `background_url` | `?string` | `game_backimage` |
| `bgm_url` | `?string` | `game_music` |
| `bgm_state` | `string` | `game_music_state` (`"play"` / `"stop"` / `"pause"`, 既定 `"stop"`) |
| `room_name` | `string` | `name` |

---

## #73 PATCH /rooms/{room_id}/room-config

ルーム共通設定を部分更新する。

### 認証
- Bearer `write` or `pl_proxy` + ルーム一致

### リクエストボディ
全フィールド任意、少なくとも 1 つ指定:

| フィールド | 型 | 制約 | 説明 |
|---|---|---|---|
| `dicebot` | `string` | `^(g\d{2}\|bac_[A-Za-z0-9_.-]+)$` or 空 | ダイスボット |
| `board_width` | `int` | 5〜200 | 幅 |
| `board_height` | `int` | 5〜200 | 高さ |
| `grid` | `int` | 8〜128 | グリッド |
| `background_url` | `?string` | 500 文字以内 | 背景 URL |
| `bgm_url` | `?string` | 500 文字以内 | BGM URL |
| `bgm_state` | `enum<"play"\|"stop"\|"pause">` | - | BGM 状態 |
| `room_name` | `string` | 100 文字以内 | ルーム名 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `updates` | `object{field: {before: string, after: string}}` | 更新前後の XML タグ名キーの変更内容 |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: フィールド値不正、更新フィールドなし

### 副作用
- `data.xml.head` の該当タグ更新
- `events.sqlite` に `room_config_changed` INSERT (payload: `{updates, actor_mode}`)

### 発火イベント
- `room_config_changed`

---

## GM 専用 KV (#74-78) 共通仕様

AI GM が自由に使える構造化ストレージ。KV + タグ + 楽観ロック (version) 対応。

### キー形式
- `^[a-zA-Z0-9:_./\-]{1,256}$` (英数字 + `:_./-`)
- 慣例: `kind:subkey` 形式 (例 `"handout:ho_xxx"`, `"fact:npc_alice"`, `"setting:language"`)

### 値 (`value_json`)
- 任意の JSON (object/array/string/number/bool/null)
- サイズ上限: `AI_GM_KV_VALUE_MAX_BYTES` (既定 256KB)

### タグ
- 配列形式、各タグは `^[a-zA-Z0-9_\-]{1,32}$`
- 内部では CSV 形式で保存、タグ検索時は `,,` 区切りで前後囲みして完全一致

### 楽観ロック
- `expected_version` を指定すると、現在 version と一致しなければ `409 version_conflict`
- 一致なら `version++` して書込

### 認証
- 全エンドポイント: Bearer `gm_store` + ルーム一致
- GET 系: read レート制限 + 一時停止チェックなし (停止中も読取可)
- PUT/DELETE/POST batch: write レート制限 + 一時停止チェック

---

## #74 POST /rooms/{room_id}/gm_store/batch

複数キーの一括取得 + 一括書込 (アトミック、トランザクション)。セッション開始 / GM 交代の用途。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `get_prefix` | `?string` | 任意 | 一括取得用プレフィックス (`^[a-zA-Z0-9:_./\-]{1,256}$`)、最大 500 件 |
| `put_entries` | `?array<object>` | 任意 | 一括書込エントリ配列 |
| `put_entries[].key` | `string` | ○ | 書込キー |
| `put_entries[].value_json` | `any` | ○ | 書込値 (JSON) |
| `put_entries[].tags` | `array<string>` | 任意 | タグ配列 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `got` | `array<object>` | 取得エントリ (キー昇順) |
| `got[].key` / `got[].value_json` / `got[].tags` / `got[].version` / `got[].updated_at` | - | 各フィールド |
| `put_count` | `int` | 書き込んだ件数 |

### 主なエラー
- `400 validation_error`: get_prefix 形式不正 / put_entries アイテム不正 / value_json サイズ超過
- `413 payload_too_large`: value_json が 256KB 超

### 副作用
- `put_entries` 指定時は BEGIN IMMEDIATE / COMMIT トランザクション内で全件 UPSERT
- 失敗時はロールバック

---

## #75 GET /rooms/{room_id}/gm_store/{key}

単一キーの値を取得する。

### パスパラメータ

| 名前 | 型 | 制約 |
|---|---|---|
| `key` | `string` | `^[a-zA-Z0-9:_./\-]{1,256}$` |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `key` | `string` | 入力そのまま |
| `value_json` | `any` | デコード済み JSON |
| `tags` | `array<string>` | タグ配列 |
| `version` | `int` | 現 version (楽観ロック用 ETag) |
| `updated_at` | `ISO8601` | 最終更新時刻 |

### 主なエラー
- `400 validation_error`: key 形式不正
- `404 not_found`: キーなし

---

## #76 PUT /rooms/{room_id}/gm_store/{key}

値を書込む (新規 / 更新、楽観ロック対応)。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `value_json` | `any` | ○ | 書込値 (256KB 以内) |
| `tags` | `array<string>` | 任意 | タグ |
| `expected_version` | `?int` | 任意 | 楽観ロック (null なら無視) |

### レスポンス `200 OK` (既存更新) / `201 Created` (新規)

| フィールド | 型 | 説明 |
|---|---|---|
| `key` | `string` | 入力そのまま |
| `value_json` | `any` | 書込値 |
| `tags` | `array<string>` | タグ |
| `version` | `int` | 新 version |
| `updated_at` | `ISO8601` | 更新時刻 |

### 主なエラー
- `400 validation_error`: key 形式不正、value_json なし、tag 形式不正
- `409 version_conflict`: `expected_version` が現在値と不一致 (`detail.expected`, `detail.actual`)
- `413 payload_too_large`: value_json が 256KB 超
- `423 gm_paused`: 一時停止中

### 副作用
- `kv` テーブルに UPSERT (`version++`)
- Idempotency-Key 対応 (再送時は前回応答を返す)

---

## #77 DELETE /rooms/{room_id}/gm_store/{key}

キーを削除する (冪等、存在しなくても 204)。

### レスポンス
- `204 No Content`

### 副作用
- `kv` テーブル削除

---

## #78 GET /rooms/{room_id}/gm_store

キー検索 (prefix / tag / ページネーション)。

### クエリパラメータ

| 名前 | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `prefix` | `?string` | 任意 | - | キーのプレフィックス検索 (`^[a-zA-Z0-9:_./\-]{1,256}$`) |
| `tag` | `?string` | 任意 | - | タグ完全一致 (`^[a-zA-Z0-9_\-]{1,32}$`) |
| `limit` | `int` | 任意 | 100 | 1〜500 |
| `cursor` | `?string` | 任意 | - | ページネーション (前回の `next_cursor`) |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `entries` | `array<object>` | エントリ配列 (キー昇順) |
| `entries[]` | 同 #75 | 各エントリ |
| `next_cursor` | `?string` | 次ページのカーソル (件数が `limit+1` 件取得できた場合に設定、それ以外 null) |

### 主なエラー
- `400 validation_error`: prefix / tag 形式不正

---

## #79 GET /rooms/{room_id}/settings

`setting:*` 名前空間を展開して単一オブジェクトで返す (キーの `setting:` プレフィックスを除いた名前で露出)。

### 認証
- Bearer `gm_store` + ルーム一致

### レスポンス `200 OK`
任意の JSON オブジェクト。例:
```json
{"difficulty":"normal","info_policy":"open","language":"ja"}
```
- `setting:difficulty` → `difficulty`, `setting:info_policy` → `info_policy`, 等

### 副作用
- なし

---

## #80 PUT /rooms/{room_id}/settings?merge=

設定を全置換 or マージする。

### 認証
- Bearer `gm_store` + ルーム一致

### クエリパラメータ

| 名前 | 型 | デフォルト | 説明 |
|---|---|---|---|
| `merge` | `bool` | `false` | `true` or `"1"` or `"yes"` でマージ (指定キーのみ更新)、false で全置換 (既存 setting:* 全削除後 UPSERT) |

### リクエストボディ
任意の JSON オブジェクト。キーは `^[a-zA-Z0-9_\-]{1,200}$`。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `ok` | `bool` | 常に `true` |
| `merge` | `bool` | 適用された merge モード |

### 主なエラー
- `400 validation_error`: ボディが JSON オブジェクトでない、キー形式不正
- `413 payload_too_large`: いずれかの値が 256KB 超
- `423 gm_paused`: 一時停止中

### 副作用
- `merge=false`: `DELETE FROM kv WHERE key LIKE 'setting:%'` → 全 UPSERT (トランザクション内)
- `merge=true`: 指定キーのみ UPSERT
- `version++`

---

## #81 GET /rooms/{room_id}/characters

全キャラクターの軽量一覧を取得する (ルーム内全プレイヤーの `characterlist.php` を集約)。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `characters` | `array<object>` | キャラ配列 |
| `characters[].character_id` | `string` | キャラ ID |
| `characters[].owner_participant_id` | `string` | 所有 PID |
| `characters[].name` | `string` | キャラ名 |
| `characters[].image_url` | `?string` | 画像 URL |
| `characters[].counters` | `array<object>` | カウンター 4 本 (HP/MHP/MP/MMP、常にこの順) |
| `characters[].counters[].name` | `string` | 名前 |
| `characters[].counters[].value_numeric` | `?number` | 数値化値 (非数値 or 空なら null) |
| `characters[].counters[].value_raw` | `string` | 元値 |

### 副作用
- なし

### 注意
- カウンター一覧は組込み 4 種のみ。自由名カウンターは `GET /characters/{id}` で詳細と一緒に取得

---

## #82 GET /rooms/{room_id}/characters/{character_id}

キャラクター詳細を取得する (タグ・マクロ・自由テキスト・HP/MHP/MP/MMP 含む)。

### パスパラメータ

| 名前 | 型 | 制約 |
|---|---|---|
| `character_id` | `string` | `^[a-zA-Z0-9_-]+$` |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `character_id` | `string` | 入力そのまま |
| `owner_participant_id` | `string` | 所有 PID |
| `name` | `string` | キャラ名 |
| `image_url` | `?string` | 画像 URL |
| `counters` | `array<object>` | HP/MHP/MP/MMP 4 本 |
| `tags` | `object{tag_name: value}` | 従来互換 map (本体 `<tag>` CSV 由来、同名後勝ち) |
| `tags_detail` | `array<object>` | 全ヒット (同名異表記含む) |
| `tags_detail[].actual_name` / `.normalized` / `.value` / `.field` | - | #24 と同様 |
| `macros` | `array<object>` | マクロ配列 |
| `macros[].name` / `.command` | `string` / `string` | 名前とコマンド |
| `raw_detail.detail_a` / `.detail_b` / `.detail_c` | `string` | 詳細 A/B/C 生テキスト |
| `raw_detail.condition` | `string` | `<char_memo>` 状態メモ |

### 主なエラー
- `400 validation_error`: character_id 形式不正
- `404 not_found`: キャラなし
- `500 internal_error`: キャラ XML 読込失敗

---

## #83 GET /rooms/{room_id}/board

ボード状態 (寸法・背景・コマ一覧) を取得する。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `map_id` | `string` | 常に `"default"` (将来マルチマップ対応時に使用) |
| `map_image_url` | `?string` | `game_mapchip` |
| `board_width_px` | `int` | `game_boardwidth * game_grid` (既定 17*32=544) |
| `board_height_px` | `int` | `game_boardheight * game_grid` (既定 20*32=640) |
| `grid.px_per_cell` | `int` | `game_grid` (既定 32) |
| `grid.game_unit_per_cell` | `null` | Phase 3+ で設定可能に (現状 null) |
| `grid.game_unit_name` | `null` | 同上 |
| `tokens` | `array<object>` | コマ配列 |
| `tokens[].token_id` | `string` | ID |
| `tokens[].character_id` | `null` | map_data には未紐付 |
| `tokens[].display_name` | `string` | 表示名 |
| `tokens[].image_url` | `?string` | 画像 URL |
| `tokens[].confirmed_position` | `object{map_id,x,y}` | 位置 |
| `tokens[].proposed_position` | `null` | 仮置きモデル不採用、常に null |
| `tokens[].width_px` / `tokens[].height_px` | `int` | サイズ |
| `tokens[].rotation_deg` | `int` | 回転 |
| `tokens[].secret` | `bool` | 秘匿コマ (`chessmanOtB` / `chesscharOtB` プレフィックス) |
| `tokens[].visible` | `bool` | 常に `true` (可視判定済みのものだけ返している) |

### 秘匿コマの可視性
- `gm_store` スコープなしのトークンでは、秘匿コマは `tokens[]` から除外される (存在ごと秘匿)
- `gm_store` スコープあり、または AI GM Bearer: 秘匿コマも含めて返す

---

## #84 GET /rooms/{room_id}/events

イベント差分を取得する (seq ベース、ロングポーリング対応)。差分同期の主要エンドポイント。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### クエリパラメータ

| 名前 | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `since_seq` | `int` | 任意 | `0` | この seq より新しいイベントのみ返す |
| `types` | `?string` | 任意 | 全タイプ | CSV (例 `"chat_posted,dice_rolled"`)、各タイプは `^[a-z_]+$` |
| `limit` | `int` | 任意 | `AI_GM_EVENT_DEFAULT_LIMIT` (既定 100) | 1〜`AI_GM_EVENT_MAX_LIMIT` (既定 500) |
| `wait_seconds` | `int` | 任意 | `0` | ロングポーリング最大待機秒数 (0〜`AI_GM_EVENT_LONGPOLL_MAX_SECONDS`、既定 25) |

### ロングポーリング動作
- `wait_seconds=0`: 即座に現在差分を返す (空でも返却)
- `wait_seconds=1-25`: 1 秒ごとに新着をチェック、新着あり or タイムアウトで返す

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `events` | `array<object>` | イベント配列 (seq 昇順) |
| `events[].seq` | `int` | シーケンス番号 (単調増加、欠番あり) |
| `events[].type` | `string` | イベント型 |
| `events[].occurred_at` | `ISO8601` | 発生時刻 |
| `events[].actor` | `string` | 発生者 (`ai_gm:<token_id>` / `user:<pid>` / `"system"`) |
| `events[].payload` | `object` | タイプ別ペイロード (下記秘匿マスキング済) |
| `next_seq` | `int` | 次回 `since_seq` に渡す値 (返却した最後のイベントの seq、空なら入力値) |
| `has_more` | `bool` | 件数が `limit` に到達していれば `true` (さらに取れる可能性) |

### 秘匿マスキング (`gm_store` スコープなしのみ適用)
- `chat_posted`: `text` が `pd&xxx `, `sd&xxx `, `@a&b ` で始まる場合、プレフィックスのみ残して本文を落とす
- `dice_rolled`: `secret=true` なら `rands`, `total`, `success` を `null` に

### 主なイベント型

| type | 発生契機 | 主な payload |
|---|---|---|
| `chat_posted` | POST /messages | message_id, channel, author, visibility, text, actor_mode |
| `dice_rolled` | POST /dice | dice_id, message_id, command, system, rands, total, success, secret, raw_text, actor_mode |
| `counter_changed` | POST /counters | character_id, counter_name, value_before/after_*, reason, actor_mode |
| `character_tag_changed` | POST /tags | character_id, tag_name, op, records, actor_mode |
| `character_detail_changed` | PATCH /detail | character_id, field, op, summary, actor_mode |
| `character_image_uploaded` | POST /image | character_id, image_file, before_image, actor_mode |
| `stand_changed` | POST /stand | character_id, stand_pos, clear, image_file 等 |
| `board_background_changed` | POST /board/background | image_file, image_url, before_image, board_changed, actor_mode |
| `card_event` | POST /decks/{n}/actions | cardset_no, event, card_id, param, base_card, actor_mode |
| `sidecar_updated` | PUT /sidecar | image, sidecar, kind, bytes |
| `roll_requested` / `roll_answered` / `roll_request_canceled` | roll-requests 系 | req_id, target_*, label, answer_*, cancel_reason |
| `chapter_changed` / `chapter_cleared` | chapter 系 | chapter_id, title, summary |
| `declarations_reset` | reset-all | actor_mode |
| `initiative_round_changed` | initiative 変更時 | round, current, reason, prev_round, prev_current |
| `character_initiative_changed` | /initiative/set | char_id, value |
| `handout_created` / `_updated` / `_revealed` / `_deleted` | handouts 系 | handout_id, title, recipients, visibility |
| `token_placed` / `_moved` / `_updated` / `_removed` | tokens 系 | token_id, x, y, from/to, changed_fields |
| `safety_pause_requested` / `_released` | safety-pause 系 | requested_at, released_at, released_by_role |
| `room_config_changed` | PATCH /room-config | updates, actor_mode |
| `board_slot_saved` / `_restored` / `_deleted` | board-slots 系 | slot_id, label 等 |
| `gm_status_changed` | POST /gm-status | status, message, by_token_id |

### curl 例

```bash
# since_seq=0 から全件取得 (即時返却)
curl -H "Authorization: Bearer $TOKEN" \
  "https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/events?since_seq=0&limit=100"

# 新着を 10 秒まで待機 (ロングポーリング、チャットとダイスのみ)
curl -H "Authorization: Bearer $TOKEN" \
  "https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/events?since_seq=250&types=chat_posted,dice_rolled&wait_seconds=10"
```

---

## Phase 4 完了判定

- [x] #64-66 safety-pause (GET/POST/DELETE)
- [x] #67-71 board-slots (POST/GET/GET1/restore/DELETE)
- [x] #72-73 room-config (GET/PATCH)
- [x] #74 POST /gm_store/batch
- [x] #75 GET /gm_store/{key}
- [x] #76 PUT /gm_store/{key}
- [x] #77 DELETE /gm_store/{key}
- [x] #78 GET /gm_store (search)
- [x] #79 GET /settings
- [x] #80 PUT /settings
- [x] #81 GET /characters
- [x] #82 GET /characters/{char_id}
- [x] #83 GET /board
- [x] #84 GET /events

**実装詳細化済み: 21 エンドポイント / 当 Phase 範囲 21 本中 (100%)**

---

## #85 POST /auth/bootstrap-token (v1.6.1 追加、Q-A009 対応)

ドメイン + ルーム名 + 入室パスワード + principal_id から **Bearer トークンを自動発行**する認証経路。
外部プログラム (AI GM 連携アプリ等) が、ホストの持つ最小情報だけからサーバ接続を完結できるようにする。

### 認証
- **不要** (`/ping` / `/authed-ping` 同様、自己認証系)
- 独自の 2 軸レート制限あり (ルーム単位 10 回/時 + IP 単位 20 回/時、失敗カウントのみ、成功時カウンタリセット)

### リクエストボディ

| フィールド | 型 | 必須 | 制約 | 説明 |
|---|---|---|---|---|
| `room_name` | `string` | ○ | `^[a-zA-Z0-9_\-]{1,64}$` | ルーム名 (平文、ホストがブラウザで入室時に使った名前) |
| `room_password` | `string` | ○ (**空文字可**) | 0〜128 文字、非空時は `^[0-9a-zA-Z]+$` | 入室パスワード (空文字 = パスワードなしルーム対応) |
| `principal_id` | `string` | ○ | `^[a-zA-Z0-9]+$` | 利用者の participant_id (v1.2 で participant 必須チェック撤廃、現在は記録用のみ) |
| `scopes` | `array<string>` | 任意 | `["read","write","gm_store"]` の部分集合 | `pl_proxy` / `app` は silent drop (エラーにしない)。既定 `["read","write","gm_store"]` |
| `ttl_hours` | `int` | 任意 | 1〜48 (`AI_GM_TOKEN_MAX_TTL_HOURS`) | 有効期限。既定 12 |
| `label` | `?string` | 任意 | 100 文字以内 | ユーザー任意メモ (v1.3 以降、アプリは `app_id` に移行推奨で label 省略が標準) |
| `app_id` | `?string` | 任意 (v1.3 追加) | `^[A-Za-z0-9_\-.]{1,64}$` | アプリ発行元の一意識別子 (例: `ai-gm-app.v0.0.1`, `com.example.gmbot`)。ホスト UI の「外部連携」タブに表示される。ブロック対象にもなる |

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `token_id` | `string` | トークン識別子 (32 hex)。失効時に `DELETE /host/rooms/{room_id}/tokens/{token_id}` で指定 |
| `token` | `string` | **平文 Bearer トークン** (64 hex)。この応答以外で平文は出てこない。安全に保管すること |
| `room_id` | `string` | 解決されたルームハッシュ (`md5(room_name)`、32 hex) |
| `scopes` | `array<string>` | 確定スコープ (silent drop 後) |
| `expires_at` | `ISO8601` | 有効期限 |
| `label` | `?string` | 設定ラベル (v1.3 以降 未指定なら NULL、以前は `"bootstrap:<client_ip>:<now>"` 自動生成) |
| `app_id` | `?string` | 送信された app_id (未指定なら NULL) |

### 主なエラー

| HTTP | code | 条件 |
|---|---|---|
| 400 | `validation_error` | 必須フィールド欠落、形式不正、ttl_hours 上限超過、`app_id` 形式不正 |
| 401 | `invalid_credentials` | ルーム名未存在 or パスワード不一致 (**enumeration 対策で同一 response**、v1.1) |
| 403 | `forbidden_blocked` | **v1.3 追加**: IP / principal_id / app_id のいずれかがルーム単位のブロックリストに登録済み。詳細: `detail.block_scope = "ip" \| "pid" \| "app"` |
| 403 | `ai_gm_not_enabled` | ルームで AI GM 連携が未有効化 |
| ~~403~~ | ~~`principal_not_participant`~~ | **v1.2 で撤廃** (常時ブラウザ入室前提が連携価値を損なう設計欠陥と判断、ぽん太＠番頭決定) |
| 423 | `tour_room` | 見学専用ルームで書込スコープ要求 |
| 429 | `rate_limited` | ルーム or IP 単位の失敗上限超過 (`Retry-After: 3600`、成功時カウンタリセット) |
| 503 | `service_unavailable` | `AI_GM_RUNTIME_ENABLED=false` |

### 副作用
- `meta.sqlite.tokens` に INSERT (`issued_by_participant_id=principal_id`、v1.3 以降 `app_id` / `issued_client_ip` も記録)
- `meta.sqlite.bootstrap_token_attempts` に試行記録 (成功時は該当組合せ全削除 = カウンタリセット)
- `meta.sqlite.audit_log` に `bootstrap_token_issued` / `bootstrap_token_rejected` 記録 (v1.3 以降 `app_id` も payload に含む)
- 発行トークンは既存 `GET /host/rooms/{id}/tokens` で一覧表示、`DELETE .../tokens/{token_id}` で失効可能

### パスワードなしルームの扱い (v1.1)
- `room_password: ""` で空文字送信 → `data.xml.head.password` が空文字なら一致扱い (hash_equals)
- **サーバ側で追加セキュリティ保証なし** (フラット権限理念、ホスト自己責任)

### AI GM 有効化中の password 検証 (v1.2+ 修正済)
- AI GM 有効化すると `data.xml` の `<password/>` が空化され、実パスワードは `room_auth.php` に退避される (秘匿分離設計)
- サーバはこれを透過的に参照するので、アプリ側は**入室パスワードをそのまま送るだけでよい**

### アプリ側実装ガイド (設計書 §7 準拠)
- **パスワードは必ずメモリのみ保持**、取得後即破棄、OS 安全保管、ログ非出力
- 公式ドメイン allowlist (`trpgonsenroom.com`, `onsenroom.jis.click`) 検証、HTTPS 必須
- `scopes` 応答が要求と異なる場合 (silent drop 検知) は warning ログ出力
- `expires_at` 1 時間前にアプリログ警告、期限切れ時はプレイヤー ID + パスワード + ルーム名を再入力プロンプト
- **`app_id` を推奨送信** (ホストがいたずらアプリを識別・排斥できるようにするため)
- **403 `forbidden_blocked` を受けたら**: ユーザーに「ホストがこのアプリ/IP/ID をブロックしました」旨を通知、`detail.block_scope` で理由を伝える

### curl 例

```bash
# 正常発行 (v1.3 推奨: app_id を指定)
curl -X POST https://trpgonsenroom.com/api/v1/auth/bootstrap-token \
  -H "Content-Type: application/json" \
  -d '{"room_name":"myroom","room_password":"secretpw","principal_id":"myplayer","scopes":["read","write","gm_store"],"ttl_hours":12,"app_id":"my-ai-gm-app.v0.0.1"}'
# → 201 Created {"token_id":"...", "token":"...", "room_id":"...", "scopes":[...], "expires_at":"...", "label":null, "app_id":"my-ai-gm-app.v0.0.1"}

# 未存在ルーム or パスワード不一致 (enum 対策、同一 response)
curl -X POST https://trpgonsenroom.com/api/v1/auth/bootstrap-token \
  -H "Content-Type: application/json" \
  -d '{"room_name":"wrong","room_password":"x","principal_id":"myplayer"}'
# → 401 {"code":"invalid_credentials","message":"Room name or password incorrect"}

# ブロック済み (v1.3)
curl -X POST https://trpgonsenroom.com/api/v1/auth/bootstrap-token \
  -H "Content-Type: application/json" \
  -d '{"room_name":"myroom","room_password":"pw","principal_id":"spammer01","app_id":"bad-app.v1"}'
# → 403 {"code":"forbidden_blocked","message":"Access is blocked for this room","detail":{"block_scope":"app", ...}}
```

### 設計書
- 完全仕様: [`document/ai_gm_integration/14_bearer_bootstrap_design.md`](../../document/ai_gm_integration/14_bearer_bootstrap_design.md) v1.3 (非公開設計書)
- Playwright 検証: `tools/ai_gm_test/tests/api/bootstrap_token.spec.js` (10 ステップ、全 PASS)

---

## #86 POST /host/rooms/{room_id}/blocks (v1.3 追加、ブロックリスト追加)

ホストが IP / principal_id / app_id をルーム単位のブロックリストに追加する。
対象が入室中なら即キック、既発行トークンは自動失効、システムメッセージ投稿される。

### 認証
- **Cookie セッション必須** (`CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR` の時のみ可)
- 他ユーザー (PL / 見学者) が呼び出すと 403

### パスパラメータ
- `room_id`: `md5(room_name)`

### リクエストボディ

| フィールド | 型 | 必須 | 制約 | 説明 |
|---|---|---|---|---|
| `scope` | `enum<"ip"\|"pid"\|"app">` | ○ | | ブロック種別 |
| `value` | `string` | ○ | 1〜128 文字、scope 別に形式制約 | IP アドレス or principal_id or app_id |
| `target_nick` | `?string` | 任意 | | 操作ログ用の相手ニックネーム |
| `target_pid` | `?string` | 任意 | | 操作ログ用 (IP ブロック時に相手 PID も残したい場合) |
| `target_ip` | `?string` | 任意 | | 操作ログ用 (PID ブロック時に相手 IP も残したい場合) |
| `target_app` | `?string` | 任意 | | 操作ログ用 |

**scope 別の value 形式**:
- `ip`: `^[0-9a-fA-F:.]{3,45}$` (IPv4 / IPv6 のゆるい許容)
- `pid`: `^[a-zA-Z0-9]+$`
- `app`: `^[A-Za-z0-9_\-.]{1,64}$`

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `scope` | `string` | 送信値 |
| `value` | `string` | 送信値 |
| `revoked_tokens` | `int` | 連動して失効された既発行トークン数 |

### 主なエラー

| HTTP | code | 条件 |
|---|---|---|
| 400 | `validation_error` | scope/value 形式不正、自分自身 (ホスト) の IP/PID を指定、長さ超過 |
| 401 | `unauthorized` | Cookie セッションなし |
| 403 | `forbidden` | 呼び出し元がホストではない |
| 409 | `already_exists` | 既にブロックリストに登録済み |

### 副作用
- `r/n/<room_id>/block_list.php` に追記 (PHP 配列リテラル、冪等 add)
- `tokens` 一致トークンを `revoked_at` セット (IP → `issued_client_ip`/`last_used_client_ip`、PID → `issued_by_participant_id`、app → `app_id`)
- IP/PID ブロック時: 対象 participant の `<kicked>1</kicked>` マーク + 「ホスト (xxx) が「yyy」を排斥しました」システムメッセージ (ctyp=4)
- app ブロック時: 「ホスト (xxx) が外部連携アプリ 「app_id」を排斥しました」システムメッセージ (ctyp=4)
- `audit_log` に `block_added` 記録

### curl 例

```bash
# IP 排斥 (Cookie 認証、ブラウザから実行相当)
curl -X POST https://trpgonsenroom.com/api/v1/host/rooms/$ROOM_ID/blocks \
  --cookie "PHPSESSID=..." \
  -H "Content-Type: application/json" \
  -d '{"scope":"ip","value":"14.13.49.96","target_nick":"荒らし太郎","target_pid":"spam01"}'
# → 201 Created {"scope":"ip","value":"14.13.49.96","revoked_tokens":2}

# アプリ排斥
curl -X POST https://trpgonsenroom.com/api/v1/host/rooms/$ROOM_ID/blocks \
  --cookie "PHPSESSID=..." \
  -H "Content-Type: application/json" \
  -d '{"scope":"app","value":"bad-app.v0","target_app":"bad-app.v0"}'
# → 201 Created {"scope":"app","value":"bad-app.v0","revoked_tokens":0}
```

---

## #87 GET /host/rooms/{room_id}/blocks (v1.3 追加、ブロックリスト一覧)

現在ブロック中の全エントリと操作履歴を取得。

### 認証
- **Cookie セッション必須** (ホストのみ)

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `ips` | `array<string>` | ブロック中の IP 一覧 |
| `principal_ids` | `array<string>` | ブロック中の principal_id 一覧 |
| `app_ids` | `array<string>` | ブロック中の app_id 一覧 |
| `history` | `array<object>` | 操作履歴 (最新 200 件保持)。各要素は `{at, scope, value, action("add"\|"remove"), by, target_nick?, target_pid?, target_ip?, target_app?}` |

### curl 例

```bash
curl https://trpgonsenroom.com/api/v1/host/rooms/$ROOM_ID/blocks \
  --cookie "PHPSESSID=..."
# → 200 {"ips":["14.13.49.96"],"principal_ids":["spam01"],"app_ids":["bad-app.v0"],"history":[...]}
```

---

## #88 DELETE /host/rooms/{room_id}/blocks/{scope}/{value} (v1.3 追加、ブロック解除)

ブロックリストから 1 件削除。既発行トークンの自動復活はしない (必要なら再発行してもらう)。

### 認証
- **Cookie セッション必須** (ホストのみ)

### パスパラメータ
- `scope`: `ip` | `pid` | `app`
- `value`: URL エンコード必須 (特に IPv6 の `:` はエンコード)

### レスポンス `204 No Content`

### 主なエラー

| HTTP | code | 条件 |
|---|---|---|
| 400 | `validation_error` | scope 不正 |
| 404 | `not_found` | そのエントリはブロックリストに無い |

### 副作用
- `block_list.php` から該当エントリを削除、history に `remove` 追記
- `audit_log` に `block_removed` 記録

### curl 例

```bash
curl -X DELETE https://trpgonsenroom.com/api/v1/host/rooms/$ROOM_ID/blocks/ip/14.13.49.96 \
  --cookie "PHPSESSID=..."
# → 204 No Content
```

---

## GET /host/rooms/{room_id}/tokens レスポンス (v1.3 更新)

既存 `#34 GET /host/rooms/{room_id}/tokens` のレスポンスに 3 列追加:

```json
{
  "tokens": [
    {
      "token_id": "90076e80...",
      "scopes": "read,write,gm_store",
      "label": null,                                  // v1.3 以降 NULL 標準
      "expires_at": "2026-12-31T21:07:32+09:00",
      "created_at": "2026-12-31T20:49:32+09:00",
      "revoked_at": null,
      "last_used_at": "2026-12-31T20:50:02+09:00",
      "app_id": "ai-gm-app.v0.0.1",                   // v1.3 追加
      "issued_client_ip": "14.13.49.96",              // v1.3 追加
      "last_used_client_ip": "14.13.49.96"            // v1.3 追加
    }
  ]
}
```

発行元 IP と最終使用 IP が異なる場合、UI 側では ⚠ 表示 (流出兆候)。

---

## 全 Phase 完了状況

- Phase 1 (#1-19): 19 本 ✅
- Phase 2 (#20-45): 26 本 ✅
- Phase 3 (#46-63): 18 本 ✅
- Phase 4 (#64-84): 21 本 ✅
- **v1.6.1 追加 (#85): bootstrap-token 1 本 ✅**
- **v1.3 追加 (#86-88): blocks CRUD 3 本 ✅**
- **合計: 88 / 88 エンドポイント**

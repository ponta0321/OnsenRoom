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

## 全 Phase 完了状況

- Phase 1 (#1-19): 19 本 ✅
- Phase 2 (#20-45): 26 本 ✅
- Phase 3 (#46-63): 18 本 ✅
- Phase 4 (#64-84): 21 本 ✅
- **合計: 84 / 84 エンドポイント (100%)**

次は Phase 5: README に全エンドポイントの導線と目次を整備して全ドキュメントを統合。

# エンドポイント詳細 Phase 2 (#20-45)

本ファイルは [README.md](README.md) の Phase 5 で統合予定の作業用素材です (エンドポイント #20〜#45 の詳細仕様)。

対象:
- 書込: `POST /messages` (#20)
- ダイス: `POST /dice`, `GET /dice/{dice_id}` (#21, #22)
- カウンター: `POST /characters/{id}/counters` (#23)
- キャラクター操作: `GET/POST /tags`, `PATCH /detail`, `POST /stand`, `POST /image` (#24-28)
- ボード背景: `POST /board/background` (#29)
- カード: `GET /decks`, `GET /decks/{n}`, `GET /decks/{n}/cards`, `POST /decks/{n}/actions` (#30-33)
- サイドカー/マップ: `GET /mapchip`, `GET /map`, `GET /map/cell`, `PUT /sidecar` (#34-37)
- 判定要求: `POST/GET /roll-requests`, `GET/POST .../answer`, `.../cancel` (#38-42)
- 章: `GET/POST/DELETE /chapter` (#43-45)

型表記は Phase 1 と同じ (`string`, `int`, `ISO8601`, `?T` = null 許容、`enum<A|B|C>`, `array<T>`, `object{k:T}`)。

---

## 書込系共通: 認証とレート制限

Phase 2 の書込系は全て以下が共通で適用されます (個別エンドポイント説明で明記しない限り):

- **認証**: Bearer `write` **または** `pl_proxy` + トークンの `room_id` 一致
  - `write` = AI GM 名義 (actor = `ai_gm:<token_id>`)
  - `pl_proxy` = PL 本人代行名義 (actor = `user:<participant_id>`、`as_participant_id` で指定した PL になる)
- **冪等キー**: `Idempotency-Key` ヘッダがあれば二重実行を検知 (同じキーでの再送は前回応答を再生、24h 保持)
- **一時停止**: gm-pause / safety-pause 発動中は `423 gm_paused`
- **レート制限**: write バケット (1秒窓、ルーム単位)
- **主なエラー** (全書込系共通):
  - `401 unauthorized` — Bearer なし/無効/失効
  - `403 forbidden_scope` — スコープ不足 or トークンのルーム不一致
  - `403 forbidden_owner` — `pl_proxy` で他人キャラ操作を試行
  - `409 idempotency_conflict` — 同一 Idempotency-Key を別 method/path で再使用
  - `423 gm_paused` — API 一時停止中
  - `429 rate_limited` — レート超過 (Retry-After: 1)
  - `503 lock_timeout` — ファイルロック取得失敗 (5 秒タイムアウト)

---

## #20 POST /rooms/{room_id}/messages

発言を投稿する (GM/NPC/キャラ名義)。

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `text` | `string` | ○ | - | 本文。1〜5000 文字 |
| `channel` | `enum<"main"\|"chat"\|"observer">` | 任意 | `"main"` | 発言先チャネル。v1.3 (2026-12-31) で UI タブと直接連動 (main=メイン(ctyp=1) / chat=雑談(ctyp=2) / observer=見学用(ctyp=3))。それ以前はこのパラメータが記録のみで UI 表示には無関係 (常に無印=全てタブ) だった。**システムタブ (ctyp=4) はサーバ側の自動投稿専用 (入退室/カードセット/ルーム作成 等) で、API からは指定不可** |
| `author_display_name` | `?string` | 任意 | スコープ依存 (下記) | 発言者表示名。40 文字以内 |
| `chat_color` | `string` | 任意 | `"#000000"` | `^#[0-9A-Fa-f]{6}$`。不正値は `#000000` に |
| `character_id` | `?string` | 任意 | `null` | 立ち絵キャラ ID (Phase 2.1 では XML 記録のみ) |
| `visibility.kind` | `enum<"public"\|"whisper"\|"plot"\|"secret">` | 任意 | `"public"` | 公開範囲 |
| `visibility.recipients` | `array<string>` | **kind が public 以外なら必須** | `[]` | 公開対象の `participant_id` 配列 (英数字のみ) |

#### `author_display_name` のデフォルト
- `write` スコープ: `"GM"`
- `pl_proxy` スコープ: トークン発行時の `as_participant_id`

#### `recipients` の件数制約
- `whisper` → ちょうど 2 件 (発言者と相手)
- `plot`, `secret` → ちょうど 1 件

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `message_id` | `string` | 生成されたメッセージ ID (`data.xml <content id>`) |
| `seq` | `?int` | `events.sqlite` の seq (INSERT 失敗時 null) |

### 主なエラー
- `400 validation_error`:
  - `text` が空 / 5000 文字超
  - `channel` が不正
  - `author_display_name` が 40 文字超
  - `visibility.kind` が不正
  - `visibility.recipients` の件数が kind に合わない
  - `recipients` に非英数字文字列
- その他 書込系共通エラー参照

### 副作用
- `data.xml` `<body><content>` に発言追加 (秘匿本文は `saveRoomXmlFile` で sanitize)
  - **v1.3 以降**: `<ctyp>` タグに channel マッピング値を保存 (main→1, chat→2, observer→3)。UI チャットタブで該当分類に出る
- `events.sqlite` に `chat_posted` を INSERT
  - payload: `{message_id, channel, author, visibility:{kind,recipients}, text, actor_mode}`
- 秘匿発言 (`plot`/`secret`/`whisper`) は `secret_comment_list.php` に本文保存 (`gm_store` スコープ保有者が読める)

### 発火イベント
- `chat_posted`

### curl 例

```bash
# 公開チャット
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/messages \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"text":"森の奥に扉がある。","channel":"main"}'

# ウィスパー (発言者と相手の 2 PID を指定)
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/messages \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"text":"これは秘密。","visibility":{"kind":"whisper","recipients":["pl001","pl002"]}}'
```

### 注意事項
- `ctyp` は常に `0` (システムメッセージ扱いの `1` とは別)
- 本エンドポイントは **複数ユーザー同時ロールの silent drop 対策済み** (2026-12-29 の diceroll と同じ方針、ファイルロックのみで全発言受理)

---

## #21 POST /rooms/{room_id}/dice

ダイスを振る。内部ダイス (`nDm+c`) と BCDice の両対応。

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `command` | `string` | ○ | - | ダイスコマンド。1〜200 文字 |
| `system` | `?string` | 任意 | `null` → 内部ダイス | BCDice システム識別子 (例 `"Cthulhu7th"`)。`^[A-Za-z0-9_.-]{1,64}$`。null/空/`"onsen_internal"` は内部ダイス |
| `character_id` | `?string` | 任意 | `null` | 関連キャラ ID (英数字のみ) |
| `secret` | `bool` | 任意 | `false` | シークレットダイス |
| `recipients` | `array<string>` | **`secret=true` なら必須** | `[]` | 秘匿宛先。MVP では正確に 1 件のみ |
| `author_display_name` | `?string` | 任意 | スコープ依存 | 発言者表示名 |
| `channel` | `enum<"main"\|"chat"\|"observer">` | 任意 | `"main"` | 発言先チャネル (v1.3 2026-12-31 追加)。UI タブと連動 (main=メイン(ctyp=1) / chat=雑談(ctyp=2) / observer=見学用(ctyp=3))。それ以前は常に `ctyp=1` (メイン) 固定だった。**システム (ctyp=4) はサーバ書込専用、API からは指定不可** |

#### `command` の形式
- **内部ダイス** (`system` null/空/`"onsen_internal"`): `/^(\d+)[dD](\d+)(?:\s*[\+\-]\s*(\d+))?$/`
  - 例: `"2d6"`, `"3D10+5"`, `"1d100-2"`
  - `count` は `1..DICE_ROLL_LIMIT` (100)
  - `surface` は `2..DICE_SURFACE_LIMIT` (100)
- **BCDice** (`system` 指定時): そのシステムが受理するコマンド形式 (例 `"CCB<=60"`)

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `dice_id` | `string` | `d_<16hex>` 形式の結果 ID (`GET /dice/{dice_id}` で参照可) |
| `message_id` | `string` | 対応するチャット発言 ID |
| `command` | `string` | 送信された command をそのまま返す |
| `system` | `string` | `"onsen_internal"` または BCDice システム名 |
| `character_id` | `?string` | 送信値そのまま |
| `rands` | `array<int>` | 個々のダイス目配列 (例 `[3, 6]`) |
| `total` | `?int` | 合計値 (内部ダイスでは 修正値込み、BCDice では rands 合計) |
| `success` | `?enum<"critical"\|"fumble"\|"success"\|"failure">` | BCDice 判定結果。内部ダイス時は常に null |
| `secret` | `bool` | 送信値そのまま |
| `recipients` | `array<string>` | 送信値そのまま |
| `occurred_at` | `ISO8601` | サーバ時刻 |
| `raw_text` | `string` | チャットに流れる整形済みテキスト |
| `seq` | `?int` | events.sqlite の seq |

### 主なエラー
- `400 validation_error`:
  - `command` 空 / 200 文字超 / 内部ダイスで形式不一致
  - `system` 形式不正
  - 内部ダイスの `count` / `surface` 範囲外
  - BCDice がコマンド拒否 (`code: "validation_error"`, `detail.bcdice_text`)
  - シークレットダイスで `recipients` が 1 件以外
- `503 bcdice_unavailable`: BCDice サーバ未設定/到達不能 (`BAC_ENDPOINT` 未設定 or `classBCDiceAPIv2` クラスなし)
- `500 internal_error`: `rollDice` が false 返却

### 副作用
- `data.xml` `<body><content>` に発言追加
  - **v1.3 (2026-12-31) 以降**: `<ctyp>` タグは `channel` パラメータに応じて `1/2/3` (main/chat/observer)
  - それ以前: 常に `ctyp=1` (メイン固定)
- `history.sqlite.dice_results` に INSERT (`dice_id`, `message_id`, `character_id`, `command`, `system`, `rands_json`, `total`, `success`, `secret`, `recipients`, `occurred_at`, `raw_text`)
- `events.sqlite` に `dice_rolled` を INSERT

### 発火イベント
- `dice_rolled`

### curl 例

```bash
# 内部ダイス (2d6+3)
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/dice \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"command":"2d6+3"}'

# BCDice (Cthulhu7th の 1D100<=50 クリティカル判定)
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/dice \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"command":"CCB<=50","system":"Cthulhu7th"}'
```

---

## #22 GET /rooms/{room_id}/dice/{dice_id}

過去のダイス結果を取得する (`history.sqlite.dice_results` から)。

### 認証
- Bearer `read` + トークンの `room_id` 一致 + read レート制限

### パスパラメータ

| 名前 | 型 | 制約 |
|---|---|---|
| `room_id` | `string` | `^[a-zA-Z0-9_-]+$` |
| `dice_id` | `string` | `^d_[a-f0-9]{1,32}$` |

### レスポンス `200 OK`
`POST /dice` の成功レスポンスと同じ構造 (ただし `seq` は含まない)。

### 主なエラー
- `400 validation_error`: `dice_id` 形式不正
- `404 not_found`: `dice_id` が history.sqlite にない
- `500 internal_error`: DB エラー

### curl 例
```bash
curl -H "Authorization: Bearer $TOKEN" \
  https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/dice/d_a1b2c3d4
```

---

## #23 POST /rooms/{room_id}/characters/{character_id}/counters

キャラクターのカウンター (HP/MHP/MP/MMP または任意名) を増減・設定する。

### パスパラメータ

| 名前 | 型 | 制約 |
|---|---|---|
| `character_id` | `string` | `^[a-zA-Z0-9]+$` |

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `counter_name` | `string` | ○ | カウンター名。32 文字以内、`^[A-Za-z0-9ぁ-んァ-ヶー一-龠々・\-_]+$u` |
| `delta` | `number` | **`value` と排他、どちらか必須** | 増減値 (`current + delta`) |
| `value` | `number` | **`delta` と排他、どちらか必須** | 絶対値設定 |
| `reason` | `string` | 任意 | 変更理由 (監査用、200 文字以内) |

#### `counter_name` の種別
- **組込み** (`HP` / `MHP` / `MP` / `MMP`): キャラ XML の独立タグ `char_hp` 等
- **自由名** (`STR`, `SAN値`, `集中力` 等): 詳細 A/B/C 内の `[name:値]` 記法が真の source of truth
  - 複数ヒット時は `409 tag_ambiguous` (POST /tags で target 指定して disambiguate)
  - 存在しない自由名 + `delta` 指定 → `404 not_found` (新規作成は `value` のみ可)

### `pl_proxy` の制約
- `pl_proxy` スコープで他人所有のキャラを変更しようとすると `403 forbidden_owner`

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `character_id` | `string` | 入力そのまま |
| `counter_name` | `string` | 入力そのまま |
| `value_before_numeric` | `?number` | 変更前の数値 (非数値 or 初期値なら null) |
| `value_before_raw` | `string` | 変更前の生値 |
| `value_after_numeric` | `number` | 変更後 (常に整数、`round(after_numeric)`) |
| `value_after_raw` | `string` | 変更後 (整数文字列) |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `counter_name` 不正、`delta` と `value` 両方 or どちらもなし、`reason` 長さ超過
- `404 not_found`: キャラ不在 or 自由名 + delta で該当タグなし
- `409 tag_ambiguous`: 自由名カウンターが複数ヒット (`detail.count`)
- `422 validation_error`: 既存値が非数値 (`value_raw` 返却)

### 副作用
- 組込み: キャラ XML の `char_*` タグを書換
- 自由名: 詳細 A/B/C 内の `[name:値]` を書換 (正確なバイトオフセット使用)。新規は `detail_a` 末尾に追記。`<tag>` CSV も再計算
- `events.sqlite` に `counter_changed` INSERT (payload: `{character_id, counter_name, value_before_*, value_after_*, reason, actor_mode}`)

### 発火イベント
- `counter_changed`

### curl 例
```bash
# HP を -3
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/characters/$CHAR_ID/counters \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"counter_name":"HP","delta":-3,"reason":"ゴブリンの矢"}'

# 自由名 SAN値 を 45 に設定
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/characters/$CHAR_ID/counters \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"counter_name":"SAN値","value":45,"reason":"ショック減少"}'
```

---

## #24 GET /rooms/{room_id}/characters/{character_id}/tags

キャラの詳細 A/B/C に埋め込まれたタグ記法 `[タグ名:値]` を検索する。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### クエリパラメータ

| 名前 | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `name` | `string` | 任意 | `""` (全件) | タグ名で絞り込み |
| `match` | `enum<"exact"\|"normalized">` | 任意 | `"exact"` | `normalized` は HP/ＨＰ/hp/ｈｐ/ヒットポイント/ﾋｯﾄﾎﾟｲﾝﾄ 等を同一視 |
| `scope` | `enum<"any"\|"detail_a"\|"detail_b"\|"detail_c">` | 任意 | `"any"` | 検索対象の詳細フィールド |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `tags` | `array<object>` | ヒット配列 |
| `tags[].actual_name` | `string` | テキスト中の実際の表記 (例 `"ＨＰ"`) |
| `tags[].normalized` | `string` | 正規化キー (例 `"hp"`) |
| `tags[].value` | `string` | 値 (文字列、数値化は呼出し側) |
| `tags[].field` | `enum<"detail_a"\|"detail_b"\|"detail_c">` | 検出位置 |
| `count` | `int` | ヒット件数 |

### 主なエラー
- `400 validation_error`: `room_id`/`character_id` 不正、`match` / `scope` 不正
- `403 forbidden_scope`: ルーム不一致
- `404 not_found`: キャラ不在
- `500 internal_error`: XML 読込失敗

### 正規化ルール
1. 半角カナ→全角カナ (濁点合成)、全角英数記号→半角、全角スペース→半角
2. ひらがな→カタカナ
3. 英字を小文字化
4. 空白、ハイフン類、中黒 `・`、長音 `ー`、アンダースコア `_` を削除

### curl 例
```bash
# 全タグ
curl -H "Authorization: Bearer $TOKEN" \
  "https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/characters/$CHAR_ID/tags"

# 「HP」を正規化で検索 (ＨＰ/ヒットポイント 等もヒット)
curl -H "Authorization: Bearer $TOKEN" \
  "https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/characters/$CHAR_ID/tags?name=HP&match=normalized"
```

---

## #25 POST /rooms/{room_id}/characters/{character_id}/tags

キャラの詳細内タグを操作する (set_value / delta / add / remove)。

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `op` | `enum<"set_value"\|"delta"\|"add"\|"remove">` | ○ | - | 操作種別 |
| `tag_name` | `string` | ○ | - | タグ名 |
| `value` | `string\|number` | `set_value` / `add` で必須 | - | 設定値 |
| `delta` | `number` | `delta` で必須 | - | 増減値 |
| `scope` | `enum<"any"\|"detail_a"\|"detail_b"\|"detail_c">` | 任意 | `"any"` | 対象フィールド |
| `match` | `enum<"exact"\|"normalized">` | 任意 | `"exact"` | マッチ方式 |
| `target` | `enum<"single"\|"all"\|"first"\|"last">\|int` | 任意 | `"single"` | 複数ヒット時の対象 |
| `reason` | `string` | 任意 | - | 監査用 (200 文字以内) |

#### `target` の意味 (複数ヒット時)
- `"single"` (既定): 1 件のみならそのまま操作、2 件以上なら `409 tag_ambiguous`
- `"all"`: 全ヒットに同じ op 適用、レスポンスの `records[]` が複数件
- `"first"` / `"last"`: 最初/最後の 1 件
- `int N` (0-indexed): N 番目の 1 件、範囲外は `404 tag_target_out_of_range`
- `"add"` では常に無視 (新規追加なので既存を見ない)

#### `op=add` の特殊挙動
- `target == "single"` で既存ヒットありの場合は `409 tag_already_exists` (追加禁止)
- それ以外 (target 明示 or 既存ゼロ) は新規追加
- 追加先: `scope` 指定ならそのフィールド、`any` なら `detail_a`

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `op` | `string` | 入力そのまま |
| `tag_name` | `string` | 入力そのまま |
| `records` | `array<object>` | 操作結果配列 (target=all で複数) |
| `records[].value_before` | `?string` | 変更前の値 (add では null) |
| `records[].value_after` | `?string` | 変更後の値 (remove では null) |
| `records[].field` | `string` | 操作対象フィールド |
| `records[].actual_name` | `string` | テキスト上の実際のタグ名 |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `op` 不正、必須パラメータなし、`target` 不正、`value` 形式不正、`reason` 長さ超過
- `403 forbidden_owner`: `pl_proxy` で他人キャラ
- `404 not_found`: キャラなし or 操作対象タグが見つからない
- `404 tag_target_out_of_range`: `target=N` で範囲外
- `409 tag_ambiguous`: 複数ヒット + `target=single`
- `409 tag_already_exists`: op=add + 既存ヒットあり + `target=single`

### 副作用
- キャラ XML の詳細 A/B/C を書換 (バイトオフセット精密置換)
- `<tag>` CSV を全再計算 (詳細 → `<tag>` の一方向フロー)
- `events.sqlite` に `character_tag_changed` INSERT

### 発火イベント
- `character_tag_changed`

---

## #26 PATCH /rooms/{room_id}/characters/{character_id}/detail

キャラ詳細 A/B/C の自由テキストを部分更新する。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `field` | `enum<"detail_a"\|"detail_b"\|"detail_c">` | ○ | 対象フィールド |
| `op` | `enum<"replace"\|"splice"\|"append">` | ○ | 操作種別 |

#### `op=replace` の追加フィールド
| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `find` | `string` | ○ | - | 検索文字列 (正規表現ではなく字句一致) |
| `replace` | `string` | 任意 | `""` | 置換後文字列 (10000 文字以内) |
| `expected_count` | `int` | 任意 | `1` | 予期ヒット数。実ヒット数と不一致なら `409 find_count_mismatch` |

#### `op=splice` の追加フィールド
| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `offset` | `int` | ○ | 削除開始文字オフセット (`mb_substr` ベース、>= 0) |
| `length` | `int` | ○ | 削除文字数 (>= 0) |
| `replace` | `string` | 任意 | 挿入文字列 (10000 文字以内) |

#### `op=append` の追加フィールド
| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `text` | `string` | ○ | 末尾追記文字列 (10000 文字以内)。既存末尾が改行でなければ `\n` を自動挿入 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `field` | `string` | 入力そのまま |
| `op` | `string` | 入力そのまま |
| `summary` | `object` | 操作結果サマリ |
| `summary.replaced_count` | `int` | (replace) 置換件数 |
| `summary.removed_chars` | `int` | (splice) 削除文字数 |
| `summary.inserted_chars` | `int` | (splice) 挿入文字数 |
| `summary.appended_chars` | `int` | (append) 追記文字数 |
| `new_length` | `int` | 更新後の全体文字数 (`mb_strlen`) |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `field` / `op` 不正、必須パラメータ欠落、offset/length 負、長さ超過
- `404 find_not_found`: `op=replace` で `find` が見つからない
- `409 find_count_mismatch`: 実ヒット数が `expected_count` と不一致 (`detail.found`, `detail.expected`)
- `403 forbidden_owner`: `pl_proxy` で他人キャラ

### 副作用
- キャラ XML の該当 `detail_*` フィールド更新
- `<tag>` CSV を再計算 (詳細内 `[name:値]` が増減した場合に反映)
- `events.sqlite` に `character_detail_changed` INSERT

---

## #27 POST /rooms/{room_id}/characters/{character_id}/stand

立ち絵スロット (`stand0`/`stand1`/`stand2` = 左/中/右) を切替・クリアする。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `stand_pos` | `int` | ○ | スロット位置 (0, 1, 2 のいずれか) |
| `clear` | `bool` | 任意 | `true` ならスロットをクリア (画像なし、`enm=""`) |
| `stand_img` | `int` | `clear=false` なら必須 | キャラ XML `<stand_image>` CSV の N 番目を選択 (0-indexed) |
| `say_man` | `string` | 任意 | 立ち絵に表示する名前 (省略時はキャラ名、40 文字以内) |

### `stand_image` CSV
キャラ XML `<stand_image>` は `^` 区切りのレコードで、各レコードが `状態名|画像ファイル名|幅|高さ`。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `stand_pos` | `int` | 入力そのまま |
| `clear` | `bool` | 入力そのまま |
| `stand_img` | `?int` | 入力値 (clear 時 null) |
| `image_file` | `string` | 配置された画像ファイル名 (clear 時 空文字) |
| `say_man` | `?string` | 表示名 (clear 時 null) |
| `width` | `?int` | 幅 (clear 時 null) |
| `height` | `?int` | 高さ (clear 時 null) |
| `etm` | `int` | 更新 Unix 秒 |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `stand_pos` 範囲外 (0-2 以外) / `stand_img` 負数 / `say_man` 長さ超過
- `403 forbidden_owner`: `pl_proxy` で他人キャラ
- `404 not_found`: キャラ不在
- `404 stand_list_empty`: キャラの `<stand_image>` 空
- `404 stand_img_out_of_range`: `stand_img` が CSV 件数超過
- `404 stand_image_file_missing`: 元画像ファイルが ルーム dir にない
- `422 stand_record_invalid`: `<stand_image>` の該当レコード形式不正
- `500 internal_error`: 画像コピー失敗

### 副作用
- 元画像を `char_<principal>_<元ファイル名>` にルーム dir 内でコピー (既存 putcomment.php の挙動互換)
- `data.xml` `<head><stand0/1/2>` の `eimg/ew/eh/enm/etm` を更新
- `events.sqlite` に `stand_changed` INSERT

### 発火イベント
- `stand_changed`

---

## #28 POST /rooms/{room_id}/characters/{character_id}/image

キャラ基本画像 (`char_image`) を base64 アップロードで差し替える。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `image_base64` | `string` | ○ | 画像 base64 (data URL `data:image/png;base64,...` も可) |
| `mime` | `string` | 任意 | MIME 型 (`image/png`, `image/jpeg`, `image/gif`, `image/webp`) |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `character_id` | `string` | 入力そのまま |
| `image_file` | `string` | 保存ファイル名 (`char_img_<char_id>_<unix>_<rand>.<ext>`) |
| `image_url` | `string` | ルーム相対 URL (`r/n/<room_id>/<filename>`) |
| `mime` | `string` | 画像 MIME 型 |
| `size` | `int` | バイトサイズ |
| `before_image` | `string` | 変更前の `char_image` 値 |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `image_base64` 不正、MIME 不正、キャラ ID 不正
- `403 forbidden_owner`: `pl_proxy` で他人キャラ
- `404 not_found`: ルーム or キャラ不在
- `413 payload_too_large`: `UPLOAD_BI_LIMIT_SIZE` (既定 1MB) 超過
- `500 internal_error`: ファイル書込失敗

### 副作用
- ルーム dir に画像ファイル作成
- 旧画像 (同ルーム内のローカルファイル) は削除 (ベストエフォート)
- キャラ XML `<char_image>` 更新
- `events.sqlite` に `character_image_uploaded` INSERT

---

## #29 POST /rooms/{room_id}/board/background

ボード背景画像を base64 アップロードする (既存 `exe/uploadbgi.php` 相当)。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `image_base64` | `string` | ○ | 画像 base64 (data URL 可) |
| `mime` | `string` | 任意 | MIME 型 |
| `sync_board_size` | `bool` | 任意 | 既定 `true`。`true` なら画像サイズからボード寸法を自動調整 (既存 UI 挙動互換) |
| `metadata` | `object` | 任意 | サイドカー JSON を同時作成。`format_version` と `kind` が必須 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `image_file` | `string` | 保存ファイル名 (`uploadimage1<timestamp>`) |
| `image_url` | `string` | 絶対 URL |
| `mime` | `string` | MIME 型 |
| `size` | `int` | バイトサイズ |
| `before_image` | `string` | 変更前の `game_backimage` 値 |
| `board_changed` | `?object` | `sync_board_size=true` + 寸法変更ありなら `{width, height}` |
| `metadata_written` | `?string` | サイドカー JSON を書いた場合はファイル名 (例 `"uploadimage1xxx.json"`) |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `image_base64` 不正
- `413 payload_too_large`: `UPLOAD_BI_LIMIT_SIZE` 超過
- `500 internal_error`: ファイル書込失敗

### 副作用
- ルーム dir に画像ファイル保存 (`uploadimage1<timestamp>`)
- サイドカー JSON を書くと同じベース名で `.json` ファイル作成 (`image` フィールドは実ファイル名に強制上書き)
- `data.xml` `<head>` を更新:
  - `game_backimage`, `game_backimagelist` に新画像 URL
  - `sync_board_size=true` かつ `game_syncboardsize` 空 かつ 寸法変化あり の場合:
    - `game_boardwidth`, `game_boardheight` を画像サイズから算出 (W<544 なら magnification 適用)
    - `adjustMappingData()` でコマ位置自動調整
- 古いアップロード画像 GC: `uploadimage1*` が 100 件超なら古い順に削除
- `events.sqlite` に `board_background_changed` INSERT

### 発火イベント
- `board_background_changed`

---

## #30 GET /rooms/{room_id}/decks

4 つのカードセット (`cardset1`〜`cardset4`) の概要一覧を返す。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `decks` | `array<object>` | 常に 4 件 (`cardset_no` 1-4) |
| `decks[].cardset_no` | `int` | 1〜4 |
| `decks[].present` | `bool` | ルームで実際に使われているか |
| `decks[].id` | `?string` | カードセット ID (unset 時 null) |
| `decks[].title` | `?string` | タイトル |
| `decks[].url` | `?string` | 元 XML URL |
| `decks[].imagesheet` | `?string` | スプライト画像 URL |
| `decks[].card_count` | `int` | カード総数 |
| `decks[].distribution` | `?object` | カード所在分布 (`present=false` なら null) |
| `decks[].distribution.card_stock` | `int` | 山札枚数 |
| `decks[].distribution.discard_pile` | `int` | 捨札枚数 |
| `decks[].distribution.table` | `int` | 場の枚数 |
| `decks[].distribution.hands` | `object{participant_id: int}` | プレイヤー別手札枚数 |

---

## #31 GET /rooms/{room_id}/decks/{cardset_no}

カードセット 1 件の詳細を取得。可視性フィルタ適用後の全カードを返す。

### パスパラメータ

| 名前 | 型 | 制約 |
|---|---|---|
| `cardset_no` | `int` | 1〜4 |

### クエリパラメータ

| 名前 | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `viewer` | `string` | 任意 | トークンの `issued_by_participant_id` | その視点で可視性判定 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `cardset_no` | `int` | 入力そのまま |
| `id` / `title` / `url` / `imagesheet` | `?string` | GET /decks と同じ |
| `card_count` | `int` | 総数 |
| `viewer` | `?string` | 判定基準の participant_id |
| `cards` | `array<object>` | カード配列 |
| `cards[].card_id` | `string` | カード ID |
| `cards[].location` | `string` | `_0`=山札, `_1`=捨札, `_2`=場, `<pid>`=手札 |
| `cards[].location_label` | `string` | `card_stock` / `discard_pile` / `table` / `player_hand` |
| `cards[].visible` | `string` | `_1`=全員公開, `_0`=全員非公開, `<pid>`=そのプレイヤーのみ |
| `cards[].direction` | `int` | 0/90/180/270 |
| `cards[].order` | `int` | 並び順 |
| `cards[].name` | `?string` | 表向きなら名前、裏向きなら null (gm_store スコープありなら常に見える) |
| `cards[].description` | `?string` | 表向きなら説明 |
| `cards[].sx` / `cards[].sy` | `?int` | スプライト座標 |

### 可視性ロジック
- `visible == "_1"` → 誰でも見える
- `visible == "_0"` → 誰も見えない
- `visible == viewer` → viewer のみ見える
- `gm_store` スコープ付きトークン → 常に全部見える

---

## #32 GET /rooms/{room_id}/decks/{cardset_no}/cards

カードセット内のカードを検索。

### クエリパラメータ

| 名前 | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `location` | `?string` | 任意 | - | 絞り込み。`_0`/`_1`/`_2`/`<pid>` (英数字) |
| `viewer` | `string` | 任意 | 発行者 PID | 可視性判定用 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `cardset_no` | `int` | 入力そのまま |
| `count` | `int` | ヒット件数 |
| `cards` | `array<object>` | `GET /decks/{n}` の `cards` と同形式 |

### 主なエラー
- `400 validation_error`: `location` 形式不正

---

## #33 POST /rooms/{room_id}/decks/{cardset_no}/actions

既存 `exe/putcardevent.php` の全 event をラップするカード操作 API。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `event` | `enum<...>` | ○ | 下記 event 一覧 |
| `card_id` | `string` | ○ | 対象カード ID (`cdrm_shuffle` のみ `"card_stock"` / `"discard_stock"` を期待)。`^[a-zA-Z0-9_\-]{1,64}$` |
| `param` | `string` | event によって必須 | 引数 (手札相手 PID、移動元 location 等) |

### event 一覧

| event | 説明 | `param` |
|---|---|---|
| `cdrm_draw_1t` | 1 枚引く (山札 → 自分の手札) | 不要 |
| `cdrm_draw_c1` | 指定位置から 1 枚引く | 元 location (`_0`/`_1`/`_2`/pid) 必須 |
| `cdrm_put_1t` | 場に 1 枚置く (山札 → 場) | 不要 |
| `cdrm_put_c1` | 指定位置から 1 枚場に | 元 location 必須 |
| `cdrm_drop_1t` | 1 枚捨てる (山札 → 捨札) | 不要 |
| `cdrm_drop_ab` | 全部捨てる | 不要 |
| `cdrm_drop_c1` | 指定位置から 1 枚捨てる | 元 location 必須 |
| `cdrm_donate_1t` | 相手に渡す (手札 → 相手手札) | 相手 PID 必須 |
| `cdrm_back_1b` | 1 枚山札に戻す | 不要 |
| `cdrm_back_ab` | 全部山札に戻す | 不要 |
| `cdrm_back_c1` | 指定位置から 1 枚山札に戻す | 元 location 必須 |
| `cdrm_shuffle` | 山札 or 捨札をシャッフル | `card_id` に `"card_stock"` or `"discard_stock"` |
| `cdrm_public` | 全員公開 | 不要 |
| `cdrm_private` | 自分のみ公開 | 不要 |
| `cdrm_hide` | 全員非公開 | 不要 |
| `cdrm_front` | 回転 0 度 | 不要 |
| `cdrm_right` | 回転 90 度 | 不要 |
| `cdrm_left` | 回転 270 度 | 不要 |
| `cdrm_reverse` | 回転 180 度 | 不要 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `cardset_no` | `int` | 入力そのまま |
| `event` | `string` | 入力そのまま |
| `card_id` | `string` | 入力そのまま |
| `param` | `?string` | 入力 (空なら null) |
| `base_card` | `?object` | 既存 putcardevent の内部処理結果 (`{l, v, d, z, nm}` 等、操作されたカード情報) |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: unknown event / card_id 形式不正 / 必要な param なし
- `404 deck_not_found`: 該当 cardset が ルーム にない
- `409 card_action_failed`: event が失敗 (カード不在、位置違い、変化なし 等、`detail.event`, `detail.card_id`, `detail.param`)

### 副作用
- `data.xml` 更新 (既存 exe/putcardevent.php と同じ関数呼出)
- `events.sqlite` に `card_event` INSERT

### 発火イベント
- `card_event`

---

## #34 GET /rooms/{room_id}/mapchip

ルームのマップチップ画像 URL と、サイドカー JSON メタを一括取得する。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `image_url` | `string` | マップチップ画像 URL |
| `image_path_local` | `?string` | サーバ側ローカル path (本ドメイン内の場合のみ、デバッグ用) |
| `metadata` | `?object` | サイドカー JSON の中身 (同名 `.json` の内容、無ければ null) |
| `source` | `enum<"room"\|"default">` | `data.xml.game_mapchip` が設定済なら `"room"`、デフォルト使用なら `"default"` |

### 主なエラー
- `404 mapchip_not_configured`: ルーム設定もサーバ `URL_DEFAULT_MAPCHIP` もない

### サイドカー JSON の制約
- 画像と同じディレクトリ・同じベース名の `.json` ファイル
- 読取可能で 1MB 以内
- JSON パース可能

---

## #35 GET /rooms/{room_id}/map

ルームの背景 + マップチップ + 寸法 + サイドカー JSON メタを一括取得する。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `board.background_url` | `?string` | 背景画像 URL (未設定時 null) |
| `board.background_path_local` | `?string` | ローカル path |
| `board.metadata` | `?object` | 背景画像のサイドカー JSON (`kind=mapsheet` 想定) |
| `board.board_width` | `int` | `game_boardwidth` (既定 17) |
| `board.board_height` | `int` | `game_boardheight` (既定 20) |
| `board.cell_px` | `int` | `game_grid` (既定 32) |
| `mapchip.image_url` | `?string` | マップチップ URL (`URL_DEFAULT_MAPCHIP` もなければ null) |
| `mapchip.image_path_local` | `?string` | ローカル path |
| `mapchip.metadata` | `?object` | マップチップのサイドカー JSON |
| `mapchip.source` | `enum<"room"\|"default">` | `data.xml.game_mapchip` が設定済か否か |

---

## #36 GET /rooms/{room_id}/map/cell?x=N&y=M

指定セル `(x, y)` が属する `regions` と、そのセル上にある `features` をマップシート (背景画像のサイドカー JSON) から検索する。

### クエリパラメータ

| 名前 | 型 | 必須 | 制約 | 説明 |
|---|---|---|---|---|
| `x` | `int` | ○ | 0〜999 | グリッド X 座標 |
| `y` | `int` | ○ | 0〜999 | グリッド Y 座標 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `cell` | `object{x:int, y:int}` | 入力そのまま |
| `in_bounds` | `bool` | マップシートの `grid_width`/`grid_height` 内か (未指定ならいつも true) |
| `regions` | `array<object>` | そのセルを含む region (サイドカー JSON の `regions[]` の中身を返却) |
| `features` | `array<object>` | そのセル上にある feature (`cell:[x,y]` 一致) |

### region マッチング規則
1. `region.cells[]` に `[x, y]` が含まれるか (優先)
2. `region.bounds` (`{x, y, w, h}`) の矩形内にあるか

### 主なエラー
- `400 validation_error`: x/y 未指定 or 非数値 or 負 or 1000 以上
- `404 mapsheet_not_available`: ルームに背景画像が設定されていない / 画像が外部 URL でローカル解決不能 / サイドカー JSON なし
- `422 wrong_sidecar_kind`: サイドカーの `kind` が `mapsheet` でない (`detail.actual_kind` 返却)

---

## #37 PUT /rooms/{room_id}/sidecar?image=<url_or_path>

指定画像のサイドカー JSON を全置換する (feature.locked 等の状態更新用途)。

### 認証
- Bearer `write` or `pl_proxy` + ルーム一致

### クエリパラメータ

| 名前 | 型 | 必須 | 説明 |
|---|---|---|---|
| `image` | `string` | ○ | 対象画像の URL or 相対パス (1024 文字以内)。`ai_gm_resolve_image_path` で `DIR_ROOT` 配下のファイルに解決 |

### リクエストボディ
任意の JSON オブジェクト。以下のフィールドは特殊:

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `format_version` | `int` | ○ | サイドカー形式バージョン |
| `kind` | `string` | ○ | `"mapsheet"` / `"mapchip"` 等 |
| `image` | `string` | 自動上書き | 実ファイル名で強制上書きされる (改ざん防止) |

その他のフィールド (`regions`, `features`, etc.) は `kind` の仕様に従う。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `metadata_written` | `string` | 書いたサイドカー JSON ファイル名 (例 `"mc_1.json"`) |
| `image` | `string` | 対象画像ファイル名 |
| `bytes` | `int` | 書込バイト数 |
| `kind` | `string` | サイドカーの `kind` |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `image` 未指定 / 長さ超過 / JSON ボディ無効 / `format_version` or `kind` 欠落
- `403 forbidden`: 画像が `DIR_ROOT` 外 / 他ルームの画像
- `404 image_not_found`: 画像が解決不能 or 存在しない
- `413 metadata_too_large`: JSON が 1MB 超
- `500 write_failed`: ファイル書込失敗

### セキュリティ
- `realpath` で `DIR_ROOT` 配下チェック
- ルーム外画像 (`/images/...` 等共有画像) は書換可、他ルームの画像 (`r/n/<other>/`) は `403`

### 副作用
- 同ベース名の `.json` を atomic に書込 (tmp → rename)
- `events.sqlite` に `sidecar_updated` INSERT

---

## #38 POST /rooms/{room_id}/roll-requests

PL への判定依頼を発行する (バッジ表示、GM が PL にダイス振らせる)。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `label` | `string` | ○ | 判定名 (1〜100 文字、`"敵の回避"` 等) |
| `target_participant_id` | `?string` | **どちらか必須** | 対象 PL |
| `target_character_id` | `?string` | **どちらか必須** | 対象キャラ (participant 側と両方指定も可) |
| `description` | `?string` | 任意 | 補足説明 (2000 文字以内) |
| `command_template` | `?string` | 任意 | 推奨コマンド (`"1D20+DEX"` 等、200 文字以内。プレースホルダは将来実装) |
| `target_value` | `?int` | 任意 | 目標値 |

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `req_id` | `string` | `rr<12hex>` 形式の要求 ID |
| `target_participant_id` | `?string` | 入力そのまま |
| `target_character_id` | `?string` | 入力そのまま |
| `label` | `string` | 入力そのまま |
| `description` | `?string` | 入力そのまま |
| `command_template` | `?string` | 入力そのまま |
| `target_value` | `?int` | 入力そのまま |
| `status` | `string` | 常に `"pending"` |
| `created_at` | `ISO8601` | 作成時刻 |
| `created_by` | `string` | actor (`ai_gm:<token_id>` or `user:<pid>`) |
| `answered_at` / `answered_by` / `answer_text` / `answer_dice_id` / `answer_success` | null | 未応答 |
| `canceled_at` / `canceled_by` / `cancel_reason` | null | 未取消 |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `label` 空/長さ超過、`target_*` 両方空、`description`/`command_template` 長さ超過

### 副作用
- `history.sqlite.roll_requests` に INSERT
- `events.sqlite` に `roll_requested` INSERT

### 発火イベント
- `roll_requested`

---

## #39 GET /rooms/{room_id}/roll-requests

判定要求一覧を取得する (フィルタ可)。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### クエリパラメータ

| 名前 | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `status` | `?enum<"pending"\|"answered"\|"canceled">` | 任意 | 全件 | ステータスフィルタ |
| `target_participant_id` | `?string` | 任意 | - | 対象 PL フィルタ |
| `target_character_id` | `?string` | 任意 | - | 対象キャラフィルタ |
| `limit` | `int` | 任意 | 100 | 1〜500、範囲外はクランプ |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `roll_requests` | `array<object>` | #38 と同じスキーマの配列 (作成日時降順) |
| `count` | `int` | 件数 |

---

## #40 GET /rooms/{room_id}/roll-requests/{req_id}

判定要求 1 件を取得する。

### パスパラメータ

| 名前 | 型 |
|---|---|
| `req_id` | `string` |

### レスポンス `200 OK`
#38 と同じスキーマ (1 件)。

### 主なエラー
- `404 not_found`: 要求が見つからない

---

## #41 POST /rooms/{room_id}/roll-requests/{req_id}/answer

GM が PL のダイス結果を確認して回答を記録し、`pending` → `answered` に遷移させる。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `answer_text` | `string` | ○ | 回答文字列 (1〜500 文字、例 `"15 (大成功)"`) |
| `answer_success` | `?bool` | 任意 | 成功判定 |
| `answer_dice_id` | `?string` | 任意 | 対応ダイス結果の dice_id (空文字は null 扱い) |

### レスポンス `200 OK`
#38 と同じスキーマ (ただし `status` が `"answered"` に更新、`answered_at`/`answered_by`/`answer_*` が設定)。

### 主なエラー
- `400 validation_error`: `answer_text` 空 / 500 文字超
- `404 not_found`: 要求が見つからない
- `409 invalid_state`: 要求がすでに `answered` or `canceled` (`detail.status` 返却)

### 副作用
- `history.sqlite.roll_requests` 更新
- `events.sqlite` に `roll_answered` INSERT

---

## #42 POST /rooms/{room_id}/roll-requests/{req_id}/cancel

判定要求を取り下げる (GM 操作)。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `reason` | `?string` | 任意 | キャンセル理由 (200 文字以内) |

### レスポンス `200 OK`
#38 と同じスキーマ (`status` が `"canceled"` に更新、`canceled_at`/`canceled_by`/`cancel_reason` 設定)。

### 主なエラー
- `400 validation_error`: `reason` 長さ超過
- `404 not_found`: 要求なし
- `409 invalid_state`: すでに `answered` or `canceled`

### 発火イベント
- `roll_request_canceled`

---

## #43 GET /rooms/{room_id}/chapter

現在の章 (アドリブ場面マーカー) を取得する。設定なしなら `chapter: null`。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK` (章あり)

| フィールド | 型 | 説明 |
|---|---|---|
| `chapter.chapter_id` | `string` | `ch<8hex>` 形式 |
| `chapter.title` | `string` | タイトル |
| `chapter.summary` | `?string` | 説明 |
| `chapter.started_at` | `ISO8601` | 設定時刻 |
| `chapter.started_by` | `string` | actor |
| `version` | `int` | gm_store 内 version (更新ごとに +1) |
| `updated_at` | `ISO8601` | gm_store 更新時刻 |

### レスポンス `200 OK` (章なし)
```json
{"chapter": null, "version": 0}
```

---

## #44 POST /rooms/{room_id}/chapter

現在の章を宣言する (既存の章があれば上書き)。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `title` | `string` | ○ | 1〜100 文字 |
| `summary` | `?string` | 任意 | 2000 文字以内 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `chapter` | `object` | #43 の `chapter` と同じ (新規設定された内容) |
| `version` | `int` | 新 version |
| `seq` | `?int` | events.sqlite seq |

### 主なエラー
- `400 validation_error`: `title` 空 / 長さ超過

### 副作用
- `gm_store.sqlite.kv["chapter:current"]` に UPSERT (`version++`)
- `events.sqlite` に `chapter_changed` INSERT

### 発火イベント
- `chapter_changed`

---

## #45 DELETE /rooms/{room_id}/chapter

現在の章をクリアする。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `cleared` | `bool` | 実際に削除されたか (既に空なら false、冪等応答) |
| `seq` | `?int` | 削除があった場合のみ events seq、空なら null |

### 副作用
- `gm_store.sqlite.kv["chapter:current"]` 削除
- 削除があった場合のみ `events.sqlite` に `chapter_cleared` INSERT

### 発火イベント
- `chapter_cleared` (空の場合は非発火)

---

## Phase 2 完了判定

- [x] #20 POST /messages
- [x] #21 POST /dice
- [x] #22 GET /dice/{dice_id}
- [x] #23 POST /characters/{id}/counters
- [x] #24 GET /characters/{id}/tags
- [x] #25 POST /characters/{id}/tags
- [x] #26 PATCH /characters/{id}/detail
- [x] #27 POST /characters/{id}/stand
- [x] #28 POST /characters/{id}/image
- [x] #29 POST /board/background
- [x] #30 GET /decks
- [x] #31 GET /decks/{n}
- [x] #32 GET /decks/{n}/cards
- [x] #33 POST /decks/{n}/actions
- [x] #34 GET /mapchip
- [x] #35 GET /map
- [x] #36 GET /map/cell
- [x] #37 PUT /sidecar
- [x] #38 POST /roll-requests
- [x] #39 GET /roll-requests
- [x] #40 GET /roll-requests/{req_id}
- [x] #41 POST /roll-requests/{req_id}/answer
- [x] #42 POST /roll-requests/{req_id}/cancel
- [x] #43 GET /chapter
- [x] #44 POST /chapter
- [x] #45 DELETE /chapter

**実装詳細化済み: 26 エンドポイント / 当 Phase 範囲 26 本中 (100%)**

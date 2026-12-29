# エンドポイント詳細 Phase 1 (#1-21)

本ファイルは [README.md](README.md) の Phase 5 で統合予定の作業用素材です (エンドポイント #1〜#21 の詳細仕様)。

対象:
- ユーティリティ 2 本 (`/ping`, `/authed-ping`)
- リソース 7 本 (`/resources/*`)
- ホスト 6 本 (`/host/rooms/{room_id}/*`)
- gm-status 2 本
- ルーム状態・読取 4 本 (state / messages 2本 / dice POST)

型表記:
- `string`, `int`, `float`, `bool`, `null` は JSON 標準
- `ISO8601` = 例 `"2026-12-29T07:00:00+09:00"`
- `array<T>` = T の配列
- `object{k:T}` = オブジェクト
- `enum<A|B|C>` = 文字列リテラル
- `?T` = null 許容

---

## #1 GET /ping

ヘルスチェック (認証不要)。

### 認証
- 不要

### リクエスト
- パスパラメータ / クエリ / ボディ: なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `status` | `string` | 常に `"ok"` |
| `time` | `ISO8601` | サーバ現在時刻 |
| `service` | `string` | 常に `"onsenroom-ai-gm-api"` |
| `version` | `?string` | `APP_VERSION` (例 `"1.6.0"`)。未定義時は `null` |

### エラー
- `503 service_unavailable`: `AI_GM_RUNTIME_ENABLED=false` の環境 (全エンドポイント共通)

### curl 例
```bash
curl https://trpgonsenroom.com/api/v1/ping
```
```json
{"status":"ok","time":"2026-12-29T07:00:00+09:00","service":"onsenroom-ai-gm-api","version":"1.6.0"}
```

---

## #2 GET /authed-ping

Bearer トークン疎通確認。

### 認証
- Bearer スコープ: `read`

### リクエスト
- パスパラメータ / クエリ / ボディ: なし
- ヘッダ: `Authorization: Bearer <token>`

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `status` | `string` | 常に `"ok"` |
| `authenticated_as.token_id` | `string` | 認証済みトークン ID (16 hex) |
| `authenticated_as.room_id` | `string` | トークンが紐づくルーム ID |
| `authenticated_as.scopes` | `array<string>` | 付与スコープ (`read`, `write`, `gm_store`, `pl_proxy`, `app` のサブセット) |
| `time` | `ISO8601` | サーバ現在時刻 |

### エラー
- `401 unauthorized`: Bearer ヘッダなし/不正形式/未登録/失効/期限切れ

### curl 例
```bash
curl -H "Authorization: Bearer $TOKEN" https://trpgonsenroom.com/api/v1/authed-ping
```

---

## #3-9 リソース API 共通仕様

ルーム非依存で公開リスト類を返す 7 エンドポイント。

- **認証**: Bearer `read` スコープ。トークンのルーム ID は検証しない (どのトークンでも取れる)
- **キャッシュ**: `Cache-Control: public, max-age=86400` (24h、`/resources/rooms` のみ `60`)
- **主なエラー**: `401 unauthorized` (Bearer 無し/無効)、`404 not_found` (リソースファイル無し)

---

## #3 GET /resources/dicebots

BCDice のダイスボット一覧 (公式/コミュニティ製) を返す。

### リクエスト
- なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `dicebots` | `array<object>` | ダイスボット配列 |
| `dicebots[].key` | `string` | 内部キー (例 `"bac_Cthulhu7th"`、`bac_` prefix は BCDice 連携用) |
| `dicebots[].name` | `string` | 表示名 (例 `"クトゥルフ神話TRPG 第7版"`) |
| `dicebots[].system_id` | `string` | TRPG システム ID (例 `"g270"`、`/resources/trpg-systems` の `id` と対応) |
| `total` | `int` | 件数 (例 243) |

### curl 例
```bash
curl -H "Authorization: Bearer $TOKEN" https://trpgonsenroom.com/api/v1/resources/dicebots
```

---

## #4 GET /resources/trpg-systems

TRPG システムの ID → 名称対応表。

### リクエスト
- なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `systems` | `array<object>` | システム配列 |
| `systems[].id` | `string` | システム ID (例 `"g270"`) |
| `systems[].name` | `string` | 名称 (例 `"クトゥルフ神話TRPG 第7版"`) |
| `total` | `int` | 件数 (例 530) |

---

## #5 GET /resources/backgrounds

ルーム背景として選択可能な画像 URL 一覧。

### リクエスト
- なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `items` | `array<object>` | 画像配列 |
| `items[].url` | `string` | 画像 URL |
| `items[].label` | `string` | ラベル (例 `"森"`)、空の場合あり |
| `total` | `int` | 件数 |
| `notice` | `?string` | 著作権注意書き (TXT 内 `#` コメント行の集約、無ければ null) |

---

## #6 GET /resources/music

BGM として選択可能な音源 URL 一覧。

### レスポンス `200 OK`
- `/resources/backgrounds` と同じ構造 (`items[].url`, `items[].label`, `total`, `notice`)

---

## #7 GET /resources/chessmen

ボードに配置可能なコマ画像一覧 (ラベル付き)。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `chessmen` | `array<object>` | コマ配列 |
| `chessmen[].image_url` | `string` | 画像 URL |
| `chessmen[].token_id_prefix` | `string` | コマ作成時に使う ID prefix |
| `chessmen[].group` | `string` | タグ分類 (例 `"トランプ"`) |
| `chessmen[].width_px` | `int` | ピクセル幅 |
| `chessmen[].height_px` | `int` | ピクセル高さ |
| `chessmen[].offset_x` | `int` | 配置オフセット X |
| `chessmen[].offset_y` | `int` | 配置オフセット Y |
| `chessmen[].category` | `string` | カテゴリ名 |
| `chessmen[].label` | `string` | 表示名 (例 `"ハート♥"`)、v1.6.0 で 290 件充填済 |
| `total` | `int` | 件数 (例 306) |
| `notice` | `?string` | 著作権注意書き |

---

## #8 GET /resources/cardsets

公式配布のカードセット XML 一覧 (トランプ, タロット 等)。

### レスポンス `200 OK`
- `/resources/backgrounds` と同じ構造 (`items[].url`, `items[].label`, `total`, `notice`)

---

## #9 GET /resources/rooms

本ルームサーバの全ルーム一覧 (ロビー/ラウンジ用途)。v1.6.0 新規。

### 認証
- Bearer `read`

### リクエスト
- なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `server` | `string` | サーバドメイン (`THIS_DOMAIN`、例 `"trpgonsenroom.com"`) |
| `stime` | `int` | 取得時刻 (Unix 秒) |
| `load_avg` | `?float` | サーバ CPU 負荷 (%)、取得失敗時 null |
| `num_of_player` | `int` | 全ルーム合計の現在接続中プレイヤー数 |
| `player_capacity` | `?int` | サーバ収容上限 (`PLAYER_CAPACITY` 定数) |
| `total` | `int` | ルーム件数 |
| `rooms` | `array<object>` | ルーム配列 |
| `rooms[].id` | `string` | ルーム ID (ハッシュ) |
| `rooms[].server` | `string` | ルームが所属するサーバドメイン |
| `rooms[].name` | `string` | ルーム名 |
| `rooms[].creater` | `string` | 作成者 participant_id |
| `rooms[].password_flag` | `int` | 0 = パスワードなし、1 = あり (**平文パスワードは返さない**) |
| `rooms[].tour_flag` | `int` | 0 = 見学可、1 = 見学不可 |
| `rooms[].parties` | `int` | 参加者人数 |
| `rooms[].visitors` | `int` | 見学者人数 |
| `rooms[].dicebot` | `string` | 既定ダイスボット key (例 `"bac_DiceBot"`) |
| `rooms[].created_time` | `int` | 作成時刻 (Unix 秒) |
| `rooms[].update_time` | `int` | 最終更新時刻 (Unix 秒) |
| `rooms[].expiration_time` | `int` | 有効期限 (Unix 秒) |
| `rooms[].ssl_flag` | `int` | 0 = http, 1 = https |

### キャッシュ
- `Cache-Control: public, max-age=60` (他の `/resources/*` より短い。ルーム状態は頻繁に変わるため)

### 秘匿
- `password` 平文と `creater_ip` は常に除外

### curl 例
```bash
curl -H "Authorization: Bearer $TOKEN" https://trpgonsenroom.com/api/v1/resources/rooms
```

---

## ホスト操作 (#10-15) 共通仕様

ホスト操作は **ブラウザからの Cookie セッション認証** を使用し、通常の Bearer 認証とは別経路。
API クライアント (bot / AI GM) がこれらを直接叩くことは想定していない。ホスト UI (ブラウザ上の AI GM パネル) の裏側として機能する。

- **認証**: `PHPSESSID` Cookie、ホスト判定 (`ai_gm_require_host`)
- **主なエラー**:
  - `401 unauthorized`: セッション無し/無効
  - `403 forbidden`: 当該ルームのホストでない
  - `404 not_found`: ルーム不在

---

## #10 POST /host/rooms/{room_id}/enable-ai-gm

ルームで API 連携を有効化 or 無効化する。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `enabled` | `bool` | ○ | `true` で有効化、`false` で無効化 |

### レスポンス `200 OK` (有効化成功 or 無効化) / `202 Accepted` (全 PL 同意待ち)

| フィールド | 型 | 説明 |
|---|---|---|
| `ok` (無効化時) | `bool` | 常に `true` |
| `ai_gm_enabled` | `bool` | 最終状態 |
| `status` (有効化時) | `enum<"enabled"\|"awaiting_consent">` | 有効化成功 or 同意待ち |
| `pending_consents` (有効化時) | `array<string>` | 未応答の participant_id 一覧 |
| `consents` (有効化時) | `object{participant_id: {status, requested_at, responded_at?, as_host?}}` | 全 PL の同意状況 |
| `migration` | `?object` | 有効化/無効化時の XML マイグレーション結果 (秘匿本文除去/復元など) |

### 副作用
- `meta.sqlite.rooms` の `ai_gm_enabled` / `pl_consents_json` を更新
- 無効化時: 稼働中の全トークンを `revoked_at` 設定
- `audit_log` に `ai_gm_enable_request` / `ai_gm_disabled` を記録

### 歴史的名称
- エンドポイント名 `enable-ai-gm` は AI GM 連携初期設計の名残。実際は「ルーム操作 API 全般の有効化トグル」

---

## #11 POST /host/rooms/{room_id}/tokens

Bearer トークン発行。平文トークンはこの応答の中でだけ返される (DB には記録なし)。

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `scopes` | `array<string>` | 任意 | `["read","write","gm_store"]` | 付与するスコープ。`read`, `write`, `gm_store`, `pl_proxy`, `app` の部分集合 |
| `ttl_hours` | `int` | 任意 | `AI_GM_TOKEN_TTL_HOURS` | 有効期限 (時間)。上限 `AI_GM_TOKEN_MAX_TTL_HOURS` |
| `label` | `?string` | 任意 | `null` | 管理用ラベル (100 文字まで。超過時は自動切詰) |
| `as_participant_id` | `?string` | **`pl_proxy` 含む場合必須** | `null` | PL 本人代行対象の participant_id |

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `token_id` | `string` | トークン識別子 (32 hex)。失効時に指定 |
| `token` | `string` | 平文 Bearer トークン (64 hex)。**応答以外に平文は出てこない。安全に保管すること** |
| `scopes` | `array<string>` | 確定スコープ |
| `expires_at` | `ISO8601` | 有効期限 |
| `label` | `?string` | 設定ラベル |

### 主なエラー
- `409 ai_gm_not_enabled`: ルームが未有効化
- `400 validation_error`: 無効スコープ / `ttl_hours` 範囲外 / `pl_proxy` に `as_participant_id` 無し / `as_participant_id` 形式不正

### 副作用
- `meta.sqlite.tokens` に挿入
- `audit_log` に `token_issued` 記録 (発行者 / 対象 / スコープ / 期限)

---

## #12 GET /host/rooms/{room_id}/tokens

発行済みトークン一覧 (平文は返らない)。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `tokens` | `array<object>` | トークン配列 (作成日時降順) |
| `tokens[].token_id` | `string` | トークン ID |
| `tokens[].scopes` | `string` | CSV (例 `"read,write"`) |
| `tokens[].label` | `?string` | 管理ラベル |
| `tokens[].expires_at` | `ISO8601` | 有効期限 |
| `tokens[].created_at` | `ISO8601` | 発行日時 |
| `tokens[].revoked_at` | `?ISO8601` | 失効日時 (null なら有効) |
| `tokens[].last_used_at` | `?ISO8601` | 直近使用日時 (未使用なら null) |

---

## #13 DELETE /host/rooms/{room_id}/tokens/{token_id}

トークン失効。

### パスパラメータ

| 名前 | 型 | 説明 |
|---|---|---|
| `token_id` | `string` | `GET /host/rooms/{room_id}/tokens` の `tokens[].token_id` |

### レスポンス
- `204 No Content` (成功)

### エラー
- `404 not_found`: トークン未登録 or 既に失効済み

### 副作用
- `tokens.revoked_at` に現在時刻を設定
- `audit_log` に `token_revoked`

---

## #14 POST /host/rooms/{room_id}/gm-pause

API 経由の書込操作を一時停止 / 再開 (ホスト UI 手動操作は影響なし)。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `paused` | `bool` | ○ | `true` で停止、`false` で再開 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `ok` | `bool` | 常に `true` |
| `paused` | `bool` | 新状態 |

### 副作用
- `meta.sqlite.rooms.ai_gm_paused` 更新
- `events.sqlite` に `gm_status_changed` イベント追加
- 停止中は書込系 API が `423 gm_paused` を返す (例外: `GET` 全般 / `POST /gm-status` / `GET|POST|DELETE /safety-pause` は常に許可)
- `audit_log` に `ai_gm_paused` or `ai_gm_resumed`

### 歴史的名称
- `gm-pause` は AI GM 初期設計名。「API 書込ロック」の意味

---

## #15 GET /host/rooms/{room_id}/audit-log?since=ISO8601&limit=N

監査ログ取得 (トークン発行・失効、有効化、停止 等)。

### クエリパラメータ

| 名前 | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `since` | `?ISO8601` | 任意 | - | 指定時刻以降のみ返す |
| `limit` | `int` | 任意 | 100 | 最大件数 (1-1000、範囲外は 100 に戻す) |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `entries` | `array<object>` | ログ配列 (occurred_at 降順) |
| `entries[].id` | `int` | シーケンシャル ID |
| `entries[].room_id` | `string` | ルーム ID |
| `entries[].token_id` | `?string` | 関連トークン ID (ない場合 null) |
| `entries[].occurred_at` | `ISO8601` | 発生時刻 |
| `entries[].action` | `string` | アクション名 (例 `"token_issued"`, `"ai_gm_enabled"`) |
| `entries[].detail` | `?object` | アクション固有の詳細オブジェクト (JSON パース済) |

### 主なアクション一覧
- `ai_gm_enable_request`, `ai_gm_disabled`
- `token_issued`, `token_revoked`
- `ai_gm_paused`, `ai_gm_resumed`

---

## gm-status (#16-17) 共通仕様

AI GM / 連携プログラムが「今何をしているか」を報告・取得するためのエンドポイント。

- **認証**: Bearer (`read` for GET, `write` for POST)
- **一時停止例外**: `POST /gm-status` は停止中でも書込許可 (ホワイトリスト)。これにより停止理由の報告が可能

---

## #16 GET /rooms/{room_id}/gm-status

### 認証
- Bearer `read` + トークンの `room_id` 一致

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `status` | `enum<"idle"\|"thinking"\|"paused"\|"error">` | 現状 |
| `message` | `?string` | ステータス補足 (任意) |
| `updated_at` | `?ISO8601` | `rooms.updated_at` (ルーム未登録なら null) |

### 動作
- `meta.sqlite.rooms.ai_gm_paused=1` なら `status="paused"`
- `events.sqlite` の直近 `gm_status_changed` payload から status/message を優先取得

### エラー
- `403 forbidden_scope`: トークンのルームが対象ルームと一致しない

---

## #17 POST /rooms/{room_id}/gm-status

### 認証
- Bearer `write` + トークンの `room_id` 一致
- **一時停止中も許可** (Q-008-1 ホワイトリスト)

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `status` | `enum<"idle"\|"thinking"\|"paused"\|"error">` | ○ | 状態 |
| `message` | `?string` | 任意 | 補足メッセージ |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `ok` | `bool` | 常に `true` |
| `status` | `string` | 送信した status をそのまま返す |
| `message` | `?string` | 送信した message をそのまま返す |
| `seq` | `?int` | `events.sqlite` に挿入された行の seq (INSERT 失敗時 null) |
| `updated_at` | `ISO8601` | 記録時刻 |

### 副作用
- `events.sqlite` に `gm_status_changed` 挿入 (payload: `{status, message, by_token_id}`)
- レート制限: write バケット

### 主なエラー
- `400 validation_error`: 無効 `status` or `message` が string/null でない
- `403 forbidden_scope`: トークンのルーム不一致

---

## #18 GET /rooms/{room_id}/state

ルームのスナップショット取得 (入室時に 1 回取り、以降は `/events` で差分追跡するのが基本パターン)。

### 認証
- Bearer `read` + トークンの `room_id` 一致 + レート制限 (read)

### パスパラメータ

| 名前 | 型 | 制約 |
|---|---|---|
| `room_id` | `string` | `^[a-zA-Z0-9_-]+$` |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `room_id` | `string` | ルーム ID |
| `room_name` | `string` | ルーム表示名 |
| `system` | `string` | 既定ダイスボット key (例 `"bac_DiceBot"`) |
| `current_seq` | `int` | `events.sqlite` の MAX(seq)。差分ポーリング開始点に使う |
| `participants` | `array<object>` | 参加者配列 |
| `participants[].participant_id` | `string` | ID |
| `participants[].nickname` | `string` | ニックネーム |
| `participants[].role` | `enum<"host"\|"player"\|"observer">` | 権限 |
| `participants[].online` | `bool` | `login_players` に名前があれば true |
| `participants[].last_active_at` | `?ISO8601` | 最終活動時刻 |
| `scene.name` | `null` | 現状未実装 (Phase 3+) |
| `scene.background_url` | `?string` | ボード背景 URL |
| `scene.bgm.url` | `?string` | BGM URL |
| `scene.bgm.playing` | `bool` | 再生中か |
| `counters` | `array` | 現状 `[]` 固定 (ルーム共通カウンターは未実装) |
| `ai_gm_enabled` | `bool` | API 連携が有効化されているか |
| `ai_gm_paused` | `bool` | 書込が一時停止中か |
| `settings_public` | `object` | 現状 `{}` 固定 (将来公開設定用) |

### 主なエラー
- `400 validation_error`: `room_id` 正規表現不一致
- `403 forbidden_scope`: トークンのルーム不一致
- `404 not_found`: ルームディレクトリ不在
- `500 internal_error`: data.xml 読込失敗

### curl 例
```bash
curl -H "Authorization: Bearer $TOKEN" https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/state
```

---

## #19 GET /rooms/{room_id}/messages

チャット取得 (秘匿マスキング付き)。

### 認証
- Bearer `read` (+ `gm_store` スコープがあれば秘匿本文を全復元)

### クエリパラメータ

| 名前 | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `since_seq` | `int` | 任意 | 0 | 指定 seq より後のメッセージのみ返す |
| `channel` | `?enum<"main"\|"chat"\|"observer">` | 任意 | - | 指定時はそのチャネルのみ |
| `limit` | `int` | 任意 | `AI_GM_MESSAGES_DEFAULT_LIMIT` (200) | 1-`AI_GM_MESSAGES_MAX_LIMIT` (1000)、範囲外はデフォルト |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `messages` | `array<object>` | メッセージ配列 (古い順) |
| `messages[].message_id` | `string` | メッセージ ID (`data.xml <content id>`) |
| `messages[].seq` | `?int` | `events.sqlite` の seq。events 未登録なら null |
| `messages[].channel` | `enum<"main"\|"chat"\|"observer">` | チャネル |
| `messages[].author.participant_id` | `null` | 現状未設定 (将来拡張) |
| `messages[].author.character_id` | `null` | 現状未設定 |
| `messages[].author.display_name` | `string` | 発言者表示名 (XML `<author>`) |
| `messages[].text` | `string` | 本文 (秘匿メッセージ は gm_store 無いとヘッダのみ `"pd&xxx "` 形式に削られる) |
| `messages[].visibility.kind` | `enum<"public"\|"plot"\|"secret"\|"whisper">` | 公開範囲 |
| `messages[].visibility.recipients` | `array<string>` | 公開対象 participant_id (public なら空配列) |
| `messages[].occurred_at` | `ISO8601` | 発言時刻 |
| `next_seq` | `int` | 次回 `since_seq` に渡す値 (結果最後の seq、空なら入力 `since_seq`) |
| `has_more` | `bool` | 現状常に `false` (Phase 2 でページング実装予定) |

### 秘匿マスキング規則
- `read` スコープのみ: `text` は プレフィックス (`"pd&xxx "`, `"sd&xxx "`, `"@a&b "`) のみ残して本文削除
- `gm_store` 保有: `secret_comment_list.php` から本文を復元して返す

### curl 例
```bash
curl -H "Authorization: Bearer $TOKEN" \
  "https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/messages?since_seq=0&limit=50&channel=main"
```

---

## #20 POST /rooms/{room_id}/messages

発言を投稿する。

### 認証
- Bearer `write` または `pl_proxy` + トークンの `room_id` 一致

### リクエストボディ

実装側の詳細抽出は Phase 2 ドキュメント (下記「以下 Phase 2 にて続く」) で扱う。

### 注意
- 本エンドポイントの詳細書き出しは Phase 2 に回す (Phase 1 は Host / Resources / gm-status / state / messages GET を優先)

---

## #21 POST /rooms/{room_id}/dice

ダイスロールを実行する。

### 注意
- 本エンドポイントの詳細書き出しは Phase 2 に回す

---

## Phase 1 の範囲について

Phase 1 では以下を優先:
- ユーティリティ 2 本
- リソース API 7 本
- ホスト API 6 本
- gm-status 2 本
- 状態読取 3 本 (state + messages GET + その他)

書込系 (POST /messages, POST /dice 以降) は Phase 2 以降で詳細化。

---

**Phase 1 完了判定**:
- [x] `#1 /ping` 詳細
- [x] `#2 /authed-ping` 詳細
- [x] `#3-9 /resources/*` 詳細 (7 本)
- [x] `#10-15 /host/*` 詳細 (6 本)
- [x] `#16-17 /rooms/{id}/gm-status` 詳細 (2 本)
- [x] `#18 /state` 詳細
- [x] `#19 /messages` GET 詳細
- [ ] `#20 /messages` POST → Phase 2 に移送
- [ ] `#21 /dice` POST → Phase 2 に移送

**実装詳細化済み: 19 エンドポイント / 当 Phase 範囲 21 本中**

(Phase 1 範囲のうち #20-21 は Phase 2 の Dice/Message 書込群と一体で扱った方が読みやすいため、Phase 2 に先送り)

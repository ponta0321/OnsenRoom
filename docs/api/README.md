# オンセンルーム ルーム操作 API リファレンス

本ドキュメントは、オンセンルーム v1.6.0 以降が提供する **REST API (`/api/v1/*`)** の利用者向けリファレンスです。
ホストが発行した Bearer トークンを使って、外部プログラムからルーム内の各種操作 (発言・ダイス・キャラ・コマ・カード・ハンドアウト・イニシアチブ 等) を行えます。

- **OpenAPI 定義**: [openapi.yaml](openapi.yaml) (OAS 3.0.3)
- **API バージョン**: v1
- **アプリバージョン**: v1.6.0 以降
- **プロトコル**: HTTPS JSON API
- **認可**: Bearer トークン (ホストがルーム内 UI で発行)

### 主な利用例

- **AI GM** — LLM エージェントがホストから発行された Bearer トークンでセッションに接続し、GM 役として進行支援する
- **MCP サーバ経由** — Claude Desktop など MCP (Model Context Protocol) クライアントからの操作
- **自作 bot / 自動化スクリプト** — ダイスログ集計、キャラ状態の外部通知、Discord 連携 等
- **別 UI クライアント** — スマホ専用クライアント、アクセシビリティ特化 UI 等

> [!NOTE]
> 本 API は AI GM 用に設計が始まりましたが、設計上の制約から AI 専用になっている部分は無く、任意の外部プログラムから汎用的に利用できます。
> 内部定数名に `AI_GM_` プレフィックスが残っている箇所がありますが、機能上の制限ではありません。

> [!IMPORTANT]
> 本 API はデフォルト無効です。サーバ運用者が明示的に有効化しない限り、`/api/v1/*` はすべて `503 service_unavailable` を返します。

---

## 目次

1. [有効化手順 (サーバ運用者向け)](#1-有効化手順-サーバ運用者向け)
2. [認証とスコープ](#2-認証とスコープ)
3. [エンドポイント一覧](#3-エンドポイント一覧)
4. [共通エラーレスポンス](#4-共通エラーレスポンス)
5. [イベント差分 (seq ベース)](#5-イベント差分-seq-ベース)
6. [ユーティリティ: ping](#6-ユーティリティ-ping)
7. [サンプル (curl)](#7-サンプル-curl)
8. [連携例 (MCP / bot / 別 UI)](#8-連携例)
9. [設計上の注意](#9-設計上の注意)

---

## 1. 有効化手順 (サーバ運用者向け)

### 1-1. PHP 側の有効化

`s/common/const_ai_gm_defaults.php` の以下のフラグを `true` にしてから本体 `const.php` を再読み込み (PHP-FPM 再起動または OPcache クリア)。

```php
define('AI_GM_RUNTIME_ENABLED', true);      // API 本体を有効化
define('AI_GM_DEBUG_LOG', false);           // 障害調査時のみ true (本番常用非推奨)
```

### 1-2. Web サーバ側のルーティング

`/api/v1/*` へのすべてのリクエストを `api/v1/index.php` にファイル透過でルーティングしてください。

**Apache (`.htaccess`)** — 本リポジトリ同梱の `api/v1/.htaccess` で設定済み:

```apache
RewriteEngine On
RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^(.*)$ index.php [QSA,L]
```

**nginx** (例):

```nginx
location /api/v1/ {
    try_files $uri $uri/ /api/v1/index.php?$query_string;
}
```

### 1-3. SQLite の書き込み権限

本 API 有効化時は以下の SQLite DB を作成・書き込みます。親ディレクトリに Web サーバの書込権限が必要です。

- `DB_ROOT/meta.sqlite` — ルーム有効化状態・トークン・監査ログ
- `DB_ROOT/r/<room_id>/events.sqlite` — イベント差分 (seq)
- `DB_ROOT/r/<room_id>/gm_store.sqlite` — GM 専用 KV + ルーム設定

`DB_ROOT` は `const.php` で定義 (デフォルト: ドキュメントルート外の private ディレクトリを推奨)。

### 1-4. ホスト操作による個別ルーム有効化

API が叩けるのは「ホストが明示的に有効化したルーム」のみです。
ホストはルームの「設定」ウィンドウ → 「AI GM」タブ (※ API の UI 窓口。歴史的経緯で名称は AI GM のまま) で、

1. 利用規約の承諾 (ホスト責任で外部プログラムに API 操作を許可することへの同意)
2. **API 連携を有効にする** トグル ON
3. Bearer トークン発行 (スコープ `read` / `write` / `gm_store` を選択、有効期限は 1h / 24h / 7d / 30d)

を順に実施すると、トークンが 1 度だけ平文で表示されます。この文字列を API クライアント側に設定してください。
一度閉じると再表示できません (DB にはハッシュ保存)。

---

## 2. 認証とスコープ

### 2-1. Bearer トークン

全エンドポイントは `Authorization: Bearer <token>` ヘッダを要求します (`/ping` と `/resources/*` を除く)。

```http
GET /api/v1/rooms/{room_id}/state HTTP/1.1
Host: trpgonsenroom.com
Authorization: Bearer <token>
Accept: application/json
```

トークンはルーム単位・スコープ付きで発行されます。別ルームのリソースへはアクセスできません (401/403)。

### 2-2. スコープ一覧

| スコープ | 内容 | 対応エンドポイント例 |
|---|---|---|
| `read` | ルーム状態・イベント・キャラ・コマ・カードの読取。リソース一覧。 | `GET /rooms/{id}/state`, `GET /events`, `GET /characters`, `GET /resources/*` |
| `write` | 発言投稿・ダイス・カウンター・コマ操作・ハンドアウト・イニシアチブ・チャプター等の書込 | `POST /rooms/{id}/messages`, `POST /rooms/{id}/dice`, `PATCH /tokens/{id}` |
| `gm_store` | GM 専用 KV の読み書き (ルーム設定込) | `GET/PUT /rooms/{id}/gm_store/{key}`, `GET/PUT /rooms/{id}/settings` |

`read ⊂ write ⊂ gm_store` の包含関係はありません。クライアントの用途に合わせて複数スコープのトークンを 1 本発行するのが通常の使い方です。

### 2-3. 一時停止 (safety pause / gm-pause) との関係

- **safety pause**: 参加者の誰か 1 人が匿名で発動可能な全セッション停止 (Xカード相当)。発動中は全書込 API が 423 を返す。読取・ホワイトリスト (gm-status, safety-pause 解除) のみ可
- **gm-pause**: ホストが API 経由の書込操作のみを一時停止する操作 (歴史的経緯で名称は gm-pause)。発動中は本 API 経由の書込が 423、ホストからの UI 手動操作は影響なし

---

## 3. エンドポイント一覧

カテゴリ別に抜粋。完全な定義 (リクエスト/レスポンスのスキーマ、エラー例、パラメータ) は [openapi.yaml](openapi.yaml) を参照。

### 3-1. ホスト操作 (Cookie 認証、UI から呼出)

| Method | Path | 用途 |
|---|---|---|
| POST | `/host/rooms/{room_id}/enable-ai-gm` | ルーム単位で API 連携を有効化 (承諾記録。エンドポイント名は歴史的経緯で `enable-ai-gm`) |
| POST | `/host/rooms/{room_id}/tokens` | Bearer トークン発行 |
| GET | `/host/rooms/{room_id}/tokens` | トークン一覧 |
| DELETE | `/host/rooms/{room_id}/tokens/{token_id}` | トークン失効 |
| POST | `/host/rooms/{room_id}/gm-pause` | API 書込の一時停止トグル (ホスト UI 操作は影響なし) |
| GET | `/host/rooms/{room_id}/audit-log` | 監査ログ閲覧 |

### 3-2. リソース (ルーム非依存、Bearer `read`)

| Method | Path | 用途 |
|---|---|---|
| GET | `/resources/dicebots` | BCDice ダイスボット一覧 |
| GET | `/resources/trpg-systems` | TRPG システム一覧 |
| GET | `/resources/backgrounds` | ボード背景画像一覧 |
| GET | `/resources/music` | サーバ提供 BGM 一覧 |
| GET | `/resources/chessmen` | コマ画像一覧 (ラベル付き) |
| GET | `/resources/cardsets` | カードセット一覧 |

### 3-3. 読取 (Bearer `read`)

| Method | Path | 用途 |
|---|---|---|
| GET | `/rooms/{room_id}/state` | ルームのスナップショット (チャット・キャラ・コマ・ボード設定の縮約) |
| GET | `/rooms/{room_id}/events` | seq ベースのイベント差分 (`?since=<seq>`) |
| GET | `/rooms/{room_id}/messages` | 発言一覧 (フィルタ対応) |
| GET | `/rooms/{room_id}/characters` | キャラ一覧 |
| GET | `/rooms/{room_id}/characters/{char_id}` | キャラ詳細 |
| GET | `/rooms/{room_id}/characters/{char_id}/tags` | キャラ任意タグ一覧 |
| GET | `/rooms/{room_id}/board` | ボード状態 (サイズ / 背景 / コマ) |
| GET | `/rooms/{room_id}/map`, `/map/cell`, `/mapchip` | マッピング情報 |
| GET | `/rooms/{room_id}/decks`, `/decks/{deck_id}`, `/decks/{deck_id}/cards` | カード系 |
| GET | `/rooms/{room_id}/dice/{dice_id}` | 過去ダイス結果の取得 |
| GET | `/rooms/{room_id}/gm-status` | API 動作状態 (有効 / pause / safety pause 等) |

### 3-4. 書込: チャット・ダイス (Bearer `write`)

| Method | Path | 用途 |
|---|---|---|
| POST | `/rooms/{room_id}/messages` | 発言投稿 (GM/NPC/キャラ名指定) |
| POST | `/rooms/{room_id}/dice` | ダイス実行 (BCDice 連携) |
| POST | `/rooms/{room_id}/characters/{char_id}/counters` | HP/MP/MMP/MHP + 任意名カウンター変更 |
| POST | `/rooms/{room_id}/characters/{char_id}/tags` | キャラ任意タグ追加/削除 |
| PATCH | `/rooms/{room_id}/characters/{char_id}/detail` | キャラ詳細テキスト更新 |
| POST | `/rooms/{room_id}/characters/{char_id}/stand` | 立ち絵変更 |
| POST | `/rooms/{room_id}/characters/{char_id}/image` | キャラ画像変更 |
| POST | `/rooms/{room_id}/board/background` | ボード背景変更 |

### 3-5. 書込: コマ (Phase 3.1, Bearer `write`)

| Method | Path | 用途 |
|---|---|---|
| POST | `/rooms/{room_id}/tokens` | コマ配置 |
| POST | `/rooms/{room_id}/tokens/{token_id}/move` | コマ移動 |
| PATCH | `/rooms/{room_id}/tokens/{token_id}` | コマ属性更新 (色・サイズ・角度 等) |
| DELETE | `/rooms/{room_id}/tokens/{token_id}` | コマ削除 |

### 3-6. 書込: 判定要求 (Phase 3.4, Bearer `write`)

| Method | Path | 用途 |
|---|---|---|
| POST | `/rooms/{room_id}/roll-requests` | 判定依頼発行 (PL にバッジ表示) |
| GET | `/rooms/{room_id}/roll-requests` | 判定要求一覧 |
| GET | `/rooms/{room_id}/roll-requests/{req_id}` | 単一取得 |
| POST | `/rooms/{room_id}/roll-requests/{req_id}/answer` | PL 応答取り込み |
| POST | `/rooms/{room_id}/roll-requests/{req_id}/cancel` | 取り下げ |

### 3-7. 書込: ハンドアウト (Phase 3.6, Bearer `write`)

| Method | Path | 用途 |
|---|---|---|
| POST | `/rooms/{room_id}/handouts` | ハンドアウト作成 |
| GET | `/rooms/{room_id}/handouts` | 一覧取得 |
| GET | `/rooms/{room_id}/handouts/{ho_id}` | 単一取得 |
| PATCH | `/rooms/{room_id}/handouts/{ho_id}` | 更新 (タイトル・本文・公開範囲等) |
| DELETE | `/rooms/{room_id}/handouts/{ho_id}` | 削除 |
| POST | `/rooms/{room_id}/handouts/{ho_id}/reveal` | 伏せ状態の切替 |

### 3-8. 書込: イニシアチブ (Phase 3.7, Bearer `write`)

| Method | Path | 用途 |
|---|---|---|
| GET | `/rooms/{room_id}/initiative` | 現在のラウンド・順序・アクティブキャラ |
| POST | `/rooms/{room_id}/initiative/set` | キャラ順初期化 (イニ値一括登録) |
| POST | `/rooms/{room_id}/initiative/next-turn` | 次ターン進行 (round++ 含む) |
| POST | `/rooms/{room_id}/initiative/active` | アクティブキャラ切替 |
| POST | `/rooms/{room_id}/initiative/reset` | ラウンドリセット |
| POST | `/rooms/{room_id}/initiative/clear-all` | イニ値全消去 |

### 3-9. 書込: チャプター / 宣言完了 / セーフティ

| Method | Path | 用途 |
|---|---|---|
| GET / POST / DELETE | `/rooms/{room_id}/chapter` | 章 (場面マーカー) (Phase 3.5) |
| GET | `/rooms/{room_id}/declarations` | 宣言完了状態取得 (Phase 3.8) |
| POST | `/rooms/{room_id}/declarations/reset-all` | 宣言一括リセット |
| GET / POST / DELETE | `/rooms/{room_id}/safety-pause` | セーフティ一時停止 (Phase 3.9 Xカード相当、匿名発動・ホスト解除) |

### 3-10. 書込: ボードスロット (Phase 3.1-bis, Bearer `write`)

| Method | Path | 用途 |
|---|---|---|
| POST | `/rooms/{room_id}/board-slots` | 現在のボード状態を名前付きスロットに保存 |
| GET | `/rooms/{room_id}/board-slots` | スロット一覧 |
| GET | `/rooms/{room_id}/board-slots/{slot_id}` | スロット詳細 |
| POST | `/rooms/{room_id}/board-slots/{slot_id}/restore` | スロットからボードを復元 |
| DELETE | `/rooms/{room_id}/board-slots/{slot_id}` | スロット削除 |

### 3-11. GM 専用 KV (Bearer `gm_store`)

| Method | Path | 用途 |
|---|---|---|
| GET | `/rooms/{room_id}/gm_store` | キー検索 (prefix/range) |
| GET | `/rooms/{room_id}/gm_store/{key}` | 値取得 (`If-Match` 対応) |
| PUT | `/rooms/{room_id}/gm_store/{key}` | 値設定 (`If-Match` で楽観ロック) |
| DELETE | `/rooms/{room_id}/gm_store/{key}` | 削除 |
| POST | `/rooms/{room_id}/gm_store/batch` | 複数値のアトミック操作 |
| GET / PUT | `/rooms/{room_id}/settings` | ルーム設定 KV |
| GET / PATCH | `/rooms/{room_id}/room-config` | 動作設定 (タイムアウト等) |
| PUT | `/rooms/{room_id}/sidecar?image=<url>` | 画像サイドカー JSON の後付書換 |

---

## 4. 共通エラーレスポンス

全エラーは JSON で以下のスキーマを返します。

```json
{ "code": "unauthorized", "message": "Invalid or expired token" }
```

| HTTP | code | 典型的な原因 |
|---|---|---|
| 400 | `bad_request` | リクエストパラメータ不正 |
| 401 | `unauthorized` | トークンなし / 無効 / 失効 |
| 403 | `forbidden` | スコープ不足 / 別ルームへのアクセス / API 無効ルーム |
| 404 | `not_found` | エンドポイント / リソース不在 |
| 409 | `conflict` | `If-Match` 不一致 (gm_store 楽観ロック) |
| 423 | `locked` | safety pause 発動中 / gm-pause 発動中 |
| 429 | `rate_limited` | レート制限超過 (ルーム単位) |
| 500 | `internal_error` | サーバ内部エラー |
| 503 | `service_unavailable` | 本 API がサーバ全体で無効 |

全エラーレスポンスには `X-Request-Id` ヘッダが付与されます。障害時はこの ID をサーバ運用者に伝えてください。

---

## 5. イベント差分 (seq ベース)

API クライアントは `/rooms/{id}/events?since=<last_seq>` を一定間隔でポーリングし、新規イベントだけを差分で取得する想定です。

```http
GET /api/v1/rooms/room_abc/events?since=120&limit=50
Authorization: Bearer <token>
```

```json
{
  "events": [
    { "seq": 121, "type": "chat", "ts": "2026-12-29T10:00:00Z", "actor": "testko001", "data": { "text": "...", "author": "..." } },
    { "seq": 122, "type": "dice", "ts": "2026-12-29T10:00:05Z", "actor": "testko001", "data": { "formula": "2D6", "result": 9 } }
  ],
  "next_since": 122,
  "head_seq": 122
}
```

- `seq` は 1 から始まる単調増加 (ルーム内で一意)
- 書込 API 呼出でも対応するイベントが追加される
- `next_since` を次の `since` に渡す

長時間切断された場合は `/rooms/{id}/state` で全体スナップショットを再取得してから `events` に戻るのが安全です。

---

## 6. ユーティリティ: ping

認証不要の疎通確認:

```bash
curl https://trpgonsenroom.com/api/v1/ping
```

```json
{ "status": "ok", "time": "2026-12-29T07:00:00+00:00", "service": "onsenroom-ai-gm-api", "version": "1.6.0" }
```

Bearer 疎通確認:

```bash
curl -H "Authorization: Bearer <token>" https://trpgonsenroom.com/api/v1/authed-ping
```

---

## 7. サンプル (curl)

### 7-1. 発言投稿

```bash
curl -X POST https://trpgonsenroom.com/api/v1/rooms/room_abc/messages \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"text":"街道で盗賊が現れた。", "author":"GM"}'
```

### 7-2. ダイス実行 (BCDice)

```bash
curl -X POST https://trpgonsenroom.com/api/v1/rooms/room_abc/dice \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"system":"Cthulhu7th", "formula":"CCB<=60", "comment":"目星"}'
```

### 7-3. HP 変更

```bash
curl -X POST https://trpgonsenroom.com/api/v1/rooms/room_abc/characters/char_xxx/counters \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"counter":"HP", "delta":-3, "reason":"盗賊の攻撃"}'
```

### 7-4. ハンドアウト作成

```bash
curl -X POST https://trpgonsenroom.com/api/v1/rooms/room_abc/handouts \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"title":"街道の地図", "body":"地図情報...", "owner_participant_id":"testko001", "edit_permission":"owner_only", "hidden":false}'
```

### 7-5. イベントポーリング

```bash
curl -H "Authorization: Bearer $TOKEN" \
  "https://trpgonsenroom.com/api/v1/rooms/room_abc/events?since=0&limit=100"
```

---

## 8. 連携例

### 8-1. MCP サーバ (Claude Desktop など)

MCP (Model Context Protocol) クライアントから本 API を呼ぶ想定のサンプル MCP サーバも公開予定です (別リポジトリ)。
MCP サーバは本 API を Bearer で叩くシンプルなラッパー構造になります:

- `read_rooms_state`, `post_message`, `roll_dice`, `change_hp`, ... などの tool を定義
- 各 tool は上述の REST エンドポイントに対応する HTTP 呼出を行う
- トークンは MCP サーバの環境変数 `ONSENROOM_API_TOKEN` から読む

### 8-2. 自作 bot / 自動化スクリプト

Bearer トークンがあれば任意の言語から呼べます:

- **Node.js**: `fetch` / `axios` で REST 呼出。`events` ポーリングでログ集計
- **Python**: `requests` / `httpx`。ダイス結果を外部 BI に流す、Discord webhook に通知、など
- **GAS / Zapier 等**: 発言トリガ → 外部サービス通知

### 8-3. 別 UI クライアント

スマホ特化 UI、読み上げ対応クライアント、音声入力クライアントなど、既存 Web UI の代替実装も本 API 経由で可能です。

---

## 9. 設計上の注意

### 9-1. ルーム XML が SoT

オンセンルームの既存 UI は `r/n/<room_hash>/data.xml` を Single Source of Truth としてポーリングで同期しています。
本 API の書込はこの XML を更新した上で、イベントを `events.sqlite` に追記する二段構えです。
API クライアントが直接 XML を触ることは想定していません (REST 経由のみ)。

### 9-2. 並列更新

複数クライアントが同時に書込を行うケースは今後の課題です。
現状は gm_store のみ `If-Match` + ETag による楽観ロックに対応しています。
その他の書込 API は last-write-wins です。

### 9-3. レート制限

ルーム単位で書込系に簡易レート制限がかかります (詳細値は実装依存)。
`429 rate_limited` を受け取ったら指数バックオフでリトライしてください。

### 9-4. 監査ログ

ホストは `GET /host/rooms/{room_id}/audit-log` で過去のトークン発行・失効・書込 API 呼出履歴を閲覧できます。
参加者からの通報対応・AI の誤動作検証に活用できます。

---

## 変更履歴

- **1.6.0 (2026-12-29)**: 初版公開 (Phase 1 〜 Phase 3.9 を一括公開)

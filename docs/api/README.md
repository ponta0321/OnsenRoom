# オンセンルーム ルーム操作 API リファレンス

オンセンルーム v1.6.0 以降が提供する **REST API (`/api/v1/*`)** の利用者向けリファレンスです。
ホストが発行した Bearer トークンを使って、外部プログラムからルーム内の各種操作 (発言・ダイス・キャラ・コマ・カード・ハンドアウト・イニシアチブ・ボード・設定 等) を行えます。

- **API バージョン**: v1
- **アプリバージョン**: v1.6.0 以降
- **プロトコル**: HTTPS JSON API
- **認可**: Bearer トークン (ホストがルーム内 UI で発行)
- **OpenAPI 定義**: [openapi.yaml](openapi.yaml) (OAS 3.0.3、機械可読補助)
- **エンドポイント総数**: **88 本** (v1.6.1 で #85 bootstrap-token、v1.3 (2026-12-31) で #86-88 ブロックリスト CRUD を追加)

### 主な利用例

- **AI GM** — LLM エージェントがホストから発行された Bearer トークンでセッションに接続し、GM 役として進行支援する
- **MCP サーバ経由** — Claude Desktop など MCP (Model Context Protocol) クライアントからの操作
- **自作 bot / 自動化スクリプト** — ダイスログ集計、キャラ状態の外部通知、Discord 連携 等
- **別 UI クライアント** — スマホ専用クライアント、読み上げ対応クライアント 等

> [!NOTE]
> 本 API は AI GM 用に設計が始まりましたが、設計上の制約から AI 専用になっている部分は無く、任意の外部プログラムから汎用的に利用できます。内部定数名に `AI_GM_` プレフィックスが残っている箇所がありますが、機能上の制限ではありません。

> [!IMPORTANT]
> 本 API はデフォルト無効です。サーバ運用者が明示的に有効化しない限り、`/api/v1/*` はすべて `503 service_unavailable` を返します。

---

## 目次

1. [クイックスタート (5 分で動かす)](#1-クイックスタート-5-分で動かす)
2. [有効化手順 (サーバ運用者向け)](#2-有効化手順-サーバ運用者向け)
3. [認証とスコープ](#3-認証とスコープ)
4. [全エンドポイント一覧](#4-全エンドポイント一覧)
5. [共通仕様: リクエスト/レスポンス形式](#5-共通仕様-リクエストレスポンス形式)
6. [共通エラーレスポンス](#6-共通エラーレスポンス)
7. [イベント差分 (seq ベース、ロングポーリング対応)](#7-イベント差分-seq-ベースロングポーリング対応)
8. [秘匿マスキングとスコープの関係](#8-秘匿マスキングとスコープの関係)
9. [一時停止 (safety-pause / gm-pause) の影響範囲](#9-一時停止-safety-pause--gm-pause-の影響範囲)
10. [レシピ (ユースケース別の呼出パターン)](#10-レシピ-ユースケース別の呼出パターン)
11. [連携例 (MCP / bot / 別 UI)](#11-連携例-mcp--bot--別-ui)
12. [設計上の注意](#12-設計上の注意)
13. [詳細エンドポイント仕様へのリンク](#13-詳細エンドポイント仕様へのリンク)
14. [変更履歴](#14-変更履歴)

---

## 1. クイックスタート (5 分で動かす)

```bash
# 0. 認証不要の疎通確認
curl https://trpgonsenroom.com/api/v1/ping
# → {"status":"ok", "time":"...", "service":"onsenroom-ai-gm-api", "version":"1.6.0"}

# 1. ホストがブラウザ UI で API を有効化 + トークン発行 (スコープ: read, write, gm_store)
#    発行時に表示される平文トークンを環境変数に保存
export TOKEN='9a4f...'   # 発行時 1 回だけ表示される
export ROOM_ID='abc123def456'  # ホスト UI に表示される

# 1-alt. 代替経路 (v1.6.1+): API 連携が既に有効なルームに、ブラウザ入室済のプレイヤー ID で
#       ドメイン + ルーム名 + パスワード から Bearer を自動取得する (連携アプリ向け、#85)
curl -X POST https://trpgonsenroom.com/api/v1/auth/bootstrap-token \
  -H "Content-Type: application/json" \
  -d '{"room_name":"myroom","room_password":"secretpw","principal_id":"myplayer"}'
# → 201 Created: {"token":"...", "room_id":"...", "scopes":[...]}

# 2. Bearer 疎通確認
curl -H "Authorization: Bearer $TOKEN" https://trpgonsenroom.com/api/v1/authed-ping
# → {"status":"ok", "authenticated_as":{"token_id":"...","room_id":"...","scopes":["read","write","gm_store"]}}

# 3. ルームの現在状態を取得
curl -H "Authorization: Bearer $TOKEN" \
  https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/state

# 4. チャットに発言
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/messages \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"text":"街道で盗賊が現れた。"}'

# 5. ダイスを振る (内部ダイス)
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/dice \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"command":"2d6+3"}'

# 6. 新着イベントを since_seq=0 からポーリング (10 秒待機ロングポーリング)
curl -H "Authorization: Bearer $TOKEN" \
  "https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/events?since_seq=0&wait_seconds=10"
```

ここまで動けば OK。本番利用時は `since_seq` を前回応答の `next_seq` に更新しながら無限ループで差分取得するのが典型パターン ([§10 レシピ](#10-レシピ-ユースケース別の呼出パターン)参照)。

---

## 2. 有効化手順 (サーバ運用者向け)

### 2-1. PHP 側の有効化

`s/common/const_ai_gm_defaults.php` の以下のフラグを `true` にしてから本体 `const.php` を再読み込み (PHP-FPM 再起動または OPcache クリア)。

```php
define('AI_GM_RUNTIME_ENABLED', true);      // API 本体を有効化
define('AI_GM_DEBUG_LOG', false);           // 障害調査時のみ true (本番常用非推奨)
```

### 2-2. Web サーバ側のルーティング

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

### 2-3. SQLite の書き込み権限

本 API 有効化時は以下の SQLite DB を作成・書き込みます。親ディレクトリに Web サーバの書込権限が必要です。

- `DB_ROOT/meta.sqlite` — ルーム有効化状態・トークン・監査ログ
- `DB_ROOT/r/<room_id>/events.sqlite` — イベント差分 (seq, chat_posted/dice_rolled/token_* 等)
- `DB_ROOT/r/<room_id>/gm_store.sqlite` — GM 専用 KV + ルーム設定 + ハンドアウト + ボードスロット
- `DB_ROOT/r/<room_id>/history.sqlite` — ダイス結果履歴 + 判定要求履歴

`DB_ROOT` は `const.php` で定義 (デフォルト: ドキュメントルート外の private ディレクトリを推奨)。

### 2-4. ホスト操作による個別ルーム有効化

API が叩けるのは「ホストが明示的に有効化したルーム」のみです。
ホストはルームの「設定」ウィンドウ → 「AI GM」タブ (※ API の UI 窓口、歴史的経緯で名称は AI GM のまま) で、

1. 利用規約の承諾 (ホスト責任で外部プログラムに API 操作を許可することへの同意)
2. **API 連携を有効にする** トグル ON
3. 全 PL の同意待ち (data.xml 内のプレイヤー全員が同意するまで `202 Accepted`。全員同意後に自動で有効化)
4. Bearer トークン発行 (スコープ選択、有効期限 1h〜30d)

トークンは発行時 1 回だけ平文で表示されます。この文字列を API クライアント側に設定してください。一度閉じると再表示できません (DB にはハッシュ保存)。

---

## 3. 認証とスコープ

### 3-1. Bearer トークン

全エンドポイントは `Authorization: Bearer <token>` ヘッダを要求します (`/ping` と `/resources/*` を除く)。

```http
GET /api/v1/rooms/{room_id}/state HTTP/1.1
Host: trpgonsenroom.com
Authorization: Bearer <token>
Accept: application/json
```

トークンはルーム単位・スコープ付きで発行されます。別ルームのリソースへアクセスすると `403 forbidden_scope`。

### 3-2. スコープ一覧

| スコープ | 内容 | 典型的な対応エンドポイント |
|---|---|---|
| `read` | ルーム状態・イベント・キャラ・コマ・カード・ハンドアウト等の読取 | `GET /state`, `GET /events`, `GET /messages`, `GET /characters`, `GET /board`, `GET /handouts`, `GET /resources/*` 全般 |
| `write` | AI GM 名義での書込 (発言・ダイス・カウンター・コマ・ハンドアウト・イニシアチブ・章 等) | `POST /messages`, `POST /dice`, `POST /counters`, `PATCH /tokens/{id}` |
| `pl_proxy` | PL 本人代行名義での書込 (`issued_by_participant_id` を principal として使う) | `write` と同じエンドポイント群、ただし他人キャラ操作は `403 forbidden_owner` |
| `gm_store` | GM 専用 KV の読み書き + 秘匿情報 (秘匿チャット本文、秘匿コマ、シークレットダイス結果) の復元可視化 | `GET/PUT /gm_store/{key}`, `GET/PUT /settings` |
| `app` | 将来の第三者アプリ用 (現状予約のみ) | - |

複数スコープ併用: `["read","write","gm_store"]` のように複数指定して 1 本のトークンを発行するのが通常。
包含関係はありません (スコープを明示指定したものだけ有効)。

### 3-3. actor 表現

発火イベント (`events.sqlite`) やレスポンスの `created_by` / `revealed_by` 等では、以下の形式で発生者を表現します:

| actor 形式 | 意味 |
|---|---|
| `ai_gm:<token_id>` | `write` スコープのトークン (AI GM 名義) |
| `user:<participant_id>` | `pl_proxy` スコープのトークン、または Cookie 認証 (PL 本人名義) |
| `system` | サーバ内部処理 (ホスト操作連動など) |

### 3-4. `pl_proxy` と他人キャラ

`pl_proxy` スコープのトークンは、トークン発行時に `as_participant_id` で指定した **特定の PL の代理** として振る舞います。
以下の操作で他人所有のキャラを変更しようとすると `403 forbidden_owner`:
- `POST /characters/{char_id}/counters` (他人キャラの HP 変更等)
- `POST /characters/{char_id}/tags` (他人キャラのタグ操作)
- `PATCH /characters/{char_id}/detail` (他人キャラの詳細更新)
- `POST /characters/{char_id}/stand` (他人キャラの立ち絵変更)
- `POST /characters/{char_id}/image` (他人キャラの画像変更)

AI GM Bearer (`write` スコープで `pl_proxy` を含まない) は所有権チェックなしで全キャラを操作できます。

---

## 4. 全エンドポイント一覧

**全 88 本** (v1.6.1 で #85 bootstrap-token、v1.3 で #86-88 ブロック CRUD 追加) を機能別に 11 カテゴリに分類。各行の [#N] リンクから詳細仕様 (Phase 1〜4 の MD) へ飛べます。

### 4-1. ユーティリティ + 認証 (認証不要 / Bearer)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| GET | `/ping` | 不要 | サービス生存確認 — [#1](endpoints-phase1.md#1-get-ping) |
| GET | `/authed-ping` | `read` | Bearer 疎通確認 — [#2](endpoints-phase1.md#2-get-authed-ping) |
| POST | `/auth/bootstrap-token` | 不要 | **ドメイン + ルーム名 + パスワード + プレイヤー ID から Bearer を発行** (v1.6.1 新規) — [#85](endpoints-phase4.md#85-post-authbootstrap-token-v161-追加q-a009-対応) |

### 4-2. リソース (ルーム非依存、Bearer `read`)

| Method | Path | 用途 |
|---|---|---|
| GET | `/resources/dicebots` | BCDice ダイスボット一覧 — [#3](endpoints-phase1.md#3-get-resourcesdicebots) |
| GET | `/resources/trpg-systems` | TRPG システム一覧 — [#4](endpoints-phase1.md#4-get-resourcestrpg-systems) |
| GET | `/resources/backgrounds` | ボード背景画像一覧 — [#5](endpoints-phase1.md#5-get-resourcesbackgrounds) |
| GET | `/resources/music` | サーバ提供 BGM 一覧 — [#6](endpoints-phase1.md#6-get-resourcesmusic) |
| GET | `/resources/chessmen` | コマ画像一覧 (ラベル付き) — [#7](endpoints-phase1.md#7-get-resourceschessmen) |
| GET | `/resources/cardsets` | カードセット一覧 — [#8](endpoints-phase1.md#8-get-resourcescardsets) |
| GET | `/resources/rooms` | 本ルームサーバのルーム一覧 (v1.6.0 新規) — [#9](endpoints-phase1.md#9-get-resourcesrooms) |

### 4-3. ホスト操作 (Cookie 認証、UI から呼出)

| Method | Path | 用途 |
|---|---|---|
| POST | `/host/rooms/{room_id}/enable-ai-gm` | API 連携を有効化 (承諾記録。歴史的名称) — [#10](endpoints-phase1.md#10-post-hostroomsroom_idenable-ai-gm) |
| POST | `/host/rooms/{room_id}/tokens` | Bearer トークン発行 — [#11](endpoints-phase1.md#11-post-hostroomsroom_idtokens) |
| GET | `/host/rooms/{room_id}/tokens` | トークン一覧 — [#12](endpoints-phase1.md#12-get-hostroomsroom_idtokens) |
| DELETE | `/host/rooms/{room_id}/tokens/{token_id}` | トークン失効 — [#13](endpoints-phase1.md#13-delete-hostroomsroom_idtokenstoken_id) |
| POST | `/host/rooms/{room_id}/gm-pause` | API 書込の一時停止トグル — [#14](endpoints-phase1.md#14-post-hostroomsroom_idgm-pause) |
| GET | `/host/rooms/{room_id}/audit-log` | 監査ログ閲覧 — [#15](endpoints-phase1.md#15-get-hostroomsroom_idaudit-logsinceiso8601limitn) |
| GET | `/host/rooms/{room_id}/blocks` | **ブロックリスト一覧** (v1.3 追加) — [#87](endpoints-phase4.md#87-get-hostroomsroom_idblocks-v13-追加ブロックリスト一覧) |
| POST | `/host/rooms/{room_id}/blocks` | **IP/PID/app_id をブロック追加** (v1.3 追加) — [#86](endpoints-phase4.md#86-post-hostroomsroom_idblocks-v13-追加ブロックリスト追加) |
| DELETE | `/host/rooms/{room_id}/blocks/{scope}/{value}` | **ブロック解除** (v1.3 追加) — [#88](endpoints-phase4.md#88-delete-hostroomsroom_idblocksscopevalue-v13-追加ブロック解除) |

### 4-4. API 動作状態 (Bearer)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| GET | `/rooms/{room_id}/gm-status` | `read` | API 動作状態取得 — [#16](endpoints-phase1.md#16-get-roomsroom_idgm-status) |
| POST | `/rooms/{room_id}/gm-status` | `write` | 状態報告 (停止中もホワイトリスト) — [#17](endpoints-phase1.md#17-post-roomsroom_idgm-status) |

### 4-5. ルーム状態・チャット・ダイス (Bearer `read` / `write`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| GET | `/rooms/{room_id}/state` | `read` | ルームスナップショット — [#18](endpoints-phase1.md#18-get-roomsroom_idstate) |
| GET | `/rooms/{room_id}/messages` | `read` | チャット取得 (秘匿マスキング付き) — [#19](endpoints-phase1.md#19-get-roomsroom_idmessages) |
| POST | `/rooms/{room_id}/messages` | `write`/`pl_proxy` | 発言投稿 (public/whisper/plot/secret) — [#20](endpoints-phase2.md#20-post-roomsroom_idmessages) |
| POST | `/rooms/{room_id}/dice` | `write`/`pl_proxy` | ダイス実行 (内部ダイス + BCDice) — [#21](endpoints-phase2.md#21-post-roomsroom_iddice) |
| GET | `/rooms/{room_id}/dice/{dice_id}` | `read` | 過去ダイス結果取得 — [#22](endpoints-phase2.md#22-get-roomsroom_iddicedice_id) |

### 4-6. キャラクター (Bearer `read` / `write` / `pl_proxy`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| POST | `/rooms/{room_id}/characters/{char_id}/counters` | `write`/`pl_proxy` | HP/MHP/MP/MMP + 任意名カウンター変更 — [#23](endpoints-phase2.md#23-post-roomsroom_idcharacterscharacter_idcounters) |
| GET | `/rooms/{room_id}/characters/{char_id}/tags` | `read` | タグ `[name:値]` 検索 (normalized マッチ対応) — [#24](endpoints-phase2.md#24-get-roomsroom_idcharacterscharacter_idtags) |
| POST | `/rooms/{room_id}/characters/{char_id}/tags` | `write`/`pl_proxy` | タグ操作 (set_value/delta/add/remove) — [#25](endpoints-phase2.md#25-post-roomsroom_idcharacterscharacter_idtags) |
| PATCH | `/rooms/{room_id}/characters/{char_id}/detail` | `write`/`pl_proxy` | 詳細 A/B/C の自由テキスト部分更新 (replace/splice/append) — [#26](endpoints-phase2.md#26-patch-roomsroom_idcharacterscharacter_iddetail) |
| POST | `/rooms/{room_id}/characters/{char_id}/stand` | `write`/`pl_proxy` | 立ち絵変更 (stand0/1/2) — [#27](endpoints-phase2.md#27-post-roomsroom_idcharacterscharacter_idstand) |
| POST | `/rooms/{room_id}/characters/{char_id}/image` | `write`/`pl_proxy` | 基本画像変更 (base64 アップロード) — [#28](endpoints-phase2.md#28-post-roomsroom_idcharacterscharacter_idimage) |
| GET | `/rooms/{room_id}/characters` | `read` | 全キャラ一覧 — [#81](endpoints-phase4.md#81-get-roomsroom_idcharacters) |
| GET | `/rooms/{room_id}/characters/{char_id}` | `read` | キャラ詳細 (tags/macros/raw_detail) — [#82](endpoints-phase4.md#82-get-roomsroom_idcharacterscharacter_id) |

### 4-7. ボード (Bearer `read` / `write`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| POST | `/rooms/{room_id}/board/background` | `write`/`pl_proxy` | 背景画像アップロード + 寸法自動調整 — [#29](endpoints-phase2.md#29-post-roomsroom_idboardbackground) |
| GET | `/rooms/{room_id}/board` | `read` | ボード状態 (寸法・背景・コマ) — [#83](endpoints-phase4.md#83-get-roomsroom_idboard) |

### 4-8. コマ (tokens) (Bearer `write` / `pl_proxy`)

| Method | Path | 用途 |
|---|---|---|
| POST | `/rooms/{room_id}/tokens` | コマ配置 (secret オプション) — [#60](endpoints-phase3.md#60-post-roomsroom_idtokens) |
| POST | `/rooms/{room_id}/tokens/{token_id}/move` | 位置変更 — [#61](endpoints-phase3.md#61-post-roomsroom_idtokenstoken_idmove) |
| PATCH | `/rooms/{room_id}/tokens/{token_id}` | 属性変更 (位置・サイズ・角度・画像等) — [#62](endpoints-phase3.md#62-patch-roomsroom_idtokenstoken_id) |
| DELETE | `/rooms/{room_id}/tokens/{token_id}` | 削除 — [#63](endpoints-phase3.md#63-delete-roomsroom_idtokenstoken_id) |

> 秘匿コマ (`chessmanOtB`/`chesscharOtB` プレフィックス) は `gm_store` スコープ必須 (AI GM Bearer は特権で可)

### 4-9. カード (Bearer `read` / `write`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| GET | `/rooms/{room_id}/decks` | `read` | 4 セット概要 — [#30](endpoints-phase2.md#30-get-roomsroom_iddecks) |
| GET | `/rooms/{room_id}/decks/{cardset_no}` | `read` | デッキ 1 セット詳細 (全カード) — [#31](endpoints-phase2.md#31-get-roomsroom_iddeckscardset_no) |
| GET | `/rooms/{room_id}/decks/{cardset_no}/cards` | `read` | カード検索 (location フィルタ) — [#32](endpoints-phase2.md#32-get-roomsroom_iddeckscardset_nocards) |
| POST | `/rooms/{room_id}/decks/{cardset_no}/actions` | `write`/`pl_proxy` | 既存 putcardevent 全 19 event ラップ (draw/put/drop/donate/shuffle/visible/direction) — [#33](endpoints-phase2.md#33-post-roomsroom_iddeckscardset_noactions) |

### 4-10. マップ / サイドカー JSON (Bearer `read` / `write`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| GET | `/rooms/{room_id}/mapchip` | `read` | マップチップ画像 + サイドカー JSON — [#34](endpoints-phase2.md#34-get-roomsroom_idmapchip) |
| GET | `/rooms/{room_id}/map` | `read` | 背景 + マップチップ + 寸法を一括取得 — [#35](endpoints-phase2.md#35-get-roomsroom_idmap) |
| GET | `/rooms/{room_id}/map/cell?x=N&y=M` | `read` | 指定セルの regions と features — [#36](endpoints-phase2.md#36-get-roomsroom_idmapcellxnym) |
| PUT | `/rooms/{room_id}/sidecar?image=<url>` | `write`/`pl_proxy` | サイドカー JSON 全置換 — [#37](endpoints-phase2.md#37-put-roomsroom_idsidecarimageurl_or_path) |

### 4-11. 判定要求 (roll-requests) (Bearer `read` / `write`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| POST | `/rooms/{room_id}/roll-requests` | `write`/`pl_proxy` | 判定依頼発行 (PL バッジ表示用) — [#38](endpoints-phase2.md#38-post-roomsroom_idroll-requests) |
| GET | `/rooms/{room_id}/roll-requests` | `read` | 要求一覧 — [#39](endpoints-phase2.md#39-get-roomsroom_idroll-requests) |
| GET | `/rooms/{room_id}/roll-requests/{req_id}` | `read` | 単一取得 — [#40](endpoints-phase2.md#40-get-roomsroom_idroll-requestsreq_id) |
| POST | `/rooms/{room_id}/roll-requests/{req_id}/answer` | `write`/`pl_proxy` | PL 応答取り込み (GM 確認) — [#41](endpoints-phase2.md#41-post-roomsroom_idroll-requestsreq_idanswer) |
| POST | `/rooms/{room_id}/roll-requests/{req_id}/cancel` | `write`/`pl_proxy` | 取り下げ — [#42](endpoints-phase2.md#42-post-roomsroom_idroll-requestsreq_idcancel) |

### 4-12. 章 / 宣言完了 / セーフティ / イニシアチブ

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| GET | `/rooms/{room_id}/chapter` | `read` | 現章取得 (場面マーカー) — [#43](endpoints-phase2.md#43-get-roomsroom_idchapter) |
| POST | `/rooms/{room_id}/chapter` | `write`/`pl_proxy` | 現章宣言 — [#44](endpoints-phase2.md#44-post-roomsroom_idchapter) |
| DELETE | `/rooms/{room_id}/chapter` | `write`/`pl_proxy` | 現章クリア — [#45](endpoints-phase2.md#45-delete-roomsroom_idchapter) |
| GET | `/rooms/{room_id}/declarations` | `read` | 全キャラの宣言完了状態 — [#46](endpoints-phase3.md#46-get-roomsroom_iddeclarations) |
| POST | `/rooms/{room_id}/declarations/reset-all` | `write`/`pl_proxy` | 宣言一括リセット — [#47](endpoints-phase3.md#47-post-roomsroom_iddeclarationsreset-all) |
| GET | `/rooms/{room_id}/initiative` | `read` | イニシアチブ状態 (ラウンド・順序) — [#48](endpoints-phase3.md#48-get-roomsroom_idinitiative) |
| POST | `/rooms/{room_id}/initiative/next-turn` | `write`/`pl_proxy` | 次手番 (DodontoF 互換) — [#49](endpoints-phase3.md#49-post-roomsroom_idinitiativenext-turn) |
| POST | `/rooms/{room_id}/initiative/reset` | `write`/`pl_proxy` | ラウンド 1 に戻す — [#50](endpoints-phase3.md#50-post-roomsroom_idinitiativereset) |
| POST | `/rooms/{room_id}/initiative/clear-all` | `write`/`pl_proxy` | 全キャラ値クリア — [#51](endpoints-phase3.md#51-post-roomsroom_idinitiativeclear-all) |
| POST | `/rooms/{room_id}/initiative/active` | `write`/`pl_proxy` | 手番ジャンプ (value or character_id 指定) — [#52](endpoints-phase3.md#52-post-roomsroom_idinitiativeactive) |
| POST | `/rooms/{room_id}/initiative/set` | `write`/`pl_proxy` | NPC キャラ値設定 — [#53](endpoints-phase3.md#53-post-roomsroom_idinitiativeset) |
| GET | `/rooms/{room_id}/safety-pause` | `read` | セーフティ状態取得 (匿名化) — [#64](endpoints-phase4.md#64-get-roomsroom_idsafety-pause) |
| POST | `/rooms/{room_id}/safety-pause` | `write`/`pl_proxy` | 発動 (Xカード相当、冪等) — [#65](endpoints-phase4.md#65-post-roomsroom_idsafety-pause) |
| DELETE | `/rooms/{room_id}/safety-pause` | `write`/`pl_proxy` | 解除 (ホスト/発動者/AI GM 特権) — [#66](endpoints-phase4.md#66-delete-roomsroom_idsafety-pause) |

### 4-13. ハンドアウト (handouts) (Bearer `read` / `write`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| POST | `/rooms/{room_id}/handouts` | `write`/`pl_proxy` | ハンドアウト作成 — [#54](endpoints-phase3.md#54-post-roomsroom_idhandouts) |
| GET | `/rooms/{room_id}/handouts` | `read` | 一覧 (可視範囲フィルタ) — [#55](endpoints-phase3.md#55-get-roomsroom_idhandouts) |
| GET | `/rooms/{room_id}/handouts/{ho_id}` | `read` | 詳細 (visibility に応じ本文マスク) — [#56](endpoints-phase3.md#56-get-roomsroom_idhandoutshandout_id) |
| PATCH | `/rooms/{room_id}/handouts/{ho_id}` | `write`/`pl_proxy` | 部分更新 (edit_permission で制御) — [#57](endpoints-phase3.md#57-patch-roomsroom_idhandoutshandout_id) |
| DELETE | `/rooms/{room_id}/handouts/{ho_id}` | `write`/`pl_proxy` | 削除 — [#58](endpoints-phase3.md#58-delete-roomsroom_idhandoutshandout_id) |
| POST | `/rooms/{room_id}/handouts/{ho_id}/reveal` | `write`/`pl_proxy` | 公開/回収 + 宛先追加 — [#59](endpoints-phase3.md#59-post-roomsroom_idhandoutshandout_idreveal) |

### 4-14. ボードスロット (board-slots) (Bearer `read` / `write`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| POST | `/rooms/{room_id}/board-slots` | `write`/`pl_proxy` | 現状保存 (ラベル指定可) — [#67](endpoints-phase4.md#67-post-roomsroom_idboard-slots) |
| GET | `/rooms/{room_id}/board-slots` | `read` | スロット一覧 (メタのみ) — [#68](endpoints-phase4.md#68-get-roomsroom_idboard-slots) |
| GET | `/rooms/{room_id}/board-slots/{slot_id}` | `read` | スロット詳細 (本体データ) — [#69](endpoints-phase4.md#69-get-roomsroom_idboard-slotsslot_id) |
| POST | `/rooms/{room_id}/board-slots/{slot_id}/restore` | `write`/`pl_proxy` | ボード一括復元 (破壊的) — [#70](endpoints-phase4.md#70-post-roomsroom_idboard-slotsslot_idrestore) |
| DELETE | `/rooms/{room_id}/board-slots/{slot_id}` | `write`/`pl_proxy` | スロット削除 — [#71](endpoints-phase4.md#71-delete-roomsroom_idboard-slotsslot_id) |

### 4-15. ルーム設定 (Bearer `read` / `write`)

| Method | Path | スコープ | 用途 |
|---|---|---|---|
| GET | `/rooms/{room_id}/room-config` | `read` | ルーム設定取得 (ダイスボット/ボード寸法/BGM 等) — [#72](endpoints-phase4.md#72-get-roomsroom_idroom-config) |
| PATCH | `/rooms/{room_id}/room-config` | `write`/`pl_proxy` | ルーム設定部分更新 — [#73](endpoints-phase4.md#73-patch-roomsroom_idroom-config) |

### 4-16. GM 専用 KV (Bearer `gm_store`)

| Method | Path | 用途 |
|---|---|---|
| POST | `/rooms/{room_id}/gm_store/batch` | 複数キーの一括取得 + 一括書込 (アトミック) — [#74](endpoints-phase4.md#74-post-roomsroom_idgm_storebatch) |
| GET | `/rooms/{room_id}/gm_store/{key}` | 値取得 — [#75](endpoints-phase4.md#75-get-roomsroom_idgm_storekey) |
| PUT | `/rooms/{room_id}/gm_store/{key}` | 値設定 (楽観ロック: expected_version) — [#76](endpoints-phase4.md#76-put-roomsroom_idgm_storekey) |
| DELETE | `/rooms/{room_id}/gm_store/{key}` | 削除 (冪等) — [#77](endpoints-phase4.md#77-delete-roomsroom_idgm_storekey) |
| GET | `/rooms/{room_id}/gm_store` | キー検索 (prefix/tag/cursor) — [#78](endpoints-phase4.md#78-get-roomsroom_idgm_store) |
| GET | `/rooms/{room_id}/settings` | setting:* 名前空間を単一オブジェクトで返す — [#79](endpoints-phase4.md#79-get-roomsroom_idsettings) |
| PUT | `/rooms/{room_id}/settings?merge=` | 設定全置換 or マージ — [#80](endpoints-phase4.md#80-put-roomsroom_idsettingsmerge) |

### 4-17. イベント差分 (Bearer `read`)

| Method | Path | 用途 |
|---|---|---|
| GET | `/rooms/{room_id}/events` | seq 差分取得 (ロングポーリング対応、秘匿マスキング) — [#84](endpoints-phase4.md#84-get-roomsroom_idevents) |

---

## 5. 共通仕様: リクエスト/レスポンス形式

### 5-1. Content-Type
- リクエストボディ: `application/json; charset=UTF-8` (ボディがある全書込系)
- レスポンス: 常に `application/json; charset=UTF-8`

### 5-2. 冪等キー (Idempotency-Key ヘッダ)
書込系の多くは `Idempotency-Key: <任意文字列>` ヘッダを受け付けます。

- 形式: `^[A-Za-z0-9._\-]{1,128}$` (英数字 + `._-`、1〜128 文字)
- 再送時は前回応答を復元 (`Idempotent-Replay: true` ヘッダ付き)
- 同じキーで **別の method/path** に送ると `409 idempotency_conflict`
- 保持期間: `AI_GM_IDEMPOTENCY_RETAIN_HOURS` (既定 24h)

### 5-3. タイムスタンプ
全て `ISO8601` (例 `"2026-12-29T07:00:00+09:00"`)。サーバタイムゾーン依存。

### 5-4. 文字コード
- 入出力は UTF-8
- 日本語は `JSON_UNESCAPED_UNICODE` でエンコード (バックスラッシュエスケープなし)

### 5-5. seq (イベント順序番号)
- `events.sqlite.events.seq` カラムに由来する単調増加整数
- 書込系エンドポイントのレスポンスには `seq` (イベント INSERT の seq) が含まれる
- 稀に欠番あり (トランザクション境界なし、並列挿入時)

---

## 6. 共通エラーレスポンス

全エラーは JSON で以下のスキーマ:

```json
{
  "code": "unauthorized",
  "message": "Bearer token required",
  "detail": {
    "reason": "no_bearer_header",
    "hint_ja": "Authorization: Bearer <token> ヘッダがリクエストに含まれていません。トークンは POST /auth/bootstrap-token の応答 (token フィールド) またはホスト UI の「AI GM」タブ → 新規トークン発行で取得してください。"
  }
}
```

### detail オブジェクトの共通フィールド (v1.6.1+)

主要エラーには以下のフィールドが含まれます (全エラーではないが、ハマりやすい箇所は網羅済):

| フィールド | 型 | 説明 |
|---|---|---|
| `hint_ja` | `string` | **日本語の解決ヒント**。アプリから利用者にそのまま表示可能 |
| `troubleshoot` | `array<string>` | 確認手順の配列 (invalid_credentials / principal_not_participant 等) |
| `reason` | `string` | 内部的な失敗理由 code (`no_bearer_header`, `token_expired` 等) |
| `field` | `string` | validation_error 時、問題のフィールド名 |
| `constraint` | `string` | validation_error 時、期待される形式 |
| `received` | `string` | validation_error 時、受信値 (機微情報はマスク) |
| `allowed` / `requested` / `granted` | `array<string>` | validation_error / forbidden_scope 時、選択肢の対比 |
| `missing_scope` | `string` | forbidden_scope 時、不足スコープ |
| `expires_at` / `revoked_at` / `now` | `ISO8601` | token_expired / token_revoked 時のタイムスタンプ |
| `retry_after_sec` / `limit_per_sec` / `limit_per_hour` | `int` | rate_limited 時のレート情報 |
| `bucket` / `scope` | `string` | rate_limited 時のバケット種別 (`read`/`write`、`room`/`ip`) |

**アプリ側実装ガイド**: エラーハンドラでは `code` で分岐し、利用者には `detail.hint_ja` をそのまま表示、デバッグには `detail.troubleshoot` / `reason` / `field` 等を活用するのが推奨パターンです。

| HTTP | code | 典型的な原因 |
|---|---|---|
| 400 | `validation_error` / `bad_request` | リクエストパラメータ不正 (`detail` に context) |
| 401 | `unauthorized` | Bearer なし/無効/失効/期限切れ |
| 403 | `forbidden_scope` | スコープ不足 or 別ルームのトークン |
| 403 | `forbidden_owner` | `pl_proxy` で他人キャラ操作 |
| 403 | `forbidden_edit` | ハンドアウト編集権限なし |
| 403 | `forbidden_release` | セーフティ解除権限なし (発動者本人・AI GM 特権以外) |
| 403 | `forbidden` | その他権限不足 (sidecar 書込で DIR_ROOT 外 等) |
| 404 | `not_found` | エンドポイント / リソース不在 |
| 404 | `find_not_found` | PATCH /detail (replace) で検索文字列ヒットなし |
| 404 | `tag_target_out_of_range` | POST /tags (target=N) で範囲外 |
| 404 | `mapsheet_not_available` | GET /map/cell でマップシート無効 |
| 404 | `image_not_found` | PUT /sidecar で画像解決不能 |
| 404 | `stand_image_file_missing` | POST /stand で元画像ファイルなし |
| 404 | `character_not_found` | POST /initiative/set 等でキャラ不在 |
| 404 | `deck_not_found` | カード系で該当 cardset がルームに無い |
| 404 | `mapchip_not_configured` | GET /mapchip で設定もデフォルトもなし |
| 409 | `conflict` | token_id 既存 |
| 409 | `version_conflict` | gm_store 楽観ロック失敗 (`detail.expected`, `detail.actual`) |
| 409 | `tag_ambiguous` | POST /tags で複数ヒット + target=single |
| 409 | `tag_already_exists` | POST /tags op=add + 既存ヒット + target=single |
| 409 | `invalid_state` | roll-requests 系で既に遷移済み (pending → answered/canceled) |
| 409 | `idempotency_conflict` | 同じキーで別 method/path に再送 |
| 409 | `find_count_mismatch` | PATCH /detail (replace) で `expected_count` と不一致 |
| 409 | `card_action_failed` | POST /decks/{n}/actions で該当カードなし or 位置違い |
| 413 | `payload_too_large` | リクエストボディサイズ超過 (gm_store 256KB、画像 1MB、サイドカー 1MB 等) |
| 422 | `validation_error` | カウンター既存値が非数値 等 |
| 422 | `no_participants` | イニシアチブ next-turn/reset で値付きキャラなし |
| 422 | `no_initiative_value` | /initiative/active で指定キャラに値なし |
| 422 | `stand_record_invalid` | POST /stand で stand_image CSV が不正 |
| 422 | `wrong_sidecar_kind` | GET /map/cell でサイドカー kind が mapsheet でない |
| 423 | `gm_paused` | gm-pause or safety-pause 発動中 (ホワイトリスト除外) |
| 429 | `rate_limited` | レート制限超過 (`Retry-After: 1` ヘッダ付き) |
| 500 | `internal_error` | サーバ内部エラー (DB / XML 読込失敗 等) |
| 503 | `service_unavailable` | `AI_GM_RUNTIME_ENABLED=false` |
| 503 | `bcdice_unavailable` | BCDice エンドポイント未設定 or 到達不能 |
| 503 | `lock_timeout` / `lock_busy` | ファイルロック取得失敗 (5 秒タイムアウト) |

### レート制限
- ルーム単位、1 秒窓、バケット別 (`read` と `write`)
- 具体値は `AI_GM_RATE_READ_PER_SEC` / `AI_GM_RATE_WRITE_PER_SEC` で定義
- 超過時 `429 rate_limited` + `Retry-After: 1`
- fail-open: DB エラー時は制限なしで通す

---

## 7. イベント差分 (seq ベース、ロングポーリング対応)

API クライアントは `/rooms/{id}/events?since_seq=<last_seq>&wait_seconds=<N>` を使って新規イベントを差分で取得します。

### リクエスト例 (10 秒ロングポーリング、chat と dice のみ)
```http
GET /api/v1/rooms/room_abc/events?since_seq=120&types=chat_posted,dice_rolled&limit=50&wait_seconds=10
Authorization: Bearer <token>
```

### レスポンス例
```json
{
  "events": [
    {
      "seq": 121,
      "type": "chat_posted",
      "occurred_at": "2026-12-29T10:00:00+09:00",
      "actor": "user:pl001",
      "payload": {
        "message_id": "m_abc",
        "channel": "main",
        "author": "ぽんた",
        "text": "探索します。",
        "visibility": {"kind":"public","recipients":[]},
        "actor_mode": "pl_proxy"
      }
    },
    {
      "seq": 122,
      "type": "dice_rolled",
      "occurred_at": "2026-12-29T10:00:05+09:00",
      "actor": "user:pl001",
      "payload": {
        "dice_id": "d_abc",
        "command": "2d6+3",
        "rands": [4, 5],
        "total": 12,
        "success": null,
        "secret": false,
        "actor_mode": "pl_proxy"
      }
    }
  ],
  "next_seq": 122,
  "has_more": false
}
```

### パラメータ詳細
- `since_seq`: この seq より新しいイベントのみ返す (既定 0)
- `types`: CSV (未指定なら全タイプ)。各タイプは `^[a-z_]+$`
- `limit`: 1〜`AI_GM_EVENT_MAX_LIMIT` (既定 500)、既定 `AI_GM_EVENT_DEFAULT_LIMIT` (既定 100)
- `wait_seconds`: 0〜25。0 なら即返却、1-25 なら 1 秒ごとに新着チェック

### 主要イベント型 (全 33+ 種)
`chat_posted` / `dice_rolled` / `counter_changed` / `character_*` (tag/detail/image/stand) / `board_background_changed` / `card_event` / `sidecar_updated` / `roll_requested` / `roll_answered` / `roll_request_canceled` / `chapter_changed` / `chapter_cleared` / `declarations_reset` / `initiative_round_changed` / `character_initiative_changed` / `handout_*` (created/updated/revealed/deleted) / `token_*` (placed/moved/updated/removed) / `safety_pause_*` (requested/released) / `room_config_changed` / `board_slot_*` (saved/restored/deleted) / `gm_status_changed`

各イベントの payload 詳細は [endpoints-phase4.md §84](endpoints-phase4.md#84-get-roomsroom_idevents) の一覧参照。

### 長時間切断時
長時間切断された場合は `/state` で全体スナップショットを再取得してから `events` に戻るのが安全です。

---

## 8. 秘匿マスキングとスコープの関係

本 API は **秘匿本文 (ウィスパー / プロット / シークレット) / 秘匿コマ / シークレットダイス結果** を保護します。

| アクセス元 | 秘匿本文 (chat) | シークレットダイス結果 | 秘匿コマ |
|---|---|---|---|
| **`read` のみ** | プレフィックス (`pd&xxx `, `sd&xxx `, `@a&b `) のみ、本文削除 | `rands`/`total`/`success` が `null` | `tokens[]` から除外 |
| **`read` + `gm_store`** | 本文復元 (`secret_comment_list.php` から) | 本文含めて全返却 | `tokens[]` に含まれる |
| **`read` + `write` (= AI GM Bearer)** | プレフィックスのみ | `rands`/`total`/`success` が `null` | `tokens[]` から除外 |
| **`read` + `write` + `gm_store`** | 本文復元 | 本文含めて全返却 | `tokens[]` に含まれる |

秘匿情報を見たい場合はトークンに `gm_store` スコープを追加してください。

### イベント差分の場合
`GET /events` でも同じ規則が適用されます (`gm_store` スコープなしでは `chat_posted` と `dice_rolled` の秘匿部分をマスク)。

---

## 9. 一時停止 (safety-pause / gm-pause) の影響範囲

### 2 種類の一時停止
- **safety-pause** (Xカード相当): 参加者が匿名で発動、全書込を止める (`meta.sqlite.rooms.ai_gm_paused=1` に連動)
- **gm-pause** (ホスト操作): ホストが API 経由の書込操作のみ一時停止、ホスト UI 手動操作は影響なし

### 停止中のエンドポイント挙動

| エンドポイント種別 | 停止中の挙動 |
|---|---|
| GET 全般 | 常に許可 |
| `POST /rooms/{id}/gm-status` | 常に許可 (ホワイトリスト、状態報告のため) |
| `GET/POST/DELETE /rooms/{id}/safety-pause` | 常に許可 (解除のためのデッドロック防止) |
| `POST /host/*` (Cookie 認証) | API 認証経路外のため常に動作可 (ホストの UI 操作 = 解除・設定変更は維持) |
| その他の書込系 (POST/PUT/PATCH/DELETE) | `423 gm_paused` 応答 |

### 解除者
- **gm-pause**: ホストが UI から再度トグル (`POST /host/rooms/{id}/gm-pause` with `paused:false`)
- **safety-pause**: 発動者本人 (`pl_proxy` + hint 一致) / AI GM Bearer / ホスト UI

---

## 10. レシピ (ユースケース別の呼出パターン)

### 10-1. AI GM セッション接続
```
1. GET /authed-ping → 疎通確認、scopes 確認
2. GET /rooms/{id}/state → 現状スナップショット取得
3. GET /rooms/{id}/characters → キャラ一覧
4. GET /rooms/{id}/messages?since_seq=0 → 過去チャット取得
5. ループ: GET /rooms/{id}/events?since_seq=X&wait_seconds=25 → 新着ポーリング
6. 必要に応じて POST /rooms/{id}/messages / POST /dice / POST /counters 等で発言・判定
```

### 10-2. シナリオ運営支援 (ハンドアウト配布)
```
1. POST /handouts (title, body, recipients:[], visibility:"hidden") → draft 作成
2. POST /handouts/{ho_id}/reveal (revealed:true, recipients:[pl001]) → 公開
3. GET /events → handout_revealed イベント追跡、PL 既読を監視
```

### 10-3. 戦闘進行
```
1. POST /initiative/set (character_id, value) → NPC 全員のイニ値設定
2. POST /initiative/next-turn → 戦闘開始 (round=1, current=max)
3. POST /roll-requests (target_participant_id, label:"攻撃回避") → PL 判定要求
4. POST /roll-requests/{req_id}/answer (answer_text:"15 回避成功") → 判定結果記録
5. POST /counters (counter_name:"HP", delta:-3, reason:"攻撃命中") → HP 変更
6. POST /initiative/next-turn → 次手番
```

### 10-4. マップシート活用 (regions / features 認識)
```
1. GET /map → 背景 + マップチップ + 寸法を取得、metadata.kind="mapsheet" か確認
2. GET /map/cell?x=5&y=7 → セル (5,7) に属する regions と features を取得
3. POST /messages → regions 名を使った描写
```

### 10-5. 自作 bot (Discord 連携)
```
1. GET /events?since_seq=last&wait_seconds=25 → ロングポーリング
2. イベント種別で振り分け:
   - chat_posted → Discord webhook にメッセージ送信
   - dice_rolled → ロール結果を Discord に転送
   - handout_created → 新着ハンドアウト通知
3. ループ、last = next_seq
```

### 10-6. ボード保存 / 復元
```
1. POST /board-slots (label:"バトル開始前") → 現状保存
2. (バトル後) POST /board-slots/{slot_id}/restore → 復元
```

### 10-7. gm_store の活用 (AI GM の長期記憶)
```
1. PUT /gm_store/fact:npc_alice (value_json:{name,age,hp,memo}) → NPC 情報を保存
2. GET /gm_store?prefix=fact: → 全 NPC 検索
3. PUT /gm_store/fact:npc_alice (value_json:..., expected_version:5) → 楽観ロックで更新
4. もし 409 version_conflict → GET で最新取得して再試行
```

---

## 11. 連携例 (MCP / bot / 別 UI)

### 11-1. MCP サーバ (Claude Desktop など)

MCP (Model Context Protocol) クライアントから本 API を呼ぶ想定のサンプル MCP サーバも公開予定です (別リポジトリ)。
MCP サーバは本 API を Bearer で叩くシンプルなラッパー構造になります:

- `read_room_state`, `post_message`, `roll_dice`, `change_hp`, `list_handouts`, `watch_events` などの tool を定義
- 各 tool は対応する REST エンドポイントに HTTP 呼出
- トークンは MCP サーバの環境変数 `ONSENROOM_API_TOKEN` から読む

### 11-2. 自作 bot / 自動化スクリプト

Bearer トークンがあれば任意の言語から呼べます:

- **Node.js**: `fetch` / `axios` で REST。`events` ポーリングでログ集計、Discord webhook へ転送
- **Python**: `requests` / `httpx`。ダイス結果を BI に流す、キャラ HP 変動を Slack に通知
- **GAS / Zapier 等**: 発言トリガ → 外部サービス通知

### 11-3. 別 UI クライアント

スマホ特化 UI、読み上げ対応クライアント、音声入力クライアント、アクセシビリティ特化クライアントなど、既存 Web UI の代替実装も本 API 経由で可能です。
`/events` でサーバ状態を購読し、`/messages` `/dice` `/counters` `/tokens` 等で書込することで、既存 UI と並列動作します。

---

## 12. 設計上の注意

### 12-1. ルーム XML が SoT
オンセンルームの既存 UI は `r/n/<room_hash>/data.xml` を Single Source of Truth としてポーリングで同期しています。
本 API の書込はこの XML を更新した上で、イベントを `events.sqlite` に追記する二段構えです。
API クライアントが直接 XML を触ることは想定していません (REST 経由のみ)。

### 12-2. 並列更新
複数クライアントが同時に書込を行うケースは以下の規則:
- **ファイルロック** (`classFileLock`) で XML 書込はシリアライズ (5 秒タイムアウト、超過時 `503 lock_timeout`)
- **gm_store** のみ `expected_version` による楽観ロック対応 (`409 version_conflict`)
- その他の書込 API は last-write-wins

### 12-3. 複数ユーザー同時ロール (2026-12-29 v1.6.0+)
TRPG 進行上「全員で判定」など複数ユーザー同時ロールは頻繁。かつてあった「二重ロール排他」(silent drop) は撤廃済み、全ロール受理されます (ファイルロックで XML 整合性維持)。

### 12-4. レート制限
ルーム単位で書込系に簡易レート制限がかかります (`AI_GM_RATE_WRITE_PER_SEC`, 1 秒窓)。
`429 rate_limited` を受け取ったら指数バックオフでリトライしてください (`Retry-After: 1`)。

### 12-5. 監査ログ
ホストは `GET /host/rooms/{room_id}/audit-log` で過去のトークン発行・失効・有効化・一時停止履歴を閲覧できます。
参加者からの通報対応・AI の誤動作検証に活用できます。

### 12-6. 歴史的名称
- 「AI GM」タブ、エンドポイント `enable-ai-gm`、`gm-pause` などは設計初期の名残で、現在は AI 専用ではなく汎用 API の UI 窓口・制御として機能
- 内部定数 `AI_GM_*` も同様。機能上の制限ではありません

---

## 13. 詳細エンドポイント仕様へのリンク

各エンドポイントの完全仕様 (全フィールドの型・説明、エラー詳細、副作用、curl 例) は以下の 4 ファイルに分かれています:

| ファイル | 対象 | 件数 |
|---|---|---|
| [endpoints-phase1.md](endpoints-phase1.md) | #1-19 ユーティリティ / リソース / ホスト / gm-status / state / messages GET | 19 |
| [endpoints-phase2.md](endpoints-phase2.md) | #20-45 messages POST / dice / counter / character / board/background / decks / sidecar / roll-requests / chapter | 26 |
| [endpoints-phase3.md](endpoints-phase3.md) | #46-63 declarations / initiative / handouts / tokens | 18 |
| [endpoints-phase4.md](endpoints-phase4.md) | #64-84 safety-pause / board-slots / room-config / gm_store / settings / characters list / board / events / **#85 bootstrap-token** / **#86-88 blocks CRUD** | 25 |

**合計 88 エンドポイント**。詳細はまず上の [§4 全エンドポイント一覧](#4-全エンドポイント一覧) から該当行の `[#N]` リンクをクリックしてください。

---

## 14. 変更履歴

- **1.6.1 追補 (2026-12-31)**: v1.3 相当の拡張 (エンドポイント総数 85 → 88)
  - **bootstrap-token (#85) v1.2**: participant 必須チェック撤廃 (常時ブラウザ入室前提が連携価値を損なう設計欠陥と判断、ぽん太＠番頭決定)
  - **bootstrap-token (#85) v1.3**: `app_id` パラメータ追加 (アプリ発行元の一意識別子)、label 自動生成廃止
  - **tokens レスポンス v1.3**: `app_id` / `issued_client_ip` / `last_used_client_ip` の 3 列追加 (悪戯検知・流出兆候の可視化)
  - **ブロックリスト CRUD (#86-88) 新設**: IP / principal_id / app_id 単位の排斥機能。入室経路 (`roomin.php`) + Bearer 発行 (`#85`) + Bearer 使用 (`api_auth.php`) の 3 層で判定、排斥時は対象トークン自動失効 + 入室中キック + システムメッセージ投稿 (ctyp=4) + audit_log
  - **403 forbidden_blocked 追加**: ブロック済みの IP/PID/app_id が bootstrap-token/API 使用した時のエラー
  - **チャット種別「システム」(ctyp=4) 新設**: 入退室などサーバ自動投稿を専用種別に分離、ユーザー発言と区別
  - **/messages + /dice に channel → ctyp マッピング**: `channel: main/chat/observer` が data.xml の `<ctyp>1/2/3` に正しく反映される (以前 /messages は常に ctyp=0、/dice は channel パラメータ自体が無く常に ctyp=1 固定だった)
  - **/dice に `channel` パラメータ新規追加** (既定 main、後方互換)
- **1.6.0 (2026-12-29)**: 初版公開 (Phase 1 〜 Phase 3.9 を一括公開、全 84 エンドポイント)
  - `/resources/rooms` 追加 (本ルームサーバのルーム一覧)
  - 連続ダイスロール silent drop バグ修正
  - API ドキュメント完全版公開 (phase1-4 詳細 MD + 本 README の目次)

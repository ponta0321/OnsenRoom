# オンセンルーム (OnsenRoom)

ブラウザだけで遊べる、TRPG オンラインセッション用のチャットツールです。
インストール不要・アカウント不要で、PC・スマホ両対応です。

[![GitHub license](https://img.shields.io/badge/license-MIT-blue.svg)](https://github.com/ponta0321/OnsenRoom/blob/main/LICENSE)
[![API Docs](https://img.shields.io/badge/API-docs-brightgreen.svg)](docs/api/README.md)
[![OpenAPI](https://img.shields.io/badge/OpenAPI-3.0.3-blue.svg)](docs/api/openapi.yaml)

![OnsenRoom](images/ss.jpg "スクリーンショット")

---

## まず試してみる

公式鯖で、インストール不要・すぐにプレイできます。

- 公式鯖: **[https://trpgonsenroom.com/](https://trpgonsenroom.com/)**
- 親サービス (TRPG オンセン SNS、キャラクターシート・シナリオ共有などが使えます): [https://trpgsession.com/](https://trpgsession.com/)

---

## 主な機能

### 遊ぶ機能

- チャット (発言者設定・立ち絵・色分け・マクロ・タグ)
- ダイスボット (オンセンダイスボット、[BCDice](https://bcdice.org/) 連携)
    - 3D ダイス演出 (three.js + cannon-es、2 面コイン / 4/6/8/10/12/20 面対応、物理シミュレーション + preset 再生方式)
- キャラクターシート (HP/MP・詳細・立ち絵・マクロ)
- コマ、カード、共有メモ (画像共有可)
    - ダイスウィンドウの結果ダイスをボードに D&D でコマとして配置可能
- マッピング (マップチップ・レイヤー)
- BGM 再生
- GM サポート機能 (シナリオセット・ランダム判定)
- カウンター機能 (HP/MP + 任意名カウンター)
- イニシアチブ順制御 (DodontoF 準拠、ラウンド/現在順の自動進行)
- ハンドアウト (製作者ロック・編集権限設定・未読バッジ・公開/伏せ制御)
- セーフティツール (X カード相当の匿名一時停止)
- ボードデータの保存/読込 (XML 形式、ラベル付きスロット対応)
- スマホ対応 (PC 版とは別の UI)

### 親サービス (TRPG オンセン SNS) との連携

- キャラクターデータの呼び出し
- シナリオセットの呼び出し
- リプレイのアップロード

### ルーム操作 API (Room Operation API)

ホストが任意に有効化可能な、外部プログラムからルーム内の各種操作 (発言・ダイス・キャラ・コマ・カード・ハンドアウト・イニシアチブ 等) を行うための Bearer トークン認証 REST API。

- REST API: `GET/POST/PATCH/DELETE /api/v1/...`
- ホストがトークン発行・スコープ指定 (`read` / `write` / `gm_store`)・一時停止・監査ログ閲覧をルーム内 UI で操作
- デフォルト無効 (`s/common/const_ai_gm_defaults.php` の `AI_GM_RUNTIME_ENABLED`)

主な利用例:

- **AI GM** (LLM が GM 役としてセッション進行を支援)
- **MCP サーバ** 経由の Claude Desktop 等からの操作
- 自作 bot / 自動化スクリプト (ダイスログ集計、キャラ状態通知、Discord 連携 等)
- 別 UI クライアント (スマホ専用クライアント、アクセシビリティ特化 UI 等)

詳細: [docs/api/README.md](docs/api/README.md) / [docs/api/openapi.yaml](docs/api/openapi.yaml)

---

## 自前のサーバに設置する

公式鯖以外にも、自分で Web サーバを用意して設置することができます。

### 動作要件

- **PHP**: 8.3 推奨 (8.0 以上で動作)
    - AI GM 連携を使う場合は PDO + SQLite3 拡張が必要
- **Web サーバ**: Apache / nginx など、PHP が動作する任意の HTTP サーバ
    - AI GM 連携を使う場合、`/api/v1/*` を `api/v1/index.php` にルーティングする設定が必要 (詳細 [docs/api/README.md](docs/api/README.md))
- **ブラウザ側**: モダンブラウザ (Chrome, Firefox, Safari, Edge の最新版)
    - JavaScript はブラウザ標準 API のみ使用 (jQuery 非依存)
    - 3D ダイス演出を使う場合は WebGL 対応ブラウザ (非対応時は 2D ダイスに自動フォールバック)

### クイックスタート

1. 本リポジトリをダウンロード (または `git clone`) し、Web サーバの公開ディレクトリに配置
2. `s/common/const.php` を編集し、以下を自サイト用に設定
    - `SITE_TITLE`, `SITE_DESCRIPTION` (任意)
    - `ADMINISTRATOR_PASSWORD` (管理者ページ用、必ず変更)
    - `AUTHENTICATION_CODE` (親サービスとの連携認証コード、必ず変更)
    - `CPU_CORE` (サーバの CPU コア数)
3. 書き込み可能なディレクトリ (`r/`, `log/`) に Web サーバ (nginx/apache ユーザ) の書き込み権限を付与
4. ブラウザで設置先 URL にアクセスし、ルーム作成を試す

> 詳細な手順は [公式ドキュメント](https://trpgsession.com/onsenroom.php) も参照ください。

---

## ライセンス

[MIT License](https://github.com/ponta0321/OnsenRoom/blob/main/LICENSE)

本ソフトウェアは MIT ライセンスのもとで公開しています。
商用・非商用を問わず、自由にご利用・改変・再配布いただけます。

---

## ドキュメント

- **ルーム操作 API リファレンス**: [docs/api/README.md](docs/api/README.md)
    - 有効化手順 / 認証スコープ / 全エンドポイント一覧 / エラー表 / curl サンプル / AI GM・MCP 連携例
- **OpenAPI 定義 (OAS 3.0.3)**: [docs/api/openapi.yaml](docs/api/openapi.yaml)
- **ドキュメント一覧**: [docs/](docs/)

---

## 変更履歴

- [CHANGELOG](https://github.com/ponta0321/OnsenRoom/blob/main/CHANGELOG.md)

---

## バグ報告・要望・開発参加

バグ報告・機能要望・ドキュメント改善・Pull Request などの開発寄与を歓迎します。

- GitHub の [Issue](https://github.com/ponta0321/OnsenRoom/issues) / [Pull Request](https://github.com/ponta0321/OnsenRoom/pulls)
- 親サービス [TRPG オンセン SNS の要望・不具合トピック](https://trpgsession.com/topic-list.php)
- E メール: trpg_session@yahoo.co.jp
- [Twitter / @ponta_banto](https://twitter.com/ponta_banto)

---

## 開発情報

- 開発言語: PHP + JavaScript
- 開発者: ぽん太＠番頭 ([@ponta0321](https://github.com/ponta0321))

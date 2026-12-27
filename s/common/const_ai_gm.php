<?php
/*========================================================================
AI GM 連携機能の設定 — 自鯖向けオーバーライド

本ファイルは各サーバ (OSS 版 / 公式鯖 / テストサーバ / 他社運営鯖) ごとに
書き換える「上書きファイル」。デフォルト値は const_ai_gm_defaults.php
に集約してあり、本ファイルの末尾で require されて未定義の定数のみが
補完される。

書き方:
- AI_GM_ENABLED=true にするか、必要な定数を本ファイルの先頭で define する
- 残りはすべて const_ai_gm_defaults.php に任せる

OSS デフォルト (本ファイル) は AI_GM_ENABLED=false のみを定義。
他社運営鯖で AI GM 機能を使いたい場合は本ファイルを編集し、
サーバ環境に合わせて DB_ROOT 等を再定義する。
公式鯖や公式開発用テストサーバは source/公式専用設定/, source/テストサーバ専用設定/
配下に本ファイルの別版が置かれ、デプロイ時に上書き配置される。

参照設計書: document/ai_gm_integration/06_constants.md
========================================================================*/

// OSS デフォルト: AI GM 機能オフ
if (!defined('AI_GM_ENABLED')) {
    define('AI_GM_ENABLED', false);
}

// その他の定数は const_ai_gm_defaults.php から読み込む (未定義のものを補完)
require_once __DIR__ . '/const_ai_gm_defaults.php';

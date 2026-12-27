<?php
/*========================================================================
AI GM 連携機能の設定

本ファイルは OSS 版のデフォルト値を定義する。
公式鯖や他社運営鯖は source/公式専用設定/s/common/const_ai_gm.php
(または同名の自鯖向けファイル) でオーバーライドする。

AI GM 機能の利用には pdo_sqlite 拡張が必要。
未インストール環境では自動で無効化される (警告バナー表示)。

セキュリティ重要:
- DB_ROOT は Web から直接アクセスできない場所を指すこと
- OSS デフォルト値 (data_private/) は .htaccess + nginx 設定サンプルで保護
- ドキュメントルート外に出すのが最も安全 (公式鯖はこちら)

参照設計書: document/ai_gm_integration/06_constants.md
========================================================================*/

// ----- 機能全体スイッチ -----------------------------------------------------
// OSS デフォルトは false (機能オフ)
// 公式鯖や有効化したい他社運営鯖は const_ai_gm.php 側で true に上書き
if (!defined('AI_GM_ENABLED')) {
    define('AI_GM_ENABLED', false);
}

// ----- トークン --------------------------------------------------------------
if (!defined('AI_GM_TOKEN_TTL_HOURS'))         define('AI_GM_TOKEN_TTL_HOURS', 12);
if (!defined('AI_GM_TOKEN_MAX_TTL_HOURS'))     define('AI_GM_TOKEN_MAX_TTL_HOURS', 48);

// ----- レート制限 (ルーム単位、Muse Q-008 合意) ----------------------------
if (!defined('AI_GM_RATE_WRITE_PER_SEC'))      define('AI_GM_RATE_WRITE_PER_SEC', 10);
if (!defined('AI_GM_RATE_READ_PER_SEC'))       define('AI_GM_RATE_READ_PER_SEC', 30);

// ----- DB 配置 ---------------------------------------------------------------
// OSS デフォルトは OSS ルート/data_private/ (.htaccess で保護)
// ドキュメントルート外に出す方が安全。他社運営鯖では自鯖の const_ai_gm.php で
// 絶対パスをオーバーライド推奨 (例: /var/www/data_private/)
if (!defined('DB_ROOT')) {
    define('DB_ROOT', __DIR__ . '/../../data_private/');
}

// ----- gm_store --------------------------------------------------------------
// 1 エントリ最大 256KB (Muse Q-007 合意)
if (!defined('AI_GM_STORE_MAX_VALUE_BYTES'))   define('AI_GM_STORE_MAX_VALUE_BYTES', 262144);

// ----- 監査ログ --------------------------------------------------------------
// ルーム削除後の保持日数 (Muse Q-002 合意)
if (!defined('AI_GM_AUDIT_RETAIN_DAYS'))       define('AI_GM_AUDIT_RETAIN_DAYS', 30);

// ----- イベント・メッセージの制限 -------------------------------------------
if (!defined('AI_GM_EVENT_LONGPOLL_MAX_SECONDS'))  define('AI_GM_EVENT_LONGPOLL_MAX_SECONDS', 25);
if (!defined('AI_GM_EVENT_DEFAULT_LIMIT'))         define('AI_GM_EVENT_DEFAULT_LIMIT', 200);
if (!defined('AI_GM_EVENT_MAX_LIMIT'))             define('AI_GM_EVENT_MAX_LIMIT', 1000);
if (!defined('AI_GM_MESSAGES_DEFAULT_LIMIT'))      define('AI_GM_MESSAGES_DEFAULT_LIMIT', 200);
if (!defined('AI_GM_MESSAGES_MAX_LIMIT'))          define('AI_GM_MESSAGES_MAX_LIMIT', 1000);

// ----- 冪等キー保持 (24h) ----------------------------------------------------
if (!defined('AI_GM_IDEMPOTENCY_RETAIN_HOURS'))    define('AI_GM_IDEMPOTENCY_RETAIN_HOURS', 24);

// ----- DB_ROOT 自己チェック用プローブ URL プレフィックス -------------------
// OSS デフォルトは /data_private/ (.htaccess で保護されていれば 403/404 になる)
// ドキュメントルート外に出した環境では null に設定して自己チェック無効化
if (!defined('AI_GM_PROBE_URL_PREFIX'))            define('AI_GM_PROBE_URL_PREFIX', '/data_private/');

// ----- 全 PL 同意タイムアウト (24h、Muse 指摘 6 合意) ------------------------
if (!defined('AI_GM_CONSENT_TIMEOUT_HOURS'))       define('AI_GM_CONSENT_TIMEOUT_HOURS', 24);

// ----- デバッグログ --------------------------------------------------------
// true にすると AI_GM_DEBUG_LOG_PATH に構造化 JSON ログを吐く。
// デフォルトは false (本番運用時は無効)。開発用テストサーバで有効化し、
// 公式鯖では一時的なトラブル調査時のみ有効化する運用。
if (!defined('AI_GM_DEBUG_LOG'))        define('AI_GM_DEBUG_LOG', false);
if (!defined('AI_GM_DEBUG_LOG_PATH'))   define('AI_GM_DEBUG_LOG_PATH', DIR_ROOT . 'log/ai_gm_debug.log');
// ログレベル: 'debug' (全部) < 'info' < 'warn' < 'error'
if (!defined('AI_GM_DEBUG_LOG_LEVEL'))  define('AI_GM_DEBUG_LOG_LEVEL', 'info');

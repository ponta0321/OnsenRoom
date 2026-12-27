<?php
/*========================================================================
AI GM 連携機能の初期化

- AI_GM_ENABLED が true のとき、pdo_sqlite 拡張の存在を検出
- 未インストール時は AI_GM_RUNTIME_ENABLED = false にして警告を記録
- 既存ルーム機能は AI_GM_RUNTIME_ENABLED に依存しない (絶対に落とさない)

本ファイルは const_ai_gm.php の後、既存機能の読み込み前に require すること。
API コードは必ず AI_GM_RUNTIME_ENABLED をチェックして、
false の場合は AI GM 関連処理を一切走らせないこと。

参照設計書: document/ai_gm_integration/05_detailed_specs.md §5.6.2
========================================================================*/

if (defined('AI_GM_ENABLED') && AI_GM_ENABLED) {
    if (!extension_loaded('pdo_sqlite')) {
        error_log('[AI GM] pdo_sqlite extension not loaded, disabling AI GM features at runtime');
        define('AI_GM_RUNTIME_ENABLED', false);
        $GLOBALS['ai_gm_warning'] = 'AI GM 機能には pdo_sqlite 拡張が必要です (未検出)';
    } else if (!is_dir(DB_ROOT)) {
        // DB_ROOT ディレクトリが存在しないか、権限がない
        error_log('[AI GM] DB_ROOT does not exist or is not readable: ' . DB_ROOT);
        define('AI_GM_RUNTIME_ENABLED', false);
        $GLOBALS['ai_gm_warning'] = 'AI GM 機能の DB_ROOT ディレクトリにアクセスできません';
    } else {
        define('AI_GM_RUNTIME_ENABLED', true);
    }
} else {
    define('AI_GM_RUNTIME_ENABLED', false);
}

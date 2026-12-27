<?php
/*========================================================================
AI GM 有効ルーム用のパスワード分離ヘルパー

AI GM 有効ルームでは、`data.xml` の `<head><password>` を空化し、
実パスワードは `r/n/<room_id>/room_auth.php` に PHP 配列リテラルで
格納する (既存 secret_comment_list.php と同じ流儀)。

本ファイルの関数は全て以下の前提で動作:
- 失敗しても呼び出し元を落とさない (全例外を握りつぶして error_log)
- AI GM 未有効のルームや RUNTIME 無効時は no-op (既存ルーム影響ゼロ)

参照設計書:
  document/ai_gm_integration/01_architecture.md §6
  document/ai_gm_integration/05_detailed_specs.md §5.1
========================================================================*/

/**
 * room_auth.php からパスワードを読み出す。
 * 存在しない or 読込失敗なら null を返す。
 *
 * ファイル形式 (secret_comment_list.php と同じ流儀):
 *   <?php
 *   $auth_data['password'] = 'xxxxxxxx';
 *
 * @param string $room_dir  末尾スラッシュ付き
 * @return string|null
 */
function ai_gm_room_auth_load_password($room_dir) {
    $file = $room_dir . 'room_auth.php';
    if (!file_exists($file)) return null;
    $auth_data = array();
    try {
        include $file;
    } catch (Throwable $e) {
        error_log('[AI GM] room_auth load failed: ' . $e->getMessage());
        return null;
    }
    return isset($auth_data['password']) ? (string)$auth_data['password'] : null;
}

/**
 * room_auth.php にパスワードを保存。既存ファイルがあれば他のキーを維持。
 *
 * @param string $room_dir
 * @param string $password  平文、空文字可
 * @return bool 成否
 */
function ai_gm_room_auth_save_password($room_dir, $password) {
    $file = $room_dir . 'room_auth.php';
    $auth_data = array();
    if (file_exists($file)) {
        try {
            include $file;
        } catch (Throwable $e) { /* 読み直せなければ丸ごと新規 */ }
    }
    $auth_data['password'] = (string)$password;

    // <?php で始まり、閉じタグなし、代入のみ (.php 暗黙保護のため出力ゼロを保証)
    $out = "<?php\n";
    foreach ($auth_data as $k => $v) {
        $out .= '$auth_data[' . var_export((string)$k, true) . ']=' . var_export((string)$v, true) . ";\n";
    }
    $result = @file_put_contents($file, $out, LOCK_EX);
    if ($result === false) {
        error_log('[AI GM] room_auth save failed: ' . $file);
        return false;
    }
    @chmod($file, 0600);
    return true;
}

/**
 * ルームが AI GM 有効か判定 (meta.sqlite.rooms.ai_gm_enabled)。
 * AI_GM_RUNTIME_ENABLED=false や meta.sqlite 未接続時は false。
 */
function ai_gm_is_room_enabled($room_id) {
    if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) return false;
    if (!function_exists('ai_gm_meta_db')) {
        $db_file = __DIR__ . '/ai_gm_db.php';
        if (!file_exists($db_file)) return false;
        require_once $db_file;
        if (!function_exists('ai_gm_meta_db')) return false;
    }
    try {
        $pdo = ai_gm_meta_db();
        $stmt = $pdo->prepare('SELECT ai_gm_enabled FROM rooms WHERE room_id = ?');
        $stmt->execute(array($room_id));
        return ((int)$stmt->fetchColumn()) === 1;
    } catch (Throwable $e) {
        error_log('[AI GM] is_room_enabled check failed: ' . $e->getMessage());
        return false;
    }
}

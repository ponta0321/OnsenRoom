<?php
/*========================================================================
AI GM 連携 構造化デバッグロガー

AI_GM_DEBUG_LOG が true のとき、AI_GM_DEBUG_LOG_PATH に JSON Lines 形式で
構造化ログを吐く。本番運用時は無効 (定数 default false)。

ログレベル:
- debug: 全部
- info : debug 以外全部 (開発時のデフォルト)
- warn : 警告以上
- error: エラーのみ

使用例:
  ai_gm_debug('token.verify.start', ['token_head' => substr($token, 0, 8)]);
  ai_gm_info('message.post.ok', ['message_id' => $mid, 'seq' => $seq]);
  ai_gm_warn('rate_limit.exceeded', ['room_id' => $room_id, 'bucket' => $b]);
  ai_gm_error('db.open.failed', ['path' => $path, 'err' => $e->getMessage()]);

全ログに自動で request_id (X-Request-Id ヘッダ or 自動生成) が含まれる。
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// リクエスト ID (per-request 1 つ、トレース用)
// -----------------------------------------------------------------------------

function ai_gm_request_id() {
    static $rid = null;
    if ($rid !== null) return $rid;
    $rid = $_SERVER['HTTP_X_REQUEST_ID'] ?? null;
    if ($rid === null || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $rid)) {
        $rid = bin2hex(random_bytes(6));
    }
    return $rid;
}

// -----------------------------------------------------------------------------
// ログ本体
// -----------------------------------------------------------------------------

function ai_gm_log($level, $event, array $context = []) {
    if (!defined('AI_GM_DEBUG_LOG') || !AI_GM_DEBUG_LOG) return;

    $levels = ['debug' => 0, 'info' => 1, 'warn' => 2, 'error' => 3];
    $min_level = defined('AI_GM_DEBUG_LOG_LEVEL') ? AI_GM_DEBUG_LOG_LEVEL : 'info';
    if (!isset($levels[$level]) || !isset($levels[$min_level])) return;
    if ($levels[$level] < $levels[$min_level]) return;

    $entry = [
        't'       => date('c'),
        'rid'     => ai_gm_request_id(),
        'level'   => $level,
        'event'   => $event,
        'method'  => $_SERVER['REQUEST_METHOD'] ?? null,
        'path'    => isset($_SERVER['REQUEST_URI']) ? strtok($_SERVER['REQUEST_URI'], '?') : null,
        'remote'  => $_SERVER['REMOTE_ADDR'] ?? null,
        'context' => $context,
    ];

    $path = defined('AI_GM_DEBUG_LOG_PATH') ? AI_GM_DEBUG_LOG_PATH : null;
    if ($path === null) return;

    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    @file_put_contents(
        $path,
        json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

function ai_gm_debug($event, array $context = []) { ai_gm_log('debug', $event, $context); }
function ai_gm_info ($event, array $context = []) { ai_gm_log('info',  $event, $context); }
function ai_gm_warn ($event, array $context = []) { ai_gm_log('warn',  $event, $context); }
function ai_gm_err  ($event, array $context = []) { ai_gm_log('error', $event, $context); }

// ai_gm_error は既に api_auth.php で定義済み (エラーレスポンスを返す)
// 混同しないため、本ファイルでは ai_gm_err を使う

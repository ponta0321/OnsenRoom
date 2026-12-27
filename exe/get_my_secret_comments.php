<?php
/*========================================================================
本人向け秘匿本文復元 API (Phase 1 §1.13)

既存 Cookie セッションのみで認証。クライアントから渡される principal は
一切信用せず、$_SESSION['principal_id'] を唯一のソースとする (Muse 指摘 2)。

リクエスト: GET /exe/get_my_secret_comments.php?xml={room_id}[&since={ts}]
  - xml: ルームID (data.xml のベースディレクトリ名)
  - since: (任意) UNIX 秒、これ以降のメッセージのみ返す

レスポンス: 200 JSON
{
  "my_secrets": {
    "<comment_id>": "<復元された text 本文>",
    ...
  }
}

参照設計書:
  document/ai_gm_integration/01_architecture.md §6.3
  document/ai_gm_integration/05_detailed_specs.md §5.2
========================================================================*/

session_start();
require_once __DIR__ . '/../s/common/const.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

// AI GM 機能無効なら 503 (本人向け復元 API も AI GM 連携の一部)
if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    http_response_code(503);
    echo json_encode(['code' => 'service_unavailable']);
    exit;
}

// 本人判定はサーバ側セッションのみ (Muse 指摘 2 の核心)
$my_principal = $_SESSION['principal_id'] ?? '';
if ($my_principal === '') {
    http_response_code(401);
    echo json_encode(['code' => 'unauthorized', 'message' => 'Session required']);
    exit;
}

$room_id_raw = $_GET['xml'] ?? '';
$room_id = basename($room_id_raw);
if ($room_id === '' || $room_id !== $room_id_raw || !preg_match('/^[a-zA-Z0-9_-]+$/', $room_id)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'Invalid room_id']);
    exit;
}

$since = isset($_GET['since']) ? (int)$_GET['since'] : 0;

$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
$secret_file = $room_dir . 'secret_comment_list.php';
if (!file_exists($secret_file)) {
    echo json_encode(['my_secrets' => (object)[]]);
    exit;
}

// secret_comment_list.php は $log_array[<comment_id>] = [date, author, comment, chat_type]
$log_array = [];
try {
    include $secret_file;
} catch (Throwable $e) {
    error_log('[AI GM] secret_comment_list include failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}

// 本人向けのみフィルタ
// プロット (pd&<self>): 発言者本人のみ復元
// シークレットダイス (sd&<self>): 発言者本人のみ復元
// ウィスパー (@<recv>&<send>): 送信者 or 宛先のみ復元
$my_secrets = [];
foreach ($log_array as $cid => $entry) {
    if (!is_array($entry) || !isset($entry[2])) continue;
    $ts = isset($entry[0]) ? (int)$entry[0] : 0;
    if ($since > 0 && $ts < $since) continue;

    $text = (string)$entry[2];
    $is_mine = false;

    if (preg_match('/^pd&([a-zA-Z0-9]+) /', $text, $m)) {
        // プロット: 発言者本人のみ
        if ($m[1] === $my_principal) $is_mine = true;
    } elseif (preg_match('/^sd&([a-zA-Z0-9]+) /', $text, $m)) {
        // シークレットダイス: 発言者本人のみ
        if ($m[1] === $my_principal) $is_mine = true;
    } elseif (preg_match('/^@([a-zA-Z0-9]+)&([a-zA-Z0-9]+) /', $text, $m)) {
        // ウィスパー: 宛先 ($m[1]) or 送信者 ($m[2])
        if ($m[1] === $my_principal || $m[2] === $my_principal) $is_mine = true;
    }

    if ($is_mine) {
        $my_secrets[(string)$cid] = $text;
    }
}

echo json_encode([
    'my_secrets' => (object)$my_secrets,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

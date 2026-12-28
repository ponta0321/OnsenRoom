<?php
/*========================================================================
Phase 3.6: ハンドアウト既読マーク (Cookie セッション認証)

リクエスト: POST /exe/mark_handout_read.php?xml={room_id}
  body (application/json): { "handout_id": "ho_..." }
レスポンス: { "read_at": "...", "first_read": bool }

- 自分の read_receipts にだけ書き込める (他人の既読は操作不可)
- 初回の既読時のみ events に handout_read を記録 (first_read=true)
- 既に読んでいる場合は冪等 (read_at を返すが events は記録しない)
========================================================================*/

session_start();
require_once __DIR__ . '/../s/common/const.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    http_response_code(503); echo json_encode(['code' => 'service_unavailable']); exit;
}
$my_principal = $_SESSION['principal_id'] ?? '';
if ($my_principal === '') {
    http_response_code(401); echo json_encode(['code' => 'unauthorized']); exit;
}
$room_id_raw = $_GET['xml'] ?? '';
$room_id = basename($room_id_raw);
if ($room_id === '' || $room_id !== $room_id_raw || !preg_match('/^[a-zA-Z0-9_-]+$/', $room_id)) {
    http_response_code(400); echo json_encode(['code' => 'validation_error']); exit;
}
$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
if (!file_exists($room_dir . 'data.xml')) {
    http_response_code(404); echo json_encode(['code' => 'not_found']); exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
$handout_id = (is_array($body) && isset($body['handout_id'])) ? (string)$body['handout_id'] : '';
if (!preg_match('/^ho_[a-f0-9]+$/', $handout_id)) {
    http_response_code(400); echo json_encode(['code' => 'validation_error', 'message' => 'handout_id の形式が正しくありません。']); exit;
}

require_once DIR_ROOT . 's/common/ai_gm_db.php';
require_once DIR_ROOT . 's/common/api_auth.php';
require_once DIR_ROOT . 's/common/api_handout_handlers.php';
require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';

try {
    $result = ai_gm_handout_mark_read($room_id, $handout_id, $my_principal);
} catch (Throwable $e) {
    error_log('[handout] mark_read failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

if (isset($result['error'])) {
    $code_map = ['not_found' => 404, 'invalid_handout_id' => 400, 'invalid_participant_id' => 400];
    $http = $code_map[$result['error']] ?? 400;
    http_response_code($http);
    echo json_encode(['code' => $result['error']]);
    exit;
}

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

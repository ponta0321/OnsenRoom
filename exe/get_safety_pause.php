<?php
/*========================================================================
Phase 3.9: セーフティ一時停止 状態取得 (Cookie セッション)

GET /exe/get_safety_pause.php?xml={room_id}
レスポンス: { active, requested_at, released_at, request_count, am_i_requester, version }

am_i_requester は「自分 (Cookie session の principal_id) が発動者か」
を示すフラグ。他人が発動者の時は false (匿名性担保)。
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

require_once DIR_ROOT . 's/common/ai_gm_db.php';
require_once DIR_ROOT . 's/common/api_auth.php';
require_once DIR_ROOT . 's/common/api_safety_handlers.php';

try {
    $state = ai_gm_safety_fetch($room_id);
} catch (Throwable $e) {
    error_log('[safety_pause] get failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

echo json_encode(ai_gm_safety_to_json($state, $my_principal), JSON_UNESCAPED_UNICODE);

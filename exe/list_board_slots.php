<?php
/*========================================================================
Phase 3.1-bis: ボードスロット一覧取得 (Cookie セッション)

GET /exe/list_board_slots.php?xml={room_id}
レスポンス: { slots: [...meta], total: N }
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
require_once DIR_ROOT . 's/common/api_board_slot_handlers.php';

try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $all = ai_gm_board_slot_load_all($pdo);
    $out = array_map('ai_gm_board_slot_meta', $all);
} catch (Throwable $e) {
    error_log('[board_slot] list failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

echo json_encode([
    'slots' => $out,
    'total' => count($out),
], JSON_UNESCAPED_UNICODE);

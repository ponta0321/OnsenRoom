<?php
/*========================================================================
Phase 3.6: ハンドアウト詳細取得 (Cookie セッション認証)

リクエスト: GET /exe/get_handout.php?xml={room_id}&ho={handout_id}
レスポンス: { "handout": {...} } or 404

- フラット権限 + 可視範囲フィルタ (api_handout_handlers.php と共通ロジック)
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
$handout_id = $_GET['ho'] ?? '';
if (!preg_match('/^ho_[a-f0-9]+$/', $handout_id)) {
    http_response_code(400); echo json_encode(['code' => 'validation_error', 'message' => 'handout_id の形式が正しくありません。']); exit;
}
$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
if (!file_exists($room_dir . 'data.xml')) {
    http_response_code(404); echo json_encode(['code' => 'not_found']); exit;
}

require_once DIR_ROOT . 's/common/ai_gm_db.php';
require_once DIR_ROOT . 's/common/api_auth.php';
require_once DIR_ROOT . 's/common/api_handout_handlers.php';

try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $rec = ai_gm_handout_load($pdo, $handout_id);
    if (!$rec) {
        http_response_code(404); echo json_encode(['code' => 'not_found']); exit;
    }
    $p = ai_gm_handout_project_for($rec, $my_principal);
    if ($p === null) {
        http_response_code(404); echo json_encode(['code' => 'not_found']); exit;
    }
} catch (Throwable $e) {
    error_log('[handout] get_handout failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

echo json_encode(['handout' => $p], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

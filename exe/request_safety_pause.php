<?php
/*========================================================================
Phase 3.9: セーフティ一時停止 発動 (Cookie セッション、匿名)

POST /exe/request_safety_pause.php?xml={room_id}
レスポンス: { state, is_newly_activated }

- 誰でも (参加者・観戦者) 発動可
- 匿名: events には発動者 pid を含めない
- 冪等: 既に active なら is_newly_activated=false で同じ state を返す
- 連動: 発動時に meta.sqlite の rooms.ai_gm_paused も 1 に set (AI GM 即停止)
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
require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';

try {
    $result = ai_gm_safety_do_request(
        $room_id,
        'user:' . $my_principal,
        $my_principal,
        'cookie_session'
    );
} catch (Throwable $e) {
    error_log('[safety_pause] request failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

echo json_encode([
    'state' => ai_gm_safety_to_json($result['state'], $my_principal),
    'is_newly_activated' => $result['is_newly_activated'],
    'seq' => $result['seq'],
], JSON_UNESCAPED_UNICODE);

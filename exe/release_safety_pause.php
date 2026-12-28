<?php
/*========================================================================
Phase 3.9: セーフティ一時停止 解除 (Cookie セッション)

POST /exe/release_safety_pause.php?xml={room_id}
レスポンス: { state, is_newly_released } または 403 forbidden_release

解除可能な人:
- ホスト (ルーム creator == my_principal)
- 発動者本人 (gm_store の requested_by_hint 一致)

冪等: 既に非 active なら is_newly_released=false で同じ state を返す。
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

// ホスト判定: data.xml の creator と一致
$is_host = false;
try {
    require_once DIR_ROOT . 's/common/basicfunction.php';
    require_once DIR_ROOT . 's/common/function.php';
    $xml = autoloadXmlFile($room_dir . 'data.xml', $room_dir . 'data-mirror.xml');
    if ($xml !== false) {
        $creator = (string)$xml->head->creator;
        if ($creator !== '' && $creator === $my_principal) {
            $is_host = true;
        }
    }
} catch (Throwable $e) {
    error_log('[safety_pause] creator check failed: ' . $e->getMessage());
}

try {
    $result = ai_gm_safety_do_release(
        $room_id,
        'user:' . $my_principal,
        $my_principal,
        $is_host,
        false,  // Cookie 経由は AI GM 特権なし
        'cookie_session'
    );
} catch (Throwable $e) {
    error_log('[safety_pause] release failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

if ($result['error'] === 'forbidden_release') {
    http_response_code(403);
    echo json_encode([
        'code' => 'forbidden_release',
        'message' => 'セーフティ解除の権限がありません。発動者本人またはルームのホストのみ解除できます。',
    ]);
    exit;
}

echo json_encode([
    'state' => ai_gm_safety_to_json($result['state'], $my_principal),
    'is_newly_released' => $result['is_newly_released'],
    'seq' => $result['seq'],
], JSON_UNESCAPED_UNICODE);

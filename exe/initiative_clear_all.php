<?php
/*========================================================================
Phase 3.7: イニシアチブ 全クリア (Cookie セッション認証、フラット権限)

戦闘終了。全キャラの initiative_value を空に + round=0, current=0。
AI GM 有効化を要求しない。

リクエスト: POST /exe/initiative_clear_all.php?xml={room_id}
  body (optional): { "keep_values": true }
    true 指定時は値を残して round のみ 0 に戻す (次戦闘で同じ値を再利用する想定)

レスポンス 200: { "round": 0, "current": 0, "keep_values": bool, "reason": "clear-all" }
========================================================================*/

session_start();
require('../s/common/core.php');
require_once DIR_ROOT . 's/common/basicfunction.php';
require_once DIR_ROOT . 's/common/function.php';
require_once DIR_ROOT . 's/common/exefunction.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

$my_principal = $_SESSION['principal_id'] ?? '';
if ($my_principal === '') {
    http_response_code(401);
    echo json_encode(['code' => 'unauthorized']);
    exit;
}
$room_id_raw = $_GET['xml'] ?? '';
$room_id = basename($room_id_raw);
if ($room_id === '' || $room_id !== $room_id_raw || !preg_match('/^[a-zA-Z0-9_-]+$/', $room_id)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error']);
    exit;
}
$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
$room_file = $room_dir . 'data.xml';
$room_mirror = $room_dir . 'data-mirror.xml';
if (!file_exists($room_file)) {
    http_response_code(404);
    echo json_encode(['code' => 'not_found']);
    exit;
}

$raw = file_get_contents('php://input');
$body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
if (!is_array($body)) $body = [];
$keep_values = !empty($body['keep_values']);

$exfilelock = new classFileLock($room_dir, $room_id . '_lockfile', 5);
if (!$exfilelock->flock($room_dir)) {
    http_response_code(503);
    echo json_encode(['code' => 'lock_busy']);
    exit;
}
try {
    $xml = autoloadXmlFile($room_file, $room_mirror);
    if ($xml === false) throw new Exception('data.xml load failed');
    if (!$keep_values && isset($xml->body->character)) {
        $n = couting($xml->body->character);
        for ($i = 0; $i < $n; $i++) {
            if (isset($xml->body->character[$i]->initiative_value)) {
                $xml->body->character[$i]->initiative_value = '';
            } else {
                $xml->body->character[$i]->addChild('initiative_value', '');
            }
        }
    }
    if (isset($xml->head->initiative_round)) $xml->head->initiative_round = '0';
    else $xml->head->addChild('initiative_round', '0');
    if (isset($xml->head->initiative_current)) $xml->head->initiative_current = '0';
    else $xml->head->addChild('initiative_current', '0');

    if (!saveRoomXmlFile($xml, $room_file, $my_principal, $my_principal, 0)) {
        throw new Exception('saveRoomXmlFile failed');
    }
} catch (Throwable $e) {
    $exfilelock->unflock($room_dir);
    error_log('[initiative] clear-all failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}
$exfilelock->unflock($room_dir);

if (defined('AI_GM_RUNTIME_ENABLED') && AI_GM_RUNTIME_ENABLED) {
    try {
        require_once DIR_ROOT . 's/common/ai_gm_db.php';
        require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';
        ai_gm_hook_event($room_id, 'initiative_round_changed', 'user:' . $my_principal, [
            'round'       => 0,
            'current'     => 0,
            'reason'      => 'clear-all',
            'keep_values' => $keep_values,
            'actor_mode'  => 'cookie_session',
        ]);
    } catch (Throwable $e) {
        error_log('[initiative] event hook failed: ' . $e->getMessage());
    }
}

echo json_encode([
    'round'       => 0,
    'current'     => 0,
    'keep_values' => $keep_values,
    'reason'      => 'clear-all',
], JSON_UNESCAPED_UNICODE);

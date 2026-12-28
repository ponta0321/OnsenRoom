<?php
/*========================================================================
Phase 3.7: イニシアチブ リセット (Cookie セッション認証、フラット権限)

ラウンドを 1 に、現手番を最大値に戻す。値は保持。
AI GM 有効化を要求しない。

リクエスト: POST /exe/initiative_reset.php?xml={room_id}
レスポンス 200: { "round": 1, "current": X, "reason": "reset" }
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

$exfilelock = new classFileLock($room_dir, $room_id . '_lockfile', 5);
if (!$exfilelock->flock($room_dir)) {
    http_response_code(503);
    echo json_encode(['code' => 'lock_busy']);
    exit;
}
try {
    $xml = autoloadXmlFile($room_file, $room_mirror);
    if ($xml === false) throw new Exception('data.xml load failed');

    $max = null;
    if (isset($xml->body->character)) {
        $n = couting($xml->body->character);
        for ($i = 0; $i < $n; $i++) {
            $raw = isset($xml->body->character[$i]->initiative_value)
                ? (string)$xml->body->character[$i]->initiative_value : '';
            if ($raw !== '' && is_numeric($raw)) {
                $v = (float)$raw;
                if ($max === null || $v > $max) $max = $v;
            }
        }
    }
    if ($max === null) {
        $exfilelock->unflock($room_dir);
        http_response_code(422);
        echo json_encode(['code' => 'no_participants']);
        exit;
    }

    if (isset($xml->head->initiative_round)) $xml->head->initiative_round = '1';
    else $xml->head->addChild('initiative_round', '1');
    if (isset($xml->head->initiative_current)) $xml->head->initiative_current = (string)$max;
    else $xml->head->addChild('initiative_current', (string)$max);

    if (!saveRoomXmlFile($xml, $room_file, $my_principal, $my_principal, 0)) {
        throw new Exception('saveRoomXmlFile failed');
    }
} catch (Throwable $e) {
    $exfilelock->unflock($room_dir);
    error_log('[initiative] reset failed: ' . $e->getMessage());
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
            'round'      => 1,
            'current'    => $max,
            'reason'     => 'reset',
            'actor_mode' => 'cookie_session',
        ]);
    } catch (Throwable $e) {
        error_log('[initiative] event hook failed: ' . $e->getMessage());
    }
}

echo json_encode([
    'round'   => 1,
    'current' => $max,
    'reason'  => 'reset',
], JSON_UNESCAPED_UNICODE);

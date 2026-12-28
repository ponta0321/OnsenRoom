<?php
/*========================================================================
Phase 3.7: イニシアチブ状態取得 (Cookie セッション認証、全参加者が参照可)

リクエスト: GET /exe/get_initiative.php?xml={room_id}
レスポンス: { "round": int, "current": float|null, "order": [{...}] }

戦闘ツールバー UI の初期化・ポーリング用。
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

try {
    $xml = autoloadXmlFile($room_file, $room_mirror);
    if ($xml === false) throw new Exception('data.xml load failed');
    $round = isset($xml->head->initiative_round) ? (int)$xml->head->initiative_round : 0;
    $current = isset($xml->head->initiative_current) ? (float)$xml->head->initiative_current : 0;
    $order = [];
    if (isset($xml->body->character)) {
        $n = couting($xml->body->character);
        for ($i = 0; $i < $n; $i++) {
            $c = $xml->body->character[$i];
            $raw = isset($c->initiative_value) ? (string)$c->initiative_value : '';
            $value = ($raw === '' || !is_numeric($raw)) ? null : (float)$raw;
            $order[] = [
                'char_id' => (string)$c->char_id,
                'name'    => (string)$c->char_name,
                'owner'   => (string)$c->char_owner,
                'initiative_value' => $value,
            ];
        }
    }
    usort($order, function ($a, $b) {
        if ($a['initiative_value'] === null && $b['initiative_value'] === null) return 0;
        if ($a['initiative_value'] === null) return 1;
        if ($b['initiative_value'] === null) return -1;
        if ($a['initiative_value'] == $b['initiative_value']) return 0;
        return ($a['initiative_value'] > $b['initiative_value']) ? -1 : 1;
    });
    $has_participant = $round > 0;
    foreach ($order as &$e) {
        $e['is_current'] = $has_participant && $e['initiative_value'] !== null
            && (float)$e['initiative_value'] === (float)$current;
    }
    unset($e);
    echo json_encode([
        'round' => $round,
        'current' => $has_participant ? (float)$current : null,
        'order' => $order,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('[initiative] get_initiative failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
}

<?php
/*========================================================================
Phase 3.7: イニシアチブ値の設定 (Cookie セッション認証、PL 自身のキャラのみ)

認証は $_SESSION['principal_id']。POST の principal は信用しない。
対象キャラが自分の所有 (char_owner == my_principal) でない場合は 403。

リクエスト: POST /exe/set_initiative.php?xml={room_id}
  body (application/json): { "char_id": "...", "value": N | null }
    - null or "" → initiative_value を空に (未参加扱い)
    - 数値 → data.xml body の <character> を更新 + キャラ XML 側 (classCharacter 経由) も更新

レスポンス 200: { "char_id": "...", "value": "<正規化後>" | "", "updated_at": ISO8601 }
========================================================================*/

session_start();
require('../s/common/core.php');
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
    echo json_encode(['code' => 'validation_error', 'message' => 'invalid room_id']);
    exit;
}

$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
$room_file = $room_dir . 'data.xml';
$room_mirror = $room_dir . 'data-mirror.xml';
if (!file_exists($room_file)) {
    http_response_code(404);
    echo json_encode(['code' => 'not_found', 'message' => 'room not found']);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'JSON body required']);
    exit;
}

$char_id = isset($body['char_id']) ? (string)$body['char_id'] : '';
if (!preg_match('/^[a-zA-Z0-9_-]+$/', $char_id)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'invalid char_id']);
    exit;
}

// 値正規化 (classCharacter::getParam と同じルール、ここでも軽く)
$value_str = '';
if (array_key_exists('value', $body) && $body['value'] !== null && $body['value'] !== '') {
    $v = $body['value'];
    if (!is_numeric($v)) {
        http_response_code(400);
        echo json_encode(['code' => 'validation_error', 'message' => 'value must be numeric or null']);
        exit;
    }
    $n = (float)$v;
    if ($n < -9999 || $n > 9999) {
        http_response_code(400);
        echo json_encode(['code' => 'validation_error', 'message' => 'value out of range (-9999..9999)']);
        exit;
    }
    if (abs($n - floor($n)) < 1e-9) {
        $value_str = (string)(int)$n;
    } else {
        $value_str = rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }
}

$exfilelock = new classFileLock($room_dir, $room_id . '_lockfile', 5);
if (!$exfilelock->flock($room_dir)) {
    http_response_code(503);
    echo json_encode(['code' => 'lock_busy']);
    exit;
}
try {
    $room_xml = autoloadXmlFile($room_file, $room_mirror);
    if ($room_xml === false) {
        throw new Exception('data.xml load failed');
    }
    $target_found = false;
    $is_owner = false;
    if (isset($room_xml->body->character)) {
        $cnt = couting($room_xml->body->character);
        for ($i = 0; $i < $cnt; $i++) {
            if ((string)$room_xml->body->character[$i]->char_id === $char_id) {
                $target_found = true;
                $owner = (string)$room_xml->body->character[$i]->char_owner;
                if ($owner === $my_principal) {
                    $is_owner = true;
                    if (isset($room_xml->body->character[$i]->initiative_value)) {
                        $room_xml->body->character[$i]->initiative_value = $value_str;
                    } else {
                        $room_xml->body->character[$i]->addChild('initiative_value', $value_str);
                    }
                }
                break;
            }
        }
    }
    if (!$target_found) {
        $exfilelock->unflock($room_dir);
        http_response_code(404);
        echo json_encode(['code' => 'character_not_found']);
        exit;
    }
    if (!$is_owner) {
        $exfilelock->unflock($room_dir);
        http_response_code(403);
        echo json_encode(['code' => 'forbidden', 'message' => 'not your character']);
        exit;
    }
    if (!saveRoomXmlFile($room_xml, $room_file, $my_principal, $my_principal, 0)) {
        throw new Exception('saveRoomXmlFile failed');
    }
} catch (Throwable $e) {
    $exfilelock->unflock($room_dir);
    error_log('[initiative] set_initiative failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}
$exfilelock->unflock($room_dir);

// キャラ個別 XML 側にも反映 (永続化、ロビー再取得後も残るように)
try {
    $char = new classCharacter;
    if ($char->load($room_id, $char_id, $my_principal)) {
        $char->initiative_value = $value_str;
        $char->save();
    }
} catch (Throwable $e) {
    error_log('[initiative] classCharacter save failed: ' . $e->getMessage());
    // ベストエフォート: data.xml は書けたので致命ではない
}

// AI GM events hook
if (defined('AI_GM_RUNTIME_ENABLED') && AI_GM_RUNTIME_ENABLED) {
    try {
        require_once DIR_ROOT . 's/common/ai_gm_db.php';
        require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';
        ai_gm_hook_event($room_id, 'character_initiative_changed', 'user:' . $my_principal, [
            'char_id'    => $char_id,
            'value'      => $value_str === '' ? null : (float)$value_str,
            'actor_mode' => 'cookie_session',
        ]);
    } catch (Throwable $e) {
        error_log('[initiative] event hook failed: ' . $e->getMessage());
    }
}

echo json_encode([
    'char_id'    => $char_id,
    'value'      => $value_str === '' ? null : (float)$value_str,
    'updated_at' => date('c'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

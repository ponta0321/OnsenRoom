<?php
/*========================================================================
Phase 3.7: イニシアチブ次手番 (Cookie セッション認証、フラット権限)

既存の HP/MHP 等と同じく「ルーム内の誰もが戦闘進行できる」設計。
AI GM 有効化を要求しない (本機能はオンセンルーム単体で完結する)。

リクエスト: POST /exe/initiative_next_turn.php?xml={room_id}

レスポンス 200:
  { "round": N, "current": X, "reason": "next-turn" }

- DodontoF ロジック: 現 current より小さい最大値へ、見つからなければ max+round+1
- 値を持つキャラが 1 体もなければ 422
- AI GM 有効ルームなら events に initiative_round_changed を記録 (ベストエフォート)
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

    // 全キャラ値収集 (降順ユニーク)
    $values = [];
    if (isset($xml->body->character)) {
        $n = couting($xml->body->character);
        for ($i = 0; $i < $n; $i++) {
            $raw = isset($xml->body->character[$i]->initiative_value)
                ? (string)$xml->body->character[$i]->initiative_value : '';
            if ($raw !== '' && is_numeric($raw)) {
                $v = (float)$raw;
                if (!in_array($v, $values, true)) $values[] = $v;
            }
        }
    }
    if (count($values) === 0) {
        $exfilelock->unflock($room_dir);
        http_response_code(422);
        echo json_encode(['code' => 'no_participants',
            'message' => 'no character has initiative_value']);
        exit;
    }
    rsort($values);
    $max = $values[0];

    $cur_round = isset($xml->head->initiative_round) ? (int)$xml->head->initiative_round : 0;
    $cur_cur   = isset($xml->head->initiative_current) ? (float)$xml->head->initiative_current : 0;

    if ($cur_round === 0) {
        $new_round = 1;
        $new_current = $max;
    } else {
        $next = null;
        foreach ($values as $v) {
            if ($v < $cur_cur) { $next = $v; break; }
        }
        if ($next === null) {
            $new_round = $cur_round + 1;
            $new_current = $max;
        } else {
            $new_round = $cur_round;
            $new_current = $next;
        }
    }

    if (isset($xml->head->initiative_round)) {
        $xml->head->initiative_round = (string)$new_round;
    } else {
        $xml->head->addChild('initiative_round', (string)$new_round);
    }
    if (isset($xml->head->initiative_current)) {
        $xml->head->initiative_current = (string)$new_current;
    } else {
        $xml->head->addChild('initiative_current', (string)$new_current);
    }

    if (!saveRoomXmlFile($xml, $room_file, $my_principal, $my_principal, 0)) {
        throw new Exception('saveRoomXmlFile failed');
    }
} catch (Throwable $e) {
    $exfilelock->unflock($room_dir);
    error_log('[initiative] next-turn failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}
$exfilelock->unflock($room_dir);

// events ベストエフォート (AI GM 有効時のみ)
if (defined('AI_GM_RUNTIME_ENABLED') && AI_GM_RUNTIME_ENABLED) {
    try {
        require_once DIR_ROOT . 's/common/ai_gm_db.php';
        require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';
        ai_gm_hook_event($room_id, 'initiative_round_changed', 'user:' . $my_principal, [
            'round'      => $new_round,
            'current'    => $new_current,
            'prev_round' => $cur_round,
            'prev_current' => $cur_cur,
            'reason'     => 'next-turn',
            'actor_mode' => 'cookie_session',
        ]);
    } catch (Throwable $e) {
        error_log('[initiative] event hook failed: ' . $e->getMessage());
    }
}

echo json_encode([
    'round'   => $new_round,
    'current' => $new_current,
    'reason'  => 'next-turn',
], JSON_UNESCAPED_UNICODE);

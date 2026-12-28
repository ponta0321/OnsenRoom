<?php
/*========================================================================
Phase 3.8: 自分の宣言完了トグル (Cookie セッション認証)

PL が自分の「宣言完了」状態を done / not_done に切替える。
認証は $_SESSION['principal_id'] のみ、クライアントから渡される principal は信用しない。

リクエスト: POST /exe/set_my_declaration.php?xml={room_id}
  body (application/json): { "done": true | false }

レスポンス 200 JSON:
  { "done": bool, "updated_at": ISO8601, "my_participant_id": "<pid>" }

- 冪等: 既に done=true のときに done=true を送っても 200 (updated_at は更新)
- イベント: declaration_set を events に記録
- ルーム不在 (data.xml 無) → 404
========================================================================*/

session_start();
require_once __DIR__ . '/../s/common/const.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    http_response_code(503);
    echo json_encode(['code' => 'service_unavailable']);
    exit;
}

$my_principal = $_SESSION['principal_id'] ?? '';
if ($my_principal === '') {
    http_response_code(401);
    echo json_encode(['code' => 'unauthorized', 'message' => 'Session required']);
    exit;
}

$room_id_raw = $_GET['xml'] ?? '';
$room_id = basename($room_id_raw);
if ($room_id === '' || $room_id !== $room_id_raw || !preg_match('/^[a-zA-Z0-9_-]+$/', $room_id)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'Invalid room_id']);
    exit;
}

$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
if (!file_exists($room_dir . 'data.xml')) {
    http_response_code(404);
    echo json_encode(['code' => 'not_found', 'message' => 'Room not found']);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body) || !array_key_exists('done', $body)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'done (bool) is required']);
    exit;
}
$want_done = !empty($body['done']);

require_once DIR_ROOT . 's/common/ai_gm_db.php';
require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';

$now = date('c');
try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $pdo->exec('BEGIN IMMEDIATE');
    $in_tx = true;
    $stmt = $pdo->prepare('SELECT value_json, version FROM kv WHERE key = ?');
    $stmt->execute(['declaration:state']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $cur_value = ($row && isset($row['value_json'])) ? json_decode($row['value_json'], true) : null;
    if (!is_array($cur_value) || !isset($cur_value['participants']) || !is_array($cur_value['participants'])) {
        $cur_value = ['participants' => new stdClass()];
    }
    // participants は連想配列として扱う
    $parts = is_object($cur_value['participants']) ? (array)$cur_value['participants'] : $cur_value['participants'];

    if ($want_done) {
        $parts[$my_principal] = ['done' => true, 'done_at' => $now];
    } else {
        unset($parts[$my_principal]);
    }
    $cur_value['participants'] = (object)$parts;
    $encoded = json_encode($cur_value, JSON_UNESCAPED_UNICODE);
    $new_version = $row ? ((int)$row['version'] + 1) : 1;

    if ($row) {
        $up = $pdo->prepare('UPDATE kv SET value_json=?, tags=NULL, version=?, updated_at=? WHERE key=?');
        $up->execute([$encoded, $new_version, $now, 'declaration:state']);
    } else {
        $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, NULL, ?, ?)');
        $ins->execute(['declaration:state', $encoded, $new_version, $now]);
    }
    $pdo->exec('COMMIT');
    $in_tx = false;
} catch (Throwable $e) {
    if (!empty($in_tx)) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) { /* ignore */ }
    }
    error_log('[AI GM] set_my_declaration failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}

// events に記録 (api_events.php の ai_gm_hook_event を使う)
try {
    ai_gm_hook_event($room_id, 'declaration_set', 'user:' . $my_principal, [
        'participant_id' => $my_principal,
        'done'           => $want_done,
        'actor_mode'     => 'cookie_session',
    ]);
} catch (Throwable $e) {
    error_log('[AI GM] declaration event hook failed: ' . $e->getMessage());
}

echo json_encode([
    'done'              => $want_done,
    'updated_at'        => $now,
    'my_participant_id' => $my_principal,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

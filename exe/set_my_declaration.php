<?php
/*========================================================================
Phase 3.8 (v3): キャラ単位の宣言完了トグル (Cookie セッション認証、フラット権限)

ルームの参加者 (session あり) ならどのキャラでも宣言完了状態を切替可能。
離席プレイヤのキャラも他プレイヤが代行で進行できるようにするため、
owner === my_principal 制限は撤廃 (既存 HP/MP/メモ編集と同じフラット権限)。
荒らしは「ユーザ間で解決」を原則とし、ツール側で制限しない。

認証は $_SESSION['principal_id'] のみ、クライアントから渡される principal は信用しない。

リクエスト: POST /exe/set_my_declaration.php?xml={room_id}
  body (application/json): { "char_id": "...", "done": true | false }

レスポンス 200 JSON:
  { "char_id": "...", "done": bool, "updated_at": ISO8601 }

データ構造 (gm_store[declaration:state]):
  { "characters": { "<char_id>": { "done": true, "done_at": "...", "owner": "<pid>", "set_by": "<pid>" } } }
  owner  = キャラ本来の所有者 (data.xml char_owner)
  set_by = 実際に done 操作をしたプレイヤー (監査用)

- 冪等: 既に done=true のときに done=true を送っても 200 (updated_at は更新)
- イベント: declaration_set を events に記録 (char_id, owner, set_by, done)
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
$room_file = $room_dir . 'data.xml';
$room_mirror = $room_dir . 'data-mirror.xml';
if (!file_exists($room_file)) {
    http_response_code(404);
    echo json_encode(['code' => 'not_found', 'message' => 'Room not found']);
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body) || !array_key_exists('done', $body) || !array_key_exists('char_id', $body)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'char_id and done (bool) are required']);
    exit;
}
$char_id = (string)$body['char_id'];
if (!preg_match('/^[a-zA-Z0-9_-]+$/', $char_id)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'Invalid char_id']);
    exit;
}
$want_done = !empty($body['done']);

// char_owner を data.xml から確認 (自分のキャラかチェック)
require_once DIR_ROOT . 's/common/basicfunction.php';
require_once DIR_ROOT . 's/common/function.php';
require_once DIR_ROOT . 's/common/exefunction.php';
$xml = autoloadXmlFile($room_file, $room_mirror);
if ($xml === false) {
    http_response_code(500);
    echo json_encode(['code' => 'internal_error', 'message' => 'data.xml load failed']);
    exit;
}
$found_owner = null;
if (isset($xml->body->character)) {
    $n = couting($xml->body->character);
    for ($i = 0; $i < $n; $i++) {
        if ((string)$xml->body->character[$i]->char_id === $char_id) {
            $found_owner = (string)$xml->body->character[$i]->char_owner;
            break;
        }
    }
}
if ($found_owner === null) {
    http_response_code(404);
    echo json_encode(['code' => 'character_not_found']);
    exit;
}
// Phase 3.8 v3: owner != my_principal でも操作可 (離席対応、フラット権限)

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
    if (!is_array($cur_value) || !isset($cur_value['characters']) || !is_array($cur_value['characters'])) {
        $cur_value = ['characters' => new stdClass()];
    }
    $chars = is_object($cur_value['characters']) ? (array)$cur_value['characters'] : $cur_value['characters'];

    if ($want_done) {
        $chars[$char_id] = [
            'done'    => true,
            'done_at' => $now,
            'owner'   => $found_owner,    // キャラ本来の所有者
            'set_by'  => $my_principal,   // 実際に done にしたプレイヤー (監査用)
        ];
    } else {
        unset($chars[$char_id]);
    }
    $cur_value['characters'] = (object)$chars;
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

try {
    ai_gm_hook_event($room_id, 'declaration_set', 'user:' . $my_principal, [
        'char_id'    => $char_id,
        'owner'      => $found_owner,
        'set_by'     => $my_principal,
        'done'       => $want_done,
        'actor_mode' => 'cookie_session',
    ]);
} catch (Throwable $e) {
    error_log('[AI GM] declaration event hook failed: ' . $e->getMessage());
}

echo json_encode([
    'char_id'    => $char_id,
    'done'       => $want_done,
    'updated_at' => $now,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

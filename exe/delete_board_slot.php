<?php
/*========================================================================
Phase 3.1-bis: ボードスロット削除 (Cookie セッション)

POST /exe/delete_board_slot.php?xml={room_id}
  body (application/json):
    - { "slot_id": "slot_xxxx" }: slot_id 直接指定
    - { "label": "探索ボード" }: ラベルで検索して削除
レスポンス: { deleted: true, slot_id, label }

フラット権限: ルーム参加者誰でも可。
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
require_once DIR_ROOT . 's/common/api_board_slot_handlers.php';
require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
$body = is_array($body) ? $body : [];
$slot_id = $body['slot_id'] ?? null;
$label   = $body['label']   ?? null;

try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    if ($slot_id !== null && $slot_id !== '') {
        if (!preg_match('/^slot_(default|[a-f0-9]+)$/', (string)$slot_id)) {
            http_response_code(400);
            echo json_encode(['code' => 'validation_error', 'message' => 'slot_id の形式が正しくありません。']);
            exit;
        }
        $rec = ai_gm_board_slot_load($pdo, $slot_id);
    } elseif ($label !== null && $label !== '') {
        $rec = ai_gm_board_slot_find_by_label($room_id, (string)$label);
    } else {
        http_response_code(400);
        echo json_encode(['code' => 'validation_error', 'message' => 'slot_id または label の指定が必要です。']);
        exit;
    }

    if (!$rec) {
        http_response_code(404);
        echo json_encode(['code' => 'not_found', 'message' => '対象のボードスロットが見つかりません。']);
        exit;
    }

    $del = $pdo->prepare('DELETE FROM kv WHERE key = ?');
    $del->execute([ai_gm_board_slot_key($rec['slot_id'])]);

    try {
        ai_gm_hook_event($room_id, 'board_slot_deleted', 'user:' . $my_principal, [
            'slot_id'    => $rec['slot_id'] ?? null,
            'label'      => $rec['label'] ?? null,
            'actor_mode' => 'cookie_session',
        ]);
    } catch (Throwable $e) {
        error_log('[board_slot] deleted event hook failed: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    error_log('[board_slot] delete failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

echo json_encode([
    'deleted' => true,
    'slot_id' => $rec['slot_id'] ?? null,
    'label'   => $rec['label'] ?? null,
], JSON_UNESCAPED_UNICODE);

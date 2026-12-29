<?php
/*========================================================================
Phase 3.1-bis: ボードスロット保存 (Cookie セッション、既存 /bs 置換)

POST /exe/save_board_slot.php?xml={room_id}
  body (application/json):
    - { } or 未指定: 無名スロット slot_default に上書き保存 (既存 /bs 互換)
    - { "label": "探索ボード" }: ラベル付きスロットを新規作成 or 同ラベルを上書き

レスポンス: { slot: {...meta}, created: bool }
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

$label_raw = $body['label'] ?? null;
// ラベル検証
$label = null;
if ($label_raw !== null && $label_raw !== '') {
    if (!is_string($label_raw)) {
        http_response_code(400); echo json_encode(['code' => 'validation_error', 'message' => 'label は文字列で指定してください。']); exit;
    }
    $label = trim($label_raw);
    if (mb_strlen($label) > AI_GM_BOARD_SLOT_LABEL_MAX) {
        http_response_code(400);
        echo json_encode(['code' => 'validation_error', 'message' => 'label は ' . AI_GM_BOARD_SLOT_LABEL_MAX . ' 文字以内にしてください。']);
        exit;
    }
    if ($label === '') $label = null;
}

try {
    // 無名スロットは slot_default 固定、ラベル付きは「既存同ラベルがあれば上書き、なければ新規」
    if ($label === null) {
        $slot_id = AI_GM_BOARD_SLOT_DEFAULT_ID;
    } else {
        $existing = ai_gm_board_slot_find_by_label($room_id, $label);
        $slot_id = $existing ? ($existing['slot_id'] ?? ai_gm_board_slot_new_id()) : ai_gm_board_slot_new_id();
    }

    $fields = ai_gm_board_slot_read_from_xml($room_id);
    $now = date('c');
    $record = array_merge($fields, [
        'slot_id'  => $slot_id,
        'label'    => $label,
        'saved_by' => 'user:' . $my_principal,
        'saved_at' => $now,
    ]);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $pdo->exec('BEGIN IMMEDIATE');
    $in_tx = true;
    ai_gm_board_slot_save($pdo, $record);
    $pdo->exec('COMMIT');
    $in_tx = false;

    try {
        ai_gm_hook_event($room_id, 'board_slot_saved', 'user:' . $my_principal, [
            'slot_id'    => $slot_id,
            'label'      => $label,
            'actor_mode' => 'cookie_session',
        ]);
    } catch (Throwable $e) {
        error_log('[board_slot] saved event hook failed: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    if (!empty($in_tx) && isset($pdo)) { try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) {} }
    error_log('[board_slot] save failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

echo json_encode([
    'slot' => ai_gm_board_slot_meta($record),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

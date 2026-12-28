<?php
/*========================================================================
Phase 3.6: ハンドアウト削除 (Cookie セッション認証)

リクエスト: POST /exe/delete_handout.php?xml={room_id}
  body (application/json): { "handout_id": "ho_..." }
レスポンス: { "deleted": true, "handout_id": "..." }

フラット権限: 他人作成の HO も削除可。events に deleted_by で記録。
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

$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
$handout_id = (is_array($body) && isset($body['handout_id'])) ? (string)$body['handout_id'] : '';
if (!preg_match('/^ho_[a-f0-9]+$/', $handout_id)) {
    http_response_code(400); echo json_encode(['code' => 'validation_error', 'message' => 'handout_id の形式が正しくありません。']); exit;
}

require_once DIR_ROOT . 's/common/ai_gm_db.php';
require_once DIR_ROOT . 's/common/api_auth.php';
require_once DIR_ROOT . 's/common/api_handout_handlers.php';
require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';

try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $pdo->exec('BEGIN IMMEDIATE');
    $in_tx = true;
    $rec = ai_gm_handout_load($pdo, $handout_id);
    if (!$rec) {
        $pdo->exec('ROLLBACK'); $in_tx = false;
        http_response_code(404); echo json_encode(['code' => 'not_found']); exit;
    }
    // 編集権限チェック (削除も編集権限と同じルール)
    if (!ai_gm_handout_actor_can_edit($rec, 'user:' . $my_principal, false)) {
        $pdo->exec('ROLLBACK'); $in_tx = false;
        http_response_code(403);
        echo json_encode(['code' => 'forbidden_edit', 'message' => 'このハンドアウトを削除する権限がありません。']);
        exit;
    }
    $del = $pdo->prepare('DELETE FROM kv WHERE key = ?');
    $del->execute(['handout:' . $handout_id]);
    $pdo->exec('COMMIT'); $in_tx = false;

    try {
        ai_gm_hook_event($room_id, 'handout_deleted', 'user:' . $my_principal, [
            'handout_id' => $handout_id,
            'title'      => $rec['title'] ?? '',
            'actor_mode' => 'cookie_session',
        ]);
    } catch (Throwable $e) {
        error_log('[handout] deleted event hook failed: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) {} }
    error_log('[handout] delete_handout failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

echo json_encode([
    'deleted'    => true,
    'handout_id' => $handout_id,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

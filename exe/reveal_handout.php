<?php
/*========================================================================
Phase 3.6: ハンドアウト公開/回収 (Cookie セッション認証)

リクエスト: POST /exe/reveal_handout.php?xml={room_id}
  body (application/json):
    {
      "handout_id": "ho_...",
      "revealed": true | false,        # 省略時 true (= 公開)
      "recipients": [...]              # 省略可。指定するとこの配列を追加で宛先に追加
    }
レスポンス: { "handout": {...} }

フラット権限: 誰でも公開/回収可。events に revealed_by で記録。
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
$want_revealed = true;
if (is_array($body) && array_key_exists('revealed', $body)) {
    $want_revealed = !empty($body['revealed']);
}
$add_recipients = null;
if (is_array($body) && isset($body['recipients']) && is_array($body['recipients'])) {
    $add_recipients = [];
    foreach ($body['recipients'] as $pid) {
        $pid = (string)$pid;
        if (preg_match('/^[a-zA-Z0-9]+$/', $pid) && !in_array($pid, $add_recipients, true)) {
            $add_recipients[] = $pid;
        }
    }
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
    // 編集権限チェック (公開/回収も編集権限と同じルール)
    if (!ai_gm_handout_actor_can_edit($rec, 'user:' . $my_principal, false)) {
        $pdo->exec('ROLLBACK'); $in_tx = false;
        http_response_code(403);
        echo json_encode(['code' => 'forbidden_edit', 'message' => 'このハンドアウトを公開/回収する権限がありません。']);
        exit;
    }
    $now = date('c');
    $new = $rec;
    $new['visibility'] = $want_revealed ? 'revealed' : 'hidden';
    $new['status'] = 'published';
    $new['updated_at'] = $now;
    if ($want_revealed) {
        $new['revealed_at'] = $now;
        $new['revealed_by'] = 'user:' . $my_principal;
    }
    if ($add_recipients !== null) {
        $merged = isset($new['recipients']) && is_array($new['recipients']) ? $new['recipients'] : [];
        foreach ($add_recipients as $p) {
            if (!in_array($p, $merged, true)) $merged[] = $p;
        }
        $new['recipients'] = $merged;
    }
    ai_gm_handout_save($pdo, $new);
    $pdo->exec('COMMIT'); $in_tx = false;

    try {
        ai_gm_hook_event($room_id, 'handout_revealed', 'user:' . $my_principal, [
            'handout_id' => $handout_id,
            'recipients' => $new['recipients'],
            'visibility' => $new['visibility'],
            'actor_mode' => 'cookie_session',
        ]);
    } catch (Throwable $e) {
        error_log('[handout] revealed event hook failed: ' . $e->getMessage());
    }
} catch (Throwable $e) {
    if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) {} }
    error_log('[handout] reveal_handout failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

$p = ai_gm_handout_project_for($new, $my_principal);
echo json_encode(['handout' => $p ?: $new], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

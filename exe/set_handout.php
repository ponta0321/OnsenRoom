<?php
/*========================================================================
Phase 3.6: ハンドアウト作成 or 編集 (Cookie セッション認証)

リクエスト: POST /exe/set_handout.php?xml={room_id}
  body (application/json):
    - handout_id 無し: 新規作成
        {
          "title": "...", "body": "...", "recipients": [...],
          "visibility": "revealed"|"title_only"|"hidden",
          "status": "draft"|"published",
          "pc_slot": 1, "tags": [...]
        }
    - handout_id あり: 編集 (指定フィールドだけ部分更新)
        { "handout_id": "ho_...", "title": "...", ... }

レスポンス:
  { "handout": {...}, "created": bool }

フラット権限: 他人作成の HO も編集可。events に last_edited_by で記録。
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
if (!is_array($body)) {
    http_response_code(400); echo json_encode(['code' => 'validation_error', 'message' => '入力内容に問題があります。']); exit;
}

require_once DIR_ROOT . 's/common/ai_gm_db.php';
require_once DIR_ROOT . 's/common/api_auth.php';
require_once DIR_ROOT . 's/common/api_handout_handlers.php';
require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';

$handout_id = $body['handout_id'] ?? null;
$is_update = ($handout_id !== null && $handout_id !== '');
if ($is_update && !preg_match('/^ho_[a-f0-9]+$/', (string)$handout_id)) {
    http_response_code(400); echo json_encode(['code' => 'validation_error', 'message' => 'handout_id の形式が正しくありません。']); exit;
}

// ai_gm_handout_validate は失敗時に ai_gm_error (= http_response_code + exit) を呼ぶ
$data = ai_gm_handout_validate($body, $is_update);

try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $pdo->exec('BEGIN IMMEDIATE');
    $in_tx = true;
    $now = date('c');
    $created = false;

    if ($is_update) {
        $rec = ai_gm_handout_load($pdo, $handout_id);
        if (!$rec) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            http_response_code(404); echo json_encode(['code' => 'not_found']); exit;
        }
        // 編集権限チェック: Cookie セッションは常に参加者視点 (AI GM Bearer ではない)
        if (!ai_gm_handout_actor_can_edit($rec, 'user:' . $my_principal, false)) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            http_response_code(403);
            echo json_encode(['code' => 'forbidden_edit', 'message' => 'このハンドアウトを編集する権限がありません。']);
            exit;
        }
        $new = array_merge($rec, $data);
        $new['last_edited_by'] = 'user:' . $my_principal;
        $new['updated_at'] = $now;
        if (($rec['visibility'] ?? null) !== 'revealed' && ($new['visibility'] ?? null) === 'revealed') {
            $new['revealed_at'] = $now;
            $new['revealed_by'] = 'user:' . $my_principal;
        }
        $changed = array_keys($data);
        ai_gm_handout_save($pdo, $new);
        $pdo->exec('COMMIT'); $in_tx = false;

        try {
            ai_gm_hook_event($room_id, 'handout_updated', 'user:' . $my_principal, [
                'handout_id'     => $handout_id,
                'changed_fields' => $changed,
                'actor_mode'     => 'cookie_session',
            ]);
        } catch (Throwable $e) {
            error_log('[handout] updated event hook failed: ' . $e->getMessage());
        }
        $result = $new;
    } else {
        $handout_id = ai_gm_handout_new_id();
        $record = array_merge($data, [
            'handout_id'     => $handout_id,
            'attachments'    => [],
            'created_by'     => 'user:' . $my_principal,
            'last_edited_by' => null,
            'revealed_by'    => ($data['visibility'] === 'revealed') ? 'user:' . $my_principal : null,
            'deleted_by'     => null,
            'created_at'     => $now,
            'updated_at'     => $now,
            'revealed_at'    => ($data['visibility'] === 'revealed') ? $now : null,
            'read_receipts'  => [],
        ]);
        ai_gm_handout_save($pdo, $record);
        $pdo->exec('COMMIT'); $in_tx = false;
        $created = true;

        try {
            ai_gm_hook_event($room_id, 'handout_created', 'user:' . $my_principal, [
                'handout_id'      => $handout_id,
                'title'           => $record['title'],
                'recipients'      => $record['recipients'],
                'visibility'      => $record['visibility'],
                'status'          => $record['status'],
                'edit_permission' => $record['edit_permission'],
                'actor_mode' => 'cookie_session',
            ]);
        } catch (Throwable $e) {
            error_log('[handout] created event hook failed: ' . $e->getMessage());
        }
        $result = $record;
    }
} catch (Throwable $e) {
    if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) {} }
    error_log('[handout] set_handout failed: ' . $e->getMessage());
    http_response_code(500); echo json_encode(['code' => 'internal_error']); exit;
}

$p = ai_gm_handout_project_for($result, $my_principal);
http_response_code($created ? 201 : 200);
echo json_encode([
    'handout' => $p ?: $result,
    'created' => $created,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

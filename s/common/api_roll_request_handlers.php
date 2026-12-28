<?php
/*========================================================================
Phase 3.4: 判定要求 (roll-requests) API

- POST   /rooms/{id}/roll-requests                 作成 (GM)
- GET    /rooms/{id}/roll-requests                 一覧 (status フィルタ)
- GET    /rooms/{id}/roll-requests/{req_id}        単体取得
- POST   /rooms/{id}/roll-requests/{req_id}/answer 回答記入 (GM 手動遷移、answer_dice_id で /dice と紐付可)
- POST   /rooms/{id}/roll-requests/{req_id}/cancel 取消 (GM)

採用方針 (Z): サーバは要求の提示と状態管理のみを行い、ダイス自体は PL が
既存の POST /dice で振る (TRPG システム差を吸収するため)。GM が結果を見て
answer を記入し answered に遷移させる。

参照設計書:
  document/ai_gm_integration/02_openapi.yaml /roll-requests (Phase 3)
  document/ai_gm_integration/05_detailed_specs.md §5.4
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// 共通ヘルパ: 要求レコードを JSON 返却形式に整形
// -----------------------------------------------------------------------------

function ai_gm_roll_request_to_json(array $row) {
    return [
        'req_id'                => $row['req_id'],
        'target_participant_id' => $row['target_participant_id'],
        'target_character_id'   => $row['target_character_id'],
        'label'                 => $row['label'],
        'description'           => $row['description'],
        'command_template'      => $row['command_template'],
        'target_value'          => isset($row['target_value']) ? (int)$row['target_value'] : null,
        'status'                => $row['status'],
        'created_at'            => $row['created_at'],
        'created_by'            => $row['created_by'],
        'answered_at'           => $row['answered_at'],
        'answered_by'           => $row['answered_by'],
        'answer_text'           => $row['answer_text'],
        'answer_dice_id'        => $row['answer_dice_id'],
        'answer_success'        => isset($row['answer_success']) ? (bool)$row['answer_success'] : null,
        'canceled_at'           => $row['canceled_at'],
        'canceled_by'           => $row['canceled_by'],
        'cancel_reason'         => $row['cancel_reason'],
    ];
}

function ai_gm_roll_request_fetch($room_id, $req_id) {
    $db = ai_gm_room_db($room_id, 'history');
    $stmt = $db->prepare('SELECT * FROM roll_requests WHERE req_id = ?');
    $stmt->execute([$req_id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/roll-requests  (作成)
// -----------------------------------------------------------------------------

function ai_gm_handle_post_roll_request($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/roll-requests');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    $label = isset($body['label']) ? trim((string)$body['label']) : '';
    if ($label === '') {
        ai_gm_error(400, 'validation_error', 'label is required');
    }
    if (mb_strlen($label) > 100) {
        ai_gm_error(400, 'validation_error', 'label too long (max 100)');
    }

    $target_participant = isset($body['target_participant_id']) ? (string)$body['target_participant_id'] : null;
    $target_character   = isset($body['target_character_id'])   ? (string)$body['target_character_id']   : null;
    if ($target_participant === '' || $target_participant === null) {
        $target_participant = null;
    }
    if ($target_character === '' || $target_character === null) {
        $target_character = null;
    }
    // 少なくとも片方必須 (誰向けか特定したい)
    if ($target_participant === null && $target_character === null) {
        ai_gm_error(400, 'validation_error',
            'target_participant_id or target_character_id is required');
    }

    $description      = isset($body['description'])      ? (string)$body['description']      : null;
    $command_template = isset($body['command_template']) ? (string)$body['command_template'] : null;
    $target_value     = isset($body['target_value'])     ? (int)$body['target_value']        : null;

    if ($description !== null && mb_strlen($description) > 2000) {
        ai_gm_error(400, 'validation_error', 'description too long (max 2000)');
    }
    if ($command_template !== null && mb_strlen($command_template) > 200) {
        ai_gm_error(400, 'validation_error', 'command_template too long (max 200)');
    }

    $req_id = 'rr' . bin2hex(random_bytes(6));
    $now    = date('c');

    $db = ai_gm_room_db($room_id, 'history');
    $ins = $db->prepare(
        'INSERT INTO roll_requests '
        . '(req_id, target_participant_id, target_character_id, label, description, command_template, target_value, status, created_at, created_by) '
        . 'VALUES (?, ?, ?, ?, ?, ?, ?, "pending", ?, ?)'
    );
    $ins->execute([
        $req_id,
        $target_participant,
        $target_character,
        $label,
        $description,
        $command_template,
        $target_value,
        $now,
        $actor_info['actor'],
    ]);

    $event_seq = ai_gm_hook_event($room_id, 'roll_requested', $actor_info['actor'], [
        'req_id'                => $req_id,
        'target_participant_id' => $target_participant,
        'target_character_id'   => $target_character,
        'label'                 => $label,
        'target_value'          => $target_value,
        'actor_mode'            => $actor_info['actor_mode'],
    ]);

    $row = ai_gm_roll_request_fetch($room_id, $req_id);
    $payload = ai_gm_roll_request_to_json($row);
    $payload['seq'] = $event_seq;
    ai_gm_json_response(201, $payload);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/roll-requests?status=pending&target_participant_id=xxx&limit=N
// -----------------------------------------------------------------------------

function ai_gm_handle_get_roll_requests($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    $status = isset($_GET['status']) ? (string)$_GET['status'] : '';
    $valid_status = ['pending', 'answered', 'canceled'];
    if ($status !== '' && !in_array($status, $valid_status, true)) {
        ai_gm_error(400, 'validation_error', 'invalid status (must be pending/answered/canceled)');
    }
    $target_pid  = isset($_GET['target_participant_id']) ? (string)$_GET['target_participant_id'] : '';
    $target_char = isset($_GET['target_character_id'])   ? (string)$_GET['target_character_id']   : '';
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
    if ($limit < 1) $limit = 1;
    if ($limit > 500) $limit = 500;

    $sql  = 'SELECT * FROM roll_requests WHERE 1=1';
    $args = [];
    if ($status !== '') {
        $sql .= ' AND status = ?';
        $args[] = $status;
    }
    if ($target_pid !== '') {
        $sql .= ' AND target_participant_id = ?';
        $args[] = $target_pid;
    }
    if ($target_char !== '') {
        $sql .= ' AND target_character_id = ?';
        $args[] = $target_char;
    }
    $sql .= ' ORDER BY created_at DESC LIMIT ' . $limit;

    $db = ai_gm_room_db($room_id, 'history');
    $stmt = $db->prepare($sql);
    $stmt->execute($args);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $items = [];
    foreach ($rows as $r) $items[] = ai_gm_roll_request_to_json($r);
    ai_gm_json_response(200, [
        'roll_requests' => $items,
        'count'         => count($items),
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/roll-requests/{req_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_get_roll_request($room_id, $req_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    $row = ai_gm_roll_request_fetch($room_id, $req_id);
    if ($row === null) {
        ai_gm_error(404, 'not_found', 'roll request not found', ['req_id' => $req_id]);
    }
    ai_gm_json_response(200, ai_gm_roll_request_to_json($row));
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/roll-requests/{req_id}/answer
//   body: { answer_text: string, answer_success?: bool, answer_dice_id?: string }
// -----------------------------------------------------------------------------

function ai_gm_handle_post_roll_request_answer($room_id, $req_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST',
        '/rooms/' . $room_id . '/roll-requests/' . $req_id . '/answer');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }
    $answer_text = isset($body['answer_text']) ? trim((string)$body['answer_text']) : '';
    if ($answer_text === '') {
        ai_gm_error(400, 'validation_error', 'answer_text is required');
    }
    if (mb_strlen($answer_text) > 500) {
        ai_gm_error(400, 'validation_error', 'answer_text too long (max 500)');
    }
    $answer_success = isset($body['answer_success']) ? (bool)$body['answer_success'] : null;
    $answer_dice_id = isset($body['answer_dice_id']) ? (string)$body['answer_dice_id'] : null;
    if ($answer_dice_id === '') $answer_dice_id = null;

    $row = ai_gm_roll_request_fetch($room_id, $req_id);
    if ($row === null) {
        ai_gm_error(404, 'not_found', 'roll request not found', ['req_id' => $req_id]);
    }
    if ($row['status'] !== 'pending') {
        ai_gm_error(409, 'invalid_state',
            'roll request is already ' . $row['status'],
            ['req_id' => $req_id, 'status' => $row['status']]);
    }

    $now = date('c');
    $db = ai_gm_room_db($room_id, 'history');
    $up = $db->prepare(
        'UPDATE roll_requests SET status="answered", answered_at=?, answered_by=?, '
        . 'answer_text=?, answer_success=?, answer_dice_id=? '
        . 'WHERE req_id=? AND status="pending"'
    );
    $up->execute([
        $now,
        $actor_info['actor'],
        $answer_text,
        $answer_success === null ? null : ($answer_success ? 1 : 0),
        $answer_dice_id,
        $req_id,
    ]);
    if ($up->rowCount() !== 1) {
        // 競合 (別リクエストが先に answer した等)
        $cur = ai_gm_roll_request_fetch($room_id, $req_id);
        ai_gm_error(409, 'invalid_state',
            'roll request state changed during update',
            ['req_id' => $req_id, 'status' => $cur['status'] ?? null]);
    }

    $event_seq = ai_gm_hook_event($room_id, 'roll_answered', $actor_info['actor'], [
        'req_id'         => $req_id,
        'answer_text'    => $answer_text,
        'answer_success' => $answer_success,
        'answer_dice_id' => $answer_dice_id,
        'actor_mode'     => $actor_info['actor_mode'],
    ]);

    $after = ai_gm_roll_request_fetch($room_id, $req_id);
    $payload = ai_gm_roll_request_to_json($after);
    $payload['seq'] = $event_seq;
    ai_gm_json_response(200, $payload);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/roll-requests/{req_id}/cancel
//   body: { reason?: string }
// -----------------------------------------------------------------------------

function ai_gm_handle_post_roll_request_cancel($room_id, $req_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST',
        '/rooms/' . $room_id . '/roll-requests/' . $req_id . '/cancel');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $raw = file_get_contents('php://input');
    $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $reason = isset($body['reason']) ? (string)$body['reason'] : null;
    if ($reason !== null && mb_strlen($reason) > 200) {
        ai_gm_error(400, 'validation_error', 'reason too long (max 200)');
    }

    $row = ai_gm_roll_request_fetch($room_id, $req_id);
    if ($row === null) {
        ai_gm_error(404, 'not_found', 'roll request not found', ['req_id' => $req_id]);
    }
    if ($row['status'] !== 'pending') {
        ai_gm_error(409, 'invalid_state',
            'roll request is already ' . $row['status'],
            ['req_id' => $req_id, 'status' => $row['status']]);
    }

    $now = date('c');
    $db = ai_gm_room_db($room_id, 'history');
    $up = $db->prepare(
        'UPDATE roll_requests SET status="canceled", canceled_at=?, canceled_by=?, cancel_reason=? '
        . 'WHERE req_id=? AND status="pending"'
    );
    $up->execute([$now, $actor_info['actor'], $reason, $req_id]);
    if ($up->rowCount() !== 1) {
        $cur = ai_gm_roll_request_fetch($room_id, $req_id);
        ai_gm_error(409, 'invalid_state',
            'roll request state changed during update',
            ['req_id' => $req_id, 'status' => $cur['status'] ?? null]);
    }

    $event_seq = ai_gm_hook_event($room_id, 'roll_request_canceled', $actor_info['actor'], [
        'req_id'       => $req_id,
        'cancel_reason' => $reason,
        'actor_mode'   => $actor_info['actor_mode'],
    ]);

    $after = ai_gm_roll_request_fetch($room_id, $req_id);
    $payload = ai_gm_roll_request_to_json($after);
    $payload['seq'] = $event_seq;
    ai_gm_json_response(200, $payload);
}

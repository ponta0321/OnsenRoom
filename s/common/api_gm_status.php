<?php
/*========================================================================
AI GM 状態 API ハンドラー

- GET  /api/v1/rooms/{room_id}/gm-status  (read スコープ、停止中も読取 OK)
- POST /api/v1/rooms/{room_id}/gm-status  (write スコープ、停止中もホワイトリスト)

参照設計書:
  document/ai_gm_integration/01_architecture.md §9
  document/ai_gm_integration/05_detailed_specs.md §5.4
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

function ai_gm_handle_get_gm_status($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }

    $pdo = ai_gm_meta_db();
    $stmt = $pdo->prepare('SELECT ai_gm_paused, updated_at FROM rooms WHERE room_id = ?');
    $stmt->execute([$room_id]);
    $room = $stmt->fetch();
    if (!$room) {
        ai_gm_json_response(200, [
            'status'     => 'idle',
            'message'    => null,
            'updated_at' => null,
        ]);
    }

    // events.sqlite から直近の gm_status_changed を拾う
    $message = null;
    $status = (int)$room['ai_gm_paused'] === 1 ? 'paused' : 'idle';
    try {
        $ev = ai_gm_room_db($room_id, 'events');
        $stmt = $ev->prepare("SELECT payload FROM events WHERE type = 'gm_status_changed' ORDER BY seq DESC LIMIT 1");
        $stmt->execute();
        if (($row = $stmt->fetch()) !== false) {
            $payload = json_decode($row['payload'], true);
            if (isset($payload['status'])) $status = $payload['status'];
            if (isset($payload['message'])) $message = $payload['message'];
        }
    } catch (Exception $e) { /* 最新状態は rooms 側で代替 */ }

    ai_gm_json_response(200, [
        'status'     => $status,
        'message'    => $message,
        'updated_at' => $room['updated_at'],
    ]);
}

function ai_gm_handle_post_gm_status($room_id) {
    $auth = ai_gm_require_auth(['write']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }

    // POST /gm-status はホワイトリスト対象 (停止中も通る)。
    // 通常の api_check_paused はここでは呼ばない。
    // レート制限のみ適用
    ai_gm_check_rate_limit($room_id, 'write');

    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $valid = ['idle', 'thinking', 'paused', 'error'];
    $status = $body['status'] ?? '';
    if (!in_array($status, $valid, true)) {
        ai_gm_error(400, 'validation_error', 'Invalid status',
            ['valid' => $valid]);
    }
    $message = $body['message'] ?? null;
    if ($message !== null && !is_string($message)) {
        ai_gm_error(400, 'validation_error', 'message must be string or null');
    }

    $now = date('c');

    // events.sqlite に gm_status_changed イベントを INSERT
    try {
        $ev = ai_gm_room_db($room_id, 'events');
        $ev->prepare('INSERT INTO events (type, occurred_at, actor, payload) VALUES (?, ?, ?, ?)')
            ->execute([
                'gm_status_changed',
                $now,
                $auth['token_id'],
                json_encode([
                    'status'  => $status,
                    'message' => $message,
                    'by_token_id' => $auth['token_id'],
                ], JSON_UNESCAPED_UNICODE),
            ]);
        $seq = (int)$ev->lastInsertId();
    } catch (Exception $e) {
        error_log('[AI GM] gm_status event insert failed: ' . $e->getMessage());
        $seq = null;
    }

    ai_gm_json_response(200, [
        'ok'         => true,
        'status'     => $status,
        'message'    => $message,
        'seq'        => $seq,
        'updated_at' => $now,
    ]);
}

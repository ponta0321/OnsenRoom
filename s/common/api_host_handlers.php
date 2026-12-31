<?php
/*========================================================================
AI GM ホスト専用 API ハンドラー群

Cookie セッション認証 (ai_gm_require_host) 済み前提。
index.php から呼び出される。

参照設計書:
  document/ai_gm_integration/01_architecture.md §3.4, §9
  document/ai_gm_integration/02_openapi.yaml /host/*
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// POST /host/rooms/{room_id}/enable-ai-gm
// body: { enabled: bool }
// AI GM 有効化を開始。全 PL 同意ダイアログを初期化し、同意状況を返す。
// -----------------------------------------------------------------------------

function ai_gm_handle_enable($room_id) {
    $host = ai_gm_require_host($room_id);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $enabled = !empty($body['enabled']);

    ai_gm_ensure_room_row($room_id);
    $pdo = ai_gm_meta_db();
    $now = date('c');

    if (!$enabled) {
        // 無効化: フラグを下げてから data.xml を元に戻す
        $pdo->prepare('UPDATE rooms SET ai_gm_enabled = 0, updated_at = ? WHERE room_id = ?')
            ->execute([$now, $room_id]);
        // 稼働中トークン失効
        $pdo->prepare('UPDATE tokens SET revoked_at = ? WHERE room_id = ? AND revoked_at IS NULL')
            ->execute([$now, $room_id]);
        // 双方向マイグレーション (Muse 指摘 Q-006-1): password を data.xml に書き戻す
        require_once DIR_ROOT . 's/common/ai_gm_migrate.php';
        $disable_result = ai_gm_migrate_disable($room_id);
        ai_gm_audit_log($room_id, null, 'ai_gm_disabled', [
            'by'                => $host['principal_id'],
            'restored_password' => $disable_result['restored_password'] ?? false,
        ]);
        ai_gm_json_response(200, [
            'ok' => true,
            'ai_gm_enabled' => false,
            'migration' => $disable_result,
        ]);
    }

    // 有効化: 現在入室中の player 全員に pending の同意を発行
    $login_players = (string)$host['xml']->head->login_players;
    $players = [];
    if ($login_players !== '') {
        foreach (explode('^', $login_players) as $rec) {
            $parts = explode('|', $rec);
            if (!empty($parts[0]) && isset($parts[2]) && (int)$parts[2] !== 1) {
                $players[] = $parts[0];
            }
        }
    }

    $row = ai_gm_get_room_row($room_id);
    $consents = ($row && $row['pl_consents_json'])
        ? (json_decode($row['pl_consents_json'], true) ?: [])
        : [];

    foreach ($players as $pid) {
        if ($pid === $host['principal_id']) {
            // ホストは操作で同意とみなす
            $consents[$pid] = [
                'status'       => 'agreed',
                'requested_at' => $consents[$pid]['requested_at'] ?? $now,
                'responded_at' => $now,
                'as_host'      => true,
            ];
        } elseif (!isset($consents[$pid]) || !in_array($consents[$pid]['status'] ?? '', ['agreed', 'excluded_by_host'], true)) {
            $consents[$pid] = [
                'status'       => 'pending',
                'requested_at' => $now,
            ];
        }
    }

    // 全員 agreed か判定
    $all_agreed = true;
    $pending = [];
    foreach ($players as $pid) {
        $st = $consents[$pid]['status'] ?? 'pending';
        if ($st !== 'agreed' && $st !== 'excluded_by_host') {
            $all_agreed = false;
            if ($st === 'pending') $pending[] = $pid;
        }
    }

    $pdo->prepare('UPDATE rooms SET pl_consents_json = ?, ai_gm_enabled = ?, updated_at = ? WHERE room_id = ?')
        ->execute([
            json_encode($consents, JSON_UNESCAPED_UNICODE),
            $all_agreed ? 1 : 0,
            $now,
            $room_id,
        ]);

    // 全員同意が揃っていればマイグレーション実行 (data.xml から秘匿本文とパスワードを除去)
    $migration = null;
    if ($all_agreed) {
        require_once DIR_ROOT . 's/common/ai_gm_migrate.php';
        $migration = ai_gm_migrate_enable($room_id);
    }

    ai_gm_audit_log($room_id, null, 'ai_gm_enable_request', [
        'by'       => $host['principal_id'],
        'players'  => $players,
        'pending'  => $pending,
    ]);

    ai_gm_json_response($all_agreed ? 200 : 202, [
        'status'           => $all_agreed ? 'enabled' : 'awaiting_consent',
        'ai_gm_enabled'    => $all_agreed,
        'pending_consents' => $pending,
        'consents'         => $consents,
        'migration'        => $migration,
    ]);
}

// -----------------------------------------------------------------------------
// POST /host/rooms/{room_id}/tokens
// body: { scopes?: [...], ttl_hours?: number, label?: string }
// AI GM トークン発行 (平文は発行時のみ応答に含まれる)
// -----------------------------------------------------------------------------

function ai_gm_handle_token_issue($room_id) {
    $host = ai_gm_require_host($room_id);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];

    // ルーム状態確認
    $room = ai_gm_get_room_row($room_id);
    if (!$room || (int)$room['ai_gm_enabled'] !== 1) {
        ai_gm_error(409, 'ai_gm_not_enabled',
            'AI GM is not enabled on this room. Enable first (requires all PL consent).'
        );
    }

    // DB_ROOT 露出 ack 確認 (Muse Q-013-4 条件 1)
    // AI_GM_PROBE_URL_PREFIX が null なら自己チェック対象外なので ack 不要
    // 本番公式鯖は PROBE_URL_PREFIX=null、OSS デフォルトは /data_private/ で ack 要
    // Phase 1 では自己チェック機構は起動時 js 側実装がまだなので ack 強制はスキップ (TODO: §1.8 で復活)

    $scopes_in = $body['scopes'] ?? ['read', 'write', 'gm_store'];
    // v4.0 統合: pl_proxy / app も発行可能。ただしホストが PL 用に発行する場合は
    //   「誰の pl_proxy か」を発行時に明示する必要あり (as_participant_id パラメータ)
    $valid_scopes = ['read', 'write', 'gm_store', 'pl_proxy', 'app'];
    $scopes = array_values(array_intersect($valid_scopes, (array)$scopes_in));
    if (empty($scopes)) {
        ai_gm_error(400, 'validation_error', 'At least one valid scope required',
            ['valid_scopes' => $valid_scopes]);
    }

    // pl_proxy スコープを含む場合は as_participant_id が必須 (本人代行の対象 ID)
    // それ以外のスコープ (read/write/gm_store/app) ではホスト発行なので issued_by = ホスト自身
    $contains_pl_proxy = in_array('pl_proxy', $scopes, true);
    $as_pid = isset($body['as_participant_id']) && $body['as_participant_id'] !== ''
        ? (string)$body['as_participant_id']
        : null;

    if ($contains_pl_proxy) {
        if ($as_pid === null) {
            ai_gm_error(400, 'validation_error',
                'as_participant_id is required when scopes include pl_proxy');
        }
        if (!preg_match('/^[a-zA-Z0-9]+$/', $as_pid)) {
            ai_gm_error(400, 'validation_error', 'Invalid as_participant_id');
        }
        $issued_by_pid = $as_pid;
    } else {
        $issued_by_pid = $host['principal_id'];
    }

    $ttl_hours = (int)($body['ttl_hours'] ?? AI_GM_TOKEN_TTL_HOURS);
    if ($ttl_hours < 1) $ttl_hours = AI_GM_TOKEN_TTL_HOURS;
    if ($ttl_hours > AI_GM_TOKEN_MAX_TTL_HOURS) {
        ai_gm_error(400, 'validation_error',
            "ttl_hours must be <= " . AI_GM_TOKEN_MAX_TTL_HOURS);
    }

    $label = $body['label'] ?? null;
    if ($label !== null && mb_strlen($label) > 100) {
        $label = mb_substr($label, 0, 100);
    }
    if ($label === '') { $label = null; }

    // app_id (v1.3 追加、任意)
    $app_id = isset($body['app_id']) ? (string)$body['app_id'] : null;
    if ($app_id !== null && $app_id !== '') {
        if (!preg_match('/^[A-Za-z0-9_\-.]{1,64}$/', $app_id)) {
            ai_gm_error(400, 'validation_error', 'Invalid app_id format', [
                'field'      => 'app_id',
                'constraint' => '^[A-Za-z0-9_\\-.]{1,64}$',
            ]);
        }
    } else {
        $app_id = null;
    }

    $client_ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $token_id   = bin2hex(random_bytes(16));
    $token      = bin2hex(random_bytes(32));
    $now        = date('c');
    $expires_at = date('c', time() + $ttl_hours * 3600);

    $pdo = ai_gm_meta_db();
    $stmt = $pdo->prepare('INSERT INTO tokens (token_id, room_id, token, scopes, label, expires_at, created_at, issued_by_participant_id, app_id, issued_client_ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([$token_id, $room_id, $token, implode(',', $scopes), $label, $expires_at, $now, $issued_by_pid, $app_id, $client_ip]);

    ai_gm_audit_log($room_id, $token_id, 'token_issued', [
        'by'            => $host['principal_id'],
        'issued_for'    => $issued_by_pid,
        'scopes'        => $scopes,
        'ttl_hours'     => $ttl_hours,
        'label'         => $label,
        'app_id'        => $app_id,
        'client_ip'     => $client_ip,
        'expires_at'    => $expires_at,
    ]);

    ai_gm_json_response(201, [
        'token_id'   => $token_id,
        'token'      => $token,           // 発行時のみ平文を返す
        'scopes'     => $scopes,
        'expires_at' => $expires_at,
        'label'      => $label,
        'app_id'     => $app_id,
    ]);
}

// -----------------------------------------------------------------------------
// GET /host/rooms/{room_id}/tokens
// -----------------------------------------------------------------------------

function ai_gm_handle_token_list($room_id) {
    $host = ai_gm_require_host($room_id);
    $pdo = ai_gm_meta_db();
    $stmt = $pdo->prepare('SELECT token_id, scopes, label, expires_at, created_at, revoked_at, last_used_at, app_id, issued_client_ip, last_used_client_ip FROM tokens WHERE room_id = ? ORDER BY created_at DESC');
    $stmt->execute([$room_id]);
    $tokens = $stmt->fetchAll();
    ai_gm_json_response(200, ['tokens' => $tokens]);
}

// -----------------------------------------------------------------------------
// DELETE /host/rooms/{room_id}/tokens/{token_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_token_revoke($room_id, $token_id) {
    $host = ai_gm_require_host($room_id);
    $pdo = ai_gm_meta_db();
    $stmt = $pdo->prepare('UPDATE tokens SET revoked_at = ? WHERE token_id = ? AND room_id = ? AND revoked_at IS NULL');
    $stmt->execute([date('c'), $token_id, $room_id]);
    if ($stmt->rowCount() === 0) {
        ai_gm_error(404, 'not_found', 'Token not found or already revoked');
    }
    ai_gm_audit_log($room_id, $token_id, 'token_revoked', ['by' => $host['principal_id']]);
    http_response_code(204);
    exit;
}

// -----------------------------------------------------------------------------
// POST /host/rooms/{room_id}/gm-pause
// body: { paused: bool }
// -----------------------------------------------------------------------------

function ai_gm_handle_gm_pause($room_id) {
    $host = ai_gm_require_host($room_id);
    $body = json_decode(file_get_contents('php://input'), true) ?: [];
    $paused = !empty($body['paused']);

    ai_gm_ensure_room_row($room_id);
    $pdo = ai_gm_meta_db();
    $now = date('c');
    $pdo->prepare('UPDATE rooms SET ai_gm_paused = ?, updated_at = ? WHERE room_id = ?')
        ->execute([$paused ? 1 : 0, $now, $room_id]);

    ai_gm_audit_log($room_id, null, $paused ? 'ai_gm_paused' : 'ai_gm_resumed',
        ['by' => $host['principal_id']]);

    // ai_gm_status イベント生成 (events.sqlite)
    try {
        $events = ai_gm_room_db($room_id, 'events');
        $events->prepare('INSERT INTO events (type, occurred_at, actor, payload) VALUES (?, ?, ?, ?)')
            ->execute([
                'gm_status_changed',
                $now,
                'system',
                json_encode([
                    'status' => $paused ? 'paused' : 'idle',
                    'by'     => $host['principal_id'],
                ], JSON_UNESCAPED_UNICODE),
            ]);
    } catch (Exception $e) {
        error_log('[AI GM] event insert failed on gm-pause: ' . $e->getMessage());
    }

    ai_gm_json_response(200, ['ok' => true, 'paused' => $paused]);
}

// -----------------------------------------------------------------------------
// GET /host/rooms/{room_id}/audit-log?since=ISO8601&limit=N
// -----------------------------------------------------------------------------

function ai_gm_handle_audit_log($room_id) {
    $host = ai_gm_require_host($room_id);
    $since = $_GET['since'] ?? null;
    $limit = (int)($_GET['limit'] ?? 100);
    if ($limit < 1 || $limit > 1000) $limit = 100;

    $pdo = ai_gm_meta_db();
    if ($since) {
        $stmt = $pdo->prepare('SELECT id, room_id, token_id, occurred_at, action, detail FROM audit_log WHERE room_id = ? AND occurred_at >= ? ORDER BY occurred_at DESC LIMIT ?');
        $stmt->execute([$room_id, $since, $limit]);
    } else {
        $stmt = $pdo->prepare('SELECT id, room_id, token_id, occurred_at, action, detail FROM audit_log WHERE room_id = ? ORDER BY occurred_at DESC LIMIT ?');
        $stmt->execute([$room_id, $limit]);
    }
    $entries = $stmt->fetchAll();
    foreach ($entries as &$e) {
        if (!empty($e['detail'])) {
            $decoded = json_decode($e['detail'], true);
            if ($decoded !== null) $e['detail'] = $decoded;
        }
    }
    ai_gm_json_response(200, ['entries' => $entries]);
}

<?php
/*========================================================================
AI GM イベント差分 API (Phase 1 §1.19)

- GET /rooms/{id}/events?since_seq=N&types=...&limit=N&wait_seconds=N

Muse 指摘 3: seq は単調増加だが欠番ありうる (トランザクション境界なし)
Muse 指摘 4: イベントペイロードの秘匿本文マスキング (gm_store スコープのみ全復元)

ロングポーリング実装:
- wait_seconds=0: 即座に現在差分を返す
- wait_seconds=1-25: 1秒ごとに max(seq) を確認、新着あり or タイムアウトで返す

参照設計書:
  document/ai_gm_integration/01_architecture.md §7
  document/ai_gm_integration/05_detailed_specs.md §5.7.1 (ワーカ上限)
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

function ai_gm_handle_get_events($room_id) {
    $auth = ai_gm_require_read_auth($room_id); // read + rate_limit

    $since_seq    = (int)($_GET['since_seq'] ?? 0);
    $types_csv    = $_GET['types'] ?? '';
    $limit        = (int)($_GET['limit'] ?? AI_GM_EVENT_DEFAULT_LIMIT);
    $wait_seconds = (int)($_GET['wait_seconds'] ?? 0);

    if ($limit < 1 || $limit > AI_GM_EVENT_MAX_LIMIT) {
        $limit = AI_GM_EVENT_DEFAULT_LIMIT;
    }
    if ($wait_seconds < 0 || $wait_seconds > AI_GM_EVENT_LONGPOLL_MAX_SECONDS) {
        $wait_seconds = 0;
    }

    $types_filter = [];
    if ($types_csv !== '') {
        foreach (explode(',', $types_csv) as $t) {
            $t = trim($t);
            if ($t !== '' && preg_match('/^[a-z_]+$/', $t)) {
                $types_filter[] = $t;
            }
        }
    }

    $gm_access = ai_gm_scope_has_gm_store($auth);

    // ロングポーリングループ (最大 wait_seconds 秒)
    $pdo = ai_gm_room_db($room_id, 'events');
    $start = microtime(true);
    $events = [];
    $next_seq = $since_seq;

    while (true) {
        $events = ai_gm_fetch_events($pdo, $room_id, $since_seq, $types_filter, $limit, $gm_access);
        if (!empty($events) || $wait_seconds === 0) break;
        $elapsed = microtime(true) - $start;
        if ($elapsed >= $wait_seconds) break;

        // 1 秒ごとにチェック (busy wait の負荷を抑える)
        $remaining = $wait_seconds - $elapsed;
        $sleep_sec = min(1.0, max(0.1, $remaining));
        usleep((int)($sleep_sec * 1000000));
    }

    if (!empty($events)) {
        $next_seq = (int)end($events)['seq'];
    }

    $has_more = false;
    if (count($events) >= $limit) {
        // より新しいイベントがある可能性
        $has_more = true;
    }

    ai_gm_json_response(200, [
        'events'   => $events,
        'next_seq' => $next_seq,
        'has_more' => $has_more,
    ]);
}

/**
 * events.sqlite から条件付きで取得。payload 中の秘匿本文を gm_store スコープ外ならマスク。
 */
function ai_gm_fetch_events($pdo, $room_id, $since_seq, $types_filter, $limit, $gm_access) {
    $sql = 'SELECT seq, type, occurred_at, actor, payload FROM events WHERE seq > ?';
    $params = [$since_seq];
    if (!empty($types_filter)) {
        $placeholders = implode(',', array_fill(0, count($types_filter), '?'));
        $sql .= " AND type IN ($placeholders)";
        $params = array_merge($params, $types_filter);
    }
    $sql .= ' ORDER BY seq ASC LIMIT ?';
    $params[] = $limit;

    $stmt = $pdo->prepare($sql);
    foreach ($params as $i => $v) {
        $stmt->bindValue($i + 1, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->execute();

    $results = [];
    foreach ($stmt->fetchAll() as $row) {
        $payload = json_decode($row['payload'], true) ?: [];
        // 秘匿マスキング (01 §7.2.1)
        if (!$gm_access) {
            $payload = ai_gm_mask_event_payload($row['type'], $payload);
        }
        $results[] = [
            'seq'         => (int)$row['seq'],
            'type'        => $row['type'],
            'occurred_at' => $row['occurred_at'],
            'actor'       => $row['actor'],
            'payload'     => $payload,
        ];
    }
    return $results;
}

/**
 * read スコープのみのクライアント向けマスキング。
 * - chat_posted: text の秘匿プレフィックスマッチならプレフィックスのみ残して本文を落とす
 * - dice_rolled: secret=true なら rands/total/success を null
 */
function ai_gm_mask_event_payload($type, array $payload): array {
    if ($type === 'chat_posted') {
        $text = $payload['text'] ?? '';
        if (preg_match('/^(pd|sd)&([a-zA-Z0-9]+) /', $text, $m)) {
            $payload['text'] = $m[1] . '&' . $m[2] . ' ';
        } elseif (preg_match('/^@([a-zA-Z0-9]+)&([a-zA-Z0-9]+) /', $text, $m)) {
            $payload['text'] = '@' . $m[1] . '&' . $m[2] . ' ';
        }
    } elseif ($type === 'dice_rolled') {
        if (!empty($payload['secret'])) {
            $payload['rands']   = null;
            $payload['total']   = null;
            $payload['success'] = null;
        }
    }
    return $payload;
}

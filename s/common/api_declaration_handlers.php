<?php
/*========================================================================
Phase 3.8: 宣言完了 (declaration) Bearer API

- GET    /rooms/{id}/declarations            全参加者の完了状態
- POST   /rooms/{id}/declarations/reset-all  全員を未完了に戻す (次ラウンド開始時)

PL 自身の切替は exe/set_my_declaration.php (Cookie セッション) を利用。
Bearer 側は AI GM / GM 用の参照 + リセット。

データ: gm_store[declaration:state] = { participants: { <pid>: { done, done_at } } }

イベント: declarations_reset
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

const AI_GM_DECLARATION_KEY = 'declaration:state';

// 内部表現: participants は常に PHP 配列 (連想配列)。
// JSON 出力時に空なら (object)[] に変換して "participants": {} を返す。
function ai_gm_declaration_fetch($room_id) {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare('SELECT value_json, version, updated_at FROM kv WHERE key = ?');
    $stmt->execute([AI_GM_DECLARATION_KEY]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['participants' => [], 'version' => 0, 'updated_at' => null];
    $v = json_decode($row['value_json'], true);
    $parts = [];
    if (is_array($v) && isset($v['participants'])) {
        $raw_parts = is_object($v['participants']) ? (array)$v['participants'] : $v['participants'];
        if (is_array($raw_parts)) {
            foreach ($raw_parts as $pid => $entry) {
                $entry_arr = is_object($entry) ? (array)$entry : (is_array($entry) ? $entry : []);
                $parts[(string)$pid] = [
                    'done'    => !empty($entry_arr['done']),
                    'done_at' => $entry_arr['done_at'] ?? null,
                ];
            }
        }
    }
    return [
        'participants' => $parts,
        'version'      => (int)$row['version'],
        'updated_at'   => $row['updated_at'],
    ];
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/declarations
// -----------------------------------------------------------------------------

function ai_gm_handle_get_declarations($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    $cur = ai_gm_declaration_fetch($room_id);
    // $cur['participants'] は常に配列 (空配列 or 連想配列)
    $done_count = 0;
    foreach ($cur['participants'] as $pid => $entry) {
        if (!empty($entry['done'])) $done_count++;
    }
    // JSON 出力時、空配列は {} になるよう (object) で強制
    $participants_out = empty($cur['participants']) ? (object)[] : $cur['participants'];
    ai_gm_json_response(200, [
        'participants' => $participants_out,
        'done_count'   => $done_count,
        'total'        => count($cur['participants']),
        'version'      => $cur['version'],
        'updated_at'   => $cur['updated_at'],
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/declarations/reset-all
// -----------------------------------------------------------------------------

function ai_gm_handle_post_declarations_reset_all($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/declarations/reset-all');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $now = date('c');
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        $stmt = $pdo->prepare('SELECT version FROM kv WHERE key = ?');
        $stmt->execute([AI_GM_DECLARATION_KEY]);
        $cur = $stmt->fetchColumn();
        $exists = $cur !== false;
        $new_version = $exists ? ((int)$cur + 1) : 1;
        $empty_value = json_encode(['participants' => new stdClass()], JSON_UNESCAPED_UNICODE);
        if ($exists) {
            $up = $pdo->prepare('UPDATE kv SET value_json=?, tags=NULL, version=?, updated_at=? WHERE key=?');
            $up->execute([$empty_value, $new_version, $now, AI_GM_DECLARATION_KEY]);
        } else {
            $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, NULL, ?, ?)');
            $ins->execute([AI_GM_DECLARATION_KEY, $empty_value, $new_version, $now]);
        }
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Exception $e) {
        if (!empty($in_tx)) {
            try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) { /* ignore */ }
        }
        throw $e;
    }

    $event_seq = ai_gm_hook_event($room_id, 'declarations_reset', $actor_info['actor'], [
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'reset'   => true,
        'version' => $new_version,
        'seq'     => $event_seq,
    ]);
}

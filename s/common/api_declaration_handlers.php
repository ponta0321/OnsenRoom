<?php
/*========================================================================
Phase 3.8 (v2): 宣言完了 (declaration) Bearer API — キャラ単位

- GET    /rooms/{id}/declarations            全キャラの完了状態
- POST   /rooms/{id}/declarations/reset-all  全キャラを未完了に戻す

PL 自身の切替は exe/set_my_declaration.php (Cookie セッション) を利用。
Bearer 側は AI GM / GM 用の参照 + リセット。

データ: gm_store[declaration:state] = {
  "characters": {
    "<char_id>": { "done": true, "done_at": "ISO8601", "owner": "<participant_id>" }
  }
}

イベント: declarations_reset
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

const AI_GM_DECLARATION_KEY = 'declaration:state';

// 内部表現: characters は常に PHP 配列 (連想配列)。
// JSON 出力時に空なら (object)[] に変換して "characters": {} を返す。
function ai_gm_declaration_fetch($room_id) {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare('SELECT value_json, version, updated_at FROM kv WHERE key = ?');
    $stmt->execute([AI_GM_DECLARATION_KEY]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['characters' => [], 'version' => 0, 'updated_at' => null];
    $v = json_decode($row['value_json'], true);
    $chars = [];
    if (is_array($v) && isset($v['characters'])) {
        $raw = is_object($v['characters']) ? (array)$v['characters'] : $v['characters'];
        if (is_array($raw)) {
            foreach ($raw as $cid => $entry) {
                $entry_arr = is_object($entry) ? (array)$entry : (is_array($entry) ? $entry : []);
                $chars[(string)$cid] = [
                    'done'    => !empty($entry_arr['done']),
                    'done_at' => $entry_arr['done_at'] ?? null,
                    'owner'   => $entry_arr['owner'] ?? null,
                ];
            }
        }
    }
    return [
        'characters' => $chars,
        'version'    => (int)$row['version'],
        'updated_at' => $row['updated_at'],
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
    $done_count = 0;
    foreach ($cur['characters'] as $cid => $entry) {
        if (!empty($entry['done'])) $done_count++;
    }
    $characters_out = empty($cur['characters']) ? (object)[] : $cur['characters'];
    ai_gm_json_response(200, [
        'characters' => $characters_out,
        'done_count' => $done_count,
        'total'      => count($cur['characters']),
        'version'    => $cur['version'],
        'updated_at' => $cur['updated_at'],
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
        $empty_value = json_encode(['characters' => new stdClass()], JSON_UNESCAPED_UNICODE);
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

<?php
/*========================================================================
Phase 3.1-bis: ボードスロット (board-slots) API — 既存 /bs /bl のサーバスロット化

従来の「ボード保存」(localStorage) を「サーバスロット」に差し替え。
ラベル付き複数スロットを持てる。無名スロット (slot_default) が既存 /bs /bl 互換。

シナリオセットの /bs /bl から呼ばれる既存運用を「ルーム共有」に進化させ、
AI GM からもアクセス可能にする。保存するのは data.xml <head> の以下フィールド:
  map_data, game_mapping, game_mapchip, game_backimage,
  game_boardwidth, game_boardheight, game_grid, game_syncboardsize

認可: フラット権限 (write)。AI GM Bearer は常に全操作可。
データ: gm_store[board_slot:<slot_id>] に JSON 1 レコード。

参照: document/ai_gm_integration/12_board_slot_design.md
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

const AI_GM_BOARD_SLOT_KEY_PREFIX = 'board_slot:';
const AI_GM_BOARD_SLOT_DEFAULT_ID = 'slot_default';
const AI_GM_BOARD_SLOT_LABEL_MAX = 50;

/**
 * 保存対象の data.xml フィールド一覧 (順序は保存時のフィールド順)。
 * @return array<string, mixed> field => default
 */
function ai_gm_board_slot_fields_defaults() {
    return [
        'map_data'           => '',
        'game_mapping'       => '',
        'game_mapchip'       => '',
        'game_backimage'     => '',
        'game_boardwidth'    => '17',
        'game_boardheight'   => '20',
        'game_grid'          => '32',
        'game_syncboardsize' => '0',
    ];
}

function ai_gm_board_slot_key($slot_id) {
    return AI_GM_BOARD_SLOT_KEY_PREFIX . $slot_id;
}

function ai_gm_board_slot_new_id() {
    return 'slot_' . bin2hex(random_bytes(4));
}

function ai_gm_board_slot_validate_id($slot_id) {
    if (!is_string($slot_id) || $slot_id === '') {
        ai_gm_error(400, 'validation_error', 'slot_id が必要です。');
    }
    if (strlen($slot_id) > 32) {
        ai_gm_error(400, 'validation_error', 'slot_id が長すぎます。');
    }
    if (!preg_match('/^slot_(default|[a-f0-9]+)$/', $slot_id)) {
        ai_gm_error(400, 'validation_error', 'slot_id の形式が正しくありません。');
    }
}

function ai_gm_board_slot_validate_label($label) {
    if ($label === null) return null;
    if (!is_string($label)) {
        ai_gm_error(400, 'validation_error', 'label は文字列で指定してください。');
    }
    $label = trim($label);
    if ($label === '') return null;
    if (mb_strlen($label) > AI_GM_BOARD_SLOT_LABEL_MAX) {
        ai_gm_error(400, 'validation_error', 'label は ' . AI_GM_BOARD_SLOT_LABEL_MAX . ' 文字以内にしてください。');
    }
    return $label;
}

/**
 * gm_store から単一スロットをロード。無ければ null。
 */
function ai_gm_board_slot_load($pdo, $slot_id) {
    $stmt = $pdo->prepare('SELECT value_json, version, updated_at FROM kv WHERE key = ?');
    $stmt->execute([ai_gm_board_slot_key($slot_id)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $v = json_decode($row['value_json'], true);
    if (!is_array($v)) return null;
    $v['_version'] = (int)$row['version'];
    return $v;
}

/**
 * gm_store から全スロットをロード (順序: label 無し → label あり昇順 → saved_at 昇順)。
 */
function ai_gm_board_slot_load_all($pdo) {
    $stmt = $pdo->prepare('SELECT key, value_json FROM kv WHERE key LIKE ? ORDER BY key');
    $stmt->execute([AI_GM_BOARD_SLOT_KEY_PREFIX . '%']);
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $v = json_decode($row['value_json'], true);
        if (is_array($v)) $out[] = $v;
    }
    usort($out, function($a, $b){
        // 無名 (slot_default) を最初に
        $aIsDefault = ($a['slot_id'] ?? '') === AI_GM_BOARD_SLOT_DEFAULT_ID;
        $bIsDefault = ($b['slot_id'] ?? '') === AI_GM_BOARD_SLOT_DEFAULT_ID;
        if ($aIsDefault !== $bIsDefault) return $aIsDefault ? -1 : 1;
        // label 昇順
        $cmp = strcmp((string)($a['label'] ?? ''), (string)($b['label'] ?? ''));
        if ($cmp !== 0) return $cmp;
        return strcmp((string)($a['saved_at'] ?? ''), (string)($b['saved_at'] ?? ''));
    });
    return $out;
}

/**
 * gm_store にスロットを upsert。
 */
function ai_gm_board_slot_save($pdo, $record) {
    $key = ai_gm_board_slot_key($record['slot_id']);
    unset($record['_version']);
    $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $now = date('c');
    $stmt = $pdo->prepare('SELECT version FROM kv WHERE key = ?');
    $stmt->execute([$key]);
    $cur = $stmt->fetchColumn();
    $exists = $cur !== false;
    $new_version = $exists ? ((int)$cur + 1) : 1;
    if ($exists) {
        $up = $pdo->prepare('UPDATE kv SET value_json=?, tags=NULL, version=?, updated_at=? WHERE key=?');
        $up->execute([$encoded, $new_version, $now, $key]);
    } else {
        $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, NULL, ?, ?)');
        $ins->execute([$key, $encoded, $new_version, $now]);
    }
    return $new_version;
}

/**
 * 軽量 projection (本体データを含まない一覧用)。
 */
function ai_gm_board_slot_meta($record) {
    return [
        'slot_id'           => $record['slot_id'] ?? '',
        'label'             => $record['label'] ?? null,
        'saved_by'          => $record['saved_by'] ?? null,
        'saved_at'          => $record['saved_at'] ?? null,
        'map_data_size'     => mb_strlen((string)($record['map_data'] ?? '')),
        'has_background'    => ($record['game_backimage'] ?? '') !== '',
        'has_mapchip'       => ($record['game_mapchip']   ?? '') !== '',
        'board_width'       => (int)($record['game_boardwidth']  ?? 17),
        'board_height'      => (int)($record['game_boardheight'] ?? 20),
    ];
}

/**
 * 詳細 projection (本体データ含む)。
 */
function ai_gm_board_slot_detail($record) {
    $defaults = ai_gm_board_slot_fields_defaults();
    $out = ai_gm_board_slot_meta($record);
    foreach ($defaults as $f => $d) {
        $out[$f] = $record[$f] ?? $d;
    }
    return $out;
}

/**
 * data.xml から保存対象フィールドを読み出す。
 *
 * @return array fields => string value
 */
function ai_gm_board_slot_read_from_xml($room_id) {
    $room_dir  = DIR_ROOT . 'r/n/' . $room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }
    // 必要な関数/クラス群をロード (api_read_handlers.php の ai_gm_ensure_room_helpers が
    // require_once されていない Cookie exe 経路でも動くよう、各依存を個別に遅延ロード)
    if (!function_exists('debug_trace_enter')) {
        require_once DIR_ROOT . 's/common/core.php';
    }
    if (!function_exists('autoloadXmlFile')) {
        require_once DIR_ROOT . 's/common/basicfunction.php';
        require_once DIR_ROOT . 's/common/function.php';
        require_once DIR_ROOT . 's/common/exefunction.php';
    }
    if (!class_exists('classFileLock', false)) {
        require_once DIR_ROOT . 's/common/class.php';
    }
    $xml = autoloadXmlFile($room_file, $mirror);
    if ($xml === false) {
        ai_gm_error(500, 'internal_error', 'data.xml load failed');
    }
    $out = [];
    foreach (ai_gm_board_slot_fields_defaults() as $field => $default) {
        $out[$field] = (string)($xml->head->$field ?? $default);
    }
    return $out;
}

/**
 * data.xml にスロット内容を書き戻す (復元)。ロック付き。
 */
function ai_gm_board_slot_write_to_xml($room_id, $slot_record) {
    $room_dir  = DIR_ROOT . 'r/n/' . $room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }
    // 必要な関数/クラス群をロード (api_read_handlers.php の ai_gm_ensure_room_helpers が
    // require_once されていない Cookie exe 経路でも動くよう、各依存を個別に遅延ロード)
    if (!function_exists('debug_trace_enter')) {
        require_once DIR_ROOT . 's/common/core.php';
    }
    if (!function_exists('autoloadXmlFile')) {
        require_once DIR_ROOT . 's/common/basicfunction.php';
        require_once DIR_ROOT . 's/common/function.php';
        require_once DIR_ROOT . 's/common/exefunction.php';
    }
    if (!class_exists('classFileLock', false)) {
        require_once DIR_ROOT . 's/common/class.php';
    }
    $lock = new classFileLock($room_dir, $room_id . '_lockfile', 5);
    if (!$lock->flock($room_dir)) {
        ai_gm_error(503, 'lock_busy', 'room busy');
    }
    try {
        $xml = autoloadXmlFile($room_file, $mirror);
        if ($xml === false) {
            throw new Exception('data.xml load failed');
        }
        foreach (ai_gm_board_slot_fields_defaults() as $field => $_default) {
            $val = (string)($slot_record[$field] ?? '');
            if (isset($xml->head->$field)) {
                $xml->head->$field = $val;
            } else {
                $xml->head->addChild($field, $val);
            }
        }
        if (!saveRoomXmlFile($xml, $room_file, 'system', 'system', 0)) {
            throw new Exception('saveRoomXmlFile failed');
        }
    } catch (Throwable $e) {
        $lock->unflock($room_dir);
        throw $e;
    }
    $lock->unflock($room_dir);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/board-slots (保存)
// -----------------------------------------------------------------------------

function ai_gm_handle_post_board_slot($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/board-slots');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    $body = is_array($body) ? $body : [];
    $label = ai_gm_board_slot_validate_label($body['label'] ?? null);

    // 無名スロット (label 無し) は slot_default に上書き、ラベル付きは新規 slot_id
    $slot_id = ($label === null) ? AI_GM_BOARD_SLOT_DEFAULT_ID : ai_gm_board_slot_new_id();

    // 現 data.xml からボード情報を読み出す
    $fields = ai_gm_board_slot_read_from_xml($room_id);

    $now = date('c');
    $record = array_merge($fields, [
        'slot_id'  => $slot_id,
        'label'    => $label,
        'saved_by' => $actor_info['actor'],
        'saved_at' => $now,
    ]);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        ai_gm_board_slot_save($pdo, $record);
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Throwable $e) {
        if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Throwable $e2) {} }
        throw $e;
    }

    $event_seq = ai_gm_hook_event($room_id, 'board_slot_saved', $actor_info['actor'], [
        'slot_id'    => $slot_id,
        'label'      => $label,
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(201, [
        'slot' => ai_gm_board_slot_meta($record),
        'seq'  => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/board-slots
// -----------------------------------------------------------------------------

function ai_gm_handle_get_board_slots($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $all = ai_gm_board_slot_load_all($pdo);
    $out = array_map('ai_gm_board_slot_meta', $all);
    ai_gm_json_response(200, [
        'slots' => $out,
        'total' => count($out),
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/board-slots/{slot_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_get_board_slot($room_id, $slot_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');
    ai_gm_board_slot_validate_id($slot_id);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $rec = ai_gm_board_slot_load($pdo, $slot_id);
    if (!$rec) ai_gm_error(404, 'not_found', '対象のボードスロットが見つかりません。');
    ai_gm_json_response(200, [
        'slot' => ai_gm_board_slot_detail($rec),
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/board-slots/{slot_id}/restore
// -----------------------------------------------------------------------------

function ai_gm_handle_post_board_slot_restore($room_id, $slot_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/board-slots/' . $slot_id . '/restore');
    $actor_info = ai_gm_resolve_actor($auth, null);
    ai_gm_board_slot_validate_id($slot_id);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $rec = ai_gm_board_slot_load($pdo, $slot_id);
    if (!$rec) ai_gm_error(404, 'not_found', '対象のボードスロットが見つかりません。');

    // data.xml に書き戻し (ロック付き)
    ai_gm_board_slot_write_to_xml($room_id, $rec);

    $event_seq = ai_gm_hook_event($room_id, 'board_slot_restored', $actor_info['actor'], [
        'slot_id'    => $slot_id,
        'label'      => $rec['label'] ?? null,
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'slot_id'     => $slot_id,
        'label'       => $rec['label'] ?? null,
        'restored_at' => date('c'),
        'seq'         => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// DELETE /rooms/{room_id}/board-slots/{slot_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_delete_board_slot($room_id, $slot_id) {
    $auth = ai_gm_require_write_auth($room_id, 'DELETE', '/rooms/' . $room_id . '/board-slots/' . $slot_id);
    $actor_info = ai_gm_resolve_actor($auth, null);
    ai_gm_board_slot_validate_id($slot_id);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $rec = ai_gm_board_slot_load($pdo, $slot_id);
    if (!$rec) ai_gm_error(404, 'not_found', '対象のボードスロットが見つかりません。');

    $del = $pdo->prepare('DELETE FROM kv WHERE key = ?');
    $del->execute([ai_gm_board_slot_key($slot_id)]);

    $event_seq = ai_gm_hook_event($room_id, 'board_slot_deleted', $actor_info['actor'], [
        'slot_id'    => $slot_id,
        'label'      => $rec['label'] ?? null,
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'deleted' => true,
        'slot_id' => $slot_id,
        'seq'     => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// label でスロットを検索 (Cookie exe/シナリオセット拡張構文 /bl:<label> 用)
// 無名 (label = null) は slot_default を直接返す
// -----------------------------------------------------------------------------

function ai_gm_board_slot_find_by_label($room_id, $label) {
    if ($label === null || $label === '') {
        $pdo = ai_gm_room_db($room_id, 'gm_store');
        return ai_gm_board_slot_load($pdo, AI_GM_BOARD_SLOT_DEFAULT_ID);
    }
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $all = ai_gm_board_slot_load_all($pdo);
    foreach ($all as $r) {
        if (($r['label'] ?? null) === $label) return $r;
    }
    return null;
}

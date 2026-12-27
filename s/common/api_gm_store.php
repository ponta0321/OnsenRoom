<?php
/*========================================================================
AI GM Phase 2.5: GM 専用 KV ストア API

- GET    /rooms/{id}/gm_store/{key}      単一取得
- PUT    /rooms/{id}/gm_store/{key}      書込 (expected_version で楽観ロック)
- DELETE /rooms/{id}/gm_store/{key}      削除
- GET    /rooms/{id}/gm_store            検索 (prefix / tag / limit / cursor)
- POST   /rooms/{id}/gm_store/batch      一括取得 + 一括書込
- GET    /rooms/{id}/settings            setting:* 名前空間を単一オブジェクトで返す
- PUT    /rooms/{id}/settings?merge=     setting:* 名前空間へ全置換 or マージ

全て Bearer `gm_store` スコープ必須。一時停止チェックは書込系のみ
(ミドルウェア層で 423 Locked)。

参照設計書:
  document/ai_gm_integration/05_detailed_specs.md §5.5
  document/ai_gm_integration/02_openapi.yaml /gm_store, /settings
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// 共通: Bearer `gm_store` スコープ必須、room_id 一致、レート制限
// -----------------------------------------------------------------------------

function ai_gm_require_store_auth($room_id, $method, $path) {
    $auth = ai_gm_require_auth(['gm_store']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    // 書込系のみ一時停止チェック (GET は常時許可、PUT/DELETE/POST batch(put_entries有) は制限対象)
    if ($method !== 'GET') {
        ai_gm_check_paused($room_id, $method, $path);
    }
    ai_gm_check_rate_limit($room_id, $method === 'GET' ? 'read' : 'write');
    return $auth;
}

function ai_gm_validate_kv_key($key) {
    // 英数 + : _ - . / のみ、1-256 文字
    if (!is_string($key) || !preg_match('#^[a-zA-Z0-9:_./\-]{1,256}$#', $key)) {
        ai_gm_error(400, 'validation_error', 'Invalid key (allowed: alnum :_-./ 1-256 chars)');
    }
}

function ai_gm_entry_row_to_json($row) {
    return [
        'key'        => $row['key'],
        'value_json' => json_decode($row['value_json'], true),
        'tags'       => $row['tags'] !== null && $row['tags'] !== '' ? explode(',', $row['tags']) : [],
        'version'    => (int)$row['version'],
        'updated_at' => $row['updated_at'],
    ];
}

function ai_gm_tags_to_csv($tags) {
    if (!is_array($tags)) return null;
    $clean = [];
    foreach ($tags as $t) {
        if (!is_string($t) || !preg_match('/^[a-zA-Z0-9_\-]{1,32}$/', $t)) {
            ai_gm_error(400, 'validation_error', 'Invalid tag (alnum _- only, 1-32 chars)');
        }
        $clean[] = $t;
    }
    return empty($clean) ? null : implode(',', $clean);
}

function ai_gm_check_value_size($value_json_encoded) {
    $max = defined('AI_GM_KV_VALUE_MAX_BYTES') ? AI_GM_KV_VALUE_MAX_BYTES : 262144;  // 256KB
    if (strlen($value_json_encoded) > $max) {
        ai_gm_error(413, 'payload_too_large',
            "value_json too large (max $max bytes, got " . strlen($value_json_encoded) . ')');
    }
}

// -----------------------------------------------------------------------------
// GET /rooms/{id}/gm_store/{key}
// -----------------------------------------------------------------------------

function ai_gm_handle_gm_store_get($room_id, $key) {
    $auth = ai_gm_require_store_auth($room_id, 'GET', '/rooms/' . $room_id . '/gm_store/' . $key);
    ai_gm_validate_kv_key($key);
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare('SELECT key, value_json, tags, version, updated_at FROM kv WHERE key = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    if (!$row) {
        ai_gm_error(404, 'not_found', 'key not found');
    }
    ai_gm_json_response(200, ai_gm_entry_row_to_json($row));
}

// -----------------------------------------------------------------------------
// PUT /rooms/{id}/gm_store/{key}
// -----------------------------------------------------------------------------

function ai_gm_handle_gm_store_put($room_id, $key) {
    $auth = ai_gm_require_store_auth($room_id, 'PUT', '/rooms/' . $room_id . '/gm_store/' . $key);
    $idem_key = ai_gm_check_idempotency($room_id, 'PUT', '/rooms/' . $room_id . '/gm_store/' . $key);
    ai_gm_validate_kv_key($key);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    if (!array_key_exists('value_json', $body)) {
        ai_gm_error(400, 'validation_error', 'value_json is required');
    }
    $value_json = $body['value_json'];
    $value_encoded = json_encode($value_json, JSON_UNESCAPED_UNICODE);
    ai_gm_check_value_size($value_encoded);

    $tags_csv = isset($body['tags']) ? ai_gm_tags_to_csv($body['tags']) : null;
    $expected_version = isset($body['expected_version']) && $body['expected_version'] !== null
        ? (int)$body['expected_version']
        : null;

    $pdo = ai_gm_room_db($room_id, 'gm_store');

    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        $stmt = $pdo->prepare('SELECT version FROM kv WHERE key = ?');
        $stmt->execute([$key]);
        $cur = $stmt->fetchColumn();
        $exists = $cur !== false;
        $cur_version = $exists ? (int)$cur : 0;

        if ($expected_version !== null && $expected_version !== $cur_version) {
            $pdo->exec('COMMIT');
            $in_tx = false;
            ai_gm_error(409, 'version_conflict',
                'expected_version mismatch',
                ['expected' => $expected_version, 'actual' => $cur_version]
            );
        }

        $new_version = $cur_version + 1;
        $now = date('c');
        if ($exists) {
            $up = $pdo->prepare('UPDATE kv SET value_json = ?, tags = ?, version = ?, updated_at = ? WHERE key = ?');
            $up->execute([$value_encoded, $tags_csv, $new_version, $now, $key]);
            $status = 200;
        } else {
            $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, ?, ?, ?)');
            $ins->execute([$key, $value_encoded, $tags_csv, $new_version, $now]);
            $status = 201;
        }
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Exception $e) {
        if (!empty($in_tx)) {
            try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) { /* ignore */ }
        }
        throw $e;
    }

    $response = [
        'key'        => $key,
        'value_json' => $value_json,
        'tags'       => $tags_csv !== null ? explode(',', $tags_csv) : [],
        'version'    => $new_version,
        'updated_at' => $now,
    ];
    $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

    ai_gm_store_idempotency($idem_key, 'PUT',
        '/rooms/' . $room_id . '/gm_store/' . $key, $room_id, $response_json);

    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo $response_json;
    exit;
}

// -----------------------------------------------------------------------------
// DELETE /rooms/{id}/gm_store/{key}
// -----------------------------------------------------------------------------

function ai_gm_handle_gm_store_delete($room_id, $key) {
    $auth = ai_gm_require_store_auth($room_id, 'DELETE', '/rooms/' . $room_id . '/gm_store/' . $key);
    ai_gm_validate_kv_key($key);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare('DELETE FROM kv WHERE key = ?');
    $stmt->execute([$key]);
    // 204 (存在しなくても冪等)
    http_response_code(204);
    exit;
}

// -----------------------------------------------------------------------------
// GET /rooms/{id}/gm_store  (検索)
// -----------------------------------------------------------------------------

function ai_gm_handle_gm_store_search($room_id) {
    $auth = ai_gm_require_store_auth($room_id, 'GET', '/rooms/' . $room_id . '/gm_store');

    $prefix = isset($_GET['prefix']) ? (string)$_GET['prefix'] : null;
    $tag    = isset($_GET['tag']) ? (string)$_GET['tag'] : null;
    $limit  = isset($_GET['limit']) ? max(1, min(500, (int)$_GET['limit'])) : 100;
    $cursor = isset($_GET['cursor']) ? (string)$_GET['cursor'] : null;

    if ($prefix !== null && !preg_match('#^[a-zA-Z0-9:_./\-]{1,256}$#', $prefix)) {
        ai_gm_error(400, 'validation_error', 'Invalid prefix');
    }
    if ($tag !== null && !preg_match('/^[a-zA-Z0-9_\-]{1,32}$/', $tag)) {
        ai_gm_error(400, 'validation_error', 'Invalid tag');
    }

    $pdo = ai_gm_room_db($room_id, 'gm_store');

    $where = [];
    $args = [];
    if ($prefix !== null) {
        $where[] = 'key LIKE ?';
        $args[] = $prefix . '%';
    }
    if ($tag !== null) {
        // CSV に tag が含まれるかを LIKE で検索 (完全な tag_name マッチにするため , で囲む)
        $where[] = "(',' || tags || ',') LIKE ?";
        $args[] = '%,' . $tag . ',%';
    }
    if ($cursor !== null) {
        $where[] = 'key > ?';
        $args[] = $cursor;
    }

    $sql = 'SELECT key, value_json, tags, version, updated_at FROM kv';
    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY key ASC LIMIT ' . ($limit + 1);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($args);
    $rows = $stmt->fetchAll();

    $next_cursor = null;
    if (count($rows) > $limit) {
        $next_cursor = $rows[$limit - 1]['key'];
        $rows = array_slice($rows, 0, $limit);
    }

    $entries = array_map('ai_gm_entry_row_to_json', $rows);
    ai_gm_json_response(200, ['entries' => $entries, 'next_cursor' => $next_cursor]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{id}/gm_store/batch
// -----------------------------------------------------------------------------

function ai_gm_handle_gm_store_batch($room_id) {
    // get_prefix のみならば一時停止中も許可 (ai_gm_check_paused 内でホワイトリスト判定済)
    $auth = ai_gm_require_store_auth($room_id, 'POST', '/rooms/' . $room_id . '/gm_store/batch');

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    $get_prefix = isset($body['get_prefix']) ? (string)$body['get_prefix'] : null;
    $put_entries = isset($body['put_entries']) && is_array($body['put_entries'])
        ? $body['put_entries']
        : [];

    $got = [];
    $put_count = 0;
    $pdo = ai_gm_room_db($room_id, 'gm_store');

    // get_prefix
    if ($get_prefix !== null && $get_prefix !== '') {
        if (!preg_match('#^[a-zA-Z0-9:_./\-]{1,256}$#', $get_prefix)) {
            ai_gm_error(400, 'validation_error', 'Invalid get_prefix');
        }
        $stmt = $pdo->prepare('SELECT key, value_json, tags, version, updated_at FROM kv WHERE key LIKE ? ORDER BY key ASC LIMIT 500');
        $stmt->execute([$get_prefix . '%']);
        $got = array_map('ai_gm_entry_row_to_json', $stmt->fetchAll());
    }

    // put_entries (一括書込、トランザクション)
    if (!empty($put_entries)) {
        $in_tx = false;
        try {
            $pdo->exec('BEGIN IMMEDIATE');
            $in_tx = true;
            foreach ($put_entries as $entry) {
                if (!is_array($entry)) {
                    $pdo->exec('ROLLBACK'); $in_tx = false;
                    ai_gm_error(400, 'validation_error', 'put_entries item must be object');
                }
                $k = isset($entry['key']) ? (string)$entry['key'] : '';
                if (!preg_match('#^[a-zA-Z0-9:_./\-]{1,256}$#', $k)) {
                    $pdo->exec('ROLLBACK'); $in_tx = false;
                    ai_gm_error(400, 'validation_error', 'Invalid key in put_entries');
                }
                if (!array_key_exists('value_json', $entry)) {
                    $pdo->exec('ROLLBACK'); $in_tx = false;
                    ai_gm_error(400, 'validation_error', 'value_json is required in put_entries');
                }
                $v_encoded = json_encode($entry['value_json'], JSON_UNESCAPED_UNICODE);
                ai_gm_check_value_size($v_encoded);
                $tags_csv = isset($entry['tags']) ? ai_gm_tags_to_csv($entry['tags']) : null;

                $cur = $pdo->prepare('SELECT version FROM kv WHERE key = ?');
                $cur->execute([$k]);
                $exists = $cur->fetchColumn();
                $new_ver = $exists !== false ? ((int)$exists + 1) : 1;
                $now = date('c');

                if ($exists !== false) {
                    $up = $pdo->prepare('UPDATE kv SET value_json = ?, tags = ?, version = ?, updated_at = ? WHERE key = ?');
                    $up->execute([$v_encoded, $tags_csv, $new_ver, $now, $k]);
                } else {
                    $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, ?, ?, ?)');
                    $ins->execute([$k, $v_encoded, $tags_csv, $new_ver, $now]);
                }
                $put_count++;
            }
            $pdo->exec('COMMIT');
            $in_tx = false;
        } catch (Exception $e) {
            if ($in_tx) {
                try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) { /* ignore */ }
            }
            throw $e;
        }
    }

    ai_gm_json_response(200, ['got' => $got, 'put_count' => $put_count]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{id}/settings
//
// setting:* 名前空間を展開して単一オブジェクトで返す。
// 例: setting:difficulty → difficulty, setting:info_policy → info_policy
// -----------------------------------------------------------------------------

function ai_gm_handle_settings_get($room_id) {
    $auth = ai_gm_require_store_auth($room_id, 'GET', '/rooms/' . $room_id . '/settings');
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare("SELECT key, value_json FROM kv WHERE key LIKE 'setting:%' ORDER BY key ASC");
    $stmt->execute();
    $out = new stdClass();
    while ($row = $stmt->fetch()) {
        $suffix = substr($row['key'], strlen('setting:'));
        $out->{$suffix} = json_decode($row['value_json'], true);
    }
    ai_gm_json_response(200, $out);
}

// -----------------------------------------------------------------------------
// PUT /rooms/{id}/settings?merge=
//
// merge=false (default): setting:* を全削除してから新しい内容で全置換
// merge=true:            指定されたキーだけ update、残りはそのまま
// -----------------------------------------------------------------------------

function ai_gm_handle_settings_put($room_id) {
    $auth = ai_gm_require_store_auth($room_id, 'PUT', '/rooms/' . $room_id . '/settings');

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body) && !is_object($body)) {
        ai_gm_error(400, 'validation_error', 'Request body must be a JSON object');
    }
    if (!is_array($body)) $body = (array)$body;

    $merge = isset($_GET['merge']) && in_array(strtolower((string)$_GET['merge']), ['1', 'true', 'yes'], true);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $in_tx = false;
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        if (!$merge) {
            // 全置換: 既存の setting:* を全削除
            $pdo->exec("DELETE FROM kv WHERE key LIKE 'setting:%'");
        }

        foreach ($body as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-zA-Z0-9_\-]{1,200}$/', $k)) {
                $pdo->exec('ROLLBACK'); $in_tx = false;
                ai_gm_error(400, 'validation_error', 'Invalid setting key: ' . $k);
            }
            $full_key = 'setting:' . $k;
            $v_encoded = json_encode($v, JSON_UNESCAPED_UNICODE);
            ai_gm_check_value_size($v_encoded);

            $cur = $pdo->prepare('SELECT version FROM kv WHERE key = ?');
            $cur->execute([$full_key]);
            $exists = $cur->fetchColumn();
            $new_ver = $exists !== false ? ((int)$exists + 1) : 1;
            $now = date('c');

            if ($exists !== false) {
                $up = $pdo->prepare('UPDATE kv SET value_json = ?, version = ?, updated_at = ? WHERE key = ?');
                $up->execute([$v_encoded, $new_ver, $now, $full_key]);
            } else {
                $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, NULL, ?, ?)');
                $ins->execute([$full_key, $v_encoded, $new_ver, $now]);
            }
        }
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Exception $e) {
        if (!empty($in_tx)) {
            try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) { /* ignore */ }
        }
        throw $e;
    }

    ai_gm_json_response(200, ['ok' => true, 'merge' => $merge]);
}

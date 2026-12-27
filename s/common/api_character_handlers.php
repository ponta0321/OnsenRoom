<?php
/*========================================================================
Platform API キャラクター系ハンドラ

- POST  /rooms/{id}/characters/{char_id}/tags
    AI GM が詳細 A/B/C 内のタグ記法 `[タグ名:値]` を一点更新する。
    set_value / delta / add / remove をサポート。<tag> CSV も再計算して即時反映。

- PATCH /rooms/{id}/characters/{char_id}/detail
    AI GM が詳細 A/B/C の自由テキストを部分更新する。
    op: replace (文字列置換) / splice (文字オフセット指定) をサポート。

参照:
  document/work_logs/20261228_room_feature_inventory.md (Priority High #3)
  TRPGオンセン ヘルプ 88_10 (タグ記法 [タグ名:値]) / 85_10 (詳細 A/B/C の位置づけ)
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// 共通: キャラ XML のロードと更新 (counters 既存ロジックと似た流れ)
// -----------------------------------------------------------------------------

/**
 * 指定キャラの XML を開き、owner_pid / char_file / char_dir / lock を得る。
 * ロックは呼出し元が責任を持って unflock する。
 * 失敗時は ai_gm_error で exit。
 *
 * @return [string owner_pid, string char_file, string char_dir, classFileLock lock, SimpleXMLElement cxml]
 */
function ai_gm_open_character_for_write($room_id, $character_id) {
    ai_gm_ensure_room_helpers();
    $safe_room_id = basename($room_id);
    if ($safe_room_id !== $room_id || !preg_match('/^[a-zA-Z0-9_-]+$/', $safe_room_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid room_id');
    }
    if (!preg_match('/^[a-zA-Z0-9]+$/', $character_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid character_id');
    }
    $room_dir = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    if (!is_dir($room_dir)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }
    $owner_pid = null;
    $char_file = null;
    $dirs = scandir($room_dir);
    foreach ($dirs as $d) {
        if ($d === '.' || $d === '..') continue;
        if (!preg_match('/^[a-zA-Z0-9]+$/', $d)) continue;
        $cand = $room_dir . $d . '/' . $character_id . '.xml';
        if (file_exists($cand)) {
            $owner_pid = $d;
            $char_file = $cand;
            break;
        }
    }
    if ($char_file === null) {
        ai_gm_error(404, 'not_found', 'character not found');
    }
    $char_dir = dirname($char_file) . '/';
    $lock = new classFileLock($char_dir, $character_id . '_lockfile', 5);
    if (!$lock->flock($char_dir)) {
        ai_gm_error(503, 'lock_timeout', 'Failed to acquire character lock');
    }
    $cxml = simplexml_load_file($char_file);
    if ($cxml === false) {
        $lock->unflock($char_dir);
        ai_gm_error(500, 'internal_error', 'Failed to load character data');
    }
    return [$owner_pid, $char_file, $char_dir, $lock, $cxml];
}

/**
 * タグ記法 `[タグ名:値]` を詳細 A/B/C からスキャンし、tag_name の全マッチを返す。
 *
 * 戻り値: [['field' => 'detail_a', 'offset' => N, 'length' => L, 'value' => '42'], ...]
 *   offset は mb_substr ベース (文字数)
 */
function ai_gm_scan_tag_occurrences(SimpleXMLElement $cxml, $tag_name) {
    $out = [];
    foreach (['detail_a', 'detail_b', 'detail_c'] as $field) {
        $text = (string)$cxml->{$field};
        if ($text === '') continue;
        // タグ名を正規表現リテラルに
        $tag_quoted = preg_quote($tag_name, '/');
        if (preg_match_all('/\[' . $tag_quoted . ':([^\]\r\n]*)\]/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
            // PREG_OFFSET_CAPTURE はバイトオフセット。文字オフセットへ変換
            foreach ($matches[0] as $i => $m0) {
                $byte_offset = $m0[1];
                $char_offset = mb_strlen(substr($text, 0, $byte_offset));
                $out[] = [
                    'field'       => $field,
                    'char_offset' => $char_offset,
                    'byte_offset' => $byte_offset,
                    'length'      => mb_strlen($m0[0]),
                    'value_raw'   => $matches[1][$i][0],
                ];
            }
        }
    }
    return $out;
}

/**
 * <tag> CSV を detail_a/b/c から全スキャンして再構築する (本体パーサ代替)。
 * 各フィールドを走査して全 [name:value] を抽出、重複時は最後出現を採用。
 */
function ai_gm_recompute_tag_csv(SimpleXMLElement $cxml) {
    $tags = [];
    foreach (['detail_a', 'detail_b', 'detail_c'] as $field) {
        $text = (string)$cxml->{$field};
        if ($text === '') continue;
        if (preg_match_all('/\[([^\]\r\n:]+):([^\]\r\n]*)\]/u', $text, $matches)) {
            foreach ($matches[1] as $i => $name) {
                $tags[$name] = $matches[2][$i];  // 同名は後勝ち
            }
        }
    }
    $rec = [];
    foreach ($tags as $n => $v) {
        $rec[] = $n . '|' . $v;
    }
    $cxml->tag = implode('^', $rec);
    return $tags;
}

/**
 * tag_name / value のバリデーション。
 * [タグ名:値] に入れられる文字を制限する。
 */
function ai_gm_validate_tag_name($name) {
    if (!is_string($name) || $name === '') {
        ai_gm_error(400, 'validation_error', 'tag_name is required');
    }
    if (mb_strlen($name) > 32) {
        ai_gm_error(400, 'validation_error', 'tag_name too long (max 32 chars)');
    }
    // [ ] : | ^ 改行 / 制御文字を禁止
    if (preg_match('/[\[\]:|\^\x00-\x1F]/u', $name)) {
        ai_gm_error(400, 'validation_error', 'tag_name contains invalid characters');
    }
}

function ai_gm_validate_tag_value($value) {
    $v = (string)$value;
    if (mb_strlen($v) > 200) {
        ai_gm_error(400, 'validation_error', 'tag value too long (max 200 chars)');
    }
    if (preg_match('/[\[\]\x00-\x1F]/u', $v)) {
        ai_gm_error(400, 'validation_error', 'tag value contains invalid characters');
    }
}

// -----------------------------------------------------------------------------
// POST /rooms/{id}/characters/{char_id}/tags
//
// body:
//   op: "set_value" | "delta" | "add" | "remove"
//   tag_name: string (必須)
//   value: string | number (set_value / add のとき必須)
//   delta: number (delta のとき必須)
//   scope: "detail_a" | "detail_b" | "detail_c" | "any" (省略時 any)
// -----------------------------------------------------------------------------

function ai_gm_handle_post_character_tag($room_id, $character_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/characters/' . $character_id . '/tags');
    $idem_key = ai_gm_check_idempotency($room_id, 'POST', '/rooms/' . $room_id . '/characters/' . $character_id . '/tags');

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    $op = isset($body['op']) ? (string)$body['op'] : '';
    $valid_ops = ['set_value', 'delta', 'add', 'remove'];
    if (!in_array($op, $valid_ops, true)) {
        ai_gm_error(400, 'validation_error', 'op must be one of: ' . implode(', ', $valid_ops));
    }

    $tag_name = isset($body['tag_name']) ? (string)$body['tag_name'] : '';
    ai_gm_validate_tag_name($tag_name);

    $scope = isset($body['scope']) ? (string)$body['scope'] : 'any';
    if (!in_array($scope, ['any', 'detail_a', 'detail_b', 'detail_c'], true)) {
        ai_gm_error(400, 'validation_error', 'scope must be any|detail_a|detail_b|detail_c');
    }

    // op 別必須パラメータ
    if ($op === 'set_value' || $op === 'add') {
        if (!array_key_exists('value', $body)) {
            ai_gm_error(400, 'validation_error', "$op requires 'value'");
        }
        ai_gm_validate_tag_value($body['value']);
    }
    if ($op === 'delta') {
        if (!array_key_exists('delta', $body) || !is_numeric($body['delta'])) {
            ai_gm_error(400, 'validation_error', 'delta requires numeric delta');
        }
    }

    // reason (監査用、任意)
    $reason = isset($body['reason']) ? (string)$body['reason'] : '';
    if (mb_strlen($reason) > 200) {
        ai_gm_error(400, 'validation_error', 'reason too long');
    }

    // キャラを開く
    [$owner_pid, $char_file, $char_dir, $lock, $cxml] = ai_gm_open_character_for_write($room_id, $character_id);

    // actor 解決 (pl_proxy は他人キャラ不可)
    $actor_info = ai_gm_resolve_actor($auth, null);
    if ($actor_info['actor_mode'] === 'pl_proxy' && $owner_pid !== $actor_info['principal_id']) {
        $lock->unflock($char_dir);
        ai_gm_error(403, 'forbidden_owner', 'pl_proxy can only modify own characters');
    }

    try {
        // 既存出現をスキャン (scope 指定ありなら絞る)
        $occurrences = ai_gm_scan_tag_occurrences($cxml, $tag_name);
        if ($scope !== 'any') {
            $occurrences = array_values(array_filter($occurrences, function ($o) use ($scope) {
                return $o['field'] === $scope;
            }));
        }
        $existing_count = count($occurrences);

        // 複数マッチは原則 409 (曖昧性回避)
        //   例外: op=remove は全削除する選択肢を取れるようにする (将来、今回は 409)
        if ($existing_count > 1) {
            $lock->unflock($char_dir);
            ai_gm_error(409, 'tag_ambiguous',
                "tag '$tag_name' has $existing_count occurrences; narrow with 'scope' or remove duplicates first",
                ['count' => $existing_count, 'occurrences' => $occurrences]
            );
        }

        $value_before = null;
        $value_after  = null;
        $field_changed = null;

        if ($op === 'set_value') {
            if ($existing_count === 0) {
                $lock->unflock($char_dir);
                ai_gm_error(404, 'tag_not_found',
                    "tag '$tag_name' not found; use op=add to create it",
                    ['tag_name' => $tag_name]
                );
            }
            $occ = $occurrences[0];
            $value_before = $occ['value_raw'];
            $value_after  = (string)$body['value'];
            // detail 書き換え
            $new_literal = '[' . $tag_name . ':' . $value_after . ']';
            $text = (string)$cxml->{$occ['field']};
            $new_text = substr($text, 0, $occ['byte_offset']) . $new_literal . substr($text, $occ['byte_offset'] + strlen('[' . $tag_name . ':' . $occ['value_raw'] . ']'));
            $cxml->{$occ['field']} = $new_text;
            $field_changed = $occ['field'];
        } elseif ($op === 'delta') {
            if ($existing_count === 0) {
                $lock->unflock($char_dir);
                ai_gm_error(404, 'tag_not_found',
                    "tag '$tag_name' not found; cannot apply delta to nonexistent tag",
                    ['tag_name' => $tag_name]
                );
            }
            $occ = $occurrences[0];
            if (!is_numeric($occ['value_raw'])) {
                $lock->unflock($char_dir);
                ai_gm_error(422, 'tag_not_numeric',
                    "tag '$tag_name' current value is not numeric: '{$occ['value_raw']}'",
                    ['value_raw' => $occ['value_raw']]
                );
            }
            $value_before = $occ['value_raw'];
            $new_num = (float)$occ['value_raw'] + (float)$body['delta'];
            // 整数っぽければ整数表記、そうでなければそのまま
            $value_after = (abs($new_num - round($new_num)) < 1e-9) ? (string)(int)round($new_num) : (string)$new_num;
            $new_literal = '[' . $tag_name . ':' . $value_after . ']';
            $text = (string)$cxml->{$occ['field']};
            $new_text = substr($text, 0, $occ['byte_offset']) . $new_literal . substr($text, $occ['byte_offset'] + strlen('[' . $tag_name . ':' . $occ['value_raw'] . ']'));
            $cxml->{$occ['field']} = $new_text;
            $field_changed = $occ['field'];
        } elseif ($op === 'add') {
            if ($existing_count > 0) {
                $lock->unflock($char_dir);
                ai_gm_error(409, 'tag_already_exists',
                    "tag '$tag_name' already exists; use set_value to update",
                    ['tag_name' => $tag_name]
                );
            }
            $target_field = $scope !== 'any' ? $scope : 'detail_a';
            $value_after = (string)$body['value'];
            $new_literal = '[' . $tag_name . ':' . $value_after . ']';
            $text = (string)$cxml->{$target_field};
            // 既存末尾に改行で追記 (改行の有無に応じて)
            if ($text !== '' && !preg_match('/[\r\n]$/u', $text)) {
                $text .= "\n";
            }
            $text .= $new_literal;
            $cxml->{$target_field} = $text;
            $field_changed = $target_field;
        } elseif ($op === 'remove') {
            if ($existing_count === 0) {
                // 冪等: 無ければ 204 相当 (成功、何もせず)
                $lock->unflock($char_dir);
                http_response_code(200);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode([
                    'removed'      => false,
                    'tag_name'     => $tag_name,
                    'value_before' => null,
                    'seq'          => null,
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $occ = $occurrences[0];
            $value_before = $occ['value_raw'];
            $text = (string)$cxml->{$occ['field']};
            $literal_len = strlen('[' . $tag_name . ':' . $occ['value_raw'] . ']');
            $new_text = substr($text, 0, $occ['byte_offset']) . substr($text, $occ['byte_offset'] + $literal_len);
            // 直前が改行、直後が改行なら改行も 1 つ削る (タグ単独行を綺麗に)
            // 安全策: 単純に置換、空行が残っても害は少ない
            $cxml->{$occ['field']} = $new_text;
            $field_changed = $occ['field'];
        }

        // <tag> CSV 再計算 (本体パーサ代替)
        ai_gm_recompute_tag_csv($cxml);

        // 保存
        $ok = $cxml->asXML($char_file);
        $lock->unflock($char_dir);
        if ($ok === false) {
            ai_gm_error(500, 'internal_error', 'Failed to save character data');
        }

        // events.sqlite に character_tag_changed
        $event_seq = ai_gm_hook_event($room_id, 'character_tag_changed', $actor_info['actor'], [
            'character_id' => $character_id,
            'tag_name'     => $tag_name,
            'op'           => $op,
            'value_before' => $value_before,
            'value_after'  => $value_after,
            'field'        => $field_changed,
            'reason'       => $reason,
            'actor_mode'   => $actor_info['actor_mode'],
        ]);

        $response = [
            'op'           => $op,
            'tag_name'     => $tag_name,
            'value_before' => $value_before,
            'value_after'  => $value_after,
            'field'        => $field_changed,
            'seq'          => $event_seq,
        ];
        $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

        ai_gm_store_idempotency($idem_key, 'POST',
            '/rooms/' . $room_id . '/characters/' . $character_id . '/tags',
            $room_id, $response_json);

        http_response_code(200);
        header('Content-Type: application/json; charset=UTF-8');
        echo $response_json;
        exit;
    } catch (Exception $e) {
        if (method_exists($lock, 'unflock')) {
            $lock->unflock($char_dir);
        }
        throw $e;
    }
}

// -----------------------------------------------------------------------------
// PATCH /rooms/{id}/characters/{char_id}/detail
//
// Phase β: 詳細 A/B/C の自由テキストを部分更新。
//
// body:
//   field: "detail_a" | "detail_b" | "detail_c" (必須)
//   op: "replace" | "splice" | "append"
//
//   op=replace:
//     find: string (必須)
//     replace: string (必須)
//     expected_count: int (省略時 1、曖昧性回避)
//
//   op=splice:
//     offset: int (文字オフセット、必須)
//     length: int (置換する文字数、必須)
//     replace: string (必須)
//
//   op=append:
//     text: string (必須)
// -----------------------------------------------------------------------------

function ai_gm_handle_patch_character_detail($room_id, $character_id) {
    $auth = ai_gm_require_write_auth($room_id, 'PATCH', '/rooms/' . $room_id . '/characters/' . $character_id . '/detail');
    $idem_key = ai_gm_check_idempotency($room_id, 'PATCH', '/rooms/' . $room_id . '/characters/' . $character_id . '/detail');

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    $field = isset($body['field']) ? (string)$body['field'] : '';
    if (!in_array($field, ['detail_a', 'detail_b', 'detail_c'], true)) {
        ai_gm_error(400, 'validation_error', 'field must be detail_a|detail_b|detail_c');
    }

    $op = isset($body['op']) ? (string)$body['op'] : '';
    $valid_ops = ['replace', 'splice', 'append'];
    if (!in_array($op, $valid_ops, true)) {
        ai_gm_error(400, 'validation_error', 'op must be one of: ' . implode(', ', $valid_ops));
    }

    // キャラを開く
    [$owner_pid, $char_file, $char_dir, $lock, $cxml] = ai_gm_open_character_for_write($room_id, $character_id);

    $actor_info = ai_gm_resolve_actor($auth, null);
    if ($actor_info['actor_mode'] === 'pl_proxy' && $owner_pid !== $actor_info['principal_id']) {
        $lock->unflock($char_dir);
        ai_gm_error(403, 'forbidden_owner', 'pl_proxy can only modify own characters');
    }

    try {
        $text = (string)$cxml->{$field};
        $new_text = null;
        $summary = ['op' => $op, 'field' => $field];

        if ($op === 'replace') {
            $find = isset($body['find']) ? (string)$body['find'] : '';
            if ($find === '') {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error', 'find is required and non-empty');
            }
            $replace = isset($body['replace']) ? (string)$body['replace'] : '';
            if (mb_strlen($replace) > 10000) {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error', 'replace too long (max 10000 chars)');
            }
            $expected = isset($body['expected_count']) ? (int)$body['expected_count'] : 1;
            if ($expected < 1) $expected = 1;

            // 全マッチ数を取得 (mb_substr_count は PHP 標準にないので mb_split 的手段)
            //   simple: substr_count は byte-safe で問題なし (UTF-8 の部分一致はしない)
            $count = substr_count($text, $find);
            if ($count === 0) {
                $lock->unflock($char_dir);
                ai_gm_error(404, 'find_not_found',
                    "find pattern not found in $field",
                    ['field' => $field]
                );
            }
            if ($count !== $expected) {
                $lock->unflock($char_dir);
                ai_gm_error(409, 'find_count_mismatch',
                    "found $count occurrences of 'find' but expected_count=$expected",
                    ['found' => $count, 'expected' => $expected]
                );
            }
            $new_text = str_replace($find, $replace, $text);
            $summary['replaced_count'] = $count;
        } elseif ($op === 'splice') {
            if (!isset($body['offset']) || !is_int($body['offset'])) {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error', 'offset (int, char-based) is required');
            }
            if (!isset($body['length']) || !is_int($body['length'])) {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error', 'length (int) is required');
            }
            $offset = (int)$body['offset'];
            $length = (int)$body['length'];
            $replace = isset($body['replace']) ? (string)$body['replace'] : '';
            if ($offset < 0 || $length < 0) {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error', 'offset and length must be >= 0');
            }
            $total_len = mb_strlen($text);
            if ($offset + $length > $total_len) {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error',
                    'offset+length exceeds current text length',
                    ['current_length' => $total_len]
                );
            }
            if (mb_strlen($replace) > 10000) {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error', 'replace too long (max 10000 chars)');
            }
            $before = mb_substr($text, 0, $offset);
            $after  = mb_substr($text, $offset + $length);
            $new_text = $before . $replace . $after;
            $summary['removed_chars']  = $length;
            $summary['inserted_chars'] = mb_strlen($replace);
        } elseif ($op === 'append') {
            $append = isset($body['text']) ? (string)$body['text'] : '';
            if ($append === '') {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error', 'text is required for append');
            }
            if (mb_strlen($append) > 10000) {
                $lock->unflock($char_dir);
                ai_gm_error(400, 'validation_error', 'text too long (max 10000 chars)');
            }
            // 区切り改行 (既存末尾が改行でなければ追加)
            $sep = ($text !== '' && !preg_match('/[\r\n]$/u', $text)) ? "\n" : '';
            $new_text = $text . $sep . $append;
            $summary['appended_chars'] = mb_strlen($append);
        }

        if ($new_text === null) {
            $lock->unflock($char_dir);
            ai_gm_error(500, 'internal_error', 'op resolved to no-op');
        }

        $cxml->{$field} = $new_text;

        // <tag> CSV を再計算 (詳細の変更で [name:val] が増減するため)
        ai_gm_recompute_tag_csv($cxml);

        $ok = $cxml->asXML($char_file);
        $lock->unflock($char_dir);
        if ($ok === false) {
            ai_gm_error(500, 'internal_error', 'Failed to save character data');
        }

        // events
        $event_seq = ai_gm_hook_event($room_id, 'character_detail_changed', $actor_info['actor'], [
            'character_id' => $character_id,
            'field'        => $field,
            'op'           => $op,
            'summary'      => $summary,
            'actor_mode'   => $actor_info['actor_mode'],
        ]);

        $response = [
            'field'       => $field,
            'op'          => $op,
            'summary'     => $summary,
            'new_length'  => mb_strlen($new_text),
            'seq'         => $event_seq,
        ];
        $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

        ai_gm_store_idempotency($idem_key, 'PATCH',
            '/rooms/' . $room_id . '/characters/' . $character_id . '/detail',
            $room_id, $response_json);

        http_response_code(200);
        header('Content-Type: application/json; charset=UTF-8');
        echo $response_json;
        exit;
    } catch (Exception $e) {
        if (method_exists($lock, 'unflock')) {
            $lock->unflock($char_dir);
        }
        throw $e;
    }
}

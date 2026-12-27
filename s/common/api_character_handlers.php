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
 * タグ名の正規化。
 *   ・全角英数記号 → 半角 (mb_convert_kana 'a')
 *   ・半角カナ → 全角カナ (濁点合成含む) (mb_convert_kana 'KV')
 *   ・全角スペース → 半角スペース ('s')
 *   ・ひらがな → カタカナ ('C')
 *   ・英字を小文字化
 *   ・空白, ハイフン, 中黒 '・', 長音 'ー', アンダースコア '_' を削除
 *   ・前後トリム
 *
 * 例:
 *   'HP', 'Hp', 'hp', 'ＨＰ', 'ｈｐ' → 'hp'
 *   'ヒット-ポイント', 'ﾋｯﾄﾎﾟｲﾝﾄ', 'ひっとぽいんと' → 'ヒットポイント'
 */
function ai_gm_normalize_tag_name($name) {
    if (!is_string($name)) return '';
    $s = $name;
    // 1) 半角カナ→全角カナ + 濁点合成、全角英数記号→半角、全角スペース→半角
    $s = mb_convert_kana($s, 'KVas');
    // 2) ひらがな→カタカナ (全角カナに揃える)
    $s = mb_convert_kana($s, 'C');
    // 3) 英字を小文字化
    $s = mb_strtolower($s);
    // 4) 記号削除 (半角/全角スペース、ハイフン類、中黒、長音、アンダースコア)
    //    ハイフン類: '-' / U+2010 / U+2212 / U+FF0D (全角) 等まとめて
    $s = preg_replace('/[\s\-‐‑‒–—―ー・_]+/u', '', $s);
    return trim($s);
}

/**
 * タグ記法 `[タグ名:値]` を詳細 A/B/C からスキャンし、tag_name の全マッチを返す。
 *
 * 戻り値: [['field' => 'detail_a', 'offset' => N, 'length' => L, 'value' => '42', 'actual_name' => 'HP'], ...]
 *   offset は mb_substr ベース (文字数)
 *
 * @param string $tag_name   検索対象タグ名
 * @param string $match_mode 'exact' (完全一致、既定) | 'normalized' (正規化マッチ、カナ/かな/記号統一)
 */
function ai_gm_scan_tag_occurrences(SimpleXMLElement $cxml, $tag_name, $match_mode = 'exact') {
    $out = [];
    $target_norm = ($match_mode === 'normalized') ? ai_gm_normalize_tag_name($tag_name) : null;

    foreach (['detail_a', 'detail_b', 'detail_c'] as $field) {
        $text = (string)$cxml->{$field};
        if ($text === '') continue;

        if ($match_mode === 'exact') {
            // タグ名を正規表現リテラルに (完全一致)
            $tag_quoted = preg_quote($tag_name, '/');
            if (preg_match_all('/\[' . $tag_quoted . ':([^\]\r\n]*)\]/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $i => $m0) {
                    $byte_offset = $m0[1];
                    $char_offset = mb_strlen(substr($text, 0, $byte_offset));
                    $out[] = [
                        'field'       => $field,
                        'char_offset' => $char_offset,
                        'byte_offset' => $byte_offset,
                        'length'      => mb_strlen($m0[0]),
                        'value_raw'   => $matches[1][$i][0],
                        'actual_name' => $tag_name,
                    ];
                }
            }
        } else {
            // normalized: 全ての [NAME:値] を拾って、NAME の正規化後が target_norm と一致するものを集める
            if (preg_match_all('/\[([^\]\r\n:]+):([^\]\r\n]*)\]/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as $i => $m0) {
                    $actual_name = $matches[1][$i][0];
                    if (ai_gm_normalize_tag_name($actual_name) !== $target_norm) continue;
                    $byte_offset = $m0[1];
                    $char_offset = mb_strlen(substr($text, 0, $byte_offset));
                    $out[] = [
                        'field'       => $field,
                        'char_offset' => $char_offset,
                        'byte_offset' => $byte_offset,
                        'length'      => mb_strlen($m0[0]),
                        'value_raw'   => $matches[2][$i][0],
                        'actual_name' => $actual_name,
                    ];
                }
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
 * 既存の <tag> CSV ('NAME|VAL^NAME2|VAL2') を {name => value} にパース。
 * 本体由来の <tag> を読み取る際にも使えるよう、詳細スキャンせずに独立した関数にする。
 */
function ai_gm_parse_tag_csv($csv) {
    $out = [];
    if (!is_string($csv) || $csv === '') return $out;
    foreach (explode('^', $csv) as $rec) {
        $parts = explode('|', $rec, 2);
        if (count($parts) === 2 && $parts[0] !== '') {
            $out[$parts[0]] = $parts[1];
        }
    }
    return $out;
}

/**
 * {name => value} を正規化キーにグループ化。
 * 戻り値: [normalized_key => [{actual_name, value}, ...], ...]
 *
 * 用途:
 *   - API 応答に tags_normalized として返す
 *   - 複数の異表記が同じ正規化キーに潰れることをクライアントが検知できる
 */
function ai_gm_group_tags_normalized(array $tags) {
    $out = [];
    foreach ($tags as $name => $value) {
        $k = ai_gm_normalize_tag_name($name);
        if ($k === '') continue;
        if (!isset($out[$k])) $out[$k] = [];
        $out[$k][] = ['actual_name' => $name, 'value' => $value];
    }
    return $out;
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
// GET /rooms/{id}/characters/{char_id}/tags
//
// タグ検索エンドポイント。詳細 A/B/C を直接スキャンし、[name:値] の全出現を
// 配列で返す。
//
// クエリ:
//   name   (任意): 検索するタグ名。省略時は全タグ返却
//   match  (任意): "exact" (既定) | "normalized"
//                 normalized のとき "HP" / "ＨＰ" / "hp" / "ｈｐ" / "ヒットポイント" / "ﾋｯﾄﾎﾟｲﾝﾄ" を同一視
//   scope  (任意): "any" (既定) | "detail_a" | "detail_b" | "detail_c"
//
// レスポンス:
//   { "tags": [{ "actual_name", "normalized", "value", "field" }, ...] }
//
// Bearer read スコープ必須。
// -----------------------------------------------------------------------------

function ai_gm_handle_get_character_tags($room_id, $character_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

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
    // 所有者ディレクトリを走査 (read は所有者チェックなし、どのキャラでも参照可)
    $char_file = null;
    $dirs = scandir($room_dir);
    foreach ($dirs as $d) {
        if ($d === '.' || $d === '..') continue;
        if (!preg_match('/^[a-zA-Z0-9]+$/', $d)) continue;
        $cand = $room_dir . $d . '/' . $character_id . '.xml';
        if (file_exists($cand)) {
            $char_file = $cand;
            break;
        }
    }
    if ($char_file === null) {
        ai_gm_error(404, 'not_found', 'character not found');
    }
    $cxml = simplexml_load_file($char_file);
    if ($cxml === false) {
        ai_gm_error(500, 'internal_error', 'Failed to load character data');
    }

    // クエリパラメータ
    $name   = isset($_GET['name'])  ? (string)$_GET['name']  : '';
    $match  = isset($_GET['match']) ? (string)$_GET['match'] : 'exact';
    $scope  = isset($_GET['scope']) ? (string)$_GET['scope'] : 'any';
    if (!in_array($match, ['exact', 'normalized'], true)) {
        ai_gm_error(400, 'validation_error', 'match must be exact|normalized');
    }
    if (!in_array($scope, ['any', 'detail_a', 'detail_b', 'detail_c'], true)) {
        ai_gm_error(400, 'validation_error', 'scope must be any|detail_a|detail_b|detail_c');
    }

    $target_norm = ($match === 'normalized' && $name !== '') ? ai_gm_normalize_tag_name($name) : null;

    $results = [];
    $fields = ($scope === 'any')
        ? ['detail_a', 'detail_b', 'detail_c']
        : [$scope];

    foreach ($fields as $f) {
        $text = (string)$cxml->{$f};
        if ($text === '') continue;
        if (!preg_match_all('/\[([^\]\r\n:]+):([^\]\r\n]*)\]/u', $text, $matches)) continue;
        foreach ($matches[1] as $i => $actual) {
            $value = $matches[2][$i];
            // フィルタ
            if ($name !== '') {
                if ($match === 'exact') {
                    if ($actual !== $name) continue;
                } else {
                    if (ai_gm_normalize_tag_name($actual) !== $target_norm) continue;
                }
            }
            $results[] = [
                'actual_name' => $actual,
                'normalized'  => ai_gm_normalize_tag_name($actual),
                'value'       => $value,
                'field'       => $f,
            ];
        }
    }

    ai_gm_json_response(200, [
        'tags'  => $results,
        'count' => count($results),
    ]);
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

    // match: "exact" (既定) | "normalized"
    //   normalized のとき HP / ＨＰ / hp / ｈｐ / ヒットポイント / ﾋｯﾄﾎﾟｲﾝﾄ 等を同一視
    $match_mode = isset($body['match']) ? (string)$body['match'] : 'exact';
    if (!in_array($match_mode, ['exact', 'normalized'], true)) {
        ai_gm_error(400, 'validation_error', 'match must be exact|normalized');
    }

    // target: 複数ヒット時の操作対象指定
    //   "single" (既定): 複数ヒットなら 409 tag_ambiguous
    //   "all": 全ヒットに同じ op を適用、レスポンスは results[] 配列
    //   "first": 最初のヒット
    //   "last": 最後のヒット
    //   int N (0-indexed): N 番目のヒット、範囲外は 404
    //   add 操作では target は常に無視される (新規追加、既存ヒット扱わない)
    $target = $body['target'] ?? 'single';
    if (!is_int($target) && !in_array($target, ['single', 'all', 'first', 'last'], true)) {
        ai_gm_error(400, 'validation_error',
            'target must be single|all|first|last or non-negative integer');
    }
    if (is_int($target) && $target < 0) {
        ai_gm_error(400, 'validation_error', 'target int must be >= 0');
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

    // 書込は元表記を常に維持 (rename 系は将来 GET + 明示的な remove+add の 2 ステップで)
    $rename_to = null;

    // キャラを開く
    [$owner_pid, $char_file, $char_dir, $lock, $cxml] = ai_gm_open_character_for_write($room_id, $character_id);

    // actor 解決 (pl_proxy は他人キャラ不可)
    $actor_info = ai_gm_resolve_actor($auth, null);
    if ($actor_info['actor_mode'] === 'pl_proxy' && $owner_pid !== $actor_info['principal_id']) {
        $lock->unflock($char_dir);
        ai_gm_error(403, 'forbidden_owner', 'pl_proxy can only modify own characters');
    }

    try {
        // 既存出現をスキャン (scope 指定ありなら絞る、match=normalized なら正規化マッチ)
        $occurrences = ai_gm_scan_tag_occurrences($cxml, $tag_name, $match_mode);
        if ($scope !== 'any') {
            $occurrences = array_values(array_filter($occurrences, function ($o) use ($scope) {
                return $o['field'] === $scope;
            }));
        }
        $existing_count = count($occurrences);

        // op=add は既存を見ない (後段で target 問わず新規追加)
        // それ以外は target に応じて対象を絞り込む
        $targets = [];  // 実際に操作対象とする occurrences
        if ($op !== 'add') {
            if ($existing_count === 0) {
                // この時点では target 不問、各 op ハンドラで 404 等の分岐を行う
                $targets = [];
            } elseif (is_int($target)) {
                if ($target >= $existing_count) {
                    $lock->unflock($char_dir);
                    ai_gm_error(404, 'tag_target_out_of_range',
                        "target=$target but only $existing_count occurrences",
                        ['count' => $existing_count]
                    );
                }
                $targets = [$occurrences[$target]];
            } elseif ($target === 'first') {
                $targets = [$occurrences[0]];
            } elseif ($target === 'last') {
                $targets = [$occurrences[$existing_count - 1]];
            } elseif ($target === 'all') {
                $targets = $occurrences;
            } else {
                // single (既定)
                if ($existing_count > 1) {
                    $lock->unflock($char_dir);
                    ai_gm_error(409, 'tag_ambiguous',
                        "tag '$tag_name' has $existing_count occurrences; specify target=all|first|last|N or narrow with scope",
                        ['count' => $existing_count, 'occurrences' => $occurrences]
                    );
                }
                $targets = $occurrences;  // 1 件
            }
        }

        // 各 op の処理結果を records[] に蓄積 (target=all のとき複数件)
        $records = [];

        if ($op === 'add') {
            // 新規追加 (target 無視、1 件のみ)
            if ($existing_count > 0 && $target === 'single') {
                // 既存ヒットあり、target 未指定ならば従来通り 409
                $lock->unflock($char_dir);
                ai_gm_error(409, 'tag_already_exists',
                    "tag '$tag_name' already exists; use set_value to update, or specify target to force add",
                    ['tag_name' => $tag_name]
                );
            }
            $target_field = $scope !== 'any' ? $scope : 'detail_a';
            $v_after = (string)$body['value'];
            $new_literal = '[' . $tag_name . ':' . $v_after . ']';
            $text = (string)$cxml->{$target_field};
            if ($text !== '' && !preg_match('/[\r\n]$/u', $text)) {
                $text .= "\n";
            }
            $text .= $new_literal;
            $cxml->{$target_field} = $text;
            $records[] = [
                'value_before'       => null,
                'value_after'        => $v_after,
                'actual_name_before' => null,
                'actual_name_after'  => $tag_name,
                'normalized'         => ai_gm_normalize_tag_name($tag_name),
                'field'              => $target_field,
            ];
        } elseif ($op === 'remove' && $existing_count === 0) {
            // 冪等: 無ければ成功、何もせず
            $lock->unflock($char_dir);
            http_response_code(200);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode([
                'removed_count' => 0,
                'tag_name'      => $tag_name,
                'results'       => [],
                'seq'           => null,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        } else {
            // set_value / delta / remove
            if ($existing_count === 0) {
                $lock->unflock($char_dir);
                ai_gm_error(404, 'tag_not_found',
                    "tag '$tag_name' not found" . ($op === 'set_value' ? '; use op=add to create it' : ''),
                    ['tag_name' => $tag_name, 'match' => $match_mode]
                );
            }

            // 複数処理時の offset ズレを避けるため、targets を byte_offset 降順にソート
            //   (後ろから書き換えれば前方の offset は不変)
            //   ただし同一 field 内のみ影響するため、field 別に処理してソート
            $by_field = [];
            foreach ($targets as $occ) {
                $by_field[$occ['field']][] = $occ;
            }
            foreach ($by_field as $field => $list) {
                usort($list, function ($a, $b) { return $b['byte_offset'] - $a['byte_offset']; });
                $text = (string)$cxml->{$field};
                foreach ($list as $occ) {
                    $actual = $occ['actual_name'];
                    $v_before = $occ['value_raw'];

                    if ($op === 'set_value') {
                        $v_after = (string)$body['value'];
                    } elseif ($op === 'delta') {
                        if (!is_numeric($v_before)) {
                            $lock->unflock($char_dir);
                            ai_gm_error(422, 'tag_not_numeric',
                                "tag '$tag_name' current value is not numeric: '$v_before' (field=$field)",
                                ['value_raw' => $v_before, 'field' => $field]
                            );
                        }
                        $new_num = (float)$v_before + (float)$body['delta'];
                        $v_after = (abs($new_num - round($new_num)) < 1e-9) ? (string)(int)round($new_num) : (string)$new_num;
                    } elseif ($op === 'remove') {
                        $v_after = null;
                    }

                    $old_literal_len = strlen('[' . $actual . ':' . $v_before . ']');
                    if ($op === 'remove') {
                        $text = substr($text, 0, $occ['byte_offset']) . substr($text, $occ['byte_offset'] + $old_literal_len);
                        $name_after = null;
                    } else {
                        $new_literal = '[' . $actual . ':' . $v_after . ']';
                        $text = substr($text, 0, $occ['byte_offset']) . $new_literal . substr($text, $occ['byte_offset'] + $old_literal_len);
                        $name_after = $actual;
                    }

                    $records[] = [
                        'value_before'       => $v_before,
                        'value_after'        => $v_after,
                        'actual_name_before' => $actual,
                        'actual_name_after'  => $name_after,
                        'normalized'         => ai_gm_normalize_tag_name($actual),
                        'field'              => $field,
                    ];
                }
                $cxml->{$field} = $text;
            }
        }

        // <tag> CSV 再計算 (本体パーサ代替)
        ai_gm_recompute_tag_csv($cxml);

        // 保存
        $ok = $cxml->asXML($char_file);
        $lock->unflock($char_dir);
        if ($ok === false) {
            ai_gm_error(500, 'internal_error', 'Failed to save character data');
        }

        // events.sqlite に character_tag_changed (records を payload に集約)
        $event_seq = ai_gm_hook_event($room_id, 'character_tag_changed', $actor_info['actor'], [
            'character_id' => $character_id,
            'tag_name'     => $tag_name,
            'match'        => $match_mode,
            'target'       => $target,
            'op'           => $op,
            'records'      => $records,
            'reason'       => $reason,
            'actor_mode'   => $actor_info['actor_mode'],
        ]);

        // レスポンスフォーマット
        // - results: 変更された項目の配列 (0..N 件) ← GET /tags の tags[] と対応
        // - affected_count: 変更件数
        // - removed_count: op=remove 時の削除件数 (op=remove 以外は null)
        // - 1 件のみ変更時は従来互換で value_before/after 等のフラットキーも入れる
        $response = [
            'op'             => $op,
            'tag_name'       => $tag_name,
            'match'          => $match_mode,
            'target'         => $target,
            'results'        => $records,
            'affected_count' => count($records),
            'removed_count'  => ($op === 'remove') ? count($records) : null,
            'seq'            => $event_seq,
        ];
        if (count($records) === 1) {
            $response['value_before']       = $records[0]['value_before'];
            $response['value_after']        = $records[0]['value_after'];
            $response['actual_name_before'] = $records[0]['actual_name_before'];
            $response['actual_name_after']  = $records[0]['actual_name_after'];
            $response['normalized']         = $records[0]['normalized'];
            $response['field']              = $records[0]['field'];
        }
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
// POST /rooms/{id}/characters/{char_id}/image
//
// キャラクターの顔画像 (char_image) を base64 でアップロードする。
// 既存 exe/uploadcharimage.php の face リクエストに相当。
//
// body:
//   image_base64: string (必須、data URL でも生 base64 でも可)
//   mime: string (任意、'image/png' 等、省略時は data URL から推定 or 'image/png')
//
// 画像を保存して <char_image> を更新。
// -----------------------------------------------------------------------------

function ai_gm_decode_image_base64($body, $max_bytes) {
    if (!isset($body['image_base64']) || !is_string($body['image_base64'])) {
        ai_gm_error(400, 'validation_error', 'image_base64 is required (string)');
    }
    $b64 = $body['image_base64'];
    $mime = isset($body['mime']) ? (string)$body['mime'] : null;

    // data URL なら mime を取り出す
    if (preg_match('#^data:([^;]+);base64,(.+)$#s', $b64, $m)) {
        $mime = $m[1];
        $b64 = $m[2];
    }
    $b64 = preg_replace('/\s+/', '', $b64);
    if (!preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $b64)) {
        ai_gm_error(400, 'validation_error', 'image_base64 is not valid base64');
    }
    $raw = base64_decode($b64, true);
    if ($raw === false || $raw === '') {
        ai_gm_error(400, 'validation_error', 'image_base64 decode failed');
    }
    if (strlen($raw) > $max_bytes) {
        ai_gm_error(413, 'payload_too_large',
            "image too large (max $max_bytes bytes, got " . strlen($raw) . ')');
    }

    // 画像形式判定 (マジックバイト)
    //   PNG: 89 50 4E 47 / JPEG: FF D8 FF / GIF: 47 49 46 38 / WebP: 52 49 46 46 ... 57 45 42 50
    $detected_mime = null;
    if (substr($raw, 0, 8) === "\x89PNG\r\n\x1a\n")       $detected_mime = 'image/png';
    elseif (substr($raw, 0, 3) === "\xFF\xD8\xFF")         $detected_mime = 'image/jpeg';
    elseif (substr($raw, 0, 4) === "GIF8")                 $detected_mime = 'image/gif';
    elseif (substr($raw, 0, 4) === "RIFF" && substr($raw, 8, 4) === "WEBP") $detected_mime = 'image/webp';
    else {
        ai_gm_error(400, 'validation_error',
            'image format not recognized (supported: PNG/JPEG/GIF/WebP)');
    }
    if ($mime !== null && $mime !== $detected_mime) {
        // 宣言 mime と実体不一致 → 実体を信じる (情報付きで警告)
        $mime = $detected_mime;
    } elseif ($mime === null) {
        $mime = $detected_mime;
    }

    // 拡張子
    $ext_map = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    $ext = $ext_map[$mime];

    return ['raw' => $raw, 'mime' => $mime, 'ext' => $ext, 'size' => strlen($raw)];
}

function ai_gm_handle_post_character_image($room_id, $character_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/characters/' . $character_id . '/image');
    $idem_key = ai_gm_check_idempotency($room_id, 'POST', '/rooms/' . $room_id . '/characters/' . $character_id . '/image');

    if (!preg_match('/^[a-zA-Z0-9]+$/', $character_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid character_id');
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }
    $max_bytes = defined('UPLOAD_BI_LIMIT_SIZE') ? UPLOAD_BI_LIMIT_SIZE : 1048576;
    $img = ai_gm_decode_image_base64($body, $max_bytes);

    // キャラ特定 + 所有者チェック + キャラ XML 更新
    [$owner_pid, $char_file, $char_dir, $lock, $cxml] = ai_gm_open_character_for_write($room_id, $character_id);
    $actor_info = ai_gm_resolve_actor($auth, null);
    if ($actor_info['actor_mode'] === 'pl_proxy' && $owner_pid !== $actor_info['principal_id']) {
        $lock->unflock($char_dir);
        ai_gm_error(403, 'forbidden_owner', 'pl_proxy can only modify own characters');
    }

    try {
        // ファイル名: char_<char_id>_<timestamp>.<ext> (既存 createFileName とは別命名、
        //   Platform API 独自でシンプルに。room_dir 直下に保存)
        //   注: 既存 createFileName() は本体の命名規則があるが、ここでは衝突避けで独自
        $room_dir_abs = DIR_ROOT . 'r/n/' . basename($room_id) . '/';
        if (!is_dir($room_dir_abs)) {
            $lock->unflock($char_dir);
            ai_gm_error(404, 'not_found', 'Room directory not found');
        }
        $filename = 'char_img_' . $character_id . '_' . time() . '_' . bin2hex(random_bytes(4)) . '.' . $img['ext'];
        $filepath = $room_dir_abs . $filename;

        if (file_put_contents($filepath, $img['raw']) === false) {
            $lock->unflock($char_dir);
            ai_gm_error(500, 'internal_error', 'Failed to write image file');
        }

        // 旧画像の削除 (ゴミ残りを抑える、Best Effort)
        $old_image = (string)$cxml->char_image;
        if ($old_image !== '' && $old_image !== $filename) {
            // 古い画像が同じ room_dir にあれば削除 (他ルームの画像や外部 URL はスキップ)
            $old_path = $room_dir_abs . basename($old_image);
            if (file_exists($old_path) && strpos($old_image, '/') === false && strpos($old_image, 'http') !== 0) {
                @unlink($old_path);
            }
        }

        // キャラ XML <char_image> 更新
        $cxml->char_image = $filename;
        $ok = $cxml->asXML($char_file);
        $lock->unflock($char_dir);
        if ($ok === false) {
            @unlink($filepath);
            ai_gm_error(500, 'internal_error', 'Failed to save character data');
        }

        // events.sqlite に character_image_uploaded
        $event_seq = ai_gm_hook_event($room_id, 'character_image_uploaded', $actor_info['actor'], [
            'character_id' => $character_id,
            'image_file'   => $filename,
            'mime'         => $img['mime'],
            'size'         => $img['size'],
            'before_image' => $old_image,
            'actor_mode'   => $actor_info['actor_mode'],
        ]);

        $response = [
            'character_id' => $character_id,
            'image_file'   => $filename,
            'image_url'    => 'r/n/' . basename($room_id) . '/' . $filename,  // ルーム相対 URL (クライアントは domain + / を付ける)
            'mime'         => $img['mime'],
            'size'         => $img['size'],
            'before_image' => $old_image,
            'seq'          => $event_seq,
        ];
        $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

        ai_gm_store_idempotency($idem_key, 'POST',
            '/rooms/' . $room_id . '/characters/' . $character_id . '/image',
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
// POST /rooms/{id}/characters/{char_id}/stand
//
// 立ち絵スロット (stand0 / stand1 / stand2 = 左 / 中 / 右) を切替・クリアする。
// 既存 exe/putcomment.php の 358-402 行と同じ data.xml 操作を、発言を伴わずに
// 行える AI GM 用エンドポイント。
//
// body:
//   stand_pos: 0 | 1 | 2 (必須、スロット位置)
//   clear: true    → スロットをクリア (enm='' / etm=now()、画像なし)
//                    または
//   stand_img: int → キャラ XML <stand_image> CSV の N 番目を選択
//   say_man: string (任意) → 立ち絵に表示する名前 (省略時はキャラ名)
// -----------------------------------------------------------------------------

function ai_gm_handle_post_character_stand($room_id, $character_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/characters/' . $character_id . '/stand');
    $idem_key = ai_gm_check_idempotency($room_id, 'POST', '/rooms/' . $room_id . '/characters/' . $character_id . '/stand');

    if (!preg_match('/^[a-zA-Z0-9]+$/', $character_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid character_id');
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    // stand_pos: 0 | 1 | 2 (data.xml は stand0/stand1/stand2 の 3 スロット固定)
    if (!isset($body['stand_pos']) || !is_int($body['stand_pos'])) {
        ai_gm_error(400, 'validation_error', 'stand_pos (int 0-2) is required');
    }
    $stand_pos = (int)$body['stand_pos'];
    if ($stand_pos < 0 || $stand_pos > 2) {
        ai_gm_error(400, 'validation_error', 'stand_pos must be 0, 1, or 2');
    }
    $stand_tag_name = 'stand' . $stand_pos;

    $clear = isset($body['clear']) ? (bool)$body['clear'] : false;
    $stand_img = null;
    if (!$clear) {
        if (!isset($body['stand_img']) || !is_int($body['stand_img'])) {
            ai_gm_error(400, 'validation_error', 'stand_img (int) is required when clear=false');
        }
        $stand_img = (int)$body['stand_img'];
        if ($stand_img < 0) {
            ai_gm_error(400, 'validation_error', 'stand_img must be >= 0');
        }
    }

    // ルーム + キャラ XML を順にロック・読取
    //   注意: キャラ XML は <stand_image> 参照 (本体由来 CSV) のみ、書換はしない。
    //         ルーム data.xml の head->standX を書換するために room_dir のロックが必要。
    ai_gm_ensure_room_helpers();
    $safe_room_id = basename($room_id);
    if ($safe_room_id !== $room_id || !preg_match('/^[a-zA-Z0-9_-]+$/', $safe_room_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid room_id');
    }
    $room_dir  = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }

    // キャラ XML を所有者ディレクトリから探す (stand_image CSV 取得のため)
    $owner_pid = null;
    $char_file = null;
    foreach (scandir($room_dir) as $d) {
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

    // actor 解決 (pl_proxy で他人キャラ不可)
    $actor_info = ai_gm_resolve_actor($auth, null);
    if ($actor_info['actor_mode'] === 'pl_proxy' && $owner_pid !== $actor_info['principal_id']) {
        ai_gm_error(403, 'forbidden_owner', 'pl_proxy can only modify own characters');
    }

    // キャラ XML から stand_image CSV / キャラ名を取得
    $cxml = simplexml_load_file($char_file);
    if ($cxml === false) {
        ai_gm_error(500, 'internal_error', 'Failed to load character data');
    }
    $char_name = (string)$cxml->char_name;
    $stand_image_csv = isset($cxml->stand_image) ? (string)$cxml->stand_image : '';

    // 表示名 (say_man): 省略時はキャラ名、それもなければ 'GM'
    $say_man = isset($body['say_man']) && $body['say_man'] !== ''
        ? (string)$body['say_man']
        : ($char_name !== '' ? $char_name : 'GM');
    if (mb_strlen($say_man) > 40) {
        ai_gm_error(400, 'validation_error', 'say_man too long (max 40 chars)');
    }

    // clear でない場合、stand_image CSV から stand_img 番目を取得
    $image_src = null;   // ルーム内配置する画像のファイル名 (or 本体コピー対象のファイル名)
    $width = null;
    $height = null;
    if (!$clear) {
        if ($stand_image_csv === '') {
            ai_gm_error(404, 'stand_list_empty',
                "character has no stand_image entries",
                ['character_id' => $character_id]
            );
        }
        $records = explode('^', $stand_image_csv);
        if (!isset($records[$stand_img])) {
            ai_gm_error(404, 'stand_img_out_of_range',
                "stand_img=$stand_img out of range",
                ['count' => count($records)]
            );
        }
        $columns = explode('|', $records[$stand_img]);
        // 既存 putcomment.php と同じ: [0]=状態名, [1]=画像ファイル名, [2]=w, [3]=h
        if (count($columns) < 4 || empty($columns[1]) || (int)$columns[2] <= 0 || (int)$columns[3] <= 0) {
            ai_gm_error(422, 'stand_record_invalid',
                "stand_image CSV record $stand_img is malformed",
                ['record' => $records[$stand_img]]
            );
        }
        $image_src = $columns[1];
        $width = (int)$columns[2];
        $height = (int)$columns[3];
    }

    // ルーム data.xml をロック + 操作
    $lock = new classFileLock($room_dir, $safe_room_id . '_lockfile', 5);
    if (!$lock->flock($room_dir)) {
        ai_gm_error(503, 'lock_timeout', 'Failed to acquire room lock');
    }

    try {
        $xml = autoloadXmlFile($room_file, $mirror);
        if ($xml === false) {
            $lock->unflock($room_dir);
            ai_gm_error(500, 'internal_error', 'Failed to load room data');
        }

        $now = time();
        $before_enm = isset($xml->head->{$stand_tag_name}) ? (string)$xml->head->{$stand_tag_name}->enm : null;
        $before_img = isset($xml->head->{$stand_tag_name}) ? (string)$xml->head->{$stand_tag_name}->eimg : null;

        if ($clear) {
            // スロットをクリア (既存 UI の非表示判定: enm='' → opacity 0 or 非表示)
            if (isset($xml->head->{$stand_tag_name})) {
                $xml->head->{$stand_tag_name}->eimg = '';
                $xml->head->{$stand_tag_name}->ew   = '0';
                $xml->head->{$stand_tag_name}->eh   = '0';
                $xml->head->{$stand_tag_name}->enm  = '';
                $xml->head->{$stand_tag_name}->etm  = (string)$now;
            } else {
                $BStand = $xml->head->addChild($stand_tag_name);
                $BStand->addChild('eimg', '');
                $BStand->addChild('ew',   '0');
                $BStand->addChild('eh',   '0');
                $BStand->addChild('enm',  '');
                $BStand->addChild('etm',  (string)$now);
            }
            $new_eimg = '';
        } else {
            // 画像を principal 単位でコピー (既存 putcomment.php 互換の命名)
            //   AI GM (write) → principal = ai_gm_<token_id>
            //   pl_proxy → principal = 本人の participant_id
            $principal = $actor_info['principal_id'];
            $base_image_path = $room_dir . $image_src;
            $copy_image_name = 'char_' . $principal . '_' . basename($base_image_path);
            if (!file_exists($room_dir . $copy_image_name)) {
                if (!file_exists($base_image_path)) {
                    $lock->unflock($room_dir);
                    ai_gm_error(404, 'stand_image_file_missing',
                        "stand image source file not found in room_dir",
                        ['src' => $image_src]
                    );
                }
                if (!@copy($base_image_path, $room_dir . $copy_image_name)) {
                    $lock->unflock($room_dir);
                    ai_gm_error(500, 'internal_error', 'Failed to copy stand image');
                }
            }

            if (isset($xml->head->{$stand_tag_name})) {
                $xml->head->{$stand_tag_name}->eimg = $copy_image_name;
                $xml->head->{$stand_tag_name}->ew   = (string)$width;
                $xml->head->{$stand_tag_name}->eh   = (string)$height;
                $xml->head->{$stand_tag_name}->enm  = $say_man;
                $xml->head->{$stand_tag_name}->etm  = (string)$now;
            } else {
                $BStand = $xml->head->addChild($stand_tag_name);
                $BStand->addChild('eimg', $copy_image_name);
                $BStand->addChild('ew',   (string)$width);
                $BStand->addChild('eh',   (string)$height);
                $BStand->addChild('enm',  htmlentities($say_man, ENT_XML1));
                $BStand->addChild('etm',  (string)$now);
            }
            $new_eimg = $copy_image_name;
        }

        // 保存 (saveRoomXmlFile は秘匿分離を扱うので AI GM 有効ルームでも安全)
        $saved = saveRoomXmlFile($xml, $room_file, $actor_info['principal_id'], $actor_info['author_display_name'], 0);
        $lock->unflock($room_dir);
        if (!$saved) {
            ai_gm_error(500, 'internal_error', 'Failed to save room data');
        }

        // events.sqlite に stand_changed
        $event_seq = ai_gm_hook_event($room_id, 'stand_changed', $actor_info['actor'], [
            'character_id' => $character_id,
            'stand_pos'    => $stand_pos,
            'clear'        => $clear,
            'stand_img'    => $stand_img,
            'say_man'      => $clear ? null : $say_man,
            'image_file'   => $new_eimg,
            'width'        => $width,
            'height'       => $height,
            'before_enm'   => $before_enm,
            'before_img'   => $before_img,
            'actor_mode'   => $actor_info['actor_mode'],
        ]);

        $response = [
            'stand_pos'    => $stand_pos,
            'clear'        => $clear,
            'stand_img'    => $stand_img,
            'image_file'   => $new_eimg,
            'say_man'      => $clear ? null : $say_man,
            'width'        => $width,
            'height'       => $height,
            'etm'          => $now,
            'seq'          => $event_seq,
        ];
        $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

        ai_gm_store_idempotency($idem_key, 'POST',
            '/rooms/' . $room_id . '/characters/' . $character_id . '/stand',
            $room_id, $response_json);

        http_response_code(200);
        header('Content-Type: application/json; charset=UTF-8');
        echo $response_json;
        exit;
    } catch (Exception $e) {
        if (method_exists($lock, 'unflock')) {
            $lock->unflock($room_dir);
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

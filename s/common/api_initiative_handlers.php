<?php
/*========================================================================
Phase 3.7: イニシアチブ (戦闘順表 + 現手番ポインタ) Bearer API

データ SoT: キャラ XML 個別 (initiative_value) + data.xml <head>
  (initiative_round / initiative_current)
UI 経路: PL は exe/set_initiative.php (Cookie) 経由。本 API は AI GM / GM 用。

エンドポイント:
  GET  /rooms/{id}/initiative              現状取得
  POST /rooms/{id}/initiative/next-turn    次手番 (DodontoF と同ロジック)
  POST /rooms/{id}/initiative/reset        round=1, current=max
  POST /rooms/{id}/initiative/clear-all    全キャラ値クリア + round=0
  POST /rooms/{id}/initiative/active       手番を任意値にジャンプ (GM 介入)
  POST /rooms/{id}/initiative/set          GM が NPC の値を設定

イベント: initiative_round_changed / character_initiative_changed
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// ルーム XML 操作に必要な関数群 (autoloadXmlFile/couting/classFileLock/debug_trace_enter 等) は
// 各ハンドラ先頭で ai_gm_ensure_room_helpers() を呼んで遅延ロードする。
// トップレベル require はせず、既存のロード順競合 (api_host_auth の couting 未定義問題) を避ける。

// -----------------------------------------------------------------------------
// 共通: data.xml から initiative の全体像を取得
// 返却: ['round'=>int, 'current'=>float, 'max'=>float|null, 'order'=>[{char_id,name,owner,value,is_current},...]]
// -----------------------------------------------------------------------------

function ai_gm_initiative_fetch($room_id) {
    $room_dir  = DIR_ROOT . 'r/n/' . $room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $room_mirror = $room_dir . 'data-mirror.xml';
    $xml = autoloadXmlFile($room_file, $room_mirror);
    if ($xml === false) {
        throw new Exception('data.xml load failed');
    }
    $round   = isset($xml->head->initiative_round) ? (int)$xml->head->initiative_round : 0;
    $current = isset($xml->head->initiative_current) ? (float)$xml->head->initiative_current : 0;

    $order = [];
    if (isset($xml->body->character)) {
        $n = couting($xml->body->character);
        for ($i = 0; $i < $n; $i++) {
            $c = $xml->body->character[$i];
            $raw = isset($c->initiative_value) ? (string)$c->initiative_value : '';
            $value = ($raw === '' || !is_numeric($raw)) ? null : (float)$raw;
            $order[] = [
                'char_id'          => (string)$c->char_id,
                'name'             => (string)$c->char_name,
                'owner'            => (string)$c->char_owner,
                'initiative_value' => $value,
            ];
        }
    }
    // 値付き降順, 空は末尾
    usort($order, function ($a, $b) {
        if ($a['initiative_value'] === null && $b['initiative_value'] === null) return 0;
        if ($a['initiative_value'] === null) return 1;
        if ($b['initiative_value'] === null) return -1;
        if ($a['initiative_value'] == $b['initiative_value']) return 0;
        return ($a['initiative_value'] > $b['initiative_value']) ? -1 : 1;
    });
    $max = null;
    foreach ($order as $e) {
        if ($e['initiative_value'] !== null) { $max = $e['initiative_value']; break; }
    }
    $has_participant = $round > 0;
    foreach ($order as &$e) {
        $e['is_current'] = $has_participant && $e['initiative_value'] !== null
            && (float)$e['initiative_value'] === (float)$current;
    }
    unset($e);
    return [
        'round'   => $round,
        'current' => $has_participant ? (float)$current : null,
        'max'     => $max,
        'order'   => $order,
    ];
}

// -----------------------------------------------------------------------------
// data.xml <head> の initiative_round / initiative_current を書き戻す
// -----------------------------------------------------------------------------

function ai_gm_initiative_set_head($room_id, $round, $current) {
    $room_dir  = DIR_ROOT . 'r/n/' . $room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $room_mirror = $room_dir . 'data-mirror.xml';
    $exfilelock = new classFileLock($room_dir, $room_id . '_lockfile', 5);
    if (!$exfilelock->flock($room_dir)) {
        ai_gm_error(503, 'lock_busy', 'room busy');
    }
    try {
        $xml = autoloadXmlFile($room_file, $room_mirror);
        if ($xml === false) {
            throw new Exception('data.xml load failed');
        }
        $round_str = (string)(int)$round;
        $cur_str = is_null($current) ? '0' : (string)$current;
        if (isset($xml->head->initiative_round)) {
            $xml->head->initiative_round = $round_str;
        } else {
            $xml->head->addChild('initiative_round', $round_str);
        }
        if (isset($xml->head->initiative_current)) {
            $xml->head->initiative_current = $cur_str;
        } else {
            $xml->head->addChild('initiative_current', $cur_str);
        }
        if (!saveRoomXmlFile($xml, $room_file, 'system', 'system', 0)) {
            throw new Exception('saveRoomXmlFile failed');
        }
    } catch (Throwable $e) {
        $exfilelock->unflock($room_dir);
        throw $e;
    }
    $exfilelock->unflock($room_dir);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/initiative
// -----------------------------------------------------------------------------

function ai_gm_handle_get_initiative($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');
    ai_gm_ensure_room_helpers();
    try {
        $state = ai_gm_initiative_fetch($room_id);
    } catch (Throwable $e) {
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    ai_gm_json_response(200, $state);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/initiative/next-turn
//   DodontoF RoundTimer.next と同じロジック:
//   現 current より小さい最大値へ、見つからなければ最大値に戻り round+1
// -----------------------------------------------------------------------------

function ai_gm_handle_post_initiative_next_turn($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/initiative/next-turn');
    $actor_info = ai_gm_resolve_actor($auth, null);
    ai_gm_ensure_room_helpers();
    try {
        $state = ai_gm_initiative_fetch($room_id);
    } catch (Throwable $e) {
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    // 値付きキャラの値を重複排除 + 降順
    $values = [];
    foreach ($state['order'] as $e) {
        if ($e['initiative_value'] !== null) {
            $v = (float)$e['initiative_value'];
            if (!in_array($v, $values, true)) $values[] = $v;
        }
    }
    if (count($values) === 0) {
        ai_gm_error(422, 'no_participants',
            'no character has initiative_value; set at least one before next-turn');
    }
    rsort($values);
    $max = $values[0];

    if ($state['round'] === 0) {
        // 戦闘開始: round=1, current=max
        $new_round = 1;
        $new_current = $max;
    } else {
        // 現 current より小さい最大値を探す
        $cur = $state['current'];
        $next = null;
        foreach ($values as $v) {
            if ($v < $cur) { $next = $v; break; }
        }
        if ($next === null) {
            // ラウンド送り
            $new_round = $state['round'] + 1;
            $new_current = $max;
        } else {
            $new_round = $state['round'];
            $new_current = $next;
        }
    }
    try {
        ai_gm_initiative_set_head($room_id, $new_round, $new_current);
    } catch (Throwable $e) {
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    $event_seq = ai_gm_hook_event($room_id, 'initiative_round_changed', $actor_info['actor'], [
        'round'        => $new_round,
        'current'      => $new_current,
        'prev_round'   => $state['round'],
        'prev_current' => $state['current'],
        'reason'       => 'next-turn',
        'actor_mode'   => $actor_info['actor_mode'],
    ]);
    ai_gm_json_response(200, [
        'round'   => $new_round,
        'current' => $new_current,
        'seq'     => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/initiative/reset
//   round=1, current=max に戻す。値は保持。
// -----------------------------------------------------------------------------

function ai_gm_handle_post_initiative_reset($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/initiative/reset');
    $actor_info = ai_gm_resolve_actor($auth, null);
    ai_gm_ensure_room_helpers();
    try {
        $state = ai_gm_initiative_fetch($room_id);
    } catch (Throwable $e) {
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    if ($state['max'] === null) {
        ai_gm_error(422, 'no_participants', 'no character has initiative_value');
    }
    try {
        ai_gm_initiative_set_head($room_id, 1, $state['max']);
    } catch (Throwable $e) {
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    $event_seq = ai_gm_hook_event($room_id, 'initiative_round_changed', $actor_info['actor'], [
        'round'      => 1,
        'current'    => $state['max'],
        'reason'     => 'reset',
        'actor_mode' => $actor_info['actor_mode'],
    ]);
    ai_gm_json_response(200, [
        'round'   => 1,
        'current' => $state['max'],
        'seq'     => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/initiative/clear-all
//   全キャラの initiative_value を空に + round=0, current=0
//   body (optional): { "keep_values": true } の場合は値を残して round のみ 0 に
// -----------------------------------------------------------------------------

function ai_gm_handle_post_initiative_clear_all($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/initiative/clear-all');
    $actor_info = ai_gm_resolve_actor($auth, null);
    ai_gm_ensure_room_helpers();
    $raw = file_get_contents('php://input');
    $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
    if (!is_array($body)) $body = [];
    $keep_values = !empty($body['keep_values']);

    $room_dir  = DIR_ROOT . 'r/n/' . $room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $room_mirror = $room_dir . 'data-mirror.xml';
    $exfilelock = new classFileLock($room_dir, $room_id . '_lockfile', 5);
    if (!$exfilelock->flock($room_dir)) {
        ai_gm_error(503, 'lock_busy', 'room busy');
    }
    try {
        $xml = autoloadXmlFile($room_file, $room_mirror);
        if ($xml === false) throw new Exception('data.xml load failed');
        if (!$keep_values && isset($xml->body->character)) {
            $n = couting($xml->body->character);
            for ($i = 0; $i < $n; $i++) {
                if (isset($xml->body->character[$i]->initiative_value)) {
                    $xml->body->character[$i]->initiative_value = '';
                } else {
                    $xml->body->character[$i]->addChild('initiative_value', '');
                }
            }
        }
        if (isset($xml->head->initiative_round)) $xml->head->initiative_round = '0';
        else $xml->head->addChild('initiative_round', '0');
        if (isset($xml->head->initiative_current)) $xml->head->initiative_current = '0';
        else $xml->head->addChild('initiative_current', '0');

        if (!saveRoomXmlFile($xml, $room_file, 'system', 'system', 0)) {
            throw new Exception('saveRoomXmlFile failed');
        }
    } catch (Throwable $e) {
        $exfilelock->unflock($room_dir);
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    $exfilelock->unflock($room_dir);

    $event_seq = ai_gm_hook_event($room_id, 'initiative_round_changed', $actor_info['actor'], [
        'round'       => 0,
        'current'     => 0,
        'reason'      => 'clear-all',
        'keep_values' => $keep_values,
        'actor_mode'  => $actor_info['actor_mode'],
    ]);
    ai_gm_json_response(200, [
        'round'       => 0,
        'current'     => 0,
        'keep_values' => $keep_values,
        'seq'         => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/initiative/active
//   body: { "value": N }  または  { "character_id": "..." }
//   手番を任意値にジャンプ (GM 介入)
// -----------------------------------------------------------------------------

function ai_gm_handle_post_initiative_active($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/initiative/active');
    $actor_info = ai_gm_resolve_actor($auth, null);
    ai_gm_ensure_room_helpers();
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'JSON body required');
    }
    $value = null;
    if (array_key_exists('value', $body) && $body['value'] !== null) {
        if (!is_numeric($body['value'])) {
            ai_gm_error(400, 'validation_error', 'value must be numeric');
        }
        $value = (float)$body['value'];
    } elseif (!empty($body['character_id'])) {
        try {
            $state = ai_gm_initiative_fetch($room_id);
        } catch (Throwable $e) {
            ai_gm_error(500, 'internal_error', $e->getMessage());
        }
        $cid = (string)$body['character_id'];
        foreach ($state['order'] as $e) {
            if ($e['char_id'] === $cid) {
                if ($e['initiative_value'] === null) {
                    ai_gm_error(422, 'no_initiative_value',
                        'character does not have initiative_value',
                        ['character_id' => $cid]);
                }
                $value = (float)$e['initiative_value'];
                break;
            }
        }
        if ($value === null) {
            ai_gm_error(404, 'character_not_found', 'character not found in room',
                ['character_id' => $cid]);
        }
    } else {
        ai_gm_error(400, 'validation_error', 'value or character_id required');
    }
    // round が 0 のときは round=1 にする (戦闘開始扱い)
    try {
        $state = ai_gm_initiative_fetch($room_id);
    } catch (Throwable $e) {
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    $new_round = $state['round'] > 0 ? $state['round'] : 1;
    try {
        ai_gm_initiative_set_head($room_id, $new_round, $value);
    } catch (Throwable $e) {
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    $event_seq = ai_gm_hook_event($room_id, 'initiative_round_changed', $actor_info['actor'], [
        'round'      => $new_round,
        'current'    => $value,
        'reason'     => 'active-jump',
        'actor_mode' => $actor_info['actor_mode'],
    ]);
    ai_gm_json_response(200, [
        'round'   => $new_round,
        'current' => $value,
        'seq'     => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/initiative/set
//   body: { "character_id": "...", "value": N | null }
//   GM が NPC の initiative_value を設定 (所有権チェックなし)
// -----------------------------------------------------------------------------

function ai_gm_handle_post_initiative_set($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/initiative/set');
    $actor_info = ai_gm_resolve_actor($auth, null);
    ai_gm_ensure_room_helpers();
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'JSON body required');
    }
    $char_id = isset($body['character_id']) ? (string)$body['character_id'] : '';
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $char_id)) {
        ai_gm_error(400, 'validation_error', 'invalid character_id');
    }
    $value_str = '';
    if (array_key_exists('value', $body) && $body['value'] !== null && $body['value'] !== '') {
        if (!is_numeric($body['value'])) {
            ai_gm_error(400, 'validation_error', 'value must be numeric or null');
        }
        $n = (float)$body['value'];
        if ($n < -9999 || $n > 9999) {
            ai_gm_error(400, 'validation_error', 'value out of range (-9999..9999)');
        }
        if (abs($n - floor($n)) < 1e-9) {
            $value_str = (string)(int)$n;
        } else {
            $value_str = rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
        }
    }

    $room_dir  = DIR_ROOT . 'r/n/' . $room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $room_mirror = $room_dir . 'data-mirror.xml';
    $exfilelock = new classFileLock($room_dir, $room_id . '_lockfile', 5);
    if (!$exfilelock->flock($room_dir)) {
        ai_gm_error(503, 'lock_busy', 'room busy');
    }
    try {
        $xml = autoloadXmlFile($room_file, $room_mirror);
        if ($xml === false) throw new Exception('data.xml load failed');
        $found = false;
        $owner = '';
        if (isset($xml->body->character)) {
            $n = couting($xml->body->character);
            for ($i = 0; $i < $n; $i++) {
                if ((string)$xml->body->character[$i]->char_id === $char_id) {
                    $found = true;
                    $owner = (string)$xml->body->character[$i]->char_owner;
                    if (isset($xml->body->character[$i]->initiative_value)) {
                        $xml->body->character[$i]->initiative_value = $value_str;
                    } else {
                        $xml->body->character[$i]->addChild('initiative_value', $value_str);
                    }
                    break;
                }
            }
        }
        if (!$found) {
            $exfilelock->unflock($room_dir);
            ai_gm_error(404, 'character_not_found', 'character not found', ['character_id' => $char_id]);
        }
        if (!saveRoomXmlFile($xml, $room_file, 'system', 'system', 0)) {
            throw new Exception('saveRoomXmlFile failed');
        }
    } catch (Throwable $e) {
        $exfilelock->unflock($room_dir);
        ai_gm_error(500, 'internal_error', $e->getMessage());
    }
    $exfilelock->unflock($room_dir);

    // キャラ個別 XML も更新
    try {
        $char = new classCharacter;
        if ($char->load($room_id, $char_id, $owner)) {
            $char->initiative_value = $value_str;
            $char->save();
        }
    } catch (Throwable $e) {
        error_log('[initiative] classCharacter save failed: ' . $e->getMessage());
    }

    $event_seq = ai_gm_hook_event($room_id, 'character_initiative_changed', $actor_info['actor'], [
        'char_id'    => $char_id,
        'value'      => $value_str === '' ? null : (float)$value_str,
        'actor_mode' => $actor_info['actor_mode'],
    ]);
    ai_gm_json_response(200, [
        'char_id'    => $char_id,
        'value'      => $value_str === '' ? null : (float)$value_str,
        'seq'        => $event_seq,
    ]);
}

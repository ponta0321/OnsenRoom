<?php
/*========================================================================
Platform API カード系ハンドラ (Priority High #5)

ルームのカードセット (cardset1〜4) を操作する API。
既存 exe/putcardevent.php を Platform API 用にラップ、
GET 系 (読取・検索) と POST actions (既存 event を汎用化) を提供。

- GET  /rooms/{id}/decks                       4 セット概要一覧
- GET  /rooms/{id}/decks/{n}                   デッキ 1 セット詳細 (全カード + 集計)
- GET  /rooms/{id}/decks/{n}/cards?location=.. カード検索 (フィルタ、可視性配慮)
- POST /rooms/{id}/decks/{n}/actions           既存 putcardevent 全 event ラップ

既存のカード関連関数は s/common/exefunction.php 内:
  changeCardLocation / checkCardLocationAndCange / changeAllCardLocation /
  shuffleCard / changeCardVisible / strLocationName

参照:
  document/work_logs/20261228_room_feature_inventory.md (#5)
  source/OnsenRoom/exe/putcardevent.php (互換維持)
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// 既知 location の判別と表示名
// -----------------------------------------------------------------------------

function ai_gm_card_location_label($l) {
    // 既存 strLocationName はルーム XML を必要とするため、ここでは短い種別名のみ
    //   _0=山札, _1=捨て札, _2=場, それ以外=プレイヤーID (手札)
    if ($l === '_0') return 'card_stock';
    if ($l === '_1') return 'discard_pile';
    if ($l === '_2') return 'table';
    return 'player_hand';
}

// -----------------------------------------------------------------------------
// 共通: cardset_no のバリデーション (1-4)
// -----------------------------------------------------------------------------

function ai_gm_validate_cardset_no($n) {
    if (!is_int($n) && !ctype_digit((string)$n)) {
        return null;
    }
    $n = (int)$n;
    if ($n < 1 || $n > 4) return null;
    return $n;
}

// -----------------------------------------------------------------------------
// カードを 1 件 => JSON 形に整形
// -----------------------------------------------------------------------------

function ai_gm_card_to_json($card_elem, $viewer_pid = null, $gm_access = false) {
    $card_id = (string)$card_elem['id'];
    $l = (string)$card_elem->l;
    $v = (string)$card_elem->v;
    $d = (string)$card_elem->d;
    $z = (int)(string)$card_elem->z;
    $sx = (int)(string)$card_elem->sx;
    $sy = (int)(string)$card_elem->sy;

    // 可視性判定:
    //   v=_1 → 全員公開 (表向き、名前見える)
    //   v=_0 → 全員非公開 (裏向き、名前見えない)
    //   v=プレイヤーID → そのプレイヤーのみ公開
    $visible_to_viewer = false;
    if ($v === '_1') {
        $visible_to_viewer = true;
    } elseif ($v === '_0') {
        $visible_to_viewer = false;
    } elseif ($viewer_pid !== null && $v === $viewer_pid) {
        $visible_to_viewer = true;
    }
    // gm_access スコープなら全部見える
    if ($gm_access) $visible_to_viewer = true;

    $out = [
        'card_id'  => $card_id,
        'location' => $l,
        'location_label' => ai_gm_card_location_label($l),
        'visible'  => $v,
        'direction' => (int)$d,
        'order'    => $z,
    ];
    if ($visible_to_viewer) {
        $out['name'] = (string)$card_elem->nm;
        $out['description'] = (string)$card_elem->dt;
        $out['sx'] = $sx;
        $out['sy'] = $sy;
    } else {
        $out['name'] = null;
        $out['description'] = null;
    }
    return $out;
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/decks
//
// 4 セットの概要 (id/title/url/枚数/分布) を返す。
// -----------------------------------------------------------------------------

function ai_gm_handle_get_decks($room_id) {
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
    $room_dir  = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }
    $xml = autoloadXmlFile($room_file, $mirror);
    if ($xml === false) {
        ai_gm_error(500, 'internal_error', 'Failed to load room data');
    }

    $decks = [];
    for ($n = 1; $n <= 4; $n++) {
        $tag = 'cardset' . $n;
        if (!isset($xml->head->{$tag}) || !isset($xml->head->{$tag}->card)) {
            $decks[] = [
                'cardset_no' => $n,
                'present'    => false,
                'id'         => null,
                'title'      => null,
                'url'        => null,
                'imagesheet' => null,
                'card_count' => 0,
                'distribution' => null,
            ];
            continue;
        }
        $set = $xml->head->{$tag};
        $cards = $set->card;
        $card_count = 0;
        $dist = ['card_stock' => 0, 'discard_pile' => 0, 'table' => 0, 'hands' => []];
        foreach ($cards as $c) {
            $card_count++;
            $l = (string)$c->l;
            if ($l === '_0') $dist['card_stock']++;
            elseif ($l === '_1') $dist['discard_pile']++;
            elseif ($l === '_2') $dist['table']++;
            else {
                if (!isset($dist['hands'][$l])) $dist['hands'][$l] = 0;
                $dist['hands'][$l]++;
            }
        }
        $decks[] = [
            'cardset_no' => $n,
            'present'    => true,
            'id'         => isset($set->id) ? (string)$set->id : null,
            'title'      => isset($set->title) ? (string)$set->title : null,
            'url'        => isset($set->url) ? (string)$set->url : null,
            'imagesheet' => isset($set->imagesheet) ? (string)$set->imagesheet : null,
            'card_count' => $card_count,
            'distribution' => $dist,
        ];
    }

    ai_gm_json_response(200, ['decks' => $decks]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/decks/{cardset_no}
//
// デッキ 1 セットの詳細。カード全件 + 集計。可視性フィルタ適用。
//
// クエリ:
//   viewer: participant_id (任意、既定: Bearer トークン発行者)
//           その視点で可視性を解決する。gm_store スコープありなら全可視。
// -----------------------------------------------------------------------------

function ai_gm_handle_get_deck($room_id, $cardset_no_raw) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    $cardset_no = ai_gm_validate_cardset_no($cardset_no_raw);
    if ($cardset_no === null) {
        ai_gm_error(400, 'validation_error', 'cardset_no must be integer 1-4');
    }

    ai_gm_ensure_room_helpers();
    $safe_room_id = basename($room_id);
    $room_dir  = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }
    $xml = autoloadXmlFile($room_file, $mirror);
    if ($xml === false) {
        ai_gm_error(500, 'internal_error', 'Failed to load room data');
    }

    $tag = 'cardset' . $cardset_no;
    if (!isset($xml->head->{$tag})) {
        ai_gm_error(404, 'deck_not_found', "cardset$cardset_no not present in room");
    }
    $set = $xml->head->{$tag};

    $viewer = isset($_GET['viewer']) ? (string)$_GET['viewer'] : ($auth['issued_by_participant_id'] ?: null);
    $gm_access = in_array('gm_store', $auth['scopes'], true);

    $cards = [];
    if (isset($set->card)) {
        foreach ($set->card as $c) {
            $cards[] = ai_gm_card_to_json($c, $viewer, $gm_access);
        }
    }

    ai_gm_json_response(200, [
        'cardset_no' => $cardset_no,
        'id'         => isset($set->id) ? (string)$set->id : null,
        'title'      => isset($set->title) ? (string)$set->title : null,
        'url'        => isset($set->url) ? (string)$set->url : null,
        'imagesheet' => isset($set->imagesheet) ? (string)$set->imagesheet : null,
        'card_count' => count($cards),
        'cards'      => $cards,
        'viewer'     => $viewer,
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/decks/{cardset_no}/cards?location=...
//
// カード検索 (フィルタ・可視性配慮)。
//
// クエリ:
//   location: '_0' | '_1' | '_2' | <participant_id> (任意)
//   viewer: participant_id (任意)
// -----------------------------------------------------------------------------

function ai_gm_handle_get_deck_cards($room_id, $cardset_no_raw) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    $cardset_no = ai_gm_validate_cardset_no($cardset_no_raw);
    if ($cardset_no === null) {
        ai_gm_error(400, 'validation_error', 'cardset_no must be integer 1-4');
    }

    ai_gm_ensure_room_helpers();
    $safe_room_id = basename($room_id);
    $room_dir  = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }
    $xml = autoloadXmlFile($room_file, $mirror);
    if ($xml === false) {
        ai_gm_error(500, 'internal_error', 'Failed to load room data');
    }

    $tag = 'cardset' . $cardset_no;
    if (!isset($xml->head->{$tag})) {
        ai_gm_error(404, 'deck_not_found', "cardset$cardset_no not present");
    }
    $set = $xml->head->{$tag};

    $location_filter = isset($_GET['location']) ? (string)$_GET['location'] : null;
    if ($location_filter !== null) {
        // バリデーション: '_0' | '_1' | '_2' | 英数のみ
        if (!in_array($location_filter, ['_0', '_1', '_2'], true) &&
            !preg_match('/^[a-zA-Z0-9]+$/', $location_filter)) {
            ai_gm_error(400, 'validation_error', 'Invalid location filter');
        }
    }
    $viewer = isset($_GET['viewer']) ? (string)$_GET['viewer'] : ($auth['issued_by_participant_id'] ?: null);
    $gm_access = in_array('gm_store', $auth['scopes'], true);

    $cards = [];
    if (isset($set->card)) {
        foreach ($set->card as $c) {
            if ($location_filter !== null && (string)$c->l !== $location_filter) continue;
            $cards[] = ai_gm_card_to_json($c, $viewer, $gm_access);
        }
    }

    ai_gm_json_response(200, [
        'cardset_no' => $cardset_no,
        'count'      => count($cards),
        'cards'      => $cards,
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/decks/{cardset_no}/actions
//
// 既存 putcardevent.php の全 event をラップ。
//
// body:
//   event: 文字列 (必須)
//     cdrm_draw_1t, cdrm_draw_c1, cdrm_put_1t, cdrm_put_c1,
//     cdrm_drop_1t, cdrm_drop_ab, cdrm_drop_c1,
//     cdrm_donate_1t, cdrm_back_1b, cdrm_back_ab, cdrm_back_c1,
//     cdrm_shuffle, cdrm_public, cdrm_private, cdrm_hide,
//     cdrm_front, cdrm_right, cdrm_left, cdrm_reverse
//   card_id: 文字列 (ほぼ必須、target の指定)
//           shuffle では 'card_stock' or 'discard_stock' を指定
//   param: 文字列 (任意、donate で相手PID、draw_c1 等で元ロケーション)
// -----------------------------------------------------------------------------

function ai_gm_handle_post_deck_action($room_id, $cardset_no_raw) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/decks/' . $cardset_no_raw . '/actions');
    $idem_key = ai_gm_check_idempotency($room_id, 'POST', '/rooms/' . $room_id . '/decks/' . $cardset_no_raw . '/actions');

    $cardset_no = ai_gm_validate_cardset_no($cardset_no_raw);
    if ($cardset_no === null) {
        ai_gm_error(400, 'validation_error', 'cardset_no must be integer 1-4');
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    $event = isset($body['event']) ? (string)$body['event'] : '';
    $valid_events = [
        'cdrm_draw_1t', 'cdrm_draw_c1', 'cdrm_put_1t', 'cdrm_put_c1',
        'cdrm_drop_1t', 'cdrm_drop_ab', 'cdrm_drop_c1',
        'cdrm_donate_1t', 'cdrm_back_1b', 'cdrm_back_ab', 'cdrm_back_c1',
        'cdrm_shuffle', 'cdrm_public', 'cdrm_private', 'cdrm_hide',
        'cdrm_front', 'cdrm_right', 'cdrm_left', 'cdrm_reverse',
    ];
    if (!in_array($event, $valid_events, true)) {
        ai_gm_error(400, 'validation_error',
            'Unknown event. Valid: ' . implode(', ', $valid_events));
    }

    $card_id = isset($body['card_id']) ? (string)$body['card_id'] : '';
    if ($card_id === '') {
        ai_gm_error(400, 'validation_error', 'card_id is required (specify card id, or "card_stock"/"discard_stock" for shuffle)');
    }
    // card_id のサニタイズ (英数 _ -)
    if (!preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $card_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid card_id format');
    }
    $param = isset($body['param']) ? (string)$body['param'] : '';

    // ルーム XML をロック
    ai_gm_ensure_room_helpers();
    $safe_room_id = basename($room_id);
    if ($safe_room_id !== $room_id) {
        ai_gm_error(400, 'validation_error', 'Invalid room_id');
    }
    $room_dir  = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }

    $actor_info = ai_gm_resolve_actor($auth, null);
    $principal = $actor_info['principal_id'];

    $lock = new classFileLock($room_dir, $safe_room_id . '_lockfile', 5);
    if (!$lock->flock($room_dir)) {
        ai_gm_error(503, 'lock_timeout', 'Failed to acquire room lock');
    }

    try {
        $room_xml = autoloadXmlFile($room_file, $mirror);
        if ($room_xml === false) {
            $lock->unflock($room_dir);
            ai_gm_error(500, 'internal_error', 'Failed to load room data');
        }

        $tag = 'cardset' . $cardset_no;
        if (!isset($room_xml->head->{$tag})) {
            $lock->unflock($room_dir);
            ai_gm_error(404, 'deck_not_found', "cardset$cardset_no not present");
        }

        $base_card = [];  // 既存関数が by-ref で結果を書き込む
        $success = false;

        // 既存 putcardevent.php と同じ event 分岐
        switch ($event) {
            case 'cdrm_draw_1t':
                $success = (bool)changeCardLocation($base_card, $cardset_no, $room_xml, $card_id, $principal, $principal, 1);
                break;
            case 'cdrm_draw_c1':
                if ($param === '') {
                    $lock->unflock($room_dir);
                    ai_gm_error(400, 'validation_error', 'param is required for cdrm_draw_c1 (source location)');
                }
                $success = (bool)checkCardLocationAndCange($base_card, $cardset_no, $room_xml, $card_id, $param, $principal, $principal, 1);
                break;
            case 'cdrm_put_1t':
                $success = (bool)changeCardLocation($base_card, $cardset_no, $room_xml, $card_id, '_2', '_1', 1);
                break;
            case 'cdrm_put_c1':
                if ($param === '') {
                    $lock->unflock($room_dir);
                    ai_gm_error(400, 'validation_error', 'param is required for cdrm_put_c1');
                }
                $success = (bool)checkCardLocationAndCange($base_card, $cardset_no, $room_xml, $card_id, $param, '_2', '_1', 1);
                break;
            case 'cdrm_drop_1t':
                $success = (bool)changeCardLocation($base_card, $cardset_no, $room_xml, $card_id, '_1', '_1', 0);
                break;
            case 'cdrm_drop_ab':
                $success = (bool)changeAllCardLocation($base_card, $cardset_no, $room_xml, $card_id, '_1', '_1', 0);
                break;
            case 'cdrm_drop_c1':
                if ($param === '') {
                    $lock->unflock($room_dir);
                    ai_gm_error(400, 'validation_error', 'param is required for cdrm_drop_c1');
                }
                $success = (bool)checkCardLocationAndCange($base_card, $cardset_no, $room_xml, $card_id, $param, '_1', '_1', 0);
                break;
            case 'cdrm_donate_1t':
                if ($param === '' || !preg_match('/^[a-zA-Z0-9]+$/', $param)) {
                    $lock->unflock($room_dir);
                    ai_gm_error(400, 'validation_error', 'param (recipient participant_id) is required for cdrm_donate_1t');
                }
                $success = (bool)changeCardLocation($base_card, $cardset_no, $room_xml, $card_id, $param, $param, 1);
                break;
            case 'cdrm_back_1b':
                $success = (bool)changeCardLocation($base_card, $cardset_no, $room_xml, $card_id, '_0', '_0', 0);
                break;
            case 'cdrm_back_ab':
                $success = (bool)changeAllCardLocation($base_card, $cardset_no, $room_xml, $card_id, '_0', '_0', 0);
                break;
            case 'cdrm_back_c1':
                if ($param === '') {
                    $lock->unflock($room_dir);
                    ai_gm_error(400, 'validation_error', 'param is required for cdrm_back_c1');
                }
                $success = (bool)checkCardLocationAndCange($base_card, $cardset_no, $room_xml, $card_id, $param, '_0', '_0', 0);
                break;
            case 'cdrm_shuffle':
                // card_id は 'card_stock' or 'discard_stock' を期待
                if ($card_id === 'card_stock') {
                    $success = (bool)shuffleCard($cardset_no, $room_xml, '_0', 0, '_0');
                } elseif ($card_id === 'discard_stock') {
                    $success = (bool)shuffleCard($cardset_no, $room_xml, '_1', 0, '_1');
                } else {
                    $lock->unflock($room_dir);
                    ai_gm_error(400, 'validation_error', 'cdrm_shuffle card_id must be "card_stock" or "discard_stock"');
                }
                break;
            case 'cdrm_public':
                $success = (bool)changeCardVisible($base_card, $cardset_no, $room_xml, $card_id, 'v', '_1');
                break;
            case 'cdrm_private':
                $success = (bool)changeCardVisible($base_card, $cardset_no, $room_xml, $card_id, 'v', $principal);
                break;
            case 'cdrm_hide':
                $success = (bool)changeCardVisible($base_card, $cardset_no, $room_xml, $card_id, 'v', '_0');
                break;
            case 'cdrm_front':
                $success = (bool)changeCardVisible($base_card, $cardset_no, $room_xml, $card_id, 'd', '0');
                break;
            case 'cdrm_right':
                $success = (bool)changeCardVisible($base_card, $cardset_no, $room_xml, $card_id, 'd', '90');
                break;
            case 'cdrm_left':
                $success = (bool)changeCardVisible($base_card, $cardset_no, $room_xml, $card_id, 'd', '270');
                break;
            case 'cdrm_reverse':
                $success = (bool)changeCardVisible($base_card, $cardset_no, $room_xml, $card_id, 'd', '180');
                break;
        }

        if (!$success) {
            $lock->unflock($room_dir);
            ai_gm_error(409, 'card_action_failed',
                "event '$event' failed (card not found, wrong location, or no change)",
                ['event' => $event, 'card_id' => $card_id, 'param' => $param]
            );
        }

        // 保存
        $saved = saveRoomXmlFile($room_xml, $room_file, $principal, $actor_info['author_display_name'], 0);
        $lock->unflock($room_dir);
        if (!$saved) {
            ai_gm_error(500, 'internal_error', 'Failed to save room data');
        }

        // events.sqlite に card_event 記録
        $event_seq = ai_gm_hook_event($room_id, 'card_event', $actor_info['actor'], [
            'cardset_no' => $cardset_no,
            'event'      => $event,
            'card_id'    => $card_id,
            'param'      => $param,
            'base_card'  => $base_card,  // 既存関数が書き込んだ結果 (l/v/d/z/nm 等)
            'actor_mode' => $actor_info['actor_mode'],
        ]);

        $response = [
            'cardset_no' => $cardset_no,
            'event'      => $event,
            'card_id'    => $card_id,
            'param'      => $param !== '' ? $param : null,
            'base_card'  => !empty($base_card) ? $base_card : null,
            'seq'        => $event_seq,
        ];
        $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

        ai_gm_store_idempotency($idem_key, 'POST',
            '/rooms/' . $room_id . '/decks/' . $cardset_no . '/actions',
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

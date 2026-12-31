<?php
/*========================================================================
AI GM 書込 API ハンドラー群 (Phase 2)

- POST /rooms/{id}/messages   GM/NPC 名義の発言 (公開/ウィスパー/プロット/秘匿)

Bearer `write` スコープ必須。トークンの room_id と一致しないルームへの書込は
403 forbidden_scope。一時停止中は 423 Locked (api_middleware でチェック済)。

既存の putcomment.php と同じ XML 操作 (lock → load → addChild → save) を踏襲し、
AI GM 連携の秘匿分離 (saveRoomXmlFile の sanitize) と events INSERT フックを通す。

参照設計書:
  document/ai_gm_integration/02_openapi.yaml /rooms/{id}/messages
  document/ai_gm_integration/01_architecture.md §6 (書込系)
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// 共通: Bearer write 認証 + トークン room_id 一致 + レート制限 + 一時停止
//
// v4.0 統合: write または pl_proxy のどちらかが必要。両方を受け入れることで
//   AI GM (write 名義) と PL 本人代行 (pl_proxy 名義) を同じハンドラで処理する。
// -----------------------------------------------------------------------------

function ai_gm_require_write_auth($room_id, $method, $path) {
    // write または pl_proxy のどちらかがあれば書込可能
    // (require_auth は AND でチェックするので、ここでは空配列で認証だけ通し、
    //  その後に手動で OR チェック)
    $auth = ai_gm_require_auth([]);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    $has_write    = in_array('write',    $auth['scopes'], true);
    $has_pl_proxy = in_array('pl_proxy', $auth['scopes'], true);
    if (!$has_write && !$has_pl_proxy) {
        ai_gm_error(403, 'forbidden_scope',
            "Required scope 'write' or 'pl_proxy' not granted",
            ['granted' => $auth['scopes']]
        );
    }
    ai_gm_check_paused($room_id, $method, $path);
    ai_gm_check_rate_limit($room_id, 'write');
    return $auth;
}

/**
 * ハンドラ内で「誰の名義で書き込むか」を解決する共通関数。
 *
 * - pl_proxy スコープ付きトークン: issued_by_participant_id を principal として返す
 *   author_display_name も指定なければルームの participant 名を補完 (可能なら)
 * - write スコープ (旧 AI GM 用): ai_gm_<token_id先頭16文字> を principal、GM を author
 *
 * @return ['principal_id' => string, 'author_display_name' => string, 'actor_mode' => string, 'actor' => string]
 */
function ai_gm_resolve_actor(array $auth, $requested_author_name = null) {
    $has_pl_proxy = in_array('pl_proxy', $auth['scopes'], true);
    if ($has_pl_proxy) {
        $pid = $auth['issued_by_participant_id'];
        if ($pid === null || $pid === '') {
            ai_gm_error(500, 'internal_error',
                'pl_proxy token missing issued_by_participant_id (migration not applied?)');
        }
        $author = $requested_author_name !== null && $requested_author_name !== ''
            ? $requested_author_name
            : $pid;  // 代行者名が明示されなければ participant_id をそのまま
        return [
            'principal_id'        => $pid,
            'author_display_name' => $author,
            'actor_mode'          => 'pl_proxy',
            'actor'               => 'user:' . $pid,
        ];
    }
    // write (AI GM)
    $pid = 'ai_gm_' . substr($auth['token_id'], 0, 16);
    $author = $requested_author_name !== null && $requested_author_name !== ''
        ? $requested_author_name
        : 'GM';
    return [
        'principal_id'        => $pid,
        'author_display_name' => $author,
        'actor_mode'          => 'ai_gm',
        'actor'               => 'ai_gm:' . $auth['token_id'],
    ];
}

// -----------------------------------------------------------------------------
// ルーム XML アクセスの共通ヘルパー (書込専用、レスポンスも返す)
// -----------------------------------------------------------------------------

function ai_gm_open_room_for_write($room_id) {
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
    return [$safe_room_id, $room_dir, $room_file, $mirror];
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/messages
// -----------------------------------------------------------------------------

function ai_gm_handle_post_message($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/messages');

    // Idempotency-Key チェック (再送なら前回応答を返す)
    $idem_key = ai_gm_check_idempotency($room_id, 'POST', '/rooms/' . $room_id . '/messages');

    // リクエストボディ
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    $text = isset($body['text']) ? (string)$body['text'] : '';
    if ($text === '') {
        ai_gm_error(400, 'validation_error', 'text is required');
    }
    if (mb_strlen($text) > 5000) {
        ai_gm_error(400, 'validation_error', 'text is too long (max 5000 chars)');
    }

    $channel = isset($body['channel']) ? (string)$body['channel'] : 'main';
    if (!in_array($channel, ['main', 'chat', 'observer'], true)) {
        ai_gm_error(400, 'validation_error', 'channel must be main|chat|observer');
    }

    $requested_author = isset($body['author_display_name']) && $body['author_display_name'] !== ''
        ? (string)$body['author_display_name']
        : null;
    if ($requested_author !== null && mb_strlen($requested_author) > 40) {
        ai_gm_error(400, 'validation_error', 'author_display_name is too long (max 40 chars)');
    }
    $actor_info = ai_gm_resolve_actor($auth, $requested_author);
    $author_display_name = $actor_info['author_display_name'];

    $chat_color = isset($body['chat_color']) && $body['chat_color'] !== null
        ? (string)$body['chat_color']
        : '#000000';
    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $chat_color)) {
        $chat_color = '#000000';
    }

    $character_id = isset($body['character_id']) && $body['character_id'] !== null
        ? (string)$body['character_id']
        : null;

    $visibility = isset($body['visibility']) && is_array($body['visibility'])
        ? $body['visibility']
        : ['kind' => 'public', 'recipients' => []];
    $v_kind = isset($visibility['kind']) ? (string)$visibility['kind'] : 'public';
    if (!in_array($v_kind, ['public', 'whisper', 'plot', 'secret'], true)) {
        ai_gm_error(400, 'validation_error', 'visibility.kind must be public|whisper|plot|secret');
    }
    $v_recipients = isset($visibility['recipients']) && is_array($visibility['recipients'])
        ? array_values(array_filter($visibility['recipients'], 'is_string'))
        : [];

    if (in_array($v_kind, ['whisper', 'plot', 'secret'], true) && empty($v_recipients)) {
        ai_gm_error(400, 'validation_error', "visibility.recipients is required when kind is $v_kind");
    }
    foreach ($v_recipients as $r) {
        if (!preg_match('/^[a-zA-Z0-9]+$/', $r)) {
            ai_gm_error(400, 'validation_error', 'recipients must be alphanumeric participant ids');
        }
    }
    if ($v_kind === 'whisper' && count($v_recipients) !== 2) {
        ai_gm_error(400, 'validation_error', 'whisper requires exactly 2 recipients');
    }
    if (($v_kind === 'plot' || $v_kind === 'secret') && count($v_recipients) !== 1) {
        ai_gm_error(400, 'validation_error', "$v_kind requires exactly 1 recipient");
    }

    // 本文の秘匿プレフィックス (既存 putcomment.php と同じ表記)
    $comment = $text;
    if ($v_kind === 'plot') {
        $comment = 'pd&' . $v_recipients[0] . ' ' . $text;
    } elseif ($v_kind === 'secret') {
        $comment = 'sd&' . $v_recipients[0] . ' ' . $text;
    } elseif ($v_kind === 'whisper') {
        $comment = '@' . $v_recipients[0] . '&' . $v_recipients[1] . ' ' . $text;
    }

    // ルーム XML 操作
    [$safe_room_id, $room_dir, $room_file, $mirror] = ai_gm_open_room_for_write($room_id);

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

        // v4.0 統合: principal / author / actor は ai_gm_resolve_actor が返す値を使う
        //   - AI GM (write): principal = ai_gm_<token_id>、actor = ai_gm:<token_id>
        //   - PL 本人代行 (pl_proxy): principal = issued_by_participant_id、actor = user:<pid>
        $say_time = time();
        $principal = $actor_info['principal_id'];
        $message_id = creatChatMsgId($principal, $say_time);

        $BContent = $xml->body->addChild('content');
        $BContent->addAttribute('id', $message_id);
        $BContent->addChild('date', (string)$say_time);
        $BContent->addChild('text', htmlentities($comment, ENT_XML1));
        $BContent->addChild('chat_color', $chat_color);
        $BContent->addChild('author', htmlentities($author_display_name, ENT_XML1));
        // v1.3 2026-12-31: channel → ctyp マッピング (UI タブ分類と整合)
        //   main=1 (メイン) / chat=2 (雑談) / observer=3 (見学用)
        //   旧仕様では常に 0 (無印) で UI タブ「全て」以外に出なかった
        $ctyp_map = ['main' => '1', 'chat' => '2', 'observer' => '3'];
        $ctyp_value = isset($ctyp_map[$channel]) ? $ctyp_map[$channel] : '1';
        $BContent->addChild('ctyp', $ctyp_value);

        // 立ち絵 (character_id 指定時、既存 head 配下の stand_* ノードを再利用)
        if ($character_id !== null && preg_match('/^[a-zA-Z0-9]+$/', $character_id)) {
            // Phase 2.1 では立ち絵情報は添えず、client 側の表示ロジックに任せる
            // 既存 putcomment.php の stand_flg 処理は複雑なので、Phase 2.1 では character_id の記録のみ
            // (必要なら Phase 2.3+ で立ち絵 upsert を追加)
        }

        // 保存 (saveRoomXmlFile は AI GM 有効ルームで秘匿本文を sanitize する)
        $saved = saveRoomXmlFile($xml, $room_file, $principal, $author_display_name, 0);
        $lock->unflock($room_dir);

        if (!$saved) {
            ai_gm_error(500, 'internal_error', 'Failed to save room data');
        }

        // events.sqlite に chat_posted を INSERT
        $event_seq = ai_gm_hook_event($room_id, 'chat_posted', $actor_info['actor'], [
            'message_id'  => $message_id,
            'channel'     => $channel,
            'author'      => $author_display_name,
            'visibility'  => ['kind' => $v_kind, 'recipients' => $v_recipients],
            'text'        => $text,
            'actor_mode'  => $actor_info['actor_mode'],
        ]);

        $response = [
            'message_id' => $message_id,
            'seq'        => $event_seq,
        ];
        $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

        ai_gm_store_idempotency($idem_key, 'POST', '/rooms/' . $room_id . '/messages', $room_id, $response_json);

        http_response_code(201);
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
// POST /rooms/{room_id}/dice
//
// 内部ダイス (nDm+修正 形式) のみ対応する MVP 実装。
// BCDice 連携 (任意のシステム固有コマンド) は将来ステップで追加予定。
//
// command 例:
//   "2d6"    → 2 個 6 面
//   "3d10+5" → 3 個 10 面 + 5
//   "1d100-2"
//
// character_id, system, secret, recipients はリクエストボディで指定可能。
// 結果は history.sqlite の dice_results にも記録 (既存 diceroll.php と同等)、
// events.sqlite には dice_rolled を INSERT。
// -----------------------------------------------------------------------------

/**
 * nDm+c 形式の簡易パーサー。
 * 戻り値: ['count'=>n, 'surface'=>m, 'modifier'=>c, 'modifier_op'=>'+'|'-'] または null
 */
function ai_gm_parse_dice_command($command) {
    $command = trim($command);
    if (!preg_match('/^(\d+)[dD](\d+)(?:\s*([\+\-])\s*(\d+))?$/', $command, $m)) {
        return null;
    }
    return [
        'count'    => (int)$m[1],
        'surface'  => (int)$m[2],
        'modifier_op' => isset($m[3]) ? $m[3] : null,
        'modifier' => isset($m[4]) ? (int)$m[4] : 0,
    ];
}

/**
 * BCDice API v2 の rands 配列 ([{sides, value}, ...]) を [1,2,3,...] にフラット化。
 */
function ai_gm_flatten_bcdice_rands(array $bcdice_rands) {
    $flat = [];
    foreach ($bcdice_rands as $r) {
        if (isset($r['value'])) {
            if (is_array($r['value'])) {
                $flat = array_merge($flat, ai_gm_flatten_bcdice_rands($r['value']));
            } else {
                $flat[] = (int)$r['value'];
            }
        }
    }
    return $flat;
}

/**
 * BCDice API v2 の応答から OpenAPI 的な success enum を抽出。
 */
function ai_gm_bcdice_success_enum(array $bcdice_resp) {
    if (!empty($bcdice_resp['critical'])) return 'critical';
    if (!empty($bcdice_resp['fumble']))   return 'fumble';
    if (!empty($bcdice_resp['success']))  return 'success';
    if (!empty($bcdice_resp['failure']))  return 'failure';
    return null;
}

/**
 * BCDice API v2 を叩いて結果を返す。
 * 戻り値: ['ok'=>bool, 'rands'=>int[], 'total'=>int|null, 'success'=>string|null, 'raw_text'=>string]
 *   ok=false 時は 'error' に理由。
 */
function ai_gm_call_bcdice($system, $command) {
    if (!defined('BAC_ENDPOINT') || BAC_ENDPOINT === '') {
        return ['ok' => false, 'error' => 'bcdice_endpoint_not_configured'];
    }
    if (!class_exists('classBCDiceAPIv2', false)) {
        $cls_file = DIR_ROOT . 's/common/bcdiceapiv2class.php';
        if (!file_exists($cls_file)) {
            return ['ok' => false, 'error' => 'bcdice_class_not_available'];
        }
        require_once $cls_file;
    }
    $resp = classBCDiceAPIv2::diceRoll(BAC_ENDPOINT, $system, $command);
    if (!is_array($resp)) {
        return ['ok' => false, 'error' => 'bcdice_unreachable'];
    }
    if (empty($resp['ok'])) {
        // BCDice がコマンドを認識しなかった等
        return ['ok' => false, 'error' => 'bcdice_command_rejected',
                'raw_text' => isset($resp['text']) ? (string)$resp['text'] : null];
    }
    $rands = isset($resp['rands']) && is_array($resp['rands'])
        ? ai_gm_flatten_bcdice_rands($resp['rands'])
        : [];
    // total は BCDice では明示されないので rands の合計で代替 (BCDice のシステム計算は text にのみ含まれる)
    // 非数値ロールもあるので「合計 null」にできるが、ここは単純合計で埋めておく
    return [
        'ok'       => true,
        'rands'    => $rands,
        'total'    => empty($rands) ? null : array_sum($rands),
        'success'  => ai_gm_bcdice_success_enum($resp),
        'raw_text' => isset($resp['text']) ? (string)$resp['text'] : '',
    ];
}

function ai_gm_handle_post_dice($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/dice');
    $idem_key = ai_gm_check_idempotency($room_id, 'POST', '/rooms/' . $room_id . '/dice');

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    $command = isset($body['command']) ? (string)$body['command'] : '';
    if ($command === '') {
        ai_gm_error(400, 'validation_error', 'command is required');
    }
    if (mb_strlen($command) > 200) {
        ai_gm_error(400, 'validation_error', 'command is too long (max 200 chars)');
    }

    $system = isset($body['system']) && $body['system'] !== null ? (string)$body['system'] : null;
    if ($system !== null && !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $system)) {
        ai_gm_error(400, 'validation_error', 'Invalid system identifier');
    }

    $character_id = isset($body['character_id']) && $body['character_id'] !== null
        ? (string)$body['character_id']
        : null;
    if ($character_id !== null && !preg_match('/^[a-zA-Z0-9]+$/', $character_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid character_id');
    }

    $secret = isset($body['secret']) ? (bool)$body['secret'] : false;
    $recipients = isset($body['recipients']) && is_array($body['recipients'])
        ? array_values(array_filter($body['recipients'], 'is_string'))
        : [];
    foreach ($recipients as $r) {
        if (!preg_match('/^[a-zA-Z0-9]+$/', $r)) {
            ai_gm_error(400, 'validation_error', 'recipients must be alphanumeric participant ids');
        }
    }

    // v1.3 2026-12-31: channel (発言先種別) パラメータ追加。既定は 'main'
    $channel = isset($body['channel']) ? (string)$body['channel'] : 'main';
    if (!in_array($channel, ['main', 'chat', 'observer'], true)) {
        ai_gm_error(400, 'validation_error', 'channel must be main|chat|observer');
    }

    // ダイス実行: system が null / onsen_internal なら内部 rollDice、それ以外は BCDice
    ai_gm_ensure_room_helpers();
    $use_bcdice = ($system !== null && $system !== 'onsen_internal' && $system !== '');
    $requested_author = isset($body['author_display_name']) && $body['author_display_name'] !== ''
        ? (string)$body['author_display_name']
        : null;
    $actor_info = ai_gm_resolve_actor($auth, $requested_author);
    $author_display_name = $actor_info['author_display_name'];

    if ($use_bcdice) {
        $bc = ai_gm_call_bcdice($system, $command);
        if (!$bc['ok']) {
            // 設定・クラス欠如は 503、その他 (unreachable, command_rejected 等) は 400 として扱う
            // (BCDice サーバが 500 で invalid command を返すケースも unreachable に合流するため、
            //  実運用上は「コマンド不正」として扱うのが妥当)
            $is_config_error = in_array($bc['error'], ['bcdice_endpoint_not_configured', 'bcdice_class_not_available'], true);
            $http = $is_config_error ? 503 : 400;
            $code = $is_config_error ? 'bcdice_unavailable' : 'validation_error';
            ai_gm_error($http, $code,
                'BCDice failed: ' . $bc['error'],
                isset($bc['raw_text']) ? ['bcdice_text' => $bc['raw_text']] : []
            );
        }
        $rands = $bc['rands'];
        $total = $bc['total'];
        $success = $bc['success'];
        $raw_text = $author_display_name . 'のロール(' . $command . ') ' . $bc['raw_text'];
        $system_label = $system;
    } else {
        // 内部ダイス (nDm+c)
        $parsed = ai_gm_parse_dice_command($command);
        if ($parsed === null) {
            ai_gm_error(400, 'validation_error', 'Unsupported dice command (internal dice supports nDm / nDm+c / nDm-c only; specify system to use BCDice)');
        }
        if ($parsed['count'] < 1 || $parsed['count'] > (defined('DICE_ROLL_LIMIT') ? DICE_ROLL_LIMIT : 100)) {
            ai_gm_error(400, 'validation_error', 'dice count out of range');
        }
        if ($parsed['surface'] < 2 || $parsed['surface'] > (defined('DICE_SURFACE_LIMIT') ? DICE_SURFACE_LIMIT : 100)) {
            ai_gm_error(400, 'validation_error', 'dice surface out of range');
        }

        $dice = [];
        $sum = rollDice($parsed['count'], $parsed['surface'], $dice);
        if ($sum === false) {
            ai_gm_error(500, 'internal_error', 'rollDice returned false');
        }
        $rands = array_map(function ($d) { return (int)$d[1]; }, $dice);
        $total = (int)$sum + ($parsed['modifier_op'] === '-' ? -$parsed['modifier'] : $parsed['modifier']);
        $success = null;
        $raw_text = $author_display_name . 'のロール(' . $command . ') → ' . $total . ' (' . implode(',', $rands) . ')';
        $system_label = 'onsen_internal';
    }

    // 秘匿マーカー
    if ($secret) {
        if (count($recipients) === 1) {
            $comment = 'sd&' . $recipients[0] . ' ' . $raw_text;
        } else {
            // 複数宛先の secret dice は Phase 2.2 では未対応 (OpenAPI には配列定義あり、将来拡張)
            ai_gm_error(400, 'validation_error', 'secret dice MVP supports exactly 1 recipient');
        }
    } else {
        $comment = $raw_text;
    }

    [$safe_room_id, $room_dir, $room_file, $mirror] = ai_gm_open_room_for_write($room_id);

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

        $say_time = time();
        $principal = $actor_info['principal_id'];
        $message_id = creatChatMsgId($principal, $say_time);
        $dice_id    = 'd_' . bin2hex(random_bytes(8));

        $BContent = $xml->body->addChild('content');
        $BContent->addAttribute('id', $message_id);
        $BContent->addChild('date', (string)$say_time);
        $BContent->addChild('text', htmlentities($comment, ENT_XML1));
        $BContent->addChild('chat_color', '#000000');
        $BContent->addChild('author', htmlentities($author_display_name, ENT_XML1));
        // v1.3 2026-12-31: channel → ctyp マッピング (main=1/chat=2/observer=3)
        //   旧仕様では常に 1 (メイン) 固定だった
        $ctyp_map_dice = ['main' => '1', 'chat' => '2', 'observer' => '3'];
        $BContent->addChild('ctyp', $ctyp_map_dice[$channel]);

        $saved = saveRoomXmlFile($xml, $room_file, $principal, $author_display_name, 0);
        $lock->unflock($room_dir);
        if (!$saved) {
            ai_gm_error(500, 'internal_error', 'Failed to save room data');
        }

        // history.sqlite dice_results に記録 (既存 diceroll.php と同等)
        try {
            $history = ai_gm_room_db($room_id, 'history');
            $ins = $history->prepare(
                'INSERT INTO dice_results (dice_id, message_id, character_id, command, system, rands_json, total, success, secret, recipients, occurred_at, raw_text) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $dice_id,
                $message_id,
                $character_id,
                $command,
                $system_label,
                json_encode($rands),
                $total,
                $success,
                $secret ? 1 : 0,
                $secret && !empty($recipients) ? json_encode($recipients) : null,
                date('c'),
                $raw_text,
            ]);
        } catch (Exception $e) {
            error_log('[AI GM] dice_results insert failed: ' . $e->getMessage());
            // history 保存失敗は致命ではない (events と XML には記録済み)
        }

        // events.sqlite に dice_rolled を INSERT
        $event_seq = ai_gm_hook_event($room_id, 'dice_rolled', $actor_info['actor'], [
            'dice_id'      => $dice_id,
            'message_id'   => $message_id,
            'character_id' => $character_id,
            'command'      => $command,
            'system'       => $system_label,
            'rands'        => $rands,
            'total'        => $total,
            'success'      => $success,
            'secret'       => $secret,
            'recipients'   => $recipients,
            'raw_text'     => $raw_text,
            'actor_mode'   => $actor_info['actor_mode'],
        ]);

        $response = [
            'dice_id'      => $dice_id,
            'message_id'   => $message_id,
            'command'      => $command,
            'system'       => $system_label,
            'character_id' => $character_id,
            'rands'        => $rands,
            'total'        => $total,
            'success'      => $success,
            'secret'       => $secret,
            'recipients'   => $recipients,
            'occurred_at'  => date('c', $say_time),
            'raw_text'     => $raw_text,
            'seq'          => $event_seq,
        ];
        $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

        ai_gm_store_idempotency($idem_key, 'POST', '/rooms/' . $room_id . '/dice', $room_id, $response_json);

        http_response_code(201);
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
// POST /rooms/{room_id}/characters/{character_id}/counters
//
// counter_name は現状 HP / MHP / MP / MMP の 4 種類を対応 (character XML の既存タグ)。
// その他の名前 (STR, INT 等) は MVP 未対応 → 422 validation_error。
// delta と value は排他。両方指定または両方未指定は 400。
// 値は数値化不能な既存値 (例: "10/15" 等) に対しては 422 で拒否。
// -----------------------------------------------------------------------------

function ai_gm_counter_tag_map($counter_name) {
    static $map = [
        'HP'  => 'char_hp',
        'MHP' => 'char_mhp',
        'MP'  => 'char_mp',
        'MMP' => 'char_mmp',
    ];
    return $map[$counter_name] ?? null;
}

function ai_gm_handle_post_counter($room_id, $character_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/characters/' . $character_id . '/counters');
    $idem_key = ai_gm_check_idempotency($room_id, 'POST', '/rooms/' . $room_id . '/characters/' . $character_id . '/counters');

    if (!preg_match('/^[a-zA-Z0-9]+$/', $character_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid character_id');
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    $counter_name = isset($body['counter_name']) ? (string)$body['counter_name'] : '';
    if ($counter_name === '') {
        ai_gm_error(400, 'validation_error', 'counter_name is required');
    }
    // counter_name のバリデーション: 英数 + 日本語 (hiragana/katakana/kanji) + 一部記号
    // 組込み (HP/MHP/MP/MMP) は固定タグ、それ以外は <tag> 内の自由名カウンター
    if (mb_strlen($counter_name) > 32) {
        ai_gm_error(400, 'validation_error', 'counter_name too long (max 32 chars)');
    }
    if (!preg_match('/^[A-Za-z0-9ぁ-んァ-ヶー一-龠々・\-_]+$/u', $counter_name)) {
        ai_gm_error(400, 'validation_error', 'counter_name contains invalid characters');
    }
    $builtin_tag = ai_gm_counter_tag_map($counter_name);
    $is_builtin = $builtin_tag !== null;

    $has_delta = array_key_exists('delta', $body) && $body['delta'] !== null;
    $has_value = array_key_exists('value', $body) && $body['value'] !== null;
    if ($has_delta === $has_value) {
        ai_gm_error(400, 'validation_error', 'Specify exactly one of delta or value');
    }

    $delta_or_value = $has_delta ? $body['delta'] : $body['value'];
    if (!is_numeric($delta_or_value)) {
        ai_gm_error(400, 'validation_error', ($has_delta ? 'delta' : 'value') . ' must be numeric');
    }
    $delta_or_value = (float)$delta_or_value;

    $reason = isset($body['reason']) ? (string)$body['reason'] : '';
    if (mb_strlen($reason) > 200) {
        ai_gm_error(400, 'validation_error', 'reason is too long (max 200 chars)');
    }

    // キャラクター XML の所有者ディレクトリを探す
    ai_gm_ensure_room_helpers();
    $safe_room_id = basename($room_id);
    if ($safe_room_id !== $room_id || !preg_match('/^[a-zA-Z0-9_-]+$/', $safe_room_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid room_id');
    }
    $room_dir = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    if (!is_dir($room_dir)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }

    // プレイヤーディレクトリを走査して characterlist.php から所有者を特定
    $owner_pid  = null;
    $char_file  = null;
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

    // actor 解決 (v4.0 統合: write → GM 名義 / pl_proxy → 本人名義)
    $actor_info = ai_gm_resolve_actor($auth, null);
    // pl_proxy は自分所有のキャラのみ操作可能 (安全性)
    if ($actor_info['actor_mode'] === 'pl_proxy' && $owner_pid !== $actor_info['principal_id']) {
        ai_gm_error(403, 'forbidden_owner',
            'pl_proxy can only modify own characters',
            ['your_pid' => $actor_info['principal_id'], 'owner_pid' => $owner_pid]
        );
    }

    // キャラロック (キャラ単位、既存 updatechardata.php と互換)
    $char_dir = dirname($char_file) . '/';
    $lock = new classFileLock($char_dir, $character_id . '_lockfile', 5);
    if (!$lock->flock($char_dir)) {
        ai_gm_error(503, 'lock_timeout', 'Failed to acquire character lock');
    }

    try {
        $cxml = simplexml_load_file($char_file);
        if ($cxml === false) {
            $lock->unflock($char_dir);
            ai_gm_error(500, 'internal_error', 'Failed to load character data');
        }

        // 現在値の取得と更新は、組込みと自由名で経路が分かれる
        //   組込み (HP/MHP/MP/MMP): character XML の char_hp 等の独立タグ (詳細 A/B/C とは独立した専用フィールド)
        //   自由名 (STR/DEX 等): 詳細 A/B/C 内の [name:値] 記法が真の source of truth
        //                        → POST /tags と同じフロー (詳細 → <tag> 再計算)
        $occurrences_free = null;  // 自由名のときのみ使用
        if ($is_builtin) {
            $before_raw = (string)$cxml->{$builtin_tag};
        } else {
            // 自由名: 詳細 A/B/C を走査して [counter_name:値] を検索 (exact マッチ)
            //   ai_gm_scan_tag_occurrences は api_character_handlers.php のヘルパ
            if (!function_exists('ai_gm_scan_tag_occurrences')) {
                require_once DIR_ROOT . 's/common/api_character_handlers.php';
            }
            $occurrences_free = ai_gm_scan_tag_occurrences($cxml, $counter_name, 'exact');
            if (count($occurrences_free) > 1) {
                $lock->unflock($char_dir);
                ai_gm_error(409, 'tag_ambiguous',
                    "custom counter '$counter_name' has multiple occurrences; use POST /tags with target to disambiguate",
                    ['count' => count($occurrences_free)]
                );
            }
            $before_raw = (count($occurrences_free) === 1) ? $occurrences_free[0]['value_raw'] : '';
        }

        $before_numeric = is_numeric($before_raw) ? (float)$before_raw : null;

        // 自由名カウンターの新規作成は value 指定時に限定 (delta は既存値が必要)
        if (!$is_builtin && $before_raw === '' && $has_delta) {
            $lock->unflock($char_dir);
            ai_gm_error(404, 'not_found',
                "Custom counter '$counter_name' does not exist. Use 'value' to create it.",
                ['counter_name' => $counter_name]
            );
        }

        // 既存値が非数値なら 422 (組込み・自由名共通)
        if ($before_raw !== '' && $before_numeric === null) {
            $lock->unflock($char_dir);
            ai_gm_error(422, 'validation_error',
                "Current value of $counter_name is not numeric: '$before_raw'",
                ['value_raw' => $before_raw]
            );
        }

        // 計算
        if ($before_numeric === null) {
            // 新規作成 (自由名 + value 指定のケースのみここに到達)
            $before_numeric = null;  // null のまま応答には含める
            $after_numeric = $delta_or_value;
        } else {
            $after_numeric = $has_delta ? ($before_numeric + $delta_or_value) : $delta_or_value;
        }

        // 整数に丸める (既存 UI は整数前提)
        $after_int = (int)round($after_numeric);

        // 保存:
        //   組込み: char_* タグ (単純書換)
        //   自由名: 詳細 A/B/C の [name:値] を書換 or 詳細 A 末尾に新規追記
        //           その後 <tag> CSV を全再計算 (POST /tags と同じ一方向フロー)
        if ($is_builtin) {
            $cxml->{$builtin_tag} = (string)$after_int;
        } else {
            if (count($occurrences_free) === 1) {
                // 既存を書換 (byte_offset で正確に置換)
                $occ = $occurrences_free[0];
                $actual = $occ['actual_name'];
                $old_literal_len = strlen('[' . $actual . ':' . $occ['value_raw'] . ']');
                $new_literal = '[' . $actual . ':' . (string)$after_int . ']';
                $text = (string)$cxml->{$occ['field']};
                $new_text = substr($text, 0, $occ['byte_offset']) . $new_literal . substr($text, $occ['byte_offset'] + $old_literal_len);
                $cxml->{$occ['field']} = $new_text;
            } else {
                // 新規: detail_a 末尾に追記 (POST /tags op=add と同じ挙動)
                $target_field = 'detail_a';
                $new_literal = '[' . $counter_name . ':' . (string)$after_int . ']';
                $text = (string)$cxml->{$target_field};
                if ($text !== '' && !preg_match('/[\r\n]$/u', $text)) {
                    $text .= "\n";
                }
                $text .= $new_literal;
                $cxml->{$target_field} = $text;
            }
            // <tag> CSV を全再計算 (詳細 → <tag> の一方向フロー)
            ai_gm_recompute_tag_csv($cxml);
        }

        // 保存 (character XML は data.xml と別、classFileLock 下で write)
        $ok = $cxml->asXML($char_file);
        $lock->unflock($char_dir);
        if ($ok === false) {
            ai_gm_error(500, 'internal_error', 'Failed to save character data');
        }

        // events.sqlite に counter_changed を INSERT
        $event_seq = ai_gm_hook_event($room_id, 'counter_changed', $actor_info['actor'], [
            'character_id'        => $character_id,
            'counter_name'        => $counter_name,
            'value_before_numeric'=> $before_numeric,
            'value_before_raw'    => $before_raw,
            'value_after_numeric' => (float)$after_int,
            'value_after_raw'     => (string)$after_int,
            'reason'              => $reason,
            'actor_mode'          => $actor_info['actor_mode'],
        ]);

        $response = [
            'character_id'         => $character_id,
            'counter_name'         => $counter_name,
            'value_before_numeric' => $before_numeric,
            'value_before_raw'     => $before_raw,
            'value_after_numeric'  => (float)$after_int,
            'value_after_raw'      => (string)$after_int,
            'seq'                  => $event_seq,
        ];
        $response_json = json_encode($response, JSON_UNESCAPED_UNICODE);

        ai_gm_store_idempotency($idem_key, 'POST',
            '/rooms/' . $room_id . '/characters/' . $character_id . '/counters',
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
// GET /rooms/{room_id}/room-config
// -----------------------------------------------------------------------------
//
// ルーム共通設定を読む。既存の data.xml head の主要フィールドを JSON で返却。
// 読取は Bearer read スコープのみ。
//

function ai_gm_handle_get_room_config($room_id) {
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

    ai_gm_json_response(200, [
        'dicebot'          => (string)$xml->head->game_dicebot,
        'board_width'      => (int)((string)$xml->head->game_boardwidth ?: 17),
        'board_height'     => (int)((string)$xml->head->game_boardheight ?: 20),
        'grid'             => (int)((string)$xml->head->game_grid ?: 32),
        'background_url'   => (string)$xml->head->game_backimage ?: null,
        'bgm_url'          => (string)$xml->head->game_music ?: null,
        'bgm_state'        => (string)$xml->head->game_music_state ?: 'stop',
        'room_name'        => (string)$xml->head->name,
    ]);
}

// -----------------------------------------------------------------------------
// PATCH /rooms/{room_id}/room-config
// -----------------------------------------------------------------------------
//
// 部分更新。未指定フィールドは変更なし。
// 対象: dicebot, board_width, board_height, grid, background_url, bgm_url, bgm_state, room_name
// 必要スコープ: write または pl_proxy (共通設定変更はルーム運営行為なので write 推奨、
//   ただし本人代行でも使えるよう OR 認証)
//

function ai_gm_handle_patch_room_config($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'PATCH', '/rooms/' . $room_id . '/room-config');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }

    // 更新可能フィールドとバリデーション
    $updates = []; // [xml_tag => new_string_value]

    if (array_key_exists('dicebot', $body)) {
        $v = (string)$body['dicebot'];
        if (!preg_match('/^(g\d{2}|bac_[A-Za-z0-9_.-]+)$/', $v) && $v !== '') {
            ai_gm_error(400, 'validation_error', 'Invalid dicebot format (expected g\\d\\d or bac_<system>)');
        }
        $updates['game_dicebot'] = $v;
    }
    foreach (['board_width' => 'game_boardwidth', 'board_height' => 'game_boardheight', 'grid' => 'game_grid'] as $key => $tag) {
        if (array_key_exists($key, $body)) {
            if (!is_numeric($body[$key])) {
                ai_gm_error(400, 'validation_error', "$key must be numeric");
            }
            $n = (int)$body[$key];
            if ($key === 'grid') {
                if ($n < 8 || $n > 128) ai_gm_error(400, 'validation_error', 'grid out of range (8-128)');
            } else {
                if ($n < 5 || $n > 200) ai_gm_error(400, 'validation_error', "$key out of range (5-200)");
            }
            $updates[$tag] = (string)$n;
        }
    }
    foreach (['background_url' => 'game_backimage', 'bgm_url' => 'game_music'] as $key => $tag) {
        if (array_key_exists($key, $body)) {
            $v = $body[$key] === null ? '' : (string)$body[$key];
            if ($v !== '' && mb_strlen($v) > 500) {
                ai_gm_error(400, 'validation_error', "$key too long");
            }
            $updates[$tag] = $v;
        }
    }
    if (array_key_exists('bgm_state', $body)) {
        $v = (string)$body['bgm_state'];
        if (!in_array($v, ['play', 'stop', 'pause'], true)) {
            ai_gm_error(400, 'validation_error', 'bgm_state must be play|stop|pause');
        }
        $updates['game_music_state'] = $v;
    }
    if (array_key_exists('room_name', $body)) {
        $v = (string)$body['room_name'];
        if (mb_strlen($v) > 100) {
            ai_gm_error(400, 'validation_error', 'room_name too long (max 100)');
        }
        $updates['name'] = $v;
    }

    if (empty($updates)) {
        ai_gm_error(400, 'validation_error', 'No updatable fields given');
    }

    [$safe_room_id, $room_dir, $room_file, $mirror] = ai_gm_open_room_for_write($room_id);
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
        $applied = [];
        foreach ($updates as $tag => $new_val) {
            $before = (string)$xml->head->{$tag};
            $xml->head->{$tag} = $new_val;
            $applied[$tag] = ['before' => $before, 'after' => $new_val];
        }

        $saved = saveRoomXmlFile($xml, $room_file, $actor_info['principal_id'], $actor_info['author_display_name'], 0);
        $lock->unflock($room_dir);
        if (!$saved) {
            ai_gm_error(500, 'internal_error', 'Failed to save room data');
        }

        $event_seq = ai_gm_hook_event($room_id, 'room_config_changed', $actor_info['actor'], [
            'updates'    => $applied,
            'actor_mode' => $actor_info['actor_mode'],
        ]);

        ai_gm_json_response(200, [
            'updates' => $applied,
            'seq'     => $event_seq,
        ]);
    } catch (Exception $e) {
        if (method_exists($lock, 'unflock')) {
            $lock->unflock($room_dir);
        }
        throw $e;
    }
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/board/background
//
// ルームのボード背景画像を base64 でアップロードする。
// 既存 exe/uploadbgi.php (upload_state=image) 相当。
//
// body:
//   image_base64: string (必須、data URL 可)
//   mime: string (任意)
//   sync_board_size: bool (任意、既定 true)
//     true → アップロード画像サイズから game_boardwidth/height を自動調整 (既存挙動互換)
//     false → ボード寸法は維持
// -----------------------------------------------------------------------------

function ai_gm_handle_post_board_background($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/board/background');
    $idem_key = ai_gm_check_idempotency($room_id, 'POST', '/rooms/' . $room_id . '/board/background');

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }
    $max_bytes = defined('UPLOAD_BI_LIMIT_SIZE') ? UPLOAD_BI_LIMIT_SIZE : 1048576;

    // api_character_handlers.php の ai_gm_decode_image_base64 を使う
    if (!function_exists('ai_gm_decode_image_base64')) {
        require_once DIR_ROOT . 's/common/api_character_handlers.php';
    }
    $img = ai_gm_decode_image_base64($body, $max_bytes);
    $sync_board = isset($body['sync_board_size']) ? (bool)$body['sync_board_size'] : true;

    [$safe_room_id, $room_dir, $room_file, $mirror] = ai_gm_open_room_for_write($room_id);
    $lock = new classFileLock($room_dir, $safe_room_id . '_lockfile', 5);
    if (!$lock->flock($room_dir)) {
        ai_gm_error(503, 'lock_timeout', 'Failed to acquire room lock');
    }

    $actor_info = ai_gm_resolve_actor($auth, null);

    try {
        $xml = autoloadXmlFile($room_file, $mirror);
        if ($xml === false) {
            $lock->unflock($room_dir);
            ai_gm_error(500, 'internal_error', 'Failed to load room data');
        }

        // ファイル保存 (既存 uploadbgi.php と同じ命名規則: uploadimage1<timestamp>)
        $filename = 'uploadimage1' . (time() * 100 + mt_rand(0, 99));
        $filepath = $room_dir . $filename;
        if (file_put_contents($filepath, $img['raw']) === false) {
            $lock->unflock($room_dir);
            ai_gm_error(500, 'internal_error', 'Failed to write image file');
        }
        $image_url = URL_ROOT . 'r/n/' . $safe_room_id . '/' . $filename;

        // ボード寸法の自動調整 (既存 uploadbgi.php 準拠)
        $board_changed = null;
        if ($sync_board && empty((string)$xml->head->game_syncboardsize)) {
            $info = @getimagesize($filepath);
            if ($info !== false) {
                $w = $info[0];
                $h = $info[1];
                $mag = ($w < 544) ? (int)ceil(544 / $w) : 1;
                $new_w = (int)ceil(($w * $mag) / 32);
                $new_h = (int)ceil(($h * $mag) / 32);
                $xml->head->game_boardwidth  = (string)$new_w;
                $xml->head->game_boardheight = (string)$new_h;
                $board_changed = ['width' => $new_w, 'height' => $new_h];
                // adjustMappingData はコマ位置調整。重要だがここでは呼ばない (別途)
                if (function_exists('adjustMappingData')) {
                    @adjustMappingData($xml);
                }
            }
        }

        $before_bg = (string)$xml->head->game_backimage;
        $xml->head->game_backimage     = $image_url;
        $xml->head->game_backimagelist = $image_url;

        $saved = saveRoomXmlFile($xml, $room_file, $actor_info['principal_id'], $actor_info['author_display_name'], 0);
        $lock->unflock($room_dir);
        if (!$saved) {
            @unlink($filepath);
            ai_gm_error(500, 'internal_error', 'Failed to save room data');
        }

        // 古いアップロード画像のガベージコレクション (既存 uploadbgi.php 準拠、100 件超えたら古いものから削除)
        $uploads = glob($room_dir . 'uploadimage1*');
        if (count($uploads) > 100) {
            sort($uploads);
            $to_del = array_slice($uploads, 0, count($uploads) - 100);
            foreach ($to_del as $f) @unlink($f);
        }

        // サイドカー JSON (metadata フィールド) の同時作成
        //   マップシート (kind=mapsheet) 等を画像と一緒にアップロード可能に
        $metadata_written = null;
        if (isset($body['metadata']) && is_array($body['metadata'])) {
            $meta = $body['metadata'];
            // 必須フィールド
            if (!isset($meta['format_version']) || !isset($meta['kind'])) {
                // 画像保存はもう完了しているので、メタ無効でもエラーにせず警告ログ
                error_log('[AI GM] POST /board/background: metadata missing required fields (format_version/kind), skipped');
            } else {
                // サイズ上限 (JSON 1MB)
                $meta_encoded = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                if (strlen($meta_encoded) > 1048576) {
                    error_log('[AI GM] POST /board/background: metadata too large (>1MB), skipped');
                } else {
                    // image フィールドを実ファイル名に強制上書き
                    $meta['image'] = $filename;
                    $meta_encoded = json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                    $meta_path = $room_dir . pathinfo($filename, PATHINFO_FILENAME) . '.json';
                    if (file_put_contents($meta_path, $meta_encoded) !== false) {
                        $metadata_written = basename($meta_path);
                    } else {
                        error_log('[AI GM] POST /board/background: metadata write failed');
                    }
                }
            }
        }

        $event_seq = ai_gm_hook_event($room_id, 'board_background_changed', $actor_info['actor'], [
            'image_file'       => $filename,
            'image_url'        => $image_url,
            'before_image'     => $before_bg,
            'mime'             => $img['mime'],
            'size'             => $img['size'],
            'board_changed'    => $board_changed,
            'metadata_written' => $metadata_written,
            'actor_mode'       => $actor_info['actor_mode'],
        ]);

        ai_gm_json_response(200, [
            'image_file'       => $filename,
            'image_url'        => $image_url,
            'mime'             => $img['mime'],
            'size'             => $img['size'],
            'before_image'     => $before_bg,
            'board_changed'    => $board_changed,
            'metadata_written' => $metadata_written,
            'seq'           => $event_seq,
        ]);
    } catch (Exception $e) {
        if (method_exists($lock, 'unflock')) {
            $lock->unflock($room_dir);
        }
        throw $e;
    }
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/dice/{dice_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_get_dice($room_id, $dice_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    if (!preg_match('/^d_[a-f0-9]{1,32}$/', $dice_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid dice_id');
    }

    try {
        $history = ai_gm_room_db($room_id, 'history');
        $stmt = $history->prepare(
            'SELECT dice_id, message_id, character_id, command, system, rands_json, total, success, secret, recipients, occurred_at, raw_text '
            . 'FROM dice_results WHERE dice_id = ?'
        );
        $stmt->execute([$dice_id]);
        $row = $stmt->fetch();
        if (!$row) {
            ai_gm_error(404, 'not_found', 'dice_id not found');
        }
    } catch (PDOException $e) {
        error_log('[AI GM] get_dice query failed: ' . $e->getMessage());
        ai_gm_error(500, 'internal_error', 'Database error');
    }

    $result = [
        'dice_id'      => $row['dice_id'],
        'message_id'   => $row['message_id'],
        'command'      => $row['command'],
        'system'       => $row['system'],
        'character_id' => $row['character_id'],
        'rands'        => $row['rands_json'] !== null ? json_decode($row['rands_json'], true) : [],
        'total'        => $row['total'] !== null ? (int)$row['total'] : null,
        'success'      => $row['success'],
        'secret'       => (bool)$row['secret'],
        'recipients'   => $row['recipients'] !== null ? json_decode($row['recipients'], true) : [],
        'occurred_at'  => $row['occurred_at'],
        'raw_text'     => $row['raw_text'],
    ];

    ai_gm_json_response(200, $result);
}

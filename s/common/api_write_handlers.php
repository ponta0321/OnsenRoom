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
// -----------------------------------------------------------------------------

function ai_gm_require_write_auth($room_id, $method, $path) {
    $auth = ai_gm_require_auth(['write']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_paused($room_id, $method, $path);
    ai_gm_check_rate_limit($room_id, 'write');
    return $auth;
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

    $author_display_name = isset($body['author_display_name']) && $body['author_display_name'] !== ''
        ? (string)$body['author_display_name']
        : 'GM';
    if (mb_strlen($author_display_name) > 40) {
        ai_gm_error(400, 'validation_error', 'author_display_name is too long (max 40 chars)');
    }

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

        // 既存 putcomment.php と同じ構造で <content> ノード追加
        $say_time = time();
        // GM 投稿なので principal は仮想 ID (auth の token_id から派生、既存 ID と衝突しない形式)
        $virtual_principal = 'ai_gm_' . substr($auth['token_id'], 0, 16);
        $message_id = creatChatMsgId($virtual_principal, $say_time);

        $BContent = $xml->body->addChild('content');
        $BContent->addAttribute('id', $message_id);
        $BContent->addChild('date', (string)$say_time);
        $BContent->addChild('text', htmlentities($comment, ENT_XML1));
        $BContent->addChild('chat_color', $chat_color);
        $BContent->addChild('author', htmlentities($author_display_name, ENT_XML1));
        // ctyp: 0=通常、1=システム。GM 発言は通常チャット扱い
        $BContent->addChild('ctyp', '0');

        // 立ち絵 (character_id 指定時、既存 head 配下の stand_* ノードを再利用)
        if ($character_id !== null && preg_match('/^[a-zA-Z0-9]+$/', $character_id)) {
            // Phase 2.1 では立ち絵情報は添えず、client 側の表示ロジックに任せる
            // 既存 putcomment.php の stand_flg 処理は複雑なので、Phase 2.1 では character_id の記録のみ
            // (必要なら Phase 2.3+ で立ち絵 upsert を追加)
        }

        // 保存 (saveRoomXmlFile は AI GM 有効ルームで秘匿本文を sanitize する)
        $saved = saveRoomXmlFile($xml, $room_file, $virtual_principal, $author_display_name, 0);
        $lock->unflock($room_dir);

        if (!$saved) {
            ai_gm_error(500, 'internal_error', 'Failed to save room data');
        }

        // events.sqlite に chat_posted を INSERT
        $event_seq = ai_gm_hook_event($room_id, 'chat_posted', 'ai_gm:' . $auth['token_id'], [
            'message_id'  => $message_id,
            'channel'     => $channel,
            'author'      => $author_display_name,
            'visibility'  => ['kind' => $v_kind, 'recipients' => $v_recipients],
            'text'        => $text,
            'actor_mode'  => 'ai_gm',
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

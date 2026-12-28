<?php
/*========================================================================
AI GM 読取 API ハンドラー群 (Phase 1 §1.15-1.18)

- GET /rooms/{id}/state       ルームスナップショット
- GET /rooms/{id}/messages    チャット取得 (秘匿マスキング付き)
- GET /rooms/{id}/characters           キャラクター一覧
- GET /rooms/{id}/characters/{char_id} キャラクター詳細
- GET /rooms/{id}/board       ボード・コマ状態

Bearer `read` スコープ必須。トークンの room_id と一致しないルームへのアクセスは
403 forbidden_scope。

秘匿マスキング規則 (Muse 指摘 4、01 §7.2.1):
- read スコープのみ: 秘匿本文 (プロット/シークレット/ウィスパー) はマスク
- gm_store スコープ保有: 全復元 (secret_comment_list.php から取得)

参照設計書:
  document/ai_gm_integration/01_architecture.md §6, §7
  document/ai_gm_integration/02_openapi.yaml /rooms/{id}/state, /messages, /characters, /board
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// 既存 PHP の読み込みを遅延 (依存重い、読取 API 群で共通に 1 回だけ)
// -----------------------------------------------------------------------------

function ai_gm_ensure_room_helpers() {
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
}

// -----------------------------------------------------------------------------
// ルーム XML を読む (Bearer 認証後、トークンの room_id と一致 + 存在チェック)
// -----------------------------------------------------------------------------

function ai_gm_load_room_xml($room_id) {
    $safe_room_id = basename($room_id);
    if ($safe_room_id === '' || $safe_room_id !== $room_id || !preg_match('/^[a-zA-Z0-9_-]+$/', $safe_room_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid room_id');
    }
    $room_dir  = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }
    ai_gm_ensure_room_helpers();
    $xml = autoloadXmlFile($room_file, $mirror);
    if ($xml === false) {
        ai_gm_error(500, 'internal_error', 'Failed to load room data');
    }
    return [$room_dir, $xml];
}

// -----------------------------------------------------------------------------
// 共通: Bearer 認証 + トークン room_id 一致 + レート制限
// -----------------------------------------------------------------------------

function ai_gm_require_read_auth($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');
    return $auth;
}

function ai_gm_scope_has_gm_store(array $auth): bool {
    return in_array('gm_store', $auth['scopes'], true);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/state
// -----------------------------------------------------------------------------

function ai_gm_handle_get_state($room_id) {
    $auth = ai_gm_require_read_auth($room_id);
    [$room_dir, $xml] = ai_gm_load_room_xml($room_id);

    // 参加者リスト (body > participant と login_players の交差)
    $participants = [];
    $login_players_raw = (string)$xml->head->login_players;
    $lp_map = [];
    if ($login_players_raw !== '') {
        foreach (explode('^', $login_players_raw) as $rec) {
            $parts = explode('|', $rec);
            if (!empty($parts[0])) {
                $lp_map[$parts[0]] = [
                    'last_active_at' => isset($parts[1]) ? date('c', (int)$parts[1]) : null,
                    'observer_flag'  => isset($parts[2]) ? (int)$parts[2] : 0,
                ];
            }
        }
    }
    if (isset($xml->body->participant)) {
        foreach ($xml->body->participant as $p) {
            $pid = (string)$p->participant_id;
            if ($pid === '') continue;
            $lp = $lp_map[$pid] ?? ['last_active_at' => null, 'observer_flag' => 1];
            $participants[] = [
                'participant_id' => $pid,
                'nickname'       => (string)$p->participant_nm,
                'role'           => ($pid === (string)$xml->head->creator) ? 'host'
                                 : ($lp['observer_flag'] === 1 ? 'observer' : 'player'),
                'online'         => !empty($lp_map[$pid]),
                'last_active_at' => $lp['last_active_at'],
            ];
        }
    }

    // ルーム状態 (meta.sqlite + data.xml)
    $room_row = ai_gm_get_room_row($room_id) ?: [];
    $current_seq = 0;
    try {
        $events = ai_gm_room_db($room_id, 'events');
        $stmt = $events->query('SELECT MAX(seq) FROM events');
        $current_seq = (int)$stmt->fetchColumn();
    } catch (Exception $e) { /* ignore */ }

    // 設定 KV (ホスト可視分のみ、将来の設計上 setting:* は gm_store 経由のみ)
    $settings_public = [];

    ai_gm_json_response(200, [
        'room_id'       => $room_id,
        'room_name'     => (string)$xml->head->name,
        'system'        => (string)$xml->head->game_dicebot,
        'current_seq'   => $current_seq,
        'participants'  => $participants,
        'scene'         => [
            'name'           => null, // 現状実装なし (Phase 3+)
            'background_url' => (string)$xml->head->game_backimage ?: null,
            'bgm'            => [
                'url'     => (string)$xml->head->game_music ?: null,
                'playing' => ((string)$xml->head->game_music_state) === 'play',
            ],
        ],
        'counters'      => [], // ルーム共通カウンター現状なし (character 詳細 API で返す)
        'ai_gm_enabled' => (int)($room_row['ai_gm_enabled'] ?? 0) === 1,
        'ai_gm_paused'  => (int)($room_row['ai_gm_paused']  ?? 0) === 1,
        'settings_public' => $settings_public,
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/messages?since_seq=N&channel=main&limit=200
// -----------------------------------------------------------------------------

function ai_gm_handle_get_messages($room_id) {
    $auth = ai_gm_require_read_auth($room_id);
    [$room_dir, $xml] = ai_gm_load_room_xml($room_id);

    $since_seq = (int)($_GET['since_seq'] ?? 0);
    $channel   = $_GET['channel'] ?? null;
    $limit     = (int)($_GET['limit'] ?? AI_GM_MESSAGES_DEFAULT_LIMIT);
    if ($limit < 1 || $limit > AI_GM_MESSAGES_MAX_LIMIT) {
        $limit = AI_GM_MESSAGES_DEFAULT_LIMIT;
    }

    $valid_channels = ['main' => 1, 'chat' => 2, 'observer' => 3];
    $channel_filter = null;
    if ($channel !== null && isset($valid_channels[$channel])) {
        $channel_filter = $valid_channels[$channel];
    }

    // secret_comment_list.php から秘匿本文を読む (gm_store スコープなら全復元)
    $gm_access = ai_gm_scope_has_gm_store($auth);
    $secret_comments = [];
    if ($gm_access) {
        $secret_file = $room_dir . 'secret_comment_list.php';
        if (file_exists($secret_file)) {
            $log_array = [];
            include $secret_file;
            $secret_comments = $log_array;
        }
    }

    $messages = [];

    // events.sqlite から seq 対応を取る (chat_posted イベントが INSERT されている前提)
    // Phase 1 §1.11 で既存 exe/putcomment.php に events INSERT フックを足す予定なので、
    // 現状は seq 未設定 (null) で返して、Phase 2 で対応
    $seq_by_mid = [];
    try {
        $events = ai_gm_room_db($room_id, 'events');
        $stmt = $events->prepare("SELECT seq, payload FROM events WHERE type = 'chat_posted' ORDER BY seq ASC");
        $stmt->execute();
        foreach ($stmt->fetchAll() as $row) {
            $payload = json_decode($row['payload'], true);
            if (isset($payload['message_id'])) {
                $seq_by_mid[$payload['message_id']] = (int)$row['seq'];
            }
        }
    } catch (Exception $e) { /* ignore */ }

    // SimpleXML の children は iterator_to_array で同一キーで上書きされるため
    // 直接 foreach で処理する (PHP 8.3 で確認済、api_read_handlers.php の重要なバグ修正)
    foreach ($xml->body->content as $c) {
        $mid = (string)$c['id'];
        if ($mid === '') continue;
        $seq = $seq_by_mid[$mid] ?? null;
        if ($since_seq > 0 && $seq !== null && $seq <= $since_seq) continue;

        $ctyp = (int)(string)$c->ctyp;
        if ($channel_filter !== null && $ctyp !== $channel_filter) continue;

        $text_raw = (string)$c->text;
        $visibility = ['kind' => 'public', 'recipients' => []];
        $display_text = $text_raw;

        // 秘匿判定 (プロット pd& / シークレット sd& / ウィスパー @)
        if (preg_match('/^pd&([a-zA-Z0-9]+) (.*)$/s', $text_raw, $m)) {
            $visibility = ['kind' => 'plot', 'recipients' => [$m[1]]];
            $display_text = $gm_access
                ? ($secret_comments[$mid][2] ?? "pd&{$m[1]} ") // 復元
                : "pd&{$m[1]} "; // マスク
        } elseif (preg_match('/^sd&([a-zA-Z0-9]+) (.*)$/s', $text_raw, $m)) {
            $visibility = ['kind' => 'secret', 'recipients' => [$m[1]]];
            $display_text = $gm_access
                ? ($secret_comments[$mid][2] ?? "sd&{$m[1]} ")
                : "sd&{$m[1]} ";
        } elseif (preg_match('/^@([a-zA-Z0-9]+)&([a-zA-Z0-9]+) (.*)$/s', $text_raw, $m)) {
            $visibility = ['kind' => 'whisper', 'recipients' => [$m[1], $m[2]]];
            $display_text = $gm_access
                ? ($secret_comments[$mid][2] ?? "@{$m[1]}&{$m[2]} ")
                : "@{$m[1]}&{$m[2]} ";
        }

        $channel_name = array_search($ctyp, $valid_channels, true) ?: 'main';
        $messages[] = [
            'message_id'  => $mid,
            'seq'         => $seq,
            'channel'     => $channel_name,
            'author'      => [
                'participant_id' => null,
                'character_id'   => null,
                'display_name'   => (string)$c->author,
            ],
            'text'        => $display_text,
            'visibility'  => $visibility,
            'occurred_at' => date('c', (int)(string)$c->date),
        ];
    }

    // limit を末尾で適用 (古い順に並んだまま制限)
    if (count($messages) > $limit) {
        $messages = array_slice($messages, -$limit);
    }

    ai_gm_json_response(200, [
        'messages' => $messages,
        'next_seq' => !empty($messages) ? end($messages)['seq'] : $since_seq,
        'has_more' => false,
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/characters
// -----------------------------------------------------------------------------

function ai_gm_handle_list_characters($room_id) {
    $auth = ai_gm_require_read_auth($room_id);
    [$room_dir, $xml] = ai_gm_load_room_xml($room_id);
    ai_gm_ensure_room_helpers();

    // キャラクター一覧は各プレイヤーディレクトリの characterlist.php から読み取り
    // 既存の Character クラスを使わず、直接ファイルを include する
    $characters = [];
    $player_dirs = glob($room_dir . '*', GLOB_ONLYDIR) ?: [];
    foreach ($player_dirs as $pdir) {
        $owner_id = basename($pdir);
        if (!preg_match('/^[a-zA-Z0-9]+$/', $owner_id)) continue;
        $list_file = $pdir . '/characterlist.php';
        if (!file_exists($list_file)) continue;

        $characterlist_array = [];
        include $list_file;
        if (!is_array($characterlist_array)) continue;
        foreach ($characterlist_array as $char_row) {
            if (!is_array($char_row) || empty($char_row[0])) continue;
            $characters[] = [
                'character_id'          => $char_row[0],
                'owner_participant_id'  => $char_row[1] ?? $owner_id,
                'name'                  => $char_row[2] ?? '',
                'image_url'             => $char_row[4] ?? null,
                'counters'              => [
                    ['name' => 'HP',  'value_numeric' => ai_gm_numeric($char_row[5] ?? ''), 'value_raw' => (string)($char_row[5] ?? '')],
                    ['name' => 'MHP', 'value_numeric' => ai_gm_numeric($char_row[6] ?? ''), 'value_raw' => (string)($char_row[6] ?? '')],
                    ['name' => 'MP',  'value_numeric' => ai_gm_numeric($char_row[7] ?? ''), 'value_raw' => (string)($char_row[7] ?? '')],
                    ['name' => 'MMP', 'value_numeric' => ai_gm_numeric($char_row[8] ?? ''), 'value_raw' => (string)($char_row[8] ?? '')],
                ],
            ];
        }
    }

    ai_gm_json_response(200, ['characters' => $characters]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/characters/{char_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_get_character($room_id, $char_id) {
    $auth = ai_gm_require_read_auth($room_id);
    [$room_dir, $xml] = ai_gm_load_room_xml($room_id);
    ai_gm_ensure_room_helpers();

    $safe_char_id = basename($char_id);
    if ($safe_char_id === '' || $safe_char_id !== $char_id || !preg_match('/^[a-zA-Z0-9_-]+$/', $safe_char_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid character_id');
    }

    // プレイヤーディレクトリを探索
    $char_file = null;
    $owner_id  = null;
    $player_dirs = glob($room_dir . '*', GLOB_ONLYDIR) ?: [];
    foreach ($player_dirs as $pdir) {
        $try = $pdir . '/' . $safe_char_id . '.xml';
        if (file_exists($try)) {
            $char_file = $try;
            $owner_id  = basename($pdir);
            break;
        }
    }
    if ($char_file === null) {
        ai_gm_error(404, 'not_found', 'Character not found');
    }
    $cxml = simplexml_load_file($char_file);
    if ($cxml === false) {
        ai_gm_error(500, 'internal_error', 'Failed to load character XML');
    }

    // タグパース (従来互換の map 形式)
    //   本体由来の <tag> CSV を素直にパース、同名は最後勝ち
    $parsed_tags = [];
    $tag_source = (string)$cxml->tag;
    if ($tag_source !== '') {
        foreach (explode('^', $tag_source) as $rec) {
            $parts = explode('|', $rec);
            if (count($parts) === 2) {
                $parsed_tags[$parts[0]] = $parts[1];
            }
        }
    }

    // タグ詳細 (配列形式、同名/異表記すべて列挙)
    //   詳細 A/B/C を直接スキャンして [名前:値] をすべて拾う (最大ヒット)
    //   正規化キー付きで返却、クライアントが tags_detail.filter(t=>t.normalized==='hp') で全ヒット取得可能
    $tags_detail = [];
    if (function_exists('ai_gm_normalize_tag_name')) {
        foreach (['detail_a', 'detail_b', 'detail_c'] as $f) {
            $text = (string)$cxml->{$f};
            if ($text === '') continue;
            if (preg_match_all('/\[([^\]\r\n:]+):([^\]\r\n]*)\]/u', $text, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[1] as $i => $name_m) {
                    $actual = $name_m[0];
                    $value  = $matches[2][$i][0];
                    $tags_detail[] = [
                        'actual_name' => $actual,
                        'normalized'  => ai_gm_normalize_tag_name($actual),
                        'value'       => $value,
                        'field'       => $f,
                    ];
                }
            }
        }
    }

    // マクロ配列
    $macros = [];
    $macro_source = (string)$cxml->macro;
    if ($macro_source !== '') {
        foreach (explode('^', $macro_source) as $rec) {
            $parts = explode('|', $rec);
            if (count($parts) >= 2) {
                $macros[] = ['name' => $parts[0], 'command' => $parts[1]];
            }
        }
    }

    $hp_raw  = (string)$cxml->char_hp;
    $mhp_raw = (string)$cxml->char_mhp;
    $mp_raw  = (string)$cxml->char_mp;
    $mmp_raw = (string)$cxml->char_mmp;

    ai_gm_json_response(200, [
        'character_id'         => $safe_char_id,
        'owner_participant_id' => $owner_id,
        'name'                 => (string)$cxml->char_name,
        'image_url'            => (string)$cxml->char_image ?: null,
        'counters' => [
            ['name' => 'HP',  'value_numeric' => ai_gm_numeric($hp_raw),  'value_raw' => $hp_raw],
            ['name' => 'MHP', 'value_numeric' => ai_gm_numeric($mhp_raw), 'value_raw' => $mhp_raw],
            ['name' => 'MP',  'value_numeric' => ai_gm_numeric($mp_raw),  'value_raw' => $mp_raw],
            ['name' => 'MMP', 'value_numeric' => ai_gm_numeric($mmp_raw), 'value_raw' => $mmp_raw],
        ],
        'tags'        => $parsed_tags,   // 従来互換: {name: value} map (本体 <tag> CSV 由来、同名後勝ち)
        'tags_detail' => $tags_detail,   // 全出現を配列で: [{actual_name, normalized, value, field}, ...]
        'macros'      => $macros,
        'raw_detail' => [
            'detail_a' => (string)$cxml->detail_a,
            'detail_b' => (string)$cxml->detail_b,
            'detail_c' => (string)$cxml->detail_c,
            'condition'=> (string)$cxml->char_memo,
        ],
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/board
// -----------------------------------------------------------------------------

function ai_gm_handle_get_board($room_id) {
    $auth = ai_gm_require_read_auth($room_id);
    [$room_dir, $xml] = ai_gm_load_room_xml($room_id);
    $gm_access = ai_gm_scope_has_gm_store($auth);

    // map_data をパース
    $tokens = [];
    $map_data = (string)$xml->head->map_data;
    if ($map_data !== '') {
        foreach (explode('^', $map_data) as $rec) {
            $fields = explode('|', $rec);
            if (count($fields) < 10 || empty($fields[0])) continue;

            $token_id   = $fields[0];
            $is_secret  = (strpos($token_id, 'chesscharOtB') !== false) || (strpos($token_id, 'chessmanOtB') !== false);
            if ($is_secret && !$gm_access) continue; // 秘匿コマは GM のみ

            $tokens[] = [
                'token_id'             => $token_id,
                'character_id'         => null, // 現状 map_data に紐付け情報なし
                'display_name'         => $fields[7] ?: '',
                'image_url'            => $fields[1] ?: null,
                'confirmed_position'   => [
                    'map_id' => 'default',
                    'x'      => (int)$fields[3], // 配列順: y, x, w, h になっている (調査レポート参照)
                    'y'      => (int)$fields[2],
                ],
                'proposed_position'    => null, // 2026-12-29 廃止: 仮置き/確定モデル不採用。将来削除予定、常に null
                'width_px'             => (int)$fields[4],
                'height_px'            => (int)$fields[5],
                'rotation_deg'         => (int)$fields[8],
                'secret'               => $is_secret,
                'visible'              => true,
            ];
        }
    }

    // ボード寸法
    $grid       = (int)((string)$xml->head->game_grid ?: 32);
    $board_w    = (int)((string)$xml->head->game_boardwidth  ?: 17);
    $board_h    = (int)((string)$xml->head->game_boardheight ?: 20);

    ai_gm_json_response(200, [
        'map_id'           => 'default', // 現状 1 ルーム 1 マップ
        'map_image_url'    => (string)$xml->head->game_mapchip ?: null,
        'board_width_px'   => $board_w * $grid,
        'board_height_px'  => $board_h * $grid,
        'grid'             => [
            'px_per_cell'          => $grid,
            'game_unit_per_cell'   => null, // Phase 3 で設定可能に
            'game_unit_name'       => null,
        ],
        'tokens' => $tokens,
    ]);
}

// -----------------------------------------------------------------------------
// ユーティリティ: 文字列→数値 (数値化不能なら null)
// -----------------------------------------------------------------------------

function ai_gm_numeric($raw) {
    if ($raw === '' || $raw === null) return null;
    if (is_numeric($raw)) return $raw + 0;
    return null;
}

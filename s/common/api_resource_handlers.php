<?php
/*========================================================================
Phase 3+: リソース API (サーバ共通リスト)

s/list/ の各ファイルを JSON 化して公開する読取専用 API。
AI GM が `patch_room_config` や `place_token` を呼ぶ際の有効値候補として使う。

ルーム非依存の静的データなので、Bearer read スコープのみチェック (room_id 一致不要)。
HTTP レスポンスに Cache-Control: public, max-age=86400 を付与。

参照: document/ai_gm_integration/13_resources_design.md
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

const AI_GM_RESOURCE_CACHE_TTL = 86400;  // 24h
const AI_GM_RESOURCE_ROOMS_CACHE_TTL = 60; // ルーム一覧は 60 秒

// -----------------------------------------------------------------------------
// 共通: Bearer read 認証 + ルーム非依存
// -----------------------------------------------------------------------------

function ai_gm_require_resource_auth() {
    $auth = ai_gm_require_auth(['read']);
    // ルーム非依存 (room_id チェックなし)
    return $auth;
}

function ai_gm_resource_response($status, array $body) {
    header('Cache-Control: public, max-age=' . AI_GM_RESOURCE_CACHE_TTL);
    ai_gm_json_response($status, $body);
}

function ai_gm_resource_response_rooms($status, array $body) {
    header('Cache-Control: public, max-age=' . AI_GM_RESOURCE_ROOMS_CACHE_TTL);
    ai_gm_json_response($status, $body);
}

// -----------------------------------------------------------------------------
// TXT ファイルパーサ (URL,ラベル 形式、# コメント対応)
//
// @return ['items' => [{url, label}, ...], 'notice' => "..." or null]
// -----------------------------------------------------------------------------

function ai_gm_resource_parse_url_list_txt($path) {
    if (!is_file($path)) return ['items' => [], 'notice' => null];
    $raw = file_get_contents($path);
    if ($raw === false) return ['items' => [], 'notice' => null];
    // BOM 除去
    if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
    $lines = preg_split("/\r\n|\r|\n/", $raw);
    $items = [];
    $notice_parts = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if ($line[0] === '#') {
            // コメント行は著作権注意書き
            $notice_parts[] = ltrim(substr($line, 1));
            continue;
        }
        $pos = strpos($line, ',');
        if ($pos === false) {
            // ラベル無し、URL のみ
            $items[] = ['url' => $line, 'label' => ''];
        } else {
            $url = substr($line, 0, $pos);
            $label = trim(substr($line, $pos + 1));
            $items[] = ['url' => $url, 'label' => $label];
        }
    }
    return [
        'items' => $items,
        'notice' => empty($notice_parts) ? null : implode("\n", $notice_parts),
    ];
}

// -----------------------------------------------------------------------------
// GET /resources/dicebots
// -----------------------------------------------------------------------------

function ai_gm_handle_get_resources_dicebots() {
    ai_gm_require_resource_auth();
    static $cache = null;
    if ($cache === null) {
        $path = DIR_ROOT . 's/list/bac_gamelist.php';
        if (!is_file($path)) {
            ai_gm_error(404, 'not_found', 'リソースファイルが見つかりません');
        }
        // 変数汚染を避けるため関数スコープで include
        $bac_gamelist = (function() use ($path) {
            include $path;
            return isset($bac_gamelist) && is_array($bac_gamelist) ? $bac_gamelist : [];
        })();
        $items = [];
        foreach ($bac_gamelist as $key => $value) {
            if (!is_array($value)) continue;
            $items[] = [
                'key'       => (string)$key,
                'name'      => isset($value[0]) ? (string)$value[0] : '',
                'system_id' => isset($value[2]) ? (string)$value[2] : null,
            ];
        }
        $cache = ['dicebots' => $items, 'total' => count($items)];
    }
    ai_gm_resource_response(200, $cache);
}

// -----------------------------------------------------------------------------
// GET /resources/trpg-systems
// -----------------------------------------------------------------------------

function ai_gm_handle_get_resources_trpg_systems() {
    ai_gm_require_resource_auth();
    static $cache = null;
    if ($cache === null) {
        $path = DIR_ROOT . 's/list/trpg_sys_list.php';
        if (!is_file($path)) {
            ai_gm_error(404, 'not_found', 'リソースファイルが見つかりません');
        }
        $global_trpg_name = (function() use ($path) {
            include $path;
            return isset($global_trpg_name) && is_array($global_trpg_name) ? $global_trpg_name : [];
        })();
        $items = [];
        foreach ($global_trpg_name as $id => $name) {
            $items[] = [
                'id'   => (string)$id,
                'name' => (string)$name,
            ];
        }
        $cache = ['systems' => $items, 'total' => count($items)];
    }
    ai_gm_resource_response(200, $cache);
}

// -----------------------------------------------------------------------------
// GET /resources/backgrounds
// -----------------------------------------------------------------------------

function ai_gm_handle_get_resources_backgrounds() {
    ai_gm_require_resource_auth();
    static $cache = null;
    if ($cache === null) {
        $path = DIR_ROOT . 's/list/backimage_list.txt';
        if (!is_file($path)) {
            ai_gm_error(404, 'not_found', 'リソースファイルが見つかりません');
        }
        $parsed = ai_gm_resource_parse_url_list_txt($path);
        $cache = [
            'items'  => $parsed['items'],
            'total'  => count($parsed['items']),
            'notice' => $parsed['notice'],
        ];
    }
    ai_gm_resource_response(200, $cache);
}

// -----------------------------------------------------------------------------
// GET /resources/music
// -----------------------------------------------------------------------------

function ai_gm_handle_get_resources_music() {
    ai_gm_require_resource_auth();
    static $cache = null;
    if ($cache === null) {
        $path = DIR_ROOT . 's/list/music_list.txt';
        if (!is_file($path)) {
            ai_gm_error(404, 'not_found', 'リソースファイルが見つかりません');
        }
        $parsed = ai_gm_resource_parse_url_list_txt($path);
        $cache = [
            'items'  => $parsed['items'],
            'total'  => count($parsed['items']),
            'notice' => $parsed['notice'],
        ];
    }
    ai_gm_resource_response(200, $cache);
}

// -----------------------------------------------------------------------------
// GET /resources/cardsets
// -----------------------------------------------------------------------------

function ai_gm_handle_get_resources_cardsets() {
    ai_gm_require_resource_auth();
    static $cache = null;
    if ($cache === null) {
        $path = DIR_ROOT . 's/list/cardset_list.txt';
        if (!is_file($path)) {
            ai_gm_error(404, 'not_found', 'リソースファイルが見つかりません');
        }
        $parsed = ai_gm_resource_parse_url_list_txt($path);
        $cache = [
            'items'  => $parsed['items'],
            'total'  => count($parsed['items']),
            'notice' => $parsed['notice'],
        ];
    }
    ai_gm_resource_response(200, $cache);
}

// -----------------------------------------------------------------------------
// GET /resources/chessmen
//
// chessman_list.txt は 9 フィールド CSV:
// image_url, token_id_prefix, group, width_px, height_px, offset_x, offset_y, category, label
// -----------------------------------------------------------------------------

function ai_gm_handle_get_resources_chessmen() {
    ai_gm_require_resource_auth();
    static $cache = null;
    if ($cache === null) {
        $path = DIR_ROOT . 's/list/chessman_list.txt';
        if (!is_file($path)) {
            ai_gm_error(404, 'not_found', 'リソースファイルが見つかりません');
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            ai_gm_error(500, 'internal_error', 'リソースファイル読込失敗');
        }
        if (substr($raw, 0, 3) === "\xEF\xBB\xBF") $raw = substr($raw, 3);
        $lines = preg_split("/\r\n|\r|\n/", $raw);
        $items = [];
        $notice_parts = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if ($line[0] === '#') {
                $notice_parts[] = ltrim(substr($line, 1));
                continue;
            }
            $cols = explode(',', $line);
            if (count($cols) < 9) continue; // 不正行 skip
            $items[] = [
                'image_url'       => $cols[0],
                'token_id_prefix' => $cols[1],
                'group'           => $cols[2],
                'width_px'        => (int)$cols[3],
                'height_px'       => (int)$cols[4],
                'offset_x'        => (int)$cols[5],
                'offset_y'        => (int)$cols[6],
                'category'        => $cols[7],
                'label'           => $cols[8],
            ];
        }
        $cache = [
            'chessmen' => $items,
            'total'    => count($items),
            'notice'   => empty($notice_parts) ? null : implode("\n", $notice_parts),
        ];
    }
    ai_gm_resource_response(200, $cache);
}

// -----------------------------------------------------------------------------
// GET /resources/rooms
//
// 本ルームサーバ上にある全ルームの一覧を返す (ロビー向けと同等の情報、Bearer read)。
// 秘匿: password 平文と creater_ip は常に除外。password_flag のみ返す。
// キャッシュ: 60 秒 (ルームは短周期で更新されるため)。
// -----------------------------------------------------------------------------

function ai_gm_handle_get_resources_rooms() {
    ai_gm_require_resource_auth();

    // classRoomList は class.php、checkPlayerCapacity/checkLoadAvg は function.php
    require_once DIR_ROOT . 's/common/basicfunction.php';
    require_once DIR_ROOT . 's/common/class.php';
    require_once DIR_ROOT . 's/common/function.php';

    $room_list = new classRoomList;
    if (!$room_list->load()) {
        // ルームリスト無し (0 件) は正常系として空配列を返す
        ai_gm_resource_response_rooms(200, [
            'server'           => defined('THIS_DOMAIN') ? THIS_DOMAIN : '',
            'stime'            => time(),
            'load_avg'         => null,
            'num_of_player'    => 0,
            'player_capacity'  => defined('PLAYER_CAPACITY') ? PLAYER_CAPACITY : null,
            'total'            => 0,
            'rooms'            => [],
        ]);
    }

    $num_of_player = 0;
    checkPlayerCapacity($num_of_player);

    $rooms = [];
    foreach ($room_list->room as $r) {
        $rooms[] = [
            'id'              => $r['id']              ?? '',
            'server'          => $r['server']          ?? '',
            'name'            => $r['name']            ?? '',
            'creater'         => $r['creater']         ?? '',
            'password_flag'   => (int)($r['password_flag'] ?? 0),
            'tour_flag'       => (int)($r['tour_flag']     ?? 0),
            'parties'         => (int)($r['parties']       ?? 0),
            'visitors'        => (int)($r['visitors']      ?? 0),
            'dicebot'         => $r['dicebot']         ?? '',
            'created_time'    => (int)($r['created_time']    ?? 0),
            'update_time'     => (int)($r['update_time']     ?? 0),
            'expiration_time' => (int)($r['expiration_time'] ?? 0),
            'ssl_flag'        => (int)($r['ssl_flag']        ?? 0),
        ];
    }

    ai_gm_resource_response_rooms(200, [
        'server'           => defined('THIS_DOMAIN') ? THIS_DOMAIN : '',
        'stime'            => $room_list->stime,
        'load_avg'         => function_exists('checkLoadAvg') ? checkLoadAvg(defined('CPU_CORE') ? CPU_CORE : 1) : null,
        'num_of_player'    => $num_of_player,
        'player_capacity'  => defined('PLAYER_CAPACITY') ? PLAYER_CAPACITY : null,
        'total'            => count($rooms),
        'rooms'            => $rooms,
    ]);
}

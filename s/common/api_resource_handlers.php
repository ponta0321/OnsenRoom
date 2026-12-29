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

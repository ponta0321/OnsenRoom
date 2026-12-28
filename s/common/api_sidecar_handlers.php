<?php
/*========================================================================
Platform API サイドカー JSON 汎用基盤 (Priority High #7)

画像ファイルに紐付くメタデータを「同じディレクトリに同じベース名の .json」
として扱う汎用機構。マップチップ・マップシート・キャラ画像等に将来展開可。

参照設計:
  document/ai_gm_integration/07_sidecar_json_spec.md

新規エンドポイント:
  GET /rooms/{id}/mapchip     ルームの game_mapchip 画像のメタ取得

共通ヘルパ:
  ai_gm_load_sidecar_json($image_path): 画像 path から同名 .json を探して返す
  ai_gm_resolve_mapchip_url($url): URL/パス → ローカルファイル path を解決
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// 共通ヘルパ: サイドカー JSON の発見と読取
// -----------------------------------------------------------------------------

/**
 * 画像ファイル path から、同じディレクトリで同じベース名の .json を探して読む。
 *
 * 例: /path/to/mc_1.png → /path/to/mc_1.json
 *
 * @param string $image_path 画像の絶対 path
 * @return array|null デコード済み JSON (連想配列) or null (無い/失敗)
 */
function ai_gm_load_sidecar_json($image_path) {
    if (!is_string($image_path) || $image_path === '') return null;
    // basename.<ext> → basename.json
    $base = pathinfo($image_path, PATHINFO_FILENAME);
    $dir  = dirname($image_path);
    $json_path = $dir . DIRECTORY_SEPARATOR . $base . '.json';
    if (!is_file($json_path)) return null;
    if (!is_readable($json_path)) return null;
    $size = filesize($json_path);
    if ($size === false || $size > 1048576) return null;  // 1MB 上限
    $raw = file_get_contents($json_path);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    if (!is_array($data)) return null;
    return $data;
}

/**
 * マップチップ (または背景) の URL/相対パス から、ローカルの読取可能 path を解決。
 *
 * 対応ケース:
 *   1) 絶対 URL (https://trpgonsenroom.com/images/mapchip/mc_1.png)
 *      → DIR_ROOT + 'images/mapchip/mc_1.png' に変換 (本ドメインのみ)
 *   2) 絶対 URL (外部 CDN) → null (サイドカー対応外)
 *   3) ルーム相対 (r/n/<room>/uploadimage1xxx) → DIR_ROOT + 'r/n/<room>/...' に変換
 *   4) ローカル path そのまま
 *
 * @return string|null ローカル path or null (解決不能)
 */
function ai_gm_resolve_image_path($url_or_path) {
    if (!is_string($url_or_path) || $url_or_path === '') return null;

    // 絶対 URL のケース
    if (preg_match('#^https?://#', $url_or_path)) {
        $u = parse_url($url_or_path);
        if ($u === false || !isset($u['host']) || !isset($u['path'])) return null;
        // 本ドメイン判定 (URL_ROOT と比較、THIS_DOMAIN も含む)
        $this_host = defined('THIS_DOMAIN') ? THIS_DOMAIN : null;
        if ($this_host !== null && $u['host'] !== $this_host) {
            return null;  // 外部 CDN、サイドカー対応外
        }
        // path が /r/n/... or /images/... 等
        $rel = ltrim($u['path'], '/');
        $full = DIR_ROOT . $rel;
        return is_file($full) ? $full : null;
    }

    // 相対 path (r/n/... 等)
    $rel = ltrim($url_or_path, '/');
    $full = DIR_ROOT . $rel;
    if (is_file($full)) return $full;

    // そのまま絶対 path
    if (is_file($url_or_path)) return $url_or_path;

    return null;
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/mapchip
//
// ルームの game_mapchip (マップチップ素材画像) の URL と、サイドカー JSON メタを
// 1 レスポンスで返す。
//
// game_mapchip が空ならデフォルト (CONST_DEFAULT_URL_MAPCHIP = images/mapchip/mc_1.png)。
//
// レスポンス:
//   {
//     "image_url": "https://.../mc_1.png",
//     "image_path_local": "/home/.../mc_1.png" (サーバ側 path、デバッグ用),
//     "metadata": { ... サイドカー JSON の中身、kind=mapchip ...} or null (サイドカー無し),
//     "source": "room" | "default"  (game_mapchip が設定されていたか)
//   }
// -----------------------------------------------------------------------------

function ai_gm_handle_get_mapchip($room_id) {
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

    $mapchip_url = isset($xml->head->game_mapchip) ? (string)$xml->head->game_mapchip : '';
    $source = 'room';
    if ($mapchip_url === '') {
        $mapchip_url = defined('URL_DEFAULT_MAPCHIP') ? URL_DEFAULT_MAPCHIP : '';
        $source = 'default';
    }
    if ($mapchip_url === '') {
        ai_gm_error(404, 'mapchip_not_configured',
            'No mapchip image configured and no default available');
    }

    $local = ai_gm_resolve_image_path($mapchip_url);
    $metadata = $local !== null ? ai_gm_load_sidecar_json($local) : null;

    ai_gm_json_response(200, [
        'image_url'        => $mapchip_url,
        'image_path_local' => $local,
        'metadata'         => $metadata,
        'source'           => $source,
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/map
//
// ルームの背景画像 (game_backimage) + マップチップ + サイドカー JSON メタ (kind=mapsheet)
// を一括取得。AI GM がルームの地図理解をするためのエントリポイント。
//
// レスポンス:
//   {
//     "board": {
//       "background_url": "https://.../dungeon.png" or null,
//       "background_path_local": "...",
//       "metadata": {kind=mapsheet} or null,
//       "board_width": 25,  // data.xml の game_boardwidth
//       "board_height": 30, // game_boardheight
//       "cell_px": 32       // game_grid
//     },
//     "mapchip": {
//       "image_url": "...",
//       "metadata": {kind=mapchip} or null,
//       "source": "room" | "default"
//     }
//   }
// -----------------------------------------------------------------------------

function ai_gm_handle_get_map($room_id) {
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

    // 背景画像
    $bg_url = isset($xml->head->game_backimage) ? (string)$xml->head->game_backimage : '';
    $bg_local = $bg_url !== '' ? ai_gm_resolve_image_path($bg_url) : null;
    $bg_meta = $bg_local !== null ? ai_gm_load_sidecar_json($bg_local) : null;

    // マップチップ (game_mapchip 未設定なら default)
    $mapchip_url = isset($xml->head->game_mapchip) ? (string)$xml->head->game_mapchip : '';
    $mapchip_source = $mapchip_url !== '' ? 'room' : 'default';
    if ($mapchip_url === '' && defined('URL_DEFAULT_MAPCHIP')) {
        $mapchip_url = URL_DEFAULT_MAPCHIP;
    }
    $mapchip_local = $mapchip_url !== '' ? ai_gm_resolve_image_path($mapchip_url) : null;
    $mapchip_meta = $mapchip_local !== null ? ai_gm_load_sidecar_json($mapchip_local) : null;

    // ボード寸法
    $board_w = (int)((string)$xml->head->game_boardwidth ?: 17);
    $board_h = (int)((string)$xml->head->game_boardheight ?: 20);
    $grid    = (int)((string)$xml->head->game_grid ?: 32);

    ai_gm_json_response(200, [
        'board' => [
            'background_url'        => $bg_url !== '' ? $bg_url : null,
            'background_path_local' => $bg_local,
            'metadata'              => $bg_meta,
            'board_width'           => $board_w,
            'board_height'          => $board_h,
            'cell_px'               => $grid,
        ],
        'mapchip' => [
            'image_url'        => $mapchip_url !== '' ? $mapchip_url : null,
            'image_path_local' => $mapchip_local,
            'metadata'         => $mapchip_meta,
            'source'           => $mapchip_source,
        ],
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/map/cell?x=N&y=M
//
// 指定セル (x, y) が属する regions と、その上にある features を返す。
// マップシート (background サイドカー JSON の kind=mapsheet) を参照。
//
// レスポンス:
//   {
//     "cell": {"x": N, "y": M},
//     "regions": [{id, name, description, ...}],   // そのセルを含む全 region
//     "features": [{id, type, name, locked, ...}], // そのセル上の features
//     "in_bounds": true/false                       // grid_width/height 範囲内か
//   }
//
// マップシートが未設定なら 404 mapsheet_not_available。
// -----------------------------------------------------------------------------

/**
 * region の cells[] または bounds にセル (x, y) が含まれるか判定。
 */
function ai_gm_region_contains(array $region, $x, $y) {
    // cells[] 優先
    if (isset($region['cells']) && is_array($region['cells'])) {
        foreach ($region['cells'] as $pair) {
            if (is_array($pair) && count($pair) >= 2) {
                if ((int)$pair[0] === (int)$x && (int)$pair[1] === (int)$y) return true;
            }
        }
    }
    // bounds (矩形)
    if (isset($region['bounds']) && is_array($region['bounds'])) {
        $b = $region['bounds'];
        $bx = (int)($b['x'] ?? 0);
        $by = (int)($b['y'] ?? 0);
        $bw = (int)($b['w'] ?? 0);
        $bh = (int)($b['h'] ?? 0);
        if ($bw > 0 && $bh > 0) {
            if ($x >= $bx && $x < $bx + $bw && $y >= $by && $y < $by + $bh) return true;
        }
    }
    return false;
}

function ai_gm_handle_get_map_cell($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    if (!isset($_GET['x']) || !isset($_GET['y']) ||
        !is_numeric($_GET['x']) || !is_numeric($_GET['y'])) {
        ai_gm_error(400, 'validation_error', 'x and y query parameters (int) are required');
    }
    $x = (int)$_GET['x'];
    $y = (int)$_GET['y'];
    if ($x < 0 || $y < 0) {
        ai_gm_error(400, 'validation_error', 'x and y must be >= 0');
    }
    if ($x > 999 || $y > 999) {
        ai_gm_error(400, 'validation_error', 'x and y out of reasonable range');
    }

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

    $bg_url = isset($xml->head->game_backimage) ? (string)$xml->head->game_backimage : '';
    if ($bg_url === '') {
        ai_gm_error(404, 'mapsheet_not_available', 'No background image configured for this room');
    }
    $bg_local = ai_gm_resolve_image_path($bg_url);
    if ($bg_local === null) {
        ai_gm_error(404, 'mapsheet_not_available',
            'Background image not accessible for sidecar lookup (external URL?)',
            ['url' => $bg_url]);
    }
    $meta = ai_gm_load_sidecar_json($bg_local);
    if ($meta === null) {
        ai_gm_error(404, 'mapsheet_not_available',
            'No sidecar JSON found for background image',
            ['expected' => preg_replace('/\.[^.]+$/', '.json', basename($bg_local))]);
    }
    if (!isset($meta['kind']) || $meta['kind'] !== 'mapsheet') {
        ai_gm_error(422, 'wrong_sidecar_kind',
            'Sidecar JSON found but kind is not "mapsheet"',
            ['actual_kind' => $meta['kind'] ?? null]);
    }

    // バウンズチェック
    $gw = isset($meta['grid_width']) ? (int)$meta['grid_width'] : 0;
    $gh = isset($meta['grid_height']) ? (int)$meta['grid_height'] : 0;
    $in_bounds = ($gw === 0 || $gh === 0) ? true : ($x < $gw && $y < $gh);

    // regions マッチング
    $matched_regions = [];
    if (isset($meta['regions']) && is_array($meta['regions'])) {
        foreach ($meta['regions'] as $region) {
            if (!is_array($region)) continue;
            if (ai_gm_region_contains($region, $x, $y)) {
                $matched_regions[] = $region;
            }
        }
    }

    // features マッチング
    $matched_features = [];
    if (isset($meta['features']) && is_array($meta['features'])) {
        foreach ($meta['features'] as $feature) {
            if (!is_array($feature) || !isset($feature['cell'])) continue;
            if (is_array($feature['cell']) && count($feature['cell']) >= 2) {
                if ((int)$feature['cell'][0] === $x && (int)$feature['cell'][1] === $y) {
                    $matched_features[] = $feature;
                }
            }
        }
    }

    ai_gm_json_response(200, [
        'cell'      => ['x' => $x, 'y' => $y],
        'in_bounds' => $in_bounds,
        'regions'   => $matched_regions,
        'features'  => $matched_features,
    ]);
}

// -----------------------------------------------------------------------------
// PUT /rooms/{room_id}/sidecar?image=<url_or_path>
//
// 画像に紐付くサイドカー JSON を後付で全置換する (feature.locked 等の状態更新用途)。
// 書込スコープ: write または pl_proxy。
//
// クエリ:
//   image (必須): 対象画像の URL or 相対パス (ai_gm_resolve_image_path で解決)
//
// ボディ (application/json):
//   { "format_version": 1, "kind": "mapsheet", ... }  // 全体を上書き
//   format_version と kind は必須。1MB 上限。
//
// 画像フィールドは実ファイル名で強制上書き (POST /board/background と同じ挙動)。
//
// レスポンス 200:
//   { "metadata_written": "mc_1.json", "bytes": N, "image": "mc_1.png" }
// -----------------------------------------------------------------------------

function ai_gm_handle_put_sidecar($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'PUT', '/rooms/' . $room_id . '/sidecar');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $image_q = isset($_GET['image']) ? (string)$_GET['image'] : '';
    if ($image_q === '') {
        ai_gm_error(400, 'validation_error', 'query param "image" is required');
    }
    if (strlen($image_q) > 1024) {
        ai_gm_error(400, 'validation_error', 'image path too long (max 1024)');
    }

    // 画像パス解決 (ルーム内アップロード画像 or /images/... の共有画像)
    $image_path = ai_gm_resolve_image_path($image_q);
    if ($image_path === null) {
        ai_gm_error(404, 'image_not_found',
            'image not resolvable (not on this domain or file missing)',
            ['image' => $image_q]);
    }

    // セキュリティ: サーバ側で realpath をとって DIR_ROOT 配下か確認
    $real = realpath($image_path);
    $root = realpath(DIR_ROOT);
    if ($real === false || $root === false || strncmp($real, $root, strlen($root)) !== 0) {
        ai_gm_error(403, 'forbidden', 'image path escapes DIR_ROOT');
    }

    // ルーム内画像の場合は所属ルームも検証 (他ルーム画像への書込防止)
    $room_dir_real = realpath(DIR_ROOT . 'r/n/' . $room_id);
    $in_shared = strncmp($real, realpath(DIR_ROOT . 'images') ?: '/__none__', strlen(realpath(DIR_ROOT . 'images') ?: '/__none__')) === 0;
    if (!$in_shared) {
        // ルーム内画像のみ許可。他ルームの画像を触れないようにする
        if ($room_dir_real === false || strncmp($real, $room_dir_real, strlen($room_dir_real)) !== 0) {
            ai_gm_error(403, 'forbidden', 'image not owned by this room');
        }
    }

    // リクエストボディ (全置換 JSON)
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'JSON object body required');
    }
    if (!isset($body['format_version']) || !isset($body['kind'])) {
        ai_gm_error(400, 'validation_error',
            'metadata must contain format_version and kind');
    }

    // image フィールドは実ファイル名で強制上書き (改ざん防止)
    $body['image'] = basename($image_path);

    $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    if ($encoded === false) {
        ai_gm_error(400, 'validation_error', 'JSON encode failed');
    }
    if (strlen($encoded) > 1048576) {
        ai_gm_error(413, 'metadata_too_large',
            'sidecar JSON exceeds 1MB', ['bytes' => strlen($encoded)]);
    }

    // サイドカー path (image と同ディレクトリ・同ベース名)
    $base = pathinfo($image_path, PATHINFO_FILENAME);
    $dir  = dirname($image_path);
    $sidecar_path = $dir . DIRECTORY_SEPARATOR . $base . '.json';

    // 書込は atomic に (tmp → rename)
    $tmp = $sidecar_path . '.tmp' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $encoded) === false) {
        ai_gm_error(500, 'write_failed', 'failed to write sidecar JSON');
    }
    if (!@rename($tmp, $sidecar_path)) {
        @unlink($tmp);
        ai_gm_error(500, 'write_failed', 'failed to finalize sidecar JSON');
    }

    $event_seq = ai_gm_hook_event($room_id, 'sidecar_updated', $actor_info['actor'], [
        'image'            => basename($image_path),
        'sidecar'          => basename($sidecar_path),
        'kind'             => (string)$body['kind'],
        'bytes'            => strlen($encoded),
        'actor_mode'       => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'metadata_written' => basename($sidecar_path),
        'image'            => basename($image_path),
        'bytes'            => strlen($encoded),
        'kind'             => (string)$body['kind'],
        'seq'              => $event_seq,
    ]);
}

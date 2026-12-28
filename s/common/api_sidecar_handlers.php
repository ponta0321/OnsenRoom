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

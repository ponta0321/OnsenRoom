<?php
/*========================================================================
AI GM API v1 エントリポイント

nginx の location /api/v1/ { fastcgi_pass ... } 経由で全リクエストが
本ファイルにルーティングされる。

ルーティングは単純な正規表現マッチ (Phase 1 では最小限、エンドポイント
数が増えたらルータクラスに格上げを検討)。

参照設計書:
  document/ai_gm_integration/01_architecture.md §3
  document/ai_gm_integration/02_openapi.yaml
========================================================================*/

// 共通初期化 (既存ルームと同じ流れで const.php を通す)
// DIR_ROOT, DB_ROOT, AI_GM_RUNTIME_ENABLED 等を定義
require_once __DIR__ . '/../../s/common/const.php';

// AI GM 機能が無効ならすべて 503
if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    http_response_code(503);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode([
        'code' => 'service_unavailable',
        'message' => 'AI GM integration is not enabled on this server'
    ]);
    exit;
}

require_once __DIR__ . '/../../s/common/ai_gm_db.php';
require_once __DIR__ . '/../../s/common/ai_gm_log.php';
require_once __DIR__ . '/../../s/common/api_auth.php';
require_once __DIR__ . '/../../s/common/api_middleware.php';
require_once __DIR__ . '/../../s/common/api_host_auth.php';
require_once __DIR__ . '/../../s/common/api_host_handlers.php';
require_once __DIR__ . '/../../s/common/api_gm_status.php';
require_once __DIR__ . '/../../s/common/api_read_handlers.php';
require_once __DIR__ . '/../../s/common/api_events.php';
require_once __DIR__ . '/../../s/common/api_write_handlers.php';
require_once __DIR__ . '/../../s/common/api_gm_store.php';
require_once __DIR__ . '/../../s/common/api_character_handlers.php';
require_once __DIR__ . '/../../s/common/api_card_handlers.php';
require_once __DIR__ . '/../../s/common/api_sidecar_handlers.php';
require_once __DIR__ . '/../../s/common/api_roll_request_handlers.php';
require_once __DIR__ . '/../../s/common/api_chapter_handlers.php';
require_once __DIR__ . '/../../s/common/api_declaration_handlers.php';
require_once __DIR__ . '/../../s/common/api_initiative_handlers.php';
require_once __DIR__ . '/../../s/common/api_handout_handlers.php';
require_once __DIR__ . '/../../s/common/api_token_handlers.php';
require_once __DIR__ . '/../../s/common/api_safety_handlers.php';
require_once __DIR__ . '/../../s/common/api_board_slot_handlers.php';
require_once __DIR__ . '/../../s/common/api_resource_handlers.php';
require_once __DIR__ . '/../../s/common/api_bootstrap_handlers.php';
require_once __DIR__ . '/../../s/common/ai_gm_event_hook.php';

ai_gm_debug('request.enter', ['method' => $_SERVER['REQUEST_METHOD'] ?? '?', 'uri' => $_SERVER['REQUEST_URI'] ?? '?']);

// -----------------------------------------------------------------------------
// リクエスト情報
// -----------------------------------------------------------------------------

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// REQUEST_URI からクエリを外し、/api/v1 以降だけを取り出す
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$uri = strtok($uri, '?');
$prefix = '/api/v1';
$path = (strpos($uri, $prefix) === 0) ? substr($uri, strlen($prefix)) : $uri;
if ($path === '' || $path === false) $path = '/';

// -----------------------------------------------------------------------------
// ルーティング (Phase 1 では ping と me-ping 的な最小限のみ、
//                §1.15 以降で各 API を追加する)
// -----------------------------------------------------------------------------

try {
    // ping (認証不要、サービス生存確認)
    if ($method === 'GET' && $path === '/ping') {
        ai_gm_json_response(200, [
            'status' => 'ok',
            'time' => date('c'),
            'service' => 'onsenroom-ai-gm-api',
            'version' => defined('APP_VERSION') ? APP_VERSION : null,
        ]);
    }

    // authed-ping (認証テスト用、Bearer を要求。実装の疎通確認で使う。
    // Phase 1 §1.15 以降で正式な GET /rooms/{id}/state 等に置き換わる予定)
    if ($method === 'GET' && $path === '/authed-ping') {
        $auth = ai_gm_require_auth(['read']);
        ai_gm_json_response(200, [
            'status' => 'ok',
            'authenticated_as' => [
                'token_id' => $auth['token_id'],
                'room_id'  => $auth['room_id'],
                'scopes'   => $auth['scopes'],
            ],
            'time' => date('c'),
        ]);
    }

    // ----- Bearer 取得 API (認証不要、自己認証系) -----
    if ($method === 'POST' && $path === '/auth/bootstrap-token') {
        ai_gm_handle_post_bootstrap_token();
    }

    // ----- リソース API (サーバ共通リスト、ルーム非依存、Bearer read のみ) -----
    if ($method === 'GET' && preg_match('#^/resources/([a-z-]+)$#', $path, $m)) {
        switch ($m[1]) {
            case 'dicebots':      ai_gm_handle_get_resources_dicebots(); break;
            case 'trpg-systems':  ai_gm_handle_get_resources_trpg_systems(); break;
            case 'backgrounds':   ai_gm_handle_get_resources_backgrounds(); break;
            case 'music':         ai_gm_handle_get_resources_music(); break;
            case 'chessmen':      ai_gm_handle_get_resources_chessmen(); break;
            case 'cardsets':      ai_gm_handle_get_resources_cardsets(); break;
            case 'rooms':         ai_gm_handle_get_resources_rooms(); break;
        }
    }

    // ----- ホスト専用 (Cookie 認証) -----
    if (preg_match('#^/host/rooms/([^/]+)/enable-ai-gm$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_enable($m[1]);
    }
    if (preg_match('#^/host/rooms/([^/]+)/tokens$#', $path, $m)) {
        if ($method === 'POST') ai_gm_handle_token_issue($m[1]);
        if ($method === 'GET')  ai_gm_handle_token_list($m[1]);
    }
    if (preg_match('#^/host/rooms/([^/]+)/tokens/([^/]+)$#', $path, $m) && $method === 'DELETE') {
        ai_gm_handle_token_revoke($m[1], $m[2]);
    }
    if (preg_match('#^/host/rooms/([^/]+)/gm-pause$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_gm_pause($m[1]);
    }
    if (preg_match('#^/host/rooms/([^/]+)/audit-log$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_audit_log($m[1]);
    }
    // v1.3 2026-12-31: ブロックリスト CRUD
    if (preg_match('#^/host/rooms/([^/]+)/blocks$#', $path, $m)) {
        if ($method === 'GET')  ai_gm_handle_block_list($m[1]);
        if ($method === 'POST') ai_gm_handle_block_add($m[1]);
    }
    if (preg_match('#^/host/rooms/([^/]+)/blocks/([^/]+)/([^/]+)$#', $path, $m) && $method === 'DELETE') {
        // /blocks/{scope}/{value}, scope = ip|pid|app
        ai_gm_handle_block_remove($m[1], $m[2], rawurldecode($m[3]));
    }

    // ----- AI GM 状態 (Bearer 認証、一時停止ホワイトリスト対象) -----
    if (preg_match('#^/rooms/([^/]+)/gm-status$#', $path, $m)) {
        if ($method === 'GET')  ai_gm_handle_get_gm_status($m[1]);
        if ($method === 'POST') ai_gm_handle_post_gm_status($m[1]);
    }

    // ----- 読取 API (Bearer read スコープ) -----
    if (preg_match('#^/rooms/([^/]+)/state$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_state($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/messages$#', $path, $m)) {
        if ($method === 'GET')  ai_gm_handle_get_messages($m[1]);
        if ($method === 'POST') ai_gm_handle_post_message($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/dice$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_dice($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/dice/([^/]+)$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_dice($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/characters/([^/]+)/counters$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_counter($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/characters/([^/]+)/tags$#', $path, $m)) {
        if ($method === 'GET')  ai_gm_handle_get_character_tags($m[1], $m[2]);
        if ($method === 'POST') ai_gm_handle_post_character_tag($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/characters/([^/]+)/detail$#', $path, $m) && $method === 'PATCH') {
        ai_gm_handle_patch_character_detail($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/characters/([^/]+)/stand$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_character_stand($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/characters/([^/]+)/image$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_character_image($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/board/background$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_board_background($m[1]);
    }

    // ----- カード系 (Priority High #5) -----
    if (preg_match('#^/rooms/([^/]+)/decks$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_decks($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/decks/(\d+)/cards$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_deck_cards($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/decks/(\d+)/actions$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_deck_action($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/decks/(\d+)$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_deck($m[1], $m[2]);
    }

    // ----- サイドカー JSON 系 (Priority High #7) -----
    if (preg_match('#^/rooms/([^/]+)/mapchip$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_mapchip($m[1]);
    }
    // /map/cell を /map より前に (cell を含む URL は cell ハンドラへ)
    if (preg_match('#^/rooms/([^/]+)/map/cell$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_map_cell($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/map$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_map($m[1]);
    }
    // PUT /rooms/{id}/sidecar?image=<url> サイドカー JSON の後付書換 (feature.locked 等)
    if (preg_match('#^/rooms/([^/]+)/sidecar$#', $path, $m) && $method === 'PUT') {
        ai_gm_handle_put_sidecar($m[1]);
    }

    // ----- 判定要求 (Phase 3.4) -----
    // 子パス (/answer, /cancel) を先にマッチさせる
    if (preg_match('#^/rooms/([^/]+)/roll-requests/([^/]+)/answer$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_roll_request_answer($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/roll-requests/([^/]+)/cancel$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_roll_request_cancel($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/roll-requests/([^/]+)$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_roll_request($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/roll-requests$#', $path, $m)) {
        if ($method === 'POST') ai_gm_handle_post_roll_request($m[1]);
        if ($method === 'GET')  ai_gm_handle_get_roll_requests($m[1]);
    }

    // ----- 章 (Phase 3.5 軽量場面マーカー) -----
    if (preg_match('#^/rooms/([^/]+)/chapter$#', $path, $m)) {
        if ($method === 'POST')   ai_gm_handle_post_chapter($m[1]);
        if ($method === 'GET')    ai_gm_handle_get_chapter($m[1]);
        if ($method === 'DELETE') ai_gm_handle_delete_chapter($m[1]);
    }

    // ----- 宣言完了 (Phase 3.8) -----
    // 順序注意: /reset-all を /declarations より先にマッチさせる
    if (preg_match('#^/rooms/([^/]+)/declarations/reset-all$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_declarations_reset_all($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/declarations$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_declarations($m[1]);
    }

    // ----- イニシアチブ (Phase 3.7) -----
    // 順序注意: 子パス (/next-turn, /reset, /clear-all, /active, /set) を /initiative より先にマッチ
    if (preg_match('#^/rooms/([^/]+)/initiative/next-turn$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_initiative_next_turn($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/initiative/reset$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_initiative_reset($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/initiative/clear-all$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_initiative_clear_all($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/initiative/active$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_initiative_active($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/initiative/set$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_initiative_set($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/initiative$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_initiative($m[1]);
    }

    // ----- ハンドアウト (Phase 3.6) -----
    // 順序注意: /{ho_id}/reveal → /{ho_id} → コレクション の順でマッチ
    if (preg_match('#^/rooms/([^/]+)/handouts/(ho_[a-f0-9]+)/reveal$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_handout_reveal($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/handouts/(ho_[a-f0-9]+)$#', $path, $m)) {
        if ($method === 'GET')    ai_gm_handle_get_handout($m[1], $m[2]);
        if ($method === 'PATCH')  ai_gm_handle_patch_handout($m[1], $m[2]);
        if ($method === 'DELETE') ai_gm_handle_delete_handout($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/handouts$#', $path, $m)) {
        if ($method === 'POST') ai_gm_handle_post_handout($m[1]);
        if ($method === 'GET')  ai_gm_handle_get_handouts($m[1]);
    }

    // ----- コマ (Phase 3.1) -----
    // 順序注意: /{token_id}/move → /{token_id} → コレクション の順でマッチ
    if (preg_match('#^/rooms/([^/]+)/tokens/([a-zA-Z0-9_-]+)/move$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_token_move($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/tokens/([a-zA-Z0-9_-]+)$#', $path, $m)) {
        if ($method === 'PATCH')  ai_gm_handle_patch_token($m[1], $m[2]);
        if ($method === 'DELETE') ai_gm_handle_delete_token($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/tokens$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_token($m[1]);
    }

    // ----- セーフティ一時停止 (Phase 3.9 Xカード相当) -----
    if (preg_match('#^/rooms/([^/]+)/safety-pause$#', $path, $m)) {
        if ($method === 'GET')    ai_gm_handle_get_safety_pause($m[1]);
        if ($method === 'POST')   ai_gm_handle_post_safety_pause($m[1]);
        if ($method === 'DELETE') ai_gm_handle_delete_safety_pause($m[1]);
    }

    // ----- ボードスロット (既存 /bs /bl のサーバスロット化) -----
    // 順序注意: /{slot_id}/restore → /{slot_id} → コレクション
    if (preg_match('#^/rooms/([^/]+)/board-slots/(slot_(?:default|[a-f0-9]+))/restore$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_post_board_slot_restore($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/board-slots/(slot_(?:default|[a-f0-9]+))$#', $path, $m)) {
        if ($method === 'GET')    ai_gm_handle_get_board_slot($m[1], $m[2]);
        if ($method === 'DELETE') ai_gm_handle_delete_board_slot($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/board-slots$#', $path, $m)) {
        if ($method === 'POST') ai_gm_handle_post_board_slot($m[1]);
        if ($method === 'GET')  ai_gm_handle_get_board_slots($m[1]);
    }

    if (preg_match('#^/rooms/([^/]+)/room-config$#', $path, $m)) {
        if ($method === 'GET')   ai_gm_handle_get_room_config($m[1]);
        if ($method === 'PATCH') ai_gm_handle_patch_room_config($m[1]);
    }

    // ----- gm_store (Bearer gm_store スコープ) -----
    // 順序注意: batch を先にマッチさせる
    if (preg_match('#^/rooms/([^/]+)/gm_store/batch$#', $path, $m) && $method === 'POST') {
        ai_gm_handle_gm_store_batch($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/gm_store/([a-zA-Z0-9:_./\-]+)$#', $path, $m)) {
        if ($method === 'GET')    ai_gm_handle_gm_store_get($m[1], $m[2]);
        if ($method === 'PUT')    ai_gm_handle_gm_store_put($m[1], $m[2]);
        if ($method === 'DELETE') ai_gm_handle_gm_store_delete($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/gm_store$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_gm_store_search($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/settings$#', $path, $m)) {
        if ($method === 'GET') ai_gm_handle_settings_get($m[1]);
        if ($method === 'PUT') ai_gm_handle_settings_put($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/characters$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_list_characters($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/characters/([^/]+)$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_character($m[1], $m[2]);
    }
    if (preg_match('#^/rooms/([^/]+)/board$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_board($m[1]);
    }
    if (preg_match('#^/rooms/([^/]+)/events$#', $path, $m) && $method === 'GET') {
        ai_gm_handle_get_events($m[1]);
    }

    // マッチしなければ 404
    ai_gm_error(404, 'not_found', "Endpoint not found: $method $path");

} catch (PDOException $e) {
    error_log('[AI GM] PDO error on ' . $method . ' ' . $path . ': ' . $e->getMessage());
    ai_gm_error(500, 'internal_error', 'Database error');
} catch (Exception $e) {
    error_log('[AI GM] error on ' . $method . ' ' . $path . ': ' . $e->getMessage());
    ai_gm_error(500, 'internal_error', 'Unexpected error');
}

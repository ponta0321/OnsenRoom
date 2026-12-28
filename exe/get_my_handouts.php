<?php
/*========================================================================
Phase 3.6: 自分の可視範囲のハンドアウト一覧取得 (Cookie セッション認証)

リクエスト: GET /exe/get_my_handouts.php?xml={room_id}
レスポンス:
  {
    "handouts": [
      { "handout_id": "ho_...", "title": "...", "body": "..." | "",
        "recipients": [...], "visibility": "...", "status": "...",
        "pc_slot": N, "tags": [...], "is_for_me": bool, "read_at": "..." | null,
        ... },
      ...
    ],
    "total": N
  }

- フラット権限: ルーム参加者 (Cookie session) なら誰でも呼べる
- サーバ側で可視範囲フィルタ: hidden + 宛先外 の HO は結果に出ない
- 本文 (body) は宛先のみ可視、宛先外には空文字を返す
========================================================================*/

session_start();
require_once __DIR__ . '/../s/common/const.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    http_response_code(503);
    echo json_encode(['code' => 'service_unavailable']);
    exit;
}

$my_principal = $_SESSION['principal_id'] ?? '';
if ($my_principal === '') {
    http_response_code(401);
    echo json_encode(['code' => 'unauthorized']);
    exit;
}

$room_id_raw = $_GET['xml'] ?? '';
$room_id = basename($room_id_raw);
if ($room_id === '' || $room_id !== $room_id_raw || !preg_match('/^[a-zA-Z0-9_-]+$/', $room_id)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error']);
    exit;
}

$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
if (!file_exists($room_dir . 'data.xml')) {
    http_response_code(404);
    echo json_encode(['code' => 'not_found']);
    exit;
}

require_once DIR_ROOT . 's/common/ai_gm_db.php';
require_once DIR_ROOT . 's/common/api_auth.php';   // ai_gm_error (未使用だが既存に合わせる)
require_once DIR_ROOT . 's/common/api_handout_handlers.php';

try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $all = ai_gm_handout_load_all($pdo);
    $out = [];
    foreach ($all as $rec) {
        $p = ai_gm_handout_project_for($rec, $my_principal);
        if ($p !== null) $out[] = $p;
    }
} catch (Throwable $e) {
    error_log('[handout] get_my_handouts failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}

echo json_encode([
    'handouts' => $out,
    'total'    => count($out),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

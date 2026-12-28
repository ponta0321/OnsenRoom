<?php
/*========================================================================
Phase 3.8: 自分の宣言完了状態取得 (Cookie セッション認証)

リクエスト: GET /exe/get_my_declaration.php?xml={room_id}
レスポンス: { "done": bool, "updated_at": ISO8601|null }

- クライアント JS がバッジ色の初期化・復帰時に叩く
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
    echo json_encode(['code' => 'unauthorized', 'message' => 'Session required']);
    exit;
}

$room_id_raw = $_GET['xml'] ?? '';
$room_id = basename($room_id_raw);
if ($room_id === '' || $room_id !== $room_id_raw || !preg_match('/^[a-zA-Z0-9_-]+$/', $room_id)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'Invalid room_id']);
    exit;
}

$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
if (!file_exists($room_dir . 'data.xml')) {
    http_response_code(404);
    echo json_encode(['code' => 'not_found']);
    exit;
}

require_once DIR_ROOT . 's/common/ai_gm_db.php';

try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare('SELECT value_json FROM kv WHERE key = ?');
    $stmt->execute(['declaration:state']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[AI GM] get_my_declaration failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}

$done = false;
$updated_at = null;
if ($row) {
    $v = json_decode($row['value_json'], true);
    if (is_array($v) && isset($v['participants']) && is_array($v['participants'])) {
        if (isset($v['participants'][$my_principal])) {
            $done = !empty($v['participants'][$my_principal]['done']);
            $updated_at = $v['participants'][$my_principal]['done_at'] ?? null;
        }
    } elseif (is_array($v) && isset($v['participants']) && is_object($v['participants'])) {
        $parts = (array)$v['participants'];
        if (isset($parts[$my_principal])) {
            $arr = (array)$parts[$my_principal];
            $done = !empty($arr['done']);
            $updated_at = $arr['done_at'] ?? null;
        }
    }
}

echo json_encode([
    'done'       => $done,
    'updated_at' => $updated_at,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

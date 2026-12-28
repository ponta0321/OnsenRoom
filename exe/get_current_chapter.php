<?php
/*========================================================================
現章 (chapter) 取得 (Phase 3.5 UI バッジ用)

既存 Cookie セッション認証のみ (Bearer 不使用)。
$_SESSION['principal_id'] で本人判定、ルーム参加者であれば見れる (章は全員可視)。

リクエスト: GET /exe/get_current_chapter.php?xml={room_id}

レスポンス: 200 JSON
{
  "chapter": { chapter_id, title, summary, started_at, started_by } | null,
  "version": N
}

- AI GM 無効ルームでは null
- gm_store[chapter:current] を直接クエリ (schema 変更なし)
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
    echo json_encode(['code' => 'not_found', 'message' => 'Room not found']);
    exit;
}

require_once DIR_ROOT . 's/common/ai_gm_db.php';

try {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare('SELECT value_json, version, updated_at FROM kv WHERE key = ?');
    $stmt->execute(['chapter:current']);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[AI GM] get_current_chapter failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}

if (!$row) {
    echo json_encode(['chapter' => null, 'version' => 0]);
    exit;
}

$value = json_decode($row['value_json'], true);
if (!is_array($value)) {
    echo json_encode(['chapter' => null, 'version' => 0]);
    exit;
}

echo json_encode([
    'chapter'    => $value,
    'version'    => (int)$row['version'],
    'updated_at' => $row['updated_at'],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

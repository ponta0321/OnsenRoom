<?php
/*========================================================================
Phase 3.8 (v2): 自分の全キャラの宣言完了状態取得 (Cookie セッション認証)

リクエスト: GET /exe/get_my_declaration.php?xml={room_id}
レスポンス:
  {
    "characters": {
      "<char_id>": { "done": bool, "done_at": ISO8601 }
    }
  }

- 自分 (session principal_id) が所有するキャラのみを返す
- UI はこの応答を元に、キャラ一覧の自キャラ行に done チェックボックスを表示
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

$result = [];
if ($row) {
    $v = json_decode($row['value_json'], true);
    if (is_array($v) && isset($v['characters'])) {
        $chars = is_object($v['characters']) ? (array)$v['characters'] : $v['characters'];
        if (is_array($chars)) {
            foreach ($chars as $cid => $entry) {
                $arr = is_object($entry) ? (array)$entry : (is_array($entry) ? $entry : []);
                $owner = $arr['owner'] ?? null;
                if ($owner === $my_principal) {
                    $result[(string)$cid] = [
                        'done'    => !empty($arr['done']),
                        'done_at' => $arr['done_at'] ?? null,
                    ];
                }
            }
        }
    }
}

echo json_encode([
    'characters' => empty($result) ? (object)[] : $result,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

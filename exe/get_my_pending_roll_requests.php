<?php
/*========================================================================
自分宛の pending 判定要求一覧 (Phase 3.4 UI バッジ用)

既存 Cookie セッションのみで認証。クライアントから渡される principal は
一切信用せず、$_SESSION['principal_id'] を唯一のソースとする。

リクエスト: GET /exe/get_my_pending_roll_requests.php?xml={room_id}
  - xml: ルームID (data.xml のベースディレクトリ名)

レスポンス: 200 JSON
{
  "pending": [
    {
      "req_id": "rrxxxx",
      "label": "敏捷判定",
      "description": "...",
      "command_template": "1d20+{DEX}",
      "target_value": 15,
      "target_character_id": "charxxx" | null,
      "created_at": "ISO8601",
      "created_by": "ai_gm:xxxx"
    }, ...
  ],
  "count": N
}

- 自分向け = target_participant_id が自分、または
  target_character_id が自分の所有キャラ (characterlist.php を参照)
- Bearer は使わない (Cookie セッションのみ)
- status=pending のみ返す
- AI GM 無効ルームでは空配列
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

// ルーム存在チェック (data.xml がなければ無効)
$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
if (!file_exists($room_dir . 'data.xml')) {
    http_response_code(404);
    echo json_encode(['code' => 'not_found', 'message' => 'Room not found']);
    exit;
}

// room DB アクセス前に ai_gm_db.php をロード
require_once DIR_ROOT . 's/common/ai_gm_db.php';

// 自分の持つキャラ ID 一覧 (characterlist.php)
$my_char_ids = [];
$char_list_file = $room_dir . $my_principal . '/characterlist.php';
if (file_exists($char_list_file)) {
    $characterlist_array = [];
    try {
        include $char_list_file;
    } catch (Throwable $e) {
        error_log('[AI GM] characterlist include failed: ' . $e->getMessage());
    }
    foreach ($characterlist_array as $row) {
        if (is_array($row) && isset($row[0])) {
            $my_char_ids[] = (string)$row[0];
        }
    }
}

// pending 要求を取得
$pending = [];
try {
    $db = ai_gm_room_db($room_id, 'history');

    // target_participant_id が自分
    $stmt = $db->prepare(
        'SELECT req_id, label, description, command_template, target_value, '
        . 'target_character_id, created_at, created_by '
        . 'FROM roll_requests WHERE status="pending" AND target_participant_id=? '
        . 'ORDER BY created_at DESC LIMIT 100'
    );
    $stmt->execute([$my_principal]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $pending[$row['req_id']] = $row;
    }

    // target_character_id が自分の所有キャラ
    if (!empty($my_char_ids)) {
        $place = implode(',', array_fill(0, count($my_char_ids), '?'));
        $stmt2 = $db->prepare(
            'SELECT req_id, label, description, command_template, target_value, '
            . 'target_character_id, created_at, created_by '
            . 'FROM roll_requests WHERE status="pending" AND target_character_id IN (' . $place . ') '
            . 'ORDER BY created_at DESC LIMIT 100'
        );
        $stmt2->execute($my_char_ids);
        foreach ($stmt2->fetchAll(PDO::FETCH_ASSOC) as $row) {
            // 重複 (target_participant と character が両方自分指定) は一方にまとめる
            if (!isset($pending[$row['req_id']])) {
                $pending[$row['req_id']] = $row;
            }
        }
    }
} catch (Throwable $e) {
    error_log('[AI GM] get_my_pending_roll_requests failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}

// 整形 (target_value を int or null に、作成日時降順ソート)
$list = [];
foreach ($pending as $row) {
    $list[] = [
        'req_id'              => (string)$row['req_id'],
        'label'               => (string)$row['label'],
        'description'         => $row['description'] === null ? null : (string)$row['description'],
        'command_template'    => $row['command_template'] === null ? null : (string)$row['command_template'],
        'target_value'        => $row['target_value'] === null ? null : (int)$row['target_value'],
        'target_character_id' => $row['target_character_id'] === null ? null : (string)$row['target_character_id'],
        'created_at'          => (string)$row['created_at'],
        'created_by'          => (string)$row['created_by'],
    ];
}
// created_at 降順ソート (SQL でも降順だが重複マージ後に順序崩れる可能性)
usort($list, function ($a, $b) {
    return strcmp($b['created_at'], $a['created_at']);
});

echo json_encode([
    'pending' => $list,
    'count'   => count($list),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

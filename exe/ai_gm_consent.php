<?php
/*========================================================================
AI GM 有効化への PL 同意エンドポイント

既存の Cookie セッション ($_SESSION['principal_id']) で認証。
POST { room_id, consent: "yes" | "no" } を受け、
meta.sqlite.rooms.pl_consents_json を更新。

参照設計書:
  document/ai_gm_integration/01_architecture.md §3.4
  document/ai_gm_integration/05_detailed_specs.md §5.6.6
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

require_once __DIR__ . '/../s/common/ai_gm_db.php';
require_once __DIR__ . '/../s/common/api_auth.php';

// --- 認証 (Cookie セッションのみ、クライアント渡しの principal は無視) ---
$my_principal = $_SESSION['principal_id'] ?? '';
if ($my_principal === '') {
    http_response_code(401);
    echo json_encode(['code' => 'unauthorized', 'message' => 'Session required']);
    exit;
}

// --- 入力 ---
$body = json_decode(file_get_contents('php://input'), true);
if (!is_array($body)) $body = [];

$room_id_raw = $body['room_id'] ?? ($_POST['xml'] ?? '');
$consent     = $body['consent'] ?? ($_POST['consent'] ?? '');

$room_id = basename($room_id_raw);
if ($room_id === '' || $room_id !== $room_id_raw || !preg_match('/^[a-zA-Z0-9_-]+$/', $room_id)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'Invalid room_id']);
    exit;
}
if (!in_array($consent, ['yes', 'no'], true)) {
    http_response_code(400);
    echo json_encode(['code' => 'validation_error', 'message' => 'consent must be yes or no']);
    exit;
}

// --- ルーム在席確認 (login_players に自分が player として居ることを確認) ---
$room_dir = DIR_ROOT . 'r/n/' . $room_id . '/';
$room_file = $room_dir . 'data.xml';
$room_mirror = $room_dir . 'data-mirror.xml';
if (!file_exists($room_file)) {
    http_response_code(404);
    echo json_encode(['code' => 'not_found', 'message' => 'Room not found']);
    exit;
}

$xml = autoloadXmlFile($room_file, $room_mirror);
if ($xml === false) {
    http_response_code(500);
    echo json_encode(['code' => 'internal_error', 'message' => 'Failed to load room']);
    exit;
}

$login_players = (string)$xml->head->login_players;
$is_player = false;
if ($login_players !== '') {
    foreach (explode('^', $login_players) as $rec) {
        $parts = explode('|', $rec);
        if (!empty($parts[0]) && $parts[0] === $my_principal) {
            // observer_flag=1 は見学者で対象外
            if (isset($parts[2]) && (int)$parts[2] !== 1) {
                $is_player = true;
            }
            break;
        }
    }
}
if (!$is_player) {
    http_response_code(403);
    echo json_encode([
        'code' => 'forbidden_scope',
        'message' => 'You are not an active player in this room (observers are not required to consent)'
    ]);
    exit;
}

// --- meta.sqlite.rooms の pl_consents_json を更新 ---
$pdo = ai_gm_meta_db();
$now = date('c');

// rooms 行を存在保証
$ins = $pdo->prepare('INSERT OR IGNORE INTO rooms (room_id, ai_gm_enabled, ai_gm_paused, created_at, updated_at) VALUES (?, 0, 0, ?, ?)');
$ins->execute([$room_id, $now, $now]);

$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('SELECT pl_consents_json, ai_gm_enabled FROM rooms WHERE room_id = ?');
    $stmt->execute([$room_id]);
    $row = $stmt->fetch();
    $consents = ($row && $row['pl_consents_json']) ? json_decode($row['pl_consents_json'], true) : [];
    if (!is_array($consents)) $consents = [];

    $prev = $consents[$my_principal] ?? null;
    $consents[$my_principal] = [
        'status'       => ($consent === 'yes') ? 'agreed' : 'declined',
        'requested_at' => $prev['requested_at'] ?? $now,
        'responded_at' => $now,
    ];

    $up = $pdo->prepare('UPDATE rooms SET pl_consents_json = ?, updated_at = ? WHERE room_id = ?');
    $up->execute([json_encode($consents, JSON_UNESCAPED_UNICODE), $now, $room_id]);

    // declined が入っている間は ai_gm_enabled を 0 に、全員 agreed になったら 1 に
    $all_agreed = true;
    $has_declined = false;
    foreach ($consents as $cid => $c) {
        if (($c['status'] ?? '') === 'declined') $has_declined = true;
        if (!in_array($c['status'] ?? '', ['agreed', 'excluded_by_host'], true)) {
            $all_agreed = false;
        }
    }
    if ($has_declined || !$all_agreed) {
        if ($row && (int)$row['ai_gm_enabled'] === 1) {
            // 新規入室者の declined 等で自動停止 (05 §5.6.6)
            $pdo->prepare('UPDATE rooms SET ai_gm_paused = 1, updated_at = ? WHERE room_id = ?')
                ->execute([$now, $room_id]);
        }
    } elseif ($all_agreed && !$has_declined) {
        $pdo->prepare('UPDATE rooms SET ai_gm_enabled = 1, updated_at = ? WHERE room_id = ?')
            ->execute([$now, $room_id]);
    }

    $pdo->commit();
} catch (Exception $e) {
    $pdo->rollBack();
    error_log('[AI GM] consent transaction failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['code' => 'internal_error']);
    exit;
}

// --- 監査ログ ---
ai_gm_audit_log($room_id, null, 'ai_gm_consent', [
    'principal' => $my_principal,
    'consent'   => $consent,
]);

// --- 応答 ---
$current = ai_gm_get_room_row($room_id);
echo json_encode([
    'ok'             => true,
    'my_status'      => $consents[$my_principal]['status'],
    'ai_gm_enabled'  => (int)($current['ai_gm_enabled'] ?? 0) === 1,
    'ai_gm_paused'   => (int)($current['ai_gm_paused'] ?? 0) === 1,
]);

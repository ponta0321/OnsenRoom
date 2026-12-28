<?php
/*========================================================================
AI GM ホスト専用 API 認証共通処理

ホスト専用 API (/api/v1/host/*) は Bearer ではなく既存の PHP Cookie
セッションで認証する。セッションから principal_id を取り出し、
対象ルームの data.xml の <head><creator> と一致するかで判定。

参照設計書:
  document/ai_gm_integration/01_architecture.md §3.2, §3.8
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

/**
 * 対象ルームのホスト判定。失敗時はレスポンスを返して exit。
 *
 * @param string $room_id
 * @return array ['principal_id' => ..., 'nick_name' => ..., 'room_dir' => ..., 'xml' => SimpleXMLElement]
 */
function ai_gm_require_host($room_id) {
    // 既存のセッション運用に乗る
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $principal_id = $_SESSION['principal_id'] ?? '';
    if ($principal_id === '') {
        ai_gm_error(401, 'unauthorized', 'Session required (cookie)');
    }

    // room_id サニタイズ
    $safe_room_id = basename($room_id);
    if ($safe_room_id === '' || $safe_room_id !== $room_id || !preg_match('/^[a-zA-Z0-9_-]+$/', $safe_room_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid room_id');
    }

    $room_dir = DIR_ROOT . 'r/n/' . $safe_room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $room_mirror = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }

    // ルーム XML ロード (既存の autoloadXmlFile を使う)
    // 既存バグ対応: autoloadXmlFile は内部で couting() を呼ぶが、他ハンドラから
    // exefunction.php だけ require されて function.php 未ロードな中間状態がありうる。
    // 両方の関数を個別にチェックしてロードする (require_once なので二重ロードは無害)。
    if (!function_exists('autoloadXmlFile')) {
        require_once DIR_ROOT . 's/common/basicfunction.php';
        require_once DIR_ROOT . 's/common/function.php';
        require_once DIR_ROOT . 's/common/exefunction.php';
    }
    if (!function_exists('couting')) {
        require_once DIR_ROOT . 's/common/basicfunction.php';
    }
    $xml = autoloadXmlFile($room_file, $room_mirror);
    if ($xml === false) {
        ai_gm_error(500, 'internal_error', 'Failed to load room data');
    }

    $creator = (string)$xml->head->creator;
    if ($creator === '' || $creator !== $principal_id) {
        ai_gm_error(403, 'forbidden_scope',
            'Only the room host can call this endpoint',
            ['principal_id' => $principal_id, 'is_host' => false]
        );
    }

    return [
        'principal_id' => $principal_id,
        'nick_name'    => $_SESSION['nick_name'] ?? $principal_id,
        'room_dir'     => $room_dir,
        'room_file'    => $room_file,
        'xml'          => $xml,
    ];
}

/**
 * meta.sqlite.rooms に行を upsert (ホスト操作時に初期化される)。
 */
function ai_gm_ensure_room_row($room_id) {
    $pdo = ai_gm_meta_db();
    $now = date('c');
    $stmt = $pdo->prepare('INSERT OR IGNORE INTO rooms (room_id, ai_gm_enabled, ai_gm_paused, created_at, updated_at) VALUES (?, 0, 0, ?, ?)');
    $stmt->execute([$room_id, $now, $now]);
}

/**
 * rooms 1 行取得 (ai_gm_enabled 等)。
 */
function ai_gm_get_room_row($room_id) {
    $pdo = ai_gm_meta_db();
    $stmt = $pdo->prepare('SELECT * FROM rooms WHERE room_id = ?');
    $stmt->execute([$room_id]);
    return $stmt->fetch() ?: null;
}

<?php
/*========================================================================
Phase 3.5: 章 (chapter) 軽量場面マーカー API

AI GM or GM がセッション中にアドリブで「いまの場面」を宣言できる軽量マーカー。
既存のシナリオセット (ss/<sno>.xml) とは別軸 (名称が「シーン」で衝突するため
あえて「章 / chapter」と命名)。全参加者に現章ラベルを可視化するバッジ UI 用。

エンドポイント:
  POST   /rooms/{id}/chapter    現章を宣言 (上書き、chapter_changed イベント)
  GET    /rooms/{id}/chapter    現章取得 (なければ null)
  DELETE /rooms/{id}/chapter    現章クリア (chapter_cleared イベント)

データ保存: gm_store[chapter:current] に JSON を直接 upsert (schema 変更なし)。
書込は write / pl_proxy、取得は read スコープで可。

参照:
  document/ai_gm_integration/02_openapi.yaml /scene (本機能で /chapter に改名)
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

const AI_GM_CHAPTER_KEY = 'chapter:current';

// -----------------------------------------------------------------------------
// gm_store[chapter:current] から現章を取得。無ければ null。
// -----------------------------------------------------------------------------

function ai_gm_chapter_fetch($room_id) {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare('SELECT value_json, version, updated_at FROM kv WHERE key = ?');
    $stmt->execute([AI_GM_CHAPTER_KEY]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $value = json_decode($row['value_json'], true);
    if (!is_array($value)) return null;
    return [
        'value'      => $value,
        'version'    => (int)$row['version'],
        'updated_at' => $row['updated_at'],
    ];
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/chapter
//   body: { title: string(必須), summary?: string }
// -----------------------------------------------------------------------------

function ai_gm_handle_post_chapter($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/chapter');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Invalid JSON body');
    }
    $title = isset($body['title']) ? trim((string)$body['title']) : '';
    if ($title === '') {
        ai_gm_error(400, 'validation_error', 'title is required');
    }
    if (mb_strlen($title) > 100) {
        ai_gm_error(400, 'validation_error', 'title too long (max 100)');
    }
    $summary = isset($body['summary']) ? (string)$body['summary'] : null;
    if ($summary !== null && mb_strlen($summary) > 2000) {
        ai_gm_error(400, 'validation_error', 'summary too long (max 2000)');
    }

    $chapter_id = 'ch' . bin2hex(random_bytes(4));
    $now = date('c');
    $value = [
        'chapter_id' => $chapter_id,
        'title'      => $title,
        'summary'    => $summary,
        'started_at' => $now,
        'started_by' => $actor_info['actor'],
    ];
    $encoded = json_encode($value, JSON_UNESCAPED_UNICODE);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        $stmt = $pdo->prepare('SELECT version FROM kv WHERE key = ?');
        $stmt->execute([AI_GM_CHAPTER_KEY]);
        $cur = $stmt->fetchColumn();
        $exists = $cur !== false;
        $new_version = $exists ? ((int)$cur + 1) : 1;
        if ($exists) {
            $up = $pdo->prepare('UPDATE kv SET value_json=?, tags=NULL, version=?, updated_at=? WHERE key=?');
            $up->execute([$encoded, $new_version, $now, AI_GM_CHAPTER_KEY]);
        } else {
            $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, NULL, ?, ?)');
            $ins->execute([AI_GM_CHAPTER_KEY, $encoded, $new_version, $now]);
        }
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Exception $e) {
        if (!empty($in_tx)) {
            try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) { /* ignore */ }
        }
        throw $e;
    }

    $event_seq = ai_gm_hook_event($room_id, 'chapter_changed', $actor_info['actor'], [
        'chapter_id' => $chapter_id,
        'title'      => $title,
        'summary'    => $summary,
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'chapter'    => $value,
        'version'    => $new_version,
        'seq'        => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/chapter
// -----------------------------------------------------------------------------

function ai_gm_handle_get_chapter($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    $cur = ai_gm_chapter_fetch($room_id);
    if ($cur === null) {
        ai_gm_json_response(200, ['chapter' => null, 'version' => 0]);
    }
    ai_gm_json_response(200, [
        'chapter'    => $cur['value'],
        'version'    => $cur['version'],
        'updated_at' => $cur['updated_at'],
    ]);
}

// -----------------------------------------------------------------------------
// DELETE /rooms/{room_id}/chapter
// -----------------------------------------------------------------------------

function ai_gm_handle_delete_chapter($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'DELETE', '/rooms/' . $room_id . '/chapter');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $del = $pdo->prepare('DELETE FROM kv WHERE key = ?');
    $del->execute([AI_GM_CHAPTER_KEY]);
    $deleted = $del->rowCount() > 0;

    // 既に空ならイベントは発火しない (冪等、ただし応答は 200)
    $event_seq = null;
    if ($deleted) {
        $event_seq = ai_gm_hook_event($room_id, 'chapter_cleared', $actor_info['actor'], [
            'actor_mode' => $actor_info['actor_mode'],
        ]);
    }

    ai_gm_json_response(200, [
        'cleared' => $deleted,
        'seq'     => $event_seq,
    ]);
}

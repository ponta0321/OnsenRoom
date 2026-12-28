<?php
/*========================================================================
Phase 3.6: ハンドアウト (handout) API

GM/シナリオ運用者が PL に配布資料を渡す機能。PC 別個別情報 (FEAR 系 PC1 HO)、
公開配布物 (地図)、段階開示 HO (シノビガミ秘密) を 1 データモデルで扱う。

認可: ルーム参加者 (Cookie) または write/read Bearer。
     編集・削除は作成者に関わらず参加者全員が可能 (フラット権限)。
     サーバ側では「可視性 visibility + 宛先 recipients」のみ強制する。

データ: gm_store[handout:<handout_id>] に 1 レコード JSON を upsert。
        キー一覧は key LIKE 'handout:%' でスキャンする。

エンドポイント:
  POST   /rooms/{id}/handouts                     作成
  GET    /rooms/{id}/handouts                     可視範囲でフィルタされた一覧
  GET    /rooms/{id}/handouts/{ho_id}             詳細 (可視範囲外は 404)
  PATCH  /rooms/{id}/handouts/{ho_id}             部分更新
  DELETE /rooms/{id}/handouts/{ho_id}             削除
  POST   /rooms/{id}/handouts/{ho_id}/reveal      公開/回収

イベント: handout_created / handout_updated / handout_revealed
         handout_read / handout_deleted

参照: document/ai_gm_integration/09_handout_design.md
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

const AI_GM_HANDOUT_KEY_PREFIX = 'handout:';
const AI_GM_HANDOUT_VISIBILITY_SET = ['hidden', 'title_only', 'revealed'];
const AI_GM_HANDOUT_STATUS_SET = ['draft', 'published'];
const AI_GM_HANDOUT_TITLE_MAX = 200;
const AI_GM_HANDOUT_BODY_MAX = 10000;
const AI_GM_HANDOUT_TAG_MAX_LEN = 30;
const AI_GM_HANDOUT_TAG_MAX_COUNT = 10;

// -----------------------------------------------------------------------------
// 内部ヘルパ: handout_id 生成 / バリデーション / 可視性判定
// -----------------------------------------------------------------------------

function ai_gm_handout_new_id() {
    return 'ho_' . bin2hex(random_bytes(4));
}

function ai_gm_handout_key($handout_id) {
    return AI_GM_HANDOUT_KEY_PREFIX . $handout_id;
}

/**
 * 製作者チェック: 編集/削除/公開を許可してよい actor か判定する。
 *
 * ルール:
 *   - Bearer (pl_proxy なし) = AI GM 視点なら無条件 true (シナリオ運営役特権)
 *   - Cookie session: created_by === "user:" + my_principal なら true
 *   - pl_proxy Bearer: created_by === "user:" + issued_by_participant_id なら true
 *   - それ以外は false
 *
 * @param array $record HO レコード
 * @param string $actor "user:xxx" or "ai_gm:xxx" 形式
 * @param bool $is_ai_gm_bearer AI GM 視点 Bearer か (true なら無条件通過)
 * @return bool
 */
function ai_gm_handout_actor_is_creator($record, $actor, $is_ai_gm_bearer) {
    if ($is_ai_gm_bearer) return true;
    $created_by = isset($record['created_by']) ? (string)$record['created_by'] : '';
    if ($created_by === '') return false;
    return $created_by === $actor;
}

/**
 * 配列を受け取り、HO スキーマに正規化して返す。
 * $partial=true なら未指定フィールドは null にせず省略 (PATCH 用)。
 * バリデーション失敗時は ai_gm_error で exit。
 */
function ai_gm_handout_validate($body, $partial = false) {
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', '入力内容に問題があります。ページを再読み込みしてください。');
    }
    $out = [];

    // title
    if (array_key_exists('title', $body)) {
        $title = trim((string)$body['title']);
        if ($title === '') {
            ai_gm_error(400, 'validation_error', 'タイトルを入力してください。');
        }
        if (mb_strlen($title) > AI_GM_HANDOUT_TITLE_MAX) {
            ai_gm_error(400, 'validation_error', 'タイトルは ' . AI_GM_HANDOUT_TITLE_MAX . ' 文字以内にしてください。');
        }
        $out['title'] = $title;
    } elseif (!$partial) {
        ai_gm_error(400, 'validation_error', 'タイトルを入力してください。');
    }

    // body
    if (array_key_exists('body', $body)) {
        $text = (string)$body['body'];
        if (mb_strlen($text) > AI_GM_HANDOUT_BODY_MAX) {
            ai_gm_error(400, 'validation_error', '本文は ' . AI_GM_HANDOUT_BODY_MAX . ' 文字以内にしてください。');
        }
        $out['body'] = $text;
    } elseif (!$partial) {
        $out['body'] = '';
    }

    // recipients: 配列。[] = 全員宛
    if (array_key_exists('recipients', $body)) {
        if (!is_array($body['recipients'])) {
            ai_gm_error(400, 'validation_error', '宛先が正しくありません。');
        }
        $recip = [];
        foreach ($body['recipients'] as $pid) {
            $pid = (string)$pid;
            if ($pid === '' || !preg_match('/^[a-zA-Z0-9]+$/', $pid)) {
                ai_gm_error(400, 'validation_error', '宛先の形式が正しくありません。');
            }
            if (!in_array($pid, $recip, true)) $recip[] = $pid;
        }
        $out['recipients'] = $recip;
    } elseif (!$partial) {
        $out['recipients'] = [];
    }

    // visibility
    if (array_key_exists('visibility', $body)) {
        $vis = (string)$body['visibility'];
        if (!in_array($vis, AI_GM_HANDOUT_VISIBILITY_SET, true)) {
            ai_gm_error(400, 'validation_error', '公開状態の指定が正しくありません。');
        }
        $out['visibility'] = $vis;
    } elseif (!$partial) {
        $out['visibility'] = 'revealed';
    }

    // status
    if (array_key_exists('status', $body)) {
        $st = (string)$body['status'];
        if (!in_array($st, AI_GM_HANDOUT_STATUS_SET, true)) {
            ai_gm_error(400, 'validation_error', '状態の指定が正しくありません。');
        }
        $out['status'] = $st;
    } elseif (!$partial) {
        $out['status'] = 'published';
    }

    // pc_slot
    if (array_key_exists('pc_slot', $body) && $body['pc_slot'] !== null) {
        $slot = $body['pc_slot'];
        if (!is_int($slot) && !ctype_digit((string)$slot)) {
            ai_gm_error(400, 'validation_error', 'PC 番号は整数で指定してください。');
        }
        $slot = (int)$slot;
        if ($slot < 1 || $slot > 20) {
            ai_gm_error(400, 'validation_error', 'PC 番号は 1〜20 の範囲で指定してください。');
        }
        $out['pc_slot'] = $slot;
    } elseif (array_key_exists('pc_slot', $body)) {
        $out['pc_slot'] = null;
    } elseif (!$partial) {
        $out['pc_slot'] = null;
    }

    // tags
    if (array_key_exists('tags', $body)) {
        if (!is_array($body['tags'])) {
            ai_gm_error(400, 'validation_error', 'タグは配列で指定してください。');
        }
        if (count($body['tags']) > AI_GM_HANDOUT_TAG_MAX_COUNT) {
            ai_gm_error(400, 'validation_error', 'タグは最大 ' . AI_GM_HANDOUT_TAG_MAX_COUNT . ' 個までです。');
        }
        $tags = [];
        foreach ($body['tags'] as $t) {
            $t = trim((string)$t);
            if ($t === '') continue;
            if (mb_strlen($t) > AI_GM_HANDOUT_TAG_MAX_LEN) {
                ai_gm_error(400, 'validation_error', '各タグは ' . AI_GM_HANDOUT_TAG_MAX_LEN . ' 文字以内にしてください。');
            }
            if (!in_array($t, $tags, true)) $tags[] = $t;
        }
        $out['tags'] = $tags;
    } elseif (!$partial) {
        $out['tags'] = [];
    }

    // order
    if (array_key_exists('order', $body) && $body['order'] !== null) {
        if (!is_int($body['order']) && !ctype_digit((string)$body['order'])) {
            ai_gm_error(400, 'validation_error', 'order は整数で指定してください。');
        }
        $out['order'] = (int)$body['order'];
    } elseif (!$partial) {
        $out['order'] = 0;
    }

    // scene_id (optional)
    if (array_key_exists('scene_id', $body)) {
        $sid = $body['scene_id'];
        if ($sid !== null && !preg_match('/^[a-zA-Z0-9_-]+$/', (string)$sid)) {
            ai_gm_error(400, 'validation_error', 'scene_id の形式が正しくありません。');
        }
        $out['scene_id'] = $sid === null ? null : (string)$sid;
    } elseif (!$partial) {
        $out['scene_id'] = null;
    }

    return $out;
}

/**
 * HO レコードを me (principal_id) 視点でフィルタ・整形する。
 * - 可視範囲外は null を返す (呼び元でスキップ)
 * - 本文を見せない場合は body を "" にして返す
 * - $me === null または '' の場合は「AI GM 視点 = 全可視」扱い。
 *   (素の Bearer トークンは pl_proxy なしの AI GM 名義で、
 *    シナリオ運営上すべての HO を把握する必要があるため)
 */
function ai_gm_handout_project_for($record, $me) {
    if (!is_array($record)) return null;
    $recipients = $record['recipients'] ?? [];
    $visibility = $record['visibility'] ?? 'revealed';
    $status     = $record['status'] ?? 'published';
    $created_by = $record['created_by'] ?? '';
    // AI GM 視点 ($me が空) は全 HO 可視 + 全本文可視
    $is_ai_gm_view = ($me === null || $me === '');
    $is_creator = (!$is_ai_gm_view) && ($created_by === 'user:' . $me);
    $is_for_all = empty($recipients);
    $is_recipient = $is_ai_gm_view || $is_for_all || in_array($me, $recipients, true);

    // draft は作成者 or AI GM のみ可視
    if ($status === 'draft' && !$is_creator && !$is_ai_gm_view) {
        return null;
    }

    // hidden + 宛先以外 = 不可視 (AI GM 視点は常に可視)
    if ($visibility === 'hidden' && !$is_recipient) {
        return null;
    }

    // body の見せ方: 宛先 (全員宛含む) に本文を見せる、それ以外は空文字
    // revealed + 全員宛 = 全員本文可視
    // revealed + 指定 = 宛先のみ本文可視 (他はタイトルのみ)
    // title_only = 常にタイトルのみ (宛先であっても仕様としては body を見せる)
    //   → title_only の場合、宛先には body を見せる、宛先外には body="" を返す
    $show_body = false;
    if ($is_ai_gm_view) {
        $show_body = true;  // AI GM は全本文可視
    } elseif ($is_for_all && $visibility !== 'hidden') {
        $show_body = ($visibility === 'revealed');
    } elseif ($is_recipient) {
        // 宛先本人には title_only / revealed どちらでも body を見せる
        $show_body = ($visibility !== 'hidden');
    }

    $read_at = null;
    $receipts_arr = is_array($record['read_receipts'] ?? null) ? $record['read_receipts'] : [];
    if (!$is_ai_gm_view && isset($receipts_arr[$me])) {
        $read_at = $receipts_arr[$me];
    }

    $out = [
        'handout_id'     => $record['handout_id'] ?? '',
        'title'          => $record['title'] ?? '',
        'body'           => $show_body ? ($record['body'] ?? '') : '',
        'recipients'     => $recipients,
        'visibility'     => $visibility,
        'status'         => $status,
        'pc_slot'        => $record['pc_slot'] ?? null,
        'attachments'    => $record['attachments'] ?? [],
        'tags'           => $record['tags'] ?? [],
        'scene_id'       => $record['scene_id'] ?? null,
        'order'          => $record['order'] ?? 0,
        'created_by'     => $created_by,
        'last_edited_by' => $record['last_edited_by'] ?? null,
        'revealed_by'    => $record['revealed_by'] ?? null,
        'created_at'     => $record['created_at'] ?? null,
        'updated_at'     => $record['updated_at'] ?? null,
        'revealed_at'    => $record['revealed_at'] ?? null,
        'is_for_me'      => $is_recipient,
        'is_creator'     => $is_creator,
        'read_at'        => $read_at,
        'body_visible'   => $show_body,
    ];
    // AI GM 視点では全員の read_receipts も含める (シナリオ進行の判断材料)
    if ($is_ai_gm_view) {
        $out['read_receipts'] = empty($receipts_arr) ? (object)[] : $receipts_arr;
    }
    return $out;
}

/**
 * gm_store から単一 HO をロード。無ければ null。
 */
function ai_gm_handout_load($pdo, $handout_id) {
    $stmt = $pdo->prepare('SELECT value_json, version, updated_at FROM kv WHERE key = ?');
    $stmt->execute([ai_gm_handout_key($handout_id)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $v = json_decode($row['value_json'], true);
    if (!is_array($v)) return null;
    $v['_version'] = (int)$row['version'];
    $v['_updated_at_row'] = $row['updated_at'];
    return $v;
}

/**
 * gm_store から全 HO 一覧をロード。
 */
function ai_gm_handout_load_all($pdo) {
    $stmt = $pdo->prepare('SELECT key, value_json FROM kv WHERE key LIKE ? ORDER BY key');
    $stmt->execute([AI_GM_HANDOUT_KEY_PREFIX . '%']);
    $out = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $v = json_decode($row['value_json'], true);
        if (is_array($v)) $out[] = $v;
    }
    // order 昇順 → pc_slot 昇順 (null 最後) → created_at 昇順
    usort($out, function($a, $b){
        $oa = $a['order'] ?? 0; $ob = $b['order'] ?? 0;
        if ($oa !== $ob) return $oa <=> $ob;
        $pa = $a['pc_slot'] ?? PHP_INT_MAX;
        $pb = $b['pc_slot'] ?? PHP_INT_MAX;
        if ($pa !== $pb) return $pa <=> $pb;
        return strcmp($a['created_at'] ?? '', $b['created_at'] ?? '');
    });
    return $out;
}

/**
 * HO を gm_store に upsert (version 増分、updated_at 更新)。
 * $record は保存前の最終形 (handout_id, created_at 等が入った状態)。
 */
function ai_gm_handout_save($pdo, $record) {
    $key = ai_gm_handout_key($record['handout_id']);
    // 内部フラグを除去
    unset($record['_version'], $record['_updated_at_row']);
    $encoded = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $now = date('c');
    $stmt = $pdo->prepare('SELECT version FROM kv WHERE key = ?');
    $stmt->execute([$key]);
    $cur = $stmt->fetchColumn();
    $exists = $cur !== false;
    $new_version = $exists ? ((int)$cur + 1) : 1;
    if ($exists) {
        $up = $pdo->prepare('UPDATE kv SET value_json=?, tags=NULL, version=?, updated_at=? WHERE key=?');
        $up->execute([$encoded, $new_version, $now, $key]);
    } else {
        $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, NULL, ?, ?)');
        $ins->execute([$key, $encoded, $new_version, $now]);
    }
    return $new_version;
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/handouts
// -----------------------------------------------------------------------------

function ai_gm_handle_post_handout($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/handouts');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    $data = ai_gm_handout_validate($body, false);

    $now = date('c');
    $handout_id = ai_gm_handout_new_id();
    $record = array_merge($data, [
        'handout_id'     => $handout_id,
        'attachments'    => [],
        'created_by'     => $actor_info['actor'],
        'last_edited_by' => null,
        'revealed_by'    => null,
        'created_at'     => $now,
        'updated_at'     => $now,
        'revealed_at'    => $data['visibility'] === 'revealed' ? $now : null,
        'read_receipts'  => (object)[],
    ]);
    // read_receipts を JSON 格納するため連想配列化
    $record['read_receipts'] = [];

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        ai_gm_handout_save($pdo, $record);
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Exception $e) {
        if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) {} }
        throw $e;
    }

    $event_seq = ai_gm_hook_event($room_id, 'handout_created', $actor_info['actor'], [
        'handout_id' => $handout_id,
        'title'      => $record['title'],
        'recipients' => $record['recipients'],
        'visibility' => $record['visibility'],
        'status'     => $record['status'],
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    // 作成者視点で返す
    $me = $auth['participant_id'] ?? $actor_info['principal_id'] ?? '';
    $projected = ai_gm_handout_project_for($record, $me);
    ai_gm_json_response(201, [
        'handout' => $projected ?: $record,
        'seq'     => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/handouts
// -----------------------------------------------------------------------------

function ai_gm_handle_get_handouts($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    // 参加者視点判定: pl_proxy スコープを含む Bearer のみ参加者視点 (= フィルタ対象)。
    // 素の read/write Bearer (pl_proxy なし) は AI GM 視点扱い (全可視)。
    $is_pl_proxy = is_array($auth['scopes'] ?? null) && in_array('pl_proxy', $auth['scopes'], true);
    $me = $is_pl_proxy ? ($auth['issued_by_participant_id'] ?? '') : '';
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $all = ai_gm_handout_load_all($pdo);
    $out = [];
    foreach ($all as $rec) {
        $p = ai_gm_handout_project_for($rec, $me);
        if ($p !== null) $out[] = $p;
    }
    ai_gm_json_response(200, [
        'handouts' => $out,
        'total'    => count($out),
    ]);
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/handouts/{handout_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_get_handout($room_id, $handout_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');

    if (!preg_match('/^ho_[a-f0-9]+$/', $handout_id)) {
        ai_gm_error(400, 'validation_error', 'handout_id の形式が正しくありません。');
    }

    // 参加者視点判定: pl_proxy スコープを含む Bearer のみ参加者視点 (= フィルタ対象)。
    // 素の read/write Bearer (pl_proxy なし) は AI GM 視点扱い (全可視)。
    $is_pl_proxy = is_array($auth['scopes'] ?? null) && in_array('pl_proxy', $auth['scopes'], true);
    $me = $is_pl_proxy ? ($auth['issued_by_participant_id'] ?? '') : '';
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $rec = ai_gm_handout_load($pdo, $handout_id);
    if (!$rec) ai_gm_error(404, 'not_found', '対象のハンドアウトが見つかりません。');

    $p = ai_gm_handout_project_for($rec, $me);
    if ($p === null) {
        // 可視範囲外は存在ごと秘匿
        ai_gm_error(404, 'not_found', '対象のハンドアウトが見つかりません。');
    }
    ai_gm_json_response(200, ['handout' => $p]);
}

// -----------------------------------------------------------------------------
// PATCH /rooms/{room_id}/handouts/{handout_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_patch_handout($room_id, $handout_id) {
    $auth = ai_gm_require_write_auth($room_id, 'PATCH', '/rooms/' . $room_id . '/handouts/' . $handout_id);
    $actor_info = ai_gm_resolve_actor($auth, null);

    if (!preg_match('/^ho_[a-f0-9]+$/', $handout_id)) {
        ai_gm_error(400, 'validation_error', 'handout_id の形式が正しくありません。');
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    $data = ai_gm_handout_validate($body, true);

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        $rec = ai_gm_handout_load($pdo, $handout_id);
        if (!$rec) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            ai_gm_error(404, 'not_found', '対象のハンドアウトが見つかりません。');
        }
        // 製作者ロック: created_by と actor が一致しない (かつ AI GM 視点でない) 場合は 403
        $is_pl_proxy = is_array($auth['scopes'] ?? null) && in_array('pl_proxy', $auth['scopes'], true);
        $is_ai_gm_bearer = !$is_pl_proxy;
        if (!ai_gm_handout_actor_is_creator($rec, $actor_info['actor'], $is_ai_gm_bearer)) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            ai_gm_error(403, 'forbidden_not_creator', 'このハンドアウトは製作者のみ編集できます。');
        }
        $changed = array_keys($data);
        $now = date('c');
        $new = array_merge($rec, $data);
        $new['last_edited_by'] = $actor_info['actor'];
        $new['updated_at'] = $now;
        // visibility が revealed に変わった瞬間に revealed_at をスタンプ
        if (($rec['visibility'] ?? null) !== 'revealed' && ($new['visibility'] ?? null) === 'revealed') {
            $new['revealed_at'] = $now;
            $new['revealed_by'] = $actor_info['actor'];
        }
        ai_gm_handout_save($pdo, $new);
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Exception $e) {
        if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) {} }
        throw $e;
    }

    $event_seq = ai_gm_hook_event($room_id, 'handout_updated', $actor_info['actor'], [
        'handout_id'     => $handout_id,
        'changed_fields' => $changed,
        'actor_mode'     => $actor_info['actor_mode'],
    ]);

    $me = $auth['participant_id'] ?? $actor_info['principal_id'] ?? '';
    $projected = ai_gm_handout_project_for($new, $me);
    ai_gm_json_response(200, [
        'handout' => $projected ?: $new,
        'seq'     => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// DELETE /rooms/{room_id}/handouts/{handout_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_delete_handout($room_id, $handout_id) {
    $auth = ai_gm_require_write_auth($room_id, 'DELETE', '/rooms/' . $room_id . '/handouts/' . $handout_id);
    $actor_info = ai_gm_resolve_actor($auth, null);

    if (!preg_match('/^ho_[a-f0-9]+$/', $handout_id)) {
        ai_gm_error(400, 'validation_error', 'handout_id の形式が正しくありません。');
    }

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        $rec = ai_gm_handout_load($pdo, $handout_id);
        if (!$rec) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            ai_gm_error(404, 'not_found', '対象のハンドアウトが見つかりません。');
        }
        // 製作者ロック
        $is_pl_proxy = is_array($auth['scopes'] ?? null) && in_array('pl_proxy', $auth['scopes'], true);
        $is_ai_gm_bearer = !$is_pl_proxy;
        if (!ai_gm_handout_actor_is_creator($rec, $actor_info['actor'], $is_ai_gm_bearer)) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            ai_gm_error(403, 'forbidden_not_creator', 'このハンドアウトは製作者のみ削除できます。');
        }
        $del = $pdo->prepare('DELETE FROM kv WHERE key = ?');
        $del->execute([ai_gm_handout_key($handout_id)]);
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Exception $e) {
        if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) {} }
        throw $e;
    }

    $event_seq = ai_gm_hook_event($room_id, 'handout_deleted', $actor_info['actor'], [
        'handout_id' => $handout_id,
        'title'      => $rec['title'] ?? '',
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'deleted'    => true,
        'handout_id' => $handout_id,
        'seq'        => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/handouts/{handout_id}/reveal
//   body: { revealed: bool (default true), recipients?: [...] (追加配信先) }
// -----------------------------------------------------------------------------

function ai_gm_handle_post_handout_reveal($room_id, $handout_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/handouts/' . $handout_id . '/reveal');
    $actor_info = ai_gm_resolve_actor($auth, null);

    if (!preg_match('/^ho_[a-f0-9]+$/', $handout_id)) {
        ai_gm_error(400, 'validation_error', 'handout_id の形式が正しくありません。');
    }

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    $want_revealed = true;
    if (is_array($body) && array_key_exists('revealed', $body)) {
        $want_revealed = !empty($body['revealed']);
    }
    $add_recipients = null;
    if (is_array($body) && isset($body['recipients']) && is_array($body['recipients'])) {
        $add_recipients = [];
        foreach ($body['recipients'] as $pid) {
            $pid = (string)$pid;
            if (preg_match('/^[a-zA-Z0-9]+$/', $pid) && !in_array($pid, $add_recipients, true)) {
                $add_recipients[] = $pid;
            }
        }
    }

    $pdo = ai_gm_room_db($room_id, 'gm_store');
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        $rec = ai_gm_handout_load($pdo, $handout_id);
        if (!$rec) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            ai_gm_error(404, 'not_found', '対象のハンドアウトが見つかりません。');
        }
        // 製作者ロック
        $is_pl_proxy = is_array($auth['scopes'] ?? null) && in_array('pl_proxy', $auth['scopes'], true);
        $is_ai_gm_bearer = !$is_pl_proxy;
        if (!ai_gm_handout_actor_is_creator($rec, $actor_info['actor'], $is_ai_gm_bearer)) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            ai_gm_error(403, 'forbidden_not_creator', 'このハンドアウトは製作者のみ公開/回収できます。');
        }
        $now = date('c');
        $new = $rec;
        $new['visibility'] = $want_revealed ? 'revealed' : 'hidden';
        $new['status'] = 'published';
        $new['updated_at'] = $now;
        if ($want_revealed) {
            $new['revealed_at'] = $now;
            $new['revealed_by'] = $actor_info['actor'];
        }
        if ($add_recipients !== null) {
            $merged = isset($new['recipients']) && is_array($new['recipients']) ? $new['recipients'] : [];
            foreach ($add_recipients as $p) {
                if (!in_array($p, $merged, true)) $merged[] = $p;
            }
            $new['recipients'] = $merged;
        }
        ai_gm_handout_save($pdo, $new);
        $pdo->exec('COMMIT');
        $in_tx = false;
    } catch (Exception $e) {
        if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) {} }
        throw $e;
    }

    $event_seq = ai_gm_hook_event($room_id, 'handout_revealed', $actor_info['actor'], [
        'handout_id' => $handout_id,
        'recipients' => $new['recipients'],
        'visibility' => $new['visibility'],
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    $me = $auth['participant_id'] ?? $actor_info['principal_id'] ?? '';
    $projected = ai_gm_handout_project_for($new, $me);
    ai_gm_json_response(200, [
        'handout' => $projected ?: $new,
        'seq'     => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// 内部 API: 既読記録 (Cookie 版 exe/mark_handout_read.php から呼ばれる)
// Bearer では POST しない (AI GM は代読しない)。
// -----------------------------------------------------------------------------

function ai_gm_handout_mark_read($room_id, $handout_id, $participant_id) {
    if (!preg_match('/^ho_[a-f0-9]+$/', $handout_id)) {
        return ['error' => 'invalid_handout_id'];
    }
    if (!preg_match('/^[a-zA-Z0-9]+$/', $participant_id)) {
        return ['error' => 'invalid_participant_id'];
    }
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $in_tx = true;
        $rec = ai_gm_handout_load($pdo, $handout_id);
        if (!$rec) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            return ['error' => 'not_found'];
        }
        // 可視範囲外 (宛先でなく hidden) なら既読不可
        $proj = ai_gm_handout_project_for($rec, $participant_id);
        if ($proj === null) {
            $pdo->exec('ROLLBACK'); $in_tx = false;
            return ['error' => 'not_found'];
        }
        $now = date('c');
        $receipts = isset($rec['read_receipts']) && is_array($rec['read_receipts']) ? $rec['read_receipts'] : [];
        if (is_object($receipts)) $receipts = (array)$receipts;
        if (!isset($receipts[$participant_id])) {
            $receipts[$participant_id] = $now;
            $rec['read_receipts'] = $receipts;
            ai_gm_handout_save($pdo, $rec);
            $pdo->exec('COMMIT');
            $in_tx = false;
            try {
                ai_gm_hook_event($room_id, 'handout_read', 'user:' . $participant_id, [
                    'handout_id'     => $handout_id,
                    'participant_id' => $participant_id,
                    'read_at'        => $now,
                    'actor_mode'     => 'cookie_session',
                ]);
            } catch (Throwable $e) {
                error_log('[handout] read event hook failed: ' . $e->getMessage());
            }
            return ['read_at' => $now, 'first_read' => true];
        } else {
            $pdo->exec('ROLLBACK'); // 変更なし
            $in_tx = false;
            return ['read_at' => $receipts[$participant_id], 'first_read' => false];
        }
    } catch (Exception $e) {
        if (!empty($in_tx)) { try { $pdo->exec('ROLLBACK'); } catch (Exception $e2) {} }
        throw $e;
    }
}

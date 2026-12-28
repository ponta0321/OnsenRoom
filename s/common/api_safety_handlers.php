<?php
/*========================================================================
Phase 3.9: セーフティ一時停止 (Xカード相当) API

TRPG Xカードの概念をオンセンルームに移植。参加者の心理的安全を担保するため、
誰でも匿名で・理由なく・即座にセッションを一時停止できる仕組み。

匿名性: 発動者 (requested_by) は gm_store 内部には保持するが、API からは返さない。
         発動者本人の UI では「あなたが発動中」を表示するため、
         「am_i_requester」フラグだけを個別 Cookie セッション経由で返す。

連動: 発動時は meta.sqlite の rooms.ai_gm_paused も 1 に set し、
       AI GM API を 503 で停止させる。解除時は 0 に戻す。

参照: document/ai_gm_integration/11_safety_pause_design.md
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

const AI_GM_SAFETY_KEY = 'safety_pause:state';

// -----------------------------------------------------------------------------
// 内部ヘルパ: gm_store から現在状態をロード
// -----------------------------------------------------------------------------

function ai_gm_safety_fetch($room_id) {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $stmt = $pdo->prepare('SELECT value_json, version, updated_at FROM kv WHERE key = ?');
    $stmt->execute([AI_GM_SAFETY_KEY]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return [
            'active'        => false,
            'requested_at'  => null,
            'released_at'   => null,
            'request_count' => 0,
            // 内部用 (API レスポンスには含めない):
            '_requested_by_hint' => null,
            '_version'           => 0,
        ];
    }
    $v = json_decode($row['value_json'], true);
    if (!is_array($v)) $v = [];
    return [
        'active'        => !empty($v['active']),
        'requested_at'  => $v['requested_at'] ?? null,
        'released_at'   => $v['released_at'] ?? null,
        'request_count' => (int)($v['request_count'] ?? 0),
        '_requested_by_hint' => $v['requested_by_hint'] ?? null,
        '_version'           => (int)$row['version'],
    ];
}

/**
 * gm_store に状態保存 (version 自動増分)。
 *
 * @param string $room_id
 * @param array  $state  active/requested_at/released_at/request_count/requested_by_hint
 */
function ai_gm_safety_save($room_id, $state) {
    $pdo = ai_gm_room_db($room_id, 'gm_store');
    $encoded = json_encode([
        'active'             => (bool)$state['active'],
        'requested_at'       => $state['requested_at'],
        'released_at'        => $state['released_at'],
        'request_count'      => (int)$state['request_count'],
        'requested_by_hint'  => $state['requested_by_hint'] ?? null,
    ], JSON_UNESCAPED_UNICODE);
    $now = date('c');
    $stmt = $pdo->prepare('SELECT version FROM kv WHERE key = ?');
    $stmt->execute([AI_GM_SAFETY_KEY]);
    $cur = $stmt->fetchColumn();
    $exists = $cur !== false;
    $new_version = $exists ? ((int)$cur + 1) : 1;
    if ($exists) {
        $up = $pdo->prepare('UPDATE kv SET value_json=?, tags=NULL, version=?, updated_at=? WHERE key=?');
        $up->execute([$encoded, $new_version, $now, AI_GM_SAFETY_KEY]);
    } else {
        $ins = $pdo->prepare('INSERT INTO kv (key, value_json, tags, version, updated_at) VALUES (?, ?, NULL, ?, ?)');
        $ins->execute([AI_GM_SAFETY_KEY, $encoded, $new_version, $now]);
    }
    return $new_version;
}

/**
 * meta.sqlite の rooms.ai_gm_paused を連動 set する。
 */
function ai_gm_safety_set_meta_pause($room_id, $paused) {
    try {
        if (!function_exists('ai_gm_ensure_room_row')) {
            require_once DIR_ROOT . 's/common/api_host_auth.php';
        }
        ai_gm_ensure_room_row($room_id);
        $pdo = ai_gm_meta_db();
        $pdo->prepare('UPDATE rooms SET ai_gm_paused = ?, updated_at = ? WHERE room_id = ?')
            ->execute([$paused ? 1 : 0, date('c'), $room_id]);
    } catch (Throwable $e) {
        error_log('[safety_pause] meta pause sync failed: ' . $e->getMessage());
    }
}

/**
 * API レスポンス用のフィルタ (匿名化)。
 * $me_pid が発動者 hint と一致する場合のみ am_i_requester=true。
 */
function ai_gm_safety_to_json($state, $me_pid = null) {
    $am_i = false;
    if ($state['active'] && $me_pid !== null && $me_pid !== '') {
        $am_i = (!empty($state['_requested_by_hint']) && $state['_requested_by_hint'] === $me_pid);
    }
    return [
        'active'          => $state['active'],
        'requested_at'    => $state['requested_at'],
        'released_at'     => $state['released_at'],
        'request_count'   => $state['request_count'],
        'am_i_requester'  => $am_i,
        'version'         => $state['_version'],
    ];
}

// -----------------------------------------------------------------------------
// 共通: 発動処理 (Cookie/Bearer どちらからも呼べる)
// -----------------------------------------------------------------------------

/**
 * セーフティ発動の本体処理。
 * 既に active なら冪等 (events 発火せず、state も変えない、同じ値を返す)。
 *
 * @param string      $room_id
 * @param string      $actor         "user:xxx" or "ai_gm:xxx"
 * @param string|null $requester_pid 発動者 participant_id (匿名化のため gm_store に hint として保存)
 * @param string      $actor_mode    "cookie_session" / "bearer_ai_gm" / "pl_proxy"
 * @return array      ['state' => ..., 'is_newly_activated' => bool, 'seq' => int|null]
 */
function ai_gm_safety_do_request($room_id, $actor, $requester_pid, $actor_mode) {
    $cur = ai_gm_safety_fetch($room_id);
    if ($cur['active']) {
        // 冪等
        return ['state' => $cur, 'is_newly_activated' => false, 'seq' => null];
    }
    $now = date('c');
    $new_state = [
        'active'             => true,
        'requested_at'       => $now,
        'released_at'        => null,
        'request_count'      => $cur['request_count'] + 1,
        'requested_by_hint'  => $requester_pid,
    ];
    ai_gm_safety_save($room_id, $new_state);
    // meta pause も true に
    ai_gm_safety_set_meta_pause($room_id, true);

    // events: requested_by は含めない (匿名性)
    $seq = ai_gm_hook_event($room_id, 'safety_pause_requested', $actor, [
        'requested_at' => $now,
        'actor_mode'   => $actor_mode,
    ]);
    // 内部用 version 等を取り直す
    $cur = ai_gm_safety_fetch($room_id);
    return ['state' => $cur, 'is_newly_activated' => true, 'seq' => $seq];
}

/**
 * セーフティ解除の本体処理。
 * 既に非 active なら冪等。
 * 権限チェック: $is_host OR hint と $actor_pid が一致する必要あり (bearer_ai_gm_privileged は無条件可)。
 *
 * @param string      $room_id
 * @param string      $actor
 * @param string|null $actor_pid   解除要求者の participant_id (発動者本人判定)
 * @param bool        $is_host     ホスト権限 (ルーム creator == actor_pid)
 * @param bool        $is_ai_gm_privileged  AI GM Bearer 特権 (pl_proxy なし) か
 * @param string      $actor_mode
 * @return array      ['state' => ..., 'is_newly_released' => bool, 'seq' => int|null, 'error' => string|null]
 */
function ai_gm_safety_do_release($room_id, $actor, $actor_pid, $is_host, $is_ai_gm_privileged, $actor_mode) {
    $cur = ai_gm_safety_fetch($room_id);
    if (!$cur['active']) {
        return ['state' => $cur, 'is_newly_released' => false, 'seq' => null, 'error' => null];
    }
    // 権限判定: host / 発動者本人 / AI GM Bearer 特権
    $is_requester = (!empty($cur['_requested_by_hint']) && $actor_pid !== null && $actor_pid !== ''
                     && $cur['_requested_by_hint'] === $actor_pid);
    if (!$is_host && !$is_requester && !$is_ai_gm_privileged) {
        return ['state' => $cur, 'is_newly_released' => false, 'seq' => null, 'error' => 'forbidden_release'];
    }
    $now = date('c');
    $new_state = [
        'active'             => false,
        'requested_at'       => $cur['requested_at'],
        'released_at'        => $now,
        'request_count'      => $cur['request_count'],
        'requested_by_hint'  => null,  // 解除で忘却
    ];
    ai_gm_safety_save($room_id, $new_state);
    ai_gm_safety_set_meta_pause($room_id, false);

    $released_by_role = $is_ai_gm_privileged ? 'ai_gm'
                     : ($is_host ? 'host' : 'requester');
    $seq = ai_gm_hook_event($room_id, 'safety_pause_released', $actor, [
        'released_at'      => $now,
        'released_by_role' => $released_by_role,
        'actor_mode'       => $actor_mode,
    ]);
    $cur = ai_gm_safety_fetch($room_id);
    return ['state' => $cur, 'is_newly_released' => true, 'seq' => $seq, 'error' => null];
}

// -----------------------------------------------------------------------------
// GET /rooms/{room_id}/safety-pause
// -----------------------------------------------------------------------------

function ai_gm_handle_get_safety_pause($room_id) {
    $auth = ai_gm_require_auth(['read']);
    if ($auth['room_id'] !== $room_id) {
        ai_gm_error(403, 'forbidden_scope', 'Token does not belong to this room');
    }
    ai_gm_check_rate_limit($room_id, 'read');
    $state = ai_gm_safety_fetch($room_id);
    // Bearer はラッパ pid を見せても良いが、匿名性のため常に非表示
    ai_gm_json_response(200, ai_gm_safety_to_json($state, null));
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/safety-pause
// -----------------------------------------------------------------------------

function ai_gm_handle_post_safety_pause($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/safety-pause');
    $actor_info = ai_gm_resolve_actor($auth, null);
    // pl_proxy なら requester_pid を hint として使う、それ以外 (素 Bearer = AI GM 自主停止) は null
    $is_pl_proxy = is_array($auth['scopes'] ?? null) && in_array('pl_proxy', $auth['scopes'], true);
    $requester_pid = $is_pl_proxy ? ($auth['issued_by_participant_id'] ?? null) : null;

    $result = ai_gm_safety_do_request($room_id, $actor_info['actor'], $requester_pid, $actor_info['actor_mode']);
    ai_gm_json_response(200, [
        'state' => ai_gm_safety_to_json($result['state'], $requester_pid),
        'is_newly_activated' => $result['is_newly_activated'],
        'seq' => $result['seq'],
    ]);
}

// -----------------------------------------------------------------------------
// DELETE /rooms/{room_id}/safety-pause
// -----------------------------------------------------------------------------

function ai_gm_handle_delete_safety_pause($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'DELETE', '/rooms/' . $room_id . '/safety-pause');
    $actor_info = ai_gm_resolve_actor($auth, null);
    $is_pl_proxy = is_array($auth['scopes'] ?? null) && in_array('pl_proxy', $auth['scopes'], true);
    $is_ai_gm_privileged = !$is_pl_proxy;
    $actor_pid = $is_pl_proxy ? ($auth['issued_by_participant_id'] ?? null) : null;
    // Bearer では host 判定は困難なので false、AI GM 特権で通す
    $result = ai_gm_safety_do_release(
        $room_id, $actor_info['actor'], $actor_pid,
        false, $is_ai_gm_privileged, $actor_info['actor_mode']
    );
    if ($result['error'] === 'forbidden_release') {
        ai_gm_error(403, 'forbidden_release', 'セーフティ解除の権限がありません (発動者本人・ホスト・AI GM のみ可)。');
    }
    ai_gm_json_response(200, [
        'state' => ai_gm_safety_to_json($result['state'], $actor_pid),
        'is_newly_released' => $result['is_newly_released'],
        'seq' => $result['seq'],
    ]);
}

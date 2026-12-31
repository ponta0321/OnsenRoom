<?php
/*========================================================================
Bearer トークン起動取得 API ハンドラ (Q-A009 対応)

- POST /api/v1/auth/bootstrap-token
    ドメイン + ルーム名 + 入室パスワード + principal_id から Bearer トークン発行

認証: 不要 (自己認証系、連携アプリの初回トークン取得経路)
対象: ホスト UI でブラウザ入室済みの利用者 (ルーム製作者本人による自己証明)

設計書:
  document/ai_gm_integration/14_bearer_bootstrap_design.md v1.1
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// レート制限閾値 (§5-2)
const AI_GM_BOOTSTRAP_ROOM_LIMIT = 10; // 直近 1 時間のルーム単位 失敗上限
const AI_GM_BOOTSTRAP_IP_LIMIT   = 20; // 直近 1 時間の IP 単位 失敗上限
const AI_GM_BOOTSTRAP_WINDOW_SEC = 3600;

// -----------------------------------------------------------------------------
// 共通: クライアント IP 取得 (Proxy 考慮せず、REMOTE_ADDR のみ)
// -----------------------------------------------------------------------------

function ai_gm_bootstrap_client_ip() {
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

// -----------------------------------------------------------------------------
// レート制限チェック (§5)
// 失敗回数のみカウント、成功は同一 (room_hash, client_ip) のレコードを DELETE
// -----------------------------------------------------------------------------

function ai_gm_bootstrap_check_rate_limit($room_hash, $client_ip) {
    $pdo = ai_gm_meta_db();

    // GC: 24h 以上古いレコード削除 (ベストエフォート)
    try {
        $pdo->exec("DELETE FROM bootstrap_token_attempts WHERE occurred_at < datetime('now', '-24 hours')");
    } catch (Exception $e) { /* 失敗しても通す */ }

    $window_start = date('c', time() - AI_GM_BOOTSTRAP_WINDOW_SEC);

    // ルーム単位 失敗カウント
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM bootstrap_token_attempts WHERE room_hash = ? AND success = 0 AND occurred_at >= ?");
    $stmt->execute([$room_hash, $window_start]);
    $room_fail_count = (int)$stmt->fetchColumn();
    if ($room_fail_count >= AI_GM_BOOTSTRAP_ROOM_LIMIT) {
        header('Retry-After: ' . AI_GM_BOOTSTRAP_WINDOW_SEC);
        ai_gm_error(429, 'rate_limited',
            'Too many failed attempts for this room',
            [
                'scope'            => 'room',
                'limit_per_hour'   => AI_GM_BOOTSTRAP_ROOM_LIMIT,
                'retry_after_sec'  => AI_GM_BOOTSTRAP_WINDOW_SEC,
                'hint_ja'          => '同じルームへの認証失敗が 1 時間に ' . AI_GM_BOOTSTRAP_ROOM_LIMIT . ' 回に達したため一時的にロック中です。' . AI_GM_BOOTSTRAP_WINDOW_SEC . ' 秒待つか、正しいプレイヤーID + パスワードで 1 度ログイン成功すればカウンタがリセットされます。',
            ]);
    }

    // IP 単位 失敗カウント
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM bootstrap_token_attempts WHERE client_ip = ? AND success = 0 AND occurred_at >= ?");
    $stmt->execute([$client_ip, $window_start]);
    $ip_fail_count = (int)$stmt->fetchColumn();
    if ($ip_fail_count >= AI_GM_BOOTSTRAP_IP_LIMIT) {
        header('Retry-After: ' . AI_GM_BOOTSTRAP_WINDOW_SEC);
        ai_gm_error(429, 'rate_limited',
            'Too many failed attempts from this IP',
            [
                'scope'            => 'ip',
                'limit_per_hour'   => AI_GM_BOOTSTRAP_IP_LIMIT,
                'retry_after_sec'  => AI_GM_BOOTSTRAP_WINDOW_SEC,
                'hint_ja'          => '同じ IP アドレスからの認証失敗が 1 時間に ' . AI_GM_BOOTSTRAP_IP_LIMIT . ' 回に達したため一時的にロック中です。' . AI_GM_BOOTSTRAP_WINDOW_SEC . ' 秒待つか、正しい情報で 1 度ログイン成功すればカウンタがリセットされます。',
            ]);
    }
}

// -----------------------------------------------------------------------------
// 試行結果記録 (失敗時のみ記録、成功時は該当組合せを DELETE でリセット)
// -----------------------------------------------------------------------------

function ai_gm_bootstrap_record_attempt($room_hash, $client_ip, $success) {
    try {
        $pdo = ai_gm_meta_db();
        if ($success) {
            // 成功: 同一 (room_hash, client_ip) の失敗レコードをリセット
            $stmt = $pdo->prepare("DELETE FROM bootstrap_token_attempts WHERE room_hash = ? AND client_ip = ?");
            $stmt->execute([$room_hash, $client_ip]);
        } else {
            // 失敗: 新規レコード (PRIMARY KEY は room_hash+client_ip+occurred_at、micro 秒で衝突回避)
            $now = date('c') . sprintf('.%06d', (int)(microtime(true) * 1000000) % 1000000);
            $stmt = $pdo->prepare("INSERT OR IGNORE INTO bootstrap_token_attempts (room_hash, client_ip, occurred_at, success) VALUES (?, ?, ?, 0)");
            $stmt->execute([$room_hash, $client_ip, $now]);
        }
    } catch (Exception $e) {
        error_log('[AI GM] bootstrap_token_attempts record failed: ' . $e->getMessage());
    }
}

// -----------------------------------------------------------------------------
// POST /api/v1/auth/bootstrap-token
// -----------------------------------------------------------------------------

function ai_gm_handle_post_bootstrap_token() {
    // Step 1: AI_GM_RUNTIME_ENABLED は index.php エントリで既にチェック済

    $client_ip = ai_gm_bootstrap_client_ip();

    // Step 2: リクエストボディパース + バリデーション
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', 'Request body is not a valid JSON object', [
            'field'   => '(body)',
            'hint_ja' => 'リクエストボディが JSON オブジェクトではありません。Content-Type: application/json を指定し、{"room_name":"...","room_password":"...","principal_id":"..."} の形式で送信してください。',
        ]);
    }

    $room_name = isset($body['room_name']) ? (string)$body['room_name'] : '';
    if ($room_name === '' || !preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $room_name)) {
        ai_gm_error(400, 'validation_error', 'Invalid room_name format', [
            'field'       => 'room_name',
            'constraint'  => '^[a-zA-Z0-9_-]{1,64}$ (英数字 + ハイフン + アンダースコア、1〜64 文字)',
            'received'    => $room_name === '' ? '(empty)' : mb_substr($room_name, 0, 32) . (mb_strlen($room_name) > 32 ? '...' : ''),
            'hint_ja'     => 'ルーム名の形式が正しくありません。半角英数字・ハイフン・アンダースコアのみ、1〜64 文字で指定してください。空文字は不可。',
        ]);
    }

    // v1.1: 空文字可 (パスワードなしルームサポート)
    $room_password = array_key_exists('room_password', $body) ? (string)$body['room_password'] : '';
    if ($room_password !== '') {
        if (strlen($room_password) > 128 || !preg_match('/^[0-9a-zA-Z]+$/', $room_password)) {
            ai_gm_error(400, 'validation_error', 'Invalid room_password format', [
                'field'       => 'room_password',
                'constraint'  => '非空時は ^[0-9a-zA-Z]+$ (英数字のみ、1〜128 文字) / パスワードなしルームは空文字 ""',
                'hint_ja'     => 'パスワードは半角英数字 1〜128 文字です。記号は使えません。パスワードなしルームの場合は空文字 "" を送信してください。',
            ]);
        }
    }

    $principal_id = isset($body['principal_id']) ? (string)$body['principal_id'] : '';
    if ($principal_id === '' || !preg_match('/^[a-zA-Z0-9]+$/', $principal_id)) {
        ai_gm_error(400, 'validation_error', 'Invalid principal_id format', [
            'field'       => 'principal_id',
            'constraint'  => '^[a-zA-Z0-9]+$ (英数字のみ)',
            'received'    => $principal_id === '' ? '(empty)' : mb_substr($principal_id, 0, 32),
            'hint_ja'     => 'プレイヤーID の形式が正しくありません。半角英数字のみで指定してください (利用者がブラウザでルームに入室する時に使ったプレイヤーID と同一のもの)。',
        ]);
    }

    // スコープを silent drop で ["read","write","gm_store"] 部分集合にクリップ (§3-3)
    $requested_scopes = isset($body['scopes']) && is_array($body['scopes'])
        ? array_values(array_filter($body['scopes'], 'is_string'))
        : ['read', 'write', 'gm_store'];
    $allowed = ['read', 'write', 'gm_store'];
    $granted_scopes = array_values(array_intersect($allowed, $requested_scopes));
    if (empty($granted_scopes)) {
        ai_gm_error(400, 'validation_error', 'No valid scope specified', [
            'field'        => 'scopes',
            'allowed'      => $allowed,
            'requested'    => $requested_scopes,
            'hint_ja'     => 'scopes には少なくとも 1 つ、read / write / gm_store のいずれかを指定してください。pl_proxy / app はこの API では発行できません (ホスト UI から発行してください)。',
        ]);
    }

    // ttl_hours
    $ttl_hours = isset($body['ttl_hours']) ? (int)$body['ttl_hours'] : (defined('AI_GM_TOKEN_TTL_HOURS') ? AI_GM_TOKEN_TTL_HOURS : 12);
    if ($ttl_hours < 1) $ttl_hours = 12;
    $max_ttl = defined('AI_GM_TOKEN_MAX_TTL_HOURS') ? AI_GM_TOKEN_MAX_TTL_HOURS : 48;
    if ($ttl_hours > $max_ttl) {
        ai_gm_error(400, 'validation_error', "ttl_hours must be <= $max_ttl", [
            'field'       => 'ttl_hours',
            'max_allowed' => $max_ttl,
            'received'    => $ttl_hours,
            'hint_ja'     => "トークン有効期限は最大 $max_ttl 時間までです。長期セッションの場合は期限切れ前にホスト UI から再発行してください。",
        ]);
    }

    // label (アプリ側は 2026-12-31 以降 送らない運用。ユーザー任意メモ用)
    $label = isset($body['label']) ? (string)$body['label'] : null;
    if ($label !== null && mb_strlen($label) > 100) {
        $label = mb_substr($label, 0, 100);
    }

    // app_id (アプリ発行元の一意識別子、v1.3 追加。任意、未指定なら NULL)
    $app_id = isset($body['app_id']) ? (string)$body['app_id'] : null;
    if ($app_id !== null && $app_id !== '') {
        if (!preg_match('/^[A-Za-z0-9_\-.]{1,64}$/', $app_id)) {
            ai_gm_error(400, 'validation_error', 'Invalid app_id format', [
                'field'      => 'app_id',
                'constraint' => '^[A-Za-z0-9_\\-.]{1,64}$ (英数字 + ハイフン + アンダースコア + ドット、1〜64 文字)',
                'received'   => mb_substr($app_id, 0, 32) . (mb_strlen($app_id) > 32 ? '...' : ''),
                'hint_ja'    => 'app_id は英数字・ハイフン・アンダースコア・ドットの組合せで 1〜64 文字 (例: ai-gm-app.v0.0.1、com.example.gmbot)。空文字 or 未指定時は NULL 保存されます。',
            ]);
        }
    } else {
        $app_id = null;
    }

    // Step 3: ルーム解決 + レート制限 (room_hash 必要なので先に md5 を算出してからレート制限)
    $room_hash = md5($room_name);
    ai_gm_bootstrap_check_rate_limit($room_hash, $client_ip);

    // Step 4: ルーム存在チェック (enum 対策、401 統一)
    $room_dir = DIR_ROOT . 'r/n/' . $room_hash . '/';
    $data_xml_path = $room_dir . 'data.xml';
    if (!file_exists($data_xml_path)) {
        ai_gm_bootstrap_record_attempt($room_hash, $client_ip, false);
        ai_gm_audit_log(null, null, 'bootstrap_token_rejected', [
            'client_ip' => $client_ip,
            'room_hash' => $room_hash,
            'principal_id' => $principal_id,
            'failure_reason' => 'room_not_found',
        ]);
        ai_gm_error(401, 'invalid_credentials', 'Room name or password incorrect', [
            'hint_ja'     => 'ルーム名またはパスワードが正しくありません。以下を順に確認してください: (1) ルーム名のタイポ (大文字小文字、ハイフン/アンダースコアの誤り)、(2) パスワードの入力ミス、(3) そのルームが本当にこのサーバ (ドメイン) に存在するか。※セキュリティ上、「ルーム未存在」と「パスワード不一致」を区別しないエラーになっています。',
            'troubleshoot' => [
                '1. ドメイン名が正しいか (trpgonsenroom.com / onsenroom.jis.click 等)',
                '2. ルーム名のタイポがないか (大文字小文字を含めて)',
                '3. パスワードのタイポがないか / パスワードなしルームなら空文字送信',
                '4. そのルームが実在するか (ブラウザから入室できるか)',
            ],
        ]);
    }

    // Step 4.5: ブロックリスト判定 (v1.3 2026-12-31)
    // ホストが設定した IP / principal_id / app_id のいずれかに一致すれば 403 で拒否。
    // audit_log と bootstrap_token_attempts に記録して以後のレート制限対象にも入れる。
    if (file_exists(DIR_ROOT . 's/common/block_list.php')) {
        require_once DIR_ROOT . 's/common/block_list.php';
        $block_hit = block_list_match($room_dir, $client_ip, $principal_id, $app_id);
        if ($block_hit !== false) {
            ai_gm_bootstrap_record_attempt($room_hash, $client_ip, false);
            ai_gm_audit_log($room_hash, null, 'bootstrap_token_rejected', [
                'client_ip'     => $client_ip,
                'principal_id'  => $principal_id,
                'app_id'        => $app_id,
                'failure_reason'=> 'blocked',
                'block_scope'   => $block_hit['scope'],
            ]);
            ai_gm_error(403, 'forbidden_blocked', 'Access is blocked for this room', [
                'hint_ja'    => 'このルームはあなたの IP またはプレイヤーID、またはアプリ (app_id) をブロックしています。ホストに解除を依頼してください。',
                'block_scope'=> $block_hit['scope'], // 'ip' | 'pid' | 'app'
            ]);
        }
    }

    // Step 5: AI GM 有効化チェック
    $pdo_meta = ai_gm_meta_db();
    $stmt = $pdo_meta->prepare('SELECT ai_gm_enabled FROM rooms WHERE room_id = ?');
    $stmt->execute([$room_hash]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['ai_gm_enabled'] !== 1) {
        ai_gm_bootstrap_record_attempt($room_hash, $client_ip, false);
        ai_gm_audit_log($room_hash, null, 'bootstrap_token_rejected', [
            'client_ip' => $client_ip,
            'principal_id' => $principal_id,
            'failure_reason' => 'ai_gm_not_enabled',
        ]);
        ai_gm_error(403, 'ai_gm_not_enabled',
            'AI GM API is not enabled on this room. Enable it via host UI first.', [
                'hint_ja' => 'このルームでは AI GM 連携 API が有効化されていません。ホスト (ルーム作成者) が、ブラウザでそのルームに入室 → 設定ウィンドウ → 「AI GM」タブ → 「AI GM を有効化」ボタンを押してから、本 API を再試行してください。',
                'ui_path' => 'ルーム画面 → 設定アイコン (歯車) → 「AI GM」タブ (ホストのみ表示) → 「AI GM を有効化」',
            ]);
    }

    // Step 6: data.xml 読込 (api_read_handlers.php のヘルパを流用、core.php 経由で class/function をロード)
    if (!function_exists('ai_gm_ensure_room_helpers')) {
        require_once DIR_ROOT . 's/common/api_read_handlers.php';
    }
    ai_gm_ensure_room_helpers();
    $mirror_path = $room_dir . 'data-mirror.xml';
    $xml = autoloadXmlFile($data_xml_path, $mirror_path);
    if ($xml === false) {
        ai_gm_bootstrap_record_attempt($room_hash, $client_ip, false);
        ai_gm_error(500, 'internal_error', 'Failed to load room data', [
            'hint_ja' => 'サーバ側でルーム情報の読込に失敗しました (data.xml の破損の可能性)。時間をおいて再試行しても解決しない場合、サーバ管理者に room_id + 発生時刻を伝えてください。',
            'room_id' => $room_hash,
        ]);
    }

    // 見学専用ルームは書込スコープ要求時のみ拒否
    $tour_flag = (int)($xml->head->tour ?? 0);
    $has_write_scope = in_array('write', $granted_scopes, true) || in_array('gm_store', $granted_scopes, true);
    if ($tour_flag === 1 && $has_write_scope) {
        ai_gm_bootstrap_record_attempt($room_hash, $client_ip, false);
        ai_gm_audit_log($room_hash, null, 'bootstrap_token_rejected', [
            'client_ip' => $client_ip,
            'principal_id' => $principal_id,
            'failure_reason' => 'tour_room_write_denied',
        ]);
        ai_gm_error(423, 'tour_room', 'This is an observer-only room; write scopes not allowed', [
            'hint_ja'          => 'このルームは「見学者専用」設定です。書込系スコープ (write / gm_store) は発行できません。読取だけなら scopes=["read"] を指定して再試行してください。見学者専用設定を変更したい場合はホスト UI で解除してください。',
            'allowed_scopes'   => ['read'],
            'requested_scopes' => $granted_scopes,
        ]);
    }

    // Step 7: パスワード照合 (v1.1: 空文字可)
    // AI GM 有効時は data.xml <password/> が空化され、実パスワードは room_auth.php に退避される (§5.1)。
    // そのため、まず room_auth.php を参照し、なければ data.xml にフォールバックする。
    $xml_password = null;
    if (function_exists('ai_gm_room_auth_load_password')) {
        $xml_password = ai_gm_room_auth_load_password($room_dir);
    } else {
        require_once DIR_ROOT . 's/common/ai_gm_room_auth.php';
        if (function_exists('ai_gm_room_auth_load_password')) {
            $xml_password = ai_gm_room_auth_load_password($room_dir);
        }
    }
    if ($xml_password === null) {
        // AI GM 無効ルーム or room_auth.php 未作成 → data.xml を参照 (従来動作)
        $xml_password = (string)($xml->head->password ?? '');
    }
    if (!hash_equals($xml_password, $room_password)) {
        ai_gm_bootstrap_record_attempt($room_hash, $client_ip, false);
        ai_gm_audit_log($room_hash, null, 'bootstrap_token_rejected', [
            'client_ip' => $client_ip,
            'principal_id' => $principal_id,
            'failure_reason' => 'password_mismatch',
        ]);
        ai_gm_error(401, 'invalid_credentials', 'Room name or password incorrect', [
            'hint_ja'     => 'ルーム名またはパスワードが正しくありません。以下を順に確認してください: (1) ルーム名のタイポ (大文字小文字、ハイフン/アンダースコアの誤り)、(2) パスワードの入力ミス、(3) そのルームが本当にこのサーバ (ドメイン) に存在するか。※セキュリティ上、「ルーム未存在」と「パスワード不一致」を区別しないエラーになっています。',
            'troubleshoot' => [
                '1. ドメイン名が正しいか (trpgonsenroom.com / onsenroom.jis.click 等)',
                '2. ルーム名のタイポがないか (大文字小文字を含めて)',
                '3. パスワードのタイポがないか / パスワードなしルームなら空文字送信',
                '4. そのルームが実在するか (ブラウザから入室できるか)',
            ],
        ]);
    }

    // Step 8: participant 登録チェックは廃止 (v1.2、2026-12-31)
    // 以前は「ブラウザ UI 先行入室を必須」とし data.xml の <participant> に principal_id
    // が無ければ 403 としていたが、下記の理由で撤廃:
    //   1. participant エントリは退室時に saveRoomXmlFile() が積極的にクリアするため、
    //      実運用では「入室して閉じた直後」に消え、常時ブラウザを開いていないと認証できない
    //      状態になっていた (ホストが PC を離れたら AI GM が失効する欠陥)
    //   2. 連携アプリの価値は「人間とは独立に動く」こと。UI 滞在前提は連携として致命的に弱い
    //   3. 認証強度はルーム名 + 入室パスワードで十分 (入室パスワードを知らない第三者は
    //      ブラウザからも入れないため、API 経由でも入れる必要がないと言える)
    // 認証は「ルーム存在 + パスワード一致 + レート制限」のみに依存。
    // (ぽん太＠番頭 決定、2026-12-31。Muse には別途説明書面を発行)

    // Step 10-11: トークン生成 + tokens テーブル INSERT
    $token_id   = bin2hex(random_bytes(16));
    $token      = bin2hex(random_bytes(32));
    $now        = date('c');
    $expires_at = date('c', time() + $ttl_hours * 3600);
    // v1.3 以降: label は任意。未送信 (NULL) の場合は NULL のまま保存し UI 側で app_id を見せる。
    // 旧クライアント互換のため「label 明示送信」なら従来通り保存。
    $final_label = ($label !== null && $label !== '') ? $label : null;

    $stmt = $pdo_meta->prepare('INSERT INTO tokens (token_id, room_id, token, scopes, label, expires_at, created_at, issued_by_participant_id, app_id, issued_client_ip) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute([
        $token_id,
        $room_hash,
        $token,
        implode(',', $granted_scopes),
        $final_label,
        $expires_at,
        $now,
        $principal_id,
        $app_id,
        $client_ip,
    ]);

    // Step 12-13: 監査ログ + 成功試行記録
    ai_gm_audit_log($room_hash, $token_id, 'bootstrap_token_issued', [
        'client_ip'        => $client_ip,
        'principal_id'     => $principal_id,
        'requested_scopes' => $requested_scopes,
        'granted_scopes'   => $granted_scopes,
        'ttl_hours'        => $ttl_hours,
        'label'            => $final_label,
        'app_id'           => $app_id,
        'expires_at'       => $expires_at,
        'has_password'     => $xml_password !== '',
    ]);
    ai_gm_bootstrap_record_attempt($room_hash, $client_ip, true);

    // Step 14: 201 レスポンス
    ai_gm_json_response(201, [
        'token_id'   => $token_id,
        'token'      => $token,
        'room_id'    => $room_hash,
        'scopes'     => $granted_scopes,
        'expires_at' => $expires_at,
        'label'      => $final_label,
        'app_id'     => $app_id,
    ]);
}

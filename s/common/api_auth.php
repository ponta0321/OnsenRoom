<?php
/*========================================================================
AI GM API 認証共通処理

- Authorization: Bearer <token> からトークンを取り出す
- meta.sqlite.tokens から有効性を確認 (未失効・未期限切れ)
- スコープチェック
- last_used_at を更新

本ファイルは AI_GM_RUNTIME_ENABLED=true が前提。
API エントリ (api/v1/index.php) から require される。

参照設計書:
  document/ai_gm_integration/01_architecture.md §3
  document/ai_gm_integration/05_detailed_specs.md §5.6.1
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// JSON レスポンスヘルパー
// -----------------------------------------------------------------------------

function ai_gm_json_response($status_code, $body) {
    http_response_code($status_code);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ai_gm_error($status_code, $code, $message = null, $detail = null) {
    $body = ['code' => $code];
    if ($message !== null) $body['message'] = $message;
    if ($detail !== null)  $body['detail']  = $detail;
    ai_gm_json_response($status_code, $body);
}

// -----------------------------------------------------------------------------
// Bearer トークン取り出し (Authorization ヘッダ / 代替手段)
// -----------------------------------------------------------------------------

function ai_gm_extract_bearer_token() {
    // Apache: getallheaders() が使える環境
    $header = null;
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $header = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        $header = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) {
                $header = $v;
                break;
            }
        }
    }
    if ($header === null) return null;

    if (preg_match('/^Bearer\s+([A-Za-z0-9._\-]+)\s*$/i', $header, $m)) {
        return $m[1];
    }
    return null;
}

// -----------------------------------------------------------------------------
// トークン検証 + 認証情報取得
// -----------------------------------------------------------------------------

/**
 * 必要なスコープを渡し、認証を要求する。
 * 失敗時はレスポンスを返して exit (呼び出し元に戻らない)。
 *
 * @param array $required_scopes 'read', 'write', 'gm_store' のいずれかの配列
 * @return array ['token_id' => ..., 'room_id' => ..., 'scopes' => [...], 'token_record' => [...]]
 */
function ai_gm_require_auth(array $required_scopes = []) {
    $token = ai_gm_extract_bearer_token();
    if ($token === null) {
        if (function_exists('ai_gm_debug')) ai_gm_debug('auth.no_bearer', ['required' => $required_scopes]);
        ai_gm_error(401, 'unauthorized', 'Bearer token required');
    }

    $pdo = ai_gm_meta_db();
    $stmt = $pdo->prepare('SELECT * FROM tokens WHERE token = ? LIMIT 1');
    $stmt->execute([$token]);
    $record = $stmt->fetch();

    if (!$record) {
        if (function_exists('ai_gm_warn')) ai_gm_warn('auth.token_not_found', ['token_head' => substr($token, 0, 8)]);
        ai_gm_error(401, 'unauthorized', 'Token not found');
    }
    if (!empty($record['revoked_at'])) {
        if (function_exists('ai_gm_info')) ai_gm_info('auth.token_revoked', ['token_id' => $record['token_id']]);
        ai_gm_error(401, 'unauthorized', 'Token revoked');
    }
    if (strtotime($record['expires_at']) < time()) {
        if (function_exists('ai_gm_info')) ai_gm_info('auth.token_expired', ['token_id' => $record['token_id']]);
        ai_gm_error(401, 'unauthorized', 'Token expired');
    }

    $granted = array_map('trim', explode(',', $record['scopes']));
    foreach ($required_scopes as $need) {
        if (!in_array($need, $granted, true)) {
            if (function_exists('ai_gm_warn')) ai_gm_warn('auth.scope_insufficient', [
                'token_id' => $record['token_id'], 'required' => $required_scopes, 'granted' => $granted
            ]);
            ai_gm_error(403, 'forbidden_scope',
                "Required scope '$need' not granted",
                ['required' => $required_scopes, 'granted' => $granted]
            );
        }
    }

    if (function_exists('ai_gm_debug')) ai_gm_debug('auth.ok', [
        'token_id' => $record['token_id'], 'room_id' => $record['room_id'], 'scopes' => $granted
    ]);

    // last_used_at 更新 (best effort、失敗しても認証継続)
    try {
        $up = $pdo->prepare('UPDATE tokens SET last_used_at = ? WHERE token_id = ?');
        $up->execute([date('c'), $record['token_id']]);
    } catch (Exception $e) {
        error_log('[AI GM] Failed to update last_used_at: ' . $e->getMessage());
    }

    return [
        'token_id'                  => $record['token_id'],
        'room_id'                   => $record['room_id'],
        'scopes'                    => $granted,
        'issued_by_participant_id'  => isset($record['issued_by_participant_id']) ? $record['issued_by_participant_id'] : null,
        'token_record'              => $record,
    ];
}

/**
 * 既知スコープ一覧 (v4.0 統合後)。
 * - read      読取全般
 * - write     AI GM 名義の書込 (発言・ダイス・カウンター等)
 * - gm_store  GM 専用 KV の書込
 * - pl_proxy  PL 本人名義の書込 (発行者 participant_id を principal として使用)
 * - app       第三者アプリ用 (将来、Phase 4 以降で導入)
 */
function ai_gm_known_scopes() {
    return ['read', 'write', 'gm_store', 'pl_proxy', 'app'];
}

// -----------------------------------------------------------------------------
// 監査ログ書込
// -----------------------------------------------------------------------------

function ai_gm_audit_log($room_id, $token_id, $action, $detail = null) {
    try {
        $pdo = ai_gm_meta_db();
        $stmt = $pdo->prepare('INSERT INTO audit_log (room_id, token_id, occurred_at, action, detail) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([
            $room_id,
            $token_id,
            date('c'),
            $action,
            $detail !== null ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null,
        ]);
    } catch (Exception $e) {
        error_log('[AI GM] Audit log failed: ' . $e->getMessage());
    }
}

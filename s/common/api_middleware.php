<?php
/*========================================================================
AI GM API ミドルウェア

- 一時停止チェック (Muse Q-008 + Muse 指摘 5.4 ホワイトリスト対応)
- レート制限 (簡易、ルーム単位 + バケット単位)
- Idempotency-Key (再送時に前回応答を返す)

参照設計書:
  document/ai_gm_integration/01_architecture.md §9
  document/ai_gm_integration/05_detailed_specs.md §5.4, §5.7.2
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

// -----------------------------------------------------------------------------
// 一時停止チェック (一部エンドポイントはホワイトリストで停止中も許可)
// -----------------------------------------------------------------------------

/**
 * @param string $method   HTTP メソッド (大文字)
 * @param string $path     API パス (/api/v1/rooms/... 以下、クエリ文字列なし)
 * @param string $room_id  対象ルーム
 * @return true if 書込可能、false if 停止中
 */
function ai_gm_is_allowed_while_paused($method, $path) {
    // GET は常時許可
    if ($method === 'GET') return true;

    // POST /gm-status: 停止中の状態報告を許可 (Muse 指摘 Q-008-1)
    if ($method === 'POST' && preg_match('#/rooms/[^/]+/gm-status$#', $path)) return true;

    // ホスト専用 (Cookie 認証) は api_auth 層を通らないので本関数には来ない

    // Phase 3.9: セーフティ一時停止 /safety-pause は停止中も操作許可
    // - DELETE: 解除できないとデッドロック
    // - POST: 冪等なので問題なし
    // - GET: 上記 return true で既に許可済
    if (preg_match('#/rooms/[^/]+/safety-pause$#', $path)) return true;

    // それ以外の書込 (POST/PUT/DELETE) は停止中 NG
    return false;
}

function ai_gm_check_paused($room_id, $method, $path) {
    $pdo = ai_gm_meta_db();
    $stmt = $pdo->prepare('SELECT ai_gm_paused FROM rooms WHERE room_id = ?');
    $stmt->execute([$room_id]);
    $paused = (int)$stmt->fetchColumn();

    if ($paused && !ai_gm_is_allowed_while_paused($method, $path)) {
        ai_gm_error(423, 'gm_paused',
            'AI GM is paused by host. Resume to continue writing.',
            [
                'hint_ja'          => 'このルームの AI GM API 書込は現在一時停止中です。原因は 2 種類: (1) ホストが設定ウィンドウ → AI GM タブ → 「一時停止」トグルを ON にした、(2) 参加者が X カード (セーフティ一時停止) を発動した。読取系 (GET) は停止中も使えます。解除はホスト or 発動者本人の操作で行われます。GET /rooms/{id}/safety-pause で状態確認可。',
                'allowed_methods'  => 'GET 全般 / POST gm-status / GET|POST|DELETE safety-pause はホワイトリスト対象 (停止中も可)',
            ]
        );
    }
}

// -----------------------------------------------------------------------------
// レート制限 (ルーム単位、簡易、1 秒窓)
// -----------------------------------------------------------------------------

/**
 * @param string $room_id
 * @param string $bucket 'read' or 'write'
 */
function ai_gm_check_rate_limit($room_id, $bucket) {
    $limit_per_sec = ($bucket === 'write')
        ? AI_GM_RATE_WRITE_PER_SEC
        : AI_GM_RATE_READ_PER_SEC;

    $now = time();
    $window_start = date('c', $now);

    $pdo = ai_gm_meta_db();

    // 古いレコードを掃除 (5 秒以上前、ベストエフォート)
    try {
        $cleanup = $pdo->prepare("DELETE FROM rate_limit WHERE window_start < datetime('now', '-5 seconds')");
        $cleanup->execute();
    } catch (Exception $e) { /* 掃除失敗は無視 */ }

    // 現在窓のカウント取得・UPSERT
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $stmt = $pdo->prepare('SELECT count FROM rate_limit WHERE room_id = ? AND bucket = ? AND window_start = ?');
        $stmt->execute([$room_id, $bucket, $window_start]);
        $current = (int)$stmt->fetchColumn();

        if ($current >= $limit_per_sec) {
            $pdo->commit();
            header('Retry-After: 1');
            ai_gm_error(429, 'rate_limited',
                "Rate limit exceeded ($limit_per_sec per sec)",
                [
                    'retry_after'     => 1,
                    'bucket'          => $bucket,
                    'limit_per_sec'   => $limit_per_sec,
                    'hint_ja'         => "ルーム単位の " . $bucket . " レート制限 (" . $limit_per_sec . " 回/秒) を超過しました。1 秒待ってから再試行してください。頻繁に発生する場合は呼出間隔の調整や、イベント購読 (GET /events?wait_seconds=25 ロングポーリング) への切替を検討してください。",
                ]
            );
        }

        if ($current === 0) {
            $ins = $pdo->prepare('INSERT INTO rate_limit (room_id, bucket, window_start, count) VALUES (?, ?, ?, 1)');
            $ins->execute([$room_id, $bucket, $window_start]);
        } else {
            $up = $pdo->prepare('UPDATE rate_limit SET count = count + 1 WHERE room_id = ? AND bucket = ? AND window_start = ?');
            $up->execute([$room_id, $bucket, $window_start]);
        }
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[AI GM] rate_limit transaction failed: ' . $e->getMessage());
        // レート制限の失敗は致命ではないので通す (fail-open)
    }
}

// -----------------------------------------------------------------------------
// Idempotency-Key (再送検知)
// -----------------------------------------------------------------------------

/**
 * Idempotency-Key ヘッダがあれば、events.sqlite の idempotency_keys テーブルで検証。
 * 既存の応答があればそのまま返す (exit)。
 * なければ呼出し元に戻る。応答保存は ai_gm_store_idempotency() で明示的に行う。
 *
 * @return string|null 現在の idempotency key、ヘッダが無ければ null
 */
function ai_gm_check_idempotency($room_id, $method, $path) {
    $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
    if ($key === null || $key === '') return null;

    // 簡易サニタイズ (英数 + ハイフン + アンダースコア、最大 128 文字)
    if (!preg_match('/^[A-Za-z0-9._\-]{1,128}$/', $key)) {
        ai_gm_error(400, 'validation_error', 'Invalid Idempotency-Key format', [
            'field'       => 'Idempotency-Key (header)',
            'constraint'  => '^[A-Za-z0-9._\-]{1,128}$ (英数字 + . _ - 、1〜128 文字)',
            'hint_ja'     => 'Idempotency-Key ヘッダの形式が不正です。UUID (例: 550e8400-e29b-41d4-a716-446655440000) を推奨します。',
        ]);
    }

    try {
        $pdo = ai_gm_room_db($room_id, 'events');

        // TTL 切れの掃除 (ベストエフォート)
        $pdo->exec("DELETE FROM idempotency_keys WHERE created_at < datetime('now', '-" . AI_GM_IDEMPOTENCY_RETAIN_HOURS . " hours')");

        $stmt = $pdo->prepare('SELECT method, path, response_json FROM idempotency_keys WHERE key = ?');
        $stmt->execute([$key]);
        $hit = $stmt->fetch();

        if ($hit) {
            if ($hit['method'] !== $method || $hit['path'] !== $path) {
                ai_gm_error(409, 'idempotency_conflict',
                    'Idempotency-Key reused with different method/path',
                    [
                        'previous' => ['method' => $hit['method'], 'path' => $hit['path']],
                        'current'  => ['method' => $method, 'path' => $path],
                        'hint_ja'  => 'Idempotency-Key は過去 24 時間に別の method/path で使用済みです。各リクエストでユニークなキー (UUID 等) を生成してください。',
                    ]
                );
            }
            // 前回応答をそのまま返す
            http_response_code(200);
            header('Content-Type: application/json; charset=UTF-8');
            header('Idempotent-Replay: true');
            echo $hit['response_json'];
            exit;
        }
    } catch (Exception $e) {
        error_log('[AI GM] idempotency check failed: ' . $e->getMessage());
        // 失敗しても通す (fail-open)
    }

    return $key;
}

/**
 * 呼出し元が応答を返す直前に呼ぶ。
 * @param string $key   ai_gm_check_idempotency() の戻り値 (null なら何もしない)
 * @param string $method
 * @param string $path
 * @param string $room_id
 * @param string $response_json すでに json_encode 済みの応答本文
 */
function ai_gm_store_idempotency($key, $method, $path, $room_id, $response_json) {
    if ($key === null) return;
    try {
        $pdo = ai_gm_room_db($room_id, 'events');
        $stmt = $pdo->prepare('INSERT OR IGNORE INTO idempotency_keys (key, method, path, response_json, created_at) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$key, $method, $path, $response_json, date('c')]);
    } catch (Exception $e) {
        error_log('[AI GM] idempotency store failed: ' . $e->getMessage());
    }
}

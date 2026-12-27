<?php
/*========================================================================
Migration: meta.sqlite v1

グローバル DB (meta.sqlite) の初期スキーマ。
- rooms: AI GM 有効ルームの目録、一時停止フラグ、全 PL 同意状況、露出 ack
- tokens: Bearer トークン (平文、ルーム単位)
- audit_log: 監査ログ (ルーム削除後も 30 日保持)
- rate_limit: レート制限カウンタ
- probe_tokens: DB_ROOT 自己チェック用の一時トークン

参照設計書: document/ai_gm_integration/01_architecture.md §4.4
========================================================================*/

return function (PDO $pdo): void {
    // rooms: AI GM 有効ルームの目録
    $pdo->exec('CREATE TABLE IF NOT EXISTS rooms (
        room_id TEXT PRIMARY KEY,
        ai_gm_enabled INTEGER NOT NULL DEFAULT 0,
        ai_gm_paused INTEGER NOT NULL DEFAULT 0,
        pl_consents_json TEXT,
        db_exposure_ack_at TEXT,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )');

    // tokens: Bearer トークン
    // 将来の代行機能 (ai_agent_delegation) と区別する mode カラムの追加余地を残す
    // (Phase 1 では AI GM 専用なので mode なし)
    $pdo->exec('CREATE TABLE IF NOT EXISTS tokens (
        token_id TEXT PRIMARY KEY,
        room_id TEXT NOT NULL,
        token TEXT NOT NULL,
        scopes TEXT NOT NULL,
        label TEXT,
        expires_at TEXT NOT NULL,
        created_at TEXT NOT NULL,
        revoked_at TEXT,
        last_used_at TEXT,
        FOREIGN KEY (room_id) REFERENCES rooms(room_id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tokens_room ON tokens(room_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tokens_token ON tokens(token)');

    // audit_log: 監査ログ (room 削除後も残すため FK 制約なし)
    $pdo->exec('CREATE TABLE IF NOT EXISTS audit_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        room_id TEXT,
        token_id TEXT,
        occurred_at TEXT NOT NULL,
        action TEXT NOT NULL,
        detail TEXT
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_time ON audit_log(occurred_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_audit_room ON audit_log(room_id)');

    // rate_limit: レート制限カウンタ (ルーム単位の簡易実装)
    $pdo->exec('CREATE TABLE IF NOT EXISTS rate_limit (
        room_id TEXT NOT NULL,
        bucket TEXT NOT NULL,
        window_start TEXT NOT NULL,
        count INTEGER NOT NULL,
        PRIMARY KEY (room_id, bucket, window_start)
    )');

    // probe_tokens: DB_ROOT 自己チェック用の一時トークン (TTL 60 秒)
    $pdo->exec('CREATE TABLE IF NOT EXISTS probe_tokens (
        probe TEXT PRIMARY KEY,
        token TEXT NOT NULL,
        created_at TEXT NOT NULL
    )');
};

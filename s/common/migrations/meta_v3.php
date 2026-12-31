<?php
/*========================================================================
Migration: meta.sqlite v3 (bootstrap_token_attempts テーブル追加)

経緯:
  POST /api/v1/auth/bootstrap-token (document/ai_gm_integration/14_bearer_bootstrap_design.md)
  の総当たり対策のため、ルーム単位 + IP 単位の 2 軸でレート制限を実装する。

変更内容:
  bootstrap_token_attempts テーブルを新規追加。
  - room_hash: md5(room_name)
  - client_ip: 発信元 IP
  - occurred_at: ISO8601
  - success: 0=失敗, 1=成功
  インデックスは (room_hash, occurred_at) と (client_ip, occurred_at) の 2 本。

GC:
  レコード GC はリクエスト時にベストエフォート
  (DELETE WHERE occurred_at < datetime('now', '-24 hours'))。

冪等性:
  CREATE TABLE IF NOT EXISTS / CREATE INDEX IF NOT EXISTS で冪等。

参照:
  document/ai_gm_integration/14_bearer_bootstrap_design.md v1.1 §5, §6-3
========================================================================*/

return function (PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS bootstrap_token_attempts (
            room_hash TEXT NOT NULL,
            client_ip TEXT NOT NULL,
            occurred_at TEXT NOT NULL,
            success INTEGER NOT NULL,
            PRIMARY KEY (room_hash, client_ip, occurred_at)
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_bta_room_window ON bootstrap_token_attempts(room_hash, occurred_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_bta_ip_window ON bootstrap_token_attempts(client_ip, occurred_at)");
};

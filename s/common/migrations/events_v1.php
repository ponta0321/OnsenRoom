<?php
/*========================================================================
Migration: events.sqlite v1 (ルーム単位)

- events: seq 付きイベントストア (AUTOINCREMENT、単調増加、欠番許容)
- idempotency_keys: Idempotency-Key ヘッダの応答キャッシュ (TTL 24h)

参照設計書:
  document/ai_gm_integration/01_architecture.md §4.4, §7
  document/ai_gm_integration/05_detailed_specs.md §5.7.2
========================================================================*/

return function (PDO $pdo): void {
    // events: seq 付きイベントストア
    // Muse 指摘 3: data.xml 書換と SQLite INSERT のトランザクション境界なし
    // ゆえに「単調増加、欠番がありうる」。アプリ側は欠番を許容する
    $pdo->exec('CREATE TABLE IF NOT EXISTS events (
        seq INTEGER PRIMARY KEY AUTOINCREMENT,
        type TEXT NOT NULL,
        occurred_at TEXT NOT NULL,
        actor TEXT,
        payload TEXT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_events_type ON events(type)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_events_time ON events(occurred_at)');

    // idempotency_keys: 冪等キー履歴 (再送時は前回応答を返す)
    $pdo->exec('CREATE TABLE IF NOT EXISTS idempotency_keys (
        key TEXT PRIMARY KEY,
        method TEXT NOT NULL,
        path TEXT NOT NULL,
        response_json TEXT NOT NULL,
        created_at TEXT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_idem_created ON idempotency_keys(created_at)');
};

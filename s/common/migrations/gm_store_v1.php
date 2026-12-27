<?php
/*========================================================================
Migration: gm_store.sqlite v1 (ルーム単位)

GM 専用保管 KV。アプリ側が構造化・照合し、サーバは汎用 JSON を保持するだけ。

名前空間 (key のプレフィックス):
- fact:*    確定事実台帳 (秘匿)
- pc:*      PC 状況       (秘匿)
- ruling:*  裁定ログ      (秘匿)
- setting:* セッション前設定 (ホスト可視相当)

参照設計書:
  document/ai_gm_integration/01_architecture.md §8
  document/ai_gm_integration/03_mcp_tools.md (gm_store_* ツール群)
========================================================================*/

return function (PDO $pdo): void {
    // kv: GM 専用 KV
    // Muse Q-007 合意: プレフィックス検索 + タグ検索、1 キー 256KB 上限、version による競合検知
    $pdo->exec('CREATE TABLE IF NOT EXISTS kv (
        key TEXT PRIMARY KEY,
        value_json TEXT NOT NULL,
        tags TEXT,
        version INTEGER NOT NULL DEFAULT 1,
        updated_at TEXT NOT NULL
    )');
    // プレフィックス検索は PRIMARY KEY で効く (SQLite は PK を暗黙的にインデックス化)
    // タグ検索 + 更新時刻順
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_kv_tags ON kv(tags)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_kv_updated ON kv(updated_at DESC)');
};

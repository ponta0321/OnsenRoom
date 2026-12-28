<?php
/*========================================================================
Migration: history.sqlite v2 (ルーム単位)

- roll_requests: GM が PL に出す判定要求 (Phase 3.4)
  Z 案: サーバは要求の提示のみ、answered は GM が手動で状態遷移。
  PL が普段の POST /dice で振ったダイスを answer_dice_id として紐付可 (任意)。

参照設計書: document/ai_gm_integration/02_openapi.yaml#/paths/~1rooms~1{room_id}~1roll-requests
========================================================================*/

return function (PDO $pdo): void {
    $pdo->exec('CREATE TABLE IF NOT EXISTS roll_requests (
        req_id TEXT PRIMARY KEY,
        target_participant_id TEXT,
        target_character_id TEXT,
        label TEXT NOT NULL,
        description TEXT,
        command_template TEXT,
        target_value INTEGER,
        status TEXT NOT NULL DEFAULT "pending",
        created_at TEXT NOT NULL,
        created_by TEXT,
        answered_at TEXT,
        answered_by TEXT,
        answer_text TEXT,
        answer_dice_id TEXT,
        answer_success INTEGER,
        canceled_at TEXT,
        canceled_by TEXT,
        cancel_reason TEXT
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_roll_req_status ON roll_requests(status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_roll_req_target ON roll_requests(target_participant_id, status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_roll_req_char   ON roll_requests(target_character_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_roll_req_time   ON roll_requests(created_at)');
};

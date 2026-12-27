<?php
/*========================================================================
Migration: history.sqlite v1 (ルーム単位)

- dice_results: 構造化ダイス結果 (BCDice の rands/total/success/secret を保持)
- counter_history: カウンター変更履歴 (set/delta、理由・操作者付き)
- token_moves: コマ移動履歴 (Phase 3 でコマ API 実装時に活用、スキーマは Phase 1 で用意)

参照設計書: document/ai_gm_integration/01_architecture.md §4.4
========================================================================*/

return function (PDO $pdo): void {
    // dice_results: 構造化ダイス結果
    // Muse Q-012 合意: command, system, character_id, secret は必須、
    // BCDice が成否を返さないコマンドでは success = null (推測で埋めない)
    $pdo->exec('CREATE TABLE IF NOT EXISTS dice_results (
        dice_id TEXT PRIMARY KEY,
        message_id TEXT,
        character_id TEXT,
        command TEXT NOT NULL,
        system TEXT,
        rands_json TEXT,
        total INTEGER,
        success TEXT,
        secret INTEGER NOT NULL DEFAULT 0,
        recipients TEXT,
        occurred_at TEXT NOT NULL,
        raw_text TEXT
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dice_time ON dice_results(occurred_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_dice_char ON dice_results(character_id)');

    // counter_history: カウンター変更履歴
    // Muse Q-003 合意: value_numeric (数値 or null) + value_raw (文字列原本) 併記、
    // delta と set 両対応、理由・操作者を履歴として保持
    $pdo->exec('CREATE TABLE IF NOT EXISTS counter_history (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        character_id TEXT NOT NULL,
        counter_name TEXT NOT NULL,
        value_before_raw TEXT,
        value_before_numeric REAL,
        value_after_raw TEXT,
        value_after_numeric REAL,
        delta REAL,
        reason TEXT,
        actor TEXT,
        occurred_at TEXT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_counter_char ON counter_history(character_id, counter_name)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_counter_time ON counter_history(occurred_at)');

    // token_moves: コマ移動履歴 (Phase 3 で使用、スキーマは先行して用意)
    // Muse Q-011 合意: 仮置き (proposed) / 確定 (confirmed) / 調整 (adjusted) / 差し戻し (rejected)
    $pdo->exec('CREATE TABLE IF NOT EXISTS token_moves (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        token_id TEXT NOT NULL,
        map_id TEXT,
        from_x REAL,
        from_y REAL,
        to_x REAL,
        to_y REAL,
        kind TEXT NOT NULL,
        actor TEXT,
        occurred_at TEXT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_token_time ON token_moves(occurred_at)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_token_token ON token_moves(token_id)');
};

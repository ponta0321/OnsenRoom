<?php
/*========================================================================
AI GM 連携機能の SQLite DB 接続・スキーマ移行基盤

- meta.sqlite: グローバル (ルーム目録、トークン、監査、レート制限、probe_tokens)
- events.sqlite: ルーム単位 (seq 付きイベントストア、冪等キー)
- history.sqlite: ルーム単位 (構造化ダイス、カウンター履歴、コマ移動)
- gm_store.sqlite: ルーム単位 (GM 専用 KV)

共通設定: WAL モード、busy_timeout 5s、外部キー ON

スキーマ移行は schema_version テーブルで管理。マイグレーション関数は
migrations/*.php を lazy load する。冪等・前方互換のみ。

参照設計書:
  document/ai_gm_integration/01_architecture.md §4.3, §4.5
  document/ai_gm_integration/05_detailed_specs.md §5.6.4
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    // AI GM 機能が無効なら本ファイルの関数は存在しない前提で呼び出し元で分岐
    // (呼び出し側が AI_GM_RUNTIME_ENABLED をチェックしていない場合は明示エラー)
    return;
}

// -----------------------------------------------------------------------------
// 共通 PDO 設定
// -----------------------------------------------------------------------------

function ai_gm_pdo_open($db_path) {
    $pdo = new PDO('sqlite:' . $db_path);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('PRAGMA synchronous=NORMAL');
    $pdo->exec('PRAGMA busy_timeout=5000');
    $pdo->exec('PRAGMA foreign_keys=ON');
    return $pdo;
}

// -----------------------------------------------------------------------------
// meta.sqlite (グローバル) の PDO 取得 + スキーマ保証
// -----------------------------------------------------------------------------

function ai_gm_meta_db() {
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }
    $path = DB_ROOT . 'meta.sqlite';
    $pdo = ai_gm_pdo_open($path);
    ai_gm_ensure_schema($pdo, 'meta', [
        1 => __DIR__ . '/migrations/meta_v1.php',
        2 => __DIR__ . '/migrations/meta_v2.php',
        3 => __DIR__ . '/migrations/meta_v3.php',
        4 => __DIR__ . '/migrations/meta_v4.php',
    ]);
    return $pdo;
}

// -----------------------------------------------------------------------------
// ルーム単位 DB の PDO 取得 + スキーマ保証
// -----------------------------------------------------------------------------

function ai_gm_room_db($room_id, $component) {
    // $component: 'events' | 'history' | 'gm_store'
    static $pdos = [];
    $key = $room_id . ':' . $component;
    if (isset($pdos[$key])) {
        return $pdos[$key];
    }

    // room_id のサニタイズ (ディレクトリトラバーサル防止)
    $safe_room_id = preg_replace('/[^a-zA-Z0-9_-]/', '', $room_id);
    if ($safe_room_id === '' || $safe_room_id !== $room_id) {
        throw new InvalidArgumentException('Invalid room_id');
    }

    $allowed_components = ['events', 'history', 'gm_store'];
    if (!in_array($component, $allowed_components, true)) {
        throw new InvalidArgumentException('Invalid component: ' . $component);
    }

    $room_dir = DB_ROOT . 'r/' . $safe_room_id;
    if (!is_dir($room_dir)) {
        if (!mkdir($room_dir, 0750, true)) {
            throw new RuntimeException('Failed to create room DB dir: ' . $room_dir);
        }
    }

    $path = $room_dir . '/' . $component . '.sqlite';
    $pdo = ai_gm_pdo_open($path);

    $migrations_map = [
        'events'   => [1 => __DIR__ . '/migrations/events_v1.php'],
        'history'  => [
            1 => __DIR__ . '/migrations/history_v1.php',
            2 => __DIR__ . '/migrations/history_v2.php',
        ],
        'gm_store' => [1 => __DIR__ . '/migrations/gm_store_v1.php'],
    ];
    // Phase 1 時点では meta_v1 のみ実装。他は未実装でも落ちないよう存在チェック
    $migrations = [];
    foreach ($migrations_map[$component] as $version => $migration_file) {
        if (file_exists($migration_file)) {
            $migrations[$version] = $migration_file;
        }
    }
    if (!empty($migrations)) {
        ai_gm_ensure_schema($pdo, 'room_' . $component, $migrations);
    }

    $pdos[$key] = $pdo;
    return $pdo;
}

// -----------------------------------------------------------------------------
// スキーマ移行 (schema_version ベース、冪等・前方互換のみ)
// -----------------------------------------------------------------------------

function ai_gm_ensure_schema($pdo, $component, $migrations) {
    // schema_version テーブル (全 DB で共通の冪等 DDL)
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_version (
        component TEXT PRIMARY KEY,
        version INTEGER NOT NULL
    )');

    // 現在のバージョン取得
    $stmt = $pdo->prepare('SELECT version FROM schema_version WHERE component = ?');
    $stmt->execute([$component]);
    $current = $stmt->fetchColumn();
    $current = ($current === false) ? 0 : (int)$current;

    // 必要なマイグレーションを順次適用
    ksort($migrations);
    foreach ($migrations as $version => $migration_file) {
        if ($version <= $current) {
            continue;
        }
        $pdo->beginTransaction();
        try {
            $migration_fn = require $migration_file;
            if (!is_callable($migration_fn)) {
                throw new RuntimeException('Migration file did not return a callable: ' . $migration_file);
            }
            $migration_fn($pdo);
            $up = $pdo->prepare('INSERT OR REPLACE INTO schema_version (component, version) VALUES (?, ?)');
            $up->execute([$component, $version]);
            $pdo->commit();
            error_log("[AI GM] Migrated $component to v$version");
        } catch (Exception $e) {
            $pdo->rollBack();
            error_log("[AI GM] Migration failed: $component v$version: " . $e->getMessage());
            throw $e;
        }
    }
}

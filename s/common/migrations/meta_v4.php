<?php
/*========================================================================
Migration: meta.sqlite v4 (tokens に app_id + 発行元/最終使用 IP を追加)

経緯:
  連携アプリ側 CLAUDE から label 自動生成の廃止 + 一意な app_id 送信の
  合意を得た (意見書_20261231_app_id実装相談への回答)。これに合わせて
  サーバ側 tokens テーブルに以下 3 列を追加:
    - app_id: アプリ発行元の一意識別子 (`^[A-Za-z0-9_\-.]{1,64}$`)
    - issued_client_ip: 発行時のクライアント IP (REMOTE_ADDR)
    - last_used_client_ip: 最終使用時のクライアント IP (使用ごとに更新)

目的:
  1. UI の「ラベル」列の視認性改善 (アプリ側は label 送信を停止、
     専用列「アプリ」に app_id を出すことで短く見やすく)
  2. 発行元/最終使用 IP の可視化による悪戯防止 (ぽん太＠番頭 提案、
     意見書_20261231_app_id実装相談_CLAUDE_server.md 追補)

変更内容 (冪等):
  - ALTER TABLE tokens ADD COLUMN app_id TEXT
  - ALTER TABLE tokens ADD COLUMN issued_client_ip TEXT
  - ALTER TABLE tokens ADD COLUMN last_used_client_ip TEXT

既存行の app_id / IP 列は NULL のまま (後方互換、以後の発行から記録される)。

冪等性:
  SQLite は「同名列が既に存在」で ALTER TABLE が失敗するため、
  PRAGMA table_info() で事前チェックしてから ADD する。

参照:
  document/ai_gm_integration/14_bearer_bootstrap_design.md v1.2 §7 (追記予定)
  意見書_20261231_app_id実装相談_CLAUDE_server.md
  意見書_20261231_app_id実装相談への回答_連携アプリ側CLAUDE.md
========================================================================*/

return function (PDO $pdo): void {
    $cols = [];
    foreach ($pdo->query('PRAGMA table_info(tokens)') as $row) {
        $cols[(string)$row['name']] = true;
    }
    if (!isset($cols['app_id'])) {
        $pdo->exec('ALTER TABLE tokens ADD COLUMN app_id TEXT');
    }
    if (!isset($cols['issued_client_ip'])) {
        $pdo->exec('ALTER TABLE tokens ADD COLUMN issued_client_ip TEXT');
    }
    if (!isset($cols['last_used_client_ip'])) {
        $pdo->exec('ALTER TABLE tokens ADD COLUMN last_used_client_ip TEXT');
    }
};

<?php
/*========================================================================
Migration: meta.sqlite v2 (トークンに発行者 participant_id 列を追加)

経緯:
  2026-12-28 の目的 1/目的 2 統合 (document/work_logs/20261228_purpose_integration.md) に伴い、
  `pl_proxy` スコープ (PL 本人代行) を導入する。本人代行時は「誰の名義で書込むか」を決めるため、
  トークン発行時に発行者の participant_id を記録する必要がある。

変更内容:
  tokens テーブルに issued_by_participant_id TEXT (nullable) 列を追加。
  既存の AI GM 用トークンは NULL のまま (発行時にもセットしないため)。
  新規発行時 (v2 以降) はホスト発行なら host の principal、
  PL 発行なら本人の principal が入る。

冪等性:
  ALTER TABLE ADD COLUMN は冪等でないため、PRAGMA table_info で既存チェックしてから実行。

参照:
  document/ai_gm_integration/01_architecture.md v4.0 §0 (統合後のスコープ表)
========================================================================*/

return function (PDO $pdo): void {
    // 既存列チェック
    $cols = $pdo->query("PRAGMA table_info(tokens)")->fetchAll(PDO::FETCH_ASSOC);
    $has_col = false;
    foreach ($cols as $c) {
        if ($c['name'] === 'issued_by_participant_id') {
            $has_col = true;
            break;
        }
    }
    if (!$has_col) {
        $pdo->exec('ALTER TABLE tokens ADD COLUMN issued_by_participant_id TEXT');
    }
};

<?php
/*========================================================================
AI GM 有効化/無効化マイグレーション (Phase 1 §1.10 + §1.12)

有効化 (`ai_gm_migrate_enable`):
  1. 既存 <head><password> の値を room_auth.php に移送、data.xml 側を空化
  2. 過去の <content><text> から秘匿本文を抽出 → secret_comment_list.php に移行
     (既に存在するなら重複登録しない、冪等)
  3. data.xml 側の秘匿 content を「プレフィックス + ID のみ」に短縮

無効化 (`ai_gm_migrate_disable`):
  - 双方向マイグレーション基本原則 (Muse 指摘 Q-006-1):
  - room_auth.php のパスワードを data.xml <head><password> に書き戻す
  - 過去の秘匿本文は data.xml に戻さない (secret_comment_list.php から JS が復元し続ける)
  - 新規発言は従来経路で平文に戻るので、無効化後の投稿は自動で平文化される
  - 冪等: 再有効化を繰り返しても一貫する

本関数は enable-ai-gm ハンドラから呼び出す。呼び出し元でルームロックを取ること。

参照設計書:
  document/ai_gm_integration/05_detailed_specs.md §5.1
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

require_once __DIR__ . '/ai_gm_room_auth.php';

/**
 * 有効化マイグレーション。既存 data.xml を直接読み書きする。
 *
 * @param string $room_id
 * @return array ['ok' => bool, 'migrated_secrets' => int, 'migrated_password' => bool, 'error' => string|null]
 */
function ai_gm_migrate_enable($room_id) {
    $safe = basename($room_id);
    if ($safe === '' || $safe !== $room_id) {
        return ['ok' => false, 'error' => 'Invalid room_id'];
    }
    $room_dir = DIR_ROOT . 'r/n/' . $safe . '/';
    $room_file = $room_dir . 'data.xml';
    $room_mirror = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        return ['ok' => false, 'error' => 'Room not found'];
    }

    if (!function_exists('autoloadXmlFile')) {
        require_once DIR_ROOT . 's/common/basicfunction.php';
        require_once DIR_ROOT . 's/common/function.php';
        require_once DIR_ROOT . 's/common/exefunction.php';
    }
    $xml = autoloadXmlFile($room_file, $room_mirror);
    if ($xml === false) {
        return ['ok' => false, 'error' => 'Failed to load room data'];
    }

    $migrated_password = false;
    $migrated_secrets = 0;

    // 1. password 分離
    if (isset($xml->head->password)) {
        $pw = (string)$xml->head->password;
        if ($pw !== '') {
            ai_gm_room_auth_save_password($room_dir, $pw);
            $xml->head->password = '';
            $migrated_password = true;
        } else {
            // 既に空ならファイルは触らない (冪等)
        }
    }

    // 2. 既存の秘匿 content を secret_comment_list.php に移行 + data.xml 側を短縮
    $secret_file = $room_dir . 'secret_comment_list.php';
    $log_array = [];
    if (file_exists($secret_file)) {
        try { include $secret_file; } catch (Throwable $e) { /* 読込失敗なら新規扱い */ }
    }
    if (!is_array($log_array)) $log_array = [];

    $append_lines = [];
    if (isset($xml->body->content)) {
        foreach ($xml->body->content as $content) {
            $cid = (string)$content['id'];
            if ($cid === '') continue;
            $text = (string)$content->text;
            $date = (string)$content->date;
            $author = (string)$content->author;
            $ctyp = (string)$content->ctyp;
            $ctyp_label = 'メイン';
            if ($ctyp === '2') $ctyp_label = '雑談';
            elseif ($ctyp === '3') $ctyp_label = '見学用';

            $is_secret = false;
            if (preg_match('/^(pd|sd)&([a-zA-Z0-9]+) /', $text, $m)) {
                $is_secret = true;
                $shortened = $m[1] . '&' . $m[2] . ' ';
            } elseif (preg_match('/^@([a-zA-Z0-9]+)&([a-zA-Z0-9]+) /', $text, $m)) {
                $is_secret = true;
                $shortened = '@' . $m[1] . '&' . $m[2] . ' ';
            } else {
                $shortened = null;
            }

            if ($is_secret) {
                if (!isset($log_array[$cid])) {
                    $log_array[$cid] = [$date, $author, $text, $ctyp_label];
                    $append_lines[$cid] = [$date, $author, $text, $ctyp_label];
                    $migrated_secrets++;
                }
                // data.xml 側を短縮
                if ($shortened !== null && $text !== $shortened) {
                    $content->text = $shortened;
                }
            }
        }
    }

    // 3. secret_comment_list.php に追記 (冪等、重複登録しない)
    if (!empty($append_lines)) {
        $out = '';
        if (!file_exists($secret_file)) {
            $out = "<?php\n";
        }
        foreach ($append_lines as $cid => $entry) {
            $out .= '$log_array[' . var_export((string)$cid, true) . ']=array('
                . var_export((string)$entry[0], true) . ','
                . var_export((string)$entry[1], true) . ','
                . var_export((string)$entry[2], true) . ','
                . var_export((string)$entry[3], true) . ");\n";
        }
        $flag = file_exists($secret_file) ? (FILE_APPEND | LOCK_EX) : LOCK_EX;
        @file_put_contents($secret_file, $out, $flag);
        @chmod($secret_file, 0600);
    }

    // 4. data.xml 書き戻し (saveRoomXmlFile を経由しない直接書き込み)
    //    saveRoomXmlFile を呼ぶと秘匿サニタイズ経由で再加工されるが、
    //    今は既に分離完了しているので直接 asXML でよい
    //    ただし ai_gm_enabled フラグはこの時点で UPDATE されている前提なので、
    //    saveRoomXmlFile 経由でもサニタイズは冪等 (同じ結果)
    $xml->asXML($room_file);
    @copy($room_file, $room_mirror);

    return [
        'ok' => true,
        'migrated_password' => $migrated_password,
        'migrated_secrets' => $migrated_secrets,
    ];
}

/**
 * 無効化マイグレーション。
 * room_auth.php のパスワードを data.xml に書き戻す。
 * 過去の秘匿本文は data.xml に戻さない (JS 側で復元 API を併用し続ける)。
 *
 * @param string $room_id
 * @return array ['ok' => bool, 'restored_password' => bool, 'error' => string|null]
 */
function ai_gm_migrate_disable($room_id) {
    $safe = basename($room_id);
    if ($safe === '' || $safe !== $room_id) {
        return ['ok' => false, 'error' => 'Invalid room_id'];
    }
    $room_dir = DIR_ROOT . 'r/n/' . $safe . '/';
    $room_file = $room_dir . 'data.xml';
    $room_mirror = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        return ['ok' => false, 'error' => 'Room not found'];
    }

    if (!function_exists('autoloadXmlFile')) {
        require_once DIR_ROOT . 's/common/basicfunction.php';
        require_once DIR_ROOT . 's/common/function.php';
        require_once DIR_ROOT . 's/common/exefunction.php';
    }
    $xml = autoloadXmlFile($room_file, $room_mirror);
    if ($xml === false) {
        return ['ok' => false, 'error' => 'Failed to load room data'];
    }

    $restored_password = false;
    $stored = ai_gm_room_auth_load_password($room_dir);
    if ($stored !== null) {
        if (isset($xml->head->password)) {
            $xml->head->password = $stored;
        } else {
            $xml->head->addChild('password', $stored);
        }
        $restored_password = true;
        // room_auth.php は削除しない (再有効化時の冪等性のため)
    }

    $xml->asXML($room_file);
    @copy($room_file, $room_mirror);

    return ['ok' => true, 'restored_password' => $restored_password];
}

/**
 * ルーム作成と同時に AI GM を有効化する統合ヘルパー (v1.3 2026-12-31)
 *
 * ロビーからのルーム作成要請 (`createroom.php?flag=create_room`) で
 * `ai_gm_enabled=1` が指定された場合に呼び出される。
 *
 * 処理内容:
 *   1. meta.sqlite.rooms に行を upsert + ai_gm_enabled=1
 *   2. ホスト単独同意として pl_consents_json を初期化 (PL はまだ誰も入室していない)
 *   3. data.xml 側の sanitize 実行 (password → room_auth.php に退避)
 *   4. audit_log に ai_gm_enabled_at_creation を記録
 *
 * 失敗時はロールバックせず、ルーム自体は作成済のまま返す (部分成功方針)。
 * ホストは後から通常の enable-ai-gm UI 操作で再度有効化できる。
 *
 * @param string $room_id      md5(room_name)
 * @param string $host_pid     ホスト (ルーム作成者) の principal_id
 * @return array ['ok'=>bool, 'ai_gm_enabled'=>bool, 'migration'=>array|null, 'error'=>?string]
 */
function ai_gm_enable_at_creation($room_id, $host_pid) {
    if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
        return ['ok' => false, 'ai_gm_enabled' => false, 'migration' => null, 'error' => 'ai_gm_runtime_disabled'];
    }

    try {
        if (!function_exists('ai_gm_meta_db')) {
            require_once DIR_ROOT . 's/common/ai_gm_db.php';
        }
        if (!function_exists('ai_gm_ensure_room_row')) {
            require_once DIR_ROOT . 's/common/api_host_auth.php';
        }
        if (!function_exists('ai_gm_audit_log')) {
            require_once DIR_ROOT . 's/common/api_auth.php';
        }

        ai_gm_ensure_room_row($room_id);
        $pdo = ai_gm_meta_db();
        $now = date('c');

        // ホスト単独同意として初期化 (作成直後は PL が誰もいない)
        $consents = [
            $host_pid => [
                'status'       => 'agreed',
                'requested_at' => $now,
                'responded_at' => $now,
                'as_host'      => true,
                'at_creation'  => true,
            ],
        ];
        $pdo->prepare('UPDATE rooms SET pl_consents_json = ?, ai_gm_enabled = 1, updated_at = ? WHERE room_id = ?')
            ->execute([json_encode($consents, JSON_UNESCAPED_UNICODE), $now, $room_id]);

        // data.xml サニタイズ (password → room_auth.php 退避)
        $migration = ai_gm_migrate_enable($room_id);

        ai_gm_audit_log($room_id, null, 'ai_gm_enabled_at_creation', [
            'by'         => $host_pid,
            'migration'  => $migration,
        ]);

        return [
            'ok'            => true,
            'ai_gm_enabled' => true,
            'migration'     => $migration,
            'error'         => null,
        ];
    } catch (Throwable $e) {
        error_log('[ai_gm_enable_at_creation] failed: ' . $e->getMessage());
        return [
            'ok'            => false,
            'ai_gm_enabled' => false,
            'migration'     => null,
            'error'         => 'internal_error: ' . $e->getMessage(),
        ];
    }
}

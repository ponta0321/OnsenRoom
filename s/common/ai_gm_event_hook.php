<?php
/*========================================================================
AI GM イベント INSERT フック

既存の exe/*.php (putcomment, diceroll, putpositiondata, roomin, roomout 等)
から呼び出す軽量ヘルパー。AI GM 機能が無効 or 対象ルームで未有効なら no-op。
失敗しても呼び出し元の既存処理を絶対に落とさない (全例外を握りつぶして
error_log に記録するだけ)。

使い方 (既存の putcomment.php 等に 1-2 行追加するだけ):

    require_once DIR_ROOT . 's/common/ai_gm_event_hook.php';
    ai_gm_hook_event($room_id, 'chat_posted', 'user:' . $principal, [
        'message_id'  => $comment_id,
        'channel'     => $ctyp,
        'author'      => $nick_name,
        'character_id'=> $char_id,
        'text'        => $comment,
        'visibility'  => $visibility,
    ]);

参照設計書:
  document/ai_gm_integration/01_architecture.md §5.1, §7.2
  document/ai_gm_integration/04_phases.md §1.11
========================================================================*/

/**
 * events.sqlite に 1 件 INSERT する。
 * 条件に合わない場合は no-op (null 返却)、失敗時は error_log して null。
 * 成功時は seq を返す。
 *
 * AI GM 機能が実行時に無効 (AI_GM_RUNTIME_ENABLED=false) なら即戻る。
 * また rooms.ai_gm_enabled=0 のルームも対象外 (既存ルームへの影響ゼロ)。
 *
 * @param string $room_id
 * @param string $type    'chat_posted', 'dice_rolled', 'counter_changed', etc.
 * @param string|null $actor  participant_id / token_id / 'system'
 * @param array  $payload JSON 化される payload 連想配列
 * @return int|null  INSERT 成功時は seq、それ以外は null
 */
function ai_gm_hook_event($room_id, $type, $actor, array $payload) {
    if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
        return null;
    }
    if (!function_exists('ai_gm_meta_db')) {
        // ai_gm_db.php がまだ require されていない場合は読み込む
        $db_file = __DIR__ . '/ai_gm_db.php';
        if (!file_exists($db_file)) return null;
        require_once $db_file;
        // RUNTIME_ENABLED=false のときは ai_gm_db.php は early return するので再確認
        if (!function_exists('ai_gm_meta_db')) return null;
    }

    try {
        // AI GM 有効ルームか確認 (無効なら no-op、既存ルームに影響なし)
        $meta = ai_gm_meta_db();
        $stmt = $meta->prepare('SELECT ai_gm_enabled FROM rooms WHERE room_id = ?');
        $stmt->execute([$room_id]);
        $enabled = (int)$stmt->fetchColumn();
        if ($enabled !== 1) return null;

        // events.sqlite に INSERT
        $events = ai_gm_room_db($room_id, 'events');
        $ins = $events->prepare(
            'INSERT INTO events (type, occurred_at, actor, payload) VALUES (?, ?, ?, ?)'
        );
        $ins->execute([
            $type,
            date('c'),
            $actor,
            json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);
        $seq = (int)$events->lastInsertId();

        if (function_exists('ai_gm_debug')) {
            ai_gm_debug('event.hook.ok', [
                'room_id' => $room_id,
                'type'    => $type,
                'seq'     => $seq,
                'actor'   => $actor,
            ]);
        }
        return $seq;
    } catch (Throwable $e) {
        error_log('[AI GM] event hook failed: ' . $e->getMessage() . ' (room=' . $room_id . ' type=' . $type . ')');
        if (function_exists('ai_gm_err')) {
            ai_gm_err('event.hook.failed', [
                'room_id' => $room_id,
                'type'    => $type,
                'error'   => $e->getMessage(),
            ]);
        }
        return null;
    }
}

/**
 * `<text>` 本文を解釈して visibility 情報を抽出するヘルパー。
 * putcomment.php の秘匿プレフィックス (pd& / sd& / @) に対応。
 */
function ai_gm_detect_visibility($text) {
    if (preg_match('/^pd&([a-zA-Z0-9]+) /', $text, $m)) {
        return ['kind' => 'plot', 'recipients' => [$m[1]]];
    }
    if (preg_match('/^sd&([a-zA-Z0-9]+) /', $text, $m)) {
        return ['kind' => 'secret', 'recipients' => [$m[1]]];
    }
    if (preg_match('/^@([a-zA-Z0-9]+)&([a-zA-Z0-9]+) /', $text, $m)) {
        return ['kind' => 'whisper', 'recipients' => [$m[1], $m[2]]];
    }
    return ['kind' => 'public', 'recipients' => []];
}

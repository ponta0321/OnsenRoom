<?php
/*========================================================================
Phase 3.1: コマ (token) API

既存の map_data (data.xml <head><map_data>) に対して単一コマ単位の操作を提供する。
仮置き/確定モデルは不採用、移動・新規・更新・削除は即確定 (2026-12-29 設計変更)。

認可: フラット権限 (write スコープ)。秘匿コマ (chessmanOtB / chesscharOtB プレフィックス) は
      gm_store スコープ追加で必要。AI GM Bearer は常に全操作可。

エンドポイント:
  POST   /rooms/{id}/tokens                       新規配置
  POST   /rooms/{id}/tokens/{token_id}/move       位置のみ変更
  PATCH  /rooms/{id}/tokens/{token_id}            属性変更 (部分更新)
  DELETE /rooms/{id}/tokens/{token_id}            削除

既存の exe/putpositiondata.php は変更しない。ドラッグ操作は従来通り map_data 全量上書き。
API と UI は classFileLock で同時書込を調停。

参照: document/ai_gm_integration/10_token_design.md
========================================================================*/

if (!defined('AI_GM_RUNTIME_ENABLED') || !AI_GM_RUNTIME_ENABLED) {
    return;
}

const AI_GM_TOKEN_ID_REGEX    = '/^[a-zA-Z0-9_-]+$/';
const AI_GM_TOKEN_ID_MAX      = 64;
const AI_GM_TOKEN_SIZE_MAX    = 512;
const AI_GM_TOKEN_SIZE_MIN    = 1;
const AI_GM_TOKEN_NAME_MAX    = 100;
const AI_GM_TOKEN_IMGURL_MAX  = 500;

// -----------------------------------------------------------------------------
// 内部ヘルパ: map_data パース / シリアライズ
// -----------------------------------------------------------------------------

/**
 * map_data 文字列をコマ配列にパースする。
 *
 * @param string $map_data '^' 区切り、各レコード '|' 区切り 10 フィールド
 * @return array<int, array{raw: string, fields: string[]}>
 *                       raw はエンコード用、fields は加工用
 */
function ai_gm_token_parse_map_data($map_data) {
    $out = [];
    if ($map_data === '' || $map_data === null) return $out;
    foreach (explode('^', $map_data) as $rec) {
        if ($rec === '') continue;
        $fields = explode('|', $rec);
        // 10 フィールド未満は不正、空 id は除外
        if (count($fields) < 10 || $fields[0] === '') continue;
        // 必ず 10 フィールドに揃える (超過分は捨てる)
        $fields = array_slice($fields, 0, 10);
        $out[] = ['raw' => $rec, 'fields' => $fields];
    }
    return $out;
}

/**
 * コマ配列を map_data 文字列にシリアライズ。
 */
function ai_gm_token_serialize_map_data($tokens) {
    $recs = [];
    foreach ($tokens as $t) {
        $f = $t['fields'];
        // 10 フィールドを '|' で結合
        $recs[] = implode('|', array_pad(array_slice($f, 0, 10), 10, ''));
    }
    return implode('^', $recs);
}

/**
 * fields 配列から外向け JSON 表現に変換。
 * 配列順の注意: [2]=top(y), [3]=left(x) (既存 api_read_handlers.php と同じ)
 */
function ai_gm_token_to_json($fields) {
    $token_id = $fields[0];
    $is_secret = (strpos($token_id, 'chesscharOtB') !== false)
              || (strpos($token_id, 'chessmanOtB') !== false);
    return [
        'token_id'           => $token_id,
        'image_url'          => $fields[1] ?: null,
        'confirmed_position' => [
            'map_id' => 'default',
            'x'      => (int)$fields[3],
            'y'      => (int)$fields[2],
        ],
        'width_px'           => (int)$fields[4],
        'height_px'          => (int)$fields[5],
        'display_name'       => $fields[7] ?: '',
        'rotation_deg'       => (int)$fields[8],
        'z_index'            => (int)$fields[9],
        'secret'             => $is_secret,
    ];
}

/**
 * 既存の max z_index + 1 を返す。map_data が空なら 1。
 */
function ai_gm_token_next_z_index($tokens) {
    $max = 0;
    foreach ($tokens as $t) {
        $z = (int)$t['fields'][9];
        if ($z > $max) $max = $z;
    }
    return $max + 1;
}

/**
 * 既存の token_id が重複しない新規 ID を生成。
 * @param bool $secret true なら chessmanOtB プレフィックス、false なら tok_ プレフィックス
 */
function ai_gm_token_new_id($tokens, $secret = false) {
    $existing = [];
    foreach ($tokens as $t) $existing[$t['fields'][0]] = true;
    $prefix = $secret ? 'chessmanOtB' : 'tok_';
    do {
        $id = $prefix . bin2hex(random_bytes(4));
    } while (isset($existing[$id]));
    return $id;
}

/**
 * fields のうち位置 (x, y) を更新したコピーを返す。
 */
function ai_gm_token_update_fields($fields, $patch) {
    if (array_key_exists('x', $patch))            $fields[3] = (string)(int)$patch['x'];
    if (array_key_exists('y', $patch))            $fields[2] = (string)(int)$patch['y'];
    if (array_key_exists('width_px', $patch))     $fields[4] = (string)(int)$patch['width_px'];
    if (array_key_exists('height_px', $patch))    $fields[5] = (string)(int)$patch['height_px'];
    if (array_key_exists('display_name', $patch)) $fields[7] = (string)$patch['display_name'];
    if (array_key_exists('image_url', $patch))    $fields[1] = (string)$patch['image_url'];
    if (array_key_exists('rotation_deg', $patch)) $fields[8] = (string)(int)$patch['rotation_deg'];
    if (array_key_exists('z_index', $patch))      $fields[9] = (string)(int)$patch['z_index'];
    return $fields;
}

/**
 * 秘匿コマかどうか判定。
 */
function ai_gm_token_is_secret($token_id) {
    return (strpos($token_id, 'chesscharOtB') !== false)
        || (strpos($token_id, 'chessmanOtB') !== false);
}

/**
 * 秘匿コマ操作には gm_store スコープ必須。違反時 403。
 * ただし AI GM Bearer (pl_proxy なし) は全操作可。
 */
function ai_gm_token_check_secret_access($auth, $token_id) {
    if (!ai_gm_token_is_secret($token_id)) return;
    $is_pl_proxy = is_array($auth['scopes'] ?? null) && in_array('pl_proxy', $auth['scopes'], true);
    $is_ai_gm_bearer = !$is_pl_proxy;
    if ($is_ai_gm_bearer) return; // AI GM 特権
    if (!ai_gm_scope_has_gm_store($auth)) {
        ai_gm_error(403, 'forbidden_scope', '秘匿コマの操作には gm_store スコープが必要です。');
    }
}

// -----------------------------------------------------------------------------
// validate 系
// -----------------------------------------------------------------------------

function ai_gm_token_validate_id($token_id) {
    if (!is_string($token_id) || $token_id === '') {
        ai_gm_error(400, 'validation_error', 'token_id が必要です。');
    }
    if (strlen($token_id) > AI_GM_TOKEN_ID_MAX) {
        ai_gm_error(400, 'validation_error', 'token_id が長すぎます。');
    }
    if (!preg_match(AI_GM_TOKEN_ID_REGEX, $token_id)) {
        ai_gm_error(400, 'validation_error', 'token_id の形式が正しくありません。');
    }
}

function ai_gm_token_validate_patch($patch, $require_xy = false) {
    if (!is_array($patch)) {
        ai_gm_error(400, 'validation_error', '入力内容に問題があります。');
    }
    if ($require_xy) {
        if (!array_key_exists('x', $patch) || !array_key_exists('y', $patch)) {
            ai_gm_error(400, 'validation_error', 'x と y を指定してください。');
        }
    }
    foreach (['x', 'y'] as $k) {
        if (array_key_exists($k, $patch)) {
            if (!is_int($patch[$k]) && !is_numeric($patch[$k])) {
                ai_gm_error(400, 'validation_error', $k . ' は整数で指定してください。');
            }
        }
    }
    foreach (['width_px', 'height_px'] as $k) {
        if (array_key_exists($k, $patch)) {
            $v = $patch[$k];
            if (!is_int($v) && !ctype_digit((string)$v)) {
                ai_gm_error(400, 'validation_error', $k . ' は整数で指定してください。');
            }
            $v = (int)$v;
            if ($v < AI_GM_TOKEN_SIZE_MIN || $v > AI_GM_TOKEN_SIZE_MAX) {
                ai_gm_error(400, 'validation_error', $k . ' は '
                    . AI_GM_TOKEN_SIZE_MIN . ' 〜 ' . AI_GM_TOKEN_SIZE_MAX . ' の範囲で指定してください。');
            }
        }
    }
    if (array_key_exists('rotation_deg', $patch)) {
        $v = $patch['rotation_deg'];
        if (!is_int($v) && !ctype_digit((string)$v)) {
            ai_gm_error(400, 'validation_error', 'rotation_deg は整数で指定してください。');
        }
        $v = (int)$v;
        if ($v < 0 || $v > 359) {
            ai_gm_error(400, 'validation_error', 'rotation_deg は 0〜359 で指定してください。');
        }
    }
    if (array_key_exists('display_name', $patch)) {
        if (!is_string($patch['display_name'])) {
            ai_gm_error(400, 'validation_error', 'display_name は文字列で指定してください。');
        }
        if (mb_strlen($patch['display_name']) > AI_GM_TOKEN_NAME_MAX) {
            ai_gm_error(400, 'validation_error', 'display_name は ' . AI_GM_TOKEN_NAME_MAX . ' 文字以内にしてください。');
        }
    }
    if (array_key_exists('image_url', $patch)) {
        if (!is_string($patch['image_url'])) {
            ai_gm_error(400, 'validation_error', 'image_url は文字列で指定してください。');
        }
        if (mb_strlen($patch['image_url']) > AI_GM_TOKEN_IMGURL_MAX) {
            ai_gm_error(400, 'validation_error', 'image_url は ' . AI_GM_TOKEN_IMGURL_MAX . ' 文字以内にしてください。');
        }
    }
}

// -----------------------------------------------------------------------------
// data.xml 読取 + map_data 操作 + 書込 (ロック付)
// -----------------------------------------------------------------------------

/**
 * 「トークンが見つからない」等のユーザエラーを表す内部例外。
 * with_map_data の mutate コールバック内で throw すると、
 * ロック解放後に ai_gm_error (404 等) に変換される。
 */
class AiGmTokenUserError extends Exception {
    public $http_status;
    public $error_code;
    public function __construct($status, $code, $message) {
        parent::__construct($message);
        $this->http_status = $status;
        $this->error_code  = $code;
    }
}

/**
 * map_data を書き換える共通処理。
 *
 * mutate コールバック内では AiGmTokenUserError を throw することで、
 * ロックを安全に解放してから HTTP エラーレスポンスに変換できる。
 * (ai_gm_error は exit() を呼ぶのでロック解放前に抜けてしまう)
 *
 * @param string   $room_id
 * @param callable $mutate  function(array &$tokens): mixed
 *                          $tokens を in-place 変更し、戻り値は mutate 結果 (任意)。
 * @return mixed  $mutate の戻り値
 */
function ai_gm_token_with_map_data($room_id, callable $mutate) {
    $room_dir  = DIR_ROOT . 'r/n/' . $room_id . '/';
    $room_file = $room_dir . 'data.xml';
    $mirror    = $room_dir . 'data-mirror.xml';
    if (!file_exists($room_file)) {
        ai_gm_error(404, 'not_found', 'Room not found');
    }
    ai_gm_ensure_room_helpers();
    $lock = new classFileLock($room_dir, $room_id . '_lockfile', 5);
    if (!$lock->flock($room_dir)) {
        ai_gm_error(503, 'lock_busy', 'room busy');
    }
    $user_err = null;
    try {
        $xml = autoloadXmlFile($room_file, $mirror);
        if ($xml === false) {
            throw new Exception('data.xml load failed');
        }
        $map_data_str = (string)$xml->head->map_data;
        $tokens = ai_gm_token_parse_map_data($map_data_str);
        try {
            $result = $mutate($tokens);
        } catch (AiGmTokenUserError $e) {
            // mutate 内のユーザエラーは保存せずに脱出、ロック解放後にレスポンス送信
            $user_err = $e;
            throw $e;
        }
        $new_map_data = ai_gm_token_serialize_map_data($tokens);
        if (isset($xml->head->map_data)) {
            $xml->head->map_data = $new_map_data;
        } else {
            $xml->head->addChild('map_data', $new_map_data);
        }
        if (!saveRoomXmlFile($xml, $room_file, 'system', 'system', 0)) {
            throw new Exception('saveRoomXmlFile failed');
        }
    } catch (Throwable $e) {
        $lock->unflock($room_dir);
        if ($user_err !== null) {
            // ユーザエラー: ロック解放後に ai_gm_error 送信 (exit する)
            ai_gm_error($user_err->http_status, $user_err->error_code, $user_err->getMessage());
        }
        throw $e;
    }
    $lock->unflock($room_dir);
    return $result;
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/tokens (新規配置)
// -----------------------------------------------------------------------------

function ai_gm_handle_post_token($room_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/tokens');
    $actor_info = ai_gm_resolve_actor($auth, null);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        ai_gm_error(400, 'validation_error', '入力内容に問題があります。');
    }
    // x, y は必須
    ai_gm_token_validate_patch($body, true);

    $requested_id = isset($body['token_id']) ? (string)$body['token_id'] : '';
    $secret = !empty($body['secret']);
    if ($requested_id !== '') {
        ai_gm_token_validate_id($requested_id);
    }
    // 秘匿操作はスコープ必須 (作成時も)
    if ($secret) {
        ai_gm_token_check_secret_access($auth, 'chessmanOtB_dummy');
    }

    $created = ai_gm_token_with_map_data($room_id, function (&$tokens) use ($body, $requested_id, $secret) {
        // ID 重複チェック
        if ($requested_id !== '') {
            foreach ($tokens as $t) {
                if ($t['fields'][0] === $requested_id) {
                    throw new AiGmTokenUserError(409, 'conflict', 'その token_id は既に存在します。');
                }
            }
            $token_id = $requested_id;
            // 要求 ID が OtB プレフィックスなら実質秘匿
            if (ai_gm_token_is_secret($token_id) && !$secret) {
                // 一応整合させる (secret=false 指定でも id で秘匿扱いになる)
            }
        } else {
            $token_id = ai_gm_token_new_id($tokens, $secret);
        }
        $z = ai_gm_token_next_z_index($tokens);
        $fields = [
            $token_id,                                                    // [0] id
            (string)($body['image_url'] ?? ''),                           // [1] image_url
            (string)(int)$body['y'],                                      // [2] top (y)
            (string)(int)$body['x'],                                      // [3] left (x)
            (string)(int)($body['width_px'] ?? 50),                       // [4] width_px
            (string)(int)($body['height_px'] ?? 50),                      // [5] height_px
            '',                                                           // [6] 未使用
            (string)($body['display_name'] ?? ''),                        // [7] display_name
            (string)(int)($body['rotation_deg'] ?? 0),                    // [8] rotation_deg
            (string)$z,                                                   // [9] z_index
        ];
        $tokens[] = ['raw' => '', 'fields' => $fields];
        return $fields;
    });

    $event_seq = ai_gm_hook_event($room_id, 'token_placed', $actor_info['actor'], [
        'token_id'     => $created[0],
        'x'            => (int)$created[3],
        'y'            => (int)$created[2],
        'width_px'     => (int)$created[4],
        'height_px'    => (int)$created[5],
        'display_name' => $created[7],
        'image_url'    => $created[1],
        'secret'       => ai_gm_token_is_secret($created[0]),
        'actor_mode'   => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(201, [
        'token' => ai_gm_token_to_json($created),
        'seq'   => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// POST /rooms/{room_id}/tokens/{token_id}/move
// -----------------------------------------------------------------------------

function ai_gm_handle_post_token_move($room_id, $token_id) {
    $auth = ai_gm_require_write_auth($room_id, 'POST', '/rooms/' . $room_id . '/tokens/' . $token_id . '/move');
    $actor_info = ai_gm_resolve_actor($auth, null);

    ai_gm_token_validate_id($token_id);
    ai_gm_token_check_secret_access($auth, $token_id);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    ai_gm_token_validate_patch($body, true); // x,y 必須

    $result = ai_gm_token_with_map_data($room_id, function (&$tokens) use ($token_id, $body) {
        foreach ($tokens as $idx => $t) {
            if ($t['fields'][0] === $token_id) {
                $from = ['x' => (int)$t['fields'][3], 'y' => (int)$t['fields'][2]];
                $tokens[$idx]['fields'] = ai_gm_token_update_fields($t['fields'], ['x' => $body['x'], 'y' => $body['y']]);
                return [
                    'fields' => $tokens[$idx]['fields'],
                    'from'   => $from,
                    'to'     => ['x' => (int)$body['x'], 'y' => (int)$body['y']],
                ];
            }
        }
        throw new AiGmTokenUserError(404, 'not_found', '対象のコマが見つかりません。');
    });

    $event_seq = ai_gm_hook_event($room_id, 'token_moved', $actor_info['actor'], [
        'token_id'   => $token_id,
        'from'       => $result['from'],
        'to'         => $result['to'],
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'token' => ai_gm_token_to_json($result['fields']),
        'seq'   => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// PATCH /rooms/{room_id}/tokens/{token_id} (属性変更)
// -----------------------------------------------------------------------------

function ai_gm_handle_patch_token($room_id, $token_id) {
    $auth = ai_gm_require_write_auth($room_id, 'PATCH', '/rooms/' . $room_id . '/tokens/' . $token_id);
    $actor_info = ai_gm_resolve_actor($auth, null);

    ai_gm_token_validate_id($token_id);
    ai_gm_token_check_secret_access($auth, $token_id);

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    ai_gm_token_validate_patch($body, false);

    $changed_fields = array_keys(array_intersect_key($body, array_flip([
        'x', 'y', 'width_px', 'height_px', 'display_name', 'image_url', 'rotation_deg', 'z_index',
    ])));

    $result = ai_gm_token_with_map_data($room_id, function (&$tokens) use ($token_id, $body) {
        foreach ($tokens as $idx => $t) {
            if ($t['fields'][0] === $token_id) {
                $tokens[$idx]['fields'] = ai_gm_token_update_fields($t['fields'], $body);
                return $tokens[$idx]['fields'];
            }
        }
        throw new AiGmTokenUserError(404, 'not_found', '対象のコマが見つかりません。');
    });

    $event_seq = ai_gm_hook_event($room_id, 'token_updated', $actor_info['actor'], [
        'token_id'       => $token_id,
        'changed_fields' => $changed_fields,
        'actor_mode'     => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'token'          => ai_gm_token_to_json($result),
        'changed_fields' => $changed_fields,
        'seq'            => $event_seq,
    ]);
}

// -----------------------------------------------------------------------------
// DELETE /rooms/{room_id}/tokens/{token_id}
// -----------------------------------------------------------------------------

function ai_gm_handle_delete_token($room_id, $token_id) {
    $auth = ai_gm_require_write_auth($room_id, 'DELETE', '/rooms/' . $room_id . '/tokens/' . $token_id);
    $actor_info = ai_gm_resolve_actor($auth, null);

    ai_gm_token_validate_id($token_id);
    ai_gm_token_check_secret_access($auth, $token_id);

    ai_gm_token_with_map_data($room_id, function (&$tokens) use ($token_id) {
        foreach ($tokens as $idx => $t) {
            if ($t['fields'][0] === $token_id) {
                array_splice($tokens, $idx, 1);
                return true;
            }
        }
        throw new AiGmTokenUserError(404, 'not_found', '対象のコマが見つかりません。');
    });

    $event_seq = ai_gm_hook_event($room_id, 'token_removed', $actor_info['actor'], [
        'token_id'   => $token_id,
        'actor_mode' => $actor_info['actor_mode'],
    ]);

    ai_gm_json_response(200, [
        'deleted'  => true,
        'token_id' => $token_id,
        'seq'      => $event_seq,
    ]);
}

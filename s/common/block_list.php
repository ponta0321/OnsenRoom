<?php
/*========================================================================
ルーム単位 ブロックリスト (2026-12-31 v1.3 新設)

ホストが「このユーザー/アプリ/IP はルームへの接続を拒否する」設定を
記録するための永続ストア。ブラウザ入室 (roomin.php) と Bearer API
(api_bootstrap_handlers.php + api_auth.php) の両経路で判定される。

ファイル: r/n/<room_id>/block_list.php (secret_comment_list.php 流儀の
PHP 配列リテラル)

形式:
  <?php
  $block_data['ips']           = ['14.13.49.96', ...];
  $block_data['principal_ids'] = ['spam001', ...];
  $block_data['app_ids']       = ['bad-app.v1.0', ...];
  $block_data['history']       = [
      ['at'=>'ISO8601','by'=>'host_pid','scope'=>'ip|pid|app',
       'value'=>'...', 'target_nick'=>'?', 'target_pid'=>'?',
       'target_ip'=>'?', 'target_app'=>'?', 'action'=>'add|remove'],
      ...
  ];

history は最新 200 件まで (古いものから捨てる)。

すべての関数は AI GM 無効/有効に関係なく動作する。失敗しても呼び出し元を
落とさない (全例外を握りつぶして error_log)。
========================================================================*/

const BLOCK_LIST_HISTORY_MAX = 200;

/**
 * ブロックリスト読み出し。存在しないなら空配列を返す。
 */
function block_list_load($room_dir) {
    $file = rtrim($room_dir, '/') . '/block_list.php';
    $block_data = [
        'ips' => [],
        'principal_ids' => [],
        'app_ids' => [],
        'history' => [],
    ];
    if (!file_exists($file)) return $block_data;
    try {
        include $file;
    } catch (Throwable $e) {
        error_log('[block_list] load failed: ' . $e->getMessage());
        return [
            'ips' => [],
            'principal_ids' => [],
            'app_ids' => [],
            'history' => [],
        ];
    }
    // キー欠損の防御
    foreach (['ips','principal_ids','app_ids','history'] as $k) {
        if (!isset($block_data[$k]) || !is_array($block_data[$k])) {
            $block_data[$k] = [];
        }
    }
    return $block_data;
}

/**
 * ブロックリスト書き込み。
 * .php 暗黙保護 (出力ゼロ、閉じタグなし、代入のみ)。
 */
function block_list_save($room_dir, $block_data) {
    $file = rtrim($room_dir, '/') . '/block_list.php';
    $block_data['ips']           = array_values(array_unique($block_data['ips'] ?? []));
    $block_data['principal_ids'] = array_values(array_unique($block_data['principal_ids'] ?? []));
    $block_data['app_ids']       = array_values(array_unique($block_data['app_ids'] ?? []));
    // history は末尾 N 件保持
    $hist = $block_data['history'] ?? [];
    if (count($hist) > BLOCK_LIST_HISTORY_MAX) {
        $hist = array_slice($hist, -BLOCK_LIST_HISTORY_MAX);
    }
    $block_data['history'] = array_values($hist);

    $out = "<?php\n";
    $out .= '$block_data=' . var_export($block_data, true) . ";\n";
    $result = @file_put_contents($file, $out, LOCK_EX);
    if ($result === false) {
        error_log('[block_list] save failed: ' . $file);
        return false;
    }
    @chmod($file, 0600);
    return true;
}

/**
 * 判定: いずれかのキー (ip / principal_id / app_id) がブロック済みか。
 *
 * @param string $room_dir
 * @param string|null $client_ip
 * @param string|null $principal_id
 * @param string|null $app_id
 * @return array|false マッチした ['scope'=>'ip|pid|app','value'=>'...'] or false
 */
function block_list_match($room_dir, $client_ip = null, $principal_id = null, $app_id = null) {
    $data = block_list_load($room_dir);
    if ($client_ip !== null && $client_ip !== '' && in_array($client_ip, $data['ips'], true)) {
        return ['scope' => 'ip', 'value' => $client_ip];
    }
    if ($principal_id !== null && $principal_id !== '' && in_array($principal_id, $data['principal_ids'], true)) {
        return ['scope' => 'pid', 'value' => $principal_id];
    }
    if ($app_id !== null && $app_id !== '' && in_array($app_id, $data['app_ids'], true)) {
        return ['scope' => 'app', 'value' => $app_id];
    }
    return false;
}

/**
 * ブロック追加。
 * $scope: 'ip' | 'pid' | 'app'
 * $meta: ['by'=>'host_pid', 'target_nick'=>'?','target_pid'=>'?','target_ip'=>'?','target_app'=>'?']
 *
 * @return bool 追加できたか (既に登録済みなら false)
 */
function block_list_add($room_dir, $scope, $value, $meta = []) {
    $data = block_list_load($room_dir);
    $key_map = ['ip'=>'ips','pid'=>'principal_ids','app'=>'app_ids'];
    if (!isset($key_map[$scope])) return false;
    $key = $key_map[$scope];
    if (in_array($value, $data[$key], true)) return false;
    $data[$key][] = $value;
    $data['history'][] = array_merge([
        'at'     => date('c'),
        'scope'  => $scope,
        'value'  => $value,
        'action' => 'add',
    ], $meta);
    return block_list_save($room_dir, $data);
}

/**
 * ブロック解除。
 * @return bool 解除できたか (もともと無ければ false)
 */
function block_list_remove($room_dir, $scope, $value, $meta = []) {
    $data = block_list_load($room_dir);
    $key_map = ['ip'=>'ips','pid'=>'principal_ids','app'=>'app_ids'];
    if (!isset($key_map[$scope])) return false;
    $key = $key_map[$scope];
    $idx = array_search($value, $data[$key], true);
    if ($idx === false) return false;
    array_splice($data[$key], $idx, 1);
    $data['history'][] = array_merge([
        'at'     => date('c'),
        'scope'  => $scope,
        'value'  => $value,
        'action' => 'remove',
    ], $meta);
    return block_list_save($room_dir, $data);
}

<?php
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Cache-Control: post-check=0, pre-check=0',false);
header('Pragma: no-cache');
header('Expires: Sat, 26 Jul 1997 05:00:00 GMT');
header('Last-Modified: '.gmdate( 'D, d M Y H:i:s' ).' GMT');
session_start();
require('./s/common/core.php');
require(DIR_ROOT.'s/common/function.php');
require(DIR_ROOT.'s/common/exefunction.php');
// AI GM 連携: 恒久デバッグログ (AI_GM_DEBUG_LOG=true 時のみ出力)
if (file_exists(DIR_ROOT.'s/common/ai_gm_log.php')) {
    require_once DIR_ROOT.'s/common/ai_gm_log.php';
    if (function_exists('ai_gm_debug')) {
        ai_gm_debug('roomin.enter', array(
            'GET' => $_GET,
            'POST_keys' => array_keys($_POST),
            'has_room_name_POST' => isset($_POST['room_name']),
            'has_rn_GET' => isset($_GET['rn']),
            'SESSION_keys' => array_keys($_SESSION ?: array()),
            'REFERER' => $_SERVER['HTTP_REFERER'] ?? null,
            'REMOTE_ADDR' => $_SERVER['REMOTE_ADDR'] ?? null,
        ));
    }
}
function checkAvailablePassString($pass_string,$pass_min_lenght=0,$pass_man_lenght=100){
	if(preg_match('/^[0-9a-zA-Z]+$/',$pass_string)){
		$pass_lenght=mb_strlen($pass_string);
		if($pass_min_lenght<=$pass_lenght){
			if($pass_man_lenght>=$pass_lenght){
				return true;
			}
		}
	}
	return false;
}
$login_flag=false;
$principal_id='';
if(!empty($_GET['pr'])){
	$principal_id=$_GET['pr'];
	$login_flag=true;
}elseif(!empty($_POST['principal_id'])){
	$principal_id=$_POST['principal_id'];
	$login_flag=true;
}
if(!empty($_GET['tk'])){
    setcookie('room_token',$_GET['tk'],time()+86400,'/',THIS_DOMAIN);
    $_COOKIE['room_token']=$_GET['tk'];
}elseif(!empty($_POST['room_token'])){
    setcookie('room_token',$_POST['room_token'],time()+86400,'/',THIS_DOMAIN);
    $_COOKIE['room_token']=$_POST['room_token'];
}
if($login_flag===true){
	if(checkAvailablePassString($principal_id)===false){
		if (function_exists('ai_gm_warn')) {
			ai_gm_warn('roomin.err2', array('principal_id' => $principal_id, 'lobby_url_defined' => isset($lobby_url)));
		}
		$err_lobby = isset($lobby_url) ? $lobby_url : URL_ROOT;
		header('Location: '.$err_lobby.'roomout.php?err=2') ;
		exit;
	}
}
$room_type='pc';
if(!empty($_GET['rt'])){
	$room_type=$_GET['rt'];
}elseif(!empty($_POST['room_type'])){
	$room_type=$_POST['room_type'];
}
$nick_name=$principal_id;
if(!empty($_GET['nm'])){
	$nick_name=$_GET['nm'];
}elseif(!empty($_POST['nick_name'])){
	$nick_name=$_POST['nick_name'];
}
$lobby_url=URL_ROOT;
if(!empty($_GET['lu'])){
	$lobby_url=$_GET['lu'];
}elseif(!empty($_POST['lobby'])){
	$lobby_url=$_POST['lobby'];
}
$lobby_url=rtrim($lobby_url,'/').'/';
$room_name='';
if(!empty($_GET['rn'])){
	$room_name=basename($_GET['rn']);
}elseif(!empty($_POST['room_name'])){
	$room_name=basename($_POST['room_name']);
}else{
	if (function_exists('ai_gm_warn')) {
		ai_gm_warn('roomin.err4', array(
			'reason' => 'rn empty',
			'GET' => $_GET,
			'POST_keys' => array_keys($_POST),
			'REFERER' => $_SERVER['HTTP_REFERER'] ?? null,
		));
	}
	header('Location: '.$lobby_url.'roomout.php?err=4') ;
	exit;
}
if (function_exists('ai_gm_debug')) {
	ai_gm_debug('roomin.room_resolved', array('room_name' => $room_name, 'source' => isset($_GET['rn']) ? 'GET' : 'POST'));
}
$room_dir=DIR_ROOT.'r/n/'.$room_name.'/';
$room_file=$room_dir.'data.xml';
$room_mirror_file=$room_dir.'data-mirror.xml';
if(!file_exists($room_file)){
	if (function_exists('ai_gm_warn')) {
		ai_gm_warn('roomin.err1', array('room_file' => $room_file, 'room_dir' => $room_dir));
	}
	header('Location: '.$lobby_url.'roomout.php?err=1') ;
	exit;
}
// v1.3 2026-12-31: ブロックリスト判定 (ホストが設定した IP/PID 排斥)
if(file_exists(DIR_ROOT.'s/common/block_list.php')){
	require_once DIR_ROOT.'s/common/block_list.php';
	$__client_ip=function_exists('getClientIP')?getClientIP():($_SERVER['REMOTE_ADDR']??'');
	$__block_hit=block_list_match($room_dir,$__client_ip,$principal_id,null);
	if($__block_hit!==false){
		if(function_exists('ai_gm_warn')){
			ai_gm_warn('roomin.err10',array(
				'reason'=>'blocked',
				'scope'=>$__block_hit['scope'],
				'value_masked'=>substr($__block_hit['value'],0,6).'***',
			));
		}
		header('Location: '.$lobby_url.'roomout.php?err=10') ;
		exit;
	}
}
if(!checkPlayerCapacity($serv_delay_facter)){
	if (function_exists('ai_gm_warn')) {
		ai_gm_warn('roomin.err9', array('serv_delay_facter' => $serv_delay_facter ?? null));
	}
	header('Location: '.$lobby_url.'roomout.php?err=9') ;
	exit;
}
$load_avg=checkLoadAvg(CPU_CORE);
if($load_avg[0]>ALLOWABLE_LOAD_LIMIT){
	if (function_exists('ai_gm_warn')) {
		ai_gm_warn('roomin.err10', array('load_avg' => $load_avg, 'limit' => ALLOWABLE_LOAD_LIMIT));
	}
	header('Location: '.$lobby_url.'roomout.php?err=10') ;
	exit;
}
$observer_flag=0; // 0=参加者 1=見学者
if(!empty($_GET['ro'])){
	$observer_flag=$_GET['ro'];
}elseif(!empty($_POST['room_observer'])){
	$observer_flag=$_POST['room_observer'];
}
if($observer_flag!=1){
	$observer_flag=0;
}
$exfilelock=new classFileLock($room_dir,$room_name.'_lockfile',5);
if($exfilelock->flock($room_dir)){
	if(($xml=autoloadXmlFile($room_file,$room_mirror_file))===false){
		if (function_exists('ai_gm_warn')) {
			ai_gm_warn('roomin.err8a', array('reason' => 'autoloadXmlFile failed', 'room_file' => $room_file));
		}
		$exfilelock->unflock($room_dir);
		header('Location: '.$lobby_url.'roomout.php?err=8') ;
		exit;
	}
	if (function_exists('ai_gm_debug')) {
		ai_gm_debug('roomin.xml_loaded', array('tour' => isset($xml->head->tour) ? (int)$xml->head->tour : null, 'password_set' => isset($xml->head->password) && (string)$xml->head->password !== ''));
	}
	// ルームデータ補完
	complementRoomData($xml);
	// ルームデータ旧→新コンバート
	convertRoomData($xml);
	// 公式鯖のみの処理
	if(file_exists(DIR_ROOT.'s/common/kousiki.php')){
		@include(DIR_ROOT.'s/common/kousiki.php');
	}
	if(((int)$xml->head->tour==1)&&($observer_flag==1)){
		if (function_exists('ai_gm_warn')) {
			ai_gm_warn('roomin.err6', array('reason' => 'observer forbidden in tour room'));
		}
		$exfilelock->unflock($room_dir);
		header('Location: '.$lobby_url.'roomout.php?err=6') ;
		exit;
	}
	// 本人の情報を取得
	$playerid_for_count='_guest';
	if(!empty($principal_id)){
		$playerid_for_count=$principal_id;
	}else{
		if($observer_flag!=1){
			if (function_exists('ai_gm_warn')) {
				ai_gm_warn('roomin.err2b', array('reason' => 'empty principal and not observer'));
			}
			$exfilelock->unflock($room_dir);
			header('Location: '.$lobby_url.'roomout.php?err=2') ;
			exit;
		}else{
			$playerid_for_count=getClientIP();
			if(empty($nick_name)){
				$nick_name='ゲスト';
			}
		}
	}
	$room_pass='';
	if(!empty($_GET['rp'])){
		$room_pass=$_GET['rp'];
	}elseif(!empty($_POST['room_pass'])){
		$room_pass=$_POST['room_pass'];
	}
	// AI GM 有効ルームでは data.xml <password/> が空化され、実パスワードは
	// room_auth.php に退避される (§5.1 秘匿分離)。room_auth.php を優先参照。
	$effective_room_password = (string)$xml->head->password;
	if (file_exists(DIR_ROOT.'s/common/ai_gm_room_auth.php')) {
		require_once DIR_ROOT.'s/common/ai_gm_room_auth.php';
		if (function_exists('ai_gm_room_auth_load_password')) {
			$stored = ai_gm_room_auth_load_password($room_dir);
			if ($stored !== null) {
				$effective_room_password = $stored;
			}
		}
	}
	if(($effective_room_password!=$room_pass)&&($observer_flag!=1)){
		if (function_exists('ai_gm_warn')) {
			ai_gm_warn('roomin.err3', array(
				'reason' => 'password mismatch',
				'xml_pass_len' => strlen((string)$xml->head->password),
				'effective_pass_len' => strlen($effective_room_password),
				'posted_pass_len' => strlen((string)$room_pass),
				'xml_pass_empty' => (string)$xml->head->password === '',
				'effective_from_auth' => $effective_room_password !== (string)$xml->head->password,
				'posted_pass_empty' => (string)$room_pass === '',
			));
		}
		$exfilelock->unflock($room_dir);
		header('Location: '.$lobby_url.'roomout.php?err=3') ;
		exit;
	}
	if($observer_flag!=1){
		$say_time=time();
		$say_man='システム';
		$contentComment=$xml->body->addChild('content');
		$contentComment->addAttribute('id',creatChatMsgId());
		$contentComment->addChild('date',$say_time);
		$comment=$nick_name.'さんが、入室しました。';
		$contentComment->addChild('text',htmlentities($comment,ENT_XML1));
		$contentComment->addChild('chat_color','#909090');
		$contentComment->addChild('ctyp',4); // 4 = システムメッセージ (v1.3 2026-12-31 新設)
		$contentComment->addChild('author',htmlentities($say_man));
	}
	// ルームの保存
	if(saveRoomXmlFile($xml,$room_file,$playerid_for_count,$nick_name,$observer_flag)){
		// phpログ保存
		@include(DIR_ROOT.'s/common/exewritelog.php');
		// AI GM 連携: participant_joined イベント (AI GM 有効ルームのみ)
		require_once DIR_ROOT.'s/common/ai_gm_event_hook.php';
		ai_gm_hook_event($room_name, 'participant_joined', 'user:'.$principal_id, array(
			'participant_id' => $principal_id,
			'nick_name'      => $nick_name,
			'role'           => $observer_flag==1 ? 'observer' : 'player',
			'actor_mode'     => 'human',
		));
	}else{
		if (function_exists('ai_gm_warn')) {
			ai_gm_warn('roomin.err8b', array('reason' => 'saveRoomXmlFile failed', 'room_file' => $room_file));
		}
		$exfilelock->unflock($room_dir);
		header('Location: '.$lobby_url.'roomout.php?err=8') ;
		exit;
	}
	// 人数確認ファイルの保存 add.2016.11.07
	$room_list=new classRoomList;
	$room_list->update($room_name,(string)$xml->head->login_players,(string)$xml->head->game_dicebot);
}else{
	if (function_exists('ai_gm_warn')) {
		ai_gm_warn('roomin.err8c', array('reason' => 'flock failed', 'room_dir' => $room_dir));
	}
	$exfilelock->unflock($room_dir);
	header('Location: '.$lobby_url.'roomout.php?err=8') ;
	exit;
}
if (function_exists('ai_gm_debug')) {
	ai_gm_debug('roomin.before_session_save', array('room_name' => $room_name, 'principal_id' => $principal_id, 'nick_name' => $nick_name, 'room_type' => $room_type));
}
$exfilelock->unflock($room_dir);

// ルームへプレイヤー情報を転送
$_SESSION['room_name']=$room_name;
$_SESSION['room_pass']=$room_pass;
$_SESSION['principal_id']=$principal_id;
$_SESSION['lobby_url']=$lobby_url;
$_SESSION['nick_name']=$nick_name;
$_SESSION['observer_flag']=$observer_flag;
if (function_exists('ai_gm_debug')) {
	ai_gm_debug('roomin.redirect', array(
		'to' => $room_type=='sp' ? URL_ROOT.'room-sp.php' : URL_ROOT.'room.php',
		'session_id' => session_id(),
		'session_name' => session_name(),
		'SESSION_keys' => array_keys($_SESSION),
	));
}
if($room_type=='sp'){
	header('Location: '.URL_ROOT.'room-sp.php');
}else{
	header('Location: '.URL_ROOT.'room.php');
}
exit;
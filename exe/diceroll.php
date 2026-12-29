<?php
    require('../s/common/core.php');
    require(DIR_ROOT.'s/common/exefunction.php');
    $result=false;
    $count_number=1;
    if(!empty($_POST['dcn'])){
        $count_number=$_POST['dcn'];
    }
    $dice_surface=6;
    if(!empty($_POST['ds'])){
        $dice_surface=$_POST['ds'];
    }
    $chat_color='#000000';
    if(!empty($_POST['chat_color'])){
        $chat_color=$_POST['chat_color'];
    }
    $call_name='ななし';
    if(!empty($_POST['call_name'])){
        $call_name=$_POST['call_name'];
    }
    $chat_type=1;
    if(!empty($_POST['chat_type'])){
        $chat_type=$_POST['chat_type'];
    }
    $principal='';
    if(!empty($_POST['principal'])){
        $principal=$_POST['principal'];
    }
    $nick_name='';
    if(!empty($_POST['nick_name'])){
        $nick_name=$_POST['nick_name'];
    }else{
        $nick_name=$principal;
    }
    $room_id='';
    $room_dir='';
    $room_file='';
    $room_mirror_file='';
    if(!empty($_POST['xml'])){
        $room_id=basename($_POST['xml']);
        $room_dir=DIR_ROOT.'r/n/'.$room_id.'/';
        $room_file=$room_dir.'data.xml';
        $room_mirror_file=$room_dir.'data-mirror.xml';
        if(file_exists($room_file)){
            $result=true;
        }
    }
    $exfilelock=new classFileLock($room_dir,$room_id.'_lockfile',5);
    if($exfilelock->flock($room_dir)){
        if($result==true){
            // ルームファイルの読み込み
            if(($room_xml=autoloadXmlFile($room_file,$room_mirror_file))===false){
                $exfilelock->unflock($room_dir);
                exit;
            }
            $comment='';
            $say_man='システム';
            $BContent=$room_xml->body->addChild('content');
            $say_time=time();
			$comment_id=creatChatMsgId($principal,$say_time);
            $BContent->addAttribute('id',$comment_id);
            // 複数ユーザー同時ロールは TRPG 進行上頻発するため silent drop しない。
            // 全ロールを常に受理し、d_surface/d_number/d_result と dr_count (ドラム停止予定時刻) を更新する。
            // ファイルロック (classFileLock) で書込はシリアライズ済み、XML 整合性は維持。
            {
                $str_surface='';
                $str_daice='';
                $total_roll=0;
                $dice=array();
                $total_roll=rollDice($count_number,$dice_surface,$dice,DICE_ROLL_LIMIT,DICE_SURFACE_LIMIT);
                $comment=$call_name.'さんのロール('.$count_number.'D'.$dice_surface.') → '.$total_roll.' (';
                $i=0;
                foreach($dice as $value){
                    if($i!=0){
                        $str_surface.=',';
                        $str_daice.=',';
                    }
                    $str_surface.=$value[0];
                    $str_daice.=$value[1];
                    $i++;
                }
                $comment.=$str_daice.')';
                $room_xml->head->dice_roll->dr_count=$say_time+2;
                $room_xml->head->dice_roll->dr_surface=$dice_surface;
                $room_xml->head->dice->d_surface=$str_surface;
                $room_xml->head->dice->d_number=$str_daice;
                $room_xml->head->dice->d_result=$total_roll;
                $BContent->addChild('date',$say_time+2);
                $BContent->addChild('text',htmlentities($comment,ENT_XML1));
                $BContent->addChild('chat_color',$chat_color);
                $BContent->addChild('ctyp',$chat_type);
                $BContent->addChild('author',htmlentities($say_man,ENT_XML1));
                // ルームの保存
                if(saveRoomXmlFile($room_xml,$room_file,$principal,$nick_name,0)){
                    // phpログ保存
                    @include(DIR_ROOT.'s/common/exewritelog.php');
                    // AI GM 連携: dice_rolled イベント + history.sqlite 構造化保存
                    require_once DIR_ROOT.'s/common/ai_gm_event_hook.php';
                    $ai_gm_rands = array();
                    foreach($dice as $dv){ $ai_gm_rands[] = (int)$dv[1]; }
                    $ai_gm_dice_id = 'd_'.bin2hex(random_bytes(8));
                    ai_gm_hook_event($room_id, 'dice_rolled', 'user:'.$principal, array(
                        'dice_id'      => $ai_gm_dice_id,
                        'message_id'   => $comment_id,
                        'character_id' => null,
                        'command'      => $count_number.'d'.$dice_surface,
                        'system'       => 'onsen_internal',
                        'rands'        => $ai_gm_rands,
                        'total'        => (int)$total_roll,
                        'success'      => null,
                        'secret'       => false,
                        'recipients'   => array(),
                        'raw_text'     => $comment,
                        'actor_mode'   => 'human',
                    ));
                    // history.sqlite dice_results にも記録
                    if(defined('AI_GM_RUNTIME_ENABLED') && AI_GM_RUNTIME_ENABLED && function_exists('ai_gm_room_db')){
                        try {
                            $ai_gm_meta_pdo = ai_gm_meta_db();
                            $ai_gm_stmt = $ai_gm_meta_pdo->prepare('SELECT ai_gm_enabled FROM rooms WHERE room_id = ?');
                            $ai_gm_stmt->execute(array($room_id));
                            if((int)$ai_gm_stmt->fetchColumn() === 1){
                                $ai_gm_history = ai_gm_room_db($room_id, 'history');
                                $ai_gm_ins = $ai_gm_history->prepare('INSERT INTO dice_results (dice_id, message_id, character_id, command, system, rands_json, total, success, secret, recipients, occurred_at, raw_text) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, 0, NULL, ?, ?)');
                                $ai_gm_ins->execute(array(
                                    $ai_gm_dice_id, $comment_id, null,
                                    $count_number.'d'.$dice_surface, 'onsen_internal',
                                    json_encode($ai_gm_rands), (int)$total_roll,
                                    date('c'), $comment,
                                ));
                            }
                        } catch (Throwable $e) {
                            error_log('[AI GM] dice_results insert failed: '.$e->getMessage());
                        }
                    }
                }else{
                    echo 'ERR=情報を更新できませんでした。';
                }
            }
        }
    }else{
        echo 'ERR=アクセスが集中したため送信に失敗しました。';
    }
    $exfilelock->unflock($room_dir);
    exit;
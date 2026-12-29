<div class="room_setting_box">
    <p>BGMの音量</p>
    <p style="margin-top:5px;">MIN&nbsp;<input id="game_music_volume" type="range" name="music_volume" value="<?=$music_volume;?>" min="0" max="99" step="1" style="width:120px;vertical-align:middle;" />&nbsp;MAX</p>
</div>
<div class="room_setting_box_wb">
    <p>ウィンドウ背景色</p>
    <p style="margin-top:5px;">
        <input id="window_bg_color_picker" type="color" value="<?=$window_bg_color;?>" onChange="setWindowBgColor();setCookieSettingData();" style="vertical-align:middle;width:40px;height:28px;padding:0;cursor:pointer;" />&nbsp;
        <input id="window_bg_color_text" type="text" value="<?=$window_bg_color;?>" onChange="syncWindowBgColorText();setCookieSettingData();" maxlength="7" style="width:80px;vertical-align:middle;font-family:monospace;" />&nbsp;
        <input type="button" value="初期値" onClick="document.getElementById('window_bg_color_picker').value='#FFFFFF';document.getElementById('window_bg_color_text').value='#FFFFFF';setWindowBgColor();setCookieSettingData();" style="padding:3px 8px;" />
    </p>
    <p style="margin-top:5px;">ウィンドウ透過度</p>
    <p style="margin-top:5px;">透明&nbsp;<input id="window_bg_alpha" type="range" value="<?=$window_bg_alpha;?>" min="0" max="100" step="1" onInput="setWindowBgColor();" onChange="setCookieSettingData();" style="width:120px;vertical-align:middle;" />&nbsp;不透明&nbsp;<span id="window_bg_alpha_value" style="font-family:monospace;"><?=$window_bg_alpha;?>%</span></p>
</div>
<div class="room_setting_box_wb">
    <p>座標の表示</p>
    <p style="margin-top:5px;"><input id="game_bn_display" type="checkbox" style="vertical-align:middle;" value="1" onClick="displayBoardNumber();setCookieSettingData();" <?=($bn_notdisplay!=0?'checked="checked"':'');?> />&nbsp;表示しない</p>
</div>
<div class="room_setting_box_wb">
    <p>3Dダイス演出</p>
    <p style="margin-top:5px;"><input id="dice3d_enabled" type="checkbox" style="vertical-align:middle;" onChange="setDice3DEnabled();" />&nbsp;無効にする</p>
    <p style="margin-top:5px;">ダイスが消えるまでの時間 (秒、1〜20)</p>
    <p style="margin-top:5px;">1&nbsp;<input id="dice3d_hold" type="range" min="1" max="20" step="1" value="5" style="width:120px;vertical-align:middle;" onInput="updateDice3DHoldLabel();" onChange="setDice3DHold();" />&nbsp;20&nbsp;<span id="dice3d_hold_value" style="font-family:monospace;">5</span>秒</p>
    <p style="margin-top:5px;">ダイスの透過度</p>
    <p style="margin-top:5px;">透明&nbsp;<input id="dice3d_opacity" type="range" min="0" max="100" step="1" value="100" style="width:120px;vertical-align:middle;" onInput="updateDice3DOpacityLabel();" onChange="setDice3DOpacity();" />&nbsp;不透明&nbsp;<span id="dice3d_opacity_value" style="font-family:monospace;">100</span>%</p>
    <p style="margin-top:5px;"><input type="button" value="初期値" onClick="resetDice3DSettings();" style="padding:3px 8px;" /></p>
</div>
<div class="room_setting_box_wb">
    <p>チャットの文字サイズ</p>
    <p><select id="game_cs_setting_select" onChange="setCSfontSize();setCookieSettingData();" style="padding:2px 4px;min-width:160px;font-size:10px;">
        <option value="10px" <?=($chat_font_size=='10px'?'selected="selected"':'');?>>小さい</option>
        <option value="12px" <?=($chat_font_size=='12px'?'selected="selected"':'');?>>標準</option>
        <option value="14px" <?=($chat_font_size=='14px'?'selected="selected"':'');?>>大きい</option>
        <option value="16px" <?=($chat_font_size=='16px'?'selected="selected"':'');?>>最大</option>
    </select></p>
    <p style="margin-top:5px;">新着コメントの着信音</p>
    <p><select id="game_chat_se" onChange="setCookieSettingData();" style="padding:2px 4px;min-width:160px;font-size:10px;">
        <option value="false" <?=($chat_sound=='false'?'selected="selected"':'');?>>鳴らさない</option>
        <option value="true" <?=($chat_sound=='true'?'selected="selected"':'');?>>鳴らす</option>
    </select></p>
    <p style="margin-top:5px;">着信音の音量</p>
    <p style="margin-top:5px;">MIN&nbsp;<input id="chat_sound_vol" type="range" name="chat_sound_vol" value="<?=$chat_sound_vol;?>" min="0" max="99" step="1" style="width:120px;vertical-align:middle;" />&nbsp;MAX</p>
</div>
<script>
    // ウィンドウ背景色・透過度の適用 (全ポップアップに反映)
    function setWindowBgColor(){
        var hex=document.getElementById('window_bg_color_picker').value;
        var alpha=parseInt(document.getElementById('window_bg_alpha').value,10)/100;
        document.getElementById('window_bg_alpha_value').textContent=document.getElementById('window_bg_alpha').value+'%';
        // text 入力欄も同期
        document.getElementById('window_bg_color_text').value=hex.toUpperCase();
        // HEX → RGB
        var r=parseInt(hex.substr(1,2),16);
        var g=parseInt(hex.substr(3,2),16);
        var b=parseInt(hex.substr(5,2),16);
        var rgba='rgba('+r+','+g+','+b+','+alpha+')';
        // 全てのポップアップウィンドウに適用
        var pws=document.getElementsByClassName('popup_window');
        for(var i=0;i<pws.length;i++){
            pws[i].style.backgroundColor=rgba;
        }
    }
    // text 入力欄からの直接入力に対応
    function syncWindowBgColorText(){
        var val=document.getElementById('window_bg_color_text').value.trim();
        if(!val.startsWith('#')) val='#'+val;
        if(/^#[0-9A-Fa-f]{6}$/.test(val)){
            document.getElementById('window_bg_color_picker').value=val.toLowerCase();
            setWindowBgColor();
        }
    }
    function displayBoardNumber(){
        if(document.getElementById('game_bn_display').checked==true){
            document.getElementById('boardnumber').style.visibility='hidden';
        }else{
            document.getElementById('boardnumber').style.visibility='visible';
        }
    }
    function setCSfontSize(){
        document.getElementById('comment_space').style.fontSize=document.getElementById('game_cs_setting_select').value;
    }
    var music_playBtn=document.getElementById('game_music_play');
    var music_stopBtn=document.getElementById('game_music_stop');
    var music_volume=document.getElementById('game_music_volume');
    var chat_sound_volume=document.getElementById('chat_sound_vol');
    music_playBtn.onclick=function(){
        var el_music_url=document.getElementById('game_music');
        el_music_url.value=document.getElementById('game_music_select').value;
        document.getElementById('game_music_state').value='play';
        audio_state='play';
        var audio = document.getElementById('game_audio');
        var volumeValue=(music_volume.value.length==1)?'0.0'+music_volume.value:'0.'+music_volume.value;
        audio.volume=volumeValue;
        if(audio.src!=el_music_url.value){
            if(el_music_url.value==''){
                if(audio.src.indexOf('sounds/se02.mp3')==-1){
                    audio.src='<?=URL_ROOT;?>/sounds/se02.mp3';
                }
            }else{
                audio.src=el_music_url.value;
            }
        }
        if(audio.loop!=null){
            if(audio.loop!=true){
                audio.loop=true;
            }
        }
        if(audio.paused==true){
            audio.play();
        }
        document.getElementById("now_music_state").innerHTML='<span style="color:#00CC00;">▶</span>';
        noneUpdateMusicStateTime=1;
        setModSettingData('game_music_state');
    };
    music_stopBtn.onclick=function(){
        document.getElementById('game_music').value=document.getElementById('game_music_select').value;
        document.getElementById('game_music_state').value='stop';
        audio_state='stop';
        var audio = document.getElementById('game_audio');
        var volumeValue=(music_volume.value.length==1)?'0.0'+music_volume.value:'0.'+music_volume.value;
        audio.src=document.getElementById('game_music').value;
        audio.volume=volumeValue;
        audio.pause();
        document.getElementById("now_music_state").innerHTML='<span style="color:#606060;">■</span>';
        noneUpdateMusicStateTime=1;
        setModSettingData('game_music_state');
    };
    document.addEventListener('DOMContentLoaded',function(){
        document.getElementById('game_audio').volume=(music_volume.value.length==1)?'0.0'+<?=$music_volume;?>:'0.'+<?=$music_volume;?>;
        music_volume.addEventListener('change',function(){
            var volumeValue=(music_volume.value.length==1)?'0.0'+music_volume.value:'0.'+music_volume.value;
            document.getElementById('game_audio').volume=volumeValue;
            setCookieSettingData()
        },false);
        document.getElementById('se_audio_1').volume=(chat_sound_volume.value.length==1)?'0.0'+<?=$chat_sound_vol;?>:'0.'+<?=$chat_sound_vol;?>;
        chat_sound_volume.addEventListener('change',function(){
            var volumeValue=(chat_sound_volume.value.length==1)?'0.0'+chat_sound_volume.value:'0.'+chat_sound_volume.value;
            document.getElementById('se_audio_1').volume=volumeValue;
            setCookieSettingData()
        },false);
        displayBoardNumber();
        setCSfontSize();
        setWindowBgColor(); // ウィンドウ背景色・透過度の初期適用
        initDice3DSettingsUI(); // 3D ダイス設定の初期反映
    });
    // ------------------------------------------------- 3D ダイス設定
    function initDice3DSettingsUI(){
        if(!window.Dice3D) return;
        var s=window.Dice3D.getSettings();
        var el_en=document.getElementById('dice3d_enabled');
        var el_hold=document.getElementById('dice3d_hold');
        var el_hold_v=document.getElementById('dice3d_hold_value');
        var el_op=document.getElementById('dice3d_opacity');
        var el_op_v=document.getElementById('dice3d_opacity_value');
        if(el_en){ el_en.checked = !s.boardEnabled; }
        if(el_hold){ el_hold.value = s.holdSeconds; }
        if(el_hold_v){ el_hold_v.textContent = s.holdSeconds; }
        if(el_op){ el_op.value = Math.round(s.opacity*100); }
        if(el_op_v){ el_op_v.textContent = Math.round(s.opacity*100); }
    }
    function setDice3DEnabled(){
        if(!window.Dice3D) return;
        var disabled = document.getElementById('dice3d_enabled').checked;
        window.Dice3D.setSettings({ boardEnabled: !disabled });
    }
    function updateDice3DHoldLabel(){
        document.getElementById('dice3d_hold_value').textContent = document.getElementById('dice3d_hold').value;
    }
    function setDice3DHold(){
        if(!window.Dice3D) return;
        var v = parseInt(document.getElementById('dice3d_hold').value, 10);
        if(isNaN(v) || v < 1) v = 1;
        window.Dice3D.setSettings({ holdSeconds: v });
        document.getElementById('dice3d_hold_value').textContent = v;
    }
    function updateDice3DOpacityLabel(){
        document.getElementById('dice3d_opacity_value').textContent = document.getElementById('dice3d_opacity').value;
    }
    function setDice3DOpacity(){
        if(!window.Dice3D) return;
        var pct = parseInt(document.getElementById('dice3d_opacity').value, 10);
        if(isNaN(pct)) pct = 100;
        window.Dice3D.setSettings({ opacity: Math.max(0, Math.min(100, pct)) / 100 });
        document.getElementById('dice3d_opacity_value').textContent = pct;
    }
    function resetDice3DSettings(){
        if(!window.Dice3D) return;
        window.Dice3D.setSettings({
            boardEnabled: true,
            windowEnabled: true,
            holdSeconds: 5,
            opacity: 1.0,
            maxDiceOnSp: 5,
        });
        initDice3DSettingsUI();
    }
    // Dice3D entry が後ロードの場合に備えて、少し遅延して再初期化
    setTimeout(function(){ initDice3DSettingsUI(); }, 500);
</script>
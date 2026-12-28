/*========================================================================
セーフティ一時停止 (Phase 3.9 Xカード相当) UI

- メインメニューの「⚠ 一時停止」ボタンから匿名発動
- 5 秒ポーリングで状態取得、active 時は全画面オーバーレイ表示
- 発動者本人 (am_i_requester=true) and/or ホスト UI でのみ「再開」ボタン
- 認証: Cookie セッション (Bearer 不使用)
========================================================================*/

(function(){
    var BASE = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '');
    var GET_URL     = BASE + 'exe/get_safety_pause.php';
    var REQUEST_URL = BASE + 'exe/request_safety_pause.php';
    var RELEASE_URL = BASE + 'exe/release_safety_pause.php';
    var POLL_INTERVAL_MS = 5000;
    var _timer = null;
    var _state = null;  // last fetched state
    var _is_host = false;

    function roomId(){
        var el = document.getElementById('id_room_id');
        return el ? el.value : '';
    }
    function myPrincipal(){
        var el = document.getElementById('id_player_id');
        return el ? el.value : '';
    }
    function detectHost(){
        if (typeof CONST_PRINCIPAL_ID !== 'undefined' && typeof CONST_ROOM_CREATOR !== 'undefined') {
            _is_host = (CONST_PRINCIPAL_ID !== '' && CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR);
        }
    }

    function escapeHtml(s){
        if (s === null || s === undefined) return '';
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
            .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    function ago(iso){
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return '';
        var secs = Math.floor((Date.now() - d.getTime()) / 1000);
        if (secs < 60) return secs + ' 秒前';
        var mins = Math.floor(secs / 60);
        if (mins < 60) return mins + ' 分前';
        var hours = Math.floor(mins / 60);
        return hours + ' 時間前';
    }

    // ------------------------------------------------------------------
    // 発動
    // ------------------------------------------------------------------
    function doRequest(){
        var msg = 'セーフティ: セッションを一時停止します。\n\n'
                + '誰かが発動したことは全員に通知されますが、「誰が押したか」は秘密です。\n\n'
                + 'よろしいですか?';
        if (!confirm(msg)) return;
        var rid = roomId();
        if (!rid) return;
        fetch(REQUEST_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: '{}',
        })
          .then(function(r){ return window.aiGmThrowIfError(r, [200]); })
          .then(function(j){
              if (j && j.state) { _state = j.state; render(); }
          })
          .catch(function(e){
              alert(window.aiGmErrorMessage(e, { op: 'セーフティ発動', context: 'general' }));
          });
    }
    window.aiGmSafetyRequest = doRequest;

    // ------------------------------------------------------------------
    // 解除
    // ------------------------------------------------------------------
    function doRelease(){
        var msg = 'セーフティ解除: セッションを再開します。\n\n'
                + '参加者全員が落ち着いていることを確認してから実行してください。\n\n'
                + 'よろしいですか?';
        if (!confirm(msg)) return;
        var rid = roomId();
        if (!rid) return;
        fetch(RELEASE_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: '{}',
        })
          .then(function(r){ return window.aiGmThrowIfError(r, [200]); })
          .then(function(j){
              if (j && j.state) { _state = j.state; render(); }
          })
          .catch(function(e){
              alert(window.aiGmErrorMessage(e, { op: 'セーフティ解除', context: 'general' }));
          });
    }
    window.aiGmSafetyRelease = doRelease;

    // ------------------------------------------------------------------
    // ポーリング
    // ------------------------------------------------------------------
    function fetchState(){
        var rid = roomId();
        if (!rid) return;
        fetch(GET_URL + '?xml=' + encodeURIComponent(rid), { credentials: 'same-origin' })
          .then(function(r){ if (r.status !== 200) throw new Error('status=' + r.status); return r.json(); })
          .then(function(j){
              _state = j;
              render();
          })
          .catch(function(_e){ /* silent, retry on next tick */ });
    }
    window.aiGmSafetyRefresh = fetchState;

    // ------------------------------------------------------------------
    // 描画
    // ------------------------------------------------------------------
    function render(){
        var overlay = document.getElementById('ai_gm_safety_overlay');
        if (!overlay) return;
        if (!_state || !_state.active) {
            overlay.style.display = 'none';
            return;
        }
        var canRelease = _is_host || !!_state.am_i_requester;
        var html = '<div class="safety_overlay_box">';
        html += '<div class="safety_overlay_icon">⚠</div>';
        html += '<h2>セーフティ発動中</h2>';
        html += '<p class="safety_overlay_msg">セッションは一時停止されています。</p>';
        html += '<p class="safety_overlay_sub">安全のため、少し休憩しましょう。</p>';
        if (_state.requested_at) {
            html += '<p class="safety_overlay_time">発動: ' + escapeHtml(ago(_state.requested_at)) + '</p>';
        }
        if (_state.am_i_requester) {
            html += '<p class="safety_overlay_self">※ あなたが発動しています (他の参加者には匿名)</p>';
        }
        if (canRelease) {
            html += '<button type="button" class="safety_overlay_release" onclick="aiGmSafetyRelease();">再開する</button>';
            if (!_is_host && _state.am_i_requester) {
                html += '<p class="safety_overlay_note">再開はあなた本人か、ホストのみ可能です。</p>';
            } else if (_is_host) {
                html += '<p class="safety_overlay_note">ホスト権限で再開できます。発動者本人も再開できます。</p>';
            }
        } else {
            html += '<p class="safety_overlay_note">再開は発動者本人またはホストのみ行えます。</p>';
        }
        html += '</div>';
        overlay.innerHTML = html;
        overlay.style.display = 'flex';
    }

    // ------------------------------------------------------------------
    // 起動
    // ------------------------------------------------------------------
    window.addEventListener('DOMContentLoaded', function(){
        detectHost();
        if (_timer) return;
        fetchState();
        _timer = setInterval(fetchState, POLL_INTERVAL_MS);
    });
})();

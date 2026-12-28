/*========================================================================
イニシアチブ機能 (Phase 3.7 v3, キャラ行統合版)

責務:
- キャラ一覧 (puw_09) 内のキャラ行から呼び出される initiative_value 保存関数
  (window.aiGmInitSaveRow, const.js から呼ばれる)
- 戦闘ツールバー (main_menu) の round/current 表示 + ボタン群
- キャラ行の現手番ハイライト更新 (window.aiGmInitUpdateHighlights)
- 旧暫定 UI (自キャラ 1 件入力欄) も互換維持

AI GM 無効ルームでは何も表示しない。
========================================================================*/

(function(){
    var BASE = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '');
    var GET_URL   = BASE + 'exe/get_initiative.php';
    var SET_URL   = BASE + 'exe/set_initiative.php';
    var INIT_API  = BASE + 'api/v1/rooms/';

    var POLL_INTERVAL_MS = 5000;
    var _timer = null;
    var _state = { round: 0, current: null, order: [] };
    var _bearer = null;

    function roomId(){
        var el = document.getElementById('id_room_id');
        return el ? el.value : '';
    }
    function myPrincipal(){
        var el = document.getElementById('id_player_id');
        return el ? el.value : '';
    }
    // Phase 3.7: イニシアチブ機能は AI GM 補助機能ではなく通常機能
    // (events hook は AI GM 有効時のみサーバ側で記録される)。
    // ここでは常に有効として扱い、既存の HP/MHP と同じようにルーム全員が使える。
    function enabled(){ return true; }

    // ------------------------------------------------------------------
    // キャラ行入力欄から呼ばれる (const.js drawCharacterList)
    // ------------------------------------------------------------------
    function aiGmInitSaveRow(charId, inputEl){
        if (!enabled()) return;
        var raw = (inputEl.value || '').trim();
        var body;
        if (raw === '') {
            body = { char_id: charId, value: null };
        } else {
            var n = parseFloat(raw);
            if (isNaN(n)) { inputEl.value = ''; return; }
            body = { char_id: charId, value: n };
        }
        var rid = roomId();
        fetch(SET_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
        })
          .then(function(r){
              if (r.status !== 200) throw new Error('HTTP ' + r.status);
              return r.json();
          })
          .then(function(){ fetchState(); })
          .catch(function(){ /* silent */ });
    }
    window.aiGmInitSaveRow = aiGmInitSaveRow;

    // ------------------------------------------------------------------
    // ツールバー描画 (puw_09 キャラ一覧内の #battle_toolbar)
    // ------------------------------------------------------------------
    function renderToolbar(){
        var label = document.getElementById('ai_gm_init_label');
        if (!label) return;
        if (_state.round > 0) {
            var cur = _state.current !== null ? _state.current : '-';
            label.textContent = 'R:' + _state.round + ' 現:' + cur;
            label.style.background = '#c33';
        } else {
            label.textContent = 'イニシ';
            label.style.background = '#666';
        }
        updateHighlights();
    }

    // キャラ行の現手番表示 (box-shadow inset のためクラス切替)
    function updateHighlights(){
        var inBattle = _state.round > 0;
        (_state.order || []).forEach(function(c){
            var row = document.getElementById('cl_' + c.char_id);
            if (row) {
                if (inBattle && c.is_current) {
                    row.classList.add('char_current');
                } else {
                    row.classList.remove('char_current');
                }
            }
            var inp = document.getElementById('init_val_' + c.char_id);
            if (inp && document.activeElement !== inp) {
                inp.value = c.initiative_value === null ? '' : String(c.initiative_value);
            }
        });
    }
    window.aiGmInitUpdateHighlights = updateHighlights;

    function fetchState(){
        if (!enabled()) return;
        var rid = roomId();
        if (!rid) return;
        fetch(GET_URL + '?xml=' + encodeURIComponent(rid), { credentials: 'same-origin' })
          .then(function(r){ if (r.status !== 200) throw new Error('status='+r.status); return r.json(); })
          .then(function(j){
              if (j && typeof j.round !== 'undefined') {
                  _state = j;
                  renderToolbar();
              }
          })
          .catch(function(){ /* silent */ });
    }

    // ------------------------------------------------------------------
    // Cookie セッション経由でボタン操作 (次 / R=1 / 終了)
    // AI GM 有効化を要求せず、既存の HP/MHP 等と同じフラット権限で動作する。
    // ------------------------------------------------------------------
    // サーバ側 code をユーザ向けの「何をすれば直るか」メッセージに変換
    function userMessageFor(code, opName){
        switch (code) {
            case 'no_participants':
                return 'イニシアチブの値が入ったキャラがいません。\n\nキャラ一覧の「イニ」欄に少なくとも 1 人のキャラの値を入力してから、もう一度お試しください。';
            case 'lock_busy':
                return 'ほかの操作と処理が重なりました。\n数秒待ってからもう一度お試しください。';
            case 'unauthorized':
                return 'ルームのセッションが切れています。\nページを再読み込みして、もう一度入室してください。';
            case 'not_found':
                return 'ルーム情報が見つかりません。\nページを再読み込みしてください。';
            case 'validation_error':
                return '入力内容に問題がありました。\nページを再読み込みしてからもう一度お試しください。';
            case 'internal_error':
                return 'サーバで予期しないエラーが発生しました。\nしばらく待ってからもう一度お試しください。';
            default:
                return (opName || '操作') + 'に失敗しました。\nしばらく待ってからもう一度お試しください。';
        }
    }

    function callInitiativeExe(exeName, body, opName){
        var rid = roomId();
        if (!rid) return;
        return fetch(BASE + 'exe/' + exeName + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body || {}),
        })
        .then(function(r){
            if (r.status === 200) return r.json();
            return r.text().then(function(t){
                var code = null;
                try { var j = JSON.parse(t); code = j && j.code; } catch(_){}
                var err = new Error('server');
                err._userCode = code;
                throw err;
            });
        })
        .then(function(){ fetchState(); })
        .catch(function(e){
            if (e && e._userCode !== undefined) {
                alert(userMessageFor(e._userCode, opName));
            } else {
                // ネットワーク断・JSON パース不能等
                alert((opName || '操作') + 'できませんでした。\n通信状態を確認して、もう一度お試しください。');
            }
        });
    }

    window.aiGmInitNextTurn = function(){
        if (!confirm('次手番に進めますか?')) return;
        callInitiativeExe('initiative_next_turn.php', {}, '次手番への進行');
    };
    window.aiGmInitReset = function(){
        if (!confirm('ラウンド 1 に戻し、現手番を最大値に戻しますか? (値は保持)')) return;
        callInitiativeExe('initiative_reset.php', {}, 'ラウンドリセット');
    };
    window.aiGmInitClearAll = function(){
        if (!confirm('戦闘終了: 全キャラの値をクリア、ラウンド 0 に戻しますか?')) return;
        callInitiativeExe('initiative_clear_all.php', {}, '戦闘終了');
    };

    window.addEventListener('DOMContentLoaded', function(){
        if (_timer) return;
        fetchState();
        _timer = setInterval(fetchState, POLL_INTERVAL_MS);
    });
})();

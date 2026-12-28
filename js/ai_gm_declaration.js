/*========================================================================
宣言完了機能 (Phase 3.8 v4, キャラ行統合版)

責務:
- キャラ一覧 (puw_09) の自キャラ行チェックボックス (window.aiGmDeclToggle2)
- 自分の全キャラの done 状態をポーリングで同期 (window.aiGmDeclUpdateCheckboxes)

Cookie セッション認証、キャラ単位 API (char_id 必須)。
========================================================================*/

(function(){
    var BASE = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '');
    var GET_URL = BASE + 'exe/get_my_declaration.php';
    var SET_URL = BASE + 'exe/set_my_declaration.php';
    var POLL_INTERVAL_MS = 15000;
    var _timer = null;
    var _myDecl = {};             // { char_id: true/false } 自分の全キャラ

    function roomId(){
        var el = document.getElementById('id_room_id');
        return el ? el.value : '';
    }
    // Phase 3.8: 宣言完了機能は AI GM 補助機能ではなく通常機能として扱う
    // (gm_store は AI_GM_RUNTIME_ENABLED=true のサーバで動作、UI 側は無条件有効)
    function enabled(){ return true; }

    function fetchMy(){
        if (!enabled()) return;
        var rid = roomId();
        if (!rid) return;
        fetch(GET_URL + '?xml=' + encodeURIComponent(rid), { credentials: 'same-origin' })
          .then(function(r){ if (r.status !== 200) throw new Error('status='+r.status); return r.json(); })
          .then(function(j){
              _myDecl = {};
              if (j && j.characters) {
                  for (var cid in j.characters) {
                      if (Object.prototype.hasOwnProperty.call(j.characters, cid)) {
                          _myDecl[cid] = !!j.characters[cid].done;
                      }
                  }
              }
              updateCheckboxes();
          })
          .catch(function(){ /* silent */ });
    }

    function updateCheckboxes(){
        // キャラ一覧の各行の #decl_cb_<char_id> チェック状態を同期
        // 現在のキャラ行 DOM (自分所有のみ) をスキャンして、_myDecl 不在 = false 扱い
        var allCheckboxes = document.querySelectorAll('[id^="decl_cb_"]');
        allCheckboxes.forEach(function(cb){
            var cid = cb.id.replace(/^decl_cb_/, '');
            cb.checked = !!_myDecl[cid];
        });
    }
    window.aiGmDeclUpdateCheckboxes = updateCheckboxes;

    // キャラ行チェックボックス onchange → char_id 単位でトグル
    function aiGmDeclToggle2(charId, cb){
        if (!enabled()) return;
        var rid = roomId();
        if (!rid) return;
        var want = cb && cb.checked;
        fetch(SET_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ char_id: charId, done: want }),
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
          .then(function(j){ _myDecl[charId] = !!j.done; })
          .catch(function(e){
              if (cb) cb.checked = !want;
              var msg;
              switch (e && e._userCode) {
                  case 'character_not_found':
                      msg = '対象のキャラが見つかりませんでした。\nページを再読み込みしてもう一度お試しください。';
                      break;
                  case 'unauthorized':
                      msg = 'ルームのセッションが切れています。\nページを再読み込みして、もう一度入室してください。';
                      break;
                  case 'validation_error':
                      msg = '入力内容に問題がありました。\nページを再読み込みしてからもう一度お試しください。';
                      break;
                  case 'internal_error':
                      msg = 'サーバで予期しないエラーが発生しました。\nしばらく待ってからもう一度お試しください。';
                      break;
                  default:
                      msg = (e && e._userCode !== undefined)
                          ? '宣言完了の切替に失敗しました。\nしばらく待ってからもう一度お試しください。'
                          : '通信に失敗しました。\n通信状態を確認して、もう一度お試しください。';
              }
              alert(msg);
          });
    }
    window.aiGmDeclToggle2 = aiGmDeclToggle2;

    window.addEventListener('DOMContentLoaded', function(){
        if (_timer) return;
        fetchMy();
        _timer = setInterval(fetchMy, POLL_INTERVAL_MS);
    });
})();

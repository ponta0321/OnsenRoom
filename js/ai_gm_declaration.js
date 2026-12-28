/*========================================================================
宣言完了ボタン (Phase 3.8 v2 UI = ツールバーバッジ暫定)

本来は キャラ一覧 (puw_09) の各キャラ行に チェックボックスを配置する設計 (v2) だが、
const.js の drawCharacterList への改修を次セッションに切り出したため、
一旦ツールバーバッジで「自分の最初のキャラ 1 件」だけ切替可能な暫定 UI。

バックエンドはキャラ単位 (char_id) で動くので、将来キャラ一覧行統合に差し替えても
API 互換性あり。
========================================================================*/

(function(){
    var BASE = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '');
    var GET_URL = BASE + 'exe/get_my_declaration.php';
    var SET_URL = BASE + 'exe/set_my_declaration.php';
    var INIT_URL = BASE + 'exe/get_initiative.php'; // 自キャラ一覧取得に流用
    var POLL_INTERVAL_MS = 15000;
    var _timer = null;
    var _done = false;      // 選択中キャラの done 状態
    var _char_id = null;    // 自分の最初のキャラ ID

    function roomId(){
        var el = document.getElementById('id_room_id');
        return el ? el.value : '';
    }
    function myPrincipal(){
        var el = document.getElementById('id_player_id');
        return el ? el.value : '';
    }
    function enabled(){
        return typeof window.ROOM_AI_GM_ENABLED !== 'undefined' && !!window.ROOM_AI_GM_ENABLED;
    }

    function render(){
        var li  = document.getElementById('ai_gm_decl_badge_li');
        var btn = document.getElementById('ai_gm_decl_btn');
        if (!li || !btn) return;
        if (!enabled() || !_char_id) { li.style.display = 'none'; return; }
        li.style.display = '';
        if (_done) {
            btn.style.background = '#393';
            btn.textContent = '✓ 宣言完了';
        } else {
            btn.style.background = '#666';
            btn.textContent = '○ 宣言完了';
        }
    }

    // 自分の最初のキャラ ID を get_initiative の order から取得
    function discoverMyChar(){
        if (!enabled()) return Promise.resolve(null);
        var rid = roomId();
        if (!rid) return Promise.resolve(null);
        return fetch(INIT_URL + '?xml=' + encodeURIComponent(rid), { credentials: 'same-origin' })
          .then(function(r){ if (r.status !== 200) throw new Error('status='+r.status); return r.json(); })
          .then(function(j){
              var me = myPrincipal();
              var mine = (j.order || []).find(function(c){ return c.owner === me; });
              return mine ? mine.char_id : null;
          })
          .catch(function(){ return null; });
    }

    function fetchMy(){
        if (!enabled()) { _done = false; _char_id = null; render(); return; }
        discoverMyChar().then(function(cid){
            _char_id = cid;
            if (!_char_id) { _done = false; render(); return; }
            var rid = roomId();
            fetch(GET_URL + '?xml=' + encodeURIComponent(rid), { credentials: 'same-origin' })
              .then(function(r){ if (r.status !== 200) throw new Error('status='+r.status); return r.json(); })
              .then(function(j){
                  _done = !!(j && j.characters && j.characters[_char_id] && j.characters[_char_id].done);
                  render();
              })
              .catch(function(){ /* silent */ });
        });
    }

    function aiGmDeclToggle(){
        if (!enabled() || !_char_id) return;
        var rid = roomId();
        if (!rid) return;
        var want = !_done;
        fetch(SET_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ char_id: _char_id, done: want }),
        })
          .then(function(r){ if (r.status !== 200) throw new Error('status='+r.status); return r.json(); })
          .then(function(j){ _done = !!(j && j.done); render(); })
          .catch(function(){ /* silent */ });
    }

    window.aiGmDeclToggle = aiGmDeclToggle;

    window.addEventListener('DOMContentLoaded', function(){
        if (_timer) return;
        fetchMy();
        _timer = setInterval(fetchMy, POLL_INTERVAL_MS);
    });
})();

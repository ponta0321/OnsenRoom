/*========================================================================
イニシアチブ ツールバー (Phase 3.7 UI)

- AI GM 有効ルームでのみ有効化
- 現在のラウンド番号と現手番値を表示
- 自分のキャラの initiative_value 入力欄 1 つ (最初に見つかった自分所有キャラ)
- 戦闘中のみツールバー表示 (round > 0)
- Cookie セッション認証 (Bearer 不使用)、5 秒間隔ポーリング

AI GM 側の高度な操作 (next-turn / reset 等) は Bearer API 経由で行うため UI には出さない。
========================================================================*/

(function(){
    var BASE = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '');
    var GET_URL = BASE + 'exe/get_initiative.php';
    var SET_URL = BASE + 'exe/set_initiative.php';
    var POLL_INTERVAL_MS = 5000;
    var _timer = null;
    var _state = { round: 0, current: null, order: [] };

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
        var li      = document.getElementById('ai_gm_init_badge_li');
        var label   = document.getElementById('ai_gm_init_label');
        var myInput = document.getElementById('ai_gm_init_my_input');
        if (!li || !label || !myInput) return;
        if (!enabled()) { li.style.display = 'none'; return; }

        // 自分の最初のキャラの現在値を取る
        var me = myPrincipal();
        var myChar = _state.order.find(function(c){ return c.owner === me; });

        // 戦闘中 (round>0) または 自分の値を設定したい状態なら表示
        if (_state.round > 0 || myChar) {
            li.style.display = '';
            if (_state.round > 0) {
                var cur = _state.current !== null ? _state.current : '-';
                label.textContent = '⚔️ R:' + _state.round + ' 現:' + cur;
                label.style.background = '#c33';
            } else {
                label.textContent = '⚔️ イニシ';
                label.style.background = '#666';
            }
            if (myChar) {
                myInput.style.display = '';
                myInput.dataset.charId = myChar.char_id;
                var v = myChar.initiative_value;
                if (document.activeElement !== myInput) {
                    myInput.value = v === null ? '' : String(v);
                }
            } else {
                myInput.style.display = 'none';
            }
        } else {
            li.style.display = 'none';
        }
    }

    function fetchState(){
        if (!enabled()) return;
        var rid = roomId();
        if (!rid) return;
        fetch(GET_URL + '?xml=' + encodeURIComponent(rid), { credentials: 'same-origin' })
          .then(function(r){ if (r.status !== 200) throw new Error('status=' + r.status); return r.json(); })
          .then(function(j){
              if (j && typeof j.round !== 'undefined') {
                  _state = j;
                  render();
              }
          })
          .catch(function(){ /* silent */ });
    }

    function aiGmInitSetMyValue(){
        var input = document.getElementById('ai_gm_init_my_input');
        if (!input) return;
        var cid = input.dataset.charId;
        if (!cid) return;
        var raw = input.value.trim();
        var body;
        if (raw === '') {
            body = { char_id: cid, value: null };
        } else {
            var n = parseFloat(raw);
            if (isNaN(n)) { input.value = ''; return; }
            body = { char_id: cid, value: n };
        }
        var rid = roomId();
        fetch(SET_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
        })
          .then(function(r){ if (r.status !== 200) throw new Error('status=' + r.status); return r.json(); })
          .then(function(){ fetchState(); })
          .catch(function(){ /* silent */ });
    }

    window.aiGmInitSetMyValue = aiGmInitSetMyValue;

    window.addEventListener('DOMContentLoaded', function(){
        if (_timer) return;
        fetchState();
        _timer = setInterval(fetchState, POLL_INTERVAL_MS);
    });
})();

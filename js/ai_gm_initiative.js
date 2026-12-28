/*========================================================================
イニシアチブ機能 (Phase 3.7 v2 UI = ツールバー暫定)

本来は キャラ一覧 (puw_09) の各行に入力欄を配置する設計 (v2) だが、
const.js の drawCharacterList への改修を次セッションに切り出したため、
一旦ツールバーで「自分の最初のキャラ 1 件」だけ入力可能な暫定 UI。

バックエンドはフラット権限 + キャラ単位 (char_id) で動くので、将来キャラ一覧行統合に
差し替えても API 互換性あり。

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
    function enabled(){
        return typeof window.ROOM_AI_GM_ENABLED !== 'undefined' && !!window.ROOM_AI_GM_ENABLED;
    }

    function render(){
        var li      = document.getElementById('ai_gm_init_badge_li');
        var label   = document.getElementById('ai_gm_init_label');
        var myInput = document.getElementById('ai_gm_init_my_input');
        if (!li || !label || !myInput) return;
        if (!enabled()) { li.style.display = 'none'; return; }

        var me = myPrincipal();
        var myChar = (_state.order || []).find(function(c){ return c.owner === me; });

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
          .then(function(r){ if (r.status !== 200) throw new Error('status='+r.status); return r.json(); })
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

    // Bearer トークンを 1 回取得してキャッシュ (次/リセット/終了 ボタン用)
    function ensureBearer(){
        if (_bearer) return Promise.resolve(_bearer);
        var rid = roomId();
        if (!rid) return Promise.reject();
        return fetch(BASE + 'api/v1/host/rooms/' + rid + '/tokens', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ scopes: ['read','write'], ttl_hours: 1, label: 'init-toolbar' }),
        })
          .then(function(r){
              if (r.status === 401 || r.status === 403) {
                  throw new Error('not a host or AI GM not enabled');
              }
              return r.json();
          })
          .then(function(j){ _bearer = j.token; return _bearer; });
    }

    function callInitiativeApi(subpath, body){
        var rid = roomId();
        return ensureBearer().then(function(tok){
            return fetch(INIT_API + rid + '/initiative/' + subpath, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + tok },
                body: JSON.stringify(body || {}),
            });
        })
        .then(function(r){
            if (r.status !== 200) return r.text().then(function(t){ throw new Error('HTTP '+r.status+': '+t); });
            return r.json();
        })
        .then(function(){ fetchState(); })
        .catch(function(e){
            alert('イニシアチブ操作に失敗: ' + e.message + '\n(ホスト権限 + AI GM 有効化が必要です)');
        });
    }

    window.aiGmInitNextTurn = function(){
        if (!confirm('次手番に進めますか?')) return;
        callInitiativeApi('next-turn', {});
    };
    window.aiGmInitReset = function(){
        if (!confirm('ラウンド 1 に戻し、現手番を最大値に戻しますか? (値は保持)')) return;
        callInitiativeApi('reset', {});
    };
    window.aiGmInitClearAll = function(){
        if (!confirm('戦闘終了: 全キャラの値をクリア、ラウンド 0 に戻しますか?')) return;
        callInitiativeApi('clear-all', {});
    };

    window.addEventListener('DOMContentLoaded', function(){
        if (_timer) return;
        fetchState();
        _timer = setInterval(fetchState, POLL_INTERVAL_MS);
    });
})();

/*========================================================================
宣言完了ボタン (Phase 3.8 UI)

- AI GM 有効ルームでのみ有効化
- PL 自身の宣言完了状態を切替 (Cookie セッション認証)
- 15 秒間隔で自分の状態を再フェッチ (他タブ / API 経由のリセットに追従)
- クリックで done<->not_done トグル
- 認証: Cookie セッションのみ (Bearer 不使用)
========================================================================*/

(function(){
    var BASE = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '');
    var GET_URL = BASE + 'exe/get_my_declaration.php';
    var SET_URL = BASE + 'exe/set_my_declaration.php';
    var POLL_INTERVAL_MS = 15000;
    var _timer = null;
    var _done = false;

    function roomId(){
        var el = document.getElementById('id_room_id');
        return el ? el.value : '';
    }
    function enabled(){
        return typeof window.ROOM_AI_GM_ENABLED !== 'undefined' && !!window.ROOM_AI_GM_ENABLED;
    }

    function render(){
        var li  = document.getElementById('ai_gm_decl_badge_li');
        var btn = document.getElementById('ai_gm_decl_btn');
        if (!li || !btn) return;
        if (!enabled()) { li.style.display = 'none'; return; }
        li.style.display = '';
        if (_done) {
            btn.style.background = '#393';
            btn.textContent = '✓ 宣言完了';
        } else {
            btn.style.background = '#666';
            btn.textContent = '○ 宣言完了';
        }
    }

    function fetchMy(){
        if (!enabled()) { _done = false; render(); return; }
        var rid = roomId();
        if (!rid) return;
        fetch(GET_URL + '?xml=' + encodeURIComponent(rid), { credentials: 'same-origin' })
          .then(function(r){ if (r.status !== 200) throw new Error('status=' + r.status); return r.json(); })
          .then(function(j){ _done = !!(j && j.done); render(); })
          .catch(function(_e){ /* silent */ });
    }

    function aiGmDeclToggle(){
        if (!enabled()) return;
        var rid = roomId();
        if (!rid) return;
        var want = !_done;
        fetch(SET_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ done: want }),
        })
          .then(function(r){ if (r.status !== 200) throw new Error('status=' + r.status); return r.json(); })
          .then(function(j){ _done = !!(j && j.done); render(); })
          .catch(function(_e){ /* silent */ });
    }

    window.aiGmDeclToggle = aiGmDeclToggle;

    window.addEventListener('DOMContentLoaded', function(){
        if (_timer) return;
        fetchMy();
        _timer = setInterval(fetchMy, POLL_INTERVAL_MS);
    });
})();

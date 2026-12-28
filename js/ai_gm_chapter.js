/*========================================================================
章 (chapter) バッジ (Phase 3.5 UI)

- AI GM 有効ルームでのみ有効化
- gm_store[chapter:current] を Cookie セッション経由で 10 秒間隔ポーリング
- 現章があればルーム上部にバッジ「📖 <title>」を表示、クリックで summary モーダル
- 認証は Cookie セッション (Bearer 不使用)、既存 /exe/get_my_pending_roll_requests.php と同パターン
========================================================================*/

(function(){
    var ENDPOINT = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '')
                 + 'exe/get_current_chapter.php';
    var POLL_INTERVAL_MS = 10000;
    var _timer = null;
    var _current = null;

    function roomId(){
        var el = document.getElementById('id_room_id');
        return el ? el.value : '';
    }

    function enabled(){
        return typeof window.ROOM_AI_GM_ENABLED !== 'undefined' && !!window.ROOM_AI_GM_ENABLED;
    }

    function render(){
        var li    = document.getElementById('ai_gm_chapter_badge_li');
        var titleEl = document.getElementById('ai_gm_chapter_title');
        if (!li || !titleEl) return;
        if (enabled() && _current) {
            var t = _current.title || '';
            if (t.length > 20) t = t.slice(0, 20) + '…';
            titleEl.textContent = t;
            li.style.display = '';
        } else {
            li.style.display = 'none';
        }
    }

    function fetchCurrent(){
        if (!enabled()) { _current = null; render(); return; }
        var rid = roomId();
        if (!rid) return;
        var url = ENDPOINT + '?xml=' + encodeURIComponent(rid);
        fetch(url, { credentials: 'same-origin' })
          .then(function(r){
              if (r.status !== 200) throw new Error('status=' + r.status);
              return r.json();
          })
          .then(function(j){
              _current = (j && j.chapter) ? j.chapter : null;
              render();
          })
          .catch(function(_e){ /* silent */ });
    }

    function escapeHtml(s){
        if (s === null || s === undefined) return '';
        return String(s)
            .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
            .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    function aiGmChapterOpen(){
        var modal = document.getElementById('ai_gm_chapter_modal');
        if (!modal) {
            modal = document.createElement('div');
            modal.id = 'ai_gm_chapter_modal';
            modal.style.cssText = 'position:fixed;top:50px;left:50%;transform:translateX(-50%);'
                + 'width:80%;max-width:500px;max-height:70vh;overflow:auto;'
                + 'background:#fff;border:2px solid #369;border-radius:4px;'
                + 'padding:12px;z-index:9999;box-shadow:0 2px 12px rgba(0,0,0,0.3);';
            document.body.appendChild(modal);
        }
        var html = '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">'
            + '<strong>📖 現在の章</strong>'
            + '<span style="cursor:pointer;font-size:14px;" onclick="aiGmChapterClose();">✕</span>'
            + '</div>';
        if (!_current) {
            html += '<p style="color:#666;">現在、章は設定されていません。</p>';
        } else {
            html += '<div style="padding:8px 0;">';
            html += '<div style="font-size:16px;font-weight:bold;margin-bottom:6px;">' + escapeHtml(_current.title) + '</div>';
            if (_current.summary) {
                html += '<div style="white-space:pre-wrap;margin-bottom:8px;">' + escapeHtml(_current.summary) + '</div>';
            }
            html += '<div style="color:#999;font-size:10px;">開始: ' + escapeHtml(_current.started_at) + '</div>';
            html += '</div>';
        }
        modal.innerHTML = html;
        modal.style.display = 'block';
    }

    function aiGmChapterClose(){
        var modal = document.getElementById('ai_gm_chapter_modal');
        if (modal) modal.style.display = 'none';
    }

    window.aiGmChapterOpen  = aiGmChapterOpen;
    window.aiGmChapterClose = aiGmChapterClose;

    window.addEventListener('DOMContentLoaded', function(){
        if (_timer) return;
        fetchCurrent();
        _timer = setInterval(fetchCurrent, POLL_INTERVAL_MS);
    });
})();

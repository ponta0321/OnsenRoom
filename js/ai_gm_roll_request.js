/*========================================================================
判定要求バッジ (Phase 3.4 UI)

- AI GM 有効ルームでのみ有効化
- 自分宛 pending 判定要求の件数をヘッダのバッジに表示
- 10 秒間隔でポーリング
- バッジクリックで一覧モーダル (詳細表示)
- 認証は Cookie セッション (Bearer 不使用)
- 応答そのものは既存 /dice フロー (ユーザが普段通りチャット欄に入力) で振る。
  本 UI は要求の確認・情報参照に特化。
========================================================================*/

(function(){
    var ENDPOINT = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '')
                 + 'exe/get_my_pending_roll_requests.php';
    var POLL_INTERVAL_MS = 10000;
    var _timer = null;
    var _lastList = [];

    function roomId(){
        var el = document.getElementById('id_room_id');
        return el ? el.value : '';
    }

    function enabled(){
        return typeof window.ROOM_AI_GM_ENABLED !== 'undefined' && !!window.ROOM_AI_GM_ENABLED;
    }

    function render(){
        var li    = document.getElementById('ai_gm_rr_badge_li');
        var count = document.getElementById('ai_gm_rr_count');
        if (!li || !count) return;
        var n = _lastList.length;
        count.textContent = n;
        if (enabled() && n > 0) {
            li.style.display = '';
        } else {
            li.style.display = 'none';
        }
    }

    function fetchPending(){
        if (!enabled()) { _lastList = []; render(); return; }
        var rid = roomId();
        if (!rid) return;
        var url = ENDPOINT + '?xml=' + encodeURIComponent(rid);
        fetch(url, { credentials: 'same-origin' })
          .then(function(r){
              if (r.status !== 200) throw new Error('status=' + r.status);
              return r.json();
          })
          .then(function(j){
              _lastList = Array.isArray(j.pending) ? j.pending : [];
              render();
          })
          .catch(function(_e){ /* silent */ });
    }

    function startPolling(){
        if (_timer) return;
        fetchPending();
        _timer = setInterval(fetchPending, POLL_INTERVAL_MS);
    }

    // 一覧モーダル
    function escapeHtml(s){
        if (s === null || s === undefined) return '';
        return String(s)
            .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
            .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }

    function aiGmRrOpenList(){
        var modal = document.getElementById('ai_gm_rr_modal');
        if (!modal) {
            modal = document.createElement('div');
            modal.id = 'ai_gm_rr_modal';
            modal.style.cssText = 'position:fixed;top:50px;left:50%;transform:translateX(-50%);'
                + 'width:80%;max-width:500px;max-height:70vh;overflow:auto;'
                + 'background:#fff;border:2px solid #c33;border-radius:4px;'
                + 'padding:12px;z-index:9999;box-shadow:0 2px 12px rgba(0,0,0,0.3);';
            document.body.appendChild(modal);
        }
        var html = '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">'
            + '<strong>🎲 あなた宛の判定要求</strong>'
            + '<span style="cursor:pointer;font-size:14px;" onclick="aiGmRrCloseList();">✕</span>'
            + '</div>';
        if (_lastList.length === 0) {
            html += '<p style="color:#666;">現在、未応答の判定要求はありません。</p>';
        } else {
            html += '<ul style="list-style:none;padding:0;margin:0;">';
            for (var i = 0; i < _lastList.length; i++) {
                var r = _lastList[i];
                html += '<li style="border:1px solid #ddd;border-radius:3px;padding:8px;margin-bottom:6px;">';
                html += '<div style="font-weight:bold;">' + escapeHtml(r.label) + '</div>';
                if (r.target_value !== null && r.target_value !== undefined) {
                    html += '<div style="color:#c33;">目標値: ' + escapeHtml(r.target_value) + '</div>';
                }
                if (r.description) {
                    html += '<div style="margin-top:4px;white-space:pre-wrap;">' + escapeHtml(r.description) + '</div>';
                }
                if (r.command_template) {
                    html += '<div style="margin-top:4px;color:#666;font-family:monospace;font-size:11px;">コマンド例: '
                         + escapeHtml(r.command_template) + '</div>';
                }
                html += '<div style="margin-top:4px;color:#999;font-size:10px;">' + escapeHtml(r.created_at) + '</div>';
                html += '</li>';
            }
            html += '</ul>';
            html += '<p style="color:#666;font-size:11px;margin-top:8px;">'
                + '※ 判定の結果は、チャット欄に普段通りコマンドを入力して振ってください (例: <code>1d20+5</code>)。'
                + 'GM が結果を確認し次第、この一覧から消えます。</p>';
        }
        modal.innerHTML = html;
        modal.style.display = 'block';
    }

    function aiGmRrCloseList(){
        var modal = document.getElementById('ai_gm_rr_modal');
        if (modal) modal.style.display = 'none';
    }

    window.aiGmRrOpenList  = aiGmRrOpenList;
    window.aiGmRrCloseList = aiGmRrCloseList;

    window.addEventListener('DOMContentLoaded', function(){
        startPolling();
    });
})();

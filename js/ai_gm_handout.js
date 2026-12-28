/*========================================================================
ハンドアウト (Phase 3.6 UI) — puw_12 ウィンドウ

責務:
- gm_store[handout:*] を Cookie セッション経由で 15 秒間隔ポーリング
- 自分の可視範囲の HO を一覧表示 (puw_12)
- 作成 / 編集 / 公開 / 回収 / 削除 / 既読 の操作 UI
- 未読件数バッジをメインメニュー HO タブに表示

認可: ルーム参加者 (Cookie session) なら誰でも全操作可 (フラット権限)。
      サーバ側で可視範囲フィルタされているので、GM/PL 区別 UI は無し。

エラー表示: window.aiGmErrorMessage (ai_gm_errors.js) 共通ヘルパ経由。
========================================================================*/

(function(){
    var BASE = (typeof CONST_URL_ROOT !== 'undefined' ? CONST_URL_ROOT : '');
    var LIST_URL    = BASE + 'exe/get_my_handouts.php';
    var SET_URL     = BASE + 'exe/set_handout.php';
    var DELETE_URL  = BASE + 'exe/delete_handout.php';
    var REVEAL_URL  = BASE + 'exe/reveal_handout.php';
    var READ_URL    = BASE + 'exe/mark_handout_read.php';
    var POLL_INTERVAL_MS = 15000;

    var _timer = null;
    var _handouts = [];       // 直近フェッチ結果
    var _participants = [];   // ルームの参加者リスト (data.xml から取得)
    var _editing_id = null;   // 編集中の handout_id (null = 新規)
    var _detail_id = null;    // 詳細表示中の handout_id

    function roomId(){
        var el = document.getElementById('id_room_id');
        return el ? el.value : '';
    }
    function myPrincipal(){
        var el = document.getElementById('id_player_id');
        return el ? el.value : '';
    }

    function escapeHtml(s){
        if (s === null || s === undefined) return '';
        return String(s)
            .replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;')
            .replace(/"/g,'&quot;').replace(/'/g,'&#39;');
    }
    function nl2br(s){
        return escapeHtml(s).replace(/\r?\n/g, '<br>');
    }

    // ------------------------------------------------------------------
    // 参加者リスト取得 (data.xml の #participant_space から抽出)
    // ------------------------------------------------------------------
    function refreshParticipants(){
        var space = document.getElementById('participant_space');
        if (!space) return;
        var items = space.querySelectorAll('.participant_list');
        var out = [];
        items.forEach(function(el){
            var pid = el.dataset.pid || el.id.replace(/^pl_/, '');
            var nm  = (el.querySelector('.name') || {}).textContent || pid;
            if (pid && pid !== 'ai_gm_participant_marker') {
                out.push({ pid: pid, name: nm });
            }
        });
        _participants = out;
    }

    // ------------------------------------------------------------------
    // 未読件数バッジ更新
    // ------------------------------------------------------------------
    function updateUnreadBadge(){
        var badge = document.getElementById('ai_gm_handout_unread');
        if (!badge) return;
        var unread = 0;
        _handouts.forEach(function(h){
            if (h.is_for_me && h.body_visible && !h.read_at) unread++;
        });
        if (unread > 0) {
            badge.textContent = unread;
            badge.style.display = '';
        } else {
            badge.style.display = 'none';
        }
    }

    // ------------------------------------------------------------------
    // ポーリング
    // ------------------------------------------------------------------
    function fetchList(){
        var rid = roomId();
        if (!rid) return;
        fetch(LIST_URL + '?xml=' + encodeURIComponent(rid), { credentials: 'same-origin' })
          .then(function(r){
              if (r.status !== 200) throw new Error('status=' + r.status);
              return r.json();
          })
          .then(function(j){
              _handouts = (j && j.handouts) ? j.handouts : [];
              renderList();
              updateUnreadBadge();
          })
          .catch(function(_e){ /* silent: ポーリングで次回復旧 */ });
    }

    window.aiGmHandoutRefresh = fetchList;

    // ------------------------------------------------------------------
    // 一覧描画
    // ------------------------------------------------------------------
    function renderList(){
        var listEl = document.getElementById('ai_gm_handout_list');
        if (!listEl) return;
        if (_handouts.length === 0) {
            listEl.innerHTML = '<p class="ho_empty">ハンドアウトはまだありません。「＋ 新規作成」で作れます。</p>';
            return;
        }
        var html = '<ul class="ho_items">';
        _handouts.forEach(function(h){
            var cls = 'ho_item';
            if (h.is_for_me && h.body_visible && !h.read_at) cls += ' ho_unread';
            if (h.status === 'draft') cls += ' ho_draft';
            var pcLabel = (h.pc_label !== null && h.pc_label !== undefined && h.pc_label !== '') ? h.pc_label : '';
            var destLabel = (!h.recipients || h.recipients.length === 0)
                ? '全員宛'
                : (h.is_for_me ? 'あなた宛' : '他プレイヤー宛');
            var visLabel = (h.visibility === 'hidden') ? '非公開'
                         : (h.visibility === 'title_only') ? 'タイトルのみ'
                         : '公開';
            var statusLabel = (h.status === 'draft') ? '[下書き] ' : '';
            html += '<li class="' + cls + '" onclick="aiGmHandoutOpenDetail(\'' + escapeHtml(h.handout_id) + '\');">';
            html += '<div class="ho_row1">';
            if (pcLabel) html += '<span class="ho_pc_slot">' + escapeHtml(pcLabel) + '</span>';
            html += '<span class="ho_title">' + escapeHtml(statusLabel + h.title) + '</span>';
            if (h.is_for_me && h.body_visible && !h.read_at) {
                html += '<span class="ho_badge_unread">未読</span>';
            }
            html += '</div>';
            html += '<div class="ho_row2">';
            html += '<span class="ho_dest ho_dest_' + (h.is_for_me && h.body_visible ? 'me' : 'other') + '">' + escapeHtml(destLabel) + '</span>';
            html += '<span class="ho_vis ho_vis_' + escapeHtml(h.visibility) + '">' + escapeHtml(visLabel) + '</span>';
            if (h.tags && h.tags.length > 0) {
                h.tags.forEach(function(t){
                    html += '<span class="ho_tag">#' + escapeHtml(t) + '</span>';
                });
            }
            html += '</div>';
            html += '</li>';
        });
        html += '</ul>';
        listEl.innerHTML = html;
    }

    // ------------------------------------------------------------------
    // 詳細表示
    // ------------------------------------------------------------------
    function openDetail(handout_id){
        _detail_id = handout_id;
        var h = _handouts.find(function(x){ return x.handout_id === handout_id; });
        var listEl   = document.getElementById('ai_gm_handout_list');
        var editorEl = document.getElementById('ai_gm_handout_editor');
        var detailEl = document.getElementById('ai_gm_handout_detail');
        if (!detailEl) return;
        if (!h) {
            detailEl.innerHTML = '<p>対象が見つかりません。再読み込みしてください。</p>';
            if (listEl) listEl.style.display = 'none';
            if (editorEl) editorEl.style.display = 'none';
            detailEl.style.display = 'block';
            return;
        }
        // 既読マーク (非同期、失敗しても UI 続行)
        if (h.is_for_me && h.body_visible && !h.read_at) {
            markAsRead(handout_id);
        }
        var destLabel = (!h.recipients || h.recipients.length === 0)
            ? '全員宛'
            : '指定宛 (' + h.recipients.length + ' 名)';
        var visLabel = (h.visibility === 'hidden') ? '非公開 (宛先のみリスト表示)'
                     : (h.visibility === 'title_only') ? 'タイトルのみ公開'
                     : '本文公開';
        var html = '<div class="ho_detail_head">';
        html += '<button type="button" onclick="aiGmHandoutBackToList();">← 一覧へ戻る</button>';
        // can_edit (サーバが edit_permission と自分を照合して判定) のときのみボタン表示
        if (h.can_edit) {
            html += '<button type="button" onclick="aiGmHandoutOpenEditor(\'' + escapeHtml(h.handout_id) + '\');">編集</button>';
            if (h.visibility !== 'revealed') {
                html += '<button type="button" class="ho_btn_primary" onclick="aiGmHandoutReveal(\'' + escapeHtml(h.handout_id) + '\', true);">公開</button>';
            } else {
                html += '<button type="button" onclick="aiGmHandoutReveal(\'' + escapeHtml(h.handout_id) + '\', false);">回収</button>';
            }
            html += '<button type="button" class="ho_btn_danger" onclick="aiGmHandoutDelete(\'' + escapeHtml(h.handout_id) + '\');">削除</button>';
        } else {
            var permLabel = (h.edit_permission === 'everyone') ? '全員編集可'
                          : (h.edit_permission === 'creator_and_recipients') ? '製作者 + 宛先が編集可'
                          : '製作者のみ編集可';
            html += '<span class="ho_readonly_note">閲覧のみ (' + escapeHtml(permLabel) + ')</span>';
        }
        html += '</div>';
        html += '<h3 class="ho_detail_title">' + escapeHtml(h.title) + '</h3>';
        html += '<div class="ho_detail_meta">';
        if (h.pc_label) html += '<span>' + escapeHtml(h.pc_label) + '</span>';
        html += '<span>' + escapeHtml(destLabel) + '</span>';
        html += '<span>' + escapeHtml(visLabel) + '</span>';
        var epLabel = (h.edit_permission === 'everyone') ? '編集:全員'
                    : (h.edit_permission === 'creator_and_recipients') ? '編集:製作者+宛先'
                    : '編集:製作者のみ';
        html += '<span>' + escapeHtml(epLabel) + '</span>';
        if (h.status === 'draft') html += '<span class="ho_badge_draft">下書き</span>';
        html += '</div>';
        if (h.body_visible) {
            html += '<div class="ho_detail_body">' + nl2br(h.body) + '</div>';
        } else {
            html += '<div class="ho_detail_locked">🔒 この本文はあなたには公開されていません。</div>';
        }
        if (h.tags && h.tags.length > 0) {
            html += '<div class="ho_detail_tags">';
            h.tags.forEach(function(t){
                html += '<span class="ho_tag">#' + escapeHtml(t) + '</span>';
            });
            html += '</div>';
        }
        html += '<div class="ho_detail_footer">';
        html += '<small>作成: ' + escapeHtml(h.created_by) + ' @ ' + escapeHtml(h.created_at) + '</small>';
        if (h.last_edited_by) {
            html += '<br><small>最終編集: ' + escapeHtml(h.last_edited_by) + ' @ ' + escapeHtml(h.updated_at) + '</small>';
        }
        if (h.revealed_by) {
            html += '<br><small>公開: ' + escapeHtml(h.revealed_by) + ' @ ' + escapeHtml(h.revealed_at) + '</small>';
        }
        html += '</div>';
        detailEl.innerHTML = html;
        if (listEl) listEl.style.display = 'none';
        if (editorEl) editorEl.style.display = 'none';
        detailEl.style.display = 'block';
    }
    window.aiGmHandoutOpenDetail = openDetail;

    function backToList(){
        _detail_id = null;
        _editing_id = null;
        var listEl   = document.getElementById('ai_gm_handout_list');
        var editorEl = document.getElementById('ai_gm_handout_editor');
        var detailEl = document.getElementById('ai_gm_handout_detail');
        if (listEl) listEl.style.display = '';
        if (editorEl) editorEl.style.display = 'none';
        if (detailEl) detailEl.style.display = 'none';
        fetchList();
    }
    window.aiGmHandoutBackToList = backToList;

    // ------------------------------------------------------------------
    // 編集フォーム
    // ------------------------------------------------------------------
    function openEditor(handout_id){
        _editing_id = handout_id;
        refreshParticipants();
        var listEl   = document.getElementById('ai_gm_handout_list');
        var editorEl = document.getElementById('ai_gm_handout_editor');
        var detailEl = document.getElementById('ai_gm_handout_detail');
        if (!editorEl) return;
        var h = handout_id ? _handouts.find(function(x){ return x.handout_id === handout_id; }) : null;
        var cur = h || {
            title: '', body: '', recipients: [], visibility: 'revealed',
            status: 'published', edit_permission: 'creator_only', pc_label: '', tags: [],
        };
        var recipSet = {};
        (cur.recipients || []).forEach(function(p){ recipSet[p] = true; });
        var html = '<div class="ho_editor_head">';
        html += '<button type="button" onclick="aiGmHandoutBackToList();">← キャンセル</button>';
        html += '<strong>' + (handout_id ? 'ハンドアウト編集' : '新規作成') + '</strong>';
        html += '</div>';
        html += '<div class="ho_editor_form">';
        html += '<label>タイトル <input type="text" id="ho_edit_title" maxlength="200" value="' + escapeHtml(cur.title) + '" /></label>';
        html += '<label>本文<br><textarea id="ho_edit_body" maxlength="10000" rows="8">' + escapeHtml(cur.body) + '</textarea></label>';
        html += '<label>宛先 <small>(チェック無し = 全員宛)</small></label>';
        html += '<div class="ho_recipients">';
        if (_participants.length === 0) {
            html += '<small>参加者リスト取得待ち。参加者一覧 (puw_10) を開くと取得されます。</small>';
        }
        _participants.forEach(function(p){
            var chk = recipSet[p.pid] ? ' checked' : '';
            html += '<label class="ho_pid"><input type="checkbox" value="' + escapeHtml(p.pid) + '"' + chk + '/> ' + escapeHtml(p.name) + '</label>';
        });
        html += '</div>';
        html += '<label>公開状態';
        html += '<select id="ho_edit_vis">';
        ['hidden', 'title_only', 'revealed'].forEach(function(v){
            var label = v === 'hidden' ? '非公開 (宛先のみリスト表示)'
                      : v === 'title_only' ? 'タイトルのみ公開'
                      : '本文公開';
            var sel = (cur.visibility === v) ? ' selected' : '';
            html += '<option value="' + v + '"' + sel + '>' + escapeHtml(label) + '</option>';
        });
        html += '</select></label>';
        html += '<label>状態';
        html += '<select id="ho_edit_status">';
        [['draft','下書き (作成者のみ可視)'], ['published','公開中']].forEach(function(p){
            var sel = (cur.status === p[0]) ? ' selected' : '';
            html += '<option value="' + p[0] + '"' + sel + '>' + escapeHtml(p[1]) + '</option>';
        });
        html += '</select></label>';
        html += '<label>編集権限 <small>(誰が内容を変更できるか)</small>';
        html += '<select id="ho_edit_permission">';
        var curEp = cur.edit_permission || 'creator_only';
        [
            ['creator_only', '製作者のみ (推奨、秘密 HO に)'],
            ['creator_and_recipients', '製作者 + 宛先 (宛先 PL も追記可)'],
            ['everyone', '全員編集可 (ルール表・公開情報向け)']
        ].forEach(function(p){
            var sel = (curEp === p[0]) ? ' selected' : '';
            html += '<option value="' + p[0] + '"' + sel + '>' + escapeHtml(p[1]) + '</option>';
        });
        html += '</select></label>';
        html += '<label>PC ラベル (任意) <small>例: PC1、探索者A、刑事マコト</small>';
        html += '<input type="text" id="ho_edit_pclabel" maxlength="20" value="' + escapeHtml(cur.pc_label || '') + '" /></label>';
        html += '<label>タグ (カンマ区切り) <input type="text" id="ho_edit_tags" value="' + escapeHtml((cur.tags || []).join(', ')) + '" /></label>';
        html += '<div class="ho_editor_actions">';
        html += '<button type="button" class="ho_btn_primary" onclick="aiGmHandoutSave();">' + (handout_id ? '保存' : '作成') + '</button>';
        html += '<button type="button" onclick="aiGmHandoutBackToList();">キャンセル</button>';
        html += '</div>';
        html += '</div>';
        editorEl.innerHTML = html;
        if (listEl) listEl.style.display = 'none';
        if (detailEl) detailEl.style.display = 'none';
        editorEl.style.display = 'block';
    }
    window.aiGmHandoutOpenEditor = openEditor;

    function collectEditorData(){
        var title = (document.getElementById('ho_edit_title') || {}).value || '';
        var body  = (document.getElementById('ho_edit_body')  || {}).value || '';
        var vis   = (document.getElementById('ho_edit_vis')   || {}).value || 'revealed';
        var status= (document.getElementById('ho_edit_status')|| {}).value || 'published';
        var editPerm = (document.getElementById('ho_edit_permission') || {}).value || 'creator_only';
        var pcLabelRaw = (document.getElementById('ho_edit_pclabel') || {}).value || '';
        var pcLabel = pcLabelRaw.trim();
        var tagsRaw = (document.getElementById('ho_edit_tags') || {}).value || '';
        var tags = tagsRaw.split(',').map(function(s){ return s.trim(); }).filter(function(s){ return s !== ''; });
        var recipients = [];
        document.querySelectorAll('.ho_recipients input[type=checkbox]').forEach(function(cb){
            if (cb.checked) recipients.push(cb.value);
        });
        return {
            title: title.trim(),
            body: body,
            recipients: recipients,
            visibility: vis,
            status: status,
            edit_permission: editPerm,
            pc_label: pcLabel === '' ? null : pcLabel,
            tags: tags,
        };
    }

    window.aiGmHandoutSave = function(){
        var rid = roomId();
        if (!rid) return;
        var data = collectEditorData();
        if (data.title === '') {
            alert('タイトルを入力してください。');
            return;
        }
        if (_editing_id) data.handout_id = _editing_id;
        fetch(SET_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(data),
        })
          .then(function(r){ return window.aiGmThrowIfError(r, [200, 201]); })
          .then(function(_j){
              backToList();
          })
          .catch(function(e){
              alert(window.aiGmErrorMessage(e, { op: 'ハンドアウトの保存', context: 'handout' }));
          });
    };

    window.aiGmHandoutDelete = function(handout_id){
        if (!confirm('このハンドアウトを削除します。よろしいですか?')) return;
        var rid = roomId();
        if (!rid) return;
        fetch(DELETE_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ handout_id: handout_id }),
        })
          .then(function(r){ return window.aiGmThrowIfError(r, [200]); })
          .then(function(_j){ backToList(); })
          .catch(function(e){
              alert(window.aiGmErrorMessage(e, { op: 'ハンドアウトの削除', context: 'handout' }));
          });
    };

    window.aiGmHandoutReveal = function(handout_id, revealed){
        var rid = roomId();
        if (!rid) return;
        var confirmMsg = revealed ? 'このハンドアウトを公開しますか?' : 'このハンドアウトを回収しますか? (再度公開可能)';
        if (!confirm(confirmMsg)) return;
        fetch(REVEAL_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ handout_id: handout_id, revealed: !!revealed }),
        })
          .then(function(r){ return window.aiGmThrowIfError(r, [200]); })
          .then(function(_j){ backToList(); })
          .catch(function(e){
              alert(window.aiGmErrorMessage(e, { op: 'ハンドアウトの公開/回収', context: 'handout' }));
          });
    };

    function markAsRead(handout_id){
        var rid = roomId();
        if (!rid) return;
        fetch(READ_URL + '?xml=' + encodeURIComponent(rid), {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ handout_id: handout_id }),
        })
          .then(function(r){ return window.aiGmThrowIfError(r, [200]); })
          .then(function(_j){
              // _handouts にローカル反映しておき、次回ポーリング待たない
              var h = _handouts.find(function(x){ return x.handout_id === handout_id; });
              if (h) h.read_at = new Date().toISOString();
              updateUnreadBadge();
          })
          .catch(function(_e){ /* silent: 次ポーリングでサーバ値が入る */ });
    }

    // ------------------------------------------------------------------
    // 起動
    // ------------------------------------------------------------------
    window.addEventListener('DOMContentLoaded', function(){
        if (_timer) return;
        fetchList();
        _timer = setInterval(fetchList, POLL_INTERVAL_MS);
    });
})();

/*========================================================================
AI GM ホスト専用パネル JS (Phase 1 §1.8)

ホスト (CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR) にのみタブを表示し、
AI GM 有効化・トークン発行・一時停止の操作を提供する。

PL は何もせず、ホストだけに「AI GM」タブが見える。
参加者リストへの「GM (AI)」表示 (§1.27) も本ファイルの関数で描画される。
========================================================================*/

(function(){
    var API_BASE = CONST_URL_ROOT + 'api/v1';
    var isHost = (typeof CONST_PRINCIPAL_ID !== 'undefined')
              && (typeof CONST_ROOM_CREATOR !== 'undefined')
              && CONST_PRINCIPAL_ID !== ''
              && CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR;

    // ホストのみ AI GM パネルを見せる (PC 版はタブ、SP 版は折りたたみ wrapper)
    // タブ配置: 共通1 / 個別2 / カード3 / AI GM 4 / ヘルプ5 (2026-12-29 再構成)
    window.addEventListener('DOMContentLoaded', function(){
        if (!isHost) return;
        var tab = document.getElementById('setting_block_tab4');
        if (tab) tab.style.display = '';
        var sp_wrapper = document.getElementById('ai_gm_sp_wrapper');
        if (sp_wrapper) sp_wrapper.style.display = '';
        aiGmRefreshStatus();
    });

    function aiGmFetch(method, path, body){
        var opts = {
            method: method,
            credentials: 'same-origin',
            headers: {}
        };
        if (body !== undefined && body !== null) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        return fetch(API_BASE + path, opts).then(function(res){
            return res.json().then(function(j){
                return { status: res.status, body: j };
            }).catch(function(){
                return { status: res.status, body: null };
            });
        });
    }

    // aiGmFetch レスポンス ({status, body}) から _userCode 付き Error を作る。
    // success フラグが true なら null を返して catch を発火させない。
    function panelErr(r){
        var e = new Error('server');
        e._userCode = (r && r.body && r.body.code) ? r.body.code : null;
        e._httpStatus = r ? r.status : 0;
        return e;
    }
    function alertPanelError(r, opName){
        alert(window.aiGmErrorMessage(panelErr(r), { op: opName, context: 'ai_gm_host' }));
    }
    function alertNetworkError(opName){
        // fetch 自体の reject (オフライン等): _userCode undefined にする
        alert(window.aiGmErrorMessage(new Error('network'), { op: opName, context: 'ai_gm_host' }));
    }

    // ---------- ステータス取得 ----------
    window.aiGmRefreshStatus = function(){
        if (!isHost) return;
        // AI GM 有効状態は window.ROOM_AI_GM_ENABLED (初期) と、
        // 設定ボタン押下後に再取得する。細かい paused 状態は Bearer 経由では取れないので、
        // 有効時にホスト Cookie で /host/.../audit-log を取り軽く最新を確認する手も。
        // Phase 1 MVP では window.ROOM_AI_GM_ENABLED のみを元に表示。
        var enabled = !!window.ROOM_AI_GM_ENABLED;
        aiGmSetUI({ enabled: enabled, paused: false });
        if (enabled) {
            aiGmRefreshTokenList();
        }
    };

    function aiGmSetUI(state){
        var stateEl = document.getElementById('ai_gm_state');
        var enabledLabel = document.getElementById('ai_gm_enabled_label');
        var pausedLabel = document.getElementById('ai_gm_paused_label');
        var btnEnable = document.getElementById('ai_gm_btn_enable');
        var btnDisable = document.getElementById('ai_gm_btn_disable');
        var btnPause = document.getElementById('ai_gm_btn_pause');
        var btnResume = document.getElementById('ai_gm_btn_resume');
        var tokensBlock = document.getElementById('ai_gm_panel_tokens');
        var issueBlock = document.getElementById('ai_gm_panel_issue');

        if (stateEl) stateEl.textContent = state.enabled
            ? (state.paused ? '一時停止中' : '有効 (稼働中)')
            : '無効';
        if (enabledLabel) enabledLabel.textContent = state.enabled ? 'true' : 'false';
        if (pausedLabel) pausedLabel.textContent = state.paused ? 'true' : 'false';

        if (btnEnable)  btnEnable.style.display  = state.enabled ? 'none' : '';
        if (btnDisable) btnDisable.style.display = state.enabled ? '' : 'none';
        if (btnPause)   btnPause.style.display   = (state.enabled && !state.paused) ? '' : 'none';
        if (btnResume)  btnResume.style.display  = (state.enabled && state.paused)  ? '' : 'none';
        if (tokensBlock) tokensBlock.style.display = state.enabled ? '' : 'none';
        if (issueBlock)  issueBlock.style.display  = state.enabled ? '' : 'none';
    }

    // ---------- 有効化 ----------
    window.aiGmHandleEnable = function(){
        if (!confirm('AI GM を有効化します。ルーム内の参加者 (observer を除く) 全員に同意ダイアログが送られます。\n続行しますか?')) return;
        aiGmFetch('POST', '/host/rooms/' + CONST_ROOM_ID + '/enable-ai-gm', { enabled: true })
            .then(function(r){
                if (r.status === 200 || r.status === 202) {
                    if (r.body && r.body.ai_gm_enabled) {
                        window.ROOM_AI_GM_ENABLED = true;
                        aiGmSetUI({ enabled: true, paused: false });
                        alert('AI GM を有効化しました。');
                        aiGmRefreshTokenList();
                    } else {
                        var pending = (r.body && r.body.pending_consents) ? r.body.pending_consents.join(', ') : '参加者';
                        alert('同意待ちです。\n\n以下の参加者に同意ダイアログを送りました。回答が揃うまで有効化は完了しません:\n' + pending);
                    }
                } else {
                    alertPanelError(r, 'AI GM の有効化');
                }
            }).catch(function(){ alertNetworkError('AI GM の有効化'); });
    };

    // ---------- 無効化 ----------
    window.aiGmHandleDisable = function(){
        if (!confirm('AI GM を無効化します。発行済みトークンは全て失効し、ルーム設定は元に戻ります。\n続行しますか?')) return;
        aiGmFetch('POST', '/host/rooms/' + CONST_ROOM_ID + '/enable-ai-gm', { enabled: false })
            .then(function(r){
                if (r.status === 200) {
                    window.ROOM_AI_GM_ENABLED = false;
                    aiGmSetUI({ enabled: false, paused: false });
                    alert('AI GM を無効化しました。');
                } else {
                    alertPanelError(r, 'AI GM の無効化');
                }
            }).catch(function(){ alertNetworkError('AI GM の無効化'); });
    };

    // ---------- 一時停止 ----------
    window.aiGmHandlePause = function(paused){
        aiGmFetch('POST', '/host/rooms/' + CONST_ROOM_ID + '/gm-pause', { paused: !!paused })
            .then(function(r){
                if (r.status === 200) {
                    aiGmSetUI({ enabled: true, paused: !!paused });
                } else {
                    alertPanelError(r, paused ? 'AI GM の一時停止' : 'AI GM の再開');
                }
            }).catch(function(){ alertNetworkError(paused ? 'AI GM の一時停止' : 'AI GM の再開'); });
    };

    // ---------- トークン発行 ----------
    window.aiGmIssueToken = function(){
        var label = prompt('トークンの用途ラベル (任意、例: Claude Desktop)', '');
        if (label === null) return;
        var body = { scopes: ['read', 'write', 'gm_store'], ttl_hours: 12 };
        if (label) body.label = label;
        aiGmFetch('POST', '/host/rooms/' + CONST_ROOM_ID + '/tokens', body)
            .then(function(r){
                if (r.status === 201 && r.body && r.body.token) {
                    var resEl = document.getElementById('ai_gm_token_result');
                    if (resEl) {
                        // 平文トークンを表示 (発行直後のみ)
                        resEl.innerHTML = '<p style="color:#c33;font-weight:bold;">⚠ 下記トークンはこの画面でしか見られません。アプリ側に設定してください。</p>' +
                            '<textarea readonly style="width:100%;height:50px;font-family:monospace;font-size:10px;" onclick="this.select()">' +
                            r.body.token.replace(/</g, '&lt;') + '</textarea>';
                    }
                    aiGmRefreshTokenList();
                } else {
                    alertPanelError(r, 'トークンの発行');
                }
            }).catch(function(){ alertNetworkError('トークンの発行'); });
    };

    // ---------- トークン一覧 ----------
    // v1.3 (2026-12-31) 列構成: ラベル / アプリ / 発行元 IP / スコープ / 期限 / 最終使用 / 失効
    //   - app_id が null なら「-」、ラベルが null なら「-」
    //   - issued_client_ip != last_used_client_ip なら最終使用 IP に赤字 ⚠ (流出兆候)
    //   - 旧データ (v3 以前に発行) は app_id / IP 列が NULL のまま表示
    window.aiGmRefreshTokenList = function(){
        if (!isHost) return;
        aiGmFetch('GET', '/host/rooms/' + CONST_ROOM_ID + '/tokens', null)
            .then(function(r){
                if (r.status !== 200 || !r.body || !r.body.tokens) return;
                var tbody = document.getElementById('ai_gm_token_list_body');
                if (!tbody) return;
                tbody.innerHTML = '';
                r.body.tokens.forEach(function(t){
                    var tr = document.createElement('tr');
                    if (t.revoked_at) tr.style.color = '#999';

                    var ipMismatch = !!(t.issued_client_ip && t.last_used_client_ip
                                       && t.issued_client_ip !== t.last_used_client_ip);

                    var lastUsedCell;
                    if (t.last_used_at) {
                        lastUsedCell = t.last_used_at.substring(0, 16);
                        if (t.last_used_client_ip) {
                            lastUsedCell += (ipMismatch ? ' ⚠ ' : ' ') + t.last_used_client_ip;
                        }
                    } else {
                        lastUsedCell = '-';
                    }

                    var cells = [
                        t.label || '-',
                        t.app_id || '-',
                        t.issued_client_ip || '-',
                        t.scopes,
                        t.expires_at ? t.expires_at.substring(0, 16) : '-',
                        lastUsedCell,
                        t.revoked_at ? '(失効済)' : null,
                    ];
                    cells.forEach(function(c, idx){
                        var td = document.createElement('td');
                        td.style.cssText = 'padding:2px 4px;border-bottom:1px solid #eee;';
                        if (idx === 5 && ipMismatch && !t.revoked_at) {
                            td.style.color = '#c33';
                            td.title = '発行元 IP (' + t.issued_client_ip + ') と最終使用 IP が異なります。トークン流出の兆候の可能性があります。';
                        }
                        if (idx === 6 && !t.revoked_at) {
                            var btn = document.createElement('button');
                            btn.textContent = '失効';
                            btn.style.cssText = 'font-size:10px;padding:1px 6px;';
                            btn.onclick = function(){ aiGmRevokeToken(t.token_id); };
                            td.appendChild(btn);
                        } else {
                            td.textContent = (c === null || c === undefined) ? '' : String(c);
                        }
                        tr.appendChild(td);
                    });
                    tbody.appendChild(tr);
                });
            });
    };

    window.aiGmRevokeToken = function(tokenId){
        if (!confirm('このトークンを失効させますか?')) return;
        aiGmFetch('DELETE', '/host/rooms/' + CONST_ROOM_ID + '/tokens/' + encodeURIComponent(tokenId), null)
            .then(function(r){
                if (r.status === 204) {
                    aiGmRefreshTokenList();
                } else {
                    alertPanelError(r, 'トークンの失効');
                }
            })
            .catch(function(){ alertNetworkError('トークンの失効'); });
    };

    // ---------- §1.27 参加者リストに「GM (AI)」表示 ----------
    // const.js の既存 participant_space 描画後に DOM を監視して差し込む。
    // 1 秒ごとの data.xml ポーリング後に変化するので MutationObserver で追従。
    function markAiGmInParticipantList(){
        if (!window.ROOM_AI_GM_ENABLED) return;
        var space = document.getElementById('participant_space');
        if (!space) return;
        // 既にマーク済みなら何もしない
        if (space.getAttribute('data-ai-gm-marked') === 'true') return;
        // 既存の participant_list に「GM (AI)」行を追加
        var marker = document.createElement('div');
        marker.className = 'participant_list';
        marker.id = 'ai_gm_participant_marker';
        marker.style.cssText = 'background:#fee;padding:4px;border-left:3px solid #c33;';
        marker.innerHTML = '<p class="top"><span style="font-weight:bold;color:#c33;">🤖 GM (AI)</span></p>' +
                           '<p class="bottom" style="font-size:10px;">AI GM 稼働中</p>';
        space.insertBefore(marker, space.firstChild);
        space.setAttribute('data-ai-gm-marked', 'true');
    }
    // const.js の描画後に発動するため、短い間隔で確認
    setInterval(function(){
        if (window.ROOM_AI_GM_ENABLED) {
            var space = document.getElementById('participant_space');
            if (space && !document.getElementById('ai_gm_participant_marker')) {
                markAiGmInParticipantList();
            }
        } else {
            var marker = document.getElementById('ai_gm_participant_marker');
            if (marker) marker.remove();
            var space = document.getElementById('participant_space');
            if (space) space.removeAttribute('data-ai-gm-marked');
        }
    }, 2000);

})();

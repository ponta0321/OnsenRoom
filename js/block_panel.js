/*========================================================================
ブロック (ホスト専用) パネル JS (v1.3 2026-12-31 新設)

ホスト (CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR) にのみタブを表示し、
IP / principal_id / app_id の排斥追加・解除を扱う。

参加者カードからの呼び出し (blockAddFromParticipant) も提供。
========================================================================*/

(function(){
    var API_BASE = CONST_URL_ROOT + 'api/v1';
    var isHost = (typeof CONST_PRINCIPAL_ID !== 'undefined')
              && (typeof CONST_ROOM_CREATOR !== 'undefined')
              && CONST_PRINCIPAL_ID !== ''
              && CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR;

    window.addEventListener('DOMContentLoaded', function(){
        if (!isHost) return;
        var tab = document.getElementById('setting_block_tab5');
        if (tab) tab.style.display = '';
        // 初回ロード (タブ切替時にも再発火)
        blockRefreshList();
    });

    function blockFetch(method, path, body){
        var opts = {
            method: method,
            credentials: 'same-origin',
            headers: {}
        };
        if (body !== undefined && body !== null) {
            opts.body = JSON.stringify(body);
            opts.headers['Content-Type'] = 'application/json';
        }
        return fetch(API_BASE + path, opts)
            .then(function(res){
                return res.json().then(function(json){
                    return { status: res.status, body: json };
                }).catch(function(){
                    return { status: res.status, body: null };
                });
            });
    }

    function escHtml(s){
        return String(s==null?'':s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function scopeLabel(scope){
        return scope==='ip' ? 'IP'
             : scope==='pid' ? 'プレイヤーID'
             : scope==='app' ? 'アプリ'
             : scope;
    }

    // ---------- 一覧取得 ----------
    window.blockRefreshList = function(){
        if (!isHost) return;
        blockFetch('GET', '/host/rooms/' + CONST_ROOM_ID + '/blocks', null)
            .then(function(r){
                if (r.status !== 200 || !r.body) return;
                var tbody = document.getElementById('block_entry_list_body');
                if (tbody){
                    tbody.innerHTML = '';
                    var rows = [];
                    (r.body.ips || []).forEach(function(v){ rows.push(['ip', v]); });
                    (r.body.principal_ids || []).forEach(function(v){ rows.push(['pid', v]); });
                    (r.body.app_ids || []).forEach(function(v){ rows.push(['app', v]); });
                    if (rows.length === 0){
                        var tr = document.createElement('tr');
                        tr.innerHTML = '<td colspan="3" style="padding:4px;color:#999;">ブロック中のエントリはありません</td>';
                        tbody.appendChild(tr);
                    } else {
                        rows.forEach(function(row){
                            var tr = document.createElement('tr');
                            tr.innerHTML = '<td style="padding:2px 4px;border-bottom:1px solid #eee;">' + escHtml(scopeLabel(row[0])) + '</td>' +
                                           '<td style="padding:2px 4px;border-bottom:1px solid #eee;font-family:monospace;">' + escHtml(row[1]) + '</td>' +
                                           '<td style="padding:2px 4px;border-bottom:1px solid #eee;"></td>';
                            var btn = document.createElement('button');
                            btn.textContent = '解除';
                            btn.style.cssText = 'font-size:10px;padding:1px 6px;';
                            btn.onclick = (function(sc, val){ return function(){ blockRemove(sc, val); }; })(row[0], row[1]);
                            tr.cells[2].appendChild(btn);
                            tbody.appendChild(tr);
                        });
                    }
                }
                // 履歴
                var hbody = document.getElementById('block_history_list_body');
                if (hbody){
                    hbody.innerHTML = '';
                    var hist = (r.body.history || []).slice().reverse(); // 新しい順
                    hist.slice(0, 50).forEach(function(h){
                        var tr = document.createElement('tr');
                        tr.innerHTML = '<td style="padding:2px 4px;border-bottom:1px solid #eee;">' + escHtml((h.at || '').substring(0,16)) + '</td>' +
                                       '<td style="padding:2px 4px;border-bottom:1px solid #eee;">' + (h.action === 'add' ? '追加' : '解除') + '</td>' +
                                       '<td style="padding:2px 4px;border-bottom:1px solid #eee;">' + escHtml(scopeLabel(h.scope)) + '</td>' +
                                       '<td style="padding:2px 4px;border-bottom:1px solid #eee;font-family:monospace;">' + escHtml(h.value) + '</td>' +
                                       '<td style="padding:2px 4px;border-bottom:1px solid #eee;">' + escHtml(h.by || '') + '</td>';
                        hbody.appendChild(tr);
                    });
                }
            })
            .catch(function(){});
    };

    // ---------- 追加 (手動) ----------
    window.blockAddManual = function(){
        var scope = document.getElementById('block_add_scope').value;
        var value = document.getElementById('block_add_value').value.trim();
        var res = document.getElementById('block_add_result');
        if (!value){
            res.textContent = '値を入力してください';
            return;
        }
        blockAddCommon(scope, value, {});
    };

    // ---------- 追加 (参加者カードからの呼び出し) ----------
    // IP と PID の両方をまとめて排斥するため、2 回続けて POST する。
    window.blockAddFromParticipant = function(pid, ip, nick){
        if (!confirm('参加者「' + nick + '」(ID: ' + pid + ', IP: ' + ip + ') を排斥しますか?\n\nIP とプレイヤーID の両方をブロックリストに追加します。')) return;
        var meta = { target_nick: nick, target_pid: pid, target_ip: ip };
        // PID 追加 → 成功後に IP 追加 (エラーは個別に通知)
        blockFetch('POST', '/host/rooms/' + CONST_ROOM_ID + '/blocks', { scope: 'pid', value: pid, target_nick: nick, target_pid: pid, target_ip: ip })
            .then(function(r){
                if (r.status === 201 || r.status === 409){
                    return blockFetch('POST', '/host/rooms/' + CONST_ROOM_ID + '/blocks', { scope: 'ip', value: ip, target_nick: nick, target_pid: pid, target_ip: ip });
                } else {
                    alert('プレイヤーID の排斥に失敗: ' + ((r.body && r.body.message) || r.status));
                    return null;
                }
            })
            .then(function(r2){
                if (r2){
                    if (r2.status === 201 || r2.status === 409){
                        // どちらも成功 or 既存 → 画面更新
                        blockRefreshList();
                    } else {
                        alert('IP の排斥に失敗: ' + ((r2.body && r2.body.message) || r2.status));
                    }
                }
            })
            .catch(function(){ alert('ネットワークエラー: 排斥できませんでした'); });
    };

    // ---------- 追加 (外部連携タブから: app_id 排斥) ----------
    window.blockAddApp = function(appId){
        if (!appId){ return; }
        if (!confirm('外部連携アプリ「' + appId + '」を排斥しますか?\n\nこのルームでこの app_id からの Bearer トークン発行・利用が不可能になります。')) return;
        blockAddCommon('app', appId, { target_app: appId });
    };

    function blockAddCommon(scope, value, meta){
        var body = Object.assign({ scope: scope, value: value }, meta);
        blockFetch('POST', '/host/rooms/' + CONST_ROOM_ID + '/blocks', body)
            .then(function(r){
                var resEl = document.getElementById('block_add_result');
                if (r.status === 201){
                    if (resEl) resEl.textContent = '追加しました (' + scopeLabel(scope) + ': ' + value + ')';
                    blockRefreshList();
                } else if (r.status === 409){
                    if (resEl) resEl.textContent = '既にブロック済みです';
                } else {
                    var msg = (r.body && r.body.detail && r.body.detail.hint_ja) || (r.body && r.body.message) || ('追加失敗 ' + r.status);
                    if (resEl) resEl.textContent = msg;
                    alert(msg);
                }
            })
            .catch(function(){
                var resEl = document.getElementById('block_add_result');
                if (resEl) resEl.textContent = 'ネットワークエラー';
            });
    }

    // ---------- 解除 ----------
    function blockRemove(scope, value){
        if (!confirm(scopeLabel(scope) + ' 「' + value + '」のブロックを解除しますか?')) return;
        blockFetch('DELETE', '/host/rooms/' + CONST_ROOM_ID + '/blocks/' + encodeURIComponent(scope) + '/' + encodeURIComponent(value), null)
            .then(function(r){
                if (r.status === 204){
                    blockRefreshList();
                } else {
                    alert('解除失敗: ' + ((r.body && r.body.message) || r.status));
                }
            })
            .catch(function(){ alert('ネットワークエラー: 解除できませんでした'); });
    }
    window.blockRemove = blockRemove;

})();

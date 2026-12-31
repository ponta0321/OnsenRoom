<?php
/*========================================================================
AI GM ホスト専用パネル (Phase 1 §1.8)

設定ウィンドウのタブ 6「AI GM」に埋め込まれる。クライアント JS で
CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR の時のみ表示。
========================================================================*/
?>
<div class="room_setting_box" id="ai_gm_panel_root">
    <p><label>AI GM 連携 (ホスト専用)</label></p>
    <div id="ai_gm_panel_status">
        <p>ステータス: <span id="ai_gm_state">読み込み中…</span></p>
        <p>AI GM: <span id="ai_gm_enabled_label">—</span></p>
        <p>一時停止: <span id="ai_gm_paused_label">—</span></p>
    </div>

    <div id="ai_gm_panel_controls" style="margin-top:8px;">
        <p>
            <button id="ai_gm_btn_enable" type="button" onclick="aiGmHandleEnable()" style="padding:2px 8px;font-size:11px;">AI GM を有効化</button>
            <button id="ai_gm_btn_disable" type="button" onclick="aiGmHandleDisable()" style="padding:2px 8px;font-size:11px;display:none;">AI GM を無効化</button>
        </p>
        <p>
            <button id="ai_gm_btn_pause" type="button" onclick="aiGmHandlePause(true)" style="padding:2px 8px;font-size:11px;display:none;">AI GM を一時停止</button>
            <button id="ai_gm_btn_resume" type="button" onclick="aiGmHandlePause(false)" style="padding:2px 8px;font-size:11px;display:none;">AI GM を再開</button>
        </p>
    </div>

    <div id="ai_gm_panel_tokens" style="margin-top:12px;display:none;">
        <p><label>トークン管理</label></p>
        <p>
            <button type="button" onclick="aiGmIssueToken()" style="padding:2px 8px;font-size:11px;">新規トークン発行</button>
        </p>
        <div id="ai_gm_token_result" style="margin-top:4px;font-size:11px;color:#c33;"></div>
        <table id="ai_gm_token_list" style="margin-top:6px;font-size:10px;border-collapse:collapse;">
            <thead>
                <tr>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;">ラベル</th>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;">アプリ</th>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;" title="このトークンを発行した時のクライアント IP">発行元 IP</th>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;">スコープ</th>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;">期限</th>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;" title="最終使用日時 と 最終使用 IP。発行元と異なる IP は ⚠ 表示">最終使用</th>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;"></th>
                </tr>
            </thead>
            <tbody id="ai_gm_token_list_body"></tbody>
        </table>
    </div>

    <p id="ai_gm_panel_note" style="margin-top:12px;font-size:10px;color:#666;">
        AI GM を有効化すると、ルーム内の秘匿情報 (プロット・シークレットダイス・ウィスパー) が外部ストアに移行され、
        ローカルに配置したエージェント AI 用ツールからこのルームへ Bearer トークン経由でアクセスできるようになります。
        既存の PL・GM 操作に影響はありません。
    </p>
</div>

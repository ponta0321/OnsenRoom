<?php
/*========================================================================
外部連携パネル (ホスト専用、Phase 1 §1.8 + v1.3 2026-12-31 再編)

設定ウィンドウのタブ 4「外部連携」に埋め込まれる。クライアント JS で
CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR の時のみタブ自体を表示。

セクション構成:
  1. AI GM 連携 .................. 有効化/無効化/一時停止 操作
  2. 発行済みトークン ............ 一覧表示 + 失効
  3. 開発者向け: 手動発行 ........ <details> 折りたたみで既定非表示
                                   (連携アプリ利用時は不要、デバッグ用)
========================================================================*/
?>
<div id="ai_gm_panel_root">

    <!-- ─── セクション 1: AI GM 連携 状態 + 操作 ─── -->
    <div class="room_setting_box">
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

        <p style="margin-top:8px;font-size:10px;color:#666;">
            AI GM を有効化すると、ルーム内の秘匿情報 (プロット・シークレットダイス・ウィスパー) が外部ストアに移行され、
            ローカルに配置したエージェント AI 用ツールからこのルームへ Bearer トークン経由でアクセスできるようになります。
            既存の PL・GM 操作に影響はありません。
        </p>
    </div>

    <!-- ─── セクション 2: 発行済みトークン一覧 ─── -->
    <div id="ai_gm_panel_tokens" class="room_setting_box" style="margin-top:8px;display:none;">
        <p style="display:flex;align-items:center;justify-content:space-between;margin:0;">
            <label>発行済みトークン</label>
            <button type="button" id="ai_gm_btn_refresh_tokens" onclick="aiGmRefreshTokenList()" style="padding:2px 8px;font-size:10px;" title="サーバ最新状態を取り直す (別端末で発行/失効した分を反映)">🔄 更新</button>
        </p>
        <p style="font-size:10px;color:#666;margin:4px 0 6px;">
            連携アプリやツールが発行したトークンの一覧です。身に覚えのないアプリや、
            発行元 IP と最終使用 IP が異なるトークン (⚠ 表示) は即時失効してください。
        </p>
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

    <!-- ─── セクション 3: 開発者向け 手動発行 (折りたたみ、既定非表示) ─── -->
    <div id="ai_gm_panel_issue" class="room_setting_box" style="margin-top:8px;display:none;">
        <details>
            <summary style="cursor:pointer;font-size:11px;color:#666;">
                開発者向け: 手動でトークンを発行する
            </summary>
            <p style="font-size:10px;color:#c33;margin:6px 0 4px;">
                ⚠ 連携アプリ (AI GM アプリ等) を使っている場合、この操作は不要です。<br>
                ブラウザから直接 API を叩きたい開発者・デバッグ用途向けです。
            </p>
            <p>
                <button type="button" onclick="aiGmIssueToken()" style="padding:2px 8px;font-size:11px;">新規トークン発行</button>
            </p>
            <div id="ai_gm_token_result" style="margin-top:4px;font-size:11px;color:#c33;"></div>
        </details>
    </div>

</div>

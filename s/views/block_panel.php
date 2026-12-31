<?php
/*========================================================================
ブロック (ホスト専用) パネル (v1.3 2026-12-31 新設)

設定ウィンドウのタブ 5「ブロック」に埋め込まれる。クライアント JS で
CONST_PRINCIPAL_ID === CONST_ROOM_CREATOR のときのみタブ自体を表示。

機能:
  - 現在ブロック中の IP / principal_id / app_id 一覧
  - 任意エントリを手動で追加 (scope + value)
  - 既存エントリを解除
  - 操作履歴 (最新 50 件)

実際の排斥操作 (参加者カードから) は const.js の blockAddFromParticipant()
が担う。本パネルは「現状の確認」と「緊急の手動追加/解除」用途。
========================================================================*/
?>
<div id="block_panel_root">

    <!-- ─── セクション 1: ブロック中エントリ ─── -->
    <div class="room_setting_box">
        <p style="display:flex;align-items:center;justify-content:space-between;margin:0;">
            <label>ブロック中のエントリ (ホスト専用)</label>
            <button type="button" id="block_btn_refresh" onclick="blockRefreshList()" style="padding:2px 8px;font-size:10px;" title="サーバ最新状態を取り直す">🔄 更新</button>
        </p>
        <p style="font-size:10px;color:#666;margin:4px 0 6px;">
            このルームへの接続を拒否する IP / プレイヤーID / 外部連携アプリ (app_id) の一覧。
            ブラウザ入室・Bearer API 両経路で判定されます。<br>
            身に覚えのないエントリや誤排斥は「解除」ボタンですぐ戻せます。
        </p>
        <table id="block_entry_list" style="margin-top:6px;font-size:10px;border-collapse:collapse;width:100%;">
            <thead>
                <tr>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;text-align:left;">種別</th>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;text-align:left;">値</th>
                    <th style="padding:2px 4px;border-bottom:1px solid #ccc;"></th>
                </tr>
            </thead>
            <tbody id="block_entry_list_body"></tbody>
        </table>
    </div>

    <!-- ─── セクション 2: 手動追加 ─── -->
    <div class="room_setting_box" style="margin-top:8px;">
        <p><label>手動でブロック追加</label></p>
        <p style="font-size:10px;color:#666;margin:4px 0 6px;">
            通常は参加者一覧カードまたは外部連携タブの「排斥」ボタンから操作してください。<br>
            この手動追加は、過去のログで判明した IP / ID / app_id を事前ブロックしたい場合に使います。
        </p>
        <p style="margin:4px 0;">
            <select id="block_add_scope" style="width:120px;">
                <option value="ip">IP アドレス</option>
                <option value="pid">プレイヤーID</option>
                <option value="app">アプリ (app_id)</option>
            </select>
            <input type="text" id="block_add_value" placeholder="値を入力" style="width:220px;padding:2px 4px;" />
            <button type="button" onclick="blockAddManual()" style="padding:2px 8px;font-size:11px;">追加</button>
        </p>
        <div id="block_add_result" style="margin-top:4px;font-size:11px;color:#c33;"></div>
    </div>

    <!-- ─── セクション 3: 操作履歴 ─── -->
    <div class="room_setting_box" style="margin-top:8px;">
        <details>
            <summary style="cursor:pointer;font-size:11px;color:#666;">操作履歴 (最新 50 件)</summary>
            <p style="font-size:10px;color:#666;margin:6px 0 4px;">
                誰がいつ何を追加/解除したかの記録。監査用。
            </p>
            <table id="block_history_list" style="margin-top:6px;font-size:10px;border-collapse:collapse;width:100%;">
                <thead>
                    <tr>
                        <th style="padding:2px 4px;border-bottom:1px solid #ccc;text-align:left;">日時</th>
                        <th style="padding:2px 4px;border-bottom:1px solid #ccc;text-align:left;">操作</th>
                        <th style="padding:2px 4px;border-bottom:1px solid #ccc;text-align:left;">種別</th>
                        <th style="padding:2px 4px;border-bottom:1px solid #ccc;text-align:left;">値</th>
                        <th style="padding:2px 4px;border-bottom:1px solid #ccc;text-align:left;">実行者</th>
                    </tr>
                </thead>
                <tbody id="block_history_list_body"></tbody>
            </table>
        </details>
    </div>

</div>

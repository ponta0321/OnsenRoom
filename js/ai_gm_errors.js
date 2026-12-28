/*========================================================================
エラーメッセージ変換ヘルパ (全モジュール共通)

サーバ側の `code` を「何が起きたか + どうすれば直るか + 再試行可能性」の
ユーザ向け日本語に変換する。alert() の第一引数に直接食わせる想定。

エラーメッセージ 3 原則:
  1. 専門用語なしで何が起きたか述べる
  2. ユーザが何をすればよいか具体的な操作手順を書く
  3. 「もう一度お試しください」/「ページを再読み込みしてください」で終える

使い方:
  fetch(...)
    .then(r => {
        if (r.status === 200) return r.json();
        return r.text().then(t => {
            var code = null;
            try { code = JSON.parse(t).code; } catch(_){}
            var e = new Error('server'); e._userCode = code; throw e;
        });
    })
    .catch(e => {
        alert(window.aiGmErrorMessage(e, { op: '次手番への進行' }));
    });

opts:
  op      — 操作名。未知 code / network エラー時のメッセージに使う (例: '次手番への進行')
  context — 'general' | 'initiative' | 'declaration' | 'ai_gm_host' のいずれか。
            コンテキスト別の文言差分 (例: ai_gm_host の 409 ai_gm_not_enabled) に使う
========================================================================*/

(function(){
    // サーバ `code` → ユーザ向けメッセージ (context 中立のもの)
    var GENERIC = {
        'unauthorized':
            'ルームのセッションが切れています。\nページを再読み込みして、もう一度入室してください。',
        'not_found':
            '対象のデータが見つかりません。\nページを再読み込みしてください。',
        'validation_error':
            '入力内容に問題がありました。\nページを再読み込みしてからもう一度お試しください。',
        'lock_busy':
            'ほかの操作と処理が重なりました。\n数秒待ってからもう一度お試しください。',
        'internal_error':
            'サーバで予期しないエラーが発生しました。\nしばらく待ってからもう一度お試しください。',
        'service_unavailable':
            'サーバが一時的にこの機能を停止しています。\nしばらく待ってからもう一度お試しください。',
        'forbidden_scope':
            'この操作を行う権限がありません。\nルームのホスト (作成者) にお問い合わせください。',
    };

    // コンテキスト別の上書き・追加
    var BY_CONTEXT = {
        initiative: {
            'no_participants':
                'イニシアチブの値が入ったキャラがいません。\n\nキャラ一覧の「イニ」欄に少なくとも 1 人のキャラの値を入力してから、もう一度お試しください。',
            'not_found':
                'ルーム情報が見つかりません。\nページを再読み込みしてください。',
        },
        declaration: {
            'character_not_found':
                '対象のキャラが見つかりませんでした。\nページを再読み込みしてもう一度お試しください。',
        },
        handout: {
            'not_found':
                '対象のハンドアウトが見つかりません。\n一覧を再読み込みしてもう一度お試しください。',
            'forbidden_edit':
                'このハンドアウトを編集する権限がありません。\n編集権限が「製作者のみ」または「製作者 + 宛先」で、あなたがその範囲に含まれない可能性があります。\n必要なら製作者に依頼するか、新しくハンドアウトを作成してください。',
            // 旧 code (後方互換、削除予定)
            'forbidden_not_creator':
                'このハンドアウトは製作者のみ編集/削除/公開できます。\n変更が必要な場合は、製作者に依頼するか、新しくハンドアウトを作成してください。',
        },
        ai_gm_host: {
            'ai_gm_not_enabled':
                'このルームではまだ AI GM が有効化されていません。\n「AI GM」タブで先に有効化してください (参加者全員の同意が必要です)。',
            'not_found':
                '対象のトークンまたはルームが見つかりません。\n一覧を再読み込みしてもう一度お試しください。',
            'forbidden_scope':
                'この操作はルームのホスト (作成者) しか行えません。',
        },
    };

    /**
     * @param {Error|any} e - throw された Error (e._userCode にサーバ code が入っている想定)
     * @param {{op?: string, context?: string}} [opts]
     * @returns {string} alert() に渡せる日本語メッセージ
     */
    window.aiGmErrorMessage = function(e, opts){
        opts = opts || {};
        var op = opts.op || '操作';
        var ctx = opts.context || 'general';

        // _userCode が無い = ネットワーク断 / fetch 自体が reject / JSON パース不能
        if (!e || e._userCode === undefined) {
            return op + 'できませんでした。\n通信状態を確認して、もう一度お試しください。';
        }
        var code = e._userCode;

        // context 別の辞書を優先、無ければ generic、それも無ければデフォルト文
        var dict = BY_CONTEXT[ctx] || {};
        if (Object.prototype.hasOwnProperty.call(dict, code)) return dict[code];
        if (Object.prototype.hasOwnProperty.call(GENERIC, code)) return GENERIC[code];

        return op + 'に失敗しました。\nしばらく待ってからもう一度お試しください。';
    };

    /**
     * fetch レスポンスから _userCode 付き Error を作る共通ヘルパ。
     *
     *   fetch(...).then(window.aiGmThrowIfError).then(json => { ... })
     *     .catch(e => alert(window.aiGmErrorMessage(e, { op: ..., context: ... })));
     *
     * success_status に合致した場合のみ json を解決、それ以外は Error を throw する。
     */
    window.aiGmThrowIfError = function(res, successStatuses){
        var ok = successStatuses || [200];
        if (ok.indexOf(res.status) !== -1) {
            // 204 はボディ無し
            if (res.status === 204) return null;
            return res.json().catch(function(){ return null; });
        }
        return res.text().then(function(t){
            var code = null;
            try { var j = JSON.parse(t); code = j && j.code; } catch(_){}
            var e = new Error('server');
            e._userCode = code;
            e._httpStatus = res.status;
            throw e;
        });
    };
})();

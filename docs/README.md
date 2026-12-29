# オンセンルーム ドキュメント

本ディレクトリには OnsenRoom の開発者向け / 外部連携者向けドキュメントを配置しています。

## 一覧

### API リファレンス ([api/](api/))

ルーム操作 API (REST / `/api/v1/*`) のドキュメント:

- [**api/README.md**](api/README.md) — API 利用者向けリファレンス (全 84 エンドポイントの導線、クイックスタート、認証、エラー表、Recipes)
- [api/endpoints-phase1.md](api/endpoints-phase1.md) — #1-19 (ユーティリティ / リソース / ホスト / gm-status / state / messages GET)
- [api/endpoints-phase2.md](api/endpoints-phase2.md) — #20-45 (messages POST / dice / counter / character / board/background / decks / sidecar / roll-requests / chapter)
- [api/endpoints-phase3.md](api/endpoints-phase3.md) — #46-63 (declarations / initiative / handouts / tokens)
- [api/endpoints-phase4.md](api/endpoints-phase4.md) — #64-84 (safety-pause / board-slots / room-config / gm_store / settings / characters list / board / events)
- [api/openapi.yaml](api/openapi.yaml) — OpenAPI 3.0.3 機械可読定義 (主要 38 パス)

まずは [api/README.md](api/README.md) から読み始めてください。全 84 エンドポイントそれぞれへのリンクが揃っています。

## 参考

- プロジェクトルート [README.md](../README.md) — プロダクト概要・インストール
- [CHANGELOG.md](../CHANGELOG.md) — 変更履歴
- [LICENSE](../LICENSE) — MIT License

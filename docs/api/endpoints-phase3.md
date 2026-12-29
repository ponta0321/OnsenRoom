# エンドポイント詳細 Phase 3 (#46-63)

本ファイルは [README.md](README.md) の Phase 5 で統合予定の作業用素材です (エンドポイント #46〜#63 の詳細仕様)。

対象:
- 宣言完了 (declarations): #46-47 (2本)
- イニシアチブ (initiative): #48-53 (6本)
- ハンドアウト (handouts): #54-59 (6本)
- コマ (tokens): #60-63 (4本)

共通仕様 (書込認証、冪等キー、一時停止、レート制限、共通エラー) は [endpoints-phase2.md](endpoints-phase2.md) の冒頭を参照。

型表記は Phase 1/2 と同じ。

---

## #46 GET /rooms/{room_id}/declarations

全キャラの行動宣言完了状態を取得する。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### リクエスト
- パスパラメータ / クエリ / ボディ: なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `characters` | `object{char_id: object}` | キャラ別状態 (空なら `{}`) |
| `characters[cid].done` | `bool` | 宣言完了済みか |
| `characters[cid].done_at` | `?ISO8601` | 完了時刻 |
| `characters[cid].owner` | `?string` | 所有 participant_id |
| `done_count` | `int` | 完了済みキャラ数 |
| `total` | `int` | 登録済みキャラ数 |
| `version` | `int` | `gm_store["declaration:state"]` の version |
| `updated_at` | `?ISO8601` | 最終更新時刻 |

### 副作用
- なし (読取のみ)

### 関連
- 個別キャラの `done` トグルは Cookie 認証エンドポイント `exe/set_my_declaration.php` で実施
- 本 API は参照 + 全リセットのみ

### curl 例
```bash
curl -H "Authorization: Bearer $TOKEN" \
  https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/declarations
```

---

## #47 POST /rooms/{room_id}/declarations/reset-all

全キャラの宣言完了状態を未完了に戻す。

### 認証
- Bearer `write` または `pl_proxy` + ルーム一致

### リクエスト
- ボディ: なし (冪等操作)

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `reset` | `bool` | 常に `true` |
| `version` | `int` | リセット後の新 version |
| `seq` | `?int` | events.sqlite seq |

### 副作用
- `gm_store.sqlite.kv["declaration:state"]` を `{"characters": {}}` に UPSERT (`version++`)
- `events.sqlite` に `declarations_reset` INSERT

### 発火イベント
- `declarations_reset` (payload: `{actor_mode}`)

---

## イニシアチブ (#48-53) 共通仕様

セッション中の戦闘順表 + 現手番ポインタを管理する 6 エンドポイント。

- **データ SoT**: 各キャラ XML の `<initiative_value>` + `data.xml.head.initiative_round` / `initiative_current`
- **PL 側**: Cookie API `exe/set_initiative.php` で自キャラ値を設定可
- **本 API**: AI GM / GM 用 (全操作フラット権限)

---

## #48 GET /rooms/{room_id}/initiative

現在のイニシアチブ状態 (ラウンド、現手番、全キャラ値) を取得する。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `round` | `int` | 現ラウンド (0 = 戦闘開始前) |
| `current` | `?float` | 現手番のイニシアチブ値 (round=0 なら null) |
| `max` | `?float` | 最高値 (値付きキャラが無ければ null) |
| `order` | `array<object>` | キャラ順 (値付き降順、値なしは末尾) |
| `order[].char_id` | `string` | キャラ ID |
| `order[].name` | `string` | キャラ名 |
| `order[].owner` | `string` | 所有 participant_id |
| `order[].initiative_value` | `?float` | イニ値 (未設定時 null) |
| `order[].is_current` | `bool` | 現手番か (`round>0 && value == current`) |

### 副作用
- なし

---

## #49 POST /rooms/{room_id}/initiative/next-turn

次手番へ進める (DodontoF RoundTimer.next と同ロジック)。

### ロジック
1. `round == 0` なら戦闘開始: `round=1`, `current=max`
2. それ以外: 現 `current` より小さい最大値へ移動
3. 見つからなければラウンド送り: `round++`, `current=max`

### 認証
- Bearer `write` or `pl_proxy` + ルーム一致

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `round` | `int` | 新ラウンド |
| `current` | `float` | 新現手番値 |
| `seq` | `?int` | events seq |

### 主なエラー
- `422 no_participants`: 値付きキャラが 0

### 副作用
- `data.xml.head.initiative_round` / `initiative_current` 更新
- `events.sqlite` に `initiative_round_changed` INSERT (`reason:"next-turn"`, `prev_round`, `prev_current` 等 payload)

### 発火イベント
- `initiative_round_changed`

---

## #50 POST /rooms/{room_id}/initiative/reset

ラウンドを 1 に戻す (`round=1`, `current=max`)。キャラ値は保持。

### リクエスト
- ボディ: なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `round` | `int` | 常に 1 |
| `current` | `float` | `max` |
| `seq` | `?int` | events seq |

### 主なエラー
- `422 no_participants`: 値付きキャラが 0

### 発火イベント
- `initiative_round_changed` (`reason:"reset"`)

---

## #51 POST /rooms/{room_id}/initiative/clear-all

全キャラのイニシアチブ値をクリア + `round=0`。

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `keep_values` | `bool` | 任意 | `false` | `true` ならキャラ値を残して `round` のみ 0 に |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `round` | `int` | 常に 0 |
| `current` | `int` | 常に 0 |
| `keep_values` | `bool` | 入力そのまま |
| `seq` | `?int` | events seq |

### 副作用
- `keep_values=false` なら全キャラ XML の `<initiative_value>` を空に
- `data.xml.head.initiative_round=0` / `initiative_current=0`
- `events.sqlite` に `initiative_round_changed` (`reason:"clear-all"`, `keep_values` 含む)

---

## #52 POST /rooms/{room_id}/initiative/active

現手番を任意値 or 任意キャラにジャンプさせる (GM 介入)。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `value` | `number` | **どちらか必須** | ジャンプ先イニ値 |
| `character_id` | `string` | **どちらか必須** | ジャンプ先キャラ ID (そのキャラのイニ値へ) |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `round` | `int` | ラウンド (0 なら 1 に昇格) |
| `current` | `float` | ジャンプ先値 |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: `value` も `character_id` もなし / `value` が非数値
- `404 character_not_found`: `character_id` が存在しない
- `422 no_initiative_value`: 指定キャラにイニ値未設定

### 発火イベント
- `initiative_round_changed` (`reason:"active-jump"`)

---

## #53 POST /rooms/{room_id}/initiative/set

GM が指定キャラのイニ値を設定する (NPC の値入力用途、所有権チェックなし)。

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `character_id` | `string` | ○ | 対象キャラ ID (`^[a-zA-Z0-9_-]+$`) |
| `value` | `number\|null` | ○ | 新イニ値 (`-9999`〜`9999`)。`null` or `""` で値クリア |

- 整数なら整数表記、小数なら最大 2 桁 (末尾ゼロ削除) で保存

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `char_id` | `string` | 入力そのまま |
| `value` | `?float` | 設定後の値 (クリア時 null) |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: character_id 形式不正 / value 範囲外 / 非数値
- `404 character_not_found`: ルームに該当キャラなし

### 副作用
- `data.xml.body.character[*].initiative_value` を書換
- キャラ個別 XML (`characterlist.php` 経由の `classCharacter`) も `initiative_value` を保存 (best effort、失敗時はエラーログのみ)
- `events.sqlite` に `character_initiative_changed` INSERT

### 発火イベント
- `character_initiative_changed`

---

## ハンドアウト (#54-59) 共通仕様

PL への配布資料 (PC 別個別情報 / 公開配布物 / 段階開示) を統一モデルで扱う 6 エンドポイント。

### データモデル
- ストレージ: `gm_store.sqlite.kv` の `handout:<ho_id>` キーに JSON 保存 (1 件 1 レコード)
- `ho_id`: `ho_<8hex>` 形式

### 可視性 (`visibility`)
| 値 | 意味 |
|---|---|
| `hidden` | 完全非表示 (宛先 PL からも見えない) |
| `title_only` | タイトルだけ見える (本文は空文字) |
| `revealed` | 全部見える |

### 状態 (`status`)
| 値 | 意味 |
|---|---|
| `draft` | 下書き (作成者のみ見える) |
| `published` | 公開 (visibility の規則で配信) |

### 編集権限 (`edit_permission`)
| 値 | 編集可能者 |
|---|---|
| `creator_only` | 作成者のみ (+ AI GM Bearer 特権) |
| `creator_and_recipients` | 作成者 + 宛先 PL (+ AI GM Bearer) |
| `everyone` | 全参加者 |

AI GM Bearer (= `pl_proxy` スコープを含まない Bearer) は常に編集可 (シナリオ運営役の特権)。

### 可視性判定の視点
- `pl_proxy` スコープ付き Bearer: トークン発行時の `issued_by_participant_id` 視点でフィルタ
- `read`/`write` のみ (AI GM Bearer): 全可視、`read_receipts` も見える

---

## #54 POST /rooms/{room_id}/handouts

ハンドアウトを新規作成する。

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `title` | `string` | ○ | - | 1〜200 文字 |
| `body` | `string` | 任意 | `""` | 0〜10000 文字 |
| `recipients` | `array<string>` | 任意 | `[]` | 宛先 participant_id 配列 (`[]` = 全員宛)。英数字のみ |
| `visibility` | `enum<"hidden"\|"title_only"\|"revealed">` | 任意 | `"revealed"` | 公開レベル |
| `status` | `enum<"draft"\|"published">` | 任意 | `"published"` | 状態 |
| `edit_permission` | `enum<"creator_only"\|"creator_and_recipients"\|"everyone">` | 任意 | `"creator_only"` | 編集権限 |
| `pc_label` | `?string` | 任意 | `null` | 自由ラベル (20 文字以内、例 `"PC1"`) |
| `tags` | `array<string>` | 任意 | `[]` | タグ (各 30 文字、最大 10 個) |

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `handout` | `object` | 作成されたハンドアウト (スキーマは下記 #56 参照) |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: title 空/長さ超過、body 長さ超過、recipients 形式不正、visibility/status/edit_permission 不正、pc_label/tag 長さ超過、tag 件数超過

### 副作用
- `gm_store.sqlite.kv["handout:<ho_id>"]` に INSERT
- `events.sqlite` に `handout_created` INSERT

### 発火イベント
- `handout_created`

### curl 例
```bash
curl -X POST https://trpgonsenroom.com/api/v1/rooms/$ROOM_ID/handouts \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"title":"PC1 ハンドアウト","body":"あなたは村出身の探索者で...","recipients":["pl001"],"visibility":"revealed","edit_permission":"creator_only","pc_label":"PC1"}'
```

---

## #55 GET /rooms/{room_id}/handouts

ハンドアウト一覧を取得する (可視範囲でフィルタ)。

### 認証
- Bearer `read` + ルーム一致 + read レート制限

### リクエスト
- クエリパラメータ / ボディ: なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `handouts` | `array<object>` | ハンドアウト配列 (詳細は #56) |
| `total` | `int` | 件数 |

### 視点
- `pl_proxy` スコープ付き: `issued_by_participant_id` 視点でフィルタ (自分が見られるもののみ)
- それ以外 (AI GM Bearer): 全件、`read_receipts` 付き

---

## #56 GET /rooms/{room_id}/handouts/{handout_id}

ハンドアウト 1 件を取得する (可視範囲外なら 404)。

### パスパラメータ

| 名前 | 型 | 制約 |
|---|---|---|
| `handout_id` | `string` | `^ho_[a-f0-9]+$` |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `handout.handout_id` | `string` | HO ID |
| `handout.title` | `string` | タイトル |
| `handout.body` | `string` | 本文 (`visibility!="revealed"` or 宛先外なら空文字) |
| `handout.recipients` | `array<string>` | 宛先 (`[]`=全員宛) |
| `handout.visibility` | `enum<...>` | 公開レベル |
| `handout.status` | `enum<"draft"\|"published">` | 状態 |
| `handout.edit_permission` | `enum<...>` | 編集権限 |
| `handout.pc_label` | `?string` | 自由ラベル |
| `handout.tags` | `array<string>` | タグ |
| `handout.attachments` | `array<object>` | 添付 (現状は空配列) |
| `handout.created_by` | `string` | 作成者 actor |
| `handout.created_at` | `ISO8601` | 作成時刻 |
| `handout.updated_at` | `ISO8601` | 最終更新時刻 |
| `handout.last_edited_by` | `?string` | 最終編集者 actor |
| `handout.revealed_at` | `?ISO8601` | 公開時刻 (revealed のとき) |
| `handout.revealed_by` | `?string` | 公開者 actor |
| `handout.read_receipts` | `object{participant_id: ISO8601}` | 既読受信記録 (AI GM Bearer のみ) |

### 主なエラー
- `400 validation_error`: handout_id 形式不正
- `404 not_found`: HO なし or 可視範囲外 (存在ごと秘匿)

---

## #57 PATCH /rooms/{room_id}/handouts/{handout_id}

ハンドアウトを部分更新する。

### リクエストボディ
#54 の作成と同じフィールドを任意組み合わせで指定 (未指定は変更なし)。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `handout` | `object` | 更新後のハンドアウト (呼出者視点で射影) |
| `seq` | `?int` | events seq |

### 編集権限
- `edit_permission` ルールに従う
- `creator_only`: `actor == created_by` のみ
- `creator_and_recipients`: `actor == created_by` or `pl_proxy` で自分 pid が recipients 内
- `everyone`: 認証済みなら全員
- AI GM Bearer: 無条件可

### 特殊挙動
- `visibility` が `"revealed"` に変化した瞬間、`revealed_at` と `revealed_by` が自動スタンプ

### 主なエラー
- `400 validation_error`: 入力フィールド不正
- `403 forbidden_edit`: 編集権限なし
- `404 not_found`: HO なし

### 副作用
- `gm_store.sqlite.kv["handout:<ho_id>"]` 更新
- `events.sqlite` に `handout_updated` INSERT (payload: `changed_fields`)

### 発火イベント
- `handout_updated`

---

## #58 DELETE /rooms/{room_id}/handouts/{handout_id}

ハンドアウトを削除する。

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `deleted` | `bool` | 常に `true` |
| `handout_id` | `string` | 入力そのまま |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: handout_id 形式不正
- `403 forbidden_edit`: 編集権限なし (ルールは #57 と同じ)
- `404 not_found`: HO なし

### 副作用
- `gm_store.sqlite.kv["handout:<ho_id>"]` 削除
- `events.sqlite` に `handout_deleted` INSERT

---

## #59 POST /rooms/{room_id}/handouts/{handout_id}/reveal

ハンドアウトを公開 or 回収する。

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 説明 |
|---|---|---|---|---|
| `revealed` | `bool` | 任意 | `true` | `true`=公開 (`visibility=revealed`)、`false`=回収 (`visibility=hidden`) |
| `recipients` | `array<string>` | 任意 | 変更なし | 宛先追加 (既存に累積マージ、重複なし) |

### レスポンス `200 OK`
#56 と同じスキーマ (更新後の HO 全体)。

### 副作用
- `visibility` 更新 (`revealed` or `hidden`)
- `status = "published"` に強制昇格
- `revealed=true` なら `revealed_at`/`revealed_by` 更新
- `recipients` 追加指定時は累積マージ
- `events.sqlite` に `handout_revealed` INSERT

### 発火イベント
- `handout_revealed`

### 編集権限
- #57 と同じ (`edit_permission` ルールに従う)

### 主なエラー
- `400 validation_error`: handout_id 形式不正
- `403 forbidden_edit`: 編集権限なし
- `404 not_found`: HO なし

---

## コマ (#60-63) 共通仕様

ボード上のコマを単一コマ単位で操作する 4 エンドポイント。

### データモデル
- SoT: `data.xml.head.map_data` (`^` 区切り、`|` 区切り 10 フィールド)
- フィールド順: `[id, image_url, top(y), left(x), width, height, _, display_name, rotation, z_index]`
  - 位置は `[2]=y, [3]=x` の順 (既存 UI 互換)
- 仮置き/確定モデルは不採用 (2026-12-29 再設計)、すべて即確定

### 秘匿コマ
- `token_id` が `chessmanOtB` または `chesscharOtB` を含むものが秘匿コマ
- 秘匿コマの作成・読取・移動・更新・削除は `gm_store` スコープ必須
- ただし **AI GM Bearer** (= `pl_proxy` スコープを含まない Bearer) は常に全操作可 (シナリオ運営役の特権)

### ID 自動生成
- `secret=true` なら `chessmanOtB<8hex>`
- `secret=false` なら `tok_<8hex>`

### 既存 UI との共存
- `exe/putpositiondata.php` (ドラッグ移動) は従来通り動作
- API と UI は `classFileLock` で同時書込を調停

---

## #60 POST /rooms/{room_id}/tokens

コマを新規配置する。

### リクエストボディ

| フィールド | 型 | 必須 | デフォルト | 制約 | 説明 |
|---|---|---|---|---|---|
| `x` | `int` | ○ | - | - | X 座標 (px) |
| `y` | `int` | ○ | - | - | Y 座標 (px) |
| `token_id` | `string` | 任意 | 自動生成 | `^[a-zA-Z0-9_-]+$`, 64 文字以内 | ID を明示指定 |
| `image_url` | `string` | 任意 | `""` | 500 文字以内 | 画像 URL |
| `display_name` | `string` | 任意 | `""` | 100 文字以内 | 表示名 |
| `width_px` | `int` | 任意 | 50 | 1〜512 | 幅 |
| `height_px` | `int` | 任意 | 50 | 1〜512 | 高さ |
| `rotation_deg` | `int` | 任意 | 0 | 0〜359 | 回転角度 |
| `secret` | `bool` | 任意 | `false` | - | 秘匿コマ (ID 自動生成時のプレフィックスに影響) |

### レスポンス `201 Created`

| フィールド | 型 | 説明 |
|---|---|---|
| `token.token_id` | `string` | 割り当てられた ID |
| `token.image_url` | `?string` | 画像 URL (空文字は null) |
| `token.confirmed_position` | `object{map_id:string, x:int, y:int}` | 位置 |
| `token.width_px` | `int` | 幅 |
| `token.height_px` | `int` | 高さ |
| `token.display_name` | `string` | 表示名 |
| `token.rotation_deg` | `int` | 回転 |
| `token.z_index` | `int` | 既存 max(z_index) + 1 |
| `token.secret` | `bool` | ID プレフィックスから自動判定 |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: 必須フィールドなし、サイズ範囲外、ID 形式不正
- `403 forbidden_scope`: 秘匿コマ作成で gm_store スコープなし (pl_proxy の場合のみ)
- `409 conflict`: 指定した token_id が既存

### 副作用
- `data.xml.head.map_data` に追記
- `events.sqlite` に `token_placed` INSERT

### 発火イベント
- `token_placed`

---

## #61 POST /rooms/{room_id}/tokens/{token_id}/move

コマの位置のみを変更する。

### パスパラメータ

| 名前 | 型 | 制約 |
|---|---|---|
| `token_id` | `string` | `^[a-zA-Z0-9_-]+$`, 64 文字以内 |

### リクエストボディ

| フィールド | 型 | 必須 | 説明 |
|---|---|---|---|
| `x` | `int` | ○ | 新 X 座標 (px) |
| `y` | `int` | ○ | 新 Y 座標 (px) |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `token` | `object` | 更新後のコマ (#60 と同じスキーマ) |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: x/y なし or 非数値
- `403 forbidden_scope`: 秘匿コマ移動で gm_store スコープなし (pl_proxy のみ)
- `404 not_found`: コマが見つからない

### 副作用
- `map_data` レコードの `[2]=y`, `[3]=x` を更新
- `events.sqlite` に `token_moved` INSERT (payload: `{token_id, from:{x,y}, to:{x,y}}`)

### 発火イベント
- `token_moved`

---

## #62 PATCH /rooms/{room_id}/tokens/{token_id}

コマの属性を部分更新する (位置含む)。

### リクエストボディ
全フィールド任意、少なくとも 1 つ指定:

| フィールド | 型 | 制約 | 説明 |
|---|---|---|---|
| `x`, `y` | `int` | - | 位置 |
| `width_px`, `height_px` | `int` | 1〜512 | サイズ |
| `rotation_deg` | `int` | 0〜359 | 回転 |
| `display_name` | `string` | 100 文字以内 | 表示名 |
| `image_url` | `string` | 500 文字以内 | 画像 URL |
| `z_index` | `int` | - | レイヤー順 |

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `token` | `object` | 更新後のコマ |
| `changed_fields` | `array<string>` | 実際に変更されたフィールド名の配列 |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: フィールド範囲外
- `403 forbidden_scope`: 秘匿コマ更新で gm_store スコープなし (pl_proxy のみ)
- `404 not_found`: コマが見つからない

### 副作用
- `map_data` レコード更新
- `events.sqlite` に `token_updated` INSERT (payload: `{token_id, changed_fields, actor_mode}`)

### 発火イベント
- `token_updated`

---

## #63 DELETE /rooms/{room_id}/tokens/{token_id}

コマを削除する。

### リクエスト
- ボディ: なし

### レスポンス `200 OK`

| フィールド | 型 | 説明 |
|---|---|---|
| `deleted` | `bool` | 常に `true` |
| `token_id` | `string` | 入力そのまま |
| `seq` | `?int` | events seq |

### 主なエラー
- `400 validation_error`: token_id 形式不正
- `403 forbidden_scope`: 秘匿コマ削除で gm_store スコープなし (pl_proxy のみ)
- `404 not_found`: コマが見つからない

### 副作用
- `map_data` から該当レコード削除
- `events.sqlite` に `token_removed` INSERT

### 発火イベント
- `token_removed`

---

## Phase 3 完了判定

- [x] #46 GET /declarations
- [x] #47 POST /declarations/reset-all
- [x] #48 GET /initiative
- [x] #49 POST /initiative/next-turn
- [x] #50 POST /initiative/reset
- [x] #51 POST /initiative/clear-all
- [x] #52 POST /initiative/active
- [x] #53 POST /initiative/set
- [x] #54 POST /handouts
- [x] #55 GET /handouts
- [x] #56 GET /handouts/{ho_id}
- [x] #57 PATCH /handouts/{ho_id}
- [x] #58 DELETE /handouts/{ho_id}
- [x] #59 POST /handouts/{ho_id}/reveal
- [x] #60 POST /tokens
- [x] #61 POST /tokens/{token_id}/move
- [x] #62 PATCH /tokens/{token_id}
- [x] #63 DELETE /tokens/{token_id}

**実装詳細化済み: 18 エンドポイント / 当 Phase 範囲 18 本中 (100%)**

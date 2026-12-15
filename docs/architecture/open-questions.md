# 実装前の未決事項一覧

このドキュメントは、MVP 文書レビューを一巡した時点で残っている判断待ち項目をまとめた一覧です。AI エージェントが実装へ進む前の確認にも使いますが、固定された TODO リストではなく、実装を進めながら更新する運用ログとして扱います。

---

## 1. 使い方

- `未解決`: まだ判断待ちの項目
- `運用確定`: 当面は運用で吸収すると決めた項目
- `将来送り`: 今は対象外で、Phase 2 以降で別途設計する項目
- `解消済み`: 設計書へ反映し、この一覧では履歴としてだけ残す項目

原則として、対象実装に直結する `未解決` が残ったままコード実装へ進みません。`運用確定` と `将来送り` は、現在の MVP 実装を止めない前提で管理します。`解消済み` は、設計書へ反映した後に履歴として残すか、不要なら削除します。

実装中の更新ルール:

1. 実装前に、対象タスクへ直接効く項目だけ確認する
2. 実装中に新しい判断待ちが出たら、この文書へ追加する
3. 判断が固まったら、元の設計書へ反映する
4. 反映後に、この文書の状態を `解消済み` に変えるか、一覧から削除する

---

## 2. 未解決

### 2.1 運用目標

状態: `未解決`

1. バックアップからの復元目標時間
2. バックアップ保持世代数
3. ログ保持期間
4. 障害通知先と通知手段

関連文書:

- [requirements.md](../requirements.md)
- [hosting-and-operations-constraints.md](./hosting-and-operations-constraints.md)

影響:

- 運用設計
- 監視・障害対応
- README やインストールガイドへの記載内容

### 2.2 パスワード再設定をいつ入れるか

状態: `未解決`（M1 を止めない）

- M1 はログイン・ログアウトだけを作る（ExecPlan 007）。パスワード再設定はメール送信を伴う
- 推奨: M3 の招待と同じメールの仕組みに載せ、M3 で入れる。MVP の公開までには必要
- 決める人: メンテナ。M3 の ExecPlan を作る前に決める

関連文書:

- [requirements.md](../requirements.md) の 3.4、6.5.3
- [mvp-implementation-roadmap.md](./mvp-implementation-roadmap.md) の M3

### 2.3 権限外アクセスの応答

状態: `未解決`（仮決めで実装を進め、ExecPlan 011 のマージ前に確認する）

- 仮決め: ロールの範囲外の画面は 403、他人のデータ（別のエンジニアの契約など）は 404（存在を漏らさない）、未ログインはログイン画面へ
- 影響: ExecPlan 007 のアクセス制御、009・010 の Policy、011 の画面とテスト
- 決める人: メンテナ。ExecPlan 011 の PR で実際の振る舞いを見て確認する。確認後に [access-control-and-roles.md](./access-control-and-roles.md) へ反映する

### 2.4 振込先口座の登録を MVP に入れるか

状態: `未解決`（M1 を止めない）

- [ui-and-screen-design.md](./ui-and-screen-design.md) の 3.1 は MVP のプロフィールと設定を「スキルシートと口座設定を中心」とする
- 一方、[requirements.md](../requirements.md) は振込先の管理を「4.3 支払通知・請求」（Phase 2）に置き、ロードマップの M3 の分割案にも口座設定が無い
- M1 では口座の属性を作らない（ExecPlan 009）。銀行口座は強いアクセス制御の対象（[access-control-and-roles.md](./access-control-and-roles.md) の 5）
- 決める人: メンテナ。M3 の ExecPlan を作る前に決める。MVP に入れるなら M3 の分割案に足す

### 2.5 要件定義書 7.2 の属性と M1 のモデルの差

状態: `未解決`（M1 を止めない。ExecPlan 009・010 の着手前に確認する）

M1 では将来フェーズ専用の属性を先回りしないため、[requirements.md](../requirements.md) の 7.2 の主要属性のうち次を作らない予定。

- `Engineer` の `skills`・`ai_skills`: `SkillSheet` に持つ（[data-model.md](./data-model.md) の 3.4）。重ねて持たない
- `Engineer` の `hourly_rate`・`invoice_no`: 支払通知（Phase 2）で使う。2.4 の振込先口座と合わせて決める
- `Engineer` の `status`: 契約から導く（稼働中・未稼働）。列は持たない
- `Project` の `ai_skills`: AI マッチング（Phase 3）で使う
- `Contract` の支払いサイト: 7.2 に無いが 4.2.2 にあるため作る

決める人: メンテナ。差を認めるなら 7.2 を「MVP で作る属性」と分けて書き直すかを合わせて決める。

---

## 3. 運用確定

### 3.1 稼働記録の例外

状態: `運用確定`

- 日跨ぎ稼働は MVP では対象外とし、当日分を分けて手動入力する
- 休憩時間の厳密管理は MVP では行わない
- 同一契約・同一日の複数セッションは 1 日 1 件へ集約する
- 提出締め日は MVP ではシステム設定で縛らず、運用で吸収する

関連文書:

- [work-record-and-report-design.md](./workflows/work-record-and-report-design.md)

### 3.2 契約添付

状態: `運用確定`

- `OrderDocument` は MVP 必須ではなく、契約条件登録を優先する
- 注文書 PDF 添付は必要なら初期対応候補として入れるが、契約成立要件にはしない

関連文書:

- [data-model.md](./data-model.md)
- [project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md)

---

## 4. 将来送り

### 4.1 契約と案件

状態: `将来送り`

- 月途中の契約条件変更をどう扱うか
- `agent_client` を含む請求処理 UI をどう構成するか
- `client_engineer_direct` の専用 UI を作るか

関連文書:

- [project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md)
- [notes/contract-work-record-design.md](../notes/contract-work-record-design.md)

### 4.2 稼働と月次報告

状態: `将来送り`

- 精算幅に対する厳密な進捗表示
- 「あと何日休めるか」の余裕日数表示
- 独自フォーマット案件の解析や自動計算

関連文書:

- [requirements.md](../requirements.md)
- [work-record-and-report-design.md](./workflows/work-record-and-report-design.md)

### 4.3 CRM・AI・公開系

状態: `将来送り`

- クライアント/エンジニア CRM の属性追加
- AI マッチング専用画面とサマリー仕上げ導線
- 公開プロフィールの UI と公開範囲設計
- 外部サービス連携データの可視化

関連文書:

- [requirements.md](../requirements.md)
- [ui-and-screen-design.md](./ui-and-screen-design.md)
- [data-model.md](./data-model.md)

---

## 5. 更新テンプレート

新しい項目を追加するときは、次の形を使います。

```text
### 章番号 項目名

状態: `未解決`

- 判断待ちの内容
- 影響する設計や実装

関連文書:

- path/to/doc.md
```

設計書へ反映した後は、必要に応じて次のように残します。

```text
状態: `解消済み`
反映先:
- path/to/doc.md
```

---

## 6. AI 実装前チェック

実装に入る前に次を確認します。

1. `未解決` に残っている項目が、対象実装に直接影響しないか
2. `運用確定` とした項目を、AI が勝手に機能化しようとしていないか
3. `将来送り` の項目を MVP の migration や画面に持ち込もうとしていないか

判断に迷ったら、まず設計書を更新し、必要なら `notes/` に個別メモを追加します。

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


### 2.2 契約の期間中の更新・途中終了・期間

状態: `未解決`（ExecPlan 010 のファイルを作る前に決める）

`project-contract-lifecycle.md` 4.2・6.4 は「更新は新しい条件レコードを追加し、月初から有効」とするが、開始済みの契約の旧期間をどう閉じるか、途中で終える操作、終了日の扱いが決まっていない。

1. 期間中の更新（例: 1〜12月の契約を4月1日から新条件にする）
   - A（推奨）: 旧契約の終了日を「新条件の開始日の前日」へ前倒しする操作だけを許し、新条件の契約を追加する。条件の履歴は契約の並びで残る
   - B: 契約（期間）と契約条件（時点ごとの単価など）を別のモデルにし、条件だけを追加する。4.2 の文言に近いが、モデルが2層になる
2. 途中終了
   - A（推奨）: 終了日の前倒しを許す。ただし、確定済みの稼働報告がある月より前には動かせない
   - B: 途中終了は扱わず、終了日まで契約を残す
3. 終了日
   - A（推奨）: 必須。期間重複の検査と更新の判断が単純になる
   - B: 任意（無期限の契約を許す）
4. 期間の重複
   - A（推奨）: 同じエンジニア・同じ案件・同じ当事者の組み合わせで期間が重なる契約を、登録・更新のどちらでも禁止する
   - B: 重複を許し、稼働記録の入力時に契約を選ばせる

関連文書: [workflows/project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md)、[data-model.md](./data-model.md)

影響: ExecPlan 010（`Contract` と `ContractService`）、011（契約の画面）、M2 の稼働記録（契約期間との整合）

### 2.3 「稼働中」と「次回更新日」の定義

状態: `未解決`（ExecPlan 011 のファイルを作る前に決める）

1. エンジニアの「稼働中」
   - A（推奨）: 今日を含む期間の `agent_engineer` か `client_engineer_direct` の契約がある。`agent_client` の契約は数えない
   - B: 案件の状態（稼働前・稼働中・終了）から導く
2. 「次回更新日」（requirements.md 4.2.3）
   - A（推奨）: 契約の終了日の翌日とみなす（2.2 で終了日を必須にする前提。属性を足さない）
   - B: 契約に次回更新日の属性を持つ

関連文書: [../requirements.md](../requirements.md)、[workflows/project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md)

影響: ExecPlan 011（エンジニア一覧・契約の表示）、Phase 2 の更新通知

### 2.4 最初のオーナーと、M1 でのエンジニアの作成経路

状態: `未解決`（ExecPlan 007 のファイルを作る前に決める）

招待は M3 で、開発用の Seeder は `local`・`testing` でしか動かない。本番で最初のオーナーを作る手段と、M1 の画面で契約に紐付けるエンジニアを作る手段が無い。

1. 最初のオーナー
   - A（推奨）: インストール手順で実行する Artisan コマンド（例: オーナーを1人作るコマンド）を ExecPlan 007 で用意する
   - B: 初回アクセス時のセットアップ画面
2. M1 のエンジニア
   - A（推奨）: M1 は公開しないので、開発用の Seeder だけで作る。本番での作成は M3 の招待から。M1 の契約画面は、エンジニアがいないときの表示を持つ
   - B: M1 にエージェント向けの簡易なエンジニア作成画面を入れる

関連文書: [access-control-and-roles.md](./access-control-and-roles.md)、[mvp-implementation-roadmap.md](./mvp-implementation-roadmap.md)

影響: ExecPlan 007・011、M3 の招待、インストールガイド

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

---

## 7. 解消済み

判断が固まり、設計書へ反映した項目の履歴。

### 7.1 パスワード再設定をいつ入れるか

状態: `解消済み`（2026-12-16 メンテナ決定）

- M3 で、招待と同じメール送信の仕組みに載せて入れる。M1（ExecPlan 007）はログイン・ログアウトだけ

反映先:

- [mvp-implementation-roadmap.md](./mvp-implementation-roadmap.md) の 4.3 M3

### 7.2 権限外アクセスの応答

状態: `解消済み`（2026-12-16 メンテナ決定）

- 未ログインはログイン画面へ。ロールの範囲外の画面は 403。他人のデータ（別のエンジニアの契約など）は 404 にして存在を漏らさない

反映先:

- [access-control-and-roles.md](./access-control-and-roles.md) の 6.4

### 7.3 振込先口座の登録を MVP に入れるか

状態: `解消済み`（2026-12-16 メンテナ決定）

- MVP には入れず、支払通知と同じ Phase 2 で扱う。銀行口座は強いアクセス制御の対象のため、使う時点まで持たない

反映先:

- [ui-and-screen-design.md](./ui-and-screen-design.md) の 3.1・5.1
- [requirements.md](../requirements.md) の 5.2.6

### 7.4 要件定義書 7.2 の属性と M1 のモデルの差

状態: `解消済み`（2026-12-16 メンテナ決定）

- 将来フェーズ専用の属性は先回りして作らない。7.2 の表に、各属性をどのフェーズで作るかを書き分けた

反映先:

- [requirements.md](../requirements.md) の 7.2

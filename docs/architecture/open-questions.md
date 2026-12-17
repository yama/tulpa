# 実装前の未決事項一覧

このドキュメントは、MVP 文書レビューを一巡した時点で残っている判断待ち項目をまとめた一覧です。AI エージェントが実装へ進む前の確認にも使いますが、固定された TODO リストではなく、実装を進めながら更新する運用ログとして扱います。

---

## 1. 使い方

- `未解決`: まだ判断待ちの項目
- `運用確定`: 当面は運用で吸収すると決めた項目
- `将来送り`: 今は対象外で、Phase 2 以降で別途設計する項目
- `解消済み`: 設計書へ反映し、この一覧では履歴としてだけ残す項目

判断待ちの項目は、後から変えられて推奨案のあるものなら AI が推奨案で決め、設計書へ反映して `解消済み` にし、その項目に「AI 決定（日付）。覆すなら <何を変えるか>」と書きます。人に回すのは `.agents/knowledge/agent-authority.md`「人が決めること」に当たる項目だけです。

原則として、対象実装に直結する `未解決` が残ったままコード実装へ進みません。`運用確定` と `将来送り` は、現在の MVP 実装を止めない前提で管理します。`解消済み` は、設計書へ反映した後に履歴として残すか、不要なら削除します。

実装中の更新ルール:

1. 実装前に、対象タスクへ直接効く項目だけ確認する
2. 実装中に新しい判断待ちが出たら、この文書へ追加する
3. 判断が固まったら、元の設計書へ反映する
4. 反映後に、この文書の状態を `解消済み` に変えるか、一覧から削除する

---

## 2. 未解決

現在、未解決の項目は無い。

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

### 7.5 契約の期間中の更新・途中終了・期間

状態: `解消済み`（2026-12-16 メンテナ決定）

- 旧契約の終了日を前倒しして閉じ、新条件の契約を追加する。終了日は必須。途中終了は前倒しで行う。同じ組み合わせで期間が重なる契約は禁止
- 稼働報告の確定はその月を固定する。確定の前に稼働記録が参照する契約の期間内にあることを確かめ（外れていれば確定を拒否し、差し戻して付け替える）、確定した後は確定済みの月に掛かる契約の期間と条件を変えない。前倒しの下限（確定済みの最後の月の末日）はこの帰結（2026-12-17 メンテナ決定）
- 採らなかった案: 確定済みの報告に契約条件を写して持つ、確定を取り消してから契約を変える、提出済み（`submitted`）の月も契約の変更を禁止する、稼働記録がある月の変更を全て禁止する

反映先:

- [workflows/project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md) の 4.3

### 7.6 「稼働中」と「次回更新日」の定義

状態: `解消済み`（2026-12-16 メンテナ決定）

- 稼働中は、今日を含む期間の `agent_engineer` か `client_engineer_direct` の契約があること。次回更新日は終了日の翌日

反映先:

- [workflows/project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md) の 4.3

### 7.7 最初のオーナーと、M1 でのエンジニアの作成経路

状態: `解消済み`（2026-12-16 メンテナ決定）

- 最初のオーナーは Artisan コマンドで作る（ExecPlan 007）。M1 のエンジニアは開発用の Seeder だけで作り、本番での作成は M3 の招待から

反映先:

- [access-control-and-roles.md](./access-control-and-roles.md) の 6.5

### 7.8 運用目標

状態: `解消済み`（2026-12-17 メンテナ決定）

- Tulpa が既定値を持ち、導入者が `.env` と運用手順で変える。既定値は、復元目標は1営業日以内（日次バックアップから手で戻す）、バックアップは日次7世代、ログは14日、障害通知はオーナー宛てのメール
- 監視 SaaS は前提にしない。障害通知はメール送信の仕組み（M3）に載せる

反映先:

- [hosting-and-operations-constraints.md](./hosting-and-operations-constraints.md) の 4.2
- [requirements.md](../requirements.md) の 6.5.2
- [mvp-implementation-roadmap.md](./mvp-implementation-roadmap.md) の 4.3 M3

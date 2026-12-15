# クライアント・クライアント担当者・案件・契約の MVP モデルを作る

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `app/Models/`（`Client`・`ClientContact`・`Project`・`Contract`）・`app/Enums/`（`ContractPartyType`・案件の状態など）・`app/Services/ContractService.php`・`app/Policies/`（4モデルの Policy）・`database/migrations/`・`database/factories/`・`database/seeders/`（開発用データ）・ログイン時のクライアント担当者の有効性の確認（ExecPlan 007 の認証処理への追加）・4モデルのテスト・`docs/architecture/data-model.md`・`docs/architecture/workflows/project-contract-lifecycle.md`・`docs/architecture/access-control-and-roles.md`（決めた属性と規則の追記）・ExecPlan 007 の `UserFactory` と開発用 Seeder（クライアント担当者の紐付け）
Excluded: 画面（ExecPlan 011）、招待（M3）、稼働記録・月次報告（M2）、`OrderDocument`（契約添付。`運用確定` で MVP 必須ではない）、CRM 属性（クライアントの営業状態・次のアクション日。Phase 2）、請求・支払（Phase 2）
レビュー強度: 厳格 — 契約金額（単価・精算幅・支払いサイト）と、クライアント担当者の閲覧境界を扱うため
Milestone: M1
Depends On: 009
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、Tulpa の中心の軸 `Client -> Project -> Contract` がデータベースに入る。クライアント企業と担当者を分けて持ち、案件はクライアントに、契約は案件とエンジニアに紐付く。契約は契約当事者の組み合わせ（`contract_party_type`）ごとに条件を分けて持ち、更新しても過去の条件が残る。

クライアント担当者は自社の情報だけを見られ、契約の単価などは見られない。無効化されたクライアント担当者はログインできない。後続の M2 の稼働記録は、ここで作る `Contract` を起点にする。

確認方法: テストで、クライアントから案件・契約・担当者を辿れること、同じ案件・同じエンジニアで `agent_client` と `agent_engineer` の条件を別々に保存できること、同じ組み合わせ・同じ開始日の重複が拒否されること、クライアント担当者が契約を閲覧できないことを確かめる。マイグレーションは MySQL 8.0 と MariaDB 10.6 の両方で CI が通す。

## Source Documents

- `docs/requirements.md`「3.4 クライアント企業の担当者管理」（組織と担当者を分離、1社に複数の担当者、交代時は旧担当者のアカウントを無効化して確認履歴を保持、担当者は自社案件の情報だけ）、「4.2 契約管理」（契約期間・単価・精算幅・支払いサイト、契約履歴を時系列で保持、契約終了で入力を締め切る）、「4.8.4」（契約条件の履歴、過去月を自動再計算しない）、「7.2」（主要属性）
- `docs/architecture/workflows/project-contract-lifecycle.md`: `Client -> Project -> Contract`、MVP の案件の状態は稼働前・稼働中・終了、1契約 = 1エンジニア + 1案件 + 1当事者組み合わせ、MVP の稼働開始には `agent_engineer` か `client_engineer_direct` があればよい、契約は上書きより履歴、契約更新は月初から有効（月途中の変更は MVP 対象外）、終了は削除ではない
- `docs/notes/contract-work-record-design.md`「2」: `contract_party_type` の3値と意味、`project_id + engineer_id + contract_party_type + start_date` の一意制約、`ContractService` が契約登録・更新の検証を持つ
- `docs/architecture/data-model.md`「3.2」「4」「6」: MVP では `Client` を CRM の母体として肥大化させない。`next_action_at` や営業状態は Phase 2
- `docs/architecture/access-control-and-roles.md`「3.4」「4」「5」: クライアント担当者は自社の基本情報と自分のアカウントだけ。契約は原則不可。契約単価・精算幅・支払いサイトは強いアクセス制御の対象
- `docs/architecture/open-questions.md`「3.2 契約添付」（`運用確定`: `OrderDocument` は MVP 必須ではない）、「4.1 契約と案件」（`将来送り`: 月途中の契約条件変更、`agent_client` の請求 UI、`client_engineer_direct` の専用 UI）
- ExecPlan 007（ロール・認証・拒否の応答の仮決め）、ExecPlan 009（`Engineer`）

## Scope Boundary

やること:

- `Client`: 名前、所在地、内部メモ（クライアント担当者には見せない）
- `ClientContact`: クライアント、ユーザー（任意。招待前はユーザーが無い）、氏名、メールアドレス、有効・無効
- `Project`: クライアント、案件名、概要、必要スキル、単価レンジ、勤務地、稼働率、状態（稼働前・稼働中・終了）
- `Contract`: 案件、エンジニア、契約当事者の組み合わせ、開始日、終了日、単価、精算幅（下限・上限）、支払いサイト
- `ContractService`: 契約の登録と「更新（新しい条件レコードの追加）」の検証
- ログイン時、クライアント担当者のユーザーは有効な `ClientContact` が無ければ拒否する
- 4モデルの Policy、Factory、開発用データの Seeder、テスト

やらないこと（理由）:

- クライアントの営業状態・次のアクション日（Phase 2 の CRM）
- 案件の募集・公開・商流・AI 活用能力の項目（Phase 3 のマッチング寄り）
- `OrderDocument`（`運用確定` で MVP 必須ではない）
- 月途中の契約条件変更（`将来送り`）
- 契約の削除。終了日で過去化する
- 請求・支払の計算（Phase 2）

## Open Questions Check

- `運用確定` 3.2 契約添付: `OrderDocument` は作らない
- `将来送り` 4.1 契約と案件: 月途中の条件変更は扱わず、契約の更新は月初から有効とする。`agent_client` と `client_engineer_direct` は値として保存できるが、専用の分岐は作らない
- `未解決` 2.3「権限外アクセスの応答」の仮決め（他人のデータは 404）に従う

## Terminology Check

`contract_party_type` の値は `agent_client`・`agent_engineer`・`client_engineer_direct`（`docs/notes/contract-work-record-design.md`）。画面の表記は「クライアント」「クライアント担当者」「案件」「契約」「単価」「精算幅」「支払いサイト」。「承認」は使わない（クライアントが行うのは「確認」）。

## Design Priority

`AGENTS.md -> docs/requirements.md -> docs/architecture/data-model.md -> docs/architecture/workflows/project-contract-lifecycle.md -> docs/notes/contract-work-record-design.md -> 暫定テーブル定義 -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が仮決めしてよいこと: 列の型と長さ、索引、金額と時間の型（下の Decision Log の範囲）、案件の状態の Enum の値の名前、`ContractService` のメソッドの分け方、開発用データの件数、ログイン拒否の文言（他のロールや存在を漏らさない範囲）。

止めて人に渡す条件:

- 着手時に `open-questions.md` 2.5（`Project` の `ai_skills` を作らない案）について、メンテナの確認が無いとき

- 契約の一意制約や履歴の持ち方を `contract-work-record-design.md` と違う形にしたくなったとき
- クライアント担当者に見せる情報を `access-control-and-roles.md` より広げる必要が出たとき
- `将来送り` の項目（月途中の条件変更など）が M1 の受け入れ条件に必要だと分かったとき
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる。マイグレーションは CI の MySQL 8.0 と MariaDB 10.6 の両方のジョブで通ることを確かめる。

レビューの観点（厳格。レビュー役は Fable）:

- 金額を浮動小数点で持っていないか
- 一意制約と外部キーがデータベースで守られているか。削除で履歴が消えないか
- クライアント担当者が、契約・内部メモ・他社の情報に Policy で到達できないか。無効化された担当者がログインできないか
- 契約の更新が既存レコードの書き換えではなく、新しい条件レコードの追加になっているか
- Phase 2・3 の属性が入っていないか

## Progress

- [ ] U1: `Client` と `ClientContact` のマイグレーション・モデル・Factory を作り、関連をテストする
- [ ] U2: 開発用・テスト用のクライアント担当者を `ClientContact` に紐付けたうえで、ログイン時に有効な `ClientContact` を確かめる処理を足し、テストする
- [ ] U3: `Project` と状態の Enum のマイグレーション・モデル・Factory を作り、関連をテストする
- [ ] U4: `Contract`・`ContractPartyType`・`ContractService` を作り、一意制約・日付の検証・更新の規則をテストする
- [ ] U5: 4モデルの Policy を作り、ロール×操作の組み合わせをテストする
- [ ] U6: 開発用データの Seeder を足し、`data-model.md`・`project-contract-lifecycle.md`・`access-control-and-roles.md` に決めた属性と規則を追記する

## Surprises & Discoveries

（まだ無し）

## Decision Log

- Decision: 単価は円単位の整数で持つ。精算幅（下限・上限の時間）は分単位の整数か小数点以下を固定した十進数で持ち、浮動小数点は使わない。支払いサイトは日数の整数で持つ。
  Rationale: 金額と時間の丸め誤差を避けるため。精算幅の単位は M2 の稼働時間の持ち方（暫定テーブル定義では分単位）と揃える。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: 契約の「更新」は、同じ案件・エンジニア・当事者組み合わせで新しい開始日の `Contract` を追加することとし、`ContractService` は更新の開始日が月初であること、直前の契約の終了日と重ならないことを検証する。契約条件の直接の書き換えは、開始日がまだ来ていない契約に限って許す。
  Rationale: `project-contract-lifecycle.md`「4.2」「6.4」（上書きより履歴、更新は月初から有効）に合わせる。開始前の契約は稼働記録や報告の根拠になっていないため、入力の誤りを直せるようにする。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: クライアント担当者の無効化は `ClientContact` の有効・無効の列で表し、`users` には無効化の列を足さない。クライアント担当者のロールのユーザーは、有効な `ClientContact` に紐付いていなければログインできない。
  Rationale: 要件の `ClientContact` の属性が `is_active`。無効化の要件はクライアント担当者の交代に限られており、全ロール共通の無効化は要件に無い（先回りしない）。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）

## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

Tulpa の中心は `Client`（クライアント企業）と `Project`（案件）で、稼働・契約・請求はこの軸にぶら下がる（`docs/architecture/data-model.md`「2」）。`Contract` は契約書のファイルではなく、「特定のエンジニアが特定の案件で稼働するための契約条件レコード」。

契約当事者の組み合わせ `contract_party_type`（`docs/notes/contract-work-record-design.md`）:

| 値 | 意味 | 主な用途 |
|---|---|---|
| `agent_client` | エージェント-クライアント間 | 請求（Phase 2） |
| `agent_engineer` | エージェント-エンジニア間 | 支払（Phase 2）、稼働記録の基準（M2） |
| `client_engineer_direct` | クライアント-エンジニアの直接契約 | 直請け案件。稼働記録の基準（M2） |

同じ案件・同じエンジニアに、組み合わせの違う契約を併存させる（例: `agent_client` と `agent_engineer`）。一意制約は `project_id + engineer_id + contract_party_type + start_date`。

契約のライフサイクル（`project-contract-lifecycle.md`「6」）: 開始前は稼働記録を受け付けない、契約中は受け付ける、終了後は新規の稼働記録を追加できない（M2 の検証）。更新時は過去のレコードを書き換えず、新しい条件レコードを追加する。MVP では月途中の条件変更は扱わず、更新は月初から有効。

クライアント担当者（`docs/requirements.md`「3.4」）: クライアント企業と担当者を分けて管理する。1社に複数の担当者。交代時は旧担当者のアカウントを無効化し、確認履歴は残す。招待はエージェントがメールで行う（M3）。M1 では招待前の担当者（ユーザー無し）と、開発用の担当者（ユーザーあり）が存在しうる。

閲覧の境界（`access-control-and-roles.md`「4」）:

| データ | owner | agent | engineer | client_contact |
|---|---|---|---|---|
| Client | 全件 | 全件 | 不可 | 自社の基本情報のみ（内部メモは不可） |
| ClientContact | 全件 | 全件 | 不可 | 自分自身のアカウント情報のみ |
| Project | 全件 | 全件 | 自分に関連する案件のみ | 自社関連のみ |
| Contract | 全件 | 全件 | 自分が当事者の契約のみ（`agent_engineer`・`client_engineer_direct`。`agent_client` は見せない） | 原則不可 |

ExecPlan 007 で `UserRole`・ログイン処理・拒否の応答の仮決め（他人のデータは 404）、ExecPlan 009 で `Engineer` が入っている。テストは Pest、検証の入口は `bash scripts/verify.sh`、CI は MySQL 8.0 と MariaDB 10.6 の両方。

## Plan of Work

U1: `clients` と `client_contacts` を作る。`client_contacts.user_id` は任意かつ一意。`Client` に `contacts()`・`projects()`、`ClientContact` に `client()`・`user()`、`User` に `clientContact()` を足す。

U2: 先に、ExecPlan 007 の `UserFactory` のクライアント担当者の状態が有効な `ClientContact` も作るように直し、開発用 Seeder のクライアント担当者を `ClientContact` に紐付ける（この単位で既存の 007・008 のテストが落ちないように）。そのうえで、ExecPlan 007 のログイン処理に、クライアント担当者のロールなら有効な `ClientContact` があることの確認を足す。無効なら、認証情報の誤りと同じ扱いで拒否する（無効化の事実を外に出さない）。ログイン中に無効化された場合も、次のリクエストで締め出す。

U3: `projects` と案件の状態の Enum（稼働前・稼働中・終了）を作る。単価レンジは下限と上限の整数、稼働率は百分率の整数。`Project` に `client()`・`contracts()` を足す。

U4: `contracts` と `App\Enums\ContractPartyType` を作り、一意制約を張る。`app/Services/ContractService.php` に、契約の登録（日付の前後、精算幅の下限 ≤ 上限、終了した案件には登録できない）と、更新（Decision Log の規則）を書く。Eloquent のオブザーバーは使わない。

U5: 4つの Policy を Context の表のとおりに作る。エンジニアの「自分の契約」は、`engineer_id` が自分で、かつ当事者の組み合わせが `agent_engineer` か `client_engineer_direct` のものと定義する（`agent_client` はクライアント向けの請求条件で、エンジニアの責務に不要なため、`access-control-and-roles.md`「5」に従い見せない）。一覧の取得にも同じ条件を使えるよう、クエリのスコープとして1か所に置く。「自分に関連する案件」は、その契約がある案件と定義する。ロール×操作×（自分・自社のデータ／他人・他社のデータ）をデータ駆動のテストで網羅する。

U6: 開発用データの Seeder で、クライアント2社・担当者・案件・契約（`agent_client` と `agent_engineer` の併存、更新済みの契約を含む）を作る。`data-model.md` と `project-contract-lifecycle.md` に M1 で決めた属性・型・更新の規則を、`access-control-and-roles.md` の表に「エンジニアは `agent_client` の契約を見られない」ことを追記する。

## Concrete Steps

    ./vendor/bin/sail artisan migrate:fresh --seed
    ./vendor/bin/sail pest --filter='Client|Project|Contract'
    bash scripts/verify.sh

## Validation and Acceptance

- [U1] クライアントから担当者と案件を、担当者からクライアントとユーザーを辿れる。同じユーザーを2つの担当者に紐付けると一意制約で失敗する（機能テスト）
- [U2] 無効な `ClientContact` に紐付くユーザーと、`ClientContact` の無いクライアント担当者のユーザーは、正しいパスワードでもログインできず、表示は誤ったパスワードの場合と同じになる。ログイン中に無効化されると、次の画面遷移でログイン画面へ戻される（機能テスト）。ExecPlan 007・008 の既存のテストが通り続ける
- [U3] 案件の状態が Enum として読め、案件からクライアントと契約を辿れる（機能テスト）
- [U4] 同じ案件・同じエンジニアで `agent_client` と `agent_engineer` の契約を両方保存できる。同じ組み合わせ・同じ開始日の2件目は一意制約で失敗する（機能テスト）
- [U4] `ContractService` で、終了日が開始日より前、精算幅の下限が上限より大きい、更新の開始日が月初でない、直前の契約と期間が重なる、のそれぞれが検証エラーになる。開始済みの契約の条件の書き換えが拒否され、開始前の契約は書き換えられる（機能テスト）
- [U5] Policy のテストで、クライアント担当者は自社の基本情報を閲覧できるが内部メモと契約は閲覧できず、他社のクライアント・案件は閲覧できない。エンジニアは自分の `agent_engineer`・`client_engineer_direct` の契約と、その契約がある案件だけを閲覧でき、自分の `agent_client` の契約は閲覧できない。オーナーとエージェントは全件を閲覧・作成できる
- [U6] `./vendor/bin/sail artisan migrate:fresh --seed` の後、開発用クライアント担当者でログインできる。CI の MySQL 8.0 と MariaDB 10.6 のジョブが通る。設計書2つに M1 の属性と更新の規則が追記されている

## Idempotence and Recovery

マイグレーションと Seeder は開発用 DB で何度でもやり直せる。まだ本番データが無いため、M1 の間はこの ExecPlan のマイグレーションを直接直してよい（直したら `Decision Log` に書く）。

中断後の再開: ブランチ `plan/010-client-project-contract-models` とそのワークツリーで、`Progress` の未完了の最初の単位から再開する。ExecPlan 008 が並行してルートとロールの対応表や Seeder を変えている場合があるため、`main` を取り込んでから再開する。

## Artifacts and Notes

（実装中に重要な出力を書く）

## Interfaces and Dependencies

追加の依存パッケージは無い。

    app/Enums/ContractPartyType.php   — AgentClient / AgentEngineer / ClientEngineerDirect
    app/Enums/ProjectStatus.php       — 稼働前・稼働中・終了の3値（値の名前は実装で決める）
    app/Models/Client.php             — contacts(), projects()
    app/Models/ClientContact.php      — client(), user()
    app/Models/Project.php            — client(), contracts()
    app/Models/Contract.php           — project(), engineer()
    app/Services/ContractService.php
        public function create(array $attributes): Contract
        public function renew(Contract $current, array $attributes): Contract   // 新しい条件レコードを追加する
        public function correctBeforeStart(Contract $contract, array $attributes): Contract
    app/Policies/ClientPolicy.php, ClientContactPolicy.php, ProjectPolicy.php, ContractPolicy.php

M2 の稼働記録は `contracts.id` を参照し、`agent_engineer` か `client_engineer_direct` の契約を基準にする。

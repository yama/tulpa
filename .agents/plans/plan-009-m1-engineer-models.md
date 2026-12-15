# エンジニア・見込みエンジニア・スキルシートの MVP モデルを作る

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `app/Models/`（`Engineer`・`EngineerLead`・`SkillSheet`）・`app/Enums/`（見込みエンジニアの状態など）・`app/Policies/`（3モデルの Policy）・`database/migrations/`・`database/factories/`・`database/seeders/`（開発用データ）・3モデルのテスト・`docs/architecture/data-model.md`（決めた属性と理由の追記）・`docs/architecture/access-control-and-roles.md`（`Engineer`・`SkillSheet` の行の追加）
Excluded: 画面（ExecPlan 011）、登録フォーム・初回連絡・面談・リマインダーの属性と `InterviewNote`（M3 の登録フォームの ExecPlan）、振込先口座（Open Questions Check を参照）、`Client`・`Project`・`Contract`（ExecPlan 010）、外部サービス連携・公開プロフィール（Phase 3）
レビュー強度: 厳格 — 個人情報（氏名・メールアドレス・経歴）を扱い、Policy で閲覧境界を作るため
Milestone: M1
Depends On: 007
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、Tulpa のデータベースに、正式登録前の見込みエンジニア（`EngineerLead`）、正式登録済みのエンジニア（`Engineer`）、エンジニアのスキルシート（`SkillSheet`）が MVP の範囲で入る。モデル間の関連、ロールごとの閲覧・更新の可否（Policy）、テスト用の Factory、開発用のデータが揃う。

後続の ExecPlan 010 の `Contract` がエンジニアを参照でき、ExecPlan 011 がエンジニアと見込みエンジニアの一覧・詳細画面を作れる。M3 は、この土台に登録フォーム・面談・スキルシート編集を足す。

確認方法: テストで、エンジニアからユーザー・スキルシート・元の見込み登録を辿れること、エンジニアは自分のスキルシートだけを閲覧・更新でき、他のエンジニアのものは閲覧できないことを確かめる。マイグレーションは MySQL 8.0 と MariaDB 10.6 の両方で CI が通す。

## Source Documents

- `docs/requirements.md`「4.4 エンジニア登録・初回接点管理」（見込みエンジニアの位置づけ、正式登録への移行）、「4.5.3 スキルシート管理」（技術スキル・経験年数・得意領域、AI ツール活用経験を独立した項目に）、「7.2 主要エンティティ」（`EngineerLead`・`Engineer`・`SkillSheet` の主要属性）
- `docs/architecture/data-model.md`「3.1 ユーザー系」（`User` は認証主体、詳細は個別モデル。正式登録時に引き継ぐのは氏名・メールアドレス・スキル要約・プロフィール本文・添付への参照で、初回連絡履歴・面談結果・内部メモは `EngineerLead` 側に残す）、「3.4」（`SkillSheet` を独立させる理由）、「4.3」（見込みデータと確定データを混ぜない）、「7.1」（閉じた選択肢は Enum）、「7.2」（添付は本体から分離）
- `docs/architecture/access-control-and-roles.md`「4」の表: `EngineerLead` はオーナー・エージェントが全件可、エンジニア本人は自分が登録者本人である場合の入力内容のみ。エンジニアは自分の情報だけ。クライアント担当者は不可
- `docs/architecture/artifacts/table-definition-draft.md`: 暫定の列（補助資料。確定仕様として読まない）
- `docs/requirements.md`「6.1」: JSON 列の中身を SQL で検索・集計しない（MariaDB 互換）
- ExecPlan 007: `UserRole`、ロール別の Factory の状態、拒否の応答の仮決め（他人のデータは 404）
- `docs/architecture/open-questions.md`: 下の Open Questions Check

## Scope Boundary

やること:

- `EngineerLead`: 氏名、メールアドレス、プロフィール本文（自由記述）、スキル要約、状態（Enum）、担当エージェント（`users` への参照、任意）
- `Engineer`: ユーザー（`users` への参照、一意）、元の見込み登録（`engineer_leads` への参照、任意）
- `SkillSheet`: エンジニア（一意。1エンジニア1シート）、技術スキル、AI ツール活用経験、経験の要約（得意領域・経験年数を含む）
- 3モデルの関連、Policy、Factory、開発用データの Seeder、テスト

やらないこと（理由）:

- 登録フォームの入力項目（居住地・経験年数・希望する働き方など）、添付ファイル、初回連絡・面談・リマインダーの属性、`InterviewNote`: M3 の「エンジニア登録フォームと初回連絡・面談調整」で、フローと一緒に入れる（先回りしない）
- 見込みエンジニアから正式登録への移行処理: 招待（M3）と一緒に作る。M1 では参照の列だけを持つ
- エンジニアの稼働中・未稼働の状態の列: 契約から導けるため持たない（ExecPlan 011 で契約から表示する）
- 時給・インボイス登録番号・振込先口座: 支払通知（Phase 2）に関わり、MVP の範囲が未確定（Open Questions Check）
- スキルシートの版の管理（暫定テーブル定義の `version`・`is_current`）: 要件に版管理が無いため

## Open Questions Check

`docs/architecture/open-questions.md` の次の項目（計画作成時の 2026-12-16 に追記済み）が関わる。M1 の実装は止めない。

- 2.5 要件定義書 7.2 の属性と M1 のモデルの差: `未解決`。着手前にメンテナの確認を得る（`Engineer` の `skills`・`ai_skills`・`hourly_rate`・`invoice_no`・`status` を作らない案）
- 2.4 振込先口座の登録を MVP に入れるか: `未解決`。`ui-and-screen-design.md`「3.1」は MVP のプロフィールと設定を「スキルシートと口座設定を中心」とするが、要件定義書は振込先の管理を「4.3 支払通知・請求」（Phase 2）に置き、M3 の分割案にも口座設定が無い。M1 では口座の属性を作らない。M3 の計画前にメンテナが決める

## Terminology Check

モデル名とテーブル名は `docs/requirements.md`「7.2」と `data-model.md` のとおり（`engineer_leads`・`engineers`・`skill_sheets`）。画面の表記は「見込みエンジニア」「エンジニア」「スキルシート」。

## Design Priority

`AGENTS.md -> docs/requirements.md -> docs/architecture/data-model.md -> docs/architecture/access-control-and-roles.md -> 暫定テーブル定義 -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が仮決めしてよいこと: 列の型と長さ、索引、スキルと AI ツール活用経験の持ち方（JSON か正規化か。下の Decision Log の制約内）、`EngineerLead` の状態の値（要件「4.4.4」の面談結果から導く）、Policy のメソッドの分け方、開発用データの件数。

止めて人に渡す条件:

- 着手時に `open-questions.md` 2.5 が `未解決` のまま、メンテナの確認が無いとき（確認を依頼して待つ）

- `data-model.md` の責務の分け方（見込みと確定の分離、スキルシートの独立）を変えたくなったとき
- Scope Boundary の「やらないこと」の属性が、M1 の受け入れ条件を満たすために必要だと分かったとき
- 個人情報の閲覧範囲を `access-control-and-roles.md` と違う形にしたくなったとき
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる。マイグレーションは CI の MySQL 8.0 と MariaDB 10.6 の両方のジョブで通ることを確かめる。

レビューの観点（厳格。レビュー役は Fable）:

- 将来フェーズ専用の属性や、この ExecPlan の「やらないこと」の属性が入っていないか
- Policy が「見えてよいか」と「編集してよいか」を分けて判定し、エンジニアが他人のデータを見られないか。クライアント担当者が何も見られないか
- 一意制約（1ユーザー1エンジニア、1エンジニア1スキルシート）と外部キーがデータベースで守られているか
- JSON 列の中身を SQL で検索・集計していないか
- 削除の扱い（外部キーの `on delete`）が履歴を消さない方向になっているか

## Progress

- [ ] U1: `EngineerLead` のマイグレーション・モデル・状態の Enum・Factory を作り、テストを書く
- [ ] U2: `Engineer` のマイグレーション・モデル・Factory を作り、`User`・`EngineerLead` との関連をテストする
- [ ] U3: `SkillSheet` のマイグレーション・モデル・Factory を作り、`Engineer` との関連をテストする
- [ ] U4: 3モデルの Policy を作り、ロール×操作の組み合わせをテストする
- [ ] U5: 開発用データの Seeder を足し、`data-model.md` と `access-control-and-roles.md` を更新する

## Surprises & Discoveries

（まだ無し）

## Decision Log

- Decision: 氏名とメールアドレスは `users` に持ち、`engineers` には重ねて持たない。`engineer_leads` は正式登録前でユーザーが無いため、自前で氏名とメールアドレスを持つ。
  Rationale: SSOT。ログインに使うメールアドレスと連絡先が分かれると食い違う。見込みエンジニアは `data-model.md` のとおり確定データと混ぜない。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: 技術スキルと AI ツール活用経験は、M1 では JSON 列か文章の列で持ってよい。中身を SQL で検索・集計する設計にはしない。スキルで検索する機能（Phase 3 のマッチング）が来たら正規化を検討する。
  Rationale: M1 では表示と編集（M3）だけが要る。MariaDB では JSON がテキスト扱いで、中身の検索は互換が崩れやすい。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: 外部キーの削除は `restrict`（参照されている行を消せない）を基本にし、モデルの削除操作は M1 では提供しない。
  Rationale: `data-model.md`「5」の履歴保持の原則と、`project-contract-lifecycle.md`「8.2」（終了は削除ではない）に合わせる。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）

## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

Tulpa はフリーランスエージェント会社の業務システム。エンジニアとの最初の接点は、公開の登録フォームからの「見込みエンジニア」（`EngineerLead`）として始まり、初回連絡と面談の後、継続してフォローする人が正式な「エンジニア」（`Engineer`）になる（`docs/requirements.md`「4.4」）。登録フォームと面談の管理は M3 で作る。M1 では、その土台になるモデルだけを作る。

`User` は認証の主体で、ロール（`owner`・`agent`・`engineer`・`client_contact`。`App\Enums\UserRole`）を持つ（ExecPlan 007）。エンジニアとしてログインするユーザーは、`Engineer` を1つ持つ。

`SkillSheet` はエンジニアのスキル・経験のプロフィールで、エンジニア本人が編集する（編集画面は M3）。AI ツール活用経験は独立した項目にする（要件「4.5.3」）。`Engineer` にすべてを埋め込まず独立させるのは、将来の PDF 出力や AI の入力元にしても責務を崩さないため（`data-model.md`「3.4」）。

閲覧の境界（`EngineerLead` の行は `access-control-and-roles.md`「4」。`Engineer`・`SkillSheet` の行は同書の「エンジニアは自分の情報だけ」から導いた計画時の案で、U5 で同書の表に足す）:

| データ | owner | agent | engineer | client_contact |
|---|---|---|---|---|
| EngineerLead | 全件 | 全件 | 自分が登録者本人の入力内容のみ（M1 ではログインできる見込みエンジニアがいないため、実質なし） | 不可 |
| Engineer | 全件 | 全件 | 自分のみ | 不可 |
| SkillSheet | 全件 | 全件 | 自分のもののみ閲覧・更新 | 不可 |

拒否の応答は ExecPlan 007 の仮決め（他人のデータは 404）に従う。

テストは Pest（`./vendor/bin/sail pest`）、検証の入口は `bash scripts/verify.sh`、CI は MySQL 8.0 と MariaDB 10.6 の両方でテストを回す（ExecPlan 006）。

## Plan of Work

U1: `engineer_leads` を作る。状態は `App\Enums\EngineerLeadStatus` にし、値は要件「4.4.3」「4.4.4」（新規登録、初回連絡済み、面談調整中、継続フォロー、案件紹介可、見送り、保留）から決めて、`Decision Log` に書く。担当エージェントは `users` への任意の参照。

U2: `engineers` を作る。`user_id` は一意、`engineer_lead_id` は任意。`User` に `engineer()`、`Engineer` に `user()`・`lead()`、`EngineerLead` に `engineer()` の関連を足す。エンジニアのロールでないユーザーに `Engineer` を作れないことを、作成を担うサービスかモデルの検証で守るかを決めて記録する。

U3: `skill_sheets` を作る。`engineer_id` は一意。技術スキル・AI ツール活用経験・経験の要約の列を持つ。

U4: `app/Policies/` に3つの Policy を作り、`view`・`viewAny`・`create`・`update` を Context の表のとおりに判定する。ロール×操作×（自分のデータ・他人のデータ）の組み合わせをデータ駆動のテストで網羅する。

U5: 開発用データの Seeder（`local`・`testing` だけで動く。ExecPlan 007 と同じ守り）で、見込みエンジニア・エンジニア・スキルシートを数件ずつ作り、ExecPlan 007 の開発用エンジニアにも `Engineer` とスキルシートを付ける。`data-model.md` に、M1 で入れた属性と入れなかった属性とその理由を追記する。`access-control-and-roles.md`「4」の表に `Engineer`・`SkillSheet` の行を足す。

## Concrete Steps

    ./vendor/bin/sail artisan migrate:fresh --seed
    ./vendor/bin/sail pest --filter=Engineer
    bash scripts/verify.sh

## Validation and Acceptance

- [U1] `EngineerLead` を Factory で作り、状態が Enum として読める。状態に Enum 以外の値を入れると失敗する（機能テスト）
- [U2] `Engineer` からユーザーと元の見込み登録を、ユーザーからエンジニアを辿れる。同じユーザーに2つ目の `Engineer` を作るとデータベースの一意制約で失敗する（機能テスト）
- [U3] `SkillSheet` から `Engineer` を辿れる。同じエンジニアに2つ目のシートを作ると一意制約で失敗する。参照されているエンジニアを削除しようとすると外部キーで失敗する（機能テスト）
- [U4] Policy のテストで、エンジニアは自分のエンジニア情報とスキルシートを閲覧でき、自分のスキルシートを更新でき、他のエンジニアのものは閲覧も更新もできない。クライアント担当者は3モデルとも閲覧できない。オーナーとエージェントは全件を閲覧できる
- [U5] `./vendor/bin/sail artisan migrate:fresh --seed` の後、開発用エンジニアにスキルシートがある。CI の MySQL 8.0 と MariaDB 10.6 のジョブが通る
- [U5] `data-model.md` に M1 の属性と見送った属性の理由（振込先口座は `open-questions.md` 2.4、7.2 との差は 2.5 を参照）があり、`access-control-and-roles.md` の表に `Engineer`・`SkillSheet` の行がある

## Idempotence and Recovery

マイグレーションと Seeder は開発用 DB で何度でもやり直せる（`migrate:fresh --seed`）。まだ本番データが無いため、M1 の間はこの ExecPlan のマイグレーションを直接直してよい（直したら `Decision Log` に書く）。

中断後の再開: ブランチ `plan/009-engineer-models` とそのワークツリーで、`Progress` の未完了の最初の単位から再開する。ExecPlan 008 と並行して進めることがあるため、Seeder の変更が衝突したら両方を残して解消する。

## Artifacts and Notes

（実装中に重要な出力を書く）

## Interfaces and Dependencies

追加の依存パッケージは無い。

    app/Models/EngineerLead.php   — engineer(): HasOne<Engineer>, assignedAgent(): BelongsTo<User>
    app/Models/Engineer.php       — user(): BelongsTo<User>, lead(): BelongsTo<EngineerLead>, skillSheet(): HasOne<SkillSheet>
    app/Models/SkillSheet.php     — engineer(): BelongsTo<Engineer>
    app/Models/User.php           — engineer(): HasOne<Engineer>（追加）
    app/Enums/EngineerLeadStatus.php
    app/Policies/EngineerLeadPolicy.php, EngineerPolicy.php, SkillSheetPolicy.php

ExecPlan 010 の `Contract` は `engineers.id` を参照する。ExecPlan 011 は、この3つの Policy を画面の認可に使う。

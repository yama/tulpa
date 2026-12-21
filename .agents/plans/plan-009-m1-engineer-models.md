# エンジニア・見込みエンジニア・スキルシートを保存し、見てよい人だけが取り出せるようにする

Status: done
Autonomy Level: B（実行＋報告）
Scope: `app/Models/`・`app/Policies/`・`app/Providers/AppServiceProvider.php`・`database/`・`tests/`
Excluded: `Scope Boundary` の「やらないこと」、`docs/` と `AGENTS.md`（触るのは作成と了承の PR だけで、実行中は触らない）、`.agents/`（この ExecPlan の記録を除く）、`.claude/`、`.github/`、`scripts/`、`resources/`、`routes/`、`config/`、`composer.json`・`package.json` とロックファイル
レビュー強度: 厳格 — DB のスキーマとデータの閲覧権限を足すため
Milestone: M1
Depends On: 007
Approved: 2026-12-21 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

エンジニア・見込みエンジニア・スキルシートを DB に保存し、互いに辿れる。オーナーとエージェントは全員分を、エンジニアは自分の分だけを見てよい、という判定がコードに入る。

画面は変わらない。011 の一覧と詳細の画面、010 の契約が、この土台を使う。開発用のデータを入れると、開発用のエンジニアにプロフィールとスキルシートが付き、見込みエンジニアも入る。

## Source Documents

- `docs/requirements.md`「4.4.2」「4.4.5」（登録フォームと正式登録）、「4.5.3」（スキルシート）、「7.2 主要エンティティ」（属性と、どのフェーズで作るか）
- `docs/architecture/data-model.md`「3.1」「3.4」「4.3」（見込みと正式のデータを混ぜない）「7.1」
- `docs/architecture/access-control-and-roles.md`「3」「4」（データごとの閲覧の範囲。この計画の PR で `Engineer` と `SkillSheet` の行を足した）「6.4」（拒否の応答）「6.5」
- `docs/architecture/hosting-and-operations-constraints.md`（MySQL 8.0 と MariaDB 10.6 の両方で動く）
- `docs/architecture/open-questions.md`（下の `Open Questions Check`）
- `docs/architecture/mvp-implementation-roadmap.md`「4.1」「4.3」（M1 と M3 の境目）

`docs/architecture/artifacts/table-definition-draft.md` は下書きなので根拠にしない。

## Scope Boundary

やることは `Plan of Work` のとおり。やらないこと:

- 画面・ルート（011）。登録・編集・正式登録への移行の処理と、それを誰に許すか（M3）
- `EngineerLead` の `status`・担当者・初回連絡・面談・リマインダーの列と `InterviewNote`（M3 で該当のフローと一緒に入れる）
- `Engineer` の `hourly_rate`・`invoice_no`、銀行口座（Phase 2）
- 「稼働中」の判定（契約から導くので 010 以降）。稼働中の列は持たない
- スキルシートの版の管理、添付ファイル

## Open Questions Check

`open-questions.md` に `未解決` は無い。関わる決定は 7.2（拒否の応答）、7.3（口座は Phase 2）、7.4（将来の属性を先に作らない）、7.7（M1 のエンジニアは Seeder だけで作る）で、そのまま従う。

## Terminology Check

`AGENTS.md`「用語定義」に従う。`EngineerLead` は「見込みエンジニア」、`SkillSheet` は「スキルシート」と書く。

## Design Priority

`AGENTS.md -> docs/requirements.md -> access-control-and-roles.md -> data-model.md -> ほかの設計書 -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が決めてよいこと: 列の型と長さ、索引、Factory と Seeder が作る中身、テストの分け方、Policy の中の書き方。

止めて人に渡す条件:

- 見てよい範囲を、`access-control-and-roles.md`「4」（補足を含む）と違う形にしないと進めないとき
- `Interfaces and Dependencies` の表に無い列を足さないと進めないとき
- Composer のパッケージを足さないと進めないとき
- 既存のテストの見る点を減らすか（`User` の `role` の一括代入のテストが、厳格な設定で「捨てられる」から「例外になる」に変わるのは、減らすことに当たらない。捨てられることは、`production` の条件で見続ける）、守りの検査（`tests/Arch/`・`phpstan.neon`・`StaticAnalysisTest`・`RouteAccess`・`Terminology`）を変えないと通らないとき
- `execplan-run`「ループの上限と止める条件」に当たるとき

## Quality Gates and Review

単位ごとと完了時に `bash scripts/verify.sh` を全スイートで通す（合否の見方は `execplan-run` の手順 3 の 5）。PR の CI は、MySQL 8.0 と MariaDB 10.6 の両方でテストを通す。

レビューで見てほしい点:

- 他人のデータを取り出せる抜け道。`Engineer` の無いエンジニアのロールのユーザー、ロールと `Engineer` が食い違うユーザーで、判定が緩い側に倒れないか
- 403 と 404 の使い分けが「6.4」どおりか
- 厳格な設定の違反が、本番で例外にならず、ログに残るか。ログに属性の値（氏名など）が出ないか
- 一括代入で、持ち主（`user_id`・`engineer_id`）や見込みへの参照を変えられないか
- Factory がどちら向きに作っても、1人のユーザーに `Engineer` が1件だけか
- 先の ExecPlan で使うかもしれない列・メソッドを足していないか

## Progress

- [x] U1: （2026-12-21 02:36 JST）3つのモデル・テーブル・Factory と、Eloquent の厳格な設定を足した。検証: `scripts/verify.sh` 全スイート通過（378ba44、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨1。テストの警告が実際のログに書かれる件は、U2 で `ProductionBoot` の側で直す）。
- [x] U2: （2026-12-21 02:51 JST）開発用のエンジニア・スキルシート・見込みエンジニアを作る Seeder を足した。U1 の推奨（テストの警告の行き先）も直した。検証: `scripts/verify.sh` 全スイート通過（69d422d、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。`docs/setup/development.md` の `db:seed` の説明は Excluded なので、010 の計画の PR で直す。環境の制限の呼び忘れ対策は、開発用の Seeder が増えるときに見直す）。
- [x] U3: （2026-12-21 03:06 JST）3つのモデルを見てよい範囲を Policy にした。検証: `scripts/verify.sh` 全スイート通過（a485aa8、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨1。持ち主の番号の取り違えを見落としうるテストは、次のコミットで直す）。

## Surprises & Discoveries

（なし）

## Decision Log

- Decision: Eloquent の厳格な設定（`Model::shouldBeStrict`）を有効にし、本番では例外の代わりに警告のログを残す。
  Rationale: `AGENTS.md` の「N+1問題を避ける」と Fail Fast を、読み手の注意でなく仕組みで守る。業務のモデルが増えてから入れると、直す所が多くなる。本番で例外にすると、見落としが利用者の画面を止める。黙って通すと `AGENTS.md`「隠蔽の禁止」に反する（Codex の指摘）。
  Alternatives: 本番でも例外にする。本番では設定を切る（違反に気づけない）。011 の画面ができてから入れる（010 のモデルまで違反が溜まる）。
  Date/Author: 2026-12-21 / AI
- Decision: スキルシートはエンジニア1人に1件で、上書きする。
  Rationale: 要件定義書 7.2 の `SkillSheet` は `updated_at` を持ち、版の列が無い。`data-model.md`「5」の履歴を残す対象にも入っていない。
  Alternatives: 版ごとに行を持つ（下書きのテーブル定義の案。使う画面も要件も無い）。
  Date/Author: 2026-12-21 / AI
- Decision: `skills`・`ai_skills`・`experience` は文章の列（text）にする。
  Rationale: 項目に分けて使う機能が MVP に無い。分けるのは、編集画面（M3）か AI マッチング（Phase 3）で形が決まってからでよい。
  Alternatives: JSON か別テーブルにする（形を今決める材料が無く、作り直しになりやすい）。
  Date/Author: 2026-12-21 / AI
- Decision: 見込みエンジニアのメールアドレスに一意の制約を付けない。
  Rationale: 要件定義書 4.4.2 は、同じメールアドレスの重複登録を拒否せず、重複候補として担当者に見せると決めている。
  Date/Author: 2026-12-21 / AI
- Decision: エンジニアの氏名とメールアドレスは `User` だけが持つ。
  Rationale: 両方に持つと食い違う。要件定義書 7.2 の `Engineer` にも無い。
  Date/Author: 2026-12-21 / AI
- Decision: 見込みエンジニアの Policy は、本人（その見込みから正式登録されたエンジニア）も拒否する。
  Rationale: 本人に見せてよいのは「入力内容のみ」で、行全体ではない。M3 で担当者や面談の列が入ると、行の閲覧を許した判定がそのまま漏れになる。本人の画面は M3 で作るので、そのとき入力内容だけを見せる形で足す（`access-control-and-roles.md`「4」の補足と、ロードマップの M3 の 7 に書いた）。
  Alternatives: 今から本人の閲覧を許す（使う画面が無く、後で漏れの元になる）。
  Date/Author: 2026-12-21 / AI

## Outcomes & Retrospective

3単位とも完了した。どの単位も、独立レビューは1回目で合格した。PR 全体の `scripts/verify.sh` は全スイート通過（c7709a6、dirty: false）。

- できたこと: 3つのモデルの保存と関連、開発用のサンプル、見てよい範囲の判定。画面は無い（011）
- 後の ExecPlan へ渡すこと:
  - `docs/setup/development.md` の `db:seed` の説明に、エンジニアのデータと見込みエンジニアを足す（010 の計画の PR）
  - 判定に渡すモデルは、`Engineer` なら `user_id`、`SkillSheet` なら `engineer_id` を取り出しておく。取り出さないと、エンジニアの閲覧が本番以外で例外、本番で 404 になる（011）
  - 編集・削除の拒否は、他人のデータでも 403 になる（Laravel の既定）。編集の画面を作るときに、`access-control-and-roles.md`「6.4」に合わせて 404 にする（M3）
  - 本番の N+1 の警告は、行ごとに1件出る。ログが増えて困ったら、まとめ方を考える

## Context and Orientation

今あるもの:

- `app/Models/User.php`: 認証の主体。`role` は `App\Enums\UserRole`（`owner`・`agent`・`engineer`・`client_contact`）で、一括代入できない。業務のモデルはまだ無い
- `database/factories/UserFactory.php`: `owner()`・`agent()`・`engineer()`・`clientContact()` でロールを付ける
- `database/seeders/DevelopmentUserSeeder.php`: 開発用の4人を作る。何度実行しても4人のまま。`local`・`testing` 以外では例外で止まる
- `app/Http/Middleware/` のロールのミドルウェア: 画面の単位の拒否（403）を受け持つ。データの単位の拒否は、この計画の Policy が初めて受け持つ
- `tests/Arch/`: Eloquent のイベント・オブザーバーの禁止などを検査する。`AGENTS.md` の規約
- `app/Providers/AppServiceProvider.php`: 訳の漏れを本番以外で例外にする設定などがある。Eloquent の厳格な設定（`Model::shouldBeStrict`）はまだ無く、一括代入できない属性は黙って捨てられる

## Plan of Work

**U1**: 業務のモデルが初めて入るので、先に `AppServiceProvider` で Eloquent の厳格な設定を有効にする。まとめて読んだ行の、読み込んでいない関連へのアクセス（N+1）、一括代入できない属性の代入、取り出していない列へのアクセスが例外になる。本番では、Laravel の `handle…ViolationUsing` で、例外の代わりに警告のログ（モデルと、関連か列の名前。値は書かない）を残して続ける。この登録は `Model` の静的な値で、一度入れると残るので、本番以外の起動では3つとも null に戻す。
`engineer_leads`・`engineers`・`skill_sheets` のマイグレーションと、`EngineerLead`・`Engineer`・`SkillSheet` のモデル・Factory を作る。列と関連は `Interfaces and Dependencies`。外部キーは、参照されている行の削除を拒否する。持ち主と参照の列（`user_id`・`engineer_lead_id`・`engineer_id`）は、`User` の `role` と同じく一括代入の対象にしない（許可リストの `Fillable` に書かない。拒否リストの `Guarded` は使わない）。`Engineer` は一括代入できる列が無いので、許可リストが空になる。`User` に `engineer` の関連を足す。
`UserFactory` の `engineer()` で保存したユーザーは `Engineer` を1件持つ。Eloquent のイベントは使わない（Factory の `afterCreating` は Eloquent のイベントではないので使える）。`EngineerFactory` のユーザーに `engineer()` を使うと `Engineer` が二重にできるので、`UserFactory` に、ロールだけがエンジニアで `Engineer` を持たない状態を別に作り、そちらを使う。U3 のテストもこの状態を使う。すでに `Engineer` を持つユーザーを渡して `Engineer` を作るのは誤った使い方で、一意の制約の例外のままにする。

**U2**: 新しい Seeder で、開発用のエンジニアの `Engineer` とスキルシート、その元になった見込みエンジニア、まだ正式登録していない見込みエンジニアを作り、`DatabaseSeeder` から呼ぶ。環境の制限と、何度実行しても増えないことは `DevelopmentUserSeeder` と同じにする。

**U3**: `EngineerPolicy`・`EngineerLeadPolicy`・`SkillSheetPolicy` に `viewAny`（一覧）と `view`（1件）を作る。作成・編集・削除は画面が無いので書かない（書かない操作は、Laravel がすべて拒否する）。403 と 404 は `can()` では見分けられないので、テストはルートで使うときと同じ形（テストの中だけのルートで `Gate::authorize()` を呼ぶ）で、応答の番号を見る。

## Concrete Steps

作業ディレクトリは、この ExecPlan のワークツリー。準備は `docs/setup/development.md`「ワークツリーの初期化」。

    ./vendor/bin/sail artisan make:model Engineer -mf
    ./vendor/bin/sail artisan migrate:fresh --seed   # ワークツリーの開発用 DB だけ。何度でも通る
    ./vendor/bin/sail pest tests/Feature
    bash scripts/verify.sh

## Validation and Acceptance

どれも Feature テストで確かめ、`bash scripts/verify.sh` が通る。

`production` の条件は、環境を `production` にして `AppServiceProvider` の起動をやり直した結果で確かめ、終わったら元に戻す（`tests/Feature/TranslationTest.php` の本番のテストと同じ形。`Model` の設定をテストが直に切り替えない）。

- [U1] 正常系の通し: 見込みエンジニアを保存し、`Engineer` をまだ持たないエンジニアのロールのユーザーに、その見込みを元にした `Engineer` を付け、スキルシートを付ける。DB から読み直すと、ユーザー → `Engineer` → スキルシート、`Engineer` → 元の見込み、見込み → `Engineer` と辿れ、保存した値が日本語を含めて同じ
- [U1] 見込みの無い `Engineer` と、スキルシートの無い `Engineer` を保存でき、関連は null になる
- [U1] 同じユーザーに2件目の `Engineer`、同じ見込みに2件目の `Engineer`、同じ `Engineer` に2件目のスキルシートを保存すると、DB の制約の例外になる
- [U1] 同じメールアドレスの見込みエンジニアを2件保存できる
- [U1] `Engineer` のいるユーザー、`Engineer` の元になった見込み、スキルシートのある `Engineer` を消そうとすると、DB の制約の例外になり、どの行も残る
- [U1] `Engineer` の `user_id`・`engineer_lead_id`、`SkillSheet` の `engineer_id`、`User` の `role` を一括代入しようとすると例外になる
- [U1] 環境が `production` なら、同じ4つの列の一括代入は、例外にならず、値が入らず、警告のログに残る
- [U1] `production` で起動した後に、元の環境で起動をやり直すと、また例外になる
- [U1] 2件の `Engineer` をまとめて読み、読み込んでいない `user` に触ると例外になり、先に読み込んでおけば通る。環境が `production` なら、読み込んでいなくても正しい `user` が返り、警告のログに残る
- [U1] 取り出していない列に触ると例外になる。環境が `production` なら null が返り、警告のログに残る
- [U1] 警告のログに、モデルと、関連か列の名前が出る。代入しようとした値は出ない
- [U1] 3つのテーブルの列が `Interfaces and Dependencies` の表と過不足なく一致する
- [U1] マイグレーションを全部戻して、もう一度実行できる
- [U1] `User::factory()->engineer()->create()` の後、`engineers` は1件で、そのユーザーのもの。`Engineer::factory()->create()` の後も `users`・`engineers` は1件ずつで、ロールはエンジニア。人数を指定して作っても1人に1件ずつ
- [U1] `owner()`・`agent()`・`clientContact()` で作ったユーザーは `Engineer` を持たない
- [U2] `DatabaseSeeder` を2回実行しても件数が変わらず、開発用のエンジニアに `Engineer`・スキルシート・元の見込みがあり、正式登録していない見込みもいる
- [U2] 環境が `local`・`testing` 以外なら、新しい Seeder を直に実行しても例外になり、どのテーブルにも行が増えない
- [U3] `viewAny` は、3つのモデルとも、オーナーとエージェントに許し、エンジニアとクライアント担当者には応答が 403 になる
- [U3] `view` は、オーナーとエージェントに、3つのモデルの全件を許す
- [U3] エンジニアの `view` は、自分の `Engineer` と自分のスキルシートに許し、別のエンジニアのものは応答が 404 になる
- [U3] 見込みエンジニアの `view` は、エンジニアには応答が 404 になる。自分の元になった見込みでも同じ
- [U3] クライアント担当者の `view` は、3つのモデルとも応答が 404 になる
- [U3] `Engineer` の無いエンジニアのロールのユーザーと、`Engineer` は自分のものだがロールがクライアント担当者のユーザーは、どの `view` も応答が 404 になる
- [U3] `create`・`update`・`delete` は、3つのモデルとも4ロールすべてに拒否する

## Idempotence and Recovery

マイグレーションは追加だけで、既存の表を変えない。本番はまだ無い。ワークツリーの開発用 DB は `migrate:fresh --seed` で作り直せる。中断したら、`Progress` と `git status --short` を見て、`execplan-run` の手順 8 で再開する。

## Artifacts and Notes

（なし）

## Interfaces and Dependencies

新しいパッケージは無い。列は次の表のとおり（`id`・`created_at`・`updated_at` は3つとも持つので省く）。

| テーブル | 列 | 必須 | 制約 |
|---|---|---|---|
| `engineer_leads` | `name` | 必須 | |
| | `email` | 必須 | 一意にしない |
| | `profile_text`（自由記述） | 任意 | |
| | `skills`（主要スキル） | 任意 | |
| `engineers` | `user_id` | 必須 | `users` を参照、一意 |
| | `engineer_lead_id` | 任意 | `engineer_leads` を参照、一意 |
| `skill_sheets` | `engineer_id` | 必須 | `engineers` を参照、一意 |
| | `skills` | 必須 | |
| | `ai_skills` | 任意 | |
| | `experience` | 任意 | |

関連:

    User::engineer(): HasOne          Engineer::user(): BelongsTo
    EngineerLead::engineer(): HasOne  Engineer::engineerLead(): BelongsTo
    Engineer::skillSheet(): HasOne    SkillSheet::engineer(): BelongsTo

Policy（`app/Policies/`。3つとも同じ形で、モデルの型だけが違う）:

    public function viewAny(User $user): bool
    public function view(User $user, Engineer $engineer): bool|Response   // 拒否は Response::denyAsNotFound()

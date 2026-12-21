# クライアント・担当者・案件・契約を保存し、契約の規則を守って登録・変更できるようにする

Status: done
Autonomy Level: B（実行＋報告）
Scope: `app/Models/`・`app/Enums/`・`app/Actions/`・`app/Exceptions/`・`app/Policies/`・`database/`・`tests/`・`lang/ja.json`・`docs/setup/development.md`（開発用のデータの説明だけ）
Excluded: `Scope Boundary` の「やらないこと」、`docs/`（上の1つを除く）と `AGENTS.md`、`.agents/`（この ExecPlan の記録を除く）、`.claude/`、`.github/`、`scripts/`、`resources/`、`routes/`、`config/`、`app/Http/`、`app/Providers/`、`composer.json`・`package.json` とロックファイル
レビュー強度: 厳格 — DB のスキーマ、契約の業務ルール、データの閲覧権限を足すため
Milestone: M1
Depends On: 009
Approved: 2026-12-21 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

クライアント・クライアント担当者・案件・契約を DB に保存し、クライアント → 案件 → 契約と辿れる。契約は、登録・条件の変更・途中終了の3つの操作だけで作り変え、期間の重なりなどの規則に反する操作は拒否される。条件を変えても前の条件が残る。オーナーとエージェントは全件を、エンジニアは自分の契約だけを見てよい、という判定がコードに入る。

画面は変わらない。011 の画面が、この操作と判定を使う。開発用のデータを入れると、クライアント・案件と、開発用のエンジニアの契約（条件を一度変えた履歴を含む）が入る。

## Source Documents

- `AGENTS.md`（設計原則・用語・規約）、`docs/context-loading-guide.md`（読書パス）
- `docs/requirements.md`「3.4」（担当者の管理）、「4.2」（契約管理）、「4.5.2」（案件登録）、「4.8.4」（条件変更と過去データ）、「7.2」（属性。この計画の PR で `ClientContact`・`Project`・`Contract` の行を直した）
- `docs/architecture/workflows/project-contract-lifecycle.md`「2」〜「4」「6.4」（4.3 に条件変更の日と月の規則、4.4 に条件の値を、この計画の PR で足した）
- `docs/notes/contract-work-record-design.md`「2」（`contract_party_type` と一意の制約）
- `docs/architecture/data-model.md`「3.2」「3.3」「7.1」
- `docs/architecture/access-control-and-roles.md`「4」（この計画の PR で補足を2つ足した）「5」「6.4」
- `docs/architecture/hosting-and-operations-constraints.md`（MySQL 8.0 と MariaDB 10.6 の両方で動く）
- `docs/architecture/open-questions.md`（下の `Open Questions Check`）
- `docs/architecture/mvp-implementation-roadmap.md`「4.1」（M1 の範囲）、011・M2・M3 へ引き継いだ条件
- ExecPlan 009 の `Outcomes & Retrospective`（厳格な Eloquent の設定、Policy の形、開発用の Seeder の形）

## Scope Boundary

やることは `Plan of Work` のとおり。やらないこと:

- 画面・ルート・入力の検査（フォームのリクエスト）（011）
- 登録の後の入力誤りの直し方（011 で人に決めてもらう。ロードマップの 011）
- 確定済みの月に掛かる契約の変更の拒否（稼働報告の確定と一緒に M2 で足す。ロードマップの M2）
- `ClientContact` の `is_active` と無効化（M3 の担当者の招待と一緒。ロードマップの M3 の 2）
- 「稼働中」と「次回更新日」の判定（使う画面と一緒に 011 で）
- `Client` の `status`・`next_action_at`（Phase 2）、`Project` の募集・公開・`ai_skills`、注文書 PDF（`OrderDocument`）
- `Project` のリモート可否の列。要件定義書 4.5.2 は挙げるが、7.2 と `project-contract-lifecycle.md` 3 の MVP の項目に無い。勤務地の文章に書ける。列にするかは、案件の画面か AI マッチングで条件として使うときに決める
- Enum の画面の表記（`label()`）。使う画面と一緒に 011 で足す
- 契約の削除（終了は前倒しで表す。`project-contract-lifecycle.md` 8.2）

## Open Questions Check

`open-questions.md` に `未解決` は無い。関わる決定は 7.2（拒否の応答）、7.4（将来の属性を先に作らない）、7.5（期間中の更新・途中終了・期間）、7.6（稼働中の定義。この計画では使わない）、7.13（条件の値と、条件を変える日）で、そのまま従う。「4.1 将来送り」の月途中の条件変更は、4.3 の規則で拒否する。

## Terminology Check

`AGENTS.md`「用語定義」に従う。`Client` は「クライアント」、`ClientContact` は「クライアント担当者」、`Project` は「案件」、`Contract` は「契約」。`contract_party_type` の3つの値の表記は `docs/notes/contract-work-record-design.md`「2.3」の意味の列から取る。

## Design Priority

`AGENTS.md -> docs/requirements.md -> project-contract-lifecycle.md・access-control-and-roles.md -> ほかの設計書 -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が決めてよいこと: 列の型と長さ、索引、操作のクラスと例外の形、ロックの掛け方、Factory と Seeder が作る中身、テストの分け方、Policy の中の書き方。

止めて人に渡す条件:

- 契約の規則（`project-contract-lifecycle.md` 4.3・4.4）に書かれていない場合分けに当たり、拒否するか許すかが文書から決まらないとき（例: 文書の規則どうしが食い違う）
- 見てよい範囲を、`access-control-and-roles.md`「4」（補足を含む）と違う形にしないと進めないとき
- `Interfaces and Dependencies` の表に無い列を足さないと進めないとき
- Composer のパッケージを足さないと進めないとき
- 既存のテストの見る点を減らすか、守りの検査（`tests/Arch/`・`phpstan.neon`・`StaticAnalysisTest`・`RouteAccess`・`Terminology`）を変えないと通らないとき
- `execplan-run`「ループの上限と止める条件」に当たるとき

## Quality Gates and Review

単位ごとと完了時に `bash scripts/verify.sh` を全スイートで通す（合否の見方は `execplan-run` の手順 3 の 5）。PR の CI は、MySQL 8.0 と MariaDB 10.6 の両方でテストを通す。

レビューで見てほしい点:

- 契約の規則の抜け道。期間の境目（同じ日・前日・月末・うるう年の2月）、開始日をずらした登録、後から前の期間に足す登録、条件の変更と途中終了を組み合わせた操作で、重なりや1つの月の2つの契約ができないか
- 同時に2つの操作が来たときに、規則を両方すり抜けないか（ロックの範囲。テストの DB はトランザクションの中なので受け入れ条件にできず、コードで見る）
- 規則に反した操作が、DB に何も残さずに拒否されるか（条件の変更で、旧契約だけが閉じて新契約が無い、という途中の状態が残らないか）
- 契約の列を、操作を通さずに一括代入で変えられないか
- エンジニアに `agent_client` の契約が見えないか。ロールと持ち主の両方を見ているか。403 と 404 の使い分けが「6.4」どおりか
- 先の ExecPlan で使うかもしれない列・メソッドを足していないか

## Progress

書式は `.agents/PLANS.md`「Progress の書式」。

- [x] U1: （2026-12-21 16:11 JST）クライアント・担当者・案件のテーブル・モデル・Factory と、案件の状態の Enum を足した。検証: `scripts/verify.sh` 全スイート通過（6968007、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。案件の Factory の状態を固定する件は U2 で直す。列の型を見るテストは 009 と揃えて見送る）。
- [x] U2: （2026-12-21 16:39 JST）契約のテーブル・モデル・Factory と、当事者の組み合わせの Enum を足した。U1 の推奨（案件の Factory の状態の固定）も直した。検証: `scripts/verify.sh` 全スイート通過（23e19b0、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨0）。
- [x] U3: （2026-12-21 17:20 JST）契約の登録・条件の変更・途中終了の操作（`RegisterContract`・`ChangeContractTerms`・`EndContractEarly`）と、規則の例外を足した。検証: `scripts/verify.sh` 全スイート通過（2421bfe、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。範囲の読み取りの前提は `Decision Log` に記録した。条件の変更で旧契約を除く判定のテストの厚みは、受け入れ条件を満たすので足さない）。
- [x] U4: （2026-12-21 17:46 JST）クライアント・担当者・案件・契約の Policy（viewAny・view）を足した。検証: `scripts/verify.sh` 全スイート通過（436d91c、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。担当者に自社の案件の契約を見せないことのテストと、Policy の土台の説明は U5 で直す）。
- [x] U5: （2026-12-21 18:01 JST）開発用のクライアント・担当者・案件・契約を作る Seeder を足した。U4 の推奨2件（担当者に自社の案件の契約を見せないテスト、Policy の土台の説明）も直した。検証: `scripts/verify.sh` 全スイート通過（a976b1e、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。月が変わった後と途中で止まった後の再実行のテストは次のコミットで足す。手で作り変えた契約があると条件の変更で止まる件は 011 へ引き継ぐ）。

## Surprises & Discoveries

（なし）

## Decision Log

- Decision: 契約は3つの操作（登録・条件の変更・途中終了）だけで作り変える。`Contract` は一括代入できる列を持たない。
  Rationale: 規則（重なり・1日・1つの月）は、どの経路で作っても守られなければならない。画面ごとに検査を書くと、抜ける経路ができる。操作のクラスに集め、モデルの直接の書き換えを一括代入でもできなくする。
  Alternatives: モデルのイベントで検査する（`AGENTS.md` が Eloquent のイベントを禁じている）。フォームのリクエストで検査する（画面を通らない経路が抜ける）。
  Date/Author: 2026-12-21 / AI
- Decision: 同じエンジニアの契約の操作は、エンジニアの行をロックして1つずつ通す。
  Rationale: 重なりの検査は「今ある契約を読んでから足す」ので、2つが同時に来ると両方が通りうる。一意の制約（`notes/contract-work-record-design.md` 2.4）は同じ開始日しか止めない。
  Alternatives: 表全体のロック（無関係な契約まで待たせる）。一意の制約だけ（期間の重なりを止められない）。
  Date/Author: 2026-12-21 / AI
- Decision: 同じ組み合わせの契約を範囲で読むときはロックを掛けない。ロックはエンジニアの行と、対象の契約の行（主キー）の順に取る。操作は外側のトランザクションの中から呼ばない。
  Rationale: 範囲のロック読み取りは、別のエンジニアの挿入と隙間ロックで待ち合い、デッドロックになりうる。同じ組み合わせは同じエンジニアなので、エンジニアの行のロックで直列になる。InnoDB の REPEATABLE READ では、読み取りのスナップショットは最初のロックなしの読み取りで作られるので、ロックの取得後に読めば先の操作のコミットが見える。外側のトランザクションが先に読み取りをしていると、古いスナップショットを見て、同時の2つの登録が重なりの検査を両方すり抜けうる（同じ開始日だけは一意の制約が止める）。テストは `RefreshDatabase` のトランザクションの中で動くので、`DB::transactionLevel()` での強制はできない。
  Alternatives: 範囲もロックして読む（デッドロックの恐れ）。トランザクションの深さで呼び出しを拒否する（テストが動かない）。
  Consequence: 011 で操作を呼ぶ画面は、操作を外側のトランザクションで包まない（`Outcomes & Retrospective` で引き継ぐ）。
  Date/Author: 2026-12-21 / AI
- Decision: `ClientContact` の `is_active` はこの計画で作らず、M3 の担当者の招待で、無効化の操作とログインの拒否と一緒に入れる。
  Rationale: 列だけあっても、無効にする操作もログインの拒否も無いので、効かない。007 は「010 以降で扱う」と書いたが、効く形で入れられるのは M3。
  Alternatives: 列だけ作る（効かない列が残り、無効にしたつもりの担当者がログインできる誤解を生む）。
  Date/Author: 2026-12-21 / AI
- Decision: `ClientContact` の `user_id` は空を許す。
  Rationale: 要件定義書 3.4 の招待の流れでは、担当者の行（氏名・メールアドレス）が先にあり、本人が登録してからユーザーができる。
  Date/Author: 2026-12-21 / AI
- Decision: 開発用の Seeder の環境の制限は、009 と同じく各 Seeder の先頭で呼ぶ形のままにし、新しい Seeder でも直に実行して止まることをテストで見る（[U5] の2行目）。
  Rationale: 009 の U2 のレビューが「Seeder が増えるときに見直す」とした点。3つ目で土台の `run()` を固定する形に変えると、既存の2つも書き換える。呼び忘れは、どの Seeder にも同じ形のテストがあれば落ちる。
  Alternatives: 土台の `run()` を final にして、検査してから中身を呼ぶ（呼び忘れが起きないが、既存の Seeder とテストも変える）。
  Date/Author: 2026-12-21 / AI
- Decision: 案件の状態（稼働前・稼働中・終了）は、契約から導かず、人が選ぶ列にする。
  Rationale: `project-contract-lifecycle.md` 3 は状態を案件の属性として挙げ、契約との連動を決めていない。案件は契約の前から（営業中に）登録する。
  Alternatives: 契約の期間から導く（契約の無い稼働前の案件や、契約の後に終わった案件を表せない）。案件の「稼働中」は人が選ぶので、エンジニアの「稼働中」（契約から導く。`project-contract-lifecycle.md` 4.3）と食い違うことがある。
  Date/Author: 2026-12-21 / AI

## Outcomes & Retrospective

5単位とも完了した。どの単位も、独立レビューは1回目で合格した。U5 の推奨で、Seeder の再実行のテスト（月が変わった後・途中で止まった後）を最後に足した。

- できたこと: クライアント・担当者・案件・契約の保存と関連、契約の登録・条件の変更・途中終了の操作（4.3・4.4 の規則を守る）、見てよい範囲の判定、開発用のサンプル。画面は無い（011）
- 後の ExecPlan へ渡すこと:
  - 操作を呼ぶ画面は、操作を外側のトランザクションで包まない（`Decision Log` の範囲の読み取りの前提）。操作は渡された契約を書き換えないので、呼んだ後は読み直す（011）
  - 列の上限（単価は符号なし32ビット、精算幅・支払いサイトは符号なし16ビット）を超える値は、規則の文ではなく DB の例外になる。入力の検査で上限をどう扱うかは、画面と一緒に決める（011）
  - 開発者が契約を手で作り変えた後に `db:seed` を流すと、Seeder の条件の変更が規則の例外で止まることがある。画面ができたときに、説明を足すか飛ばすかを決める（011）
  - Policy の土台の名前は `EngineerDataPolicy` のまま、クライアント・担当者・案件・契約も継承している。名前を変えるなら 009 のファイルと一緒に変える
- 設計書が決めていない点（人の判断）:
  - 条件の変更で、新しい終了日を旧契約の終了日より後（延長）にも前（短縮）にもできる。4.3 は新しい終了日の範囲を決めていない

## Context and Orientation

今あるもの（ExecPlan 007・009 で入った）:

- `app/Models/User.php`（`role` は `App\Enums\UserRole`）、`Engineer`・`EngineerLead`・`SkillSheet`
- `app/Providers/AppServiceProvider.php`: Eloquent の厳格な設定。N+1・一括代入できない属性・取り出していない列は、本番以外で例外になる。本番では警告のログ
- `app/Policies/`: 009 の3つの Policy と共通の土台 `EngineerDataPolicy`。一覧の拒否は 403、1件の拒否は `Response::denyAsNotFound()`
- `app/Actions/CreateFirstOwner.php`: 業務の操作を1つのクラスに置く形の例
- `database/seeders/DevelopmentSeeder.php`: 開発用の Seeder の土台（`local`・`testing` 以外で止める）。`DevelopmentUserSeeder`・`DevelopmentEngineerSeeder` が継承し、`DatabaseSeeder` が呼ぶ
- `tests/Feature/EngineerPolicyTest.php`: テストの中だけのルートで `Gate::authorize()` を呼び、応答の番号で見る形
- `tests/Support/ProductionBoot.php`: `production` の条件で起動をやり直して確かめる

## Plan of Work

**U1**: `clients`・`client_contacts`・`projects` のマイグレーションと、`Client`・`ClientContact`・`Project` のモデル・Factory を作る。案件の状態は Enum（`App\Enums\ProjectStatus`）。列と関連は `Interfaces and Dependencies`。持ち主と参照の列（`client_id`・`user_id`）は一括代入の対象にしない。外部キーは、参照されている行の削除を拒否する。

**U2**: `contracts` のマイグレーションと、`Contract` のモデル・Factory、当事者の組み合わせの Enum（`App\Enums\ContractPartyType`）を作る。`Contract` は一括代入できる列を持たない（`Decision Log`）。`Project` と `Engineer` に契約の関連を足す。一意の制約は `notes/contract-work-record-design.md` 2.4 の4列。Factory は、操作を通さずに行を作るテスト用の道具で、規則の検査はしない。

**U3**: `app/Actions/` に、契約の登録・条件の変更・途中終了の3つの操作を作る。規則は `project-contract-lifecycle.md` 4.3・4.4。規則に反したら、DB を何も変えずに、どの規則に反したかを示す日本語の文を持つ例外を投げる（文はコードに直に書く。`app/Actions/CreateFirstOwner.php` と同じ）。条件の変更は、旧契約を閉じることと新契約を足すことを1つのトランザクションで行う。同じエンジニアの操作は、エンジニアの行をロックして1つずつ通し、渡された契約はロックの中で読み直してから確かめる（`Decision Log`）。

**U4**: `ClientPolicy`・`ClientContactPolicy`・`ProjectPolicy`・`ContractPolicy` に `viewAny`（一覧）と `view`（1件）を作る。範囲は `access-control-and-roles.md`「4」と補足。作成・編集・削除は画面が無いので書かない（011 で画面と一緒に足す）。

**U5**: 新しい Seeder で、開発用のクライアント・クライアント担当者（開発用のクライアント担当者のユーザーに結ぶ）・案件と、開発用のエンジニアの契約を作り、`DatabaseSeeder` から呼ぶ。契約は U3 の操作で作り、条件を一度変えた履歴と、`agent_client` の契約を含める。環境の制限と、何度実行しても増えないことは `DevelopmentEngineerSeeder` と同じ。`docs/setup/development.md`「開発用のユーザー」に、作るデータを1行足す。

## Concrete Steps

作業ディレクトリは、この ExecPlan のワークツリー。準備は `docs/setup/development.md`「ワークツリーの初期化」。

    ./vendor/bin/sail artisan make:model Contract -mf
    ./vendor/bin/sail artisan migrate:fresh --seed   # ワークツリーの開発用 DB だけ。何度でも通る
    ./vendor/bin/sail pest tests/Feature
    bash scripts/verify.sh

## Validation and Acceptance

どれも Feature テストで確かめ、`bash scripts/verify.sh` が通る。日付の例の「1月」などは、どの年でもよい。

- [U1] クライアントに担当者2人と案件2件を保存し、DB から読み直すと、クライアント → 担当者・案件、担当者 → クライアント・ユーザー、案件 → クライアントと辿れ、保存した値が日本語を含めて同じ
- [U1] ユーザーの無い担当者を保存できる。同じユーザーに2人目の担当者を保存すると、DB の制約の例外になる
- [U1] 担当者か案件のあるクライアント、担当者に結ばれたユーザーを消そうとすると、DB の制約の例外になり、どの行も残る
- [U1] `ClientContact` の `client_id`・`user_id`、`Project` の `client_id` を一括代入しようとすると例外になる
- [U1] 3つのテーブルの列が `Interfaces and Dependencies` の表と過不足なく一致する
- [U2] 1つの案件・1人のエンジニアに、当事者の組み合わせの違う契約を2件（`agent_client` と `agent_engineer`）保存し、読み直すと、案件 → 契約、エンジニア → 契約、契約 → 案件・エンジニアと辿れ、組み合わせは Enum で返る
- [U2] 同じ案件・エンジニア・組み合わせ・開始日の契約を2件保存すると、DB の制約の例外になる
- [U2] 契約のある案件・エンジニアを消そうとすると、DB の制約の例外になる
- [U2] 契約のどの列も一括代入しようとすると例外になる
- [U2] `contracts` の列が `Interfaces and Dependencies` の表と過不足なく一致する。マイグレーションを全部戻して、もう一度実行できる
- [U3] 正常系の通し: 1月1日〜12月31日の契約を登録し、4月1日から新しい条件に変えると、旧契約は1月1日〜3月31日で前の条件のまま残り、4月1日〜12月31日の新契約が新しい条件で1件増える。その新契約を9月15日で途中終了すると、終了日だけが変わる
- [U3] 登録と条件の変更は、終了日が開始日より前、精算幅が片方だけ・下限が上限より大きい、単価が1円未満、精算幅・支払いサイトが負、のどれかなら拒否する。単価1円・精算幅0時間・支払いサイト0日は通る
- [U3] 登録は、同じ組み合わせで期間が1日でも重なる契約があれば拒否する。3月31日に終わる契約の翌日（4月1日）に始まる契約は、間が無くても登録できる。月の途中の翌日開始は、次の行の暦月の規則で拒否する
- [U3] 登録は、同じ組み合わせの別の契約と同じ暦月に掛かるなら拒否する。1月1日〜3月15日の契約がある組み合わせに、3月20日開始は拒否し、4月1日開始と5月15日開始は登録できる
- [U3] 登録は、後ろの契約と同じ暦月に掛かる場合も拒否する。4月15日〜12月31日の契約がある組み合わせに、1月1日〜4月10日は拒否し、1月1日〜3月31日は登録できる
- [U3] 組み合わせの最初の契約は、月の何日に始まってもよい。組み合わせが違えば、同じ期間でも登録できる
- [U3] 条件の変更は、開始日が1日でないとき、旧契約の開始日以前か終了日より後のとき、新しい終了日が新しい開始日より前のとき、新契約が別の契約と重なるか同じ暦月に掛かるとき（1月1日〜6月30日の旧契約と7月15日開始の後ろの契約がある組み合わせで、4月1日〜7月10日の新契約）に拒否する
- [U3] 途中終了は、新しい終了日が開始日より前か、今の終了日以降なら拒否する。開始日と同じ日にはできる
- [U3] 拒否されたとき、`contracts` の行は数も値も操作の前と同じ。例外の文は日本語で、反した規則ごとに違う（テストは規則ごとに文を見分ける）
- [U4] `viewAny` は、4つのモデルとも、オーナーとエージェントに許し、エンジニアとクライアント担当者には応答が 403 になる
- [U4] `view` は、オーナーとエージェントに、4つのモデルの全件を許す
- [U4] エンジニアの `view` は、自分の `agent_engineer`・`client_engineer_direct` の契約に許し、自分の `agent_client` の契約と、別のエンジニアの契約は応答が 404 になる。クライアント・担当者・案件は、自分の契約の案件でも 404 になる
- [U4] クライアント担当者の `view` は、4つのモデルとも応答が 404 になる。自社のクライアントと案件、自分の担当者の行でも同じ
- [U4] `Engineer` の無いエンジニアのロールのユーザーと、`Engineer` は自分のものだがロールがクライアント担当者のユーザーは、どの契約の `view` も応答が 404 になる
- [U4] `create`・`update`・`delete` は、4つのモデルとも4ロールすべてに拒否する
- [U5] `DatabaseSeeder` を2回実行しても件数が変わらず、開発用のクライアント担当者のユーザーに担当者の行が結ばれ、開発用のエンジニアに、条件を一度変えた `agent_engineer` の契約2件と `agent_client` の契約がある
- [U5] 環境が `local`・`testing` 以外なら、新しい Seeder を直に実行しても例外になり、どのテーブルにも行が増えない

## Idempotence and Recovery

マイグレーションは戻せる（U2 の受け入れ条件）。開発用の DB は `migrate:fresh --seed` で何度でも作り直せる。中断したら、この ExecPlan の作業ブランチのワークツリーで `Progress` と `git log` を照合し、`execplan-run` の手順 8 で再開する。

## Artifacts and Notes

（なし）

## Interfaces and Dependencies

新しいパッケージは無い。列は次の表のとおり（`id`・`created_at`・`updated_at` はどれも持つので省く）。文章の長さは AI が決める。

| テーブル | 列 | 必須 | 制約 |
|---|---|---|---|
| `clients` | `name` | 必須 | |
| | `address` | 任意 | |
| | `notes`（社内用メモ） | 任意 | |
| `client_contacts` | `client_id` | 必須 | `clients` を参照 |
| | `user_id` | 任意 | `users` を参照、一意 |
| | `name` | 必須 | |
| | `email` | 必須 | 一意にしない |
| `projects` | `client_id` | 必須 | `clients` を参照 |
| | `title` | 必須 | |
| | `description` | 任意 | |
| | `skills`（必要スキル） | 任意 | |
| | `rate_min`・`rate_max`（単価レンジ。月額・税抜の円） | 任意 | |
| | `location`（勤務地） | 任意 | |
| | `utilization_rate`（稼働率。%） | 任意 | |
| | `status` | 必須 | `ProjectStatus` |
| `contracts` | `project_id` | 必須 | `projects` を参照 |
| | `engineer_id` | 必須 | `engineers` を参照 |
| | `contract_party_type` | 必須 | `ContractPartyType`。4列（`project_id`・`engineer_id`・`contract_party_type`・`start_date`）で一意 |
| | `start_date`・`end_date` | 必須 | 日付 |
| | `rate`（月額・税抜の円） | 必須 | |
| | `settlement_min`・`settlement_max`（時間） | 任意 | 両方あるか、両方無い |
| | `payment_terms_days`（月末締めの日数） | 必須 | |

Enum:

    App\Enums\ProjectStatus: BeforeStart（稼働前）・Active（稼働中）・Ended（終了）
    App\Enums\ContractPartyType: AgentClient・AgentEngineer・ClientEngineerDirect（値は agent_client など）

関連:

    Client::contacts(): HasMany         ClientContact::client(): BelongsTo   ClientContact::user(): BelongsTo
    Client::projects(): HasMany         Project::client(): BelongsTo
    Project::contracts(): HasMany       Engineer::contracts(): HasMany       Contract::project(): BelongsTo   Contract::engineer(): BelongsTo

操作（`app/Actions/`。クラスの分け方と名前は AI が決める）:

    登録:       エンジニア・案件・組み合わせ・開始日・終了日・条件 → 新しい Contract
    条件の変更: 旧 Contract・新しい開始日・新しい終了日・新しい条件 → 新しい Contract（旧契約は開始日の前日で閉じる）
    途中終了:   Contract・新しい終了日 → 同じ Contract

Enum に画面の表記（`label()`）はまだ作らない（`Scope Boundary`）。

Policy（`app/Policies/`）: `viewAny(User $user): bool` と `view(User $user, <モデル> $model): bool|Response`（拒否は `Response::denyAsNotFound()`）。

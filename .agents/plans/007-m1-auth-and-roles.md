# 4 ロールのメールアドレス・パスワード認証と、ロール別のアクセス制御を作る

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `app/Enums/UserRole.php`・`app/Models/User.php`・`users` テーブルのマイグレーション・認証（ログイン・ログアウト）のルートと画面・ロールによるアクセス制御（ミドルウェアなど）・ロール別のログイン後の振り分け・ロールごとの仮のダッシュボード・開発とテスト用ユーザーの Seeder と Factory・ルートとロールの対応表とその検査テスト・ブラウザテスト・`docs/architecture/access-control-and-roles.md`（決めた実装方針の追記）・`docs/architecture/open-questions.md`（2.2・2.3 の更新）・`docs/setup/development.md`（開発用ユーザーの記載）
Excluded: 招待・登録・パスワード再設定（M3）、業務モデル（ExecPlan 009・010）、共通レイアウトとナビゲーションの作り込み（ExecPlan 008）、二要素認証、外部 ID 連携
レビュー強度: 厳格 — 認証・認可・権限境界を作るため
Milestone: M1
Depends On: 006
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、オーナー・エージェント・エンジニア・クライアント担当者の4ロールが、同じログイン画面からメールアドレスとパスワードでログインし、それぞれのロールの入口（仮のダッシュボード）へ振り分けられる。ロールの範囲外の画面を開こうとすると拒否される。開発用の4ユーザーは Seeder で作られ、開発者とテストがすぐにログインできる。

すべてのルートについて「どのロールが開けるか」を1つの対応表で持ち、対応表に無いルートがあるとテストが失敗する。これにより、後続の ExecPlan が画面を足すたびに、権限の決め忘れを機械的に検出できる。4ロールのログイン、振り分け、権限外アクセスの拒否は、実ブラウザ（Pest Browser Testing）でも確かめる。

## Source Documents

- `docs/requirements.md`「3. ユーザーと権限」: 4ロール、管理者はオーナーに統一、マルチテナントにしない、ロールの原則（エージェントはすべての案件・契約を操作できる、エンジニアは自分の情報だけ、クライアント担当者は自社の情報だけ）。「3.4」: 担当者の招待はエージェントがメールで行う（M3）。「6.5.3」: パスワードは Laravel 標準の安全なハッシュ方式
- `docs/requirements.md`「6.1 技術スタック一覧」: 認証は Laravel Auth、メールアドレス・パスワード認証を4ロール共通で使う
- `docs/architecture/access-control-and-roles.md`: ロールは `owner`・`agent`・`engineer`・`client_contact` に固定。「見えてよいか」を先に判定し、その後「編集してよいか」を判定する。部署別や案件単位の ACL は持ち込まない
- `docs/architecture/ui-and-screen-design.md`「3」「4」「5」: ロール別の主要画面と主要導線。ログイン直後はロールごとの次の行動を起点にする
- `docs/architecture/mvp-implementation-roadmap.md`「4.1 M1」: 認証、4ロール、ロール別の導線、開発・テスト用ユーザーの Seeder。招待・登録は M3
- `AGENTS.md`「設計原則」「コーディング規約」: Enum を使う、Controller に HTTP の責務だけ、オブザーバーを使わない
- `.agents/knowledge/agent-authority.md`: 認証・認可ロジックの変更は設計レビューなしに行わない。この ExecPlan のレビュー強度を厳格にし、独立レビューを通す
- `docs/architecture/open-questions.md`: 2.2 パスワード再設定の時期、2.3 権限外アクセスの応答（下の Open Questions Check）

## Scope Boundary

やること:

- `users` にロールを持たせる（Enum で4値に固定）
- ログイン・ログアウト。ログイン試行の回数制限、セッションの再生成、CSRF 保護（Laravel 標準の仕組みを使う）
- ロールによるルートのアクセス制御と、ログイン後のロール別の振り分け
- ロールごとの仮のダッシュボード（中身は「ここに何が来るか」の見出し程度。ExecPlan 008 でレイアウトに載せ替える）
- 開発・テスト用の4ユーザーの Seeder と、ロールごとの Factory の状態
- ルートとロールの対応表と、全ルートを対応表と照合する機能テスト
- 4ロールのログイン・振り分け・権限外アクセスの拒否・ログアウトのブラウザテスト

やらないこと（理由）:

- 新規登録・招待（M3。登録はエージェントの招待から始まる設計のため、公開の登録画面は作らない）
- パスワード再設定（メール送信を伴い、招待メールと同じ仕組みに載せるのが自然なため M3 を推奨。`open-questions.md` の 2.2）
- アカウントの無効化（クライアント担当者の無効化は `ClientContact` の属性で ExecPlan 010 が扱う）
- モデル単位の認可（Policy）。業務モデルを作る ExecPlan 009・010 で、そのモデルと一緒に作る

## Open Questions Check

`docs/architecture/open-questions.md` の次の2項目（計画作成時の 2026-12-16 に追記済み）が、この ExecPlan に関わる。

- 2.2 パスワード再設定をいつ入れるか: `未解決`。推奨は M3 の招待と同時。M1 の実装は止めない
- 2.3 権限外アクセスの応答: `未解決`。この ExecPlan では Decision Log の仮決め（ロールの範囲外の画面は 403、他人のデータは 404）で実装し、M1 の最後（ExecPlan 011）のマージ前にメンテナの確認を得る。確認を得たら `access-control-and-roles.md` に反映して `解消済み` にする

## Terminology Check

ロールの値は `owner`・`agent`・`engineer`・`client_contact`（`docs/architecture/access-control-and-roles.md` のとおり）。画面の表記は「オーナー」「エージェント」「エンジニア」「クライアント担当者」。ルートは kebab-case（例 `/client-contact/...` ではなく、利用者に見える短い名前を選んでよいが、選んだ名前を対応表に書く）。

## Design Priority

`AGENTS.md -> docs/requirements.md -> docs/architecture/access-control-and-roles.md -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が仮決めしてよいこと: ログイン画面の作り（Blade のフォームか Livewire か。通信を増やさない方を選ぶ）、URL の設計、アクセス制御の実装方式（ミドルウェア・Gate など Laravel 標準の範囲）、対応表の置き場所と形式、仮のダッシュボードの中身、開発用ユーザーのメールアドレス。

止めて人に渡す条件:

- 4ロールの責務や閲覧範囲を `access-control-and-roles.md` と違う形にしたくなったとき
- オーナーとエージェントの画面を分けるか共有するかで、設計書の記述から一意に決まらない選択が出たとき（Decision Log の仮決めで足りない場合）
- Laravel のスターターキットや認証パッケージ（Fortify・Breeze など）を入れたくなったとき
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる（Pint・Larastan・Pest・Arch・Browser を含む）。

レビューの観点（厳格。レビュー役は Fable）:

- 未ログインで開けるルートが、ログイン画面と公開して問題ない画面だけか
- ロールの判定が1か所に集まり、画面ごとに独自の判定を書いていないか
- ログインの回数制限、セッションの再生成、ログアウト時のセッション破棄があるか
- 開発用ユーザーの Seeder が本番環境で実行できないか
- 対応表に無いルートがあるとテストが失敗するか（テストの抜け道が無いか）
- 拒否の応答が、他のロールや他人のデータの存在を漏らさないか

## Progress

- [ ] U1: `UserRole` Enum と `users.role` を追加し、`User` で Enum として扱う。ロールごとの Factory の状態を作る
- [ ] U2: ログイン・ログアウトと、ログイン後のロール別の振り分けを作る（回数制限を含む）
- [ ] U3: ロールによるルートのアクセス制御と、ロールごとの仮のダッシュボードを作る
- [ ] U4: ルートとロールの対応表と、全ルートを照合する機能テストを作る
- [ ] U5: 開発・テスト用の4ユーザーの Seeder を作り、本番環境で実行できないようにする
- [ ] U6: 4ロールのログイン・振り分け・権限外アクセスの拒否・ログアウトのブラウザテストを作る。設計書と `open-questions.md`・`docs/setup/development.md` を更新する

## Surprises & Discoveries

（まだ無し）

## Decision Log

- Decision: ロールは `users.role`（文字列の列）に1つだけ持ち、PHP の Enum `App\Enums\UserRole` で4値に固定する。DB の ENUM 型は使わない。
  Rationale: 要件の `User` の属性が `role` で、1ユーザー1ロールの前提。DB の ENUM 型は値の追加にマイグレーションが要り、MySQL と MariaDB で扱いの差もある。値の正当性は Enum のキャストと検証で守る。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: スターターキットを使わず、Laravel 標準の認証機能（`Auth`・ログイン試行の回数制限・セッション）でログインとログアウトだけを作る。
  Rationale: スターターキットは公開の登録・パスワード再設定・設定画面などを含み、MVP の「招待から登録する」設計と合わない。不要な画面を消すより、必要な分だけ作る方が小さい。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: オーナーは、エージェントの画面すべてにアクセスできる（エージェントの画面の上位互換）。オーナー専用の画面は M1 では作らない。
  Rationale: `access-control-and-roles.md` はオーナーの閲覧を最も広く定めている。一方でシステム設定（Slack 連携など）は Phase 3 以降の機能に依存し、M1 で作るオーナー専用の画面が無い。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: ロールの範囲外の画面へのアクセスは 403 を返す。他人のデータ（例: 別のエンジニアの契約）へのアクセスは 404 を返す（後続の ExecPlan の Policy で適用）。未ログインはログイン画面へ戻す。
  Rationale: ロールの範囲は秘密ではないが、他人のデータの存在は秘密になりうる。メンテナの確認は ExecPlan 011 のマージ前に取る（Open Questions Check）。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め。要確認）
- Decision: 開発用ユーザーは `owner@example.test` のように予約ドメイン `.test` のメールアドレスで作り、パスワードは開発用の固定値にする。Seeder は `local` と `testing` の環境でだけ動き、それ以外では例外で止まる。
  Rationale: 実在のドメインに誤送信しないため。本番で既知のパスワードのアカウントが作られないため（Fail Fast）。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）

## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

Tulpa は1つのエージェント会社で使う業務システムで、利用者は4ロールに分かれる（`docs/requirements.md`「3」）。

- オーナー（`owner`）: システム全体の管理者。全データを閲覧できる
- エージェント（`agent`）: 案件・契約・エンジニアを扱う実務の担当者。すべての案件・契約を扱える
- エンジニア（`engineer`）: フリーランスエンジニア本人。自分の情報だけを扱う
- クライアント担当者（`client_contact`）: クライアント企業の担当者。自社に関係する稼働報告の確認だけに関与する

ロールごとの主要画面（`docs/architecture/ui-and-screen-design.md`）: エンジニアはダッシュボード・稼働・契約・プロフィール（スマートフォンでは下部のタブ）。エージェントはダッシュボード・クライアント・エンジニア。クライアント担当者は稼働報告の一覧・詳細・差戻しコメントの3画面（M2）。M1 の時点では、各ロールの入口のダッシュボードだけを仮に置き、ExecPlan 008 が共通レイアウトとナビゲーションに載せ替える。

ExecPlan 006 で、Laravel 13・Sail・Pest（Browser Testing を含む）・Larastan・Pint・CI が入っている。テストは `./vendor/bin/sail pest`、検証の入口は `bash scripts/verify.sh`。Laravel の雛形の `users` テーブル（`name`・`email`・`password` など）と `User` モデルがある。

登録と招待は M3 で作る。M1 ではユーザーは Seeder とテストの Factory だけで作られる。

## Plan of Work

U1: `app/Enums/UserRole.php` に4値の Enum を作り、表示名（日本語）を返すメソッドを持たせる。`users` に `role` 列を足すマイグレーションを作る（雛形の `users` のマイグレーションを直接直してよい。まだ本番データが無いため）。`User` の `casts` で Enum にする。`UserFactory` にロールごとの状態（`owner()`・`agent()`・`engineer()`・`clientContact()`）を足す。

U2: ログイン画面（メールアドレス・パスワード）とログイン・ログアウトの処理を作る。ログインの回数制限は Laravel の `RateLimiter` で、メールアドレスと IP の組ごとに行う。成功時にセッションを再生成し、ロールに応じた入口へ振り分ける。振り分け先はロールの Enum から1か所で決める。

U3: ロールでルートを制限する仕組みを作る（例: ルートのミドルウェアに許可するロールを渡す）。オーナーはエージェントの範囲も通す。ロールごとの仮のダッシュボードを作り、ロールの範囲外は 403、未ログインはログイン画面へ戻す。

U4: `tests/` に、名前付きルートと「開けるロール」の対応表を1か所で持つ。テストは Laravel のルート一覧を読み、対応表に無いアプリのルートがあれば失敗する（Livewire などパッケージの内部ルートは、除外する理由を書いて明示的に除外する）。対応表の各ルートについて、未ログイン・4ロールそれぞれで期待どおりの応答（表示・403・ログイン画面へのリダイレクト）になることを確かめる。対応表はルート名と HTTP メソッドの組で持ち、GET 以外（ログイン・ログアウトの POST など）も載せる。後続の ExecPlan は、画面を足すたびにこの表へ行を足す。

U5: `database/seeders/` に開発用ユーザーの Seeder を作り、`DatabaseSeeder` から `local`・`testing` でだけ呼ぶ。本番環境で直接呼ぶと例外になることをテストする。

U6: Pest Browser Testing で、4ロールそれぞれについて「ログイン → 自分の入口が表示される → 他のロールの入口を開くと 403 の画面 → ログアウトでログイン画面へ」を確かめる。未ログインで入口を開くとログイン画面になることも確かめる。`access-control-and-roles.md` に実装方針（ロールの判定の場所、オーナーの扱い、拒否の応答の仮決め）を追記し、`docs/setup/development.md` に開発用ユーザーのログイン方法を書く。

## Concrete Steps

    ./vendor/bin/sail artisan migrate:fresh --seed
    # → 開発用 DB に4ユーザーができる（開発用 DB に対してだけ実行する）
    ./vendor/bin/sail pest --filter=Auth
    ./vendor/bin/sail pest tests/Browser
    bash scripts/verify.sh

## Validation and Acceptance

- [U1] `User::factory()->engineer()->create()->role` が `UserRole::Engineer` になる。`role` に4値以外の文字列を入れると保存か読み出しで失敗する（機能テスト）
- [U2] 正しいメールアドレスとパスワードでログインすると、ロールごとの入口へリダイレクトされる。誤ったパスワードではエラーが表示され、ログインできない。同じメールアドレスで短時間に規定回数を超えて失敗すると、しばらくログインできない旨が表示される（機能テスト）
- [U2] ログアウト後に入口を開くとログイン画面へ戻される（機能テスト）
- [U3] エンジニアでログインしてエージェントの入口を開くと 403、オーナーでログインしてエージェントの入口を開くと表示される、未ログインで任意の入口を開くとログイン画面へリダイレクトされる（機能テスト）
- [U4] 対応表に無い名前付きルートを `routes/web.php` に一時的に足すと、ルート照合のテストが失敗する（確かめた後に消す）。対応表の全ルート×（未ログイン＋4ロール）の組み合わせが期待どおりの応答になる
- [U5] `./vendor/bin/sail artisan db:seed` の後、4ユーザーでログインできる。本番環境の設定で Seeder を呼ぶと例外になる（機能テスト）
- [U6] ブラウザテストで、4ロールのログイン・振り分け・他ロールの入口での 403・ログアウトが通る（`./vendor/bin/sail pest tests/Browser` と CI）
- [U6] `access-control-and-roles.md` に実装方針が書かれ、`open-questions.md` の 2.3 の仮決めと食い違わない

## Idempotence and Recovery

マイグレーションと Seeder は開発用 DB で何度でもやり直せる（`migrate:fresh --seed`）。テストは `testing` DB を使い、テストごとに DB を戻す。

中断後の再開: ブランチ `plan/007-auth-and-roles` とそのワークツリーで、`Progress` の未完了の最初の単位から再開する。Sail のコンテナは `./vendor/bin/sail ps` で確かめてから使う。

## Artifacts and Notes

（実装中に重要な出力を書く）

## Interfaces and Dependencies

追加の依存パッケージは無い（Laravel 標準の認証・`RateLimiter`・ミドルウェアを使う）。

    app/Enums/UserRole.php
        enum UserRole: string
        {
            case Owner = 'owner';
            case Agent = 'agent';
            case Engineer = 'engineer';
            case ClientContact = 'client_contact';

            public function label(): string;          // 画面表記
            public function homeRouteName(): string;  // ログイン後の入口
        }

ルートとロールの対応表（形式は実装で決める。例）:

    'agent.dashboard'    => [UserRole::Owner, UserRole::Agent],
    'engineer.dashboard' => [UserRole::Engineer],
    'client.dashboard'   => [UserRole::ClientContact],

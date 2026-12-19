# 4ロールがログインし、ロールの範囲の画面だけを開けるようにする

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `app/`（`Enums/UserRole.php`・`Models/User.php`・`Http/`・`Actions/`・`Console/Commands/`・`Providers/AppServiceProvider.php`）・`bootstrap/app.php`・`config/app.php`（ロケールだけ）・`config/filesystems.php`（`serve` だけ）・`.env.example`（ロケールの行だけ）・`lang/ja/`・`database/`（`users.role` のマイグレーション・Factory・Seeder）・`routes/web.php`・`resources/views/`・`public/build`・`tests/`・`.github/workflows/ci.yml`（`browser` のジョブに DB を足すだけ）・`docs/setup/development.md`（開発用ユーザー）・`docs/setup/installation.md`（最初のオーナーの作り方）
Excluded: `Scope Boundary` の「やらないこと」、依存パッケージの追加、`docs/` の設計書と要件、`AGENTS.md`、`.agents/`（この ExecPlan の記録を除く）、`.claude/`、`scripts/`
レビュー強度: 厳格 — 認証・認可・権限境界を作り、既存のテーブルと CI を変えるため
Milestone: M1
Depends On: 006
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

オーナー・エージェント・エンジニア・クライアント担当者が、同じログイン画面からメールアドレスとパスワードでログインし、自分のロールの入口（仮のダッシュボード）へ着く。ロールの範囲外の画面は 403、未ログインならログイン画面になる。

本番の最初のオーナーは Artisan コマンドで、開発用の4ロールのユーザーは Seeder で作る。

全ルートの「誰が開けるか」を1つの表で持ち、表に無いルートや、表と違う制限のルートがあるとテストが落ちる。後の ExecPlan が画面を足すときの権限の決め忘れを止める。

確認方法: `./vendor/bin/sail artisan db:seed` の後、`/login` から4人でログインして入口を見る。`bash scripts/verify.sh` が終了コード 0 を返す。

## Source Documents

- `docs/architecture/access-control-and-roles.md`「3. ロール別アクセス境界」「4. 主要データごとの閲覧・操作原則」（ロールと範囲の正本）、「6.1」（ロールを増やさない）、「6.4」（拒否の応答）、「6.5」（最初のオーナーと M1 のユーザー）
- `docs/requirements.md`「3. ユーザーと権限」「6.1 技術スタック一覧」の認証の行、「6.5.3 セキュリティ」（Laravel 標準のハッシュ）
- `docs/architecture/data-model.md`「3.1 ユーザー系」「7.1 Enum を優先する」（ロールは `User` に Enum で持つ）、`docs/architecture/ui-and-screen-design.md`「3. ロール別の主要画面」（入口はダッシュボード）
- `docs/architecture/hosting-and-operations-constraints.md`「2.2.1」「3.2」「3.3」: ログインは通信の少ない Blade のフォーム、回数制限は `file` のキャッシュで動く、ファイルは権限確認を通して配る
- `docs/architecture/open-questions.md`（下の `Open Questions Check`）
- `docs/architecture/mvp-implementation-roadmap.md`「4.1 M1」と「4.1.1」の 008〜011 の概要（オーナーはエージェントと同じ画面とナビゲーションを使う）。007 の概要の「詳細化のときに満たす条件」は U2〜U5 に反映した
- `AGENTS.md`「設計原則」「コーディング規約」、`tests/Arch/ArchitectureTest.php`（クラスの置き場と名前）、ExecPlan 006 の `Outcomes & Retrospective`

## 人が決めること（了承のときに）

推奨のままなら「推奨のまま了承」で足りる。ほかは AI が決めて `Decision Log` に書いた。

1. **オーナーとエージェントは、エンジニア本人用・クライアント担当者用の画面を開けるか**（権限の範囲）
   設計書で決まっているのは、オーナーが全データを見られることと、エージェントと同じ画面を使うことまで。本人用の画面を開けるかは書かれていない。
   - A: 開けない（403）。データはエージェント用の画面で見る / B: オーナーだけは全画面を開ける
   - 推奨: A。本人用の画面は「自分の契約」「自分の稼働」を出すので、本人でない人には出すものが無い。どのルートも開けるロールを明記する形に揃う
   - 影響: 008 以降のすべてのルートの制限の付け方。B なら、本人用の画面ごとに「オーナーには誰のデータを出すか」の設計が要る
2. **オーナーを作るコマンドは、オーナーが既にいるときにも使えるか**（オーナーの人数）
   設計書にあるのは「最初のオーナーはコマンドで作る」まで。2人目を認めるかは書かれていない。
   - A: 既にいれば何も作らず失敗する / B: 何人でも作れる
   - 推奨: A。決まっている用途だけに絞る。手順を2回実行しても管理者が増えない
   - 影響: A では、パスワードを忘れたオーナーが入る手段が M3 のパスワード再設定まで無い（M1 は公開しないので困らない）。2人目が要るなら、M3 の招待で扱うかを別に決める
3. **ログインの失敗をどう制限するか**（セキュリティ）
   - A: 同じメールアドレスと IP の組で5回失敗したら、1分待たせる / B: A に加えて、IP ごとの上限も置く / C: 失敗が続いたアカウントを止め、人が解除する
   - 推奨: A。利用者が自分で回復でき、共有ホスティングの `file` のキャッシュだけで動く。B は同じ事務所から使う人を巻き込み、C は他人のログインを止める嫌がらせに使え、解除する画面も要る
   - 影響: A では、IP やアカウントを次々に変える総当たりは止まらない。4 のパスワードの長さで補う
4. **パスワードの条件**（セキュリティ。M1 で使うのは最初のオーナーだけ。M3 の招待と再設定も同じ定義を使う）
   - A: 12文字以上。記号や数字の混在は求めない / B: 8文字以上で、英字・数字・記号の混在を求める / C: A に加え、外部サービスで漏えい済みかを照合する
   - 推奨: A。長さの方が総当たりに効き、覚えやすい。C は外部への通信が要る
   - 影響: どれでも、bcrypt が切り捨てる72バイト超は拒否する。M3 で利用者全員に見える条件になる

## Scope Boundary

やることは `Plan of Work` のとおり。やらないこと:

- 登録・招待・パスワード再設定（M3）。二要素認証（要件に無い）。ログイン状態の長期保持（`Decision Log`）
- モデル単位の認可（Policy）と「他人のデータは 404」の適用。業務モデルと一緒に 009 以降で作る
- アカウントの無効化。`ClientContact` の属性なので 010 以降で扱う
- 本番品質のレイアウト・UI 部品・ナビゲーション（008）。ここの画面は仮のもの
- `Engineer` や `ClientContact` の行を伴うユーザー（009・010）。ここの Factory と Seeder は `User` だけを作る

## Open Questions Check

`open-questions.md` に `未解決` は無い。関わる項目はどれも `解消済み` で、決定に従う: 7.1（パスワード再設定の時期）、7.2（拒否の応答）、7.7（ユーザーの作り方）。

設計書に無い業務ルールとセキュリティの選択は「人が決めること」の4件で、着手の了承で決まる。

## Terminology Check

ロールの値は `access-control-and-roles.md`「2. 基本方針」、画面の表記は `requirements.md`「3.1 ユーザー種別」のとおり。「入口」はログイン後に着く画面、「ルートの表」は `tests/Support/RouteAccess.php` が持つ一覧を指す。

## Design Priority

`AGENTS.md -> docs/requirements.md -> access-control-and-roles.md -> ほかの設計書 -> この ExecPlan`。「人が決めること」への回答は、この ExecPlan の推奨より優先する。

## Autonomy and Stop Conditions

AI が決めてよいこと: 名前、画面の文言、テストの分け方、`Interfaces and Dependencies` の形の細部。

止めて人に渡す条件:

- ロールの範囲・拒否の応答を、設計書か「人が決めること」の回答と違う形にしないと進めないとき
- 依存パッケージを足したくなったとき、共有ホスティングで動かない仕組みが要ると分かったとき
- 006 の検査（Arch・Larastan・ブラウザテスト・CI の網羅）を緩めないと通らないとき
- 着手の時点の `origin/main` が `Context and Orientation` の前提と違い、受け入れ条件を変えないと進めないとき
- `execplan-run`「ループの上限と止める条件」に当たるとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh`（全スイート）が終了コード 0。U6 は PR の CI の全チェックの成功も条件にする。

レビューの観点:

- ルートの表の検査に抜け道が無いか（名前の無いルート、GET 以外、パッケージが足すルート）。公開のルートに付けた理由が正しいか
- ロールの判定が `EnsureUserHasRole` の1か所だけか
- `role` を利用者の入力から変えられる経路や、開発用ユーザーが本番で作られる経路が無いか
- パスワードがログ・コマンドの引数・エラー画面に残らないか

## Progress

書式は `.agents/PLANS.md`「Progress の書式」。1単位1チェックボックス。

- [ ] U1: `User` にロールを持たせ、ロールごとの Factory の状態を作る
- [ ] U2: ロールの制限と3つの入口を作り、全ルートを表と照合するテストを入れる
- [ ] U3: ログイン・ログアウトと、ロールの入口への振り分けを作る
- [ ] U4: 最初のオーナーを作る Artisan コマンドを作る
- [ ] U5: 開発・テスト用の4ユーザーの Seeder を作る
- [ ] U6: 4ロールのログインから拒否・ログアウトまでを、ブラウザテストと CI で確かめる

## Surprises & Discoveries

（まだ無し）

## Decision Log

- Decision: Laravel 13 の標準機能（セッション認証・`RateLimiter`・ミドルウェア）だけで作り、パッケージを足さない。
  Rationale: 要るのはログインとログアウトだけ。どれも `file` のキャッシュとセッションで動き、共有ホスティングの制約を守れる。
  Alternatives: スターターキット・Fortify。登録や設定画面など、使わないものを消す作業の方が大きい。
  Date/Author: 2026-12-19 / Claude（計画作成時）
- Decision: `users.role` は既定値の無い必須の文字列の列にし、Enum でキャストする。`role` は一括代入の対象にしない。Factory も既定のロールを持たない。
  Rationale: 付け忘れが失敗になる。リクエストの値でロールを上げられない。
  Alternatives: DB の ENUM 型（値を足すたびに列の変更が要る）、既定値を `engineer` にする（付け忘れに気づけない）。
  Date/Author: 2026-12-19 / Claude（計画作成時）
- Decision: ロールの制限は、開けるロールをすべて並べるミドルウェア1つで行う。「オーナーは何でも通す」特例をコードに持たない。
  Rationale: どの画面を誰に開いたかがルートから読め、表とそのまま突き合わせられる。
  Alternatives: Gate の `before` でオーナーを素通しする。
  Date/Author: 2026-12-19 / Claude（計画作成時）
- Decision: オーナーの入口は、エージェントのダッシュボードにする。
  Rationale: ロードマップの 008・011 が、オーナーとエージェントに同じ画面を割り当てている。
  Alternatives: オーナー専用のダッシュボード。M1 には出すものが無い。後で足すなら入口の定義の1行を変える。
  Date/Author: 2026-12-19 / Claude（計画作成時）
- Decision: ログインの後は、直前に開こうとした画面でなく、常にロールの入口へ送る。
  Rationale: 別のロールでログインし直したときに、いきなり 403 にならない。
  Alternatives: `redirect()->intended()`。通知のメールから画面を直接開く M3 で要れば、そのとき足す。
  Date/Author: 2026-12-19 / Claude（計画作成時）
- Decision: 「ログインしたままにする」は入れない。
  Rationale: M1 は公開しない。スマートフォンから1タップで記録する M2 で、どのロールに何日許すかを決めてから入れる。
  Alternatives: 今入れる。端末をなくしたときに止める手段が、まだ無い。
  Date/Author: 2026-12-19 / Claude（計画作成時）
- Decision: ロケールを `config/app.php` で `ja` に固定し、使うメッセージだけを `lang/ja/` に書く。`.env` では変えられなくする。
  Rationale: 画面は日本語だけ。`.env` に残すと、006 で作った `APP_LOCALE=en` の `.env` を持つ環境でテストの結果が変わる。
  Date/Author: 2026-12-19 / Claude（計画作成時）
- Decision: `local` ディスクの `serve` を `false` にする。
  Rationale: 雛形の既定では、使っていない `storage/{path}` の GET と PUT のルートが公開される（署名付き URL 用）。添付は権限を確かめるルートから配る設計なので、要らない。
  Date/Author: 2026-12-19 / Claude（計画作成時）

## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

着手の時点の `main` には、ExecPlan 006 の成果がある。使うもの:

- 雛形の `users` テーブル・`App\Models\User`・`UserFactory`（ロールは無い）と、`Test User` を1人作る `DatabaseSeeder`
- `routes/web.php` は `/`（`welcome` のビュー）だけ。ほかに Laravel の `/up`、Livewire の内部のルート、`storage/{path}` がある
- レイアウトは `<x-layouts::app>`。ログイン画面もこれに載せる
- テストは `tests/Feature`・`tests/Arch`・`tests/Browser`。`/` を見るのは `tests/Feature/ExampleTest.php` と `tests/Browser/TopPageTest.php`。ブラウザテストは最後に `Tests\Support\PageSmoke::assertClean()` を呼ぶ
- CI の `browser` のジョブには DB が無い。ログインのブラウザテストには要る

確かめたこと（laravel/framework 13.48.0・livewire/livewire 4.4.13 のソース。006 の `composer.lock` の版）:

- `SessionGuard` は、ログインのときにセッション ID を作り直す。照合には `Timebox` を使い、失敗の応答時間を揃える
- Livewire の更新の通信は、画面のルートとは別の URL へ POST される。画面のミドルウェアのうち、Livewire に登録したもの（標準の `auth` を含む）だけがもう一度かかる。**自作のロールの制限は、`Livewire::addPersistentMiddleware()` で登録しないと素通りする**
- Livewire の内部のルートの URL には、`APP_KEY` から作る接頭辞が付く。環境ごとに変わるので、表では接頭辞を揃えて照合する
- `RedirectIfAuthenticated`（`guest`）は、`home` という名前のルートがあればそこへ送る
- Laravel の CSRF の検査は、テストの実行中は働かない。応答でなく、ルートのミドルウェアに入っていることを見る

## Plan of Work

**U1 ロール。** `App\Enums\UserRole` を作る。`users` に `role` を足すマイグレーションを新しく作る。`User` でキャストし、`Fillable` には入れない。Factory に `owner()`・`agent()`・`engineer()`・`clientContact()` を足す。`DatabaseSeeder` の `Test User` は、ロールが無くて作れなくなるので消す（U5 で作り直す）。

**U2 ロールの制限と入口。** `EnsureUserHasRole` ミドルウェアは、ユーザーがいなければ認証の例外、ロールの指定が無ければ設定の誤りとして例外、合わなければ 403 にする。`AppServiceProvider` で Livewire に登録する。エージェント用・エンジニア用・クライアント担当者用の入口（見出しだけの仮のダッシュボード）を `auth` とこの制限の内側に置く。オーナーはエージェント用を使う。`resources/views/errors/403.blade.php` に、開けないことと `/` へのリンクを日本語で出す。

`tests/Support/RouteAccess.php` に、メソッドと URI の組ごとの「公開（理由付き）・未ログインだけ・ログインだけ・開けるロール」の表を1つ持ち、Laravel のルートの一覧と突き合わせる。見るのは、ルーターが別名・グループ・除外を解決した後のミドルウェア。`local` ディスクの `serve` も切る。

**U3 ログインとログアウト。** `GET /login`・`POST /login`・`POST /logout` と、名前が `home` の `/` を作る。ログインは Blade のフォームで送り、失敗は「人が決めること」3 の回答で制限する。成功したら `home` へ送り、`home` が `UserRole::homeRouteName()` の入口へ送る。登録の無いメールアドレスとパスワードの誤りには、同じ文を出す。ログアウトはセッションを破棄してログイン画面へ送る。仮のダッシュボードと 403 の画面に、ログアウトのボタンを置く。

`/` が案内のページでなくなるので `welcome.blade.php` を消す。`/` を見ていた2つのテストは、確かめる内容を減らさずに `/login` へ移す。

**U4 最初のオーナー。** `tulpa:create-owner` が名前・メールアドレス・パスワード（表示しない入力で2回）を聞き、検証してオーナーを作る。パスワードを引数やオプションでは受けない（シェルの履歴とプロセスの一覧に残るため）。パスワードの条件は `Password::defaults()` に置き、M3 も同じものを使う。`docs/setup/installation.md` に使い方を書く。

**U5 開発用のユーザー。** `DevelopmentUserSeeder` が、予約ドメイン `.test` のメールアドレスで4ロールを1人ずつ作る。`local`・`testing` 以外の環境では、何も作る前に例外で止まる。`DatabaseSeeder` から呼ぶ。何度実行しても4人のまま。`docs/setup/development.md` にログインの方法を書き、トップページとユーザーの記述を今の画面に合わせる。

**U6 ブラウザと CI。** 4ロールの通しをブラウザテストにする。`ci.yml` の `browser` のジョブに、`pest` のジョブと同じ形で MySQL 8.0 を足す。

## Concrete Steps

ワークツリーのルートで、Sail を起動してから実行する（初期化は `docs/setup/development.md`「ワークツリーの初期化」）。

    ./vendor/bin/sail artisan migrate
    ./vendor/bin/sail artisan db:seed              # U5 の後。4人ができる
    ./vendor/bin/sail npm run build                # ビューを変えたら実行し、public/build もコミットする
    bash scripts/verify.sh                         # 全スイート通過で終了コード 0

## Validation and Acceptance

`[U1]`〜`[U5]` は `bash scripts/verify.sh --suite laravel-pest` の中の恒久のテストで確かめ、終了コード 0 で合格とする。

- [U1] 4つの Factory の状態で作って読み直すと、`role` がそれぞれの `UserRole` になる
- [U1] ロールを付けない保存と、Enum に無い値の代入が例外になる。`User::fill()` に `role` を渡しても、ロールは変わらない
- [U2] エージェントとオーナーはエージェント用の入口、エンジニアとクライアント担当者はそれぞれの入口で 200 になる。ほかの組み合わせはすべて 403（4ロール×3つの入口の全組み合わせ。期待はルートの表から作る）
- [U2] 実際の全ルートとルートの表が一致する。次のルートを足したルーターを検査に渡すと、どれも違反として報告される: 表に無いもの、表にあって実物に無いもの、`auth` が無いもの、ロールの制限が無いもの、ロールが表と違うもの、`withoutMiddleware` で制限を外したもの、CSRF の検査を通らないアプリの POST
- [U2] ロールの制限は、未ログインなら認証の例外、ロールの指定が無ければ例外になり、どちらも画面を返さない
- [U2] エージェント用のルートに置いたテスト用の Livewire コンポーネントへ、エンジニアのセッションから更新を POST すると 403 になる。エージェントのセッションからなら 200
- [U3] 4ロールそれぞれが、正しいメールアドレスとパスワードで `POST /login` すると、`/` を経て自分の入口に着く。セッション ID はログインの前と変わる
- [U3] パスワードの誤りと登録の無いメールアドレスで、同じ日本語の文が出て、未ログインのまま
- [U3] 「人が決めること」3 が A のとき、5回失敗すると、正しいパスワードでも待つように日本語で出て、ログインできない。時計を1分進めるとログインできる。別のメールアドレスは巻き込まれない
- [U3] 未ログインで `/` と3つの入口を開くと `/login` へ送られる。ログイン済みで `/login` を開くと自分の入口に着く。ログアウトの後に入口を開くと `/login` へ送られる
- [U4] 正しい入力でコマンドを実行すると（環境が `production` のときも）終了コード 0 で、そのメールアドレスとパスワードで `POST /login` するとオーナーの入口に着く
- [U4] 次のどれでも、終了コードが非ゼロで、ユーザーが増えない: オーナーが既にいる（「人が決めること」2 が A のとき）、条件に合わないパスワード、2回の入力の不一致、形の違うメールアドレス、使用中のメールアドレス、`--no-interaction`
- [U5] `DatabaseSeeder` を2回実行しても4ロールが1人ずつで、`development.md` に書いたパスワードで全員がログインできる
- [U5] 環境が `production`・`staging`・空文字のとき、`DevelopmentUserSeeder` と `DatabaseSeeder` のどちらから実行しても例外になり、ユーザーは0人のまま
- [U6] `bash scripts/verify.sh --suite laravel-browser` が終了コード 0。4ロールそれぞれで「ログイン画面で入力 → 自分の入口の見出し → 範囲外の入口で 403 の画面 → ログアウト → 入口を開くとログイン画面」を通し、各画面で `PageSmoke::assertClean()` が通る
- [U6] `bash scripts/verify.sh` が全スイート通過で終了コード 0。PR の `browser` を含む CI の全チェックが成功する

## Idempotence and Recovery

マイグレーションは追加だけで、Seeder は何度実行しても同じ結果になる。テストは `testing` の DB を使い、テストごとに戻す。006 の Seeder の行が残る開発用 DB は作り直す（フックが止めたら人に頼む）。

再開するときは、この ExecPlan の作業ブランチのワークツリーで、`git status` が空なことと `./vendor/bin/sail ps` を確かめ、`Progress` の未完了の最初の単位から続ける。

## Artifacts and Notes

（実装中に重要な出力を書く）

## Interfaces and Dependencies

依存パッケージは足さない。

    enum UserRole: string                           // app/Enums
        case Owner / Agent / Engineer / ClientContact
        label(): string                             // 画面の表記
        homeRouteName(): string                     // ログイン後の入口

    EnsureUserHasRole                               // app/Http/Middleware
        static any(UserRole ...$roles): string      // ルートに書く指定を作る

    CreateFirstOwner                                // app/Actions
    CreateOwnerCommand                              // app/Console/Commands。tulpa:create-owner
    DevelopmentUserSeeder                           // database/seeders
    Tests\Support\RouteAccess                       // ルートの表と検査。後の ExecPlan はルートと同じ単位で行を足す

未確認: Pest のブラウザテストで、ログインのセッション（`phpunit.xml` の `SESSION_DRIVER=array`）がブラウザの通信をまたいで残るか。U6 の最初に確かめ、残らなければブラウザテストの中だけでドライバを変える。

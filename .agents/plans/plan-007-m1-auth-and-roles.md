# 4ロールがログインし、ロールの範囲の画面だけを開けるようにする

Status: done
Autonomy Level: B（実行＋報告）
Scope: `app/`（`Enums/UserRole.php`・`Models/User.php`・`Http/`・`Actions/`・`Console/Commands/`・`Providers/AppServiceProvider.php`）・`bootstrap/app.php`・`config/app.php`（ロケールだけ）・`config/filesystems.php`（`serve` だけ）・`.env.example`（ロケールの行だけ）・`lang/ja/`・`lang/ja.json`・`database/`（`users.role` のマイグレーション・Factory・Seeder）・`routes/web.php`・`resources/views/`・`public/build`・`tests/`・`.github/workflows/ci.yml`（`browser` のジョブに DB を足すだけ）・`docs/setup/development.md`（開発用ユーザー）・`docs/setup/installation.md`（最初のオーナーの作り方）
Excluded: `Scope Boundary` の「やらないこと」、`docs/` の設計書と要件（触るのは作成と了承の PR だけで、実行中は触らない）、`AGENTS.md`、`.agents/`（この ExecPlan の記録を除く）、`.claude/`、`scripts/`
レビュー強度: 厳格 — 認証・認可・権限境界を作り、既存のテーブルと CI を変えるため
Milestone: M1
Depends On: 006
Approved: 2026-12-20 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

オーナー・エージェント・エンジニア・クライアント担当者が、同じログイン画面からメールアドレスとパスワードでログインし、自分のロールの入口（仮のダッシュボード）へ着く。ロールの範囲外の画面は 403、未ログインならログイン画面になる。

本番の最初のオーナーは Artisan コマンドで、開発用の4ロールのユーザーは Seeder で作る。

全ルートの「誰が開けるか」を1つの表で持ち、表に無いルートや、表と違う制限のルートがあるとテストが落ちる。後の ExecPlan が画面を足すときの権限の決め忘れを止める。

## Source Documents

- `docs/architecture/access-control-and-roles.md`「3. ロール別アクセス境界」「4. 主要データごとの閲覧・操作原則」（ロールと範囲の正本）、「6.1」（ロールを増やさない）、「6.4」（拒否の応答）、「6.5」（最初のオーナーと M1 のユーザー）、「6.6」（認証の方針）
- `docs/requirements.md`「3. ユーザーと権限」「6.1 技術スタック一覧」の認証の行、「6.5.3 セキュリティ」（Laravel 標準のハッシュ）
- `docs/architecture/data-model.md`「3.1 ユーザー系」「7.1 Enum を優先する」（ロールは `User` に Enum で持つ）、`docs/architecture/ui-and-screen-design.md`「3. ロール別の主要画面」（入口はダッシュボード）
- `docs/architecture/hosting-and-operations-constraints.md`「2.2.1」「3.2」「3.3」: ログインは通信の少ない Blade のフォーム、回数制限は `file` のキャッシュで動く、ファイルは権限確認を通して配る
- `docs/architecture/open-questions.md`（下の `Open Questions Check`）
- `docs/architecture/mvp-implementation-roadmap.md`「4.1 M1」と「4.1.1」の 008〜011 の概要。007 の概要の「詳細化のときに満たす条件」は U2〜U5 に反映した
- `AGENTS.md`「設計原則」「コーディング規約」、`tests/Arch/ArchitectureTest.php`（クラスの置き場と名前）、ExecPlan 006 の `Outcomes & Retrospective`

## 人が決めること

すべて決定済み（2026-12-19。`Decision Log`）。規則の正本は `access-control-and-roles.md` の 3・6.5・6.6。

## Scope Boundary

やることは `Plan of Work` のとおり。やらないこと:

- 登録・招待・パスワード再設定（M3）。二要素認証（要件に無い）。ログイン状態の長期保持（`Decision Log`）
- モデル単位の認可（Policy）と「他人のデータは 404」の適用。業務モデルと一緒に 009 以降で作る
- アカウントの無効化。`ClientContact` の属性なので 010 以降で扱う
- 本番品質のレイアウト・UI 部品・ナビゲーション（008）。ここの画面は仮のもの
- `Engineer` や `ClientContact` の行を伴うユーザー（009・010）。ここの Factory と Seeder は `User` だけを作る

## Open Questions Check

`open-questions.md` に `未解決` は無い。関わる `解消済み` の決定に従う: 7.1（パスワード再設定の時期）、7.2（拒否の応答）、7.7（ユーザーの作り方）、7.9〜7.12（下の `Decision Log` の4件）。

## Terminology Check

ロールの値は `access-control-and-roles.md`「2. 基本方針」、画面の表記は `requirements.md`「3.1 ユーザー種別」のとおり。「入口」はログイン後に着く画面、「ルートの表」は `tests/Support/RouteAccess.php` が持つ一覧を指す。

## Design Priority

`AGENTS.md -> docs/requirements.md -> access-control-and-roles.md -> ほかの設計書 -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が決めてよいこと: 名前、画面の文言、テストの分け方、`Interfaces and Dependencies` の形の細部。

止めて人に渡す条件:

- ロールの範囲・拒否の応答を、設計書と違う形にしないと進めないとき
- 共有ホスティングで動かない仕組みが要ると分かったとき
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

- [x] U1: （2026-12-19 22:49 JST）`User` にロールを持たせ、ロールごとの Factory の状態を作った。`UserRole`・`users.role`（既定値なし）・4つの Factory の状態を足し、`Test User` を消した。`homeRouteName()` は入口と一緒に U2 で足す。検証: `scripts/verify.sh` 全スイート通過（f6a08d4、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2）。
- [x] U2: （2026-12-19 23:35 JST）ロールの制限と3つの入口を作り、全ルートを表と照合するテストを入れた。入口は `/agent`（エージェントとオーナー）・`/engineer`・`/client`。Livewire の更新にもロールの制限をかけ、`local` の `serve` を切った。検証: `scripts/verify.sh` 全スイート通過（11819c8、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。U3 で反映）。
- [x] U3: （2026-12-20 03:20 JST）ログイン・ログアウトと、ロールの入口への振り分けを作った。メールアドレスは 0x21〜0x7E だけを通し（タブの拒否も確かめた）、5回目の失敗から1分待たせ、訳の書き漏れを本番以外で例外にした。検証: `scripts/verify.sh` 全スイート通過（33c15c3、dirty: false）。レビュー: 1回目 不合格（修正必須1: 待ちの起点）、2回目 不合格（修正必須1: `lang/ja.json` が Scope の外 → 再了承）、3回目 合格（修正必須0・推奨2）。
- [x] U4: （2026-12-20 04:37 JST）最初のオーナーを作る `tulpa:create-owner` を作った。パスワードは表示しない入力で2回聞き、`Password::defaults()`（12文字以上・72バイト以下）で検査し、ハッシュにしてから保存する。`handle()` のパスワードの引数は `#[SensitiveParameter]`。同時実行のロックは持たない（Decision Log）。`installation.md` に本番の `APP_ENV`・`APP_DEBUG`、`db:seed` を実行しないこと、パイプで渡さないことを書いた。検証: `scripts/verify.sh` 全スイート通過（c6546ae、dirty: false）。レビュー: 1回目 不合格（修正必須1: 例外のトレースにパスワード。推奨4）、2回目 不合格（修正必須1: `setAttribute` の枠に平文。推奨2）、3回目 合格（修正必須0・推奨0）。
- [x] U5: （2026-12-20 04:56 JST）`DevelopmentUserSeeder` を作った。`tulpa.test` の4人（パスワードは `password`）を `firstOrNew` で作り、ロールは属性へ代入する。`local`・`testing` 以外では何も作る前に例外。`development.md` に4人の表とログインの方法を書き、表と Seeder の定数の食い違いをテストで止める。検証: `scripts/verify.sh` 全スイート通過（9c41762、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2: 既存の行の上書きを守るテストが無い、`email_verified_at` は受け入れ条件に無い。どちらも開発用のデータの細部で、受け入れ条件に関わらないので見送った）。
- [x] U6: （2026-12-20 05:21 JST）4ロールの通し（ログイン → 自分の入口 → 範囲外の入口で 403 の画面 → ログアウト → 入口でログイン画面）を `tests/Browser/RoleJourneyTest.php` にし、各画面で `PageSmoke::assertClean()` を通した。CI の `browser` のジョブに MySQL 8.0 を足した。検証: `scripts/verify.sh` 全スイート通過（56d2387、dirty: false）。PR の CI は6チェックすべて成功。レビュー: 1回目 合格（修正必須0・推奨2: `forgetMemory()` が効かなくなっても通る、同じ2行が `SessionClient` と重複。どちらも受け入れ条件の外なので見送った）。

## Surprises & Discoveries

- 「未確認」の答え: Pest のブラウザ用サーバはテストと同じプロセスで同じカーネルを使う。`RefreshDatabase` のトランザクションの中のユーザーでログインでき、`array` のセッションも通信をまたいで残る。ただし認証のガードとセッションのオブジェクトもメモリのまま持ち越されるので、そのままではクッキーが壊れていても通る。段階の間で `forgetGuards()` と `session.store` の `flush()` を呼んで、クッキーで運ばれることを確かめる（U6。レビューの探針で2行とも要ると確認）。
- `db:seed`（テストの `$this->seed()` も）は Seeder を `Model::unguarded()` の中で実行するので、Seeder の中では `create(['role' => …])` が通る。U5 の Seeder はロールを Factory の状態か属性への代入で付け、レビューで確かめる（U1 のレビュー）。

## Decision Log

- Decision: ログインの失敗を数えるキーは、メールアドレスと IP の SHA-256 にする。順番待ちの時間切れは、秒数を言わない文（`auth.busy`）で断る。
  Rationale: `RateLimiter` はキーの `&` や引用符を変換して縮め、`a&b@…` と `aab@…` を同じ回数に数えるので、別のアドレスを巻き込まない条件が崩れていた。時間切れの3秒はすでに待った時間で、残り時間ではない（どちらも CodeRabbit の指摘。独立レビューが事実と確認）。
  Alternatives: `&` などを含むアドレスを検査で断る（正しいアドレスを使えなくする）。
  Date/Author: 2026-12-20 / AI
- Decision: ログインの「待ちの確認・照合・回数の加算」を、同じメールアドレスと IP の組では1件ずつ行う（`Cache::lock()`。順番を3秒まで待ち、来なければ照合せずに断る）。下の「`file` キャッシュでは同時の失敗が数え漏れる件は直さない」を取り消す。
  Rationale: 見送りの理由が2つとも誤りだった（PR 全体の独立レビューの修正必須）。実測では同時60件で最大19回照合され、上限は5回でなく同時に動くワーカーの数で決まる。原因は加算の取りこぼしだけでなく、確認から加算までのあいだに別の要求の照合が入ること。既定の `file` ストアの排他で足り、`config/cache.php` は変えないので `Scope` の中。設計書 6.6 の「5回失敗したら1分待たせる」を守る。
  Alternatives: 原子的な増分を持つストアに替える（確認と加算のあいだの照合は防げない）。順番を待たずにすぐ断る（二重送信した本人が断られやすい）。
  Date/Author: 2026-12-20 / AI
- Decision: CodeRabbit の指摘3件（PR #27）のうち、メールアドレスを配列で送るとログイン画面が 500 になる件と、403 の画面の戻りのリンクがダークモードで読みにくい件を直す。`file` キャッシュでは同時の失敗が数え漏れる件は直さない。
  Rationale: 数え漏れは、同時に送ったときに5回を少し超えて試せるだけで、待たせる仕組み自体は効く（U3 のレビューでも把握していた）。直すには原子的な増分を持つキャッシュのストアか排他が要り、`config/cache.php` と本番のキャッシュの選び方（共有ホスティングの制約）に触るので、この ExecPlan の `Scope` の外。残課題に回す。
  Alternatives: 失敗の回数を DB に持つ（`Scope` の外、設計書で決めること）。
  Date/Author: 2026-12-20 / AI
- Decision: Codex の指摘（ログイン画面の外側の余白と、`alert`・`input`・`btn` を Blade コンポーネントへ）のうち、外側の余白（`mb-6`）だけを直す。見出しとフォームを縦の並びの `gap-6` で空ける。UI 部品への切り出しは ExecPlan 008 に回す。
  Rationale: 外側の余白は AGENTS.md の規約に反する。共通の UI 部品とレイアウト用コンポーネントは ExecPlan 008 の範囲（`mvp-implementation-roadmap.md`「008」）で、ログイン画面は 008 で作り直す仮の画面とビューの冒頭に書いてある。部品を今作ると 008 と二重になる。
  Date/Author: 2026-12-20 / AI
- Decision: `tulpa:create-owner` は、同時実行のロックを持たない。オーナーの有無は、コマンドの事前と作成の直前に確かめる。使用中のメールアドレスは、一意制約の例外を検査の誤りに置き換える1か所で止める。
  Rationale: 受け入れ条件に同時実行は無く、端末から手で1回打つコマンド。`GET_LOCK` は MySQL 系に縛り、例外の経路（パスワードがトレースに残る、U4 の1回目のレビューの修正必須）を増やしていた。消すと約半分になる。同時に2回実行するとオーナーが2人できうる。
  Alternatives: `GET_LOCK` とトランザクション（最初の実装）、`Cache::lock()`（プロセスが落ちると TTL まで残る）。
  Date/Author: 2026-12-20 / AI
- Decision: 同じ単位が3回不合格なら、実装役を Fable に替えて、もう3回まで回してよい。そのときは指摘を継ぎ足して直さず、まず受け入れ条件からその単位の作りを見直す。
  Rationale: メンテナの指示（2026-12-20、統括役のセッション）。やり直しが続くのは場当たりの直しが積み重なっている恐れがあるため。
  Date/Author: 2026-12-20 / メンテナ（転記: Claude）
- Decision: `Scope` の再了承（`lang/ja.json`）は、`paused`・`human — 再了承` を経ずに `in_progress` のまま記録した。
  Rationale: メンテナがセッションの中でその場で答えたため、止めて待つ時間が無かった。結果の状態は手順どおりと同じ（U3 の3回目のレビューの推奨で記録）。
  Date/Author: 2026-12-20 / AI
- Decision: メンテナが `Scope` に `lang/ja.json` を足すことを再了承した。`Approved` を `2026-12-20 yamamoto` にした（AI がメンテナの指示を転記）。指示の転記: https://github.com/yama/tulpa/pull/27#issuecomment-7871695957
  Rationale: U3 で訳の書き漏れを本番以外で例外にした。入力の誤りのまとめの文とエラー画面の見出しは JSON の訳にしか置けず、`lang/ja/` の外だった（U3 の2回目のレビューの修正必須）。
  Alternatives: `lang/` 全体を足す（範囲が広い）。足さずに、書き漏れを例外にする仕組みをやめる。
  Date/Author: 2026-12-20 / メンテナ（転記: Claude）
- Decision: ログインの失敗は、最初の失敗から60秒の間に数え、5回目に達したら、その時点から60秒待たせる（別のキーのロック）。
  Rationale: 設計書 6.6 は「5回失敗したら1分待たせる」で、数える期間を決めていない。Laravel の `RateLimiter` の既定の窓（最初の失敗から）では、5回目が窓の終わりだと待ちがほぼ0秒になった（U3 の1回目のレビュー）。60秒あたり4回までは待たずに試せる。
  Alternatives: 数える期間を長くする（別の定数が要り、設計書で決めること）。
  Date/Author: 2026-12-20 / AI
- Decision: 訳の無いキーは、`APP_ENV=production` 以外（ステージングを含む）で例外にする。`fallback_locale` は `ja`。`validation.custom`・`validation.values` だけは、検査の規則が上書きの有無を探すキーなので例外にしない。
  Rationale: 英語の文が画面に黙って混ざるのを、注意書きでなくテストで止める。後の単位と ExecPlan は、`Password` 規則の文・`pagination.*`・Livewire の `#[Validate(as: …)]` などを使うときに訳を足す。
  Alternatives: `fallback_locale` を `en` にして英語で出す（書き漏れに気づけない）。
  Date/Author: 2026-12-20 / AI
- Decision: 入口は `/agent`（`agent.dashboard`）・`/engineer`（`engineer.dashboard`）・`/client`（`client.dashboard`）。Livewire の `update`・`upload-file`・`preview-file` は表で「公開（理由付き）」にする。
  Rationale: `update` には画面のルートの `auth` とロールの制限が persistent middleware でもう一度かかり、その登録を検査が確かめる。`upload-file`・`preview-file` は署名付き URL でなければ 401 になる。署名はユーザーに結び付かないので、`WithFileUploads` を使う ExecPlan で `auth` を足すかを決める。
  Alternatives: 3つに `auth` を付ける。Livewire が足すルートのミドルウェアを変えることになり、設定の差し替えが要る。
  Date/Author: 2026-12-19 / AI
- Decision: メンテナがこの ExecPlan の着手を了承した。あわせて、オーナーの入口をエージェントと同じダッシュボードにすること、メールアドレスを ASCII に限ることが確定した。`Approved` を `2026-12-19 yamamoto`、`Next Actor` を `AI` にした（AI がメンテナの指示を転記）。
  Rationale: メンテナの指示（2026-12-19、統括役のセッションでの選択で「了承してマージ」と「ASCII に限る」を選んだ）。
  Date/Author: 2026-12-19 / メンテナ（転記: Claude）
- Decision: 本人用の画面、オーナーを作るコマンド、失敗の制限、パスワードの条件は、`open-questions.md` 7.9〜7.12 のとおり。
  Rationale: メンテナが4件とも推奨の案を選んだ（同じセッションでの選択）。
  Date/Author: 2026-12-19 / メンテナ（転記: Claude）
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
  Rationale: 了承で確定した（`access-control-and-roles.md` 3.1）。ロードマップの 008・011 は、オーナーとエージェントに同じ画面を割り当てている。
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

達成（全単位の受け入れ条件を満たした。各単位の検証とレビューは `Progress`）:
- 4ロール（オーナー・エージェント・エンジニア・クライアント担当者）が同じ `/login` からログインし、自分の入口（`/agent`・`/engineer`・`/client`）へ着く。範囲外は 403、未ログインはログイン画面。ブラウザテストで4ロールを通し、CI の `browser` も MySQL 8.0 で動く。
- 全ルートの「誰が開けるか」を `tests/Support/RouteAccess.php` の表で持ち、表に無いルートや制限の違うルートはテストが落ちる。
- ログインは5回目の失敗から1分待たせる。メールアドレスは 0x21〜0x7E に限る。
- 最初のオーナーは `tulpa:create-owner`（パスワードは表示しない入力で2回、12文字以上・72バイト以下、トレースとログに残さない）。開発用の4人は `DevelopmentUserSeeder`（`local`・`testing` だけ）。
- 訳の書き漏れは本番以外で例外になる。

残課題（後の ExecPlan と設計書へ）:
- 停止したクライアント担当者のログインを拒む規則（ExecPlan 010）。セッションの寿命と端末を失くしたときの扱い（M2）。ログインの失敗を数える期間（今は60秒。設計書 6.6 が期間を決めていない）。
- 同時に `tulpa:create-owner` を2回実行するとオーナーが2人できうる（Decision Log。AI の判断）。
- NUL を含むパスワードは日本語の理由でなく例外で断る。M3 の画面では 500 になるので、そこで `Password::defaults()` に拒否を足すか決める。
- 訳の書き漏れの例外は、同じプロセスで1回投げた後は止まる（M2 の長く動くワーカーで効く）。`pagination.*`・Livewire の `#[Validate(as: …)]` を使うときは訳を足す。
- 見送った推奨: U5（既存の行の上書きを守るテスト、`email_verified_at`）、U6（`forgetMemory()` の効きを確かめる対照、`SessionClient` との重複）。

学び:
- 受け入れ条件に無い仕組み（U4 の `GET_LOCK`）は、例外の経路と検査を増やし、レビューの指摘を呼んだ。消すと半分になり、指摘も止まった。直しを継ぎ足す前に、受け入れ条件から作りを見直す（Decision Log のメンテナの指示）。
- Sail の php.ini は例外の引数をトレースに残さないので、共有ホスティングの既定で起きる漏れがテストで見えなかった。秘密の値を扱う所は `ini_set` で既定に戻して確かめる。
- 「少し超えるだけ」「`Scope` の外」という見送りの理由を、測らず、直し方も試さずに書き、両方とも誤りだった。見送るときは、影響を測り、範囲の中で直せないかを試してから書く。
- Pest のブラウザ用サーバはテストと同じプロセスで動き、ログインの状態がメモリで運ばれる。段階の間でガードとセッションを捨てないと、クッキーを確かめたことにならない。

## Context and Orientation

着手の時点の `main` には、ExecPlan 006 の成果がある。使うもの:

- 雛形の `users` テーブル・`App\Models\User`・`UserFactory`（ロールは無い）と、`Test User` を1人作る `DatabaseSeeder`
- `routes/web.php` は `/`（`welcome` のビュー）だけ。ほかに Laravel の `/up`、Livewire の内部のルート、`storage/{path}` がある
- レイアウトは `<x-layouts::app>`。ログイン画面もこれに載せる
- テストは `tests/Feature`・`tests/Arch`・`tests/Browser`。`/` を見るのは `tests/Feature/ExampleTest.php` と `tests/Browser/TopPageTest.php`。ブラウザテストは最後に `Tests\Support\PageSmoke::assertClean()` を呼ぶ
- CI の `browser` のジョブには DB が無い。ログインのブラウザテストには要る

確かめたこと（laravel/framework 13.48.0・livewire/livewire 4.4.13 のソース。006 の `composer.lock` の版）:

- `users.email` の照合順序（`utf8mb4_unicode_ci`）は、0x21〜0x7E の中では大文字小文字だけを同一視する。制御文字は無いものとして扱い、末尾の空白とアクセント記号も区別しない（MySQL 8.0.46 と MariaDB 10.6.28 で実測）。`TrimStrings` は前後の空白を除くだけで、途中の制御文字は残る
- Livewire の更新の通信は、画面のルートとは別の URL へ POST される。画面のミドルウェアのうち、Livewire に登録したもの（標準の `auth` を含む）だけがもう一度かかる。自作のロールの制限は、`Livewire::addPersistentMiddleware()` で登録しないと素通りする
- Livewire の内部のルートの URL には、`APP_KEY` から作る接頭辞が付く。環境ごとに変わるので、表では接頭辞を揃えて照合する
- `RedirectIfAuthenticated`（`guest`）は、既定では名前が `dashboard` のルート、次に `home` へ送る。後で足すルートに左右されないよう、`bootstrap/app.php` の `redirectUsersTo()` で `home` を明示する
- Laravel の CSRF の検査は、テストの実行中は働かない。応答でなく、ルートのミドルウェアに入っていることを見る

## Plan of Work

**U1 ロール。** `App\Enums\UserRole` を作る。`users` に `role` を足すマイグレーションを新しく作る。`User` でキャストし、`Fillable` には入れない。Factory に `owner()`・`agent()`・`engineer()`・`clientContact()` を足す。`DatabaseSeeder` の `Test User` は、ロールが無くて作れなくなるので消す（U5 で作り直す）。

**U2 ロールの制限と入口。** `EnsureUserHasRole` ミドルウェアは、ユーザーがいなければ認証の例外、ロールの指定が無ければ設定の誤りとして例外、合わなければ 403 にする。`AppServiceProvider` で Livewire に登録する。エージェント用・エンジニア用・クライアント担当者用の入口（見出しだけの仮のダッシュボード）を `auth` とこの制限の内側に置く。オーナーはエージェント用を使う。`resources/views/errors/403.blade.php` に、開けないことと `/` へのリンクを日本語で出す。

`tests/Support/RouteAccess.php` に、メソッドと URI の組ごとの「公開（理由付き）・未ログインだけ・ログインだけ・開けるロール」の表を1つ持ち、Laravel のルートの一覧と突き合わせる。見るのは、ルーターが別名・グループ・除外を解決した後のミドルウェア。`local` ディスクの `serve` も切る。

**U3 ログインとログアウト。** `GET /login`・`POST /login`・`POST /logout` と、名前が `home` の `/` を作る。ログインは Blade のフォームで送り、メールアドレスの検査は `User::emailRules()` の1か所に置き、形に加えて、空白と制御文字を除く ASCII（0x21〜0x7E）だけを通す。通らない入力は照合の前に拒否する。失敗の回数は、小文字に揃えたメールアドレスと IP の組で数える。登録の有無で、文言と回数を変えない。成功したら `home` へ送り、`home` が `UserRole::homeRouteName()` の入口へ送る。ログアウトはセッションを破棄してログイン画面へ送る。ログアウトのボタンは、入口と 403 の画面に置く。

`/` が案内のページでなくなるので `welcome.blade.php` を消す。`/` を見ていた2つのテストは、確かめる内容を減らさずに `/login` へ移す。

**U4 最初のオーナー。** `tulpa:create-owner` が名前・メールアドレス・パスワード（表示しない入力で2回）を聞き、検証してオーナーを作る。メールアドレスは `User::emailRules()` で検査する。パスワードを引数やオプションでは受けない（シェルの履歴とプロセスの一覧に残るため）。パスワードの条件は `Password::defaults()` に置き、M3 も同じものを使う。上限は文字数でなくバイト数で見る。`docs/setup/installation.md` に使い方と、本番は `APP_ENV=production` にすること・`db:seed` を実行しないことを書く。

**U5 開発用のユーザー。** `DevelopmentUserSeeder` が、予約ドメイン `.test` のメールアドレスで4ロールを1人ずつ作る。`local`・`testing` 以外の環境では、何も作る前に例外で止まる。`DatabaseSeeder` から呼ぶ。何度実行しても4人のまま。`docs/setup/development.md` にログインの方法を書き、トップページとユーザーの記述を今の画面に合わせる。

**U6 ブラウザと CI。** 4ロールの通しをブラウザテストにする。`ci.yml` の `browser` のジョブに、`pest` のジョブと同じ形で MySQL 8.0 を足す。

## Concrete Steps

初期化は `docs/setup/development.md`「ワークツリーの初期化」。

    ./vendor/bin/sail artisan migrate
    ./vendor/bin/sail artisan db:seed              # U5 の後。4人ができる
    ./vendor/bin/sail npm run build                # ビューを変えたら実行し、public/build もコミットする
    bash scripts/verify.sh                         # 全スイート通過で終了コード 0

## Validation and Acceptance

`[U1]`〜`[U5]` は `bash scripts/verify.sh --suite laravel-pest` の中の恒久のテストで確かめ、終了コード 0 で合格とする。

- [U1] 4つの Factory の状態で作って読み直すと、`role` がそれぞれの `UserRole` になる
- [U1] ロールを付けない保存と、Enum に無い値の代入が例外になる。`User::fill()` に `role` を渡しても、ロールは変わらない
- [U2] エージェントとオーナーはエージェント用の入口、エンジニアとクライアント担当者はそれぞれの入口で 200 になる。ほかの組み合わせはすべて 403（4ロール×3つの入口の全組み合わせ。期待はルートの表から作る）
- [U2] 実際の全ルートとルートの表が一致する。次のルートを足したルーターを検査に渡すと、どれも違反として報告される: 表に無いもの、表にあって実物に無いもの、`auth` が無いもの、ロールの制限が無いもの、ロールが表と違うもの、`withoutMiddleware` で制限を外したもの、CSRF の検査を通らないアプリの POST。CSRF の除外の一覧に1件でも足した設定も違反になる（既定は空）
- [U2] ロールの制限は、未ログインなら認証の例外、ロールの指定が無ければ例外になり、どちらも画面を返さない
- [U2] エージェント用のルートに置いたテスト用の Livewire コンポーネントへ、エンジニアのセッションから更新を POST すると 403 になる。エージェントのセッションからなら 200
- [U3] 4ロールそれぞれが、正しいメールアドレスとパスワードで `POST /login` すると、`/` を経て自分の入口に着く。セッション ID はログインの前と変わる
- [U3] パスワードの誤りと登録の無いメールアドレスで、同じ日本語の文が出て、未ログインのまま
- [U3] 5回失敗すると、正しいパスワードでも待つように日本語で出て、ログインできない。時計を1分進めるとログインできる。別のメールアドレスは巻き込まれない。大文字の綴りは同じ回数に数える。登録の無いアドレスも同じ回数と文言で止まる
- [U3] `ówner@…` と、途中に制御文字（0x01）や空白のあるアドレスは、`owner@…` の正しいパスワードを付けても照合の前に拒否され、ログインできない
- [U3] 未ログインで `/` と3つの入口を開くと `/login` へ送られる。ログイン済みで `/login` を開くと自分の入口に着く。ログアウトするとセッション ID が変わり、その後に入口を開くと `/login` へ送られる
- [U4] 正しい入力でコマンドを実行すると（環境が `production` のときも）終了コード 0 で、そのメールアドレスとパスワードで `POST /login` するとオーナーの入口に着く
- [U4] 次のどれでも、終了コードが非ゼロで、ユーザーが増えない: オーナーが既にいる、11文字のパスワード、12文字以上で72バイトを超えるパスワード（例: ひらがな25文字）、2回の入力の不一致、形の違うメールアドレス、ASCII でないメールアドレス、途中に制御文字のあるメールアドレス、使用中のメールアドレス、`--no-interaction`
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

依存パッケージ: なし（`Decision Log`）。

    User::emailRules(): array                       // app/Models。ログインとコマンドが使う検査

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

未確認: Pest のブラウザテストで、ログインのセッション（`phpunit.xml` の `SESSION_DRIVER=array`）がブラウザの通信をまたいで残るか。ブラウザテストのサーバとテストが、同じ DB のトランザクションを見るか。U6 の最初に確かめ、だめならブラウザテストの中だけで、セッションのドライバと DB の戻し方を変える。

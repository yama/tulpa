# 稼働報告の差戻しに、スマホのプッシュ通知で気づけるようにする

Status: done
Autonomy Level: B（実行＋報告）
Scope: `.env.example`・`app/Actions/`・`app/Console/Commands/`・`app/Enums/`・`app/Exceptions/`・`app/Http/Controllers/Agent/WorkReportReturnController.php`・`app/Http/Controllers/Auth/LoginController.php`・`app/Http/Controllers/Client/WorkReportReturnController.php`・`app/Http/Controllers/Engineer/`・`app/Http/Requests/`・`app/Models/PushSubscription.php`・`app/Services/`・`app/View/`・`composer.json`・`composer.lock`・`config/web_push.php`・`database/factories/`・`database/migrations/`・`docs/setup/installation.md`・`lang/`・`public/build/`・`public/push-worker.js`・`resources/views/`・`routes/web.php`・`tests/`
Excluded: `app/Actions/CreateFirstOwner.php`・`app/Actions/ReturnWorkReport.php`・`app/Actions/WorkReportRules.php`・`app/Console/Commands/CreateOwnerCommand.php`・`app/Enums/UserRole.php`・`app/Http/Controllers/Auth/PasswordResetController.php`・`app/Http/Middleware/`・`app/Http/Requests/LoginRequest.php`・`app/Models/User.php`・`app/Policies/`・`app/Providers/`・`app/Services/LinkIssuance.php`・`bootstrap/`・`config/auth.php`・`config/session.php`・`public/app-icons/`・`resources/views/agent/`・`resources/views/client/`・`tests/Feature/UserRoleTest.php`
レビュー強度: 厳格 — ログインとログアウトの処理、パスワードの再設定に、端末の登録を消す手を足すため（`.agents/PLANS.md`「レビュー強度」の厳格の、認証の仕組み。理由は `Decision Log`）
Milestone: M3
Depends On: 017, 027, 032
Approved: 2026-12-31 AI（PoCの自走）
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

エンジニアが「プロフィール」で通知を受け取ると選ぶと、稼働報告が差し戻されたとき、その端末に「差戻しがあります」と通知が出る。押すとホームが開き、差し戻された稼働報告へ進める。受け取るのをやめるのも同じ画面でできる。

今は、本人が Tulpa を開いてホームを見たときだけ気づく。通知は補助で、使わなくても今までどおり動く。導入する人が鍵を作るまで、画面には何も出ない。

確かめ方: 開発環境で、偽の配信先を使うテストが、受け取る・差し戻す・やめる・ログアウトするまでを通す。本物の通知が出るかは、HTTPS の環境と実際の端末で人が見る（`Artifacts and Notes`）。

## Source Documents

- `AGENTS.md`、`docs/requirements.md`「4.1.4」「6.1」「6.2」「8.3」（差戻しの通知を優先すること、iPhone の条件、追加の案内）
- `docs/architecture/access-control-and-roles.md`「6.4」「6.6」「6.9」「6.14」「6.19」
- `docs/architecture/open-questions.md`「2.12」「2.13」「2.15」「2.24」「7.24」「7.26」「7.33」
- `docs/architecture/hosting-and-operations-constraints.md`「2.3」「3.4」「4.2」
- `docs/architecture/ui-and-screen-design.md`「3.1」「5.4」、`docs/architecture/data-model.md`「3.1」
- `docs/architecture/workflows/work-record-and-report-design.md`「5.3」「5.5」（差戻し）
- `docs/notes/legal-guardrails-for-outsourcing.md`「3.4」（通知の主語と文）
- ExecPlan 017・027・032 の `Outcomes & Retrospective` と `Interfaces and Dependencies`

## Scope Boundary

作るのは、鍵を作るコマンドと設定、端末の登録と停止、ログアウトなどでの登録の片付け、差戻しの後の送信、Service Worker、導入の手順。

やらないこと:

- 差戻しの規則と、できる人を変えること。ホームの表示を変えること
- エンジニアのほかへの通知。差戻しのほかの出来事の通知。メールで知らせること
- 自動の再試行、通知の履歴の画面、差し戻した人へ届いたかを見せること
- オフラインの画面、画面や業務のデータのキャッシュ
- ログインの続く長さを変えること（7.24）
- Firefox と Windows の Edge が使う配信サービスへ送ること（7.33 で認められたのは Google と Apple）

`Excluded` の理由: 差戻しの操作は外から呼ぶだけにする。Middleware・Provider・`bootstrap/`・認証の設定・`User` は、この計画では変えずに済む。最初のオーナーを作る操作とコマンド、`UserRole` は、認証・ロールの守りのパスで、同じディレクトリに物を足すだけのこの計画では触らない。`resources/views/auth/` は、ログアウトの後の片付けで使うので外さない。

## Open Questions Check

- 7.33（`解消済み`）: 変えない
- 2.24（`仮決め`）: この計画で足した。このまま進め、画面ができたら人に確かめてもらう
- 2.12・2.13・2.15（`仮決め`）: 本番以外で外へ送らないこと、画面をキャッシュしないこと、`http://` の本番の扱い。そのまま当てはめる
- 7.24・7.26（`解消済み`）: ログインは無操作120分、本番は HTTPS。変えない
- 判断待ちは無い

## Terminology Check

`AGENTS.md` の用語と衝突しない。画面では「差戻しの通知」「この端末」「受け取る」「受け取るのをやめる」を使う。「この端末」は、ブラウザ1つか、ホーム画面に追加したアプリ1つを指す（同じスマホの Safari とアプリは別）。コードでは `PushSubscription`。通知と画面に、対応を急がせる文を入れない。

## Design Priority

`AGENTS.md` → `docs/requirements.md` → 上の設計書 → この ExecPlan。例外なし。

## Autonomy and Stop Conditions

AI が決めてよいこと: クラスの分け方と名前、列の名前と型、画面の文と配置、クッキーの名前、ログの項目の名前、JavaScript の書き方、テストの分け方。どれも「6.19」の範囲。

止めて人に渡す条件:

- 本物の配信サービスへの通信が要る（ブラウザの購読を含む。テストは偽の配信先と、差し替えたブラウザの API だけを使う）
- `minishlink/web-push` のほかに、直接足すパッケージが要る。または `Interfaces and Dependencies` の一覧に無い間接の依存が入る
- `composer audit` が、足したパッケージの脆弱性を報告する
- 6.19・2.24・7.33 と違う形が要る（`docs/architecture/` は `Scope` の外。直しは別の PR にし、それを待たない単位を先に進める）
- `Excluded` のファイルか、CI の設定を変える必要が出た
- `Quality Gates and Review` の一覧に無いテストの期待を変える必要が出た
- Cron かキューのワーカーが要る
- 検証とレビューのループが3回で収束しない

## Quality Gates and Review

単位ごとと完了時に `bash scripts/verify.sh` を全スイートで通す（合否の見方は `execplan-run`）。関連テストは MariaDB 10.6 でも通す。完了の前に、CI と同じ PHP の値で pest を1回流す（`Concrete Steps`）。

前からのテストで期待を変えてよいのは、次だけ:

| ファイル | テスト | 単位 | 変わるもの |
|---|---|---|---|
| `tests/Browser/HomeScreenInstallTest.php` | 「ビューに Service Worker を登録するコードが無い」 | U2・U3 | 「登録するのは通知の設定の部品だけ」に変える。U3 で、ログアウトの後に購読を解く部品が `serviceWorker` を読むことも許す。ほかのビューに無いことは見張り続ける |
| `tests/Feature/PasswordResetTest.php` | 「照合はロックの前に済ませ、本人の行を主キーでロックしてから…」 | U3 | 確定までの `delete from` が1つから2つになる。照合・開始・ロックの順は変えない |
| `tests/Support/RouteAccess.php` | ルートの表 | U2・U3 | U2 でエンジニア用の行を3つ足す。U3 で `POST /logout` を、ログイン用から公開（理由付き）に変える。ほかの行は変えない |
| `tests/Feature/AgentDeactivationTest.php` | 「ログイン中に無効になった A は、ログインの要る全ルートで…」 | U3 | 送り先は表のログイン用の行から作るので、`/logout` が外れる。`/logout` を手で足し、同じ中身を見続ける。ほかの送り先と、120 を超える数の期待は変えない |

期待を変えずに通すもの（作り方を縛る）:

- `HomeScreenInstallTest` の「どの画面も Service Worker を登録しない」。登録するのは、本人がボタンを押したときだけ
- `ClientContactDeactivationTest` の、無効になった P の `POST /logout`（ログイン画面へ移り、前のセッションが生き返らない）。`ErrorScreenTest` の、ログインが切れた後の送信。`RouteAccessTest` の全部
- `LoginTest` のログアウト（応答、セッション ID の変化、未ログイン）と「入口と 403 の画面に、ログアウトのボタンがある」（フォームの書き出しを文字で見る）。ログアウトのボタンの形を変えない
- `EngineerProfileScreenTest` の「全列で読まず、users を読まない」、`ErrorScreenTest` の、ホーム画面に追加する手順の文。ホームに「ホーム画面」の語を出さない
- 差戻しのテスト（`ClientWorkReportScreenTest`・`AgentWorkReportScreenTest`・`EngineerResubmitWorkReportTest`・`WorkReportFixedMonthTest` など）。鍵が無ければ、差戻しの処理と問い合わせは今と同じ
- `SharedDeviceJourneyTest`・`WebAppManifestTest`・`EnvExampleTest`・`MigrationRollbackTest`

レビューで見てほしい点:

- `/logout` をまとまりの外へ出しても、CSRF の検査がかかり、ほかのルートの守りが変わっていないか
- 前の人の通知が、ログアウトした端末や別の人の端末に出る道が残っていないか。残る場合が「2.24」の弱さと一致するか
- ログイン・ログアウト・再設定が、登録を消せなかったときにも今と同じに終わるか
- 利用者が送った URL で、許した2つの配信元のほかへ通信する道が無いか（登録・送信・リダイレクト）
- 秘密の鍵・配信先の URL・端末の鍵が、画面・ログ・例外の文・トレース・セッションに残らないか
- 本番以外とテストから、外へ送る道が無いか
- 通信が、差戻しのトランザクションの外にあるか。失敗しても差戻しの応答が変わらないか

## Progress

- [x] U1: （2026-12-31 04:48 JST）導入する人が、コマンドで通知の鍵を作り、設定できる。検証: cf7dbae で全19スイート（pest 3812件）、関係する8ファイルを MariaDB 10.6 と CI と同じ PHP の値で（各198件）。レビュー: 独立レビューで合格（修正必須0。推奨3件は U2 の最初に直す）
- [x] U2: （2026-12-31 08:17 JST）エンジニアが「プロフィール」で、この端末で通知を受け取る・やめるを選べる。使えない端末では、理由と次にすることが分かる。検証: 50c8e99 で全19スイート、MariaDB 10.6 の pest、CI と同じ PHP の値での pest（各4129件）が通過。レビュー: 独立レビューで合格（修正必須0。推奨のやり直しの待ちは U3 の最初に直す）
- [x] U3: （2026-12-31 10:32 JST）ログアウトした端末・別の人がログインした端末・パスワードを決め直した人の登録が消える。検証: 4acb6dc で全19スイートが通過（1つ前の f8fc2f9 は、プロフィールのビューを直に描くテストが落ちた）。レビュー: 独立レビューで合格（修正必須0。`route:list` の前後の比較で、守りが変わったのは `POST /logout` の1本だけ。登録のやり直しの待ちで、8人同時の失敗は MySQL 8.0 で 61 → 2／320件、MariaDB 10.6 で1件。推奨1件は U4 の最初に直す）
- [x] U4: （2026-12-31 13:22 JST）稼働報告が差し戻されると、受け取ると選んだ端末に「差戻しがあります」と出て、押すとホームが開く。検証: d9b6f3f で全19スイート、1d0737e で MariaDB 10.6 の pest と CI と同じ PHP の値での pest（各4478件）が通過。レビュー: 1回目（1d0737e）は不合格（本体に誤りは無く、エージェントの道で断られる差戻しを通るテストが無かった）。直して合格（修正必須0。推奨1件は U5 の最初に直す）
- [x] U5: （2026-12-31 15:10 JST）導入する人が手順を読んで通知を始められ、狭い画面で、受け取るところからログアウトまでを通す。検証: 0d8022a で全19スイートが通過。033・035 の入った `main` を取り込んだ後の版（bc5ce27）は、この記録の後に CI で見て、結果は PR に書く。レビュー: 0d8022a は合格（修正必須0。外への通信0、壊した17通りをすべて検出）。その後は PR 全体の独立レビューで見る

## Surprises & Discoveries

- Observation: `minishlink/web-push` の応答の理由と JSON には、配信先の URL が入る。ロガーを渡さないと `trigger_error()` を使う。
  Evidence: 2026-12-31 に v11.0.1 のソースを読んだ。
- Observation: ログアウトは、CSRF の検査を外さずに、セッションが切れた後でも動かせる。
  Evidence: 計画の作成時に `PreventRequestForgery` と `ErrorScreenTest` を読んだ。`Sec-Fetch-Site: same-origin` の要求は、トークンが合わなくても通る。
- Observation: 足された依存は一覧の9つだけで、前からのパッケージの版は変わらなかった。前からあるパッケージ5つに `composer audit` の報告が8件あった（足したものには0件）。
  Evidence: `bc43821` と `cf7dbae` の `composer.lock` を照らした。前からの分は、別の小さな PR で更新する。
- Observation: `1d0737e` より前の U4 の版では、証明書のテスト2か所が、本物の配信先へつながりえた。
  Evidence: `Http::globalOptions()` は設定を丸ごと置き換えるので、つなぐ先を手元へ向ける差し替えも消える。独立レビューの名前解決の記録で、`22980c8` は `fcm.googleapis.com` を4回引き、`1d0737e` は全4478件で0回だった。実装の間は、コンテナの `/etc/hosts` で2つの配信先を自分自身へ向けていて、60秒の見張りでも外への接続は無かった。全部の回を見張ってはいない。使っていたのは試しの鍵と端末だけ。今は、差し替えが無ければ通信の前に例外で止まる。
- Observation: 末尾が空の `?` の URL は、HTTP クライアントが組み直すと `?` が消える。
  Evidence: 検査した文字列と通信する URL が違ってしまうので、登録のときに断るようにした（U4）。

## Decision Log

- Decision: 業務ルールの仮決めは「2.24」、規則は「6.19」、メンテナの決定は「7.33」に置き、ここには写さない。
  Rationale: 業務ルールは設計書で決める（`.agents/PLANS.md`「書き方の追加ルール」）。弱さと、覆すと変わるものも「2.24」。
  Alternatives: 「2.24」の各項目の「採らなかった案」。
  Date/Author: 2026-12-31 AI（計画作成時。仮決め）
- Decision: レビュー強度を厳格にする。
  Rationale: `LoginController`（守りのパス）の `store` と `destroy`、`ResetPassword`、`/logout` の守りに手を入れる。
  Alternatives: 重要（認証の判定は変えず、後片付けを足すだけと読む）。迷ったら強いほうの規則に従う。
  Date/Author: 2026-12-31 AI（計画作成時）
- Decision: 依存に 032 を残し、026 は入れない。
  Rationale: 送る直前の「送ってよい人か」は、032 が1か所に寄せた `User::isDeactivated()` で見る。エンジニアを無効にする操作は今は無いが（6.14）、後でエンジニアを無効にできるようになっても、通知の側を直さずに効く。026 は2つ目の PR が残っているが、この計画が使う `ResetPassword` と `auth.session` は `main` にある。
  Alternatives: 032 を外す。026 を足す（メールの部分を待つことになる）。
  Date/Author: 2026-12-31 AI（計画作成時）
- Decision: 送る（U4）前に、登録を片付ける（U3）。
  Rationale: 逆にすると、途中の状態で、前の人の通知が別の人の端末に出うる。
  Alternatives: U2 と U3 をまとめる（認証に触る部分が、画面の量に埋もれる）。
  Date/Author: 2026-12-31 AI（計画作成時）
- Decision: `POST /logout` を、ログインの要るルートのまとまりの外に置く。
  Rationale: セッションが切れた後でも `destroy` を動かし、端末の登録を消すため。`auth`・`auth.session`・無効の人を止める判定は外れるが、`destroy` 自体がセッションを捨ててログイン画面へ送るので、結果は同じ。ミドルウェアは変えない。
  Alternatives: まとまりの中のまま、弱さとして残す（ログアウトした端末に前の人の通知が出うる）。
  弱さ: JSON で未ログインのログアウトを送ると、401 でなくログイン画面への転送になる。画面からは送らない。
  Date/Author: 2026-12-31 AI（計画作成時。仮決め）
- Decision: 全部の単位を1つの PR で出す。
  Rationale: 途中だけを `main` に入れると、受け取ると選んでも何も届かない画面が残る。
  Alternatives: U3 までと U4 からに分ける（レビューは小さくなるが、上の画面が残る）。
  Date/Author: 2026-12-31 AI（計画作成時）
- Decision: 送信の失敗の種類は Enum にする。DB の列にはしない。
  Rationale: 例外の文や配信先がログに混ざらない。`RegistrationRefusal` と同じ形。
  Date/Author: 2026-12-31 AI（計画作成時）
- Decision: 1件ずつ順に送り、並行して送る機能（`flushPooled()`）は使わない。
  Rationale: 1人5台までなので足りる。並行に送ると、7.33 の範囲を超えるパッケージが要る。
  Date/Author: 2026-12-31 AI（計画作成時）
- Decision: AI が着手を了承する（PoC の自走）。この版の独立レビューの合格が条件。
  Rationale: `.agents/poc-self-run.md` が `origin/main` にある。1回目（53f29c5）は不合格で、指摘を直した。
  弱さ: メンテナは「2.24」をまだ見ていない。区切りの報告で見せる。覆すと変わるものも「2.24」。
  Date/Author: 2026-12-31 AI
- Decision: 公開と秘密の鍵が組でないときも、使えない設定にする（U2 の最初に足す）。
  Rationale: 混ぜて貼ると、画面は「受け取っている」と出るのに1通も届かない。署名して検証すれば、通信も追加のパッケージも無しで見分けられる。厳しくする追加なので、再了承は要らない。
  Date/Author: 2026-12-31 AI（U1 の独立レビューの指摘への対応）
- Decision: 登録のやり直し（3回）の間に、短い乱数の待ちを入れる（U3 の最初に直す）。
  Rationale: 独立レビューが MySQL 8.0 で別々の接続を競わせた。同じ配信先を2人が同時に登録・奪う、同じ人が3台を同時に足す場面は、各40回で失敗0、残る件数も正しい。関係の無い人どうしは、表がほぼ空のとき、4人同時で160件中5件、8人同時で320件中61件がデッドロックで登録できなかった（60行あれば8人同時でも0件）。画面には「登録できませんでした」と出て押し直せるので害は小さいが、使い始めの時期に当たるので直す。MariaDB では競わせていない。
  Date/Author: 2026-12-31 AI

## Outcomes & Retrospective

- できたこと: エンジニアが「プロフィール」で受け取ると選んだ端末に、稼働報告が差し戻されたときだけ「差戻しがあります」と通知を送る。同じ画面でやめられ、ログアウトすると消える。鍵を作るまで画面には何も出ず、今までどおり動く
- 目的との比較: 受け取る → 差戻し → 1通 → 報告を開く → やめる → ログアウトで0件、を狭い画面のブラウザテストで通した。相手は手元の偽の配信先で、本物の Google・Apple のサーバーと、実際の iPhone・Android では一度も試していない（リリースの前に人が確かめる。項目は `Artifacts and Notes`）
- 残したこと: `Artifacts and Notes` の、人が見る項目の全部。ログアウトが 419 で断られる環境（送信元のヘッダーを送らない古いブラウザで、セッションが切れた後）では登録が残る。Firefox と Windows の Edge への対応、400・403 を返し続ける登録の片付け、配信先を1か所にまとめた見張り。受け入れた弱さは `docs/architecture/open-questions.md` 2.24
- 学んだこと: 外へつなぐ機能のテストは、差し替えの設定1つで本物の相手へつながりうる。最初の単位から、差し替えが無ければ通信の前に止まる仕組みを `TestCase` に置く。同じ操作に入口が2つある（担当者とエージェント）ときは、正しい場合だけでなく、断られる場合も両方の入口で確かめる

## Context and Orientation

2026-12-31 の `main` を読んで確かめたこと。

- 差戻しは `ReturnWorkReport::handle()`。中で自分のトランザクションを確定し、外側から包まない。呼ぶのは、クライアント担当者用とエージェント用の `WorkReportReturnController` の2つ
- ログアウトは `LoginController::destroy`。ログインの成功は `store` だけで起きる（招待の登録も再設定も、自動ではログインさせない）。ログインの後は、いつも `home` へ送る
- `ResetPassword` は、本人の行をロックし、パスワード・リンク・記録を1つのトランザクションで変える。ほかのログインは `auth.session` で次の要求から切れる
- 「プロフィール」（`resources/views/engineer/profile/show.blade.php`）に、ホーム画面に追加する手順が既にある
- マニフェストの `start_url` と `scope` は `./`。サブディレクトリに置いても動く。`localhost` は HTTPS でなくても Service Worker が動く
- `/logout` はログインの要るルートのまとまりの中にあり、セッションが切れていると（無操作120分）、`destroy` の前にログイン画面へ送られる。`Sec-Fetch-Site` を送らない環境では、CSRF の検査で 419 になる
- 応答の内容の制限（CSP）は全体には無い
- 応答の後の処理は、まだ `main` に無い。026 の作業ブランチは `defer()` を使い、失敗は `MailSendFailedException::guard()` で、元の例外を捨てて種類と番号だけにしている。通知でも同じ形にする（026 のクラスは使わない）
- `tests/TestCase.php` は空で、外への HTTP を止める守りはまだ無い

`minishlink/web-push`（2026-12-31 に Packagist と公式リポジトリの v11.0.1 で確認）:

- 要るもの: PHP 8.2 以上、拡張 `curl`・`mbstring`・`openssl`。鍵は公開65バイト・秘密32バイトで、形が違うと例外になる
- 既定の `contentEncoding` は古い `aesgcm`。`aes128gcm` を明示する。TTL の既定は4週間、`urgency` と `topic`（32文字まで）は任意
- HTTP クライアントは渡せる
- Guzzle の PSR-18 の呼び出しはリダイレクトを追わない。Laravel の `Http` から作ったクライアントは `Http::fake()` と `preventStrayRequests()` を通るが、時間の上限が引き継がれないことがある。上限が実際に効くことをテストで見る
- 別の鍵で購読済みのブラウザは、購読を解いてからでないと、新しい鍵で購読できない（W3C Push API）

確かめ方で気をつけること:

- Service Worker の `push` と `notificationclick` を、ブラウザのテストから起こせるかは未確認。U2 の最初に確かめる。起こせなければ、同じファイルを、差し替えた `self` の下で読み込んで確かめる
- 「1通送られる」を見るテスト（U4・U5）は、送ってよい判定（本番だけ）と、偽の配信先を両立させる必要がある。本番の判定にしたまま、HTTP クライアントだけを差し替える
- 「1台5秒」は、`Http::fake()` の応答では確かめられない。手元で閉じた、応答しない待ち受けへつないで測る。許す配信先の検査は、この計測のためには緩めない
- 400 や 403 を返し続ける登録は、自動では消えない。差戻しのたびにログに残る

## Plan of Work

U1 から U5 までを1つの PR で出す。

**着手の最初**: `main` の実物を上の前提と照らす。026・033〜036 が先に入っていれば、`Interfaces and Dependencies` の重なる所を確かめる。

**U1**: パッケージを足し、入った依存を一覧と照らす。`config/web_push.php` と `.env.example` の空のキー、使える設定かの判定、鍵を作るコマンドを足す。`docs/setup/installation.md` に鍵の作り方だけを書く。

**U2**: 登録の表とモデル、登録・この端末の停止・全部の停止の3つのルートを足す。「プロフィール」に部品を置く。配信先の検査はここで作り、U4 でも同じものを使う。登録のとき、この端末を見分ける乱数をクッキーに置く。

**U3**: `/logout` を、ログインの要るルートのまとまりの外へ出す（CSRF の検査を含む `web` はかかったまま）。ログアウト、別の人のログイン、パスワードの決め直しで登録を消す。ログアウトの後のログイン画面で、ブラウザの側の購読も解く（補助）。

**U4**: 差戻しが確定した後、応答の後に送る処理を、2つのコントローラーから呼ぶ。送信の部品に、本番以外の守り、時間の上限、失敗の扱い、片付けを入れる。テスト全体に、外への HTTP を止める守りを足す。

**U5**: 導入の手順を仕上げ、狭い画面で通す。

## Concrete Steps

`docs/setup/development.md` と `scripts/verify.sh` のとおり。パッケージは U1 で `./vendor/bin/sail composer require minishlink/web-push` で足し、続けて `./vendor/bin/sail composer audit` を見る。

完了の前に1回、CI と同じ条件で pest を全部流す。`.env` は `.env.example` から作り、PHP は `upload_max_filesize=2M`・`post_max_size=8M` にする（手元の Sail の値は CI より大きく、CI でだけ落ちるテストが前にあった）。

## Validation and Acceptance

例の値: 「今」は 2027-02-01 09:00:00（日本時間）。`APP_URL` は `https://tulpa.example.com`、`APP_NAME` は「見本エージェント」。エンジニアは「山田 花子」と「佐藤 次郎」。花子の契約は株式会社みほんの「架空の在庫管理の案件」、差戻しのコメントは「5日の時間を確かめてください」。差し戻すのは、担当者の「鈴木 一郎」かエージェント。配信先は `https://fcm.googleapis.com/fcm/send/…` と `https://web.push.apple.com/…`。書いてなければ、鍵は設定済みで、送る相手は偽の配信先。

権限（U2 のルート。403 のときは何も変わらない）:

| 行う人 | 登録する | この端末をやめる・全部やめる |
|---|---|---|
| エンジニア | 自分の分だけ | 自分の分だけ |
| オーナー・エージェント・クライアント担当者 | 403 | 403 |
| 未ログイン | `/login` へ送る | `/login` へ送る |

自動のテストで確かめる分:

- [U1] 正常系の通し: 対話の端末でコマンドを実行すると、`.env` に貼る公開と秘密の鍵の2行が出る。貼ると、使える設定と判定される。2回実行すると違う鍵が出る。コマンドは `.env` も DB も変えない
- [U1] 鍵が設定済みのときは、作り直すと全員が受け取り直すことになると出し、続けるかを聞く。「いいえ」なら鍵を出さない。対話でない実行では、理由を出して終了コード 1
- [U1] 使えない設定になるのは、鍵のどちらかが空・長さが違う・base64url でない、本番で `APP_URL` が `https://` で始まらないかホストが `localhost`、のどれか。判定の理由・ログ・例外の文に、鍵の値は出ない
- [U1] `composer.json` の `require` に増えたのは `minishlink/web-push` の1行だけ。`composer.lock` に増えたのは `Interfaces and Dependencies` の一覧だけで、前からあるパッケージの版は変わらない。`composer audit` に、足したものの報告が無い
- [U1] `.env.example` の鍵は空で、そのままで前からの画面とテストが通る
- [U1] 公開と秘密の鍵が、それぞれ正しい形でも組でないときは、使えない設定になり、理由に鍵の値は出ない（U2 の最初に足す）
- [U2] 正常系の通し: 花子が「プロフィール」で「この端末で受け取る」を押すと、登録が1件でき、受け取っていることが出る。「この端末で受け取るのをやめる」を押すと0件になり、ボタンが戻る。ブラウザの API は差し替えて確かめる
- [U2] 画面を開いただけでは、許しを求める呼び出しも、Service Worker の登録も起きない。押したときに1回だけ起きる
- [U2] 受け取る前の画面に、出る文が「差戻しがあります」だけなこと、Google か Apple のサーバーを通ること、使わなくてもホームで分かること、共用の端末では使わないことが出る
- [U2] 使えないときの文が、場合ごとに違う: 端末の設定で断られている（設定で許し直すこと）、このブラウザは対応していない、iPhone でホーム画面に追加していない（下の手順で追加し、そこから開くこと）、許しの画面を閉じた（もう一度押せる）、JavaScript が動かない。どの場合もスキルシートは今までどおり使える
- [U2] 鍵が使えない設定では、「プロフィール」に通知の見出しも無く、登録を直接送ると 404。前からある登録の停止は通る。本番以外では、設定の画面は出るが、この環境では送られないことが出る
- [U2] 登録を断る配信先: `http://fcm.googleapis.com/x`、`https://fcm.googleapis.com:8443/x`、`https://user@fcm.googleapis.com/x`、`https://fcm.googleapis.com.evil.example/x`、`https://evilpush.apple.com/x`、`https://push.apple.com.evil.example/x`、`https://127.0.0.1/x`、`https://[::1]/x`、`https://169.254.169.254/x`、`https://updates.push.services.mozilla.com/x`、`https://push.apple.com/x`（下のホストではない）、`https://fcm.googleapis.com./x`（末尾のドット）、`https://fcm.googleapis.com:443/x`（ポートは既定の値でも書いてあれば断る）、`https://fcm%2Egoogleapis.com/x`（ホストの % エンコード）、`https://FCM.googleapis.com/x`（大文字。ブラウザは小文字で返す）、断片の付いた URL、制御文字・空白・`\` の入った URL、2049文字の URL。どれも登録は0件で、外への通信も起きない。`https://fcm.googleapis.com/fcm/send/x` と `https://web.push.apple.com/x` は通る
- [U2] 検査した文字列を、書き換えずにそのまま保存する。前後の空白を除いて通すこともしない
- [U2] サーバーが配信先を断ったとき（Firefox と Edge が返す配信先など）は、ブラウザの側の購読も解かれ、このブラウザでは使えないことが分かる文が出て、登録は0件のまま。前からあるほかの端末の登録は変わらない
- [U2] 端末の鍵が65バイト・16バイトでない登録と、今の公開の鍵と違う鍵で作られた登録は断る。誤りで戻った画面・セッション・ログに、送った URL と鍵が無い
- [U2] 同じ端末で2回登録しても1件。別の端末なら2件。6台目を登録すると、登録のいちばん古い1台が外れて5件のままになり、そのことが画面に出る。登録は、本人の行をロックしてから数える
- [U2] 次郎が、花子の登録と同じ配信先を登録すると、持ち主が次郎に変わり、花子の分は無くなる
- [U2] 「すべての端末でやめる」で、花子の登録は0件になり、次郎の分は残る。要求に `user_id` を足しても、変わるのは本人の分だけ
- [U2] 上の権限の表のとおりに応答する。3つのルートは CSRF の検査を通り、URL に番号が無い
- [U2] `public/push-worker.js` は `fetch` の出来事を扱わず、Cache API と IndexedDB を使わない。画面を開いた後の `caches.keys()` は空
- [U2] サーバーが配信先を断ったとき、ログに残るのはホスト名だけ。URL の残り（パスとクエリ）と鍵は残らない（実際の端末が返す形に、人が気づけるようにするため）
- [U3] 正常系の通し: 花子が受け取ると選んだ端末でログアウトすると、その端末の登録だけが消え、花子の別の端末の登録は残る
- [U3] 花子のセッションが切れた端末に、花子がまたログインすると登録は残り、次郎がログインすると花子の登録が消える。ログインに失敗したときは消えない。エージェントや担当者がログインしたときも消える
- [U3] 花子が再設定リンクでパスワードを決め直すと、花子の登録は全部消え、次郎の分は残る。決め直せなかったときは消えない。途中で失敗したら、パスワードも登録も元のまま残る
- [U3] 花子のセッションが切れた後に、同じ端末から `POST /logout` を送ると、その端末の登録だけが消え、`/login` へ送られる。花子の別の端末と、次郎の登録は残る。クッキーが無ければ、何も消えずに同じ応答になる
- [U3] 花子のセッションが切れた端末で、未ログインのまま `/login`・`/`・`/engineer`・`/engineer-registration` を開いても、登録は消えない。`GET /logout` は 405 で、何も消えない
- [U3] `/logout` には CSRF の検査がかかったままで、`Sec-Fetch-Site: cross-site` とトークンの無い送信は 419 になり、登録もログインも残る。送信元のヘッダーが無く、セッションが切れているときも 419 で、登録は残る（「2.24」の弱さ）
- [U3] ログイン中のログアウトは今と同じ応答で、セッション ID が変わる。無効にされた人とパスワードが変わった人が `/logout` を送っても、`/login` へ送られ、前のセッションは使えない。ほかのルートの守りは変わらない
- [U3] 登録を消す DB の処理が失敗しても、ログインとログアウトは今と同じ応答で終わり、失敗がログに残る。ログアウトの後のセッションは無効
- [U3] ログアウト（セッションが切れた後のものを含む）の直後のログイン画面だけが、ブラウザの側の購読を解く。セッションが切れて出たログイン画面では解かない。解くのに失敗しても、ログインできる
- [U3] 端末を見分けるクッキーは、JavaScript から読めず、`SameSite=Lax` で、HTTPS では `Secure`。DB にはハッシュだけがある。でたらめな値やほかの人の古い値で、500 にならず、当たらない登録は消えない。クッキーの無い人のログインとログアウトは、問い合わせの数が今と同じ
- [U4] 正常系の通し: 花子の1月分を鈴木が差し戻すと、花子の2つの端末へ1通ずつ送られ、次郎には送られない。エージェントが確認済みの報告を差し戻したときも同じ。再提出の後にもう一度差し戻すと、もう1通ずつ送られる
- [U4] 送る中身は暗号化され（`aes128gcm`）、解いた中身は種類だけ。「山田 花子」「株式会社みほん」「架空の在庫管理の案件」「5日の時間を確かめてください」、報告の番号、月、URL は、中身にもヘッダーにも無い。TTL は1日、同じ `topic` でまとめる
- [U4] 差戻しが断られたとき（古い画面・空のコメント・権限なし）は、何も送られない。鍵が無い、登録が0件のときも、差戻しは今と同じに済む
- [U4] 通信している間、差戻しは確定済みで、トランザクションは開いていない
- [U4] 配信先が 201 なら登録は残る。404 と 410 なら、その登録だけが消える。400・401・403・413・429・500、接続できない、応答しない、では登録は残る。どの場合も、差し戻した人の応答は今と同じで、ほかの端末への送信は続き、自動では送り直さない
- [U4] 送る直前に検査する文字列と、HTTP クライアントが実際に通信する URL が同じ。偽の配信先が受けた要求の URL を、DB の値と完全一致で比べる
- [U4] 応答しない配信先は1台5秒（接続は2秒）で諦める。始めてから10秒を過ぎたら、残りの端末へは送り始めない。5台とも応答しなくても15秒以内に終わる
- [U4] 配信先が `http://127.0.0.1/` へのリダイレクトを返しても、追わずに失敗として扱う。DB の配信先を許していない URL に書き換えても、通信せずに登録を消し、ログに残す
- [U4] 送る直前に登録が消えていた・持ち主が変わっていた・持ち主がエンジニアでない・無効と判定されるときは送らない。鍵を作り直した後は、前の鍵の登録へは送らずに消し、「プロフィール」では受け取っていないと出る。もう一度押すと新しい鍵で登録される
- [U4] ログに残るのは、登録の id・失敗の種類・状態の番号だけ。配信先の URL・端末の鍵・秘密の鍵・氏名・応答の本文は、ログ・例外の文・トレースのどれにも無い。例外の引数を残す PHP の設定（`zend.exception_ignore_args=0`）で確かめる
- [U4] `APP_ENV` が `production` 以外では、鍵が正しくても通信が起きず、送らなかったことだけがログに残る。テスト全体で、偽の応答の無い HTTP は例外になる
- [U4] Service Worker に通知を渡すと、題が「差戻しがあります」の通知が1つ出る。中身が空・壊れている・知らない種類でも、同じ文になる。押すと、通知が閉じ、番号の無い入口の URL が開く。サブディレクトリに置いても、その中の入口になる
- [U4] 差し戻した人の画面に、通知が送られたか・相手が受け取る設定かは出ない
- [U5] 導入する人が `docs/setup/installation.md` だけを読んで、要る拡張、鍵の作り方と置き場、秘密の鍵を人に渡さないこと、作り直すと受け取り直しになること、外へ許す通信先、送れないときに見るログ、止め方、応答を先に返せない構成では差し戻した人が最長15秒待つことが分かる。書いたコマンドと画面の名前が実物と合う
- [U5] 幅 390px のブラウザで、花子が受け取ると選び、別のブラウザの鈴木が差し戻すと、花子の登録へ1通送られる。花子がホームから差し戻された報告を開き、受け取るのをやめ、もう一度受け取ると選んでからログアウトすると、登録は0件になる。明るい表示と暗い表示の両方で通る
- [U5] 幅 390px で、`U2` の使えないときの文がどれも横にはみ出さず、ボタンが下部のタブに隠れない。キーボードだけで押せ、結果が読み上げに伝わる
- [U5] CI と同じ PHP の値での pest と、`bash scripts/verify.sh` の全スイートが通る

実際の端末で人が見る分は `Artifacts and Notes`。完了を止めず、「2.24」の確かめ方としてリリースの前に済ませる。

## Idempotence and Recovery

- 送った通知は取り消せない。試すときは、偽の配信先だけを使う
- マイグレーションは表を1つ足すだけ。戻すと端末の登録だけが消える
- 通知を止めたいときは、`.env` の鍵を空にする。画面から消え、送信も止まる。端末に残った Service Worker は、通知が来なければ何もしない
- 鍵が漏れたら、作り直して入れ替える。前の登録は送信の前に消える

## Artifacts and Notes

実際の端末で人が見る項目（HTTPS の検証用の環境。本番の設定で、見本のデータだけを入れる。本物の配信サービスへ送るので、AI は行わない）:

1. iPhone（iOS 16.4 以降）で、ホーム画面に追加したアプリから許し、画面を閉じていても通知が出る。Safari のタブでは追加の案内が出る
2. Android の Chrome で、同じことができる。登録が断られるなら、返された配信先のホスト名をログで見る（Chrome が `fcm.googleapis.com` のほかを返すことがあるかは未確認）
3. ロック画面に出る文が「差戻しがあります」と、端末が付けるアプリの名前だけ
4. 通知を押すとホームが開く。ログインが切れていれば、ログイン画面の後にホームが出る。入力の途中で押したときに、書きかけが消えるか
5. ログアウトした後と、別の人がログインした後に差し戻しても、通知が出ない。圏外の間に差し戻され、ログアウトした後につないだときに出るか
6. 端末の設定で断った後の案内のとおりに、許し直せる
7. 差し戻した人の画面が待たされないか。待つなら何秒か（サーバーの構成による）
8. 何日か使わなかった後にも届くか
9. Apple が、連絡先として名乗る `APP_URL` を受けるか。断るなら、連絡先の設定を足す（「2.24」を直す）

## Interfaces and Dependencies

直接足すパッケージは `minishlink/web-push`（v11 系）の1つだけ。一緒に入る見込みの間接の依存（2026-12-31 に Packagist の条件から求めた。`composer require` は実行していない。どれも MIT）:

- `php-http/discovery`（Composer のプラグイン。`composer.json` で許可済み）・`php-http/httplug`・`php-http/promise`
- `spomky-labs/base64url`・`spomky-labs/pki-framework`
- `web-token/jwt-library`（4 系。5 系は PHP 8.4 以上）・`web-token/jwt-rsa15`・`web-token/jwt-unsecured`

PSR の規格・`brick/math`・`symfony/polyfill-*`・Guzzle は、既に入っている版で条件を満たす。`jwt-library` は 4.3.1 以上、`pki-framework` は 1.6.5 以上で、公表済みの脆弱性が直っている。

ほかの計画と重なる所。どれにも依存しない。後から入る側が、両方の変更を残す:

- 033（未着手。登録のメール）: `.env.example`・`routes/web.php`・`tests/Support/RouteAccess.php`・`docs/setup/installation.md`・`lang/`・`public/build/`・`app/Services/`
- 034（実装中。引き継ぎ）: 「プロフィール」の画面と `ProfileController`。通知の部品は1つのファイルに分け、画面には1行だけ足す
- 035（招待のメール）: `docs/setup/installation.md`・`lang/`・`public/build/`・`app/Services/`・`app/View/`。ルートは重ならない
- 036（正式登録の前の人の補足）: 計画の作成時に中身を読めなかった。着手のときに `Scope` を照らす
- 026 の残り（作業中。再設定のメール）: `ResetPassword`・`routes/web.php`・`.env.example`・`docs/setup/installation.md`・`PasswordResetTest`。登録を消す1行は、本人の行のロックの後、同じトランザクションの中に置く
- マイグレーションの日時は、着手のときの `main` と、並行する計画のものより後にする

後の計画が使うもの:

- ログインを切る新しい道や、自動でログインさせる道を足す計画は、登録の片付けも呼ぶ
- 応答の内容の制限（CSP）を足す計画は、`worker-src 'self'` を入れる
- 通知の種類を足すときは、送る中身の種類を足し、文は Service Worker に固定で持つ。1件の業務の出来事に1通を守る
- マニフェストの URL・`start_url`・`scope` は変えない（027）

# 動かしている Tulpa でエラーが起きたとき、オーナーがメールで気づけるようにする

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `.env.example`・`app/Mail/`・`app/Services/`・`bootstrap/app.php`・`config/failure_notice.php`・`config/logging.php`・`docs/setup/`・`resources/views/mail/`・`tests/`
Excluded: `app/Providers/`・`app/Services/DemoMode.php`・`app/Services/MailSettings.php`・`app/Services/OutboundMailManager.php`・`app/Services/OutboundMailer.php`・`app/Services/SmtpEncryption.php`・`tests/Feature/UserRoleTest.php`
レビュー強度: 重要 — エラーの情報をメールで外へ送り、書く内容を誤ると個人情報や秘密が漏れるため（`.agents/PLANS.md`「レビュー強度」の重要の 1・3）。厳格の項目には触れない（理由は `Decision Log`）
Milestone: M3
Depends On: 026, 040
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

画面やコマンドが予期しないエラーで止まると、オーナーにメールが届く。いつ・どこで・どの種類のエラーが起きたかと、ログの見方が分かる。利用者から言われる前に気づける。

メールには、氏名・メールアドレス・入力・リンクの値を書かない。メールを設定していない環境では、何も増えない。

あわせて、ログを日ごとのファイルに分け、14日分だけ残す。今は1つのファイルに増え続ける。

## Source Documents

- `docs/requirements.md` の 6.5.2
- `docs/architecture/open-questions.md` の 7.8（メンテナの決定）、2.29（この計画で足した仮決め）、2.27、7.31、7.36
- `docs/architecture/access-control-and-roles.md` の 6.22（この計画で足した）、6.21
- `docs/architecture/hosting-and-operations-constraints.md` の 3.4・4.2
- `docs/architecture/mvp-implementation-roadmap.md` の 4.3 と分割案 19

## Scope Boundary

含む:

- ログの既定を、日ごとのファイルと14日分にする。今動いている環境の移り方を手順書に書く
- 予期しないエラーを、有効なオーナーへメールで知らせる。`.env` の1項目で、宛先の変更と停止ができる

含まない:

- 知らせの履歴・画面・件数の集計。正本はログ
- ログにだけ書いて処理を続ける失敗（リマインダー以外のメールの失敗、ファイルの片付けの失敗など）の知らせ
- サイトごと止まったときの検知（外からの監視が要る）
- 送信の決まり（デモ・本番以外・暗号化）の変更。`Excluded` のファイルは読むだけ
- 新しいパッケージ、DB の変更、ルートと画面の追加

## Open Questions Check

- 7.8（メンテナの決定）: 既定は14日とオーナー宛てのメール。監視 SaaS を前提にしない。このとおりに作る
- 7.36（メンテナの決定）: 必須の設定を増やさない。足す項目は空のままで動く
- 7.31（メンテナの決定）: 暗号化できない送信サーバーへは送らない。今の仕組みをそのまま通す
- 2.27（`仮決め`）: デモの間は送らない。変えない
- 2.29（`仮決め`）: この計画で足した。このまま進める
- 判断待ちは無い

## Terminology Check

`AGENTS.md` の用語と衝突しない。画面とメールの言葉は「エラー」、設計書の言葉は「障害の知らせ」。

## Design Priority

`AGENTS.md` → `docs/requirements.md` → 上の設計書 → この ExecPlan。例外なし。

## Autonomy and Stop Conditions

AI が決めてよい: クラスの名前と分け方、メールの文の細部、キャッシュのキー、テストの書き方。

止まって `human` へ渡す:

- メールに、6.22 の一覧に無い項目を書く必要が出た
- `Excluded` のファイルか、送信の決まりを変えないと作れない
- 前からのテストの、個人情報・秘密・送信の守りに関する期待を緩めないと通らない

## Quality Gates and Review

- 単位ごとに `bash scripts/verify.sh`（MySQL 8.0 と MariaDB 10.6 は CI）と、独立した `reviewer` のレビュー
- U2 のレビューでは、次を必ず見る: メールの本文・件名・ヘッダーに値が混ざる道、知らせの失敗が元のエラーの画面とログに及ぶ道、知らせが知らせを呼ぶ道

## Progress

- [ ] U1: ログを日ごとに分け、14日分を残す。手順書に、今動いている環境の移り方を書く
- [ ] U2: 予期しないエラーを、オーナーへメールで知らせる。手順書に、届く条件・宛先の変え方・止め方を書く

## Surprises & Discoveries

計画作成時に、コードと Laravel v13.48.0 の実装を読んで分かったこと（動かしては確かめていない）:

- `.env.example` は `LOG_STACK=single`、`config/logging.php` の既定も `single`。14日の設定（`daily` の `max_files`）は、どちらの既定でも効いていない
- Laravel は、認証・認可・検証・419・`abort()` の例外（`HttpException`）・見つからない行を、初めから報告しない。報告されるのは、ほぼ予期しないエラーだけ
- 定期の実行でコマンドが失敗の終了コードを返すと、スケジューラーが例外を作って報告する。`tulpa:send-interview-reminders` の失敗も、`schedule:run` から動かしていれば報告に届く。Cron へ直接登録しているときは届かない
- 打ち間違えたコマンド名や引数の例外（Symfony Console の例外）も報告される。知らせから除かないと、端末の打ち間違いでメールが飛ぶ
- DB のエラーは、どれも例外の発生場所が `vendor/` の同じ行になる。発生場所だけで同じ障害かを見ると、別の障害が1つにまとまる
- メモリ切れなどの致命的なエラーは、終了処理の中で報告され、応答の後の処理は動かない
- `MailSettings` は DB を読めないと「送れない」を返し、`OutboundMailer` も送る直前に止める。DB の障害では、宛先がどこでも今の決まりでは送れない
- 日ごとのログの片付けは、日数でなくファイルの数で数える。何も書かれなかった日は数えない

## Decision Log

- Decision: 障害は、Laravel が報告する例外とする。メールの送信の失敗（`MailSendFailedException`・`OutboundMailBlockedException`・Symfony Mailer の例外）と、端末の打ち間違い（Symfony Console の例外）は除く
  Rationale: 404・403・419・422・429 は初めから入らない。除く一覧を自分で持たずに済む。定期の実行の失敗も同じ入口に届く
  Alternatives: エラーのログの行を全部知らせる案は、ログだけに残すと決めた失敗（送れなかったメールなど）まで届き、メールの失敗を知らせようとする輪もできる
  弱さ: ログにだけ書く失敗は知らせない。致命的なエラー（メモリ切れ・時間切れ）も知らせない。どちらもログには残る。覆すと変わるもの: 知らせの入口だけ
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 宛先は全部のオーナー。`.env` の `FAILURE_NOTICE_ADDRESS` に、空なら既定、メールアドレス1つならそこだけ、`off` なら送らない、の3通りを書ける。形が違う値は、既定（オーナー）へ送る
  Rationale: 7.8 の既定と「導入者が変えられる」を1項目で満たす。書き間違いで、知らせが黙って止まらない
  Alternatives: 登録の通知の共有アドレスを使い回す案は、担当者の全員にエラーが届く。入り切りを別の項目にする案は、設定が増える
  弱さ: 書き間違えると、止めたつもりでもオーナーに届く（届くので気づける）。覆すと変わるもの: 設定の読み方と手順書
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 書くのは、サイト名・日時・例外のクラス名（元の例外があればそれも）・場所（Tulpa のファイルの相対パスと行）・動いていた処理（ルートの定義の形か、コマンドの名前）・ログの見方だけ
  Rationale: 例外の文には SQL の値と入力が、URL には招待・再設定・補足のリンクの値が入る。クラス名と行があれば、ログの同じ時刻の行を探せる。ルートは `{token}` のままの形で書くので、値は出ない
  Alternatives: 例外の文を伏せ字にして載せる案は、伏せ漏れが1つあれば漏れる。クラス名と行だけの案は、どの画面かが分からず、影響を測れない
  弱さ: メールだけでは原因まで分からず、サーバーのログを見る手間が要る。覆すと変わるもの: メールの文と 6.22
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 場所は、例外の発生場所か呼び出しの記録のうち、`vendor/` の外で最初の Tulpa のファイルとする。無ければ発生場所を書く
  Rationale: DB のエラーの発生場所は、どれも `vendor/` の同じ行になる。読む人の役に立たず、別の障害もまとまる
  Alternatives: 発生場所をそのまま使う
  弱さ: 共通の部品で起きたエラーは、別の画面でも1つにまとまる。覆すと変わるもの: 場所の求め方だけ
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 同じ障害（クラス名と場所が同じ）は1時間に1回、全体で1時間に5回まで。既定のキャッシュで数え、送る前に数える。キャッシュを読み書きできなければ送らない
  Rationale: 1つの障害で、利用者の数だけメールが出るのを防ぐ。送る前に数えれば、送信サーバーが応答しないときも、要求のたびに待たない
  Alternatives: DB で数える案は、DB の障害で使えず、表が増える。数えられないときに送る案は、歯止めが無くなる
  弱さ: キャッシュの障害と、6つ目からの障害は知らせない。送信に失敗した障害も、次の1時間は知らせない。同時に起きると、上限を少し超えうる。覆すと変わるもの: 間隔と上限の値
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 応答を返した後（コマンドなら終わる直前）に、同じプロセスで送る。知らせの中の失敗は外へ出さず、`report()` も呼ばず、ログに例外のクラス名だけを1行残す
  Rationale: キューのワーカーを要しない（3.4 の今までの形）。元の画面とログは、知らせより先に決まる
  Alternatives: 報告の中ですぐ送る案は、エラーの画面が送信サーバーを待つ。`defer` は、失敗した応答では既定で動かず、例外で終わったコマンドでも頼れない
  弱さ: 応答を先に返せない構成では、エラーを起こした人の画面が待つ（オーナー1人につき最長15秒。同じ障害なら1時間に1回）。覆すと変わるもの: 送る時期だけ
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: DB を読めない障害は知らせない。`.env` に宛先を書いていても同じ
  Rationale: デモ中かを読めないので、送ると 2.27 の「読めなければ送らない」を破る。例外の道を作ると、守りが1か所でなくなる
  Alternatives: この知らせだけ、デモの確かめを通さずに `.env` の宛先へ送る。できるが、外へ送る2本目の道になる
  弱さ: DB の停止という大きな障害に、メールでは気づけない。どの画面も開けなくなるので、利用者が気づく。手順書に書き、外からの監視を勧める。覆すと変わるもの: `OutboundMailer` の守りと 6.21・6.22
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 本番（`APP_ENV=production`）で、`MailSettings` が送れるとしたときだけ送る。送れないときは、何も出さない
  Rationale: 本番以外は `log` のメーラーでも送れる扱いになり、開発中のエラーのたびにログへメールの文が出る。送れない理由は `tulpa:mail-test` で見られる
  Alternatives: 送れないことをログに残す案は、メールを使わない環境のログを、エラーのたびに増やす
  弱さ: メールの設定が壊れていると、知らせが止まっていることに気づけない。覆すと変わるもの: 送る条件だけ
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: ログは、`.env.example` と `config/logging.php` の両方の既定を `daily` にする。今動いている環境の `.env` は書き換えず、手順書で案内する
  Rationale: `.env` から `LOG_STACK` を消した環境でも14日が効く
  Alternatives: `LOG_STACK=single` を `daily` と読み替える案は、選んで `single` にした人の設定を変える
  弱さ: 案内を読まない環境は、今のまま増え続ける。14は日数でなくファイルの数なので、書かれない日があれば、14日より古いログも残る。Cron と Web のユーザーが違うと、日が変わるたびに、先に書いた側のファイルへもう片方が書けなくなりうる（同じユーザーにする案内は、今もある）。覆すと変わるもの: 2つの既定と手順書
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 強度は重要。厳格にしない
  Rationale: 外部への送信と個人情報に触れる。`bootstrap/app.php` は認証の設定も持つが、変えるのは例外の報告（`withExceptions`）だけで、Middleware・Gate・ロールに触れない。`merge-pr.sh` は `bootstrap/` を守りのパスとして見るので、自走が終わった後なら人がマージする
  Alternatives: 厳格
  弱さ: 同じファイルの Middleware の部分が変わっていないことは、レビューで見る。変わっていれば、厳格としてやり直す
  Date/Author: 2027-01-02 AI（計画作成時）

## Outcomes & Retrospective

未着手。

## Context and Orientation

- `bootstrap/app.php` の `withExceptions`: 例外の扱いの登録。今は、応答の形だけを決めている。報告の登録は無い
- `config/logging.php`: `LOG_CHANNEL=stack` が `LOG_STACK` の並びへ書く。`single` は `storage/logs/laravel.log`、`daily` は `storage/logs/laravel-日付.log`
- `app/Services/MailSettings.php`: 今の設定で送れるか。デモ中か DB を読めなければ、送れないと答える。送る直前には `OutboundMailer` がもう一度見る
- `app/Exceptions/MailSendFailedException.php` の `guard`: 送信の失敗を、値を持たない例外に変える。今のメールはどれもこれで包む
- `app/Mail/RegistrationNoticeMail.php`: 文だけのメールの手本。`ShouldQueue` を付け、`sendNow` で溜めずに送る
- `app/Services/RegistrationNoticeSettings.php`: `.env` の宛先の形を確かめる手本（`User::emailRules()`）
- `tests/Support/MailConfig.php`・`ProductionBoot.php`: 本番の設定と偽の送信サーバー（127.0.0.1）でメールを試す道具
- `tests/Feature/ErrorScreenTest.php`: エラーの画面が DB を読まないことと、DB が落ちても 500 の画面が出ることの検査

## Plan of Work

U1: 2つの既定を `daily` にする。手順書の「公開する場所」のファイル名の例を日付つきに直し、「新しい版にするとき」に移り方（`.env` の `LOG_STACK` を `daily` に直す。前の `laravel.log` は自動では消えないので、要らなくなったら手で消す）と、残す数の変え方（`LOG_DAILY_DAYS`）を書く。

U2: `withExceptions` に、報告された例外を控える登録を1つ足す。控えるだけで、DB・キャッシュ・送信サーバーに触らない。ログへの記録は止めない。アプリの終わりの処理で、控えた分を取り出して空にし、本番か → 止めていないか → 除く例外でないか → 回数 → 送れる設定か → 宛先、の順に見て送る。知らせを送っている間に報告された例外は、控えない。

手順書には「エラーの知らせ」の節を足す。届く条件、届かない場合（DB の停止、サイトごとの停止、致命的なエラー、デモの間）、宛先の変え方と止め方、届いたらログのどこを見るか。「使いたくなったら」の表にも1行足す。

前からのテストへの影響: 本番の設定でエラーを起こし、送ったメールを数えるテスト（`RegistrationNoticeTest`・`PasswordResetMailTest` など）で、オーナーが居れば1通増えうる。増えたら、そのテストの中で知らせを止める。数の期待を緩めない。

## Concrete Steps

なし（`docs/setup/development.md` と `scripts/verify.sh` のとおり）。

## Validation and Acceptance

例の値: 本番の設定（`https://tulpa.example.net`、偽の送信サーバー）。オーナーは高橋（takahashi@example.net）。U2 の「エラー」は、特に書かなければ、テストの中で足したルートかコマンドが投げる `RuntimeException`。時計は 2027-02-12 10:00（日本時間）。

- [U1] 正常系の通し: `.env.example` のままの設定でログに1行書くと、`storage/logs` に当たる場所に `laravel-2027-02-12.log` ができ、`laravel.log` はできない（一時のディレクトリで確かめる）
- [U1] `LOG_STACK` が無い環境でも同じになる（`config/logging.php` の既定を、環境変数を外して読む）
- [U1] 別々の日のファイルが14個あるとき、次の日に2回書くと、いちばん古い1個が消えて14個になる。`LOG_DAILY_DAYS=30` なら消えない
- [U1] 手順書に、`LOG_STACK=daily` への直し方、前の `laravel.log` を手で消すこと、`LOG_DAILY_DAYS` がある（文書を読むテスト）
- [U2] 正常系の通し: ログインした人が画面を開いてエラーになると、今と同じ 500 の画面が出て、ログに元の例外が1件残り、高橋に1通届く。メールに、サイト名・2027-02-12 10:00・`RuntimeException`・Tulpa のファイルの相対パスと行・ルートの形・`storage/logs` がある（偽の送信サーバーが受け取った中身で見る）
- [U2] 個人情報と秘密が出ない: 招待・パスワードの再設定・面談の補足の3つのリンクの画面で、値に「山田 花子 hanako@example.com」を含む本物の `QueryException` を起こす。件名・本文・ヘッダーのどこにも、氏名・メールアドレス・リンクの値・SQL・例外の文・サーバーの絶対パスが無い。ルートは `{token}` などの形のまま出る。宛先の高橋のアドレスは、宛先のヘッダーにだけ出る
- [U2] 名前の無いクラスの例外でも、絶対パスが出ない。画面の部品（Blade）の中の例外では、元の例外のクラス名も出る
- [U2] コマンドのエラーでも届き、コマンドの名前だけが出る。引数に渡した hanako@example.com は出ない。終了コードと端末の表示は今のまま
- [U2] `schedule:run` から動かした `tulpa:send-interview-reminders` が失敗で終わると届く
- [U2] 404・403・419・422・429・503 と、未ログインの転送、打ち間違えたコマンド名では、届かない
- [U2] 同じエラーが10回起きても1通。1時間たってから起きると、もう1通届く。同じ1時間に、場所の違うエラーが6種類起きると5通で止まる。別々の場所で起きた DB のエラー2つは、2通になる
- [U2] オーナーが2人なら、2人に1通ずつ届き、互いのアドレスは見えない。1人目への送信が失敗しても、2人目に届く。オーナーのほかの人には届かない
- [U2] `FAILURE_NOTICE_ADDRESS` が空か、項目が無ければオーナーに、`ops@example.net` ならそこだけに届き、`off` なら届かない。`ops@example` のように形が違えば、オーナーに届く
- [U2] 送信サーバーが応答しない・断る・証明書が正しくないとき、500 の画面と元のログは、知らせが無いときと同じ。足されるログは、宛先も送信サーバーの答えも含まない1行だけ。知らせの失敗は知らせない。次の同じエラーでは、送信サーバーへつながない
- [U2] `MailSendFailedException` を `report()` しても届かない
- [U2] メールを設定していない（`MAIL_MAILER=log`）・暗号化を切った・送信元が見本のままの本番では、届かず、ログの行も増えず、500 の画面は今のまま。`APP_ENV` が `production` でなければ、どの設定でも送らず、キャッシュも使わない
- [U2] デモの間は届かない。リセットの後は届く
- [U2] DB が落ちているときは、500 の画面が今のまま出て、元の例外がログに残り、メールは出ない。`FAILURE_NOTICE_ADDRESS` があっても同じ。キャッシュが書けないときも、画面とログは今のままで、メールは出ない
- [U2] 送信サーバーとの通信は、応答ができた後に始まる（応答ができた時点で、偽の送信サーバーにつないでいない）。1回の要求で控えた分は、次の要求で送り直さない
- [U2] エラーの画面が DB を読まない検査と、DB が落ちたときの検査（`ErrorScreenTest`）が、期待を変えずに通る
- [U2] 手順書に、届く条件、届かない場合（DB の停止・サイトごとの停止・致命的なエラー・デモの間）、宛先の変え方、止め方がある（文書を読むテスト）

CI の MySQL 8.0 と MariaDB 10.6 の両方で通す。

## Idempotence and Recovery

DB を変えない。元に戻すときは、コードを前の版に戻すだけでよい。急いで止めるなら `.env` に `FAILURE_NOTICE_ADDRESS=off` と書く。回数の控えはキャッシュにあり、消えても1通余分に届くだけ。

## Artifacts and Notes

なし。

## Interfaces and Dependencies

- 足す設定: `FAILURE_NOTICE_ADDRESS`（`config/failure_notice.php`）。ほかの場所で `env()` を読まない
- 新しいパッケージ・DB の変更・Cron は無い
- 後の計画で Claude API などの外部サービスを足すとき、その失敗を例外のまま報告すれば、この知らせに届く。利用者へ劣化動作で返す失敗は、ログだけに残す

# 最初のオーナーを、端末を使わず画面からも作れるようにする

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `app/Actions/CreateFirstOwner.php`・`app/Console/Commands/CreateOwnerCommand.php`・`app/Exceptions/`・`app/Http/Controllers/Auth/`・`app/Http/Requests/`・`app/Services/`・`app/View/`・`bootstrap/app.php`・`docs/setup/`・`lang/`・`public/build/`・`resources/views/auth/`・`routes/web.php`・`tests/`
Excluded: `app/Http/Requests/LoginRequest.php`・`app/Services/DemoMode.php`・`app/Services/MailSettings.php`・`tests/Feature/UserRoleTest.php`
レビュー強度: 厳格 — ログインの前に、いちばん強いロール（オーナー）のユーザーを作る入口を新しく開くため（`.agents/PLANS.md`「レビュー強度」の厳格の 1。ロールの付け方と認証の入口）。守りのパスの `CreateFirstOwner`・`CreateOwnerCommand`・`app/Http/Controllers/Auth/` も変える
Milestone: M3
Depends On: 023, 026, 040
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

Tulpa を入れた人が、サーバーの端末を使わずに、ブラウザの画面から最初のオーナーを作れる。画面には、サーバーのファイルに書かれた合言葉を入れる。ファイルを読めない他人は、先に作れない。オーナーが1人でもいれば、画面は無い（404）。

端末のコマンド（`tulpa:create-owner`）は、今のまま使える。

**この計画だけでは、端末なしで始められるようにはならない。** `composer install`・`APP_KEY`・`migrate` が残る。この3つは機能を作らず、手順書で代わりの手段を案内する（理由は `Decision Log`）。

## Source Documents

- `docs/architecture/open-questions.md` の 7.38（メンテナの決定。この計画で足した）、2.31（仮決め。この計画で足した）、7.7・7.10（前の決定）、7.26・2.15（`https://`）、7.36（必須の設定を増やさない）、2.8（回数の制限の弱さ）、2.27（デモ）
- `docs/architecture/access-control-and-roles.md` の 6.24（規則の正本。この計画で足した）、6.5（この計画で直した）、6.6（メールアドレスとパスワード）、6.7（招待の登録の画面の形）、6.4（404）
- `docs/architecture/hosting-and-operations-constraints.md` の 1・4.3（導入の前提）
- `docs/setup/installation.md` の「まず動かす」「最初のオーナーを作る」「公開する場所」「新しい版にするとき」「バックアップ」（今の手順に、端末が要る所を数えた）
- `docs/requirements.md`（最初のオーナーの作り方の記述は見当たらない。変えない）
- `.agents/knowledge/agent-authority.md` の「人が決めること」2（守りのパス）と「PoC の自走」
- 直近の ExecPlan 039・040・041 の `Outcomes & Retrospective`（041: 本番相当の確かめを「確かめ方」に残す形をならった）

## Scope Boundary

含む:

- 最初のオーナーを作る画面（開く・送る）と、合言葉のファイルを作る・比べる・消す仕組み
- `CreateFirstOwner` に、同時に動いても1人しか作らない守りを足す（コマンドにも効く）
- ログイン画面の、オーナーがいない間だけの案内
- 手順書（`docs/setup/installation.md`）の、画面から作る手順と、端末を使えないサーバーでの代わりの手段

含まない:

- 画面から `migrate`・`composer install`・`key:generate` を動かす機能。`vendor` を含めた配布物。要るかはメンテナが決める
- `.env` の項目の追加、DB の変更、新しいパッケージ
- 2人目からのオーナーを作る手段、オーナーのパスワードの決め直し（026 のまま）
- ログインの処理（`LoginRequest`）、Middleware、Gate、ロールの定義の変更
- `bootstrap/app.php` は、合言葉の欄を「入力を残さない欄」に足す必要があるときだけ触る。Middleware と例外の報告の登録は変えない

## Open Questions Check

- 7.38（メンテナの決定）: このとおりに作る
- 2.31（`仮決め`）: この計画で足した。このまま進める
- 7.26（メンテナの決定）: 本番の `http://` では、画面は止め、端末は残す。同じ形にする
- 7.36（メンテナの決定）: 設定を足さない。手順は最短にする
- 7.10（メンテナの決定）: オーナーがいれば作らない。画面も同じ
- 判断待ち: 端末なしで `migrate` などを行う機能を作るか。この計画は作らない側で進められるので、止めない（報告で人に返す）

## Terminology Check

`AGENTS.md` の用語と衝突しない。画面と手順書の言葉は「合言葉」「最初のオーナーを作る」。

## Design Priority

`AGENTS.md` → `docs/requirements.md` → 上の設計書 → この ExecPlan。例外なし。

## Autonomy and Stop Conditions

AI が決めてよい: URL、クラスとファイルの名前と分け方、合言葉のファイルの名前と中の書き方、排他の取り方、画面と手順書の文、テストの書き方。

止まって `human` へ渡す:

- 6.24 に無い形で、オーナーを作れる道が増える（合言葉なしで通る場合、オーナーがいても通る場合を作らないと実装できない）
- `Excluded` のファイルか、Middleware・Gate・ロールの定義を変えないと作れない
- コマンドの今のテスト（`CreateOwnerCommandTest`・`CreateOwnerTerminalTest`）と `UserRoleTest` の期待を変えないと通らない
- 画面から `migrate` などを動かす機能が要ると分かった

## Quality Gates and Review

- 単位ごとに `bash scripts/verify.sh`（全スイート。MySQL 8.0 と MariaDB 10.6 は CI）と、独立した `reviewer`（Fable）のレビュー
- U1 のレビューで必ず見る:
  - オーナーがいるのに作れる道、合言葉なしで作れる道が無いか（開く・送る・同時・DB の状態が途中で変わる場合）
  - 合言葉の値が、画面・応答のヘッダー・セッション・ログ・例外の呼び出しの記録・エラーの知らせ（041）に出ないか
  - 合言葉のファイルを同時に作ったとき、導入者が読んだ値が後から変わらないか
  - コマンドの動きが変わっていないか。排他を足したことで、コマンドが黙って待ち続けないか
  - ログイン画面の案内が、DB を読めないときにログイン画面を壊さないか（今も、デモの帯が DB を読む）

## Progress

- [ ] U1: オーナーがいない間だけ、合言葉つきの画面から最初のオーナーを作れる。同時に送っても1人。ログイン画面に案内が出る
- [ ] U2: 手順書に、画面から作る手順と、端末を使えないサーバーでの代わりの手段を書く

## Surprises & Discoveries

計画作成時に、コードと手順書を読んで分かったこと（動かしては確かめていない）:

- `CreateFirstOwner` に排他は無い。オーナーがいるかを見てから作るので、2つが同時に動くと、別々のメールアドレスで2人できうる。コマンドは端末から1人が打つので、今まで表に出なかった。画面にすると、外から同時に送れる
- 「まず動かす」で端末が要るのは4つ: `composer install`・`key:generate`・`migrate`・`tulpa:create-owner`。この計画が画面に移すのは最後の1つだけ。「新しい版にするとき」の `migrate` と `down`・`up` も端末が要る
- ログイン前の画面の枠（`layouts::guest`）は、既定でデモの帯を出し、DB を読む
- 入力の誤りで戻るとき、Laravel が初めから欄に戻さないのは、パスワードの3つの欄だけ。合言葉の欄は、足さないと戻る
- `LinkIssuance::REFUSAL` の文は「リンクを出せません」で、この画面には合わない。判定は使い、文は別に持つ

## Decision Log

- Decision: 規則は `access-control-and-roles.md` 6.24 に置き、細部の理由・採らなかった案・弱さ・覆すと変わるものは `open-questions.md` 2.31 に置く。この計画には写さない
  Rationale: 1つの決定は1か所。メンテナの決定（7.38）と AI の仮決め（2.31）を、設計書の側で分けて書いた
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 強度は厳格
  Rationale: ログインの前に、オーナーを作る入口を開く。合言葉の守りを誤ると、他人がオーナーになり、全部のデータを見られる。誤りは外から見えにくい
  Alternatives: 重要（設計書どおりにルートを足すだけ、と読む）。オーナーというロールの付け方そのものなので採らない
  弱さ: PoC の自走の間は、厳格でも AI が了承してマージする。独立レビューが見落とすと、人が見ないまま入る。リリースの前の、認証と権限の点検の対象にする。覆すと変わるもの: 状態行だけ
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: `composer install`・`APP_KEY`・`migrate` を端末なしで行う機能は、この計画に入れない。手順書で代わりの手段を案内する
  Rationale: メンテナが決めたのは、最初のオーナーの作成（7.38）。画面から `migrate` を流す入口は、ログインの前に DB を変えられる入口で、この計画より危険が大きい。AI は勝手に足さない
  Alternatives: 合言葉つきの画面で `migrate` も流す（同じ合言葉で守れるが、`vendor` が無ければ画面そのものが動かないので、端末なしにはまだ届かない）。`vendor` を含めた配布物を作る（配布の形を決める話で、この計画より大きい）
  弱さ: この計画が済んでも、端末なしで始めるには、導入者が手元の PC か Cron で3つを済ませる必要がある。代わりの手段は、実際のレンタルサーバーで確かめていない（手順書にもそう書く）。覆すと変わるもの: 新しい計画が要る。この計画の画面は、そのまま使える
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 同時に動いても1人しか作らない守りを、`CreateFirstOwner` の中に足す。画面もコマンドも、この1つを通す
  Rationale: 排他は今は無い（`Surprises & Discoveries`）。入口ごとに守ると、片方が抜ける。取り方（名前つきのロックなど）は実装で決める。手本は `RegisterEngineerLead` と `StartDemo`
  Alternatives: オーナーが1人だけになる制約を DB に足す（表を変える。2人目のオーナーを作る将来の道も塞ぐ）
  弱さ: 守りのパスのファイルを変える。コマンドの動きは、同時に動いたときのほかは変えない。覆すと変わるもの: `CreateFirstOwner` の中だけ
  Date/Author: 2027-01-02 AI（計画作成時）
- Decision: 2単位に分ける。U1 が画面と守り、U2 が手順書
  Rationale: U1 だけで、開発環境の画面で仮決めを確かめられる。手順書は、画面の URL とファイルの場所が決まってから書く
  Date/Author: 2027-01-02 AI（計画作成時）

## Outcomes & Retrospective

未記入。

## Context and Orientation

- `app/Actions/CreateFirstOwner.php`: 最初のオーナーを作る処理。入力の検査と、オーナーがいるかの確かめを持つ。守りのパス
- `app/Console/Commands/CreateOwnerCommand.php`: 端末の入口。守りのパス
- `routes/web.php` の `guest` のまとまり: ログイン前の画面。ブラウザに残させない指定がかかる
- `app/Http/Controllers/Auth/InvitationController.php` と `resources/views/auth/invitation.blade.php`: パスワードを決める画面の手本。登録の後はログイン画面へ送る（`Notice`）。`OldInputScreen::keepOnlyFor` の使い方もここ
- `app/Services/LinkIssuance.php`: 本番で `APP_URL` が `https://` で始まるかの判定
- `tests/Support/RouteAccess.php`: 誰が開けるかの表。ルートを足すと行が要る。`NoStoreTest` はこの表から、残させない指定を見る
- `tests/Support/ParallelProcesses.php` と `tests/Feature/DemoRaceTest.php`: 同時に動かすテストの手本
- `tests/Feature/CreateOwnerCommandTest.php`・`CreateOwnerTerminalTest.php`: コマンドの今の期待。変えない

## Plan of Work

U1: `guest` のまとまりに、開く・送るの2つのルートを足す。どちらも、最初にオーナーがいるかを見て、いれば 404 にする。いなければ、`https://` の判定、合言葉のファイルの用意、フォームの順に進む。送られたら、合言葉を比べてから `CreateFirstOwner` を通す。`CreateFirstOwner` は、排他の中でオーナーがいるかを見直してから作り、できたら合言葉のファイルを消す。規則は 6.24 のとおり。合言葉を受け取る引数には `#[SensitiveParameter]` を付ける。ログイン画面に案内を足す。`RouteAccess` の表に行を足す。

U2: `docs/setup/installation.md` に書く。「最初のオーナーを作る」に画面の手順（URL、合言葉のファイルの場所、読み方、うまくいかないとき）。新しい節「端末を使えないサーバーで始める」に、残る3つ（`vendor`・`APP_KEY`・`migrate`）の代わりの手段と、それを実際のレンタルサーバーでは確かめていないこと、新しい版にするときも `migrate` が要ること。「まず動かす」には、その節への1行だけを足す（最短の手順を長くしない）。先に「公開する場所」の確かめをするよう書く。

## Concrete Steps

なし（`docs/setup/development.md` と `scripts/verify.sh` のとおり）。

## Validation and Acceptance

例の値: 本番の設定（`APP_URL` は `https://tulpa.example.net`）。作る人は高橋（takahashi@example.net、パスワードは14文字）。「画面」は最初のオーナーを作る画面、「ファイル」は合言葉のファイル。特に書かなければ、オーナーがいない DB から始める。

- [U1] 正常系の通し: 画面を開くと 200 でフォームが出て、ファイルが1つできる。ファイルの値と高橋の名前・メールアドレス・パスワードを送ると、ログイン画面へ送られ、オーナーが1人できている。ログインはしていない。ファイルは消えている。続けて、そのメールアドレスとパスワードでログインできる
- [U1] オーナーが1人でもいれば、開いても送っても 404 で、本文は存在しない URL の 404 と同じ。ファイルは作られない。残っていたファイルの正しい値を送っても、ユーザーは増えない
- [U1] エージェントだけがいてオーナーがいない DB では、通しが通る
- [U1] 合言葉が違う・空のときは、ユーザーが増えず、画面に合言葉の誤りだけが出る。同時に送った短いパスワードの誤りは出ない。ファイルは残り、値は変わらない
- [U1] 合言葉の前後に空白か改行が付いていても通る
- [U1] 画面を2回開いても、ファイルの値は変わらない。値は32文字以上の英数字で、消して作り直すと別の値になる
- [U1] ファイルを PHP として実行しても、何も出力されない。ファイルは、受け取ったファイルのディスク（`storage/app/private`）の外にある
- [U1] 画面の HTML と応答のヘッダーに、合言葉の値とサーバーの絶対パスが無い。ファイルの相対パスはある
- [U1] 合言葉が合っていて、ほかの入力に誤りがある（確認と違う・11文字・73バイトのパスワード、全角のメールアドレス、使用中のメールアドレス）ときは、ユーザーが増えず、誤りが出る。名前とメールアドレスは欄に戻り、合言葉とパスワードは戻らない。ファイルは残る
- [U1] 正しい合言葉で、別々のメールアドレスを2つ同時に送ると、オーナーは1人だけできる。画面とコマンドが同時でも、コマンドが2つ同時でも、1人だけ（`ParallelProcesses`）
- [U1] コマンドの今のテスト（`CreateOwnerCommandTest`・`CreateOwnerTerminalTest`）が、期待を変えずに通る。コマンドで作ったとき、ファイルが残っていれば消える
- [U1] ファイルを消せないとき: オーナーはでき、ログイン画面へ送られ、消せなかったことがログに1行残る。その行に合言葉の値は無い。その後に画面を開くと 404
- [U1] ファイルを書けないとき: フォームは出ず、`storage` に書けるようにする案内が出て、ログに残る。送ってもユーザーは増えない
- [U1] 本番で `APP_URL` が `http://` で始まるとき: フォームは出ず、HTTPS の設定のしかたが出る。ファイルは作られない。形の正しい送信でもユーザーは増えない。同じ設定で、コマンドでは作れる。`APP_ENV` が `production` でなければ、`http://localhost` でも通しが通る
- [U1] 同じ IP から、開く・送るを合わせて1分に31回目は 429。登録リンクを30回開いた直後でも、画面は開ける
- [U1] ログイン画面に、オーナーがいない間だけ、画面へのリンクが出る。オーナーがいれば出ない
- [U1] ログインしている人（オーナーがいない DB のエージェント）が開くと、自分の入口へ送られる
- [U1] `RouteAccess` の表に、開く・送るの2行がログイン前の画面としてあり、`RouteAccessTest` と `NoStoreTest` が通る。画面の応答の `Cache-Control` は `no-store, private`
- [U1] 登録リンクの画面で入力を誤った直後に、戻らずにこの画面を開いても、その入力と誤りの文は出ない。逆も同じ（`OldInputScreenTest` に足す）
- [U1] ブラウザのテストで、作った後に「戻る」を押しても、名前とメールアドレスの入ったフォームが出ない
- [U1] 画面から作ると、できたユーザーの番号と IP アドレスの入った1行がログに残る。名前・メールアドレス・合言葉・パスワードは、ログにも、作る処理で起こした例外の呼び出しの記録にも無い
- [U1] DB に届かないとき・`users` の表が無いときは、今と同じ 500 のエラーの画面になり、ファイルは作られない
- [U2] 手順書の「最初のオーナーを作る」に、画面の URL、ファイルの場所、値を写して入れること、作った後にファイルが消えることがある。ファイルの場所は、画面に出す相対パスと同じ（両方を読むテスト）
- [U2] 手順書に「端末を使えないサーバーで始める」の節があり、次がある: この画面だけでは端末なしで始められないこと、`vendor`・`APP_KEY`・`migrate` の代わりの手段、その手段を実際のレンタルサーバーで確かめていないこと、新しい版にするときも `migrate` が要ること、先に「公開する場所」を確かめること（文書を読むテスト）
- [U2] 手順書に、うまくいかないときの見方がある: 404（オーナーが既にいる）、ファイルが見つからない（`storage` に書けない）、HTTPS でない、エラーの画面（表がまだ無い）
- [U2] 「まず動かす」の手順の行数は増えず、足すのは新しい節への1行だけ。`.env.example` に項目は増えていない（`EnvExampleTest` が期待を変えずに通る）

CI の MySQL 8.0 と MariaDB 10.6 の両方で通す。

## Idempotence and Recovery

DB を変えない。元に戻すときは、コードを前の版に戻す。合言葉のファイルが残っていても、害は無い（画面が無ければ使えない）。手で消してよい。

画面を急いで閉じたいときは、コマンドでオーナーを作る（オーナーがいれば 404）。

再開するときは、この ExecPlan の作業ブランチで `Progress` を見て、`bash scripts/verify.sh` が通ることを確かめてから続ける。

## Artifacts and Notes

なし。

## Interfaces and Dependencies

- 足す公開の URL: 最初のオーナーを作る画面（開く・送る）。手順書に書くので、公開した後は変えない
- 足すファイル: 合言葉のファイル（`storage/` の下。名前は実装で決め、画面と手順書に同じものを出す）
- 新しいパッケージ・DB の変更・`.env` の項目・Cron は無い

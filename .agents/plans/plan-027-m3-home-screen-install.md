# Tulpa をスマホのホーム画面に置き、アプリのように開けるようにする

Status: done
Autonomy Level: B（実行＋報告）
Scope: `app/Http/Controllers/`・`app/View/`・`docs/setup/installation.md`・`lang/`・`public/app-icons/`・`public/build/`・`public/favicon.ico`・`resources/icons/`・`resources/views/components/`・`resources/views/engineer/profile/`・`resources/views/errors/`・`resources/views/layouts/`・`routes/web.php`・`tests/`
Excluded: `.agents/skills/`・`.claude/`・`.github/`・`AGENTS.md`・`app/Http/Controllers/Agent/`・`app/Http/Controllers/Auth/`・`app/Http/Controllers/Client/`・`app/Http/Controllers/Engineer/`・`app/Http/Middleware/`・`app/Policies/`・`app/Providers/`・`bootstrap/`・`composer.json`・`composer.lock`・`config/`・`database/`・`docs/architecture/`・`docs/notes/`・`docs/requirements.md`・`package.json`・`package-lock.json`・`public/.htaccess`・`scripts/`・`tests/Feature/UserRoleTest.php`
レビュー強度: 重要 — 個人情報と契約の条件が出る全画面の、端末への残し方を変え、誰でも開けるルート（マニフェスト）を足すため（`.agents/PLANS.md`「レビュー強度」の重要の1・5）。ログイン・ロール・Middleware と Gate の登録・既存のルートの制限は変えず、厳格の項目に触れない
Milestone: M3
Depends On: 007, 008, 018
Approved: 2026-12-29 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

スマホのホーム画面に Tulpa のアイコンを置ける。押すと、アドレス欄の無い1つのアプリとして開き、ログインしていれば自分の入口が出る。エンジニアは、そこから作業開始・作業終了を記録できる。

アドレス欄や再読み込みのボタンが無くても、エラーの画面で行き止まりにならない。同じ端末でログアウトした後に「戻る」を押しても、前の人の画面は出ない（iPhone は実際の端末で確かめる）。

確かめ方: ブラウザテスト（U2・U3）が、ログアウトの後の「戻る」と、エラーの画面からの復帰を通す。実際の端末での見え方は、HTTPS の環境ができたら人が見る（`open-questions.md` 2.13 の「確かめ方」）。

## Source Documents

- `AGENTS.md`、`docs/requirements.md`「3.5」「4.1.2」「6.1」「6.2」「6.5.4」— MVP の必須はホーム画面への追加。オフラインの保持と同期は将来
- `docs/architecture/ui-and-screen-design.md`「5.4」— この計画の規則の正本
- `docs/architecture/open-questions.md`「2.13」— この計画の仮決めと、人の判断が要る点
- `docs/architecture/workflows/work-record-and-report-design.md`「3.2」— オンライン前提
- `docs/architecture/hosting-and-operations-constraints.md`「2.2」「2.3」「3.4」— 本番でビルドしない。PWA の通知はオプション
- `docs/architecture/access-control-and-roles.md`「6.4」、`docs/notes/legal-guardrails-for-outsourcing.md`「3.4」「4.2」
- `docs/architecture/mvp-implementation-roadmap.md`「4.3」の分割案 5・6
- ExecPlan 007・008（ログインと、枠のレイアウト）、016・017・018 の `Outcomes & Retrospective`
- ブラウザの仕様。確かめた結果は `Artifacts and Notes`

## Scope Boundary

やることは `Plan of Work` のとおり。表・列・依存パッケージは足さない。`app/Http/Controllers/` で足せるのは、マニフェストを返すものだけ。`resources/views/engineer/profile/` は案内の追加だけ。

やらないこと:

- 差戻しのプッシュ通知。鍵の管理、外部の配信サービスへの送信、依存パッケージの判断が要り、目的も違う。ロードマップ M3 の分割案 5 の残りに置いた
- Service Worker、オフラインの表示、入力の保持と同期
- ダッシュボードの整理（分割案 6）
- ログインの続く長さの変更と「ログインしたままにする」（2.13 の「人の判断が要る点」）
- 独自のインストールのボタン。Android の一部のブラウザでしか動かない
- 導入者がアイコンを画面から差し替える機能
- サブディレクトリでの設置を、Tulpa 全体で保証すること。この計画は、足す物がサブディレクトリでも壊れないことまで
- HTTPS をプロキシが終端する環境での、Tulpa 全体の動作の保証。既にある CSS やリンクの URL は `http://` になりうる。この計画は、足すマニフェストとアイコンの URL が壊れないことまで

## Open Questions Check

この計画を止める `未解決` は無い。2.13 の `仮決め` で進める。同じ節の「人の判断が要る点」は、どれも今の動きと要件の文面を変えずに進め、答えがどれでもこの計画の物は作り直さない。

## Terminology Check

`AGENTS.md` の用語と衝突しない。画面では「PWA」「インストール」でなく「ホーム画面に追加」と書く。エンジニアのタブの「ホーム」と紛れるので、端末の側は必ず「ホーム画面」と書く。

## Design Priority

`AGENTS.md` → `docs/requirements.md` → 上の設計書 → `docs/notes/` → この ExecPlan。要件 6.1 の表の文面との食い違いは `open-questions.md` 2.13。

## Autonomy and Stop Conditions

AI が決めてよいこと: アイコンの図柄と色、ファイルの名前と分け方、マニフェストの任意の項目、エラーの画面と案内の文言、部品の分け方、テストの分け方。

止めて人に渡す条件:

- Service Worker・依存パッケージ・外部への通信が要ると分かった
- ログイン・セッションの設定・Middleware の登録・既存のルートの制限を変える必要が出た
- アイコンに、他人が作った素材（フォントの字形・アイコン集・画像生成の出力を含む）を使う必要が出た
- 2.13 の仮決めか `docs/requirements.md` を変える必要が出た（`docs/architecture/` は `Excluded`。直しは別の PR にし、それを待たない単位を先に進める）
- 検証とレビューのループが3回で収束しない

## Quality Gates and Review

単位ごとと完了時に `bash scripts/verify.sh` を全スイートで通す（合否の見方は `execplan-run`）。

レビューで見てほしい点:

- 誰でも開けるマニフェストとアイコンに、利用者や会社の情報が入っていないか
- 残させない指定が、今後足す画面にも自動でかかる場所にあるか。ファイルの取り出しやリダイレクトを壊していないか
- エラーの画面が、例外の文やデータの有無を漏らさないか。DB が落ちているときの 500 で、画面を作る途中でもう一度失敗しないか
- 案内の文が、稼働の記録や利用の指示・催促に読めないか

## Progress

- [x] U1: （2026-12-29 16:09 JST）マニフェストとアイコンを置き、ホーム画面に追加できるようにする。検証: `scripts/verify.sh` 全スイート通過（f88d433、dirty: false）。レビュー: 1回で合格（修正必須0、推奨1。URL の書き換えが要ることを U3 の導入手順に書く）
- [x] U2: （2026-12-29 16:54 JST）画面を端末に残させず、ログアウトの後の「戻る」で前の人の画面を出さない。検証: `scripts/verify.sh` 全スイート通過（564ead1、dirty: false）。レビュー: 1回で合格（修正必須0、推奨3はこの記録で反映）
- [x] U3: （2026-12-29 20:03 JST）エラーの画面から入口へ戻れるようにし、ホーム画面への追加の案内を置く。検証: `scripts/verify.sh` 全スイート通過（2e461a3 と、`main` を取り込んで仕上げた f8723b5。どちらも dirty: false）。レビュー: 1回で合格（修正必須0、推奨1は f8723b5 で反映）

## Surprises & Discoveries

- Observation: ビューに `absolute` という語（名前付き引数の `absolute: false`）を書くと、Tailwind の走査が拾い、使わない `.absolute` が生成物に入る。`route('manifest', [], false)` と書いて避けた。
  Evidence: U1 で `sail npm run build` の生成物の差分に出た。
- Observation: `response()->download()` は既定で `public` を付け、`private, no-store` を渡しても `no-store, public` に変える。U2 の指定のグループの中に置けば `no-store, private` に直り、外に置くと直らない。`cache.headers` は、応答が自分で付けた `private` を消さない。
  Evidence: `tests/Feature/NoStoreTest.php` の取り出しの4通り（ccbcb2c）。
- Observation: ビューの描画が失敗すると（例: `public/build/manifest.json` が無い配置）、Laravel は標準の英語の画面へ落とし、戻るリンクが無い。例外の文やパスは出ない。405 など、画面を作っていない番号も標準の画面のまま。
  Evidence: U3 の独立レビュー（フレームワークの `renderHttpException` の読み取り）。
- Observation: 存在しない URL の 404 は `web` のグループを通らず、セッションを始めない。エラーの画面の枠は、DB もセッションの保存先も読まない形にした。
  Evidence: `tests/Feature/ErrorScreenTest.php`。

## Decision Log

- Decision: PWA とダッシュボードの整理を分け、先に PWA のホーム画面への追加だけを 027 にする。プッシュ通知も分ける。
  Rationale: 3つは目的が違う。ホーム画面への追加は MVP の必須で、`main` にある物だけで作れる。ダッシュボードの残りの中心は初回連絡の項目で、登録フォーム（分割案 7）が無いと作れない。プッシュ通知は、人の判断が要る点が多い。
  Alternatives: 1つの計画にする（いちばん遅い依存に全部が待たされる）。ダッシュボードを先にする（今作れる分は 013・016・017 で済んでいる）。
  Date/Author: 2026-12-29 AI（計画作成時）
- Decision: M3 の PWA の計画を、2026-12-29 に作る。
  Rationale: 同日のメンテナの決定。夜の間に作る計画として、選択肢「PWA とダッシュボードの整理」を選んだ。依存する 007・008・018 は `main` にある。
  Date/Author: 2026-12-29 AI（メンテナの決定を記録）
- Decision: 仮決め: Service Worker を置かない。
  Rationale: ホーム画面への追加に要らず、オフラインは要件が将来に送っている。置かなければ、個人情報のキャッシュ、更新の後に残る古い画面、消し忘れた Service Worker の問題が、どれも起きない。
  Alternatives: 「通信できません」の画面だけを持つ（通信できないときの表示は良くなるが、更新と削除の管理が増える。プッシュ通知で要るときに一緒に決められる）。
  Date/Author: 2026-12-29 AI（計画作成時）
- Decision: マニフェストは静的なファイルでなくルートで返し、中の URL はマニフェストからの相対で書く。
  Rationale: 名前を `APP_NAME` に合わせられ、画面のヘッダーと食い違わない。サーバの MIME の設定にも頼らない。相対なら、サブディレクトリでも、HTTPS をプロキシが終端して Laravel が http と見なす環境でも、開く先が狂わない。`<head>` に足すリンクも、同じ理由で `http://` から始まる URL にしない。
  Alternatives: 静的なファイル（名前が固定になる）。絶対 URL（上の2つの環境で壊れる）。
  Date/Author: 2026-12-29 AI（計画作成時）
- Decision: 残させない指定は、Laravel に組み込みのルートのミドルウェア（`cache.headers`）を、`routes/web.php` のログイン前と後のグループにかける。
  Rationale: 自作のミドルウェアも `bootstrap/` の登録も要らず、グループに足した画面へ自動でかかる。付くのは GET・HEAD で成功（2xx）の応答だけ（`SetCacheHeaders` を読んで確かめた）。今の画面で個人情報を出すのは GET の 200 だけなので足りる。
  Alternatives: 自作して全体に登録する（認証と同じ場所を触る）。ログアウトの応答でブラウザのデータを消させる（対応がブラウザで分かれ、HTTPS でしか効かない）。
  Date/Author: 2026-12-29 AI（計画作成時）
- Decision: 仮決め: アイコンは、文字の字形を使わない単純な図形を、この作業で SVG に描き起こす。PNG はそこから作り、両方をリポジトリに置く。
  Rationale: 他人の素材を含めなければ、リポジトリの MIT ライセンスのまま配れる。元の SVG があれば作り直せる。
  Alternatives: フォントの「T」を使う（字形のライセンスの確認が要る）。人が用意するまで待つ（後から差し替えられるので待つ理由が無い）。
  Date/Author: 2026-12-29 AI（計画作成時）
- Decision: 案内は、エンジニアの「プロフィール」に文で置く。ホームには出さない。
  Rationale: 毎日記録するのはエンジニアで、設定に近い内容。ホームに出すと、要件 5.2.1 の「それ以外は何も出さない」に反する。
  Alternatives: 全員に案内の画面を足す（ルートと導線が増える。ほかのロールもホーム画面に追加はできる）。
  Date/Author: 2026-12-29 AI（計画作成時）
- Decision: 着手の了承を転記する。
  Rationale: 2026-12-29 に選択肢で「計画 027（スマホのホーム画面への追加、PR #67、強度は重要）の着手を了承する？ ログインや権限は変えない。「戻る」で書きかけが消えることがある、圏外では開けない、iPhone は実機で未確認、という弱さがある。」と聞き、メンテナが「了承する（推奨）」を選んだ。その選択肢の説明は「要件 6.1 の表は「オフラインは将来」に合わせて直し、ログインの長さは今の無操作120分のまま実機で見て決める」。見せたコミットは 8a75ffcc5bcc52e2cc9a2f0fde3cd79fecdd202e。了承に条件は付いていない。質問の前に示したもの: 強度、できること、変える範囲（レイアウト・エラーの画面・プロフィール画面・アイコン・導入手順・誰でも開けるルート1本）、変えない範囲（ログイン・ロール・既存の画面の権限・DB・設定・依存）、弱さ。`Scope`・`Excluded` は要約で示し、パスの一覧そのものは示していない。`open-questions.md` 2.13 の「人の判断が要る点」の2つは、上の選択肢の説明のとおり、どちらも案1に決まった。2.13 の解消と言い回しの直し、要件 6.1 の表の直しは、この PR に入れず、後で別の PR で行う。
  Date/Author: 2026-12-29 AI（統括役から伝えられた回答を転記）

- Decision: 着手の了承の記録を訂正し、確かめ直した了承を転記する。
  Rationale: 上の了承の記録に「質問の前に示したもの: 強度、できること、変える範囲、変えない範囲、弱さ」とあるのは誤り。最初の質問の前に統括役は本文を出しておらず、示したのは質問の文と選択肢の説明だけだった。気づいた後、同じ 2026-12-29 に本文で内容を示して確かめ直した。聞いた文は「計画 027（スマホのホーム画面への追加、重要、8a75ffc）。上に出した変える範囲・変えない範囲・弱さを見たうえで、着手の了承はそのままでよい？ 実装はもう始めている。」、答えは「了承のままでよい（推奨）」。見せたコミットは 8a75ffcc5bcc52e2cc9a2f0fde3cd79fecdd202e。条件は付いていない。本文で示したもの: 変える範囲（全画面の共通の枠、エラーの画面、プロフィール画面の案内、アイコン、導入手順、誰でも開けるルート1本）、変えない範囲（ログイン、ロール、既存の画面の権限、DB、設定、依存パッケージ）、弱さ（「戻る」で少し待ち、書きかけが消えることがある。長い入力の途中で別のアプリへ切り替えても消えることがある。圏外では開けない。iPhone は実機で未確認で、追加の後にもう一度ログインが要ることがある）。
  Date/Author: 2026-12-29 メンテナ（転記: AI）
- Decision: マニフェストの URL は `/manifest.webmanifest`。`id`・`theme_color`・`background_color` は書かない。
  Rationale: `id` は相対で書くとサイトのルートを基準に解かれ、省けば `start_url` と同じになる。色は、明暗の両方に合う1色が無い。
  Alternatives: 静的なファイルに見えない URL（拡張子が無いと、何を返すルートか分かりにくい。同梱の `.htaccess` は実在しないファイルを Laravel へ渡すので届く）。
  Date/Author: 2026-12-29 AI（U1）
- Decision: 018 の既存のブラウザテストの「「戻る」でブラウザが前の画面を出す」という前提を、「サーバから読み直す」に変える。
  Rationale: 「戻る」で前の画面を出さないことが、この計画の目的そのもの。別の画面の保存を上書きしない検査（拒否の文、今の内容と送った内容の並び、DB が変わらないこと、もう一度の保存）は全部残し、古い画面からの送信は、読み直しの後に別の画面でもう一度保存して作る。版の照合を外すと、直した後のテストが落ちることを確かめた（564ead1）。
  Date/Author: 2026-12-29 AI（U2）

## Outcomes & Retrospective

2026-12-29 完了。スマホのホーム画面に Tulpa のアイコンを置ける。ログアウトの後に「戻る」を押しても、前の人の画面は出ない。エラーの画面（404・419・429・500・503）から、最初の画面へ戻れる。追加のしかたは「プロフィール」と導入ガイドにある。受け入れ条件は満たした。PR の CI は、この記録の時点では未確認で、マージの前に確かめる。

残したこと:

- 実際の端末で見ること（`docs/architecture/open-questions.md` 2.13 の「確かめ方」）。iPhone の「戻る」とログインの引き継ぎ、長い入力の途中での切り替え、追加のメニューの名前。HTTPS の検証用の環境が要る
- 405 などの番号の画面は、標準のまま。困る場面が出たら、同じ枠（`layouts/error`）で足す

学び:

- 1つの計画が画面の残し方を変えると、ほかの計画のテストの前提（「戻る」で前の画面が出る）が変わる。守る検査を残して、前提だけを直す
- 了承を聞く前に、変える範囲と弱さを本文で見せる。質問の文と選択肢の説明だけでは足りず、聞き直しになった

## Context and Orientation

- 全画面の枠は `layouts/base`。`guest`（ログインと 403）と `app`（ログイン後）が使うので、`<head>` の追加はここの1か所で済む
- `/`（`home`）は、ログインしていればロールの入口へ、していなければログイン画面へ送る
- `public/favicon.ico` は中身が空。404・419・429・500・503 は Laravel の標準の画面で、戻るリンクが無い（008 が標準のまま残した）
- CSRF の検査は、同じサイトからの送信をヘッダーで見分けて通すので、HTTPS の新しいブラウザでは、ログインが切れた後の送信は 419 でなくログイン画面になる見込み（コードを読んだだけ。未確認）。ヘッダーを送らない環境では 419 になる
- Apache は `/icons/` をサーバ自身のアイコンに割り当てていることがある。`public/icons/` に置くと届かないおそれがあるので使わない
- マニフェストは、ブラウザがクッキー無しで取りに来る。`web` のグループのままだと、そのたびに空のセッションができる
- マニフェストの `id` は、相対で書くとサイトのルートを基準に解かれる。省けば `start_url` と同じになる
- ビューに固定の色と `style` は書けない（`ViewStyle`）。ルートは `tests/Support/RouteAccess.php`、語は `Terminology` で照合される

並行する計画との重なり:

- `routes/web.php` と `RouteAccess`: 019・022・023・025 と、024・026 のルートの追加は、両方の行を残す。023 が足すログイン前のルートは自分で `no-store` を付けるので、二重でも害は無い
- `auth` のグループの行そのもの: 024（無効になった人の判定）と 026（`auth.session`）も変える見込み。どれかの側を採らず、すべての指定を1つの行に並べ、3つの計画の検査を全部通す。順は 024・026 の決めた順を優先し、この計画の指定はどこにあってもよい
- 022・025 のファイルの取り出しは U2 の指定の中に入る。先に入っていれば、取り出しの既存のテストがそのまま通ることを見る
- エラーの画面: 022 は `errors/413` を足す。U3 はこれを置き換えない。見た目を揃えるのは、後から入る側
- 023 の使えないリンクの画面は、専用の 404。U3 の一般の 404 で置き換えない
- `docs/setup/installation.md`: 022・026 も足す。両方の節を残す
- `lang/` と `public/build/`: `lang/` は両方の行を残す。生成物は手で混ぜず、作り直す

## Plan of Work

**U1**: 全画面からマニフェストをたどれるようにし、Android と iOS のそれぞれが使うアイコンを置く。iOS 用は、端末が角を丸めて透明な所を塗るので、余白まで塗った不透明の画像にする。Android の丸や四角に切り抜く形に備え、大事な図柄を中央に収めた画像も置く。空の `favicon.ico` も差し替える。元の図と作り直し方を `resources/icons/` に残す。

**U2**: ログイン画面と、ログイン後の、GET で 200 を返すすべての画面を、ブラウザに残させない。利用者への不利益は 2.13。

**U3**: 404・419・429・500・503 を、403 と同じ見た目の日本語の画面にし、最初の画面へのリンクを置く。例外の文は出さない。419 と 500 では、直前の操作が保存されていないことがあると書く。あわせて「プロフィール」に、iPhone と Android のそれぞれの追加の手順と、追加した後にもう一度ログインが要ることがあると書く。`docs/setup/installation.md` には、HTTPS が要ること、名前は `APP_NAME` で決まること、iPhone では名前とアイコンを変えても追加し直すまで変わらないことがある点を書く。

## Concrete Steps

PNG は、開発環境に既にある Playwright の Chromium で SVG を描いて作る。依存パッケージは足さない。手順は `resources/icons/` の説明に書く。ほかは `docs/setup/development.md` と `scripts/verify.sh` のとおり。

## Validation and Acceptance

- [U1] 未ログインでマニフェストを開くと 200 で、`Content-Type` は `application/manifest+json`、`Set-Cookie` は無い。`APP_NAME` が「架空エージェント」なら、`name` と `short_name` は「架空エージェント」。`display` は `standalone`。値に `http://`・`https://` と、`/` で始まる URL が無い
- [U1] エンジニアでログインして開いても、未ログインと同じ中身が返る
- [U1] マニフェストの `icons` に、192×192 と 512×512 の通常の画像と、512×512 の切り抜き用（`maskable`）がある。どのファイルもあり、実際の画素数が宣言と一致する。iOS 用は 180×180 で、透明な画素が無い（全画素が不透明な）PNG。`favicon.ico` は空でない
- [U1] ログイン画面、3つの入口（`/engineer`・`/agent`・`/client`）、403 の画面の `<head>` に、マニフェストと iOS 用のアイコンへのリンクが1つずつある。この計画が `<head>` に足すリンクは、どれも `http://`・`https://` で始まらない
- [U1] `/tulpa/` の下に置いた形の要求（スクリプトの場所が `/tulpa/index.php`）でログイン画面を開くと、上のリンクは `/tulpa/` の下を指す。マニフェストの `start_url`・`scope`・アイコンを、マニフェストの URL を基準に解くと、`/tulpa/`・`/tulpa/`・`/tulpa/` の下のファイルになる
- [U1] どの画面も Service Worker を登録しない（ブラウザで、登録の一覧が空）
- [U2] ログイン画面と、4ロールそれぞれの入口の応答の `Cache-Control` に `no-store` がある。`RouteAccess` の表で未ログイン用・ログイン用・ロール用の GET のルートすべてに指定がかかっている（応答に付くのは 200 のとき）。同じ検査に、指定の無いルートをテストの中だけで渡すと、違反として返る
- [U2] 正常系の通し（ブラウザ）: エンジニア「山田 花子」でログインし、ホームで作業開始を記録し、「契約」へ進み、ログアウトする。「戻る」を押すとログイン画面が出て、「山田 花子」と契約の案件名はどこにも無い。続けて別のエンジニア「佐藤 次郎」でログインすると、出る氏名は「佐藤 次郎」だけ
- [U2] ログインの失敗の後に出るメールアドレスの残りと誤りの文、入力の誤りで戻された画面の入力の残りは、これまでどおり出る
- [U2] 生成物の CSS とアイコンには `no-store` が付かない
- [U3] 存在しない `/engineer/xxx` は 404、CSRF の検査に通らない送信は 419、制限を超えた要求は 429、処理中の例外は 500、メンテナンス中は 503 のまま、どれも日本語の見出しと、最初の画面へのリンクがある。例外の文、クラス名、ファイルのパスは出ない（`APP_DEBUG=false`）
- [U3] 他人の契約を開いたときの 404 と、存在しない契約の 404 は、本文が同じ（`access-control-and-roles.md`「6.4」）
- [U3] DB につながらない状態で起きた 500 でも、同じ 500 の画面が出る。ログイン中かどうかを調べに行かない
- [U3] ログインが切れた後に、開いたままのホームから作業開始を送ると、ログイン画面か 419 の画面になり、稼働記録は増えない。どちらからもログインへ進める
- [U3] 狭い画面のブラウザで、エンジニアが存在しない URL を開き、リンクだけで自分のホームへ戻れる
- [U3] エンジニアの「プロフィール」に、iPhone と Android の追加の手順がある。スキルシートの登録・編集の入口は、これまでどおり動く。ホームには案内が出ない
- [U3] 足した画面で `PageSmoke` と `Readability` の検査が通る。`bash scripts/verify.sh` が全スイート通過で終了コード 0

## Idempotence and Recovery

データベースを変えないので、変更を戻せば元に戻る。Service Worker を置かないので、戻した後に端末へ残って動き続ける物も無い。端末に追加済みのアイコンは残り、押すと普通に開く。中断したら `execplan-run` の手順で再開する。

## Artifacts and Notes

2026-12-29 に公開の文書で確かめたこと:

- Chromium 系のインストールの条件は、名前、192px と 512px のアイコン、`start_url`、`display`、HTTPS（`localhost` は例外）。Service Worker は要らない。<https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps/Guides/Making_PWAs_installable>
- iOS 16.4 以降は、Safari と主なブラウザの共有メニューから追加できる。16.3 以前は Safari だけ（同じ文書）
- Android では、追加したときの形がブラウザで分かれる。Chrome と Samsung Internet はアプリとして入り、ほかはブラウザの印の付いた近道になることがある（同じ文書）
- Chrome は `no-store` の画面も「戻る」用に短い間だけ持つことがあるが、クッキーが変わると捨てる。ログアウトは、捨てる例に挙がっている。<https://developer.chrome.com/docs/web-platform/bfcache-ccns>

未確認（実際の端末で見る）:

- iOS が、`no-store` の画面を「戻る」で出さないか
- iOS で、Safari のログインがホーム画面の側に引き継がれるか。案内は「要ることがある」と書く
- 長い入力の途中で別のアプリへ切り替えて戻ったときに、入力が残るか

Playwright は Chromium を `--disable-back-forward-cache` で起動する（U2 で確認）。ブラウザテストが確かめるのは通常のキャッシュの分だけで、「戻る」用の保持は実際の端末で見る。

## Interfaces and Dependencies

依存パッケージは足さない。ほかの計画と約束する形:

- マニフェストの URL と `start_url` は、一度公開したら変えない。端末が別のアプリと見なすことがある
- 画面を足す計画は、`routes/web.php` の既にある2つのグループの中に置く。残させない指定は、GET で 200 を返す画面に付く。POST の応答や、エラーの状態（4xx・5xx）で個人情報の画面を返すなら、その計画が自分で付ける。公開のルート（登録リンク、登録フォームなど）は、U2 の足し忘れの検査の対象外なので、個人情報を出すなら、その計画が自分で付けて自分で検査する
- プッシュ通知の計画が Service Worker を足すときも、画面と業務のデータはキャッシュしない（`ui-and-screen-design.md`「5.4」）

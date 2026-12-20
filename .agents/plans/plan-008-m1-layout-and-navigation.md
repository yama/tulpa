# 4ロールが、共通レイアウトとナビゲーションで画面を行き来できるようにする

Status: done
Autonomy Level: B（実行＋報告）
Scope: `resources/views/`・`resources/css/app.css`・`public/build`・`app/View/`・`routes/web.php`・`tests/`
Excluded: `Scope Boundary` の「やらないこと」、`docs/` と `AGENTS.md`（触るのは作成と了承の PR だけで、実行中は触らない）、`.agents/`（この ExecPlan の記録を除く）、`.claude/`、`.github/`、`scripts/`、`database/`、`package.json`・`composer.json` とロックファイル
レビュー強度: 厳格 — ロールで制限するルートを足し、守りの検査を足して変えるため
Milestone: M1
Depends On: 007
Approved: 2026-12-20 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

ログインすると、どの画面にも同じヘッダーとナビゲーションが出て、自分のロールの主要な画面を行き来できる。ナビゲーションは、狭い画面では下部のタブ、広い画面では左の列になる。行き先の画面は、見出しと「準備中」だけの仮のもの。

ログイン画面と 403 の画面も、同じ UI 部品で作り直す。明るい表示と暗い表示のどちらでも読める。

後の ExecPlan は、部品を並べるだけで画面を作れる。画面のビューに見た目のクラスを書くと、テストが落ちる。

## Source Documents

- `docs/architecture/ui-and-screen-design.md`「2. 全体方針」（共通の部品）、「3. ロール別の主要画面」、「5. ナビゲーション」（項目と、画面の幅ごとの形。この計画の PR で、幅ごとの形と 5.3 を足した）
- `AGENTS.md`「フロントエンド」（画面のビューに `class` を書かない規則。この計画の PR で1つにまとめた）
- `docs/architecture/access-control-and-roles.md`「3. ロール別アクセス境界」「6.4」（誰がどの画面を開けるか、拒否の応答）
- `docs/requirements.md`「5.1 設計方針」「5.2.6 ナビゲーション構成（エンジニア）」「6. 技術スタック」
- `docs/architecture/hosting-and-operations-constraints.md`「2.2」「2.2.1」（生成物をコミットする、Livewire の通信を増やさない）
- `docs/architecture/open-questions.md`（下の `Open Questions Check`）
- `docs/architecture/mvp-implementation-roadmap.md`「4.1.1」の 008 と 011 の概要。008 の「詳細化のときに満たす条件」は U1（検査が先）と U3（行き先のルートを同じ単位で作る）に反映した
- ExecPlan 007 の `Outcomes & Retrospective`、`tests/Support/RouteAccess.php`（ルートの表）

## Scope Boundary

やることは `Plan of Work` のとおり。やらないこと:

- 行き先の画面の中身。クライアント・エンジニア・契約は 011、稼働記録と稼働報告は M2、スキルシートは M3
- 一覧（表）・選択欄・複数行の入力欄・通知表示の部品。使う画面がまだ無いので、011 で最初の画面と一緒に作る（ロードマップの 011 に条件を足した）
- オーナーだけの画面（招待・設定）とその項目（M3）
- テーマを手で切り替える機能。端末の設定に追従するだけ
- 404・419・500 などの画面。Laravel の標準のまま残す
- PWA（M3）、`wire:navigate` による画面遷移

## Open Questions Check

`open-questions.md` に `未解決` は無い。関わる決定は 7.2（拒否の応答）と 7.9（オーナーとエージェントは本人用の画面を開けない）で、そのまま従う。

## Terminology Check

`AGENTS.md`「用語定義」に従う。この計画の中での呼び方:

- **画面のビュー**: `resources/views/` のうち `components/` と `layouts/` を除くすべて
- **部品**: `resources/views/components/` の Blade コンポーネント
- **狭い画面・広い画面**: Tailwind の `lg`（幅 1024px）より狭いか、それ以上か

## Design Priority

`AGENTS.md -> docs/requirements.md -> access-control-and-roles.md -> ui-and-screen-design.md -> ほかの設計書 -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が決めてよいこと: 部品の名前と属性、画面の文言、アイコンの図柄、余白と寸法、暗い表示の主ボタンの色の値、テストの分け方。

止めて人に渡す条件:

- ナビゲーションの項目か、開けるロールを、設計書と違う形にしないと進めないとき
- 画面のビューに `class` を許さないと作れない画面があるとき（規則は `AGENTS.md` にあり、実行中は変えない）
- npm か Composer のパッケージを足さないと進めないとき
- 既存のテストを、次の範囲を超えて変えないと通らないとき
  - 守りの検査（`RouteAccess`・`TailwindSources`・`Terminology`・`TranslationTest`・`tests/Arch/`・`phpstan.neon` と `StaticAnalysisTest`）で変えてよいのは2つだけ。`RouteAccess` の表に U3 の5つのルートの行を足すことと、`TailwindSources` の許可リストに暗い表示の主ボタンの色の指定を1つ足すこと（U4）
  - ほかのテスト（`FrontendBuildTest`・`LoginTest`・`tests/Browser/` など）は、画面の作り直しに合わせて、読むファイル・見出し・操作の手順を変えてよい。見る点は減らさない
- `execplan-run`「ループの上限と止める条件」に当たるとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh`（全スイート）が終了コード 0。ビューか CSS を変えた単位は、`./vendor/bin/sail npm run build` の結果を同じコミットに入れる。U4 は PR の CI の全チェックの成功も条件にする。

レビューの観点:

- ビューの検査に抜け道が無いか（大文字、改行をまたぐ属性、`:class`・`@class`・`x-bind:class`・`wire:loading.class`、コメントの中に隠す書き方）
- ナビゲーションに、そのロールが開けない行き先や、ほかのロールの項目が出ないか。項目を隠すことを権限の制限の代わりにしていないか
- 足したルートに、`auth` とロールの制限と、ルートの表の行があるか
- 使われない部品や属性を作っていないか

## Progress

書式は `.agents/PLANS.md`「Progress の書式」。1単位1チェックボックス。

- [x] U1: （2026-12-20 22:38 JST）ビューと配色の検査（`ViewStyle`）と、7つの UI 部品を作った。画面のビューの検査は、実物には U2 でかける。検証: `scripts/verify.sh` 全スイート通過（022611e、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨3。`classList`・`className` の抜け道は U2 で直す。PHP の式の誤検出と `aria-describedby` の重なりは、当たる画面が無いので見送った）。
- [x] U2: （2026-12-20 22:53 JST）レイアウトを `base`・`guest`・`app` に分け、ログイン・403・3つの入口を部品だけで作り直した。画面のビューの検査を全ファイルにかけ、`classList`・`className` の抜け道をふさいだ。検証: `scripts/verify.sh` 全スイート通過（e74cf55、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨1。`title` の無い `layouts::app` のテストは U3 で足す）。
- [x] U3: （2026-12-20 23:12 JST）行き先の5つのルートと、ヘッダーとナビゲーションの付いた共通レイアウトを作った。項目は `App\View\Navigation` の1か所で、狭い画面のタブと広い画面の列が同じ一覧から描く。検証: `scripts/verify.sh` 全スイート通過（4adc8cd、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。ブラウザのテストで h1 を見るのは U4 で直す。未ログインで共通レイアウトを描くと例外になる件は、ルートの表が `auth` を求めるので変えない）。
- [x] U4: （2026-12-20 23:55 JST）4ロールの通しを、狭い画面と広い画面、明るい表示と暗い表示で確かめるテストにした。暗い表示の主ボタンの色を 55% に下げ（コントラスト比 4.12 → 4.69）、`TailwindSources` にその3つの宣言だけを許した。検証: `scripts/verify.sh` 全スイート通過（eb35244、dirty: false）。PR の CI は6チェックすべて成功。レビュー: 1回目 合格（修正必須0・推奨2。通しの中で配色を確かめる件は eb35244 で取り入れた。待ちの無い確かめという指摘は、`AwaitableWebpage` が成功するまで再試行するので当たらない）。

## Surprises & Discoveries

- Observation: `@php` か `@verbatim` のあるファイルでは、単語の途中にコメントを挟んだ `class` と `style` が検査を抜けた。
  Evidence: CodeRabbit の指摘（PR #29）。コメントを一切除かない分岐が原因。除く前と除いた後の両方を検査する直しでは、`@php` の中に `{{--` を置く形がまだ抜けた（PR 全体の2回目のレビューで不合格）。Blade の動きを正規表現で真似ていたのが元の原因なので、`BladeCompiler` 自身の処理でコメントを除く形に作り替えた。フィクスチャを5つ足した。
- Observation: ブラウザのテストの `assertScript` などは、成り立つまで最大5秒やり直す。`assertNoAccessibilityIssues()` はやり直さず、自前で読み込みの終わりを待つ。
  Evidence: `pest-plugin-browser` の `AwaitableWebpage`。U4 の「待ちの無い確かめ」の指摘を見送った根拠（PR 全体のレビューで確認）。
- Observation: `assertNoAccessibilityIssues()` だけでは、主ボタンの文字が読みにくくても通る。
  Evidence: axe は、地に画像のある文字のコントラストを「判定できない」に分け、Pest はそれを違反に数えない。daisyUI のボタンと誤りの表示は、見えないざらつきの画像を常に地に持つ。直す前の色（4.12）でも通った（U4）。`Tests\Support\Readability` が飾りを外してから検査し、判定できない文字が残れば失敗にする。
- 「未確認」の答え: `resize()` は途中で使える。`inDarkMode()` は `visit()` の直後だけで、途中で呼ぶと別のページが開く。配色ごとにテストを分けた（U4）。
- Observation: ログイン画面の見出しに「Laravel」と出る。
  Evidence: `.env.example` の `APP_NAME=Laravel`（U2 の画像で確認）。`Scope` の外なので、別の PR で直す。

## Decision Log

- Decision: `@plugin 'daisyui'` の `themes` から `dark --prefersdark` を外し、暗い表示の規則は `daisyui/theme` だけが出す。
  Rationale: 両方に書くと、標準の `dark` と直した `dark` の規則が二重に出る。ほかの色の値は標準のままで、生成物の差は `--color-primary` だけ（U4 のレビューで確認）。
  Date/Author: 2026-12-20 / AI
- Decision: 通しのテストは、画面の幅と配色を組み合わせて回数を抑える。各ロールが、一方の幅を明るい表示、もう一方を暗い表示で通る。
  Rationale: どの画面も両方の配色で1回ずつ見られる。ブラウザのスイートは約32秒から約51秒になった。
  Alternatives: 4ロール×2つの幅×2つの配色の全組み合わせ（時間がほぼ倍で、見る画面は増えない）。
  Date/Author: 2026-12-20 / AI
- Decision: 入口の見出しを、ナビゲーションの項目名と同じ「ダッシュボード」「ホーム」にする。403 の画面のリンクは「最初の画面へ戻る」にする。
  Rationale: 幅 390 で「エージェント用ダッシュボード」が途中で折り返した（U3 の画像で確認）。クライアント担当者の入口は稼働報告で、ダッシュボードは無い。
  Date/Author: 2026-12-20 / AI
- Decision: 下部のタブは `fixed` でなく `sticky` で画面の下に付ける。
  Rationale: 本文の後ろに自分の高さ（端末の安全領域の分を含む）の場所を取るので、余白の値を別に持たずに、本文の最後が隠れない。
  Alternatives: daisyUI の標準の `fixed` と、本文の下の余白（タブの高さと余白の2か所を揃え続ける必要がある）。
  Date/Author: 2026-12-20 / AI
- Decision: メンテナがこの ExecPlan の着手を了承した。`Approved` を `2026-12-20 yamamoto`、`Next Actor` を `AI` にした（AI がメンテナの指示を転記）。
  Rationale: メンテナの指示（2026-12-20、統括役のセッション。下の AI の決定を一覧で示し、「進めて」と答えた）。
  Date/Author: 2026-12-20 / メンテナ（転記: Claude）
- Decision: 画面のビューには `class` を一切書かせない。許すのは PHP のクラス名を取る `::class` だけ。`style` は部品にも書かせない。
  Rationale: 「daisyUI のクラス」「外側の余白」「固定の色」を別々に数え上げる検査は、一覧の漏れを黙って通す。書かせないと決めれば1つの規則で全部を止められ、後の画面も同じ部品で揃う。覆すなら `AGENTS.md` の1行と検査を変える。
  Alternatives: 余白のクラスだけを拒否する（daisyUI と色は別の検査が要る）。許すクラスの一覧を持つ（画面を足すたびに一覧が伸びる）。
  Date/Author: 2026-12-20 / AI（計画作成時）
- Decision: Livewire は、PHP のクラス（`app/Livewire/`）とビュー（`resources/views/livewire/`）に分ける方式で書く。Livewire 4 の既定の単一ファイルの方式は使わない。
  Rationale: 単一ファイルは `new class extends Component` で始まり、上の検査と両立しない。分けておけば、PHP の側は Larastan と Arch の検査の対象になり、ビューの側は検査の例外が要らない。この計画では Livewire の画面を作らないので、使い始めるのは 011 から。
  Alternatives: 検査に `new class` の例外を足す（例外の中の書き方をさらに見分ける検査が要る）。
  Date/Author: 2026-12-20 / AI（計画作成時。`AGENTS.md` に反映）
- Decision: ナビゲーションは、どのロールも「狭い画面では下部のタブ、広い画面では左の列」にする。項目の一覧は1つで、見せ方だけを CSS で替える。
  Rationale: 設計書はエンジニアのスマートフォンと、エージェントの PC だけを決めていた。残りも同じ仕組みにすれば、開閉するメニューも JavaScript も要らない。エージェントの項目は Phase 3 でも5つで、タブに収まる。
  Alternatives: エージェントの狭い画面を、開閉するメニューにする（開く手間が増え、仕組みが2つになる）。オーナーの設定などで項目が5つを超えたら、そのとき見直す。
  Date/Author: 2026-12-20 / AI（計画作成時。`ui-and-screen-design.md` 5 に反映）
- Decision: クライアント担当者にはナビゲーションを出さず、入口を「稼働報告」の画面にする。
  Rationale: MVP の画面は稼働報告の一覧・詳細・差戻しだけで、行き先が1つしかない（`ui-and-screen-design.md` 3.3・4.3）。ルートの名前 `client.dashboard` は変えない。
  Alternatives: 項目が1つのナビゲーションを出す。
  Date/Author: 2026-12-20 / AI（計画作成時。`ui-and-screen-design.md` 5.3 に反映）
- Decision: daisyUI の標準の `light` と `dark` を使い、暗い表示の主ボタンの色だけを調整する。
  Rationale: 標準の `dark` の主ボタンは、文字と地のコントラスト比が 4.14（daisyUI 5.8.3 の値から計算）で、WCAG 2 の AA が求める 4.5 に届かない。明るい表示は 6.76、誤りの表示は 5.47 で足りる。
  Alternatives: 独自のテーマを作る（ブランドの色が決まっていない。決まれば `app.css` だけで替えられる）。検査の基準を下げる。
  Date/Author: 2026-12-20 / AI（計画作成時）
- Decision: 読みやすさの検査は、Pest のブラウザテストに付いている `assertNoAccessibilityIssues()` を既定の段階（重大と深刻）で使う。
  Rationale: 道具を足さずに、コントラストと、名前の無い入力欄・ボタンを機械で止められる。
  Alternatives: 画像の比較。描画の小さな違いで落ち、基準の画像の手入れが要る。
  Date/Author: 2026-12-20 / AI（計画作成時）
- Decision: アイコンは、使う分だけを SVG で部品の中に書く。
  Rationale: 要るのは項目の数だけ。パッケージも通信も増えない。
  Alternatives: アイコンのパッケージ。
  Date/Author: 2026-12-20 / AI（計画作成時）

## Outcomes & Retrospective

達成（全単位の受け入れ条件を満たした。各単位の検証とレビューは `Progress`）:
- ログイン後のどの画面にも、ヘッダーとナビゲーションが出る。狭い画面は下部のタブ、広い画面は左の列。クライアント担当者には出さない。
- 画面のビューは部品を並べるだけで、`class` を書くとテストが落ちる。固定の色・`style`・`dark:` は全ビューで落ちる。
- 4ロールの通しを、2つの幅と2つの配色で確かめる。暗い表示の主ボタンも読める。

残課題:
- アプリ名が「Laravel」と出る（`APP_NAME` の初期値）。この PR のマージの後に、別の PR で直す。
- 一覧（表）・選択欄・複数行の入力欄・通知表示の部品は 011 で作る。
- 入力欄の部品は、配列の名前（`items[0]`）と、呼び出し側が渡す `aria-describedby` に対応しない。使う画面が出たら直す。
- `TailwindSources` は、`@plugin 'daisyui'` の `themes` の中身を検査しない（006 から）。
- ヘッダーと左の列の区切り線は、暗い表示ではほとんど見えない。011 で画面の中身が入るときに見直す。
- 画面のビューの検査は、PHP の式の中の単語 `class`（変数名の `$class` など）も違反にする。011 で当たったら、部品かコントローラーの側へ移す。

学び:
- 検査の道具を選ぶときは、悪い例で落ちることを先に確かめる。計画で決めた検査は、直したい問題そのものを見落としていた。
- 書いてはいけないものを数え上げず「画面のビューに `class` を書かない」と決めたので、検査は1つの正規表現で済み、レビューの指摘も少なかった。

## Context and Orientation

着手の時点の `main` には、ExecPlan 007 の成果がある。使うもの:

- レイアウトは `resources/views/layouts/app.blade.php` の1つ（`<x-layouts::app :title>`）。Livewire 4 の既定のレイアウトでもある。`tests/Feature/FrontendBuildTest.php` が、このファイルに `bg-base-100` と `text-base-content` があることを見ている
- 画面のビューは、ログイン・403・3つの入口（`agent/`・`engineer/`・`client/` の `dashboard`）の5つ。どれも仮のもので、daisyUI と余白のクラスを直に書いている。部品は `logout-button` だけ
- 入口のルートは `/agent`（エージェントとオーナー）・`/engineer`・`/client`。制限は `EnsureUserHasRole::any()`。全ルートは `tests/Support/RouteAccess.php` の表と照合され、表に無いルートはテストが落ちる
- `tests/Browser/RoleJourneyTest.php` が4ロールの通しを見る。入口の見出しと「ログアウト」の文字に頼っている。画面を移る前に `forgetMemory()` で、メモリに残るログインの状態を捨てる
- `resources/css/app.css` に書ける指定は `tests/Support/TailwindSources.php` の許可リストが決めている。`@theme` や `daisyui` 以外の `@plugin` は落ちる
- 訳の無いキーは、本番以外で例外になる（ExecPlan 007 の `Decision Log`）

確かめたこと:

- daisyUI 5.8.3 に、下部のタブの `dock` と、縦の項目の `menu` がある。`dock` は画面の下に固定され、端末の下端の安全領域の分の高さを自分で足す。今の項目は `aria-current` で示せる
- 今の生成物の CSS に出る `--color-*` の変数は、daisyUI の意味の色の20個だけ。Tailwind の固定の色を使うと `--color-red-500` のような変数が増える

## Plan of Work

**U1 検査と部品。** `tests/Support/ViewStyle.php` に2つの検査を作る。1つ目は画面のビューの検査。Blade のコメントを除いた本文に、単語としての `class` があれば違反にする（大文字と小文字を区別しない。`::class` は除く）。2つ目は `resources/views/` の全ファイルの検査で、単語としての `style`、`dark:`、角括弧や丸括弧で値を直に書くクラス（`bg-[#fff]`・`bg-(--x)`）、`currentColor`・`none` 以外の `fill` と `stroke` を違反にする。固定の色は、生成物の CSS の `--color-*` が daisyUI の20個だけであることで止める。違反のフィクスチャは `tests/Fixtures/views/` に置く。

部品は次を作る。ボタン・入力欄（ラベルと誤りの文を含む）・カード・縦の並び・リンク（U2 のログインと 403 で使う）、空状態・ページ（見出しと本文の幅・余白）（U2 の入口と U3 の画面で使う）。`logout-button` はボタンの部品を使う形に直す。

**U2 画面の作り直し。** レイアウトを、HTML の枠（`layouts/base`）と、ログイン前や 403 で使う中央寄せのもの（`layouts/guest`）に分ける。5つの画面のビューを部品だけで書き直し、画面のビューの検査を全ファイルにかける。入力の誤りは、その入力欄と結び付けて読み上げられるようにする。ログインの動きと文言は変えない。`FrontendBuildTest` の読み先を `layouts/base` に替える。

**U3 ナビゲーション。** 次の5つのルートと、見出しと空状態（「準備中」）だけの画面を作り、ルートの表に行を足す。

- エージェントとオーナー: `/agent/clients`（`agent.clients.index`）、`/agent/engineers`（`agent.engineers.index`）
- エンジニア: `/engineer/work-records`（`engineer.work-records.index`）、`/engineer/contracts`（`engineer.contracts.index`）、`/engineer/profile`（`engineer.profile`）

項目の一覧は `App\View\Navigation` の1か所に、ロールごとに持つ。`layouts/app` を、ヘッダー（アプリ名・利用者の名前・ログアウト）とナビゲーションの付いたログイン後の共通レイアウトにする。今いる画面の項目に `aria-current="page"` を付ける。今いるルートの名前が、項目のルート名と同じか、項目のルート名が `.index` で終わるときに `.index` を除いて `.` を付けた文字列で始まれば、その項目を今の項目とする（詳細画面でも親の項目に付く）。クライアント担当者の入口の見出しを「稼働報告」に変え、`RoleJourneyTest` の見出しの期待も合わせる。

**U4 ブラウザの通し。** 狭い画面（スマートフォンの寸法）と広い画面、明るい表示と暗い表示で、4ロールの通しを確かめる。暗い表示の主ボタンの色は、`app.css` の `@plugin 'daisyui/theme'` で直す。書くのは `name: "dark"`・`prefersdark: true`・`--color-primary` の3つだけ（`prefersdark` が無いと、端末の設定に追従する規則が出ない）。`TailwindSources` には、この3つだけの形を許すように足す。

## Concrete Steps

初期化は `docs/setup/development.md`「ワークツリーの初期化」。

    ./vendor/bin/sail npm run build                        # ビューか CSS を変えたら実行し、public/build もコミットする
    bash scripts/verify.sh --suite laravel-pest            # U1〜U3 の受け入れ条件
    bash scripts/verify.sh --suite laravel-browser         # U4 の受け入れ条件
    bash scripts/verify.sh                                 # 単位の完了

## Validation and Acceptance

`[U1]`〜`[U3]` は `bash scripts/verify.sh --suite laravel-pest` の中の恒久のテストで確かめ、終了コード 0 で合格とする。

- [U1] 画面のビューの検査に次のフィクスチャを渡すと、どれも違反として報告される: `class="mt-4"`、`CLASS="btn"`、属性名と値の間に改行があるもの、`:class`、`x-bind:class`、`@class([...])`、`wire:loading.class`、部品に渡す `class`、単一ファイルの Livewire の `new class extends Component`
- [U1] 同じ検査に、`@can('create', App\Models\User::class)` と部品だけの画面、Blade のコメントの中だけに `class` がある画面を渡すと、違反が無い。許すのはこの2つの形だけで、ほかの単語としての `class` は、上の例に無い書き方でも違反になる
- [U1] 全ファイルの検査に `style="color:#fff"`・`:style`・`x-bind:style`・`@style([...])`・`<style>`・`dark:bg-base-100`・`bg-[#ffffff]`・`bg-(--x)`・`fill="#fff"` のフィクスチャを渡すと、どれも違反になる。`@livewireStyles` は違反にならず、`resources/views/` の全ファイルに違反が無い
- [U1] 生成物の CSS の `--color-*` は、daisyUI の意味の色の20個の中だけにある。`--color-red-500` か `--color-white` を含む CSS のフィクスチャは違反になる
- [U1] 各部品を描画すると、渡した文字がエスケープされて出る。入力欄は、ラベルと結び付き、誤りがあるときだけ `aria-invalid="true"` と誤りの文が付く
- [U2] すべての画面のビューに、画面のビューの検査の違反が無い。検査した画面のファイルは1つ以上ある
- [U2] 007 のログインのテスト（`LoginTest`・`LoginPageTest`）と `FrontendBuildTest`・`RoleJourneyTest` が、見る点を減らさずに通る（ブラウザのテストは `--suite laravel-browser`）
- [U3] 5つのルートは、`Plan of Work` に書いたロールで 200、ほかのロールで 403、未ログインで `/login` へ送られる（4ロール×5つのルートの全組み合わせ。期待するロールはテストに直に書き、ルートの表からは作らない。表と制限の両方を間違えたときに気づくため）
- [U3] ナビゲーションの項目は、エージェントとオーナーがダッシュボード・クライアント・エンジニア、エンジニアがホーム・稼働・契約・プロフィールで、この順に出る。クライアント担当者の画面には、ナビゲーションの要素が無い
- [U3] 各ロールの全項目を順に開くとすべて 200 で、`aria-current="page"` はその画面の項目にだけ付く。`agent.clients.` で始まる別の名前のルートを足したテスト用の画面でも、「クライアント」の項目に付く
- [U4] `bash scripts/verify.sh --suite laravel-browser` が終了コード 0。4ロールそれぞれが、狭い画面と広い画面で「ログイン → 全項目を押して移る → 範囲外の画面で 403 → ログアウト」を通る。クライアント担当者は項目が無いので、ナビゲーションが無いことを見る。各画面で `PageSmoke::assertClean()` が通る
- [U4] ナビゲーションのある3ロールでは、狭い画面で下部、広い画面で左にあり、見えているのは片方だけ（要素の位置を測る）。狭い画面で一番下まで送ったとき、本文の最後がタブに隠れない。横のはみ出しは4ロールとも無い
- [U4] `TailwindSources` の検査が、`Plan of Work` の3つだけを書いた `@plugin 'daisyui/theme'` を通す。ほかのテーマ名、ほかの変数、ほかのオプション（`default`・`root`）、`prefersdark` の欠け、ほかの `@plugin` のフィクスチャは落ちる
- [U4] ログイン（誤りの文が出た状態を含む）・403・入口・行き先の画面が、明るい表示と暗い表示の両方で `assertNoAccessibilityIssues()` を通る
- [U4] `bash scripts/verify.sh` が全スイート通過で終了コード 0。PR の CI の全チェックが成功する

## Idempotence and Recovery

DB を変えないので、どの手順も繰り返せる。生成物の差分が合わなければ、`./vendor/bin/sail npm run build` をやり直してコミットする。

再開するときは、この ExecPlan の作業ブランチのワークツリーで、`git status` が空なことと `./vendor/bin/sail ps` を確かめ、`Progress` の未完了の最初の単位から続ける。

## Artifacts and Notes

（実装中に重要な出力を書く）

## Interfaces and Dependencies

依存パッケージは足さない。

    Tests\Support\ViewStyle
        static screenViolations(string $path): array    // 画面のビューの class
        static colorViolations(string $path): array     // 全ビューの style・固定の色・dark:
        static cssColorViolations(string $css): array   // 生成物の --color-*

    App\View\Navigation
        static itemsFor(UserRole $role): array          // 表示名・ルート名・アイコン。クライアント担当者は空

    <x-layouts::base>     HTML の枠
    <x-layouts::guest>    ログイン・403
    <x-layouts::app>      ログイン後（ヘッダーとナビゲーション。Livewire の既定のレイアウト）

未確認: Pest のブラウザテストで、1つのテストの途中に画面の幅と配色を替えられるか（`resize()`・`inDarkMode()`）。U4 の最初に確かめ、だめなら幅と配色ごとにテストを分ける。

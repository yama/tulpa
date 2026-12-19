# Laravel 13 を Sail で導入し、品質ゲートを CI に組み込む

Status: done
Autonomy Level: B（実行＋報告）
Scope: リポジトリのルートへの Laravel 13 アプリの配置（`app/`・`bootstrap/`・`config/`・`database/`・`public/`（`public/build` を含む）・`resources/`・`routes/`・`storage/`・`tests/`・`artisan`・`composer.json`・`composer.lock`・`package.json`・`package-lock.json`・`vite.config.js`・`phpunit.xml`・`pint.json`・`phpstan.neon`・`compose.yaml`、ほかに Laravel 13 の雛形がルートに置くファイル（既存のファイルを除く。U1 で一覧を `Decision Log` に書く））・`docker/`（Sail のランタイムを公開する場合だけ）・`.env.example`・`.gitignore`・`.gitattributes`（新設）・`.editorconfig`・`.nvmrc`（新設）・`.github/workflows/ci.yml`（新設）・`.github/workflows/harness.yml`（U4 のグループ指定だけ）・`scripts/verify.sh` と `scripts/tests/test-verify.sh`・`scripts/laravel-run.sh`・`scripts/compare-build.sh`・`scripts/sail-worktree-init.sh` とそれぞれのテスト・`scripts/tests/test-ci-coverage.sh`（いずれも新設）・`scripts/merge-pr.sh` と `scripts/tests/test-merge-pr.sh`（期待するチェック名だけ）・`.agents/knowledge/agent-authority.md`（「自律マージの条件」3 の期待するチェック名だけ）・`.agents/skills/execplan-run/SKILL.md`（検証のグループとワークツリーの初期化だけ）・`.agents/skills/execplan-run/required-groups.sh` とそのテスト（新設）・`.claude/agents/implementer.md`（検証のコマンドだけ）・`docs/setup/development.md`・`CLAUDE.md`（「よく使うコマンド」だけ）
Excluded: 認証・ロール・業務モデル・業務画面（ExecPlan 007 以降）、本番品質のレイアウトと UI 部品（ExecPlan 008）、`.claude/hooks/` と `.claude/settings.json`、`.claude/rules/`、`README.md`・`LICENSE`、`docs/` の設計書（`docs/setup/development.md` を除く）、`.agents/PLANS.md`、GitHub の設定（ブランチ保護・必須チェック）、本番デプロイと配布物の作成
レビュー強度: 厳格 — CI・検証の入口・自律マージの期待するチェックという守りの仕組みそのものを変え、依存パッケージを大量に持ち込むため
Milestone: M1
Depends On: 004
Approved: 2026-12-18 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、Docker と Git だけを入れたマシンで、リポジトリをクローンして `docs/setup/development.md` の手順をなぞれば、`./vendor/bin/sail up -d` で Tulpa の Laravel アプリをブラウザで開ける。PHP・Composer・Node.js・MySQL はすべてコンテナの中で動き、ホストへ入れない。

検証の共通入口 `bash scripts/verify.sh`（ExecPlan 004）に Laravel のスイート（Pest・Pest Architecture Testing・Pest Browser Testing・Larastan・Pint・生成物の差分）が加わり、ローカル（Sail の中）と CI（GitHub Actions）が同じ入口で同じ検証を回す。Pest は CI で MySQL 8.0 と MariaDB 10.6 の両方に対して走る。どれか1つでも失敗・未実行・0件・スキップがあれば、ローカルでは `verify.sh` が非ゼロで終わり、PR ではチェックが失敗する。

Laravel に触れないハーネスだけの作業（ExecPlan 005 など）は、Sail を起動せずにハーネスのスイートだけで `verify.sh` を回せる。並行するワークツリーで Sail を同時に動かせる。

本番では Node.js を使わない。Livewire 4 と同梱の Alpine.js は Livewire がサーバから配信し、CSS（Tailwind CSS と daisyUI）はビルド済みの生成物 `public/build` をリポジトリに含める。後続の ExecPlan（007 以降）は、この土台の上で機能を足し、同じ品質ゲートを通す。

確認方法: 新しいディレクトリへのクローンで `docs/setup/development.md` の手順をなぞり、`bash scripts/verify.sh` が全スイート通過で終了コード 0 を返す。PR の `ci` ワークフローのジョブがすべて成功する。

## Source Documents

- `AGENTS.md`「技術スタック」（Sail・ホストで PHP / Composer / Node を回さない・MySQL 8.0 と MariaDB 10.6 の CI）、「設計原則」（Fail Fast）、「コーディング規約」（Eloquent のイベント・オブザーバーを使わない・Enum・ディレクトリ構成）、「フロントエンド」（Alpine.js は Livewire 同梱版・daisyUI はコンポーネントの中）、「用語定義」: 守る制約と、Architecture Testing と用語の検査で機械的に確かめる対象
- `CLAUDE.md`「よく使うコマンド」: Laravel 導入後は Sail で動かし、コマンドはこの ExecPlan で足す
- `docs/requirements.md`「6. 技術スタック」「6.1 技術スタック一覧」「6.1.1 開発環境と品質保証」: 版と構成の正本（PHP 8.3+・Laravel 13・Livewire 4・Tailwind CSS・daisyUI・MySQL 8.0+ / MariaDB 10.6+・Pest・Pest Architecture Testing・Pest Browser Testing（Playwright）・Larastan・Pint・GitHub Actions、未実行・意図しないスキップは失敗）
- `docs/architecture/hosting-and-operations-constraints.md`「1. 前提」「2.2 本番でビルドを不要にする」「3.2 Laravel 機能の使い方」「6. 実装前チェック」: Queue は `sync`・Cache は `file`・Session は `file` か `database`、Broadcast を使わない、Redis を必須にしない（Redis の直接利用は Architecture Testing で止める）、生成物をコミットして CI で再ビルドとの差分を確かめる
- `docs/setup/development.md`: Sail で開発する方針、生成物をコミットする運用、MariaDB 10.6 の互換は CI で確かめる、この文書へ具体的なコマンドを書くのはこの ExecPlan
- `docs/architecture/mvp-implementation-roadmap.md`「4.1 M1. 基盤と主要データ」（完了条件: CI の品質ゲートがすべて通り、未実行・スキップが失敗として扱われる）と「4.1.1 M0・M1 の ExecPlan の分割案」の 006 の概要（決定済みと「詳細化のときに満たす条件」。この ExecPlan を作った PR で概要を消し、以後はこの ExecPlan が正本）
- ExecPlan 004（`.agents/plans/plan-004-m0-execplan-run.md`）「Plan of Work」U1 と `scripts/verify.sh`: スイートの登録の形（`名前::存在を確かめるパス::件数を取り出す正規表現::失敗にする正規表現::コマンド`）、件数0・欠落・失敗にする出力で失敗、`--suite`、全スイートの実行だけを単位の完了の根拠にする（`complete: true`）、実行中に作業ツリーが変わったら失敗。CI のジョブは `verify.sh --suite` を呼ぶ。`execplan-run` の手順 2（ワークツリーの初期化は `docs/setup/development.md` に従う）と手順 3 の 5（全スイートの `verify.sh`）
- `.agents/knowledge/agent-authority.md`「人が決めること」（6: ExecPlan に書かれていない依存パッケージの追加は人。5: 必須チェックの設定は人）、「自律マージの条件」3（期待するチェック）
- `.claude/hooks/block-destructive.py` の `check_artisan`: ローカルでの `config:cache`・`optimize` を止める（設定のキャッシュがあると `phpunit.xml` の環境変数が無視され、テストが開発用 DB に接続するため）。ExecPlan 004 U4 で Sail 経由の `artisan` にも効く
- PR #4 の `3d87af5` の `.agents/plans/plan-006-m1-laravel-foundation-and-quality-gates.md`: 2026-12-16 の旧版。単位の切り方と依存パッケージの一覧を材料にし、「一時的に壊して確かめる」型の受け入れ条件はフィクスチャのテストへ置き換えた
- `docs/architecture/open-questions.md`: `未解決` は無い。`運用確定`・`将来送り`・`解消済み` の項目は業務機能の論点で、このタスクに影響しない

## Scope Boundary

やること:

- Laravel 13 の雛形を既存のリポジトリのルートへ配置し、Sail（PHP 8.3・MySQL 8.0）で起動できるようにする。新規クローンからの初回導入（`vendor/bin/sail` がまだ無い状態で Composer のコンテナで依存を入れる）を Docker だけで通す
- Pest・Pest Architecture Testing・Pest Browser Testing・Larastan・Pint を入れ、`verify.sh` のスイートにする。Laravel のスイートはローカルでは Sail の中、CI ではランナーの上で動かす
- `verify.sh` にスイートのグループ（ハーネスと Laravel）を足し、Sail を起動しないハーネスだけの作業がハーネスのグループで単位を完了できるようにする
- `.env.example` を共有ホスティングで動く既定値にし、許可した値以外を拒否するテストで固定する
- Livewire 4・Tailwind CSS・daisyUI を入れ、最小のレイアウトを置き、`public/build` をコミットし、再ビルドとの差分を検査する
- CI（`.github/workflows/ci.yml`）を作り、Pest を MySQL 8.0 と MariaDB 10.6 の両方で回す。自律マージの期待するチェックに Laravel のジョブを足す
- 並行するワークツリーで Sail を同時に動かす初期化と、`docs/setup/development.md`・`CLAUDE.md` のコマンド

やらないこと:

- ログイン・ロール・業務画面・業務モデル（ExecPlan 007 以降）。ここのブラウザテストはトップページが表示されることだけを確かめる
- Laravel のスターターキット（登録・パスワード再設定・設定画面を含む）の導入。認証は ExecPlan 007 が必要な分だけ作る
- 本番品質の共通レイアウトと UI 部品、余白の検査テスト（ExecPlan 008）。ここのレイアウトは生成物の検査と Livewire の配信を確かめるための最小のもの
- 本番デプロイ・配布 ZIP の作成、PHP 8.3 以外の版での CI
- ブランチ保護・必須チェックの設定（GitHub の設定は人。`agent-authority.md`「人が決めること」5）。必須にすべきチェック名を `Outcomes & Retrospective` と人への依頼に書く
- フックの変更。Sail・Pest の正当な操作をフックが止めたら止まる（下の `Autonomy and Stop Conditions`）

Phase 2/3 へ送るものは無い（業務機能を含まない）。

## Open Questions Check

`docs/architecture/open-questions.md` に `未解決` は無い。`運用確定`（稼働記録の例外・契約添付）、`将来送り`、`解消済み`（運用目標を含む）はいずれも業務機能か運用の論点で、この ExecPlan の範囲（土台と品質ゲート）を止めない。

この ExecPlan は業務ルール（契約・金額・権限・状態遷移）を扱わない。決める必要があるのは開発環境と検証の実装方法だけで、それは `Decision Log` に書く。設計書に無い業務ルールが要ると分かったら、`open-questions.md` に書いて止める（下の `Autonomy and Stop Conditions`）。

人の判断が要る点（業務ルールではない）: ブランチ保護で必須にするチェックの指定（GitHub の設定）。完了時に人への依頼のまとめで出す。

## Terminology Check

アプリのコードに業務用語はまだ入らない。用語の検査テスト（U7）は、`AGENTS.md`「用語定義」の表の「使わない言葉」の列を実行時に読んで検査の一覧にする（一覧を書き写さない）。英語の言い換え（`attendance` など）は `AGENTS.md` に無いので検査の対象にしない。足すなら先に `AGENTS.md` の表を直す（守りのパスなので別の PR）。

この ExecPlan で使う語: 「スイート」は `verify.sh` に登録した検証の1行、「グループ」はスイートの束（`harness` と `laravel`）、「生成物」は `npm run build` が `public/build` に書くファイル、「ランナー」は GitHub Actions のジョブが動くマシン。

## Design Priority

`AGENTS.md -> docs/requirements.md -> docs/architecture/hosting-and-operations-constraints.md -> .agents/knowledge/agent-authority.md -> ExecPlan 004 の verify.sh の契約 -> この ExecPlan`。Laravel の雛形の既定値が共有ホスティングの制約と食い違うときは、制約の側を採る。検証を通すために検査を緩める方向の判断はしない。

## Autonomy and Stop Conditions

AI が決めてよいこと（`Decision Log` に記録する）: 雛形の配置手順、スイートの名前と件数の取り出し方、Larastan のレベル（下の `Decision Log` の方針内）、Architecture Testing の規則の書き方、CI のジョブの分け方とジョブ名、Playwright のブラウザを Sail のコンテナに入れる方法、ワークツリーごとのポートの割り当て方、Session ドライバ（`file` か `database`）、雛形が最初から依存しているパッケージを残すか外すか。

止めて人に渡す条件（`execplan-run` の判断のまとめに従う）:

- `Interfaces and Dependencies` に無い依存パッケージ（開発用・GitHub Actions のアクション・Docker イメージを含む）を足したくなったとき（`agent-authority.md`「人が決めること」6）
- 共有ホスティングの制約（本番で Node.js 不要・常駐プロセス不要・Redis 不要）を守れない構成しか取れないと分かったとき
- MariaDB 10.6 で通らない Laravel 標準の機能があり、回避に設計書の変更が要るとき
- 既存のフックが Sail・Pest・Docker の正当な操作を止め、フックの変更が要るとき（フックはこの ExecPlan の `Excluded`）
- 着手の時点の `origin/main` の `scripts/verify.sh`・`execplan-run`・`merge-pr.sh` が、この ExecPlan が前提にした ExecPlan 004 の契約（`Context and Orientation` に書いたもの）と食い違い、この ExecPlan の受け入れ条件を変えないと進めないとき（再了承が要る）
- 業務ルールの判断が要ると分かったとき（`open-questions.md` に書く）
- 検証・レビュー・修正のループが3回で収束しないとき

ブランチ保護・必須チェックの設定は止める条件にしない。CI が通ったら、必須にすべきチェック名を `Outcomes & Retrospective` に書き、人への依頼のまとめに入れる。

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh`（全スイート）を実行し、終了コード 0 を確かめる。各ツールは、入れた単位で `verify.sh` にスイートとして登録する（U2: Pest、U3: Pint と Larastan、U6: 生成物の差分、U7: Arch、U8: Browser）。U4 の後もこの ExecPlan は Laravel を変えるので、グループを絞らず全スイートで回す。`ci.yml` の各ジョブは `bash scripts/verify.sh --suite <名前>` を呼び、テストのコマンドや件数の検査をワークフローに直接書かない。最終的な合否は PR 上の CI で決まる。

検査を作る単位（U2 の `.env.example` の検査、U4 のグループ、U6 の生成物の比較）は、列挙した失敗例に加えて「許可した形以外はすべて拒否する」を受け入れ条件にする。用語の検査（U7）は `AGENTS.md` の「使わない言葉」を正本にした拒否の一覧で、書式の検査ではないので許可リストの対象にしない。

レビューの観点:

- Larastan の無視が紛れていないか: `phpstan.neon` の `ignoreErrors` に加え、`includes:` で足した設定と、コード中の `@phpstan-ignore` などのインラインの無視も見る（インラインの無視を検査で落とすかは U3 の実装で決め、`Decision Log` に書く）
- 未実行・スキップ・0件のテストが成功扱いにならないか。スキップの検出が、本番と同じ設定を使うフィクスチャのテストで確かめられているか
- テスト用 DB が開発用 DB と分かれているか（`phpunit.xml` の設定と、設定のキャッシュがあれば実行前に止まること）
- Laravel のスイートがローカルでホストの PHP・Node へ黙って落ちないか（Sail が起動していなければ起動方法を示して失敗する）。CI での実行がランナーの上であることが出力から分かるか
- `.env.example` の既定値が共有ホスティングで動く値か。Redis・常駐ワーカーを暗黙に前提にしていないか
- 本番で Node.js が要らない構成か（`public/build` がコミットされ、Livewire のスクリプトがサーバから配信されるか）
- 生成物の比較が、内容の違い・消えたファイル・増えたファイルのすべてを落とすか
- 既存のファイル（`README.md`・`LICENSE`・`.gitignore`・`.editorconfig`・`.agents/`・`.claude/`・`scripts/`）を雛形で上書きして壊していないか
- GitHub Actions のアクションがコミット SHA で固定され、`permissions` が最小か。`ci.yml` が `paths` で絞られず、すべての PR で回るか
- ハーネスのグループだけの実行が、Laravel を変える単位の完了に使われない仕組みになっているか（`required-groups.sh` の許可リストが狭い側に倒れているか、`execplan-run` の手順がその出力と `verify.sh` の記録の `groups` を照合するか）
- `merge-pr.sh` の期待するチェック名と `agent-authority.md` の一覧が一致し、`ci` のジョブが無い・失敗した PR を止めるか

## PR Split

- PR1: U1-U5（Laravel・Sail・Pest・Pint・Larastan・検証のグループ・MySQL 8.0 と MariaDB 10.6 の CI）
- PR2: U6-U9（Livewire・Tailwind CSS・daisyUI と生成物の検査・Architecture Testing と用語の検査・Browser Testing・並行ワークツリーと文書）

## Progress

- [x] U1: （2026-12-18 16:07 JST）Laravel 13 の雛形をリポジトリのルートへ配置し、Sail（PHP 8.3・MySQL 8.0）で起動してトップページが表示されることを確かめる。既存ファイルを壊さない。新規クローンからの初回導入手順を `docs/setup/development.md` に書く検証: `scripts/verify.sh` 全スイート通過（7be5a26、dirty: false。推奨の反映後 361b403、dirty: false）。受け入れ条件: U1 のコミットを含む新規クローンで初回導入の手順だけをなぞり http 200・PHP 8.3.38・MySQL 8.0.46（統括役が実行）、既存ファイルの差分0・削除行0。レビュー: 1回目 修正必須0・推奨3（Decision Log の雛形の一覧、migrate のやり直し、APP_URL。361b403 で反映、反映は再レビューしていない）
- [x] U2: （2026-12-18 18:02 JST）Pest を入れて雛形のテストを Pest に揃え、テスト用 DB を分け、スキップ・未完了・リスキーを失敗にする。Laravel のコマンドを Sail か CI のランナーで実行する `scripts/laravel-run.sh` を作り、`verify.sh` に Pest のスイートを登録する。`.env.example` を共有ホスティングの既定値にして検査テストを書く`ci.yml` の最小版（`laravel-run-self`・MySQL 8.0 の `pest`）を U5 から前倒しした（`Decision Log`）。検証: `scripts/verify.sh` 全スイート通過（566684e、dirty: false。laravel-pest 21 件・laravel-run-self 27 件・verify-self 60 件）。受け入れ条件の2行は全スイートの中で通過。レビュー: 1回目 修正必須1（CI 網羅の検査を `laravel-` の除外で緩めていた。除外をやめ `ci.yml` を前倒しして直した）・推奨2（Pest の集計行の正規表現のテスト、`config/` のフォールバック。直した）、2回目 修正必須0・推奨2（PR #18 の衝突で `ci.yml` が未実行、`push` の起動。起動は 566684e で外した。衝突は次の境目で解く）
- [x] U3: （2026-12-18 18:58 JST）Larastan と Pint を入れて設定し、雛形のコードで通し、`verify.sh` にスイートとして登録するLarastan は level max で、雛形の違反8件をコードの直しで0件にした（ignoreErrors・ベースライン・インラインの無視なし）。`ci.yml` に `pint-larastan` を足した。検証: `scripts/verify.sh` 全スイート通過（9eddb9f、dirty: false。laravel-pint 39 件・laravel-larastan 38 件・laravel-pest 40 件・verify-self 72 件）。受け入れ条件: `--suite laravel-pint --suite laravel-larastan` が 0、`git ls-files | grep -i baseline` と `grep -n ignoreErrors phpstan.neon` が空。PR #18 の CI の `pint-larastan` も通過。レビュー: 1回目 修正必須1（`phpstan.neon` の緩みの検査が禁止語だけで `excludePaths` などを通していた。全文一致にして直した）・推奨3（`pint.json` の固定、件数の取り出しのテスト、ConfigFallbackTest の黙った null。直した）、2回目 修正必須0・推奨2（Decision Log の書き足しは反映、フィクスチャの判定を期待の全文との一致にする案は見送り）
- [x] U4: （2026-12-18 20:20 JST）`verify.sh` にスイートのグループ（`harness`・`laravel`）を足し、`execplan-run` の検証の手順をグループに合わせる。`harness` ワークフローはハーネスのグループを指定する`required-groups.sh` とテストを足し、`test-verify.sh` の CI 網羅の検査をグループに合わせて作り替えた（計画の書き漏らし。`Decision Log`）。検証: `scripts/verify.sh` 全スイート通過（994078a、dirty: false。verify-self 174 件・execplan-run-required-groups 40 件）、`--group harness`（Sail 停止中）も通過で `latest-groups.json` に `complete: false`。受け入れ条件の各コマンドを実行して確かめた。レビュー: 1回目 修正必須1（`docs/` の下の `*.php` が harness と判定され全スイートを飛ばせた。`*.php` を常に all にして直した）・推奨3（行で読む検査の引用符付きキーとブロックスカラー、SKILL.md の言い方、見直しの時期。直した）、2回目 修正必須0・推奨1（ブロック形式以外の書き方のすり抜け。U5 の `ci-coverage` で読み方をまとめて塞ぐ。`Decision Log`）
- [x] U5: （2026-12-18 21:36 JST）`ci.yml` を作り、Pint・Larastan・Pest（MySQL 8.0 と MariaDB 10.6）を `verify.sh --suite` で回す。`merge-pr.sh` と `agent-authority.md` の期待するチェックに `ci` のジョブを足す`test-ci-coverage.sh`（スイート `ci-coverage`）と `DatabaseServerTest` を足した。検証: `scripts/verify.sh` 全スイート通過（9cfc515、dirty: false。ci-coverage 157 件・merge-pr 121 件・verify-self 104 件・laravel-pest 41 件）。PR #18 の head 9cfc515 で `ci` の `pint-larastan`・`pest (mysql-8.0)`・`pest (mariadb-10.6)` と `harness` が成功（MariaDB の行は `mariadb:10.6` のサービスで `PASS laravel-pest 41 件`。`Artifacts and Notes`）。レビュー: 1回目 修正必須0・推奨3（健康確認を TCP に、行の区切りと制御文字、大文字まじりのキー。直した）、2回目 修正必須0・推奨1（env・with の除外の範囲。U6 へ送る。`Decision Log`）。完了の記録の前に origin/main をマージした（`Decision Log`）。PR2 は PR1 のマージ後
- [x] U6: （2026-12-19 01:31 JST）Livewire 4・Tailwind CSS・daisyUI を入れ、最小のレイアウトを置き、`public/build` をコミットし、再ビルドとの比較を `verify.sh` のスイートと CI のジョブにする。Node の版を1か所で固定する。`scripts/compare-build.sh`（スイート `compare-build-self`）・スイート `laravel-build`・ci のジョブ `build`（`EXPECTED_CHECKS` と `agent-authority.md` の条件3にも）・`FrontendBuildTest`・`app.css` の許可リストの検査を足し、U5 から送った名前で見るキーの除外の範囲を直接の親が env・with の位置に絞った。検証: `scripts/verify.sh` 全スイート通過（2445b4b、dirty: false。laravel-pest 73 件・laravel-build 2 件・compare-build-self 20 件・ci-coverage 167 件・merge-pr 124 件・execplan-run-required-groups 50 件）。PR #21 の head 2445b4b で `build`・`pint-larastan`・`pest (mysql-8.0)`・`pest (mariadb-10.6)`・`harness` が成功（ci https://github.com/yama/tulpa/actions/runs/50338469361 ・harness https://github.com/yama/tulpa/actions/runs/50338469347 ）。レビュー: 1回目 修正必須1（文字列の中の `/*` `*/` で許可外の `@source` が隠れる）・推奨4 → 字句解析に替えた（63986fd）。2回目 修正必須1（`@media source(...)` で包むと走査の起点が広がる。Sail の実ビルドで確かめた）→ 走査に効くものをトップレベル・決まった形・決まった回数だけ許す原則にした（c106995、Decision Log）。3回目 合格（修正必須0・推奨0）。計画からのずれ: レイアウトの置き場を Livewire 4 の既定の `resources/views/layouts/` にした（Decision Log）
- [x] U7: （2026-12-19 09:25 JST）Pest Architecture Testing で設計制約を、用語の検査テストで使わない言葉を検査し、違反のフィクスチャで各規則が落ちることを確かめる。`tests/Arch`（php・security・laravel のプリセットと AGENTS.md の規約の6規則）、違反のフィクスチャ24件と対照を別プロセスの Pest で回すテスト、`AGENTS.md` の表を実行時に読む用語の検査（8語）、スイート `laravel-arch`（ci の `pint-larastan` のジョブに `--suite` を足した）。検証: `scripts/verify.sh` 全スイート通過（29f12e9、dirty: false。laravel-arch 82 件・laravel-pest 87 件・ci-coverage 168 件・verify-self 115 件・execplan-run-required-groups 58 件）。PR #21 の head 29f12e9 で `pint-larastan`・`build`・`pest (mysql-8.0)`・`pest (mariadb-10.6)`・`harness` が成功（ci https://github.com/yama/tulpa/actions/runs/50417194171 ・harness https://github.com/yama/tulpa/actions/runs/50417193964 ）。レビュー: 1回目 修正必須1（エイリアスの `Redis` が素通り。Pest の uses が ext-redis のある Sail で組み込みクラスを外す）・推奨5 → 規約の規則をソースの字句で判定する原則にした（8bb66e7、Decision Log）。2回目 合格（修正必須0・推奨2 → Decision Log の捉えない形）。245e7d1 の CI で `pint-larastan` が `.env` の無い Arch の警告で失敗 → Arch を Laravel の起動から切り離した（a430589、Decision Log・Surprises）。3回目 合格（修正必須0・推奨2 → Surprises の言い切りを直し、警告のフィクスチャを U8 へ）
- [x] U8: （2026-12-19 10:10 JST）Pest Browser Testing（Playwright）を Sail と CI で動かし、トップページのブラウザテストを通す。スイート `laravel-browser`、ci のジョブ `browser`（`EXPECTED_CHECKS` と `agent-authority.md` の条件3にも）、JavaScript のエラーで落ちることを別プロセスで確かめるフィクスチャ、警告のフィクスチャ4本と `phpunit.xml` の `ignoreSuppressionOf*` を足した。検証: `scripts/verify.sh` 全スイート通過（d92ba39、dirty: false。laravel-browser 4 件・laravel-pest 91 件・laravel-arch 82 件・ci-coverage 169 件・merge-pr 126 件・verify-self 119 件・execplan-run-required-groups 63 件）。PR #21 の head d92ba39 で `browser`・`build`・`pint-larastan`・`pest (mysql-8.0)`・`pest (mariadb-10.6)`・`harness` が成功（ci https://github.com/yama/tulpa/actions/runs/50422204156 ・harness https://github.com/yama/tulpa/actions/runs/50422204147 ）。レビュー: 1回目 合格（修正必須0・推奨3 → 捉えない形と落ち方の記録を Decision Log・Surprises に足した）
- [x] U9: （2026-12-19 11:21 JST）並行するワークツリーで Sail を同時に動かす初期化スクリプトを作り、`docs/setup/development.md` と `CLAUDE.md` のコマンドを実際の手順にする。新規クローンから手順をなぞって全スイートを通す。検証: `scripts/verify.sh` 全スイート通過（4f96965、dirty: false。件数は `Artifacts and Notes`）。新規クローンと2つ目のワークツリーで同時に全スイートが通過（cc66dbc。記録は `Artifacts and Notes`）。PR #21 の head 4f96965 で CI の6つのチェックが成功（ci・harness: https://github.com/yama/tulpa/actions/runs/50430740100 ・https://github.com/yama/tulpa/actions/runs/50430740104 ）。レビュー: 1回目 不合格（修正必須1・推奨7）→ 2回目 合格（修正必須0・推奨1）

## Surprises & Discoveries

- 観察: U7 で、`.env` の無い状態の Arch のテストが `Tests: 82 warnings` を出しても、Pest の終了コードは 0 だった。確かめた範囲は「phpdotenv の `@file_get_contents` が出した、`phpunit.xml` の `<source>`（`app` だけ）の外の警告では、`failOnWarning="true"` があっても終了コードが 0」まで（一般に PHP の警告に効かないかは確かめていない）。
  根拠: PR #21 の head 245e7d1 の CI（https://github.com/yama/tulpa/actions/runs/50353930106 ）の `pint-larastan` で、落としたのは `verify.sh` の集計行の `warnings` を失敗にする正規表現だけだった。`.env` の無い写しで再現した。
  影響: この形の失敗を止めているのは `verify.sh` の正規表現（laravel-pest・laravel-arch で同じ）だけで、`phpunit.xml` の設定と二重に止まっていない。`failOnWarning` が効かない理由と、警告のフィクスチャ（`tests/Feature/StrictnessTest.php` は今スキップ・未完了・todo・リスキーの4つだけ）は U8 で扱う（Decision Log）。
- 観察: U8 で、上の `failOnWarning` が効かない条件を特定した。`<source>` の外かどうかではなく、`@` で抑えた警告だけを PHPUnit が数えない（集計行を出す Collision は数える）。
  根拠: 警告のフィクスチャ4本（PHP の警告・`trigger_error` の2種を、`@` の有無で）で、直す前は `@` 付きの2本だけが終了コード 0 だった。
  影響: `phpunit.xml` の `<source>` に `ignoreSuppressionOfPhpWarnings`・`ignoreSuppressionOfWarnings` を足し、4本とも終了コードが非ゼロになった。集計行の正規表現と二重に止まる。
- 観察: `playwright` 1.66.0 以上は、`pestphp/pest-plugin-browser` 4.3.1 から起動すると直後に終了コード 0 で終わる。黙って通るのではなく、ブラウザテストが失敗する（1.66.1 で確かめた）。
  根拠: 1.66.0 から `run-server` が標準入力を読む（`process.stdin.resume()`）。プラグインは標準入力を閉じて起動する。1.59.1〜1.66.1 の9版のソースを比べて確かめた。
  影響: `~1.65.2` に固定した。上げられるのは、プラグインの 4 系が対応するか、PHP 8.4 以上（プラグイン 5 系の条件）へ移った後。

## Decision Log

- Decision: E2E テストは Pest Browser Testing（内部で Playwright を使う）で書く。
  Rationale: メンテナの決定（2026-12-16。ロードマップ 4.1.1 の 006 の「決定済み」）。テストを PHP で書け、Factory・Seeder・DB のリセットをそのまま使える。
  Date/Author: 2026-12-16 / メンテナ決定
- Decision: 生成物 `public/build` をリポジトリにコミットし、CI でソースから再ビルドした結果と比べる。
  Rationale: メンテナの決定（2026-12-16。同上）。ZIP 配布でも Git デプロイでも本番に Node.js が要らない。
  Date/Author: 2026-12-16 / メンテナ決定
- Decision: Livewire と Alpine.js は Livewire がサーバから配信する既定の方式で使い、Vite でバンドルしない。Vite でビルドするのは CSS だけにする（独自の JS が要るようになったら、そのときに足す）。
  Rationale: `docs/architecture/hosting-and-operations-constraints.md`「2.2」の方針。独自にバンドルすると `composer update` のたびに再ビルドが要り、生成物の差分が増える。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: テストは SQLite ではなく Sail の MySQL の `testing` DB で実行する。MariaDB 10.6 は同じ Pest のスイートを CI の行列で MariaDB のサービスに向けて回し、ローカルには MariaDB を置かない。
  Rationale: 本番で使う DB の挙動の違いを CI で捕まえる。`docs/setup/development.md` は MariaDB の互換を CI で確かめると書いている。スイートを分けないので、ローカルと CI の検証の中身は同じで、接続先だけが違う。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: Laravel のスイートは `scripts/laravel-run.sh <コマンド>…` を通して実行する。ローカルでは `./vendor/bin/sail` 経由だけで実行し、Sail が起動していなければ起動方法を示して失敗する（ホストの PHP・Node へ落ちない）。`CI=true` のときだけランナーの上で直接実行し、どちらで実行したかを最初の行に出す。CI では Sail のコンテナを組み立てず、`shivammathur/setup-php` と `actions/setup-node` で入れた PHP 8.3・Node で実行する。
  Rationale: `AGENTS.md` の「ホストで回さない」はローカルの開発機の規則で、CI のランナーは使い捨て。CI で Sail を組み立てると毎回イメージのビルドが要る。ローカルとの差は、生成物の比較（U6）と同じテストの実行で表に出る。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: `verify.sh` にグループを足し、Laravel に触れない ExecPlan は `execplan-run` の単位の完了を `--group harness` の完全な実行で判断してよいことにする。どのグループで判断するかは、単位の差分（`<単位の開始コミット>..HEAD`。完了の判断では PR 全体の `base..head`）が変えたパスから `.agents/skills/execplan-run/required-groups.sh` が機械的に決める。ハーネスだけのパスの許可リストに入らないパスが1つでもあれば全グループにする（統括役の判断に頼らず、迷う場合は重い側に倒す）。`ci.yml` は `paths` で絞らず、すべての PR で回る。
  Rationale: ロードマップの条件「Sail を起動しないハーネスだけの作業が、ハーネスのスイートだけで `verify.sh` を回せる」。ExecPlan 004 の契約では全スイートの実行だけが完了の根拠で、Laravel のスイートが入ると Sail なしでは完了できない。CI がすべての PR で全部を回すので、最終の合否は緩まない。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: Larastan は、雛形のコードがベースライン（既存の違反を許す一覧）なしで通る最も高いレベルにし、実際のレベルをこの `Decision Log` に書く。ベースラインは作らない。
  Rationale: 新規のコードなので、既存違反の棚上げが要らない。後から上げるのは難しい。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: `.env.example` の既定値は `QUEUE_CONNECTION=sync`、`CACHE_STORE=file`、`SESSION_DRIVER=file`、`BROADCAST_CONNECTION=log` にし、許可する値（`QUEUE_CONNECTION` は `sync`、`CACHE_STORE` は `file`、`SESSION_DRIVER` は `file` か `database`、`BROADCAST_CONNECTION` は `log` か `null`）以外と、キーが無いものを拒否するテストで固定する。
  Rationale: `docs/architecture/hosting-and-operations-constraints.md`「3.2」の初期前提。雛形の既定は Queue・Cache・Session が `database` で、Queue を `database` にすると常駐ワーカーか Cron が無い共有ホスティングではジョブが実行されない。高機能なサーバでは `.env` だけで切り替えられる。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: 開発の PHP は 8.3（`docs/requirements.md` の最低の版）にし、CI も 8.3 で回す。Sail の 8.3 のランタイムが使えなければ、使える最も低い 8.3 以上の版で開発し、CI は 8.3 のままにして、その理由をここへ書き足す。
  Rationale: 共有ホスティングで使える最も低い版で動くことを確かめる。代替の版に移るときは [U1] の `8.3.` の受け入れ条件を変えることになるので、厳格の再了承を受ける。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: `public/build` が `origin/main` の取り込みで衝突したら、どちらかの側を採ってから Sail の中で `npm run build` をやり直し、その結果をマージコミットに入れる（手で衝突を解かない）。`.gitattributes` で `public/build/**` を `linguist-generated` にし、PR の差分の表示で畳む。
  Rationale: Tailwind CSS はテンプレートのクラスから CSS を作るので、画面に触れる並行の PR は生成物で必ず衝突する。生成物はソースから決まるので、再ビルドが唯一の正しい解き方で、CI の比較（U6）が誤りを落とす。`execplan-run` は `origin/main` の取り込みを単位の境目でだけ行うので、再ビルドもそこで行う。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: Node のメジャー版を `.nvmrc` の1か所に持ち、CI は `actions/setup-node` の `node-version-file` でそれを読み、Sail の Node の版がそれと一致することをテストで確かめる。
  Rationale: ロードマップの条件「Node の版を固定し、ローカルと CI で生成物が一致する」。版を2か所に書くと片方だけ上がる。
  Date/Author: 2026-12-18 / Claude（計画作成時の仮決め）
- Decision: メンテナがこの ExecPlan の着手を了承した。あわせて、`verify.sh` のグループと `required-groups.sh`（ExecPlan 004 の検証の契約を変えるもの）はこのまま入れる、を選んだ。了承は `Interfaces and Dependencies` の依存の一覧を含む。`Approved` を `2026-12-18 yamamoto`、`Next Actor` を `AI` にした（AI がメンテナの指示を転記）。
  Rationale: メンテナの指示（2026-12-18、統括役のセッションでの選択で「了承する」と「verify.sh のグループと required-groups.sh はこのまま入れる」を選んだ）。レビュー強度が厳格なので了承は人が行い、AI は指示に基づいて転記だけをする（`.agents/PLANS.md`「状態の表」の了承の遷移）。
  Date/Author: 2026-12-18 / メンテナ決定
- Decision: U1 の雛形の配置。`laravelsail/php83-composer` で `composer create-project laravel/laravel "^13.0"` を一時ディレクトリに作り、ルートへ移した。ルートに足したファイルは `app/`・`bootstrap/`・`config/`・`database/`・`public/`・`resources/`・`routes/`・`storage/`・`tests/`・`.env.example`・`.gitattributes`・`.npmrc`・`artisan`・`compose.yaml`・`composer.json`・`composer.lock`・`package.json`・`phpunit.xml`・`vite.config.js`（`.npmrc` は `Scope` の「ほかに雛形が置くファイル」）。`.gitignore`・`.editorconfig` は削除行なしで追記した。雛形の `AGENTS.md`・`CLAUDE.md`（Laravel Boost の案内。ホストへ PHP を入れる指示で方針に反する）・`README.md`・`.github/*`・`CHANGELOG.md`・`.styleci.yml` は捨てた。Sail の stub の MySQL は `mysql:8.4`、`sail:install` の PHP の既定は 8.6 だったので、`compose.yaml` を `mysql:8.0`・ランタイム 8.3 に書き換えた（Sail を更新して `sail:install` をやり直すと戻る）。雛形の依存は外さない（Composer: `laravel/tinker`・`fakerphp/faker`・`laravel/pail`・`laravel/pao`・`mockery/mockery`・`nunomaduro/collision`・`phpunit/phpunit`。npm: `concurrently`・`@laravel/multiplex`）。`laravel/sail` を `require-dev` に足した。`package-lock.json` は U6 で作る。初回導入の `sail up` に `--wait` を付けた（MySQL のヘルスチェックを待つ）。
  Rationale: `Scope` の「雛形がルートに置くファイルの一覧を U1 で `Decision Log` に書く」。依存とイメージは `Interfaces and Dependencies` の範囲内（独立レビューで上流の雛形 v13.11.0 と全ファイルを照合し、`composer.lock` に PHP 8.4 以上を要求するものが無いことを確かめた）。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: `scripts/tests/test-verify.sh` の「登録したスイートがすべて CI で回る」検査（ExecPlan 004 から main にある）から、U2・U3 の間だけ `laravel-` で始まるスイートを外す（`ci_excluded` の1か所）。U4 でこの検査をグループに合わせて作り替え（`harness` のグループは `harness.yml` の `--group harness` で回ること、`laravel` のグループは U5 の `ci-coverage` が `ci.yml` での網羅を確かめる）、この除外を消す。
  Rationale: 計画はこの既存の検査を見落としていた。U2 で `laravel-pest`・`laravel-run-self` を登録すると、`ci.yml`（U5）がまだ無く `harness.yml` は U4 のグループ指定だけが `Scope` なので、全スイートが通らない。U4 で `harness.yml` を `--group harness`（`--suite` が0行）にすると、ハーネスの8本もこの検査で落ちるので、作り替えはどのみち U4 で要る。`test-verify.sh` は `Scope` の中で、受け入れ条件・権限規定は変えない。除外は作業ブランチの上だけで、PR1 は U5（`ci-coverage`）を終えてからマージするので、`main` に網羅の穴は入らない。除外の対象外が今までどおり検査されることはフィクスチャで固定した。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: U2 の実装の決定。(1) 雛形の依存の `laravel/pao` は AI エージェントの環境変数（Sail がコンテナへ渡す）を見ると Pest・PHPStan の出力を JSON に替えるので、`laravel-run.sh` がローカル・CI の両方で `PAO_DISABLE=1` を付ける（件数の取り出し方を1通りにする）。(2) Sail での実行は `sail exec -u sail -e PAO_DISABLE=1 <サービス>`（`docker compose exec` への素通し）に揃え、端末でなければ `-T` を付ける。起動の確認は `sail ps --status running --services` の完全一致。(3) 設定のキャッシュの検査は CI でも行う。(4) `laravel-pest` の件数は集計行の `passed`、失敗にする出力は集計行の `skipped`・`incomplete`・`risky`・`todos`・`warnings` の件数だけ。(5) `failOn` は計画の4種と `failOnEmptyTestSuite`。deprecation・notice は失敗にしない。(6) Session・Cache は `file`、Queue は `sync`。(7) `phpunit.xml` の `DB_DATABASE=testing` に `force="true"`（CI の環境変数でも接続先を固定）。(8) スキップなどのフィクスチャは `phpunit.xml` のテストスイートに入れず、パスを指定したときだけ実行する。
  Rationale: `Autonomy and Stop Conditions` の AI が決めてよい範囲（スイートの名前と件数の取り出し方・Session ドライバ）と、実装の方法。pao は雛形の依存で、外すかどうかも AI が決めてよい範囲だが、残して止める方が雛形との差が小さい。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: 上の「`test-verify.sh` の CI 網羅の検査から `laravel-` を暫定で外す」を撤回する。除外は消し、`.github/workflows/ci.yml` の最小版を U2 に前倒しして、Laravel のスイートを CI で回して検査を通す（ジョブ `laravel-run-self` と、MySQL 8.0 のサービスで `laravel-pest` を回す `pest`。すべての pull_request で走る）。MariaDB の行列・`merge-pr.sh` の期待するチェック・`agent-authority.md`・`ci-coverage` は U5 のまま。CI 網羅の検査は、U5 の書き方の約束（1行の `run: bash scripts/verify.sh --suite …`）も数えるようにした（受け付ける形を1つ足しただけで、前の検査が落としていたもので新しい検査が通すのは1行の run の形だけ）。あわせて `config/queue.php`・`cache.php`・`session.php` の env のフォールバックを `sync`・`file`・`file` にした。
  Rationale: U2 の独立レビュー（修正必須）。検査を緩めて全スイートを通すのは `Design Priority`「検証を通すために検査を緩める方向の判断はしない」と `agent-authority.md`・`AGENTS.md` の品質ゲートの規則に反し、除外を消す仕組みも文だけだった。`ci.yml` は `Scope` の新設ファイルで、前倒しは単位の順の入れ替えにとどまり、受け入れ条件は変えない。フォールバックは `hosting-and-operations-constraints.md` 3.2「既定値は共有ホスティングで動く値」に揃える（レビューの推奨）。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: U3 の決定。(1) Larastan のレベルは `max`。雛形は max で8件の違反が出たが、すべてコードの直しで0件にした（`ignoreErrors`・ベースライン・インラインの無視は使わない）。(2) PHPStan にはインラインの無視を禁じる設定が無いので、`phpstan.neon` のレベル・includes（Larastan の拡張だけ）・無視の設定の不在と、検査するパスに `@phpstan-ignore` 系が無いことを Pest のテスト（`StaticAnalysisTest`、`laravel-pest` の中）で固定した。(3) スイート `laravel-pint` の件数は `pint --test` の集計行の files、`laravel-larastan` の件数は `phpstan analyse --debug` が出す検査したファイルのパスの行数（件数0なら verify.sh が失敗にする）。(4) CI のジョブ名は `pint-larastan`（DB と .env を置かない）。(5) Pest のテストは `$this->get()` などが max で型を失うので、`Pest\Laravel\get()` などの関数の形で書く。Pest の `extension.neon` は Expectation を型の検査から外す（検査を緩める）ので include しない。
  Rationale: `Decision Log` の Larastan の方針と `Design Priority`（検査を緩めない）。レベルは AI が決めてよい範囲。崩した `phpstan.neon`（レベル 9・ベースラインの include・`ignoreErrors`・Pest の拡張の include）でテストが落ちることを確かめた。
  Date/Author: 2026-12-18 / AI（execplan-run）

- Decision: 上の U3 の決定 (2) を改める。`phpstan.neon` は禁止語の列挙ではなく、コメント行と空行を除いた本文が期待の全文（includes は Larastan の拡張1行、parameters は `level: max` と `paths` だけ）に一致することで固定し、インラインの無視を探すパスも同じ定数 `ANALYSED_PATHS` から取る。`pint.json` も `{"preset": "laravel"}` との完全一致で固定する。崩した設定のフィクスチャ（`excludePaths`・`paths` の削減・`checkExplicitMixed: false`・`ignoreErrors`、Pint の規則の無効化・`exclude`・`notPath`・別の preset）で判定が落ちることを確かめる。`laravel-pint`・`laravel-larastan` の件数の取り出しは `test-verify.sh` で本物の行の正規表現とコマンドを使って確かめる。
  Rationale: U3 の独立レビュー（修正必須）。禁止語の列挙では `excludePaths`・`paths` の削減・`checkExplicitMixed: false` などの緩みを通していた。許す形を全文で固定すれば、名前を知らない緩め方も落ちる（fail-closed）。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: U4 の決定。(1) グループは一覧の行の先頭の欄に書く（`グループ::名前::パス::件数::失敗::コマンド`）。区切りの見出しの形だと行を動かしただけで所属が黙って変わるため。前の5欄の行は形の誤り（終了コード 2）。`Context and Orientation` と ExecPlan 004 が書く `名前::パス::…` の形はこれで変わる。(2) 記録の書き先は、引数なしの全スイートが `<SHA>.json`・`latest.json`（`complete: true`）、`--group` が `latest-groups.json`（全グループを並べても `complete: false`）、`--suite` が `latest-partial.json`。`--list` と `--suite` の併用も誤りにした。(3) `required-groups.sh` の許可リスト（`HARNESS_ONLY` の1か所）は狭い側に倒し、`.github/` 全体・ルートの設定ファイル・`scripts/` の新しいファイルを入れない。変わったパスが0件なら `all`。`--worktree` は作業ツリー・index・追跡外を見る。(4) `test-verify.sh` の CI 網羅の検査をグループに合わせて作り替えた（計画の書き漏らし。`harness.yml` に `--suite` が無くなるとハーネスのスイートが落ちる）。harness のスイートは「すべての pull_request で走り、`if:`・`continue-on-error`・`shell:`・`env:` を持たないワークフローが、1行の `run: bash scripts/verify.sh --group harness` を実行する」こと、laravel のスイートは絞りの無い `ci.yml` の `--suite` で回ること。前の検査が落としていたものは新しい検査も落とし、`ci.yml` 以外や絞り付きのワークフローの `--suite` を数えなくなった分だけ厳しくなった。(5) `ci.yml` の `laravel-run-self` のジョブは、harness のグループとして `harness.yml` でも回るので2重になる。`EXPECTED_CHECKS` と組みなので U5 で決める。
  Rationale: `Autonomy and Stop Conditions` の AI が決めてよい範囲（属し方の書き方）と、`Plan of Work` U4 の実装。CI 網羅の検査の作り替えは `Scope` の `scripts/tests/test-verify.sh` の中で、受け入れ条件と権限規定は変えず、検査を緩めない（実ファイルを崩した写しで、作り替えの前後で落とすものが同じか厳しくなったことを確かめた）。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: U4 の CI 網羅の検査（`test-verify.sh` の `WF_PY`、行で読む）に残る、ブロック形式以外の書き方のすり抜け（フロー形式の `defaults: {run: {shell: …}}`、複数行のフローシーケンス、アンカー・タグ付きやキーにコロンのあるブロックスカラー、`with:` の下の `run`、複合キー）は U4 では直さず、U5 で `ci-coverage` を作るときに読み方を1つにまとめ、拒否を足す形（値が `{`・`[`・`&`・`*`・`!` で始まる行と `?` の行を失敗、行末が `|`・`>` のブロックスカラーをキーの形を問わず取る、`steps:` の下の `run` だけを数える）で塞ぐ。`required-groups.sh` は `*.php` をどこでも `all` にする（Pint はドットの外の `*.php` をすべて読む）。`laravel` のグループにスイートを足す単位（U6〜U8）と、既存の `laravel` のスイートが読むパスを広げる単位で `HARNESS_ONLY` を見直す（U6 では Tailwind v4 の自動のソース検出が `docs/` などを読まないかを確かめる）。
  Rationale: U4 の2回目の独立レビューの推奨。どれも意図して書かないと起きない形で、fbbb3b8 の検査からの退行ではなく、`.github/` を変える単位は `required-groups.sh` で常に全スイートになり独立レビューを通る。U5 の `ci-coverage` も同じワークフローの読み方が要るので、2か所に別々の読み方を持たない。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: U5 の決定。(1) ワークフローの読み方は `scripts/tests/test-ci-coverage.sh` の1か所に置き、`test-verify.sh` の CI 網羅の節（フィクスチャを含む）をそこへ移した（`test-verify.sh` の件数は減るが、前の検査が落としていたものは新しい検査もすべて落とす。独立レビューで新旧の件名を突き合わせて確かめた）。U4 から送ったすり抜けに加え、行の区切り（U+0085・U+2028・U+2029）・制御文字・BOM、名前で見るキーの大文字まじりも失敗にした。(2) `ci.yml` の `laravel-run-self` のジョブは消した（harness のグループとして `harness.yml` の `--group harness` で回る。2か所で回すと `EXPECTED_CHECKS` に余計な名前が要る）。`EXPECTED_CHECKS` は `harness`・`pint-larastan`・`pest (mysql-8.0)`・`pest (mariadb-10.6)` で、`agent-authority.md` の条件3と順序まで一致を検査する。(3) サービスの健康確認は TCP（`-h 127.0.0.1 --protocol=tcp`）にした（ソケットの ping は初期化中の一時サーバでも通る）。(4) `harness.yml` は Scope の「U4 のグループ指定だけ」の外の注記1行（確かめるスクリプトの名前）を直した。実態に合わせる最小の修正。(5) 名前で見るキーの綴りの検査で、`env:`・`with:` の下を除く範囲が「パスのどこかに env か with がある」と広く、ジョブの id を `env` にするとその下で外れる。前（626c975）にはこの検査自体が無く退行ではないので、U6（`ci.yml` と `ci-coverage` を触る）で「直接の親が env・with の位置だけ」に絞り、フィクスチャを足す。
  Rationale: `Plan of Work` U5 と U4 の決定（読み方を1つにまとめる）。(3)〜(5) は U5 の独立レビューの推奨。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: U5 では、単位の完了の記録の前に `origin/main` をマージした（9cfc515）。PR #15〜#17 が main に入って PR #18 が衝突し、衝突中は GitHub が pull_request のワークフローを動かさないため、受け入れ条件の「PR の head で `ci` が成功」を確かめるには取り込みが要った。一方 `execplan-run` の手順 3 の 10 は「境目でだけマージする」とし、`Plan of Work` は「CI の成功を確かめてから `Progress` を記録する」とする。両立しないので、独立レビューの合格（2回目、d6c8cab）の後にマージし、CI の成功を確かめてから記録した。マージ後に CI が落ちれば、範囲にマージを含む修正になるので止めて人に渡すつもりだった（落ちなかった）。
  Rationale: レビューの済んだ head で取り込めば、レビューの範囲（5191702..d6c8cab）に main の変更は混ざらない。CI の結果を要る単位（U6・U8）で同じことが起きうるので、手順書の改善候補とする（衝突中の PR で CI を要る受け入れ条件の扱い）。
  Alternatives: 先に `Progress` を記録して境目にしてからマージする案は、CI 未確認のまま完了とすることになるので採らなかった。人に止める案は、レビュー済みで戻せる判断なので採らなかった。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: PR1 の Ready の後、Codex の自動レビューの指摘（P1）で、テストの説明と雛形（Laravel 13 のスケルトン）の英語のコメントを日本語にした（`AGENTS.md`「言語」）。`config/` の枠付きの見出しのコメントは全訳でなく短い要約にした。コメントアウトされたコード・docblock の型の注釈・ライセンスの表示・設定のキー名と一致させる識別子は英語のまま。Laravel の雛形と後で比べるときはコメントの差分が大きく出る。
  Rationale: 雛形から来たものも、このリポジトリで持つファイルは規約の対象。U1 で雛形を置いたときに見落とした。今後 Laravel のパッケージが雛形を足すとき（U6 の Livewire など）も、同じく日本語にする。
  Date/Author: 2026-12-18 / AI（execplan-run）
- Decision: U6 の決定。(1) レイアウトは計画の `resources/views/components/layouts/app.blade.php` でなく `resources/views/layouts/app.blade.php` に置き、`<x-layouts::app>` で使う。Livewire 4 は既定で `layouts` の名前空間をこのディレクトリに当て、全画面コンポーネントの既定のレイアウトを `layouts::app` にするため（計画の場所だと、全画面コンポーネントを作るときに設定の変更が要る）。どちらも `@source '../views'` の中なので検査の意味は変わらない。(2) `app.css` は `@import 'tailwindcss' source(none)`・`@source '../views'`・daisyUI の `@plugin` だけにし、許可した形以外を拒否する検査を置く。@tailwindcss/vite 4.3.5 のソースと実際のビルドで、`source(none)` のときは `@source` だけを走査することを確かめた（外すと範囲の外のフィクスチャのクラスが生成物に現れた）。そのため `required-groups.sh` の `HARNESS_ONLY` は変えない（`docs/`・`.agents/` は生成物に効かない）。(3) 再ビルドは `laravel-run.sh` の中の1つのシェルで一時ディレクトリへ行い、その場で `compare-build.sh` で比べる（ホストの一時ディレクトリはコンテナから見えず、作業ツリーを汚さないため）。(4) Node の版の正本は `.nvmrc`（メジャー版 24）。Sail の `NODE_VERSION` との一致を Feature のテストで、実行時の版との一致を `laravel-build` で確かめる。マイナー版の差で生成物が変われば CI の `build` が落ちて分かるので、そのときに完全な版で固定する。(5) 雛形の bunny フォントと入口の JS（中身が空の `resources/js/app.js`）を外した（ビルドのたびのネットワーク取得を避け、CSS だけをビルドする決定に合わせる）。(6) ci のジョブ `build` を `EXPECTED_CHECKS` と `agent-authority.md` の条件3に足した（順は harness・pint-larastan・build・pest の2行）。(7) U5 から送った、名前で見るキーの綴りの検査の除外の範囲を、直接の親が env・with の6つの位置だけに絞った（直す前は6本のフィクスチャが素通りすることを確かめた）。
  Rationale: `Plan of Work` U6 と U5 の決定 (5)、`HARNESS_ONLY` を見直す時期の約束（U4）。
  Alternatives: 再ビルドを無視するディレクトリへ出す案は、作業ツリーにディレクトリが要るので採らなかった。レイアウトを計画の場所に置き Livewire の設定で名前空間を変える案は、設定ファイルの公開が要るので採らなかった。
  Date/Author: 2026-12-19 / AI（execplan-run）
- Decision: `app.css` の許可リストの検査は、Tailwind の走査に効くもの（`@import`・`@source`・`@plugin` と `source(` の語）を、トップレベル（文字列の外の `{ }` の深さ 0）・決まった形・決まった回数だけ許し、ほかの at-rule は走査に効かないと確かめて足すまで許さない。CSS は文字列とコメントを1回の走査で読み分ける字句解析で読み、分からない入力（バックスラッシュ・閉じない文字列やコメント・文字列の中のコメントの記号・釣り合わない括弧）は違反に倒す。
  Rationale: U6 の独立レビューで、正規表現で CSS を読む検査が、文字列の中の `/*`・エスケープ・`source('none')`・`@media source(...)` での包み込みを素通りさせると分かった（最後のものは Sail の実ビルドで、範囲の外のクラスが生成物に出ることを確かめた）。この検査は `required-groups.sh` の `HARNESS_ONLY`（`docs/`・`.agents/` は harness だけ）の根拠なので、抜け道を1つずつ塞がず原則で閉じる。
  Alternatives: 見つかった形を1つずつ違反にする案は、次の形で素通りが続くので採らなかった。`@theme`・`@layer` を今のうちに許す案は、今は使わず走査への影響を確かめていないので採らなかった（ExecPlan 008 などで要るときに確かめて足す）。
  Date/Author: 2026-12-19 / AI（execplan-run）
- Decision: U7 の決定。(1) `laravel-arch` は新しいジョブを作らず、DB を使わない既存のジョブ `pint-larastan` の1行の run に `--suite` を足す（ジョブ名を変えると `EXPECTED_CHECKS`・`agent-authority.md` の条件3・必須チェックの設定まで変わるため）。(2) AGENTS.md の規約の6規則は `tests/Support/ArchRules.php` に名前空間を引数に取る形で持ち、`App` とフィクスチャに同じ関数を当てる。フィクスチャは規則1つと名前空間1つを環境変数で渡し、本番と同じ phpunit.xml の別プロセスの Pest で、規則ごとに単独で落ちること（`⨯ <規則名>`・失敗の文・`Tests: 1 failed`）と、対照が通ることを確かめる。(3) Pest の `toUse`・`toHaveMethod` は継承元まで見て Model 自身の `booted`・`$dispatchesEvents` で全モデルが落ちるので、Pest の Targeted（@internal。版は composer.lock で固定）で書く。(4) Pest の Arch の穴を塞ぐ: 1ファイルの最初の宣言しか読まないので autoload のディレクトリで宣言がちょうど1つを確かめる、`ignoring` が前方一致なので Enum の除外は末尾に `\` を付ける（Laravel のプリセットの `ignoring('App\Enums')` は `App\EnumsXxx` を通す）、`toUse` はエイリアスの `Redis` を素通りさせるので uses を照合する、Targeted の規則は `@pest-arch-ignore-*` の注釈で外れるので注釈を禁止する。(5) プリセットの対象は Pest が決め（tests/ の外の autoload）、名前空間を引数に取れないので、フィクスチャのテストは置かず一時的な違反で落ちることを確かめた。(6) 用語の検査は `AGENTS.md`「## 用語定義」の表の「使わない言葉」の列を実行時に読み、表の形が崩れたら例外にする。フィクスチャは Pint・PHPStan に読まれない `.txt`・`.md`。(7) `required-groups.sh` の `HARNESS_ONLY` は変えない（`AGENTS.md` は元から入っていない。読むパスが `all` になることをテストに足した）。
  Rationale: `Plan of Work` U7（実装の形は Pest の Arch の評価の仕方に合わせて U7 で決める）と、検査を緩めない原則。
  Alternatives: 新しいジョブ `arch` を作る案は期待するチェックの変更が広がるので、`pest` の行列に入れる案は DB の要らない検査を2回回すので採らなかった。規則が捉えない書き方（文字列での `Event::listen('eloquent.*')`、トレイトの `boot<Trait>`・`initialize<Trait>`、`setObservableEvents`）は計画が挙げた形の外として残す（後の単位で要れば足す）。
  Date/Author: 2026-12-19 / AI（execplan-run）
- Decision: AGENTS.md の規約の Arch の規則は、実行環境（PHP の拡張の有無・autoload・Pest の内部の既定値）に左右されない読み方（PhpToken でソースの字句を読み、名前空間・use 文・完全修飾・相対の名前を解決する）で判定する。Redis の規則・イベントを登録する属性（`ObservedBy`・`Boot`・`Initialize`）・イベントの登録の呼び出し（`whenBooted` を含む）は字句で、トレイトや継承から来る boot の口とイベントのプロパティはプロジェクトのコードだけで決まるリフレクションで見る。宣言の検査は「composer.json の PSR-4 の置き場から決まる名前の宣言がちょうど1つ」にする。捉えない形（コンテナの文字列キー `app('redis')`・設定のドライバ名・文字列や動的なクラス名・Redis を内部で使う Laravel のほかのクラス、実行時の `$this->dispatchesEvents` の代入・`Event::listen('eloquent.*')`・可変メソッド名・トレイトの `boot<Trait>`・`setObservableEvents`・インスタンス経由の登録）は残し、要る単位で足す。
  Rationale: U7 の独立レビューで、Pest の uses が ext-redis のある Sail で組み込みクラスの `Redis` を外し、エイリアスの `Redis` が素通りすると分かった（環境で結果が割れる）。Decision Log の U7 の決定 (4) の「uses を照合して塞ぐ」は成り立っていなかったので、この項目で改める。
  Alternatives: Pest の uses の照合を残して字句と併用する案は、環境で結果が割れる照合を残すので採らなかった。ext-redis を Sail から外す案は、検査が実行環境に依存する根を残すので採らなかった。
  Date/Author: 2026-12-19 / AI（execplan-run）
- Decision: Arch のスイートは Laravel のアプリを起動しない（`tests/Pest.php` で TestCase を Feature だけに当て、Arch が Laravel の TestCase で動いたら落とすガードを置く。ファイルとプロセスは素の PHP と Symfony Process で扱う）。あわせて、U7 の再レビューの推奨のうち、ext-redis のほかのグローバルのクラス（`RedisException`・`RedisArray`・`RedisSentinel`。単独で Redis を使える形ではない）と、`routes/`・`bootstrap/` の PHP（計画の文言は `app/`）は規則の対象にせず「捉えない形」に足す。
  Rationale: PR #21 の CI の `pint-larastan` は `.env` を作らないので、TestCase で Laravel を起動する Arch のテストが `.env` を読めず警告で落ちた。ジョブで `.env` を作る対症療法でなく、直前の決定「Arch の規約の規則は実行環境に左右されない読み方で判定する」に揃える。
  Alternatives: `ci.yml` の `pint-larastan` で `.env` を作る案は、手元と CI の違いを残したまま隠すので採らなかった。`.env` の無い写しで Arch を回すスイートを足す案は、写しを作る仕組みが大きいので採らなかった（ガードと、ファサードを使うとその場で落ちることで足りる）。
  Date/Author: 2026-12-19 / AI（execplan-run）
- Decision: 「集計行の語を `phpunit.xml` の設定と二重に止める」（`Plan of Work` の `laravel-pest` の登録）が警告（warnings）では成り立っていないので、U8 で `tests/Feature/StrictnessTest.php` に警告のフィクスチャを足し、`failOnWarning` で止まらない形があるなら `verify.sh` の正規表現だけで止まることをテストで固定する（止める仕組みを足すか、理由を書く）。
  Rationale: U7 の CI の失敗で見つけた（Surprises）。今は `verify.sh` の正規表現で止まっていて検査は緩んでいないが、二重の約束の片方が欠けたまま担当の単位が無かった（U7 の再レビューの推奨）。U8 は Pest の設定とテストの実行に触れる単位なので、そこで扱う。
  Alternatives: U7 の中で足す案は、合格したレビューの範囲を広げるので採らなかった。U9 で扱う案は、U9 が文書と並行のワークツリーの単位なので採らなかった。
  Date/Author: 2026-12-19 / AI（execplan-run）
- Decision: U8 の決定。(1) Sail の Dockerfile は公開しない。Sail 8.3 のランタイムは `playwright install-deps` を実行済みで、足りないのはブラウザ本体だけなので、`PLAYWRIGHT_BROWSERS_PATH` を作業ツリーの無視するディレクトリ（`.playwright-browsers/`）に向ける。既定の `node_modules` の中は `laravel-build` の `npm ci` で消える。(2) Chromium を入れる手順は `verify.sh` の `laravel-browser` の1か所に置き、`laravel-run.sh` 経由で lock の版に合うものを入れる（ローカルの Sail と CI で同じ）。CI のジョブが別に入れるのは OS のパッケージだけ。(3) ci のジョブ `browser` を `EXPECTED_CHECKS` と `agent-authority.md` の条件3の末尾に足した。(4) 警告は `phpunit.xml` の `<source>` の属性で止める仕組みを足した（Surprises）。`required-groups.sh` の `HARNESS_ONLY` は変えない。
  Rationale: `Plan of Work` U8 と、警告を二重に止める決定。
  Alternatives: Dockerfile に焼き込む案は、Playwright の版が lock と二重管理になるので採らなかった。名前付きボリュームに置く案は、所有者が root になり sail ユーザーが書けない見込み（未検証）なので採らなかった。
  Date/Author: 2026-12-19 / AI（execplan-run）
- Decision: ブラウザテストの `PageSmoke` が捉えない形を残す: Promise の未処理の拒否、`console.error`・`console.warn`・`console.info`、スクリプトや CSS の読み込みの失敗（404 など）、検査の時点より後に起きるエラー。プラグインが集めるのは window の `error` イベントと `console.log` だけのため。塞ぐ（Playwright の `console`・`pageerror`・`requestfailed` を集める）のは、業務の画面が入る ExecPlan 007 以降で要るときに決める。また、`ignoreSuppressionOf*` により、vendor の中の `@` で抑えた警告（例: Laravel の `Filesystem::delete` の `@unlink` の失敗）でもテストが落ちる。従来から `verify.sh` の正規表現で落ちていたので新しい厳しさではない。
  Rationale: U8 の独立レビューの推奨。トップページでは、Livewire・Alpine の存在と背景色の検査が読み込みの失敗を部分的に補っている。
  Alternatives: `restrictWarnings` で `<source>` の中の警告に限る案は、U7 で見つけた形（phpdotenv の警告）を見逃すので採らなかった。
  Date/Author: 2026-12-19 / AI（execplan-run）
- Decision: U9 の決定。(1) ポートは 20000 + 1000 ×（`compose.yaml` での順番）+ 枠（0〜999）。枠はディレクトリの絶対パスのハッシュから始め、ほかのワークツリーの `.env`・Docker のコンテナ・使用中のポート・既定値と重なれば1つずつ進める。(2) 公開するポートの変数は `compose.yaml` の `ports` から読み、一覧を書き写さない。知らない書き方・上書きファイル・docker の失敗では `.env` を作らずに止まる。(3) 初回導入も同じスクリプトを使い、手順を1本にする。(4) Compose のプロジェクト名はディレクトリ名だけで決まり、同じ名前のディレクトリは場所が違っても DB を共有するので、同じ名前のコンテナが別のディレクトリにあれば止める。
  Rationale: `Plan of Work` U9。起動していない別のクローンは見えないので、番号をハッシュで散らす。偶然重なれば `sail up` がポートの衝突で失敗して分かる。相手のコンテナが無くボリュームだけ残る場合は検出できず、手順書の注意だけになる。
  Alternatives: 空きポートを先頭から選ぶ案は、見えないクローンと重なりやすい。ハッシュだけで決める案は、重なりを検出できない。
  Date/Author: 2026-12-19 / AI（execplan-run）
## Outcomes & Retrospective

達成したこと: Laravel 13 が Sail（PHP 8.3・MySQL 8.0）で動き、トップページが Livewire 4・Tailwind CSS・daisyUI で表示される。テスト・設計制約・整形・静的解析・生成物の差分・ブラウザテストが、ローカルと CI で同じ `scripts/verify.sh` から回り、落ちれば自律マージが止まる。新規クローンと並行するワークツリーは、`docs/setup/development.md` の手順だけで動く。

必須にすべき CI のチェック名（GitHub の設定は人が行う）: `harness`・`pint-larastan`・`build`・`pest (mysql-8.0)`・`pest (mariadb-10.6)`・`browser`。

残課題:

- Playwright は 1.65 系に固定している。上げられる条件は `Surprises & Discoveries`
- ブラウザテストが捉えない形（Promise の未処理の拒否・`console.error`・読み込みの失敗など）を塞ぐかは、業務の画面が入るときに決める（`Decision Log`）
- 起動していない別のクローンとのポートの重なりと、ボリュームだけが残る同じ名前のディレクトリは、初期化のスクリプトでは見つけられない

学び:

- 正規表現の一覧で悪い形を落とす検査は、レビューのたびに抜けが見つかった（CSS の読み取り・設計制約）。字句に分けて、決めた形だけを通す方式に変えて閉じた
- CI のジョブごとに環境が違う（`.env` の有無・PHP の拡張）。設計制約の検査を実行環境から切り離すと、どこでも同じ結果になった

## Context and Orientation

Tulpa はフリーランスエンジニアとエージェント会社の業務（案件・契約・稼働記録）をつなぐ OSS で、一般的な国内レンタルサーバ（共有ホスティング）で動くことを重視している。この ExecPlan の時点ではアプリのコードは無く、リポジトリのルートには `AGENTS.md`・`CLAUDE.md`・`CODEX.md`・`README.md`・`LICENSE`・`.editorconfig`・`.gitignore`（`.codex`・`__pycache__/`・`.serena/`）と、`.agents/`（ExecPlan と運用）・`.claude/`（Claude Code のフック・サブエージェント・規則）・`.githooks/`・`.github/workflows/`（`harness.yml`・`claude_hooks.yml`）・`docs/`（設計書）・`scripts/`（ハーネスのスクリプト）がある。Laravel の雛形はこれらを上書きしてはならない。

技術スタックの正本は `docs/requirements.md`「6. 技術スタック」。要点: PHP 8.3 以上と Laravel 13、画面は Blade で部分更新だけ Livewire 4、通信の要らない操作は Livewire 同梱の Alpine.js、Tailwind CSS と daisyUI は開発環境でビルドして生成物を配布し本番で Node.js を使わない、MySQL 8.0 で開発し MariaDB 10.6 でも動く、開発環境は Sail、品質保証は Pest・Pest Architecture Testing・Pest Browser Testing・Larastan・Pint・GitHub Actions で、未実行・意図しないスキップは失敗。

共有ホスティングの制約（`docs/architecture/hosting-and-operations-constraints.md`）: 常駐プロセス（Queue worker・WebSocket）、Redis、本番の Node.js を必須にしない。Queue は `sync`、Cache は `file`、Session は `file` か `database` を既定にする。

`AGENTS.md` の規約のうち、Architecture Testing で機械的に確かめるもの: Eloquent のイベント・オブザーバーを使わない、Enum は `app/Enums/` に置く、`app/` で `Illuminate\Support\Facades\Redis` を使わない（Redis を必須にしない）。用語の検査は `AGENTS.md`「用語定義」の「使わない言葉」を読む。

ExecPlan 004（この ExecPlan の依存先）が作るもの。着手の時点で `origin/main` 上の実物を読み、次と食い違えば `Autonomy and Stop Conditions` に従う。

- `scripts/verify.sh`: 検証の共通入口。スクリプトの中の一覧 `SUITES` に1行1スイートで `名前::存在を確かめるパス::件数を取り出す正規表現::失敗にする正規表現::コマンド` を持つ。件数の正規表現（ERE、最初の括弧が件数、出力の最後に一致した行）で件数を取り、取れないか0なら失敗。失敗にする正規表現が出力に一致したら失敗。`--suite <名前>`（複数可）で一部だけを実行し、その記録は `latest-partial.json` にだけ書く。全スイートの記録は `.agents/state/verify/<SHA>.json` と `latest.json`（`sha`・`dirty`・`ok`・`complete`・`suites`）。実行中に HEAD か作業ツリーが変わったら失敗。環境変数 `VERIFY_SUITES_FILE` で一覧を差し替えられる（`verify.sh` 自身のテスト用）。今のスイートはフック3本・`plans-tests`・`plans-lint`・`verify-self`・`merge-pr`・`execplan-run-unit-start` の8本
- `.github/workflows/harness.yml`: すべての PR で `verify.sh --suite …` を8本指定して回す。ファイルの頭の注記に「Laravel のスイートは ExecPlan 006 の `ci.yml` が指定する」とある
- `.agents/skills/execplan-run/SKILL.md`: 手順 2 の 3 で「ワークツリーの初期化（`.env` のポートなど）は `docs/setup/development.md` に手順があれば従う（ExecPlan 006 で書かれる）」、手順 3 の 5 で「統括役がそのコミットで `bash scripts/verify.sh` を全スイートで実行し、`latest.json` の `sha` が HEAD と一致し `dirty: false`・`ok: true`・`complete: true` のときだけ通過」
- `scripts/merge-pr.sh`: 自律マージの条件を確かめる。期待するチェック名を `EXPECTED_CHECKS`（今は `harness`）に持ち、`agent-authority.md`「自律マージの条件」3 と一致することをテストで確かめる。守りのパス（`.github/`・`scripts/verify.sh`・`scripts/merge-pr.sh`・`scripts/tests/`・`.agents/skills/` など）を変える PR は人のマージ
- フック `block-destructive`: `artisan config:cache`・`optimize` を Sail 経由でも止める。`docker compose down -v` と `docker volume rm` も止める

Claude Code のフックは、ほかに `main` への push、失うもののある `git reset --hard`、使用中のワークツリーの削除などを止める。止められたら、フックを外さずに別の安全な方法を取る。

ワークツリー: `execplan-run` は ExecPlan ごとに `.claude/worktrees/<名前>` にワークツリーを作る。Docker Compose のプロジェクト名は既定でディレクトリ名から決まるので、コンテナとボリュームはワークツリーごとに分かれるが、ホストへ公開するポート（`APP_PORT`・`FORWARD_DB_PORT`・`VITE_PORT` など）は重なる（未確認。U9 で確かめる）。

## Plan of Work

U1: 一時ディレクトリで、Composer の Docker イメージ（`laravelsail/php83-composer`）を使って Laravel 13 の雛形を作り（`composer create-project laravel/laravel <一時ディレクトリ> "^13.0"`。ホストへ PHP を入れない）、リポジトリのルートへ移す。`README.md`・`LICENSE`・`.editorconfig`・`.gitignore`・`.github/`・`.agents/`・`.claude/`・`scripts/` は雛形で上書きせず、`.gitignore` と `.editorconfig` には雛形の行のうち足りないものだけを足す（`/public/build` は除外しない。`.env`・`/vendor`・`/node_modules`・`/.phpunit.cache`・`/storage/*.key` などは除外する）。雛形の `README.md` は捨てる。`php artisan sail:install --with=mysql` 相当を Composer のコンテナで実行して `compose.yaml` を作り、MySQL のイメージを 8.0 系に固定し、PHP のランタイムを 8.3 にする。`docs/setup/development.md` の「現在の状態」を書き換え、「初回導入」の節に、新規クローンで `vendor/bin/sail` が無い状態から Composer のコンテナで `composer install` → `.env` の作成 → `sail up -d` → `sail artisan key:generate` → `sail artisan migrate` までの手順を書く（Laravel 公式の「既存のアプリに Sail を入れる」手順の `docker run --rm -u "$(id -u):$(id -g)" … laravelsail/php83-composer composer install --ignore-platform-reqs` の形。root 所有のファイルを作らないため `-u` を付ける。コマンドは実際に通したものだけを書く）。

U2: `pestphp/pest` と `pestphp/pest-plugin-laravel` を入れ、雛形の PHPUnit のテストを Pest の書き方にする。`phpunit.xml` でテスト用 DB（`testing`）を指定し、スキップ・未完了・リスキー・警告を失敗にする設定（PHPUnit の `failOnSkipped`・`failOnIncomplete`・`failOnRisky`・`failOnWarning` などの属性。Pest で効くかは U2 で確かめる。未確認）を入れる。既定で実行するテストスイートは Unit と Feature にし、フィクスチャのスイート（`tests/Fixtures/`）は既定の実行に含めない。Feature のテストとして次を書く: テストの実行中の接続先 DB 名が `testing` であること、本番と同じ `phpunit.xml` でフィクスチャのスキップするテスト（と未完了のテスト）だけを別プロセスの Pest で実行すると非ゼロで終わること、`.env.example` の検査（下）。

`scripts/laravel-run.sh <コマンド> [引数…]` は、リポジトリのルートで Laravel のコマンド（`php`・`vendor/bin/pest`・`npm` など）を実行する。ローカルでは、`bootstrap/cache/config.php` があれば（テストが開発用 DB に接続するおそれ）消し方を示して失敗し、Sail のコンテナが起動していなければ起動方法を示して失敗し、通れば `./vendor/bin/sail` 経由で実行する。`CI` が厳密に `true` で、かつ `GITHUB_ACTIONS` が厳密に `true` のときだけランナーの上で直接実行し、それ以外（`CI=1`・`CI=TRUE` などを含む）はローカルとして扱う。どちらで実行したかを最初の行に出す。テスト `scripts/tests/test-laravel-run.sh` は一時 Git リポジトリのフィクスチャに偽の `vendor/bin/sail` を置いて、起動していない・設定のキャッシュがある・ローカルで起動している・CI の4つの場合と、`CI=1`・`CI=TRUE`・`GITHUB_ACTIONS` が無い場合をローカルとして扱うことを確かめ、`verify.sh` に `laravel-run-self` として登録する（ハーネスのスクリプトなので Sail なしで動く）。

`verify.sh` に `laravel-pest` を登録する。コマンドは `bash scripts/laravel-run.sh vendor/bin/pest --colors=never`、件数は Pest の集計行（`Tests:` で始まる行）の `passed` の数、失敗にする出力は集計行に限って `skipped`・`incomplete`・`risky`・`todo`・`warning` などの語があること（テスト名や警告の文に誤って一致させない。`phpunit.xml` の設定と二重に止める）。「失敗すること」を確かめるフィクスチャのテスト（スキップ、U7 の Arch の違反）は、同じコマンドで通るフィクスチャが 0 で終わる対照を置き、出力に該当の規則名や `skipped` の件数があることも確かめる（別の理由の失敗で通らないため）。

`.env.example` を `Decision Log` の既定値にし、Redis をドライバに使う値を入れない。検査は「env ファイルのパスを受け取り、違反の一覧を返す」関数として書き（`tests/Support/` などに置く）、対象のキーごとの許可した値以外・キーが無いものをすべて違反にする。テストは本物の `.env.example` で違反0件、`tests/Fixtures/env/` の違反のファイル（キーごとの許可外の値・キーが無い・未知の値）でそれぞれ違反を返すことを確かめる。

U3: `larastan/larastan` の設定（`phpstan.neon`）と Pint の設定（`pint.json`。Laravel のプリセット）を置き、雛形のコードで通す。`verify.sh` に `laravel-pint`（`pint --test`）と `laravel-larastan`（`phpstan analyse`）を登録する。どちらも件数は検査したファイルの数にし、ツールが出さなければ出す方法（Pint の `-v` の出力、PHPStan の `--debug` の出力の行数など）を U3 で決めて `Decision Log` に書く（未確認）。Larastan のレベルを `Decision Log` に書く。`phpstan.neon` に `ignoreErrors` を置かない。コード中のインラインの無視（`@phpstan-ignore` など）を検査で落とすかを決め、`Decision Log` に書く。

U4: `verify.sh` の一覧の各スイートを、グループ `harness` か `laravel` のちょうど1つに属させる（属し方の書き方は U4 で決める。どのグループにも属さないスイートや未知のグループ名は使い方の誤り（終了コード 2）にする）。`--group <名前>`（複数可）でそのグループの全スイートを実行し、記録に `groups` を書く。記録の書き先は下の段落のとおり。引数なしの実行は全グループで `groups` に全部を書く。`--suite` との併用は使い方の誤りにする。`--list` は `--group` で絞れる。`scripts/tests/test-verify.sh` にフィクスチャの一覧で、グループの実行・記録・誤りの場合のテストを足す。ハーネスのスイート（フック・`plans-*`・`verify-self`・`merge-pr`・`execplan-run-unit-start`・`laravel-run-self`）を `harness` に、`laravel-*` のうち Sail を要るものを `laravel` に入れる。

`--suite` の挙動（一部の実行で、記録は `latest-partial.json` だけ・`complete: false`）は変えない（`claude_hooks.yml` は今の `--suite` 指定のまま動く）。

`.agents/skills/execplan-run/required-groups.sh <リビジョンの範囲>` は、その範囲で変わったパス（リネーム元を含む）を `git diff --name-status` で読み、単位の完了に要るグループを出す。ハーネスだけで足りるパスの許可リスト（`.agents/`・`.claude/`・`.githooks/`・`docs/`・ルートの `*.md` のうち `AGENTS.md` を除くもの・ハーネスのスクリプトとそのテスト。Laravel のテストやビルドが読むファイル（`AGENTS.md` は U7 の用語の検査が読む）は許可リストに入れない。`scripts/verify.sh`・`scripts/laravel-run.sh`・`.github/workflows/ci.yml`・Laravel のファイルは入れない。正確な一覧は U4 で決めてスクリプトに1か所で持つ）にすべてのパスが入るときだけ `harness` を出し、1つでも外れれば全グループ（`all`）を出す。範囲が読めないときは非ゼロで止める。`--worktree <開始コミット>` のモードでは、開始コミットから作業ツリーまでの変更（コミット済み・未コミット・追跡外のファイルを含む。無視されたファイルは除く）で同じ判定をする（実装役がコミット前に自分の検証に使う）。`.agents/skills/execplan-run/tests/test-required-groups.sh` は一時 Git リポジトリのフィクスチャで、ハーネスだけの変更・Laravel のファイルを1つ含む変更・`scripts/verify.sh` の変更・リネームで許可リストの外から中へ移した変更・許可リストに無い新しいトップレベルのパス・読めない範囲を確かめ、`harness` のグループに `execplan-run-required-groups` として登録する。

`complete` の意味は 004 のまま「全スイート」にする。グループの完全な実行は `complete: false` で、`groups` に実行したグループを書き、`latest-groups.json` にだけ書く（`latest.json` を上書きしない）。`test-verify.sh` に、`--group harness` の記録が全スイートの条件（`latest.json` の `complete: true`）を満たさないことを確かめる行を足す。

`.agents/skills/execplan-run/SKILL.md` の検証の箇所（手順 3 の 5、手順 3 の 10 の境目のマージの後の `verify.sh`、手順 6 の完了の検証と末尾の衝突を解いた後に通して push する箇所）を、「`required-groups.sh <単位の開始コミット>..HEAD`（完了では `origin/main...HEAD`）が `harness` を出したら `verify.sh --group harness` の完全な実行、`all` なら全スイートの実行。前者は `latest-groups.json`、後者は `latest.json` の記録で、`sha` が HEAD と一致し `dirty: false`・`ok: true`、前者は `groups` に `harness` を含み、後者は `complete: true` のときだけ通過」に直す。SKILL の手順 3 の 2 で、統括役は実装役に単位の開始コミット `S` を渡す。`.claude/agents/implementer.md` の検証のコマンドは `required-groups.sh --worktree S` の出力に従う形に直す（統括役の判定はこれまでどおり、コミットの後に自分で範囲のモードで行う。引数なしの `verify.sh` だと、Sail を起動しない ExecPlan で実装役が Laravel のスイートの失敗を見て作業が逸れるため）。`harness.yml` を `verify.sh --group harness` にし（`--suite` を列挙しない。後で足すハーネスのスイートも自動で回る）、頭の注記を直す。

U5: `.github/workflows/ci.yml` を作る。`pull_request`（`paths` で絞らない）と `workflow_dispatch` で動き、`permissions: contents: read`、アクションはコミット SHA で固定する。ジョブは少なくとも、Pint と Larastan（`verify.sh --suite laravel-pint --suite laravel-larastan`）、Pest の行列（`services` に `mysql:8.0` と `mariadb:10.6` を置き、`DB_CONNECTION`・`DB_HOST` などを行列で与えて `verify.sh --suite laravel-pest`）。PHP は `shivammathur/setup-php` で 8.3 を入れ、`composer install` はワークフローの手順でよい（テストではないため）。MariaDB の行で本当に MariaDB に接続していることを、Feature のテストで確かめる: 環境変数 `EXPECTED_DB_SERVER`（CI の行列が `mysql-8.0` か `mariadb-10.6` を与える。未設定なら `mysql-8.0` を期待する）と、接続先のサーバの版の文字列が一致する。行列の行が誤ったサービスに向いていれば落ちる。

CI の結果を求める受け入れ条件（U5・U6・U8 の「PR の head で」）は、実装のコミットを push し、その SHA で `ci` のジョブが成功したことを確かめてから `Progress` を記録する（実行の URL を `Artifacts and Notes` に残す）。

`scripts/merge-pr.sh` の `EXPECTED_CHECKS` に `ci` のジョブ名を足し、`.agents/knowledge/agent-authority.md`「自律マージの条件」3 の「期待するチェック `harness`」を、期待するチェックの一覧（`harness` と `ci` のジョブ名）を並べる形に直し、`merge-pr.sh` の一覧と同じにする。`scripts/tests/test-merge-pr.sh` に、`ci` のジョブが無い・失敗した head でマージしない場合を足す。ハーネスだけの PR でも `ci` は回るので、期待するチェックにしてよい。

`ci.yml` の書き方を約束する: 各ジョブの検証は、1行の `run: bash scripts/verify.sh --suite <名前> …`（`--suite` を同じ1行に並べる）に限り、複数行の `run`（`|` や `>`）の中に `verify.sh` や `--suite` を書かない。`continue-on-error` を書かず、検証のステップに `if:` を付けない。各ジョブに1行の `name:` を必ず置き、行列は1行の配列（例: `db: [mysql-8.0, mariadb-10.6]`）で書き、`include`・`exclude` を使わない。チェック名は `<name> (<行列の値>)` として組み立てて `EXPECTED_CHECKS` と比べる。1行の `run` は `#` 以降を捨ててから読む（行末コメントの `--suite` を数えない）。`scripts/tests/test-ci-coverage.sh` を作り（依存を足さない。PyYAML や yq を使わず、行単位でコメント行を除いて読む。約束から外れた `ci.yml` は失敗にする）、`harness` のグループに `ci-coverage` として登録する。`verify.sh --list --group laravel` の全スイートが `ci.yml` のどれかのジョブの `--suite` にちょうど1回ずつ現れること（行列のジョブは行ごとに同じスイートを回してよい）、`ci.yml` の全ジョブのチェック名（行列は行ごとの名前）が `merge-pr.sh` の `EXPECTED_CHECKS` にあることを確かめ、どちらかが欠けたら失敗する。U6〜U8 でスイートやジョブを足すたびに、このテストが `ci.yml` と期待するチェックの更新漏れを落とす。

U6: `livewire/livewire` を入れ、`resources/views/layouts/app.blade.php` に最小の共通レイアウトを置き（置き場は Decision Log の U6 の決定 (1)）、トップページをそのレイアウトで描く（本番品質の作り込みは ExecPlan 008）。Tailwind CSS を Vite の公式プラグイン `@tailwindcss/vite` で入れ、daisyUI を `resources/css/app.css` の `@plugin` で読み込み（ダークモードは端末の設定に追従するテーマの指定）、レイアウトで daisyUI の意味の色クラス（`bg-base-100` など）を使う。Sail の中で `npm ci` と `npm run build` を実行し、`public/build` をコミットする。

`scripts/compare-build.sh <コミット済みの生成物のディレクトリ> <再ビルドした生成物のディレクトリ>` は、2つのディレクトリのファイルの一覧と内容を比べ、片方だけにあるファイル・内容の違うファイルを表示して非ゼロで終わる。一致すれば比べたファイルの数を出して 0 で終わる。どちらかのディレクトリが無い・空なら失敗にする。`scripts/tests/test-compare-build.sh` はフィクスチャのディレクトリで、一致・内容の違い・消えたファイル・増えたファイル・空のディレクトリを確かめ、`harness` のグループに `compare-build-self` として登録する。`verify.sh` に `laravel-build`（`laravel` のグループ）を登録する: `npm ci` の後、一時ディレクトリへ再ビルドし（Vite の出力先を一時ディレクトリにする。マニフェストの中身が出力先で変わらないかを U6 で確かめる。変わるなら作業ツリーへビルドして、追跡外と無視されたファイルを含めて `git status` で比べる方法に替え、`Decision Log` に書く）、`compare-build.sh` で比べる。CI に生成物のジョブ（`actions/setup-node` の `node-version-file: .nvmrc`）を足し、そのジョブ名を `merge-pr.sh` の `EXPECTED_CHECKS` と `agent-authority.md`「自律マージの条件」3 の一覧に足す。

Tailwind CSS の走査の範囲を限る。`resources/css/app.css` は `@import "tailwindcss" source(none);` にし、`@source` は許可したパス（`resources/views` と Livewire のコンポーネントの置き場。正確な一覧は U6 で決めて検査に1か所で持つ）だけにする。`storage/`・`docs/`・`.agents/`・ルートの `*.md` は入れない。Tailwind は既定でリポジトリ内のファイルを広く走査するので（未確認。U6 で確かめる）、限らないと Markdown の編集やローカルで描画したビューのキャッシュで生成物が変わり、ハーネスだけの PR が生成物のジョブで落ちる。検査は Feature のテストにし、`source(none)` があり `@source` が許可した一覧の外を含まないこと（許可リスト）を確かめる。さらに、走査の範囲外に置いたフィクスチャ（`tests/Fixtures/tailwind/` の、ほかで使わないクラス名を含む Markdown と Blade）のクラスが、再ビルドした CSS に現れないことを確かめる。

`.nvmrc` に Node のメジャー版を書き、`compose.yaml` の Sail のビルド引数の Node の版と一致することを確かめる Feature のテストを書く。`.gitattributes` に `public/build/** linguist-generated=true` を書く。トップページの HTML に Livewire のスクリプトの読み込みがあり、その URL が `/build/` で始まらないことを Feature のテストで確かめる。

U7: `tests/Arch/`（Pest のテストスイート `Arch`）に Architecture Testing の規則を書く。Pest の `php`・`security`・`laravel` のプリセットと、`AGENTS.md` の規約（`app/` で `Illuminate\Support\Facades\Redis` を使わない、モデルで Eloquent のイベント（`booted` での登録・`$dispatchesEvents`・`#[ObservedBy]`）とオブザーバーを使わない、Enum は `App\Enums` の名前空間にだけ置く）。規則は対象の名前空間を引数に取る形にし、`App` に適用するテストと、`tests/Fixtures/Arch/` の違反のクラス（規則ごとに1つ）に適用して別プロセスの Pest が規則ごとに失敗することを確かめるテストを書く（実装の形は Pest の Arch の評価の仕方に合わせて U7 で決める。未確認）。

用語の検査は普通の Pest のテストにする。`AGENTS.md`「用語定義」の表から「使わない言葉」の列を読み、`app/`・`config/`・`database/`・`resources/`・`routes/`・`tests/`（`tests/Fixtures/` を除く）のファイルに無いことを確かめる。表から読めた語が0件なら失敗にする（表の形が変わって素通りしないため）。`tests/Fixtures/terms/` の、使わない言葉を1つずつ含むファイルで、それぞれ検出されることを確かめる。`verify.sh` に `laravel-arch`（`--testsuite Arch`）を登録して `ci.yml` のジョブで回し（`ci-coverage` が漏れを落とす）、用語の検査は `laravel-pest` に含める。

U8: `pestphp/pest-plugin-browser` と npm の `playwright` を開発依存として入れる。Chromium を Sail のコンテナに入れる方法（Sail の Dockerfile を公開して焼き込むなど。コンテナを作り直しても消えない方法）と、CI のランナーに入れる手順を決め、`Decision Log` に書く。ホストには入れない。`tests/Browser/` にトップページを開いて表示と JavaScript のエラーが無いことを確かめるブラウザテストを1つ書き、`verify.sh` に `laravel-browser`（`--testsuite Browser`）を登録し、`ci.yml` にジョブを足し、`merge-pr.sh` と `agent-authority.md` の期待するチェックにも足す。失敗時のスクリーンショットなどの出力先を `.gitignore` に入れる（`verify.sh` は実行中に作業ツリーが変わると失敗にするため）。

U9: `scripts/sail-worktree-init.sh` は、ワークツリーの `.env` が無ければ `.env.example` から作り、`APP_PORT`・`FORWARD_DB_PORT`・`VITE_PORT` など Sail が公開するポートを、ほかのワークツリーと重ならない値にする（決め方は U9 で決めて `Decision Log` に書く）。`.env` が既にあれば書き換えずに終わる（何度実行しても安全）。`scripts/tests/test-sail-worktree-init.sh` はフィクスチャで、2つのワークツリーに違うポートが入ること・既存の `.env` を変えないことを確かめ、`harness` のグループに登録する。`docs/setup/development.md` の未来形の注記（「この検査は ExecPlan 006 で導入します」など）を実在の CI のワークフロー名とスイート名に直し、初回導入・ワークツリーの初期化・起動・テスト（`verify.sh`）・ビルド（`public/build` の更新と衝突のときの再ビルド）・ブラウザテスト・Sail の停止を書く。`.agents/skills/execplan-run/SKILL.md` の手順 2 の 3 の「（ExecPlan 006 で書かれる。それまでは要らない）」を、実在の手順への参照に直す。`CLAUDE.md` の「よく使うコマンド」の「まだ Laravel は入っていない」の段落を実際の Sail のコマンドに置き換え、「ExecPlan 004 で入る予定のコマンド」の欄が残っていれば実在の欄へ移す（200行以内を保つ）。

## Concrete Steps

作業ディレクトリはこの ExecPlan のワークツリーのルート。U1 の後:

    ./vendor/bin/sail up -d
    # → laravel.test と mysql のコンテナが起動する
    curl -s -o /dev/null -w '%{http_code}\n' "http://localhost:${APP_PORT:-80}"
    # → 200

U2〜U8 の後（コマンドの細部は実装に合わせてこのセクションを更新する）:

    bash scripts/verify.sh --suite laravel-pest
    # → PASS  laravel-pest  <件数> 件
    bash scripts/verify.sh --group harness
    # → ハーネスのスイートだけを実行する（Sail が起動していなくても通る）
    bash scripts/verify.sh
    # → Laravel のスイートを含めて「全スイート通過」と終了コード 0

## Validation and Acceptance

- [U1] 作業中のワークツリーの Sail を `./vendor/bin/sail stop` で止めてから、`mktemp -d` の中へ `git clone --branch <この ExecPlan の作業ブランチ> <リポジトリ>` したもの（U1 のコミットを含む）で、`docs/setup/development.md` の「初回導入」のコマンドだけを順に実行すると、`curl -s -o /dev/null -w '%{http_code}' http://localhost:<APP_PORT>` が `200` を返す。そのクローンで `./vendor/bin/sail php -r 'echo PHP_VERSION;'` が `8.3.` で始まり、`./vendor/bin/sail artisan tinker --execute="echo DB::scalar('select version()');"` が `8.0.` で始まる
- [U1] `git diff <U1 の開始コミット> HEAD -- README.md LICENSE AGENTS.md CLAUDE.md CODEX.md .agents .claude .githooks .github scripts` が空で、`git diff --numstat <U1 の開始コミット> HEAD -- .gitignore .editorconfig` の削除行数が0
- [U2] `bash scripts/verify.sh --suite laravel-pest` が終了コード 0 で、件数が1以上。その中で、接続先 DB 名が `testing` であることのテスト、フィクスチャのスキップと未完了のテストを本番と同じ設定で実行すると非ゼロで終わることのテスト、`.env.example` の検査のテスト（本物で違反0件、`tests/Fixtures/env/` の許可外の値・キーが無い・未知の値のファイルでそれぞれ違反を返す）が実行され、通る
- [U2] `bash scripts/verify.sh --suite laravel-run-self` が終了コード 0。`scripts/tests/test-laravel-run.sh` が、Sail が起動していないとき起動方法を表示して非ゼロ、`bootstrap/cache/config.php` があるとき非ゼロ、ローカルで起動しているとき `vendor/bin/sail` 経由で実行しホストのコマンドを呼ばない、`CI=true` のときランナーで直接実行する、の4つを確かめる
- [U3] `bash scripts/verify.sh --suite laravel-pint --suite laravel-larastan` が終了コード 0 で、どちらの件数も1以上。`git ls-files | grep -i baseline` が何も返さない。`grep -n "ignoreErrors" phpstan.neon` が何も返さない（置くなら `Decision Log` に理由を書き、この条件を緩めるので再了承を受ける）
- [U4] `bash scripts/tests/test-verify.sh` が通り、フィクスチャの一覧で次を確かめる: `--group` で指定したグループのスイートだけが実行され、記録の `groups` にそのグループが入り、`complete: false` で `latest-groups.json` にだけ書く。`latest.json` と `<SHA>.json` は変わらない（実行前の内容のまま）。`latest-groups.json` も `.agents/state/verify/` にあり、既存の `latest.json` の確認と同じ形で `git status` に出ない（`.gitignore` の対象）。どのグループにも属さないスイート・2つのグループに属するスイート・未知のグループ名・`--group` と `--suite` の併用で終了コード 2
- [U4] `bash scripts/verify.sh --list --group harness` の出力に `laravel-` で始まり Sail を要るスイート（`laravel-pest`・`laravel-pint`・`laravel-larastan`）が無い。`bash scripts/verify.sh --group harness` が、`./vendor/bin/sail ps` で Laravel のコンテナが動いていない状態で終了コード 0
- [U4] `bash scripts/verify.sh --suite execplan-run-required-groups` が終了コード 0。`test-required-groups.sh` が、ハーネスだけの変更で `harness`、Laravel のファイルを1つ含む変更・`scripts/verify.sh` の変更・許可リストの外から中へのリネーム・許可リストに無い新しいトップレベルのパス・`AGENTS.md` だけの変更・`scripts/laravel-run.sh` だけの変更・`.github/workflows/ci.yml` だけの変更でそれぞれ `all`、読めない範囲で非ゼロを確かめる。`--worktree` のモードで、未コミットの Laravel のファイルの変更だけ・追跡外の Laravel のファイルだけの場合にそれぞれ `all`、ハーネスだけの未コミットの変更で `harness` を確かめる
- [U4] `.agents/skills/execplan-run/SKILL.md` の検証の手順に `required-groups.sh` と `groups` の照合がある（`grep -n "required-groups.sh" .agents/skills/execplan-run/SKILL.md` と `grep -n "latest-groups.json" .agents/skills/execplan-run/SKILL.md` がどちらも行を返す）。`grep -n "required-groups.sh" .claude/agents/implementer.md` が行を返す
- [U4] `grep -c -- "--suite" .github/workflows/harness.yml` が 0 で、`grep -n -- "--group harness" .github/workflows/harness.yml` が行を返す。`bash scripts/verify.sh --suite hooks-block-destructive --suite hooks-conversation-history-guard --suite hooks-entry` が終了コード 0（`claude_hooks` のジョブの指定のまま通る）
- [U5] PR1 の head で、`ci` ワークフローの Pint と Larastan のジョブ、Pest の MySQL 8.0 と MariaDB 10.6 の行のジョブがすべて成功し、各ジョブのログに `verify.sh` の `PASS` の行と1以上の件数がある。MariaDB の行のログで、ドライバ名とサーバの版が一致するテストが実行されている
- [U5] `grep -nE '^\s*-?\s*uses:' .github/workflows/ci.yml` のすべての行が `@<40桁の16進>` で終わり、`ci.yml` に `paths:` が無く、`permissions:` が `contents: read` だけ
- [U5] `bash scripts/verify.sh --suite merge-pr` が終了コード 0 で、`ci` の期待するジョブが head に無い場合と失敗した場合にマージしないテストを含む。期待するチェックの一覧が `agent-authority.md` と一致するテストが通る
- [U5] `bash scripts/verify.sh --suite ci-coverage` が終了コード 0。`test-ci-coverage.sh` がフィクスチャで、`laravel` のスイートが `ci.yml` に無い・2回現れる、`ci.yml` のジョブが `EXPECTED_CHECKS` に無い、複数行の `run` の中に `--suite` がある（書き方の約束から外れる）、・`continue-on-error` がある・検証のステップに `if:` がある・ジョブに `name:` が無い・行列が1行の配列でないか `include`・`exclude` を使う・行列から組み立てたチェック名が `EXPECTED_CHECKS` に1つ欠ける、のそれぞれで非ゼロを確かめ、コメント行と1行の `run` の行末コメントの `--suite` を数えないことも確かめる
- [U6] `bash scripts/verify.sh --suite laravel-build --suite compare-build-self` が終了コード 0 で、`laravel-build` の件数（比べたファイルの数）が1以上。`scripts/tests/test-compare-build.sh` が一致で 0、内容の違い・コミット済みにだけあるファイル・再ビルドにだけあるファイル・空か無いディレクトリでそれぞれ非ゼロと該当のファイル名の表示を確かめる
- [U6] `bash scripts/verify.sh --list --group harness` に `compare-build-self` があり、`--list --group laravel` に `laravel-build` がある
- [U6] Feature のテストで、トップページの HTML に Livewire のスクリプトの読み込みがあり、その URL が `/build/` で始まらないこと、`public/build/manifest.json` のどの入口も `livewire` や `alpinejs` のパッケージのファイルを含まないこと、`.nvmrc` と Sail の Node の版が一致することを確かめ、`laravel-pest` が通る。生成物の CSS にレイアウトで使った daisyUI の意味の色クラスがある
- [U6] Feature のテストが、`resources/css/app.css` に `source(none)` があり `@source` が許可した一覧の外を含まないこと、走査の範囲外のフィクスチャにだけあるクラスが再ビルドした CSS に無いことを確かめて通る。`bash scripts/verify.sh --suite ci-coverage` が終了コード 0（生成物のジョブが `EXPECTED_CHECKS` にある）
- [U6] PR2 の head で、`ci` の生成物のジョブが成功する（Sail の中でビルドしてコミットした生成物と、ランナーでの再ビルドが一致する）
- [U7] `bash scripts/verify.sh --suite laravel-arch --suite laravel-pest` が終了コード 0 で、`laravel-arch` の件数が1以上。違反のフィクスチャ（`app` 相当の名前空間での Redis のファサードの使用・モデルのイベントの登録・オブザーバー・`App\Enums` の外の Enum）に規則を適用するテストが、規則ごとに失敗を確かめて通る
- [U7] `bash scripts/verify.sh --suite ci-coverage` が終了コード 0（`laravel-arch` が `ci.yml` のジョブにある）
- [U7] 用語の検査のテストが、`AGENTS.md` の表から1件以上の語を読み、本物のディレクトリで違反0件、`tests/Fixtures/terms/` の各ファイルでその語を検出することを確かめて通る
- [U8] Sail を起動した状態で `bash scripts/verify.sh --suite laravel-browser` が終了コード 0 で、件数が1以上。`docs/setup/development.md` と `ci.yml` 以外の手順・スクリプトに、ホストで `playwright install` を実行するものが無い（`grep -rn "playwright install" docs scripts` がコンテナの中か CI の手順だけを返す）
- [U8] PR2 の head で、`ci` のブラウザテストのジョブが成功し、`merge-pr.sh` と `agent-authority.md` の期待するチェックにそのジョブ名がある（`verify.sh --suite merge-pr` が通る）
- [U9] `bash scripts/verify.sh --suite sail-worktree-init-self` が終了コード 0 で、`bash scripts/verify.sh --list --group harness` に `sail-worktree-init-self` がある。テストが、2つのフィクスチャのワークツリーで公開するポートがすべて違うこと、既存の `.env` を書き換えないことを確かめる
- [U9] 2つのワークツリーで `scripts/sail-worktree-init.sh` と `./vendor/bin/sail up -d` を実行し、両方で同時にコンテナが動いている状態で、それぞれの `bash scripts/verify.sh` が終了コード 0（結果を `Artifacts and Notes` に残す）
- [U9] 新しいディレクトリへの `git clone` で、`docs/setup/development.md` の手順だけをなぞって `bash scripts/verify.sh` が全スイート通過で終了コード 0（なぞったコマンドを `Artifacts and Notes` に残す）。`grep -n "まだ Laravel は入っていない\|Laravel はまだ導入していません\|ExecPlan 006 で導入します\|ExecPlan 006 で書かれる\|ExecPlan 006 で導入時に" CLAUDE.md docs/setup/development.md .agents/skills/execplan-run/SKILL.md` が何も返さず、`wc -l < CLAUDE.md` が200以下

## Idempotence and Recovery

`sail up`・`composer install`・`npm ci`・`npm run build`・テスト・`verify.sh`・`sail-worktree-init.sh` は何度実行しても安全。テストは `testing` DB だけを使う。開発用 DB を作り直したいときは `./vendor/bin/sail artisan migrate:fresh` を、設定のキャッシュが無いことを確かめてから開発用 DB に対してだけ使う。Docker のボリュームを消す操作（`docker compose down -v` など）はフックが止めるので使わない。

受け入れ条件の新規クローン（U1・U9）と2つ目のワークツリー（U9）は `mktemp -d` の中に作る。確かめたら、そのディレクトリで `./vendor/bin/sail down`（`-v` を付けない）でコンテナを止める。Docker のボリュームとクローンのディレクトリは AI が消さない（ボリュームの削除はフックが止め、データの削除は `agent-authority.md`「人が決めること」5）。残したボリューム名（`docker volume ls` で確かめる）とディレクトリを `Artifacts and Notes` に書き、人への依頼のまとめに「消してよいもの」として入れる。

U1 で雛形の配置を誤ったら、自分の未コミットの変更を確かめたうえで、配置前のコミットからやり直す。`git reset --hard` は失うものがあればフックが止めるので、新しいワークツリーを作り直す（古いワークツリーの削除は、別のセッションが使っていないことを確かめてから）。

中断後の再開: PR を分けるので、ブランチは `.agents/PLANS.md`「PR の分け方」の規則（末尾 `-pr<番号>`）で決まる。PR1 の最後の単位（U5）を終えたら同じ節の手順で区切り、PR1 のマージ（厳格なので人）を待つあいだは依存しない別の作業へ移る。PR1 が `main` に入ったら PR2 のブランチを `origin/main` から切る。再開は、この ExecPlan の open PR のブランチとワークツリーで、`git status --short` と `Progress` と最新のコミットを照合し、`./vendor/bin/sail ps` でそのワークツリーのコンテナの状態を確かめてから、未完了の最初の単位から続ける。

## Artifacts and Notes

（必須にすべき CI のチェック名、各スイートの件数、U9 の2つのワークツリーでの同時実行と新規クローンでなぞったコマンド、受け入れ条件の確認で残した Docker のボリュームとディレクトリをここに残す）

- U5（2026-12-18）: PR #18 の head 9cfc515 の CI。ci: https://github.com/yama/tulpa/actions/runs/50295798122 （pint-larastan・pest (mysql-8.0)・pest (mariadb-10.6) が成功。MariaDB の行のログ: `docker pull mariadb:10.6`、`EXPECTED_DB_SERVER: mariadb-10.6`、`PASS  laravel-pest  41 件`）。harness: https://github.com/yama/tulpa/actions/runs/50295797856
- PR1 の最後の head f532831（PR #18 のマージ前）の CI: ci https://github.com/yama/tulpa/actions/runs/50302576623 、harness https://github.com/yama/tulpa/actions/runs/50302576583 （4つとも成功）
- U9（2026-12-19）: 全スイートの件数（4f96965）: hooks-block-destructive 621・hooks-conversation-history-guard 81・hooks-entry 8・plans-tests 140・plans-lint 5・verify-self 120・merge-pr 126・execplan-run-unit-start 60・execplan-run-required-groups 63・laravel-run-self 27・ci-coverage 169・compare-build-self 20・sail-worktree-init-self 43・laravel-pest 91・laravel-arch 82・laravel-pint 94・laravel-larastan 94・laravel-build 2・laravel-browser 4
- U9 の新規クローンと同時実行（cc66dbc）: `git clone --branch <この ExecPlan の作業ブランチ>` したクローンと、そこから `git worktree add` したワークツリーで、`docs/setup/development.md`「初回導入」の手順 1〜5（`composer install`・`sail-worktree-init.sh`・`sail up -d --wait`・`key:generate` と `migrate`・`npm ci`）だけを実行した。ポート（APP・VITE・DB）は 20433・21433・22433 と 20564・21564・22564 で、どちらのトップページも 200。4つのコンテナが動いた状態で `bash scripts/verify.sh` を同時に実行し、どちらも終了コード 0（19 スイート、dirty: false）。その後の 4f96965 は手順のコマンドを変えていない
- U9 で残した Docker のボリューム（消してよい。消すのは人）: `tulpa-u9-clone_sail-mysql`・`tulpa-u9-worktree_sail-mysql`・`tulpa-u9b-clone_sail-mysql`・`tulpa-u9b-worktree_sail-mysql`。ディレクトリ: `/tmp/tulpa-u9-ZIOQUb`

## Interfaces and Dependencies

この一覧に無いものを足すときは止めて人に渡す（Laravel 13 の雛形が最初から依存しているものは除く。雛形の依存を外すときは `Decision Log` に書く）。版は導入時の最新の安定版にし、`composer.lock`・`package-lock.json` をコミットする。

Composer（本番）: `laravel/framework` ^13、`livewire/livewire` ^4。

Composer（開発）: `laravel/sail`、`pestphp/pest`、`pestphp/pest-plugin-laravel`、`pestphp/pest-plugin-browser`（Pest Browser Testing）、`larastan/larastan`、`laravel/pint`。Architecture Testing が Pest 本体に含まれなければ `pestphp/pest-plugin-arch`（未確認）。

npm（開発のみ）: `vite`、`laravel-vite-plugin`、`tailwindcss`、`@tailwindcss/vite`、`daisyui`、`playwright`。

Docker イメージ: `laravelsail/php83-composer`（初回導入）、Sail のランタイム（`vendor/laravel/sail/runtimes/` からローカルでビルド）、Sail の stub が指定する MySQL 8.0 のイメージ（`mysql/mysql-server:8.0` か `mysql:8.0`。未確認）、CI の `mysql:8.0`、`mariadb:10.6`（CI のサービスだけ）。

GitHub Actions: `actions/checkout`、`actions/setup-python`（既存）、`shivammathur/setup-php`、`actions/setup-node`、`actions/cache`（依存のキャッシュに使うなら）。いずれもコミット SHA で固定する。

作るスクリプトの外部仕様:

    bash scripts/laravel-run.sh <コマンド> [引数…]
      ローカル: 設定のキャッシュがあれば失敗、Sail が起動していなければ失敗、通れば ./vendor/bin/sail 経由で実行
      CI=true: ランナーの上で直接実行
      最初の行に実行した場所（sail / ci-runner）を出す。終了コードはコマンドのものか、前提の失敗で 1

    bash scripts/compare-build.sh <コミット済みのディレクトリ> <再ビルドのディレクトリ>
      一致: 「比べたファイル: <N> 件」を出して 0 / 違い・欠落・余分・空: 該当のファイルを出して 1 / 使い方の誤り: 2

    bash scripts/sail-worktree-init.sh
      .env が無ければ .env.example から作り、公開するポートをほかのワークツリーと重ならない値にする。あれば何もしない

    bash scripts/verify.sh [--group <名前>]... | [--suite <名前>]... | --list [--group <名前>]
      グループ: harness（Sail 不要）・laravel（Sail か CI のランナー）。記録に groups を書く。--suite の挙動は 004 のまま

    bash .agents/skills/execplan-run/required-groups.sh <リビジョンの範囲>
    bash .agents/skills/execplan-run/required-groups.sh --worktree <開始コミット>
      出力: harness（変わったパスがすべてハーネスの許可リストの中）か all。範囲が読めなければ非ゼロ

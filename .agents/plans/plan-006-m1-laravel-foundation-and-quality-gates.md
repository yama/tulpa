# Laravel 13 を Sail で導入し、品質ゲートを CI に組み込む

Status: todo
Autonomy Level: B（実行＋報告）
Scope: リポジトリのルートへの Laravel 13 アプリの配置（`app/`・`bootstrap/`・`config/`・`database/`・`public/`・`resources/`・`routes/`・`storage/`・`tests/`・`artisan`・`composer.*`・`package*.json`・`vite.config.*`・`phpunit.xml`・`pint.json`・`phpstan.neon`・`compose.yaml` など）・`.env.example`・`.gitignore`・`.editorconfig`・`.github/workflows/ci.yml`（新設）・`scripts/verify.sh` のスイート登録・`docs/setup/development.md`・`CLAUDE.md` のコマンド欄・`.claude/rules/`（Laravel 向けの規則を足す場合）
Excluded: 認証・ロール（ExecPlan 007）、業務モデル、画面の作り込み、`README.md`・`LICENSE`・`docs/` の既存設計書の内容（`docs/setup/development.md` を除く）、`.claude/hooks/`、GitHub の設定変更（必須チェックの指定）
レビュー強度: 厳格 — CI と品質ゲートという守りの仕組みを作り、依存パッケージを大量に導入するため
Milestone: M1
Depends On: 004
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、開発者は Docker だけを入れたマシンで `./vendor/bin/sail up -d` を実行し、Tulpa の Laravel アプリをブラウザで開ける。PHP・Composer・Node.js・MySQL はすべてコンテナの中で動き、ホストへ入れない。

PR を出すと GitHub Actions が次をすべて実行し、どれか1つでも失敗・未実行・意図しないスキップがあれば PR のチェックが失敗する。

- Pest（単体・機能テスト）を MySQL 8.0 と MariaDB 10.6 の両方で
- Pest Architecture Testing による設計制約の検証
- Pest Browser Testing（Playwright）による実ブラウザのテスト
- Larastan（静的解析）
- Laravel Pint（コードスタイル）
- Tailwind CSS の生成物（`public/build`）がソースから再ビルドした結果と一致すること

本番環境では Node.js を使わない。Livewire 4 と同梱の Alpine.js は Livewire がサーバから配信し、CSS はビルド済みの生成物をリポジトリに含める。後続の ExecPlan は、この土台の上で機能を足し、同じ品質ゲートを通す。

## Source Documents

- `AGENTS.md`「技術スタック」「設計原則」「コーディング規約」「フロントエンド」「用語定義」: 守る制約と、Architecture Testing で機械的に検査する対象
- `docs/requirements.md`「6. 技術スタック」「6.1.1 開発環境と品質保証」: 版と構成の正本（PHP 8.3+、Laravel 13、Livewire 4、Alpine.js は Livewire 同梱版、Tailwind CSS は開発環境でビルドして生成物を配布、MySQL 8.0 / MariaDB 10.6、Pest・Pest Browser Testing・Larastan・Pint・GitHub Actions）
- `docs/architecture/hosting-and-operations-constraints.md`「2.2 本番でビルドを不要にする」「2.2.1 Livewire の通信とサーバ負荷を抑える」「3.2 Laravel 機能の使い方」: Queue は `sync`、Cache は `file`、Session は `file` か `database`、Broadcast を使わない、Redis を必須にしない
- `docs/setup/development.md`: Sail で開発する方針と、生成物をコミットする運用
- `.claude/hooks/block-destructive.py` の `check_artisan`: ローカルでの `config:cache` / `optimize` を止める（キャッシュがあると `phpunit.xml` の環境変数が無視され、テストが開発用 DB に接続するため）
- ExecPlan 004: `scripts/verify.sh` の仕様（スイートは実行件数を取れること）
- `docs/architecture/open-questions.md`: `未解決` の運用目標（バックアップ・ログ保持）はこのタスクに影響しない

## Scope Boundary

やること:

- Laravel 13 の雛形を既存のリポジトリへ配置し、Sail（PHP 8.3、MySQL 8.0）で起動できるようにする
- Livewire 4 を入れ、Livewire が JavaScript（Alpine.js 同梱）をサーバから配信する既定の方式にする
- Tailwind CSS を Vite でビルドし、`public/build` をコミットする
- Pest・Pest Architecture Testing・Pest Browser Testing・Larastan・Pint を入れて設定する
- `.env.example` を共有ホスティングで動く既定値にし、その既定値をテストで固定する
- CI（`.github/workflows/ci.yml`）と `scripts/verify.sh` への Laravel スイートの登録
- `docs/setup/development.md` と `CLAUDE.md` のコマンドを実際の手順にする

やらないこと:

- ログイン・ロール・業務画面（ExecPlan 007 以降）。この ExecPlan のブラウザテストは、トップページが表示されることだけを確かめる
- Laravel のスターターキット（登録・パスワード再設定・設定画面などを含む）の導入。認証は ExecPlan 007 で必要な分だけ作る
- 本番デプロイ・配布 ZIP の作成
- PHP 8.3 以外の版での CI。足すなら理由を `Decision Log` に書く

## Open Questions Check

`docs/architecture/open-questions.md` の `未解決`（運用目標）は運用設計の論点で、このタスクを止めない。`運用確定`・`将来送り` は業務機能の論点で、該当しない。

## Terminology Check

アプリのコードに業務用語はまだ入らない。用語の検査（使わない言葉がコードに入っていないか）を、この ExecPlan でテストとして用意する。対象は `AGENTS.md`「用語定義」の「使わない言葉」とその英語の言い換え（`kintai`・`attendance`・`punch`・`timecard`・`clock_in` / `clock_out` など）。

## Design Priority

`AGENTS.md -> docs/requirements.md -> docs/architecture/hosting-and-operations-constraints.md -> この ExecPlan`。Laravel の雛形の既定値が共有ホスティングの制約と食い違うときは、制約の側を採る。

## Autonomy and Stop Conditions

AI が仮決めしてよいこと: 雛形の配置手順、Composer・npm パッケージの選定（下の `Interfaces and Dependencies` の範囲）、Larastan のレベル（下の Decision Log の方針内）、Architecture Testing の規則の書き方、CI のジョブ分割、Playwright のブラウザの入れ方、Session ドライバ（`file` か `database`）。

止めて人に渡す条件:

- `Interfaces and Dependencies` に無い依存パッケージ（開発用を含む）を足したくなったとき
- 共有ホスティングの制約（本番で Node.js 不要、常駐プロセス不要）を守れない構成しか取れないと分かったとき
- MariaDB 10.6 で通らない Laravel 標準の機能があり、回避に設計の変更が要るとき
- PR1 の最後の単位（U4）を終えたとき（PR1 のマージを待つ）
- 必須チェックの設定（ブランチ保護）が要るとき。CI が通ったら、必須にすべきチェック名を `Outcomes & Retrospective` に書いて人に渡す
- 既存のフックが Sail・Pest の正当な操作を止め、フックの変更が要るとき（フックの変更は別の作業として人に相談する）
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる。各ツールは、入れた単位で `verify.sh` にスイートとして登録する（U2: Pest、U3: Pint と Larastan、U5: 生成物の差分、U6: Arch、U7: Browser）。`ci.yml` の各ジョブは `bash scripts/verify.sh --suite <名前>` を呼び、テストのコマンドをワークフローに直接書かない。最終的な合否は PR 上の CI で決まる。

レビューの観点:

- 未実行・スキップ・0件のテストが成功扱いにならないか（わざとスキップを入れて CI が落ちることを確かめたか）
- テスト用 DB が開発用 DB と分かれているか（`phpunit.xml` の設定と、`config:cache` を前提にしないこと）
- `.env.example` の既定値が共有ホスティングで動く値か。Redis・常駐ワーカーを暗黙に前提にしていないか
- 本番で Node.js が要らない構成か（`public/build` がコミットされ、Livewire のスクリプトがサーバから配信されるか）
- 既存のリポジトリのファイル（`README.md`・`.gitignore`・`.editorconfig` など）を雛形で上書きして壊していないか
- GitHub Actions のアクションがコミット SHA で固定され、権限が最小か
- CI のジョブが `verify.sh --suite` 経由で、ローカルと同じ入口を使っているか

## PR Split

- PR1: U1-U4（Laravel・Sail・Pest・Larastan・Pint・MariaDB 互換の CI）
- PR2: U5-U8（Livewire・Tailwind・daisyUI と生成物の差分検査・Architecture Testing・Browser Testing・スキップ検出・文書）

## Progress

- [ ] U1: Laravel 13 の雛形をリポジトリのルートへ配置し、Sail（PHP 8.3・MySQL 8.0）で起動してトップページが表示されることを確かめる。既存ファイルとの衝突を解消する
- [ ] U2: Pest を入れて雛形のテストを Pest に揃え、テスト用 DB を開発用 DB から分ける
- [ ] U3: Larastan と Pint を入れて設定し、雛形のコードで通す
- [ ] U4: CI（`ci.yml`）を作り、Pint・Larastan・Pest を MySQL 8.0 と MariaDB 10.6 の両方で回す。`.env.example` の既定値と、その検査テストを入れる
- [ ] U5: Livewire 4 と Tailwind CSS・daisyUI を入れ、共通レイアウトの最小形を用意し、`public/build` をコミットして CI で再ビルドとの差分を検査する
- [ ] U6: Pest Architecture Testing で設計制約を検査し、用語の検査テストを入れる
- [ ] U7: Pest Browser Testing（Playwright）を Sail と CI で動かし、トップページのブラウザテストを通す。スキップ・0件実行が CI の失敗になることを確かめる
- [ ] U8: 並行するワークツリーで Sail を同時に動かせる初期化手順を決め、`docs/setup/development.md`・`CLAUDE.md` のコマンドを実際の手順にする

## Surprises & Discoveries

（まだ無し）

## Decision Log

- Decision: E2E テストは Pest Browser Testing（内部で Playwright を使う）で書く。
  Rationale: メンテナの決定（2026-12-16）。テストを PHP で書け、Factory・Seeder・DB のリセットをそのまま使え、Pest の1回の実行に収まるため CI の判定も1本で済む。
  Date/Author: 2026-12-16 / メンテナ決定
- Decision: Tailwind CSS などの生成物 `public/build` をリポジトリにコミットし、CI でソースから再ビルドした結果との差分が無いことを検査する。
  Rationale: メンテナの決定（2026-12-16）。ZIP 配布でも Git デプロイでも本番に Node.js が要らない。
  Date/Author: 2026-12-16 / メンテナ決定
- Decision: Livewire と Alpine.js は Livewire がサーバから配信する既定の方式で使い、Vite でバンドルしない。Vite でビルドするのは CSS（と、必要になった場合の小さな独自 JS）だけにする。
  Rationale: Livewire の公式手順では、既定でスクリプトタグが自動で差し込まれ、Alpine.js も同梱される（Context7 で `livewire.laravel.com/docs/4.x/installation` を確認）。独自バンドルにすると `composer update` のたびに再ビルドが要り、生成物の差分が増える。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: テストは SQLite ではなく MySQL（CI では MySQL 8.0 と MariaDB 10.6）で実行する。Sail はテスト用に別の DB（`testing`）を作るので、それを使う。
  Rationale: 本番で使う DB の挙動（JSON 列、照合順序、制約）の違いを CI で捕まえるため。MariaDB 10.6 との互換は要件。Laravel 13 は MariaDB 10.3 以上に公式対応している（Context7 で確認）。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: Larastan は、雛形のコードがベースライン（既存の違反を許す一覧）なしで通る最も高いレベルにする。ベースラインは作らない。
  Rationale: 新規のコードなので、既存違反の棚上げが要らない。後から上げるのは難しい。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: `.env.example` の既定値は、`QUEUE_CONNECTION=sync`、`CACHE_STORE=file`、`SESSION_DRIVER` は `file` か `database`、`BROADCAST_CONNECTION=log`、Redis の設定なしとし、テストで固定する。
  Rationale: Laravel の雛形の既定は Queue・Cache・Session が `database` で、Queue を `database` にすると常駐ワーカーか Cron が無い共有ホスティングではジョブが実行されない。ホスティング制約の文書の初期前提に合わせる。高機能なサーバでは `.env` の変更だけで切り替えられる。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）

## Outcomes & Retrospective

（完了時に書く。必須チェックにすべき CI のチェック名もここに書く）

## Context and Orientation

Tulpa はフリーランスエンジニアとエージェント会社の業務（案件・契約・稼働記録）をつなぐ OSS で、一般的な国内レンタルサーバ（共有ホスティング）で動くことを重視している。まだアプリのコードは無く、リポジトリには設計文書（`docs/`）、AI エージェントの運用（`.agents/`、`AGENTS.md`、`CLAUDE.md`）、Claude Code のフック（`.claude/`）、CI（`.github/workflows/`）がある。

技術スタックの正本は `docs/requirements.md`「6. 技術スタック」で、要点は次のとおり。

- PHP 8.3 以上、Laravel 13（Laravel 13 の最低要件が PHP 8.3）
- 画面は Blade。部分更新が要る箇所だけ Livewire 4。通信の要らない UI 操作は Alpine.js（Livewire 同梱版）
- Tailwind CSS（daisyUI を含む）は開発環境でビルドし、生成物を配布する。本番で Node.js を使わない
- MySQL 8.0 で開発し、MariaDB 10.6 でも動く。JSON 列の中身を SQL で検索・集計しない（MariaDB では JSON がテキスト扱い）
- 開発環境は Laravel Sail。品質保証は Pest、Pest Architecture Testing、Pest Browser Testing（Playwright）、Larastan、Pint、GitHub Actions。テストの未実行・意図しないスキップは失敗扱い

共有ホスティングの制約（`docs/architecture/hosting-and-operations-constraints.md`）: 常駐プロセス（Queue worker、WebSocket）、Redis、Node.js を本番で必須にしない。Queue は `sync`、Cache は `file`、Session は `file` か `database` を既定にする。

`AGENTS.md` の規約のうち、Architecture Testing で機械的に検査できるもの:

- Eloquent のイベント・オブザーバーを使わない（暗黙の挙動を避ける）
- Enum は `app/Enums/` に置き、マジックナンバーを使わない
- 用語: 「勤怠」「出勤」「退勤」「打刻」を使わず、`work_record`・`work_start`・`work_end`・`working_hours`・`work_confirmation`・`work_report` を使う
- 本番で Redis を必須にしない（`Illuminate\Support\Facades\Redis` を `app/` で使わない）

Claude Code のフック `block-destructive` は、ローカルでの `php artisan config:cache` と `php artisan optimize` を止める。設定のキャッシュがあると `phpunit.xml` の環境変数が無視され、テストが開発用 DB に接続して消してしまうため。手順はキャッシュを作らない前提で組む。

検証の共通入口は ExecPlan 004 の `scripts/verify.sh`。スイートは「実行コマンド」と「実行件数の取り出し方」の組で登録し、件数が0なら失敗になる。CI も同じ入口を呼ぶ。

## Plan of Work

U1: 一時ディレクトリで Laravel 13 の雛形を作り（Composer の公式 Docker イメージなどを使い、ホストへ PHP を入れない）、リポジトリのルートへ移す。`README.md`・`LICENSE`・`.editorconfig`・`.gitignore`・`.github/` は雛形で上書きせず、必要な行だけ足す（Laravel の `.gitignore` の `/public/build` は除外しない）。`php artisan sail:install` で MySQL を選び、`compose.yaml` の MySQL のイメージを 8.0 系に固定し、PHP のランタイムを 8.3 にする。

U2: Pest と `pestphp/pest-plugin-laravel` を入れ、雛形の PHPUnit のテストを Pest に移す。`phpunit.xml` でテスト用 DB（`testing`）を指定する。`verify.sh` に Pest のスイートを登録し、Laravel のスイートに共通の前提検査を入れる: ローカルでは Sail が起動していなければ、黙って飛ばさず起動方法を表示して失敗する。`bootstrap/cache/config.php` があれば（テストが開発用 DB に接続するおそれがあるため）失敗する。CI ではコンテナを使わずランナーで直接実行する（`CI` 環境変数で分ける）。

U3: Larastan と Pint の設定ファイルを置き、雛形のコードで通し、`verify.sh` にスイートとして登録する。Larastan のレベルは Decision Log の方針で決めて記録する。

U4: `ci.yml` を作る。各ジョブは `verify.sh --suite <名前>` を呼ぶ。ジョブは少なくとも、Pint（`--test`）、Larastan、Pest（`services` に MySQL 8.0 と MariaDB 10.6 を置いた行列）。PHP は `shivammathur/setup-php` などで 8.3 を入れ、アクションはコミット SHA で固定し、`permissions: contents: read` にする。`.env.example` を Decision Log の既定値にし、その値を読むテストを書く。

U5: Livewire 4 を入れ、`resources/views/components/layouts/app.blade.php` に最小の共通レイアウトを置く（本番品質の作り込みは ExecPlan 008）。Tailwind CSS を Vite の公式プラグインで入れ、daisyUI を `resources/css/app.css` の `@plugin` で読み込み（テーマは `light --default, dark --prefersdark`）、Sail の中で `npm run build` し、`public/build` をコミットする。「`npm ci` → `npm run build` → `git diff --exit-code public/build`」を `verify.sh` のスイートとして登録し、CI のジョブから呼ぶ。Livewire のスクリプトがサーバから配信され、Vite の生成物に Livewire が含まれないことを確かめる。

U6: `tests/ArchTest.php` に Architecture Testing の規則を書く。Pest の `php`・`security`・`laravel` のプリセットを使い、`AGENTS.md` の規約から上の一覧を足す。用語の検査は、`app/`・`database/`・`resources/`・`routes/`・`tests/` のファイルを読み、使わない言葉が無いことを確かめる普通のテストにする（検査対象の語の一覧はテストの中に1か所で持ち、そのファイル自身は検査から除く）。Arch と用語の検査を `verify.sh` のスイートとして登録する。

U7: Pest Browser Testing を入れ、Playwright を npm の開発依存として入れる。Sail のコンテナと CI のランナーでブラウザ（Chromium）を入れる手順を決める。トップページを開いて表示を確かめるブラウザテストを1つ書き、`verify.sh` に Browser のスイートとして登録する。Pest の実行で、スキップ・未完了・リスキー・0件実行を失敗にする設定（PHPUnit の `failOnSkipped` などの属性かコマンドの引数）を入れる。さらに JUnit 形式の結果を出力し、テストスイート（Unit・Feature・Arch・Browser）ごとに1件以上実行されたことを確かめる小さな検査を CI に足す。わざとスキップするテストを一時的に入れて CI が落ちることを確かめ、その一時的な変更は消す。

U8: 並行するワークツリー（ExecPlan 004 の「並行」）で Sail を同時に動かせるようにする。ワークツリーごとの `.env` に `APP_PORT`・`FORWARD_DB_PORT`・`VITE_PORT` などを重ならないように割り当てる決め方と、新しいワークツリーの初期化手順（`.env` の作成、`composer install`・`npm ci` を Sail の中で行う）を決める。`docs/setup/development.md` に、それと起動・テスト・ビルド・ブラウザテストの手順と、`.agents/scripts/*.php` を Sail の中で実行する方法を書く。`CLAUDE.md` の「よく使うコマンド」に Sail のコマンドを足す（200行以内を保つ）。

## Concrete Steps

作業ディレクトリはこの ExecPlan のワークツリーのルート。U1 の後:

    ./vendor/bin/sail up -d
    # → laravel.test と mysql のコンテナが起動する
    curl -s -o /dev/null -w '%{http_code}\n' http://localhost
    # → 200

U2〜U7 の後（コマンドの細部は実装に合わせて、このセクションを更新する）:

    ./vendor/bin/sail pest
    # → すべて通過、スキップ 0
    ./vendor/bin/sail bin pint --test
    ./vendor/bin/sail bin phpstan analyse
    ./vendor/bin/sail npm run build && git diff --exit-code public/build
    bash scripts/verify.sh
    # → Laravel のスイートを含めて全スイート通過

## Validation and Acceptance

- [U1] `./vendor/bin/sail up -d` の後、`http://localhost` が HTTP 200 を返す。`./vendor/bin/sail php -v` が 8.3 系、`./vendor/bin/sail mysql -e 'select version()'` が 8.0 系を表示する
- [U1] `git diff main -- README.md LICENSE` が空で、`.gitignore`・`.editorconfig` の既存の行が残っている
- [U2] `./vendor/bin/sail pest` が通り、テストの実行中に開発用 DB のテーブルが変わらない（テスト前後で開発用 DB のテーブル一覧と件数が同じ）
- [U3] `./vendor/bin/sail bin phpstan analyse` と `./vendor/bin/sail bin pint --test` が終了コード 0 を返す。ベースラインのファイルが無い
- [U4] PR で `ci.yml` の Pint・Larastan・Pest（MySQL 8.0）・Pest（MariaDB 10.6）のジョブが成功する
- [U4] `.env.example` の `QUEUE_CONNECTION` を `database` に変えるとテストが失敗する
- [U5] Sail 内で `npm run build` を実行した後の `git diff --exit-code public/build` が終了コード 0。CSS を1行変えてビルドせずに push すると、CI の生成物差分のジョブが失敗する（一時ブランチで確かめる）
- [U5] トップページの HTML に Livewire のスクリプトの読み込みがあり、そのスクリプトは `public/build` ではなく Livewire の配信経路から読まれる
- [U6] `app/` に `Illuminate\Support\Facades\Redis` を使うクラス、Eloquent のオブザーバー、`app/Enums/` の外の Enum を一時的に置くと、それぞれ Architecture Testing が失敗する（確かめた後に消す）
- [U6] `app/` に `kintai` を含む識別子を一時的に置くと、用語の検査テストが失敗する（確かめた後に消す）
- [U7] Sail 内と CI で Pest Browser Testing のテストが実行され（JUnit の結果で Browser スイートの件数が1以上）、通る
- [U7] `->skip()` を付けたテストを一時的に足すと、ローカルの Pest と CI がともに失敗する。Browser スイートのテストを全部消すと、CI のスイート件数の検査が失敗する（確かめた後に戻す）
- [U2] Sail を止めた状態で `bash scripts/verify.sh` が起動方法を表示して非ゼロで終わる。`bootstrap/cache/config.php` を一時的に置くと非ゼロで終わる（確かめた後に消す）
- [U8] 2つのワークツリーで Sail を同時に起動し、両方で `bash scripts/verify.sh` が Laravel のスイートを含めて終了コード 0 を返す
- [U8] `docs/setup/development.md` の手順だけで、別のディレクトリにクローンしたリポジトリを起動し、テストまで通せる（新しいワークツリーで手順をなぞって確かめる）

## Idempotence and Recovery

`sail up`・`composer install`・`npm ci`・`npm run build`・テストは何度実行しても安全。テストは `testing` DB だけを使う。開発用 DB を作り直したいときは `./vendor/bin/sail artisan migrate:fresh --seed` を開発用 DB に対してだけ使う（テスト用の設定が読まれていないことを確かめてから）。

U1 で雛形を配置して壊れたら、自分の未コミットの変更を確かめたうえで、配置前のコミットからやり直す（`git reset --hard` はフックと権限規定で原則禁止なので使わない。新しいワークツリーを作り直す）。

中断後の再開: PR を分けるため、ブランチは `plan/006-laravel-foundation-pr1` と `plan/006-laravel-foundation-pr2`（`.agents/PLANS.md`「PR の分け方」）。PR1 の最後（U4）で `paused`・`Next Actor: human — PR1 のレビューとマージ` にして止め、マージ後に PR2 のブランチを `origin/main` から切る。そのワークツリーで、`Progress` の未完了の最初の単位から再開する。Sail のコンテナが残っていれば `./vendor/bin/sail ps` で確かめてから使う。

## Artifacts and Notes

（必須にすべき CI のチェック名、各ジョブのテスト件数をここに残す）

## Interfaces and Dependencies

Composer（本番）: `laravel/framework` ^13、`livewire/livewire` ^4。

Composer（開発）: `laravel/sail`、`pestphp/pest`、`pestphp/pest-plugin-laravel`、`pestphp/pest-plugin-browser`（Pest Browser Testing。Architecture Testing は Pest 本体に含まれるかを確かめ、含まれなければ `pestphp/pest-plugin-arch`）、`larastan/larastan`、`laravel/pint`。

npm（開発のみ）: `vite`、`laravel-vite-plugin`、`tailwindcss`、`@tailwindcss/vite`、`daisyui`、`playwright`。

GitHub Actions: `actions/checkout`、`shivammathur/setup-php`、`actions/setup-node`（いずれもコミット SHA で固定）。サービスコンテナ `mysql:8.0` と `mariadb:10.6`。

ここに無いものを足すときは止めて人に渡す（Laravel の雛形が最初から依存しているものは除く）。版は導入時の最新の安定版にし、`composer.lock`・`package-lock.json` をコミットする。

# 開発環境セットアップ

この文書は、Tulpa のコードや設計をローカルで確認したい開発者向けのセットアップ手順です。

Tulpa はまだ開発中です。ここに書く内容は、完成版アプリの導入手順ではなく、実装作業やローカル確認のための手順として扱います。

---

## 現在の状態

Laravel 13 のアプリをリポジトリのルートに置き、Laravel Sail（PHP 8.3・MySQL 8.0）で動かします。画面は M1 の範囲まであります。オーナーとエージェントは、クライアント・案件・契約（条件の変更・途中終了・開始前の修正を含む）の登録と閲覧、エンジニアと見込みエンジニアの一覧と詳細を使えます。エンジニアは自分の契約を見られます。稼働記録と月次報告（M2）はまだありません。テスト・静的解析・生成物の検査は、ローカルと CI が同じ入口 `scripts/verify.sh` で回します。

---

## 前提

- Docker（Laravel Sail を動かすため）
- Git
- python3（開発ハーネスのフックとスクリプトが使う）

PHP・Composer・Node.js・MySQL・テスト用のブラウザはコンテナの中で動かし、ホストへ入れて回しません。開発用の DB は MySQL 8.0 です。MariaDB 10.6 との互換は CI の `ci` ワークフローのジョブ `pest (mariadb-10.6)` が確かめます。

技術スタックの正本は [../requirements.md](../requirements.md) の「6. 技術スタック」です。

---

## 初回導入

新規クローンでは `vendor/bin/sail` がまだ無いので、最初の `composer install` だけを Composer の Docker イメージ（`laravelsail/php83-composer`）で実行します。`-u` で自分のユーザーとして実行し、root 所有のファイルを作らないようにします。コマンドはリポジトリのルートで実行します。

Docker のコンテナと DB のボリュームの名前は、クローンしたディレクトリの名前から決まります。2つ目のクローンを作るときは、ディレクトリの名前を変えてください（`git clone <URL> tulpa-2` など）。同じ名前だと、場所が違っても同じ DB を共有します（相手のコンテナがあれば手順 2 が止めます）。

```bash
git clone https://github.com/yama/tulpa.git
cd tulpa

# 1. PHP の依存を入れる（ホストに PHP・Composer は要らない）
docker run --rm \
    -u "$(id -u):$(id -g)" \
    -v "$(pwd):/var/www/html" \
    -w /var/www/html \
    laravelsail/php83-composer:latest \
    composer install --ignore-platform-reqs

# 2. .env を作る（空いているポートを選び、開く URL を APP_URL として、送ったメールを見る画面の URL と一緒に表示する。.env はコミットしない）
bash scripts/sail-worktree-init.sh

# 3. コンテナを起動する（初回は Sail のイメージのビルドに数分かかる。--wait で MySQL の起動を待つ）
./vendor/bin/sail up -d --wait

# 4. アプリケーションキーを作り、DB を作る
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
./vendor/bin/sail artisan db:seed   # 開発用の4ユーザーと、エンジニアのデータを作る（下の「開発用のユーザー」）

# 5. Node.js の依存を入れる（ビルドとブラウザテストに使う）
./vendor/bin/sail npm ci
```

初回は MySQL が初期化の後に再起動するので、手順 4 の `migrate` が接続エラーで失敗することがあります。数秒待ってからやり直してください。

手順 2 が表示した `APP_URL` をブラウザで開くと、ログイン画面（`/login`）が表示されます。下の開発用のユーザーでログインすると、ロールの入口に着きます。

### 開発用のユーザー

`./vendor/bin/sail artisan db:seed` が、4ロールのユーザーを1人ずつ作ります（`database/seeders/DevelopmentUserSeeder.php`）。何度実行しても4人のままで、パスワードとロールは下の値に戻ります。

| ロール | メールアドレス | パスワード |
|---|---|---|
| オーナー | `owner@tulpa.test` | `password` |
| エージェント | `agent@tulpa.test` | `password` |
| エンジニア | `engineer@tulpa.test` | `password` |
| クライアント担当者 | `client@tulpa.test` | `password` |

- オーナーとエージェントはエージェント用の入口（`/agent`）、エンジニアは `/engineer`、クライアント担当者は `/client` に着きます。ほかのロールの入口は 403 です
- `APP_ENV` が `local`・`testing` 以外だと、何も作らずに例外で止まります。本番の最初のオーナーは `tulpa:create-owner` で作ります（[installation.md](installation.md)）
- この表は `tests/Feature/DevelopmentUserSeederTest.php` が Seeder の値と突き合わせます。変えるときは両方を変えます
- あわせて、エンジニア（`engineer@tulpa.test`）のプロフィール・スキルシート・元の見込みエンジニアと、まだ正式登録していない見込みエンジニア2人を作ります（`database/seeders/DevelopmentEngineerSeeder.php`）。このうち佐藤 花子（`lead-sato@tulpa.test`）には、架空の職務経歴書のファイルと、リンクから届いたことにした面談の補足が付きます。見込みエンジニアはログインできません
- あわせて、クライアント1社と、その担当者（`client@tulpa.test` に結ぶ）・案件1件、エンジニアのその案件の契約（エージェント - エンジニア間は条件を一度変えた2件、エージェント - クライアント間は1件。期間は最初に実行した月の3か月前の1日から1年）を作ります（`database/seeders/DevelopmentClientSeeder.php`）。画面でこのエンジニアのこの案件の契約を作り変えた後（途中終了・開始前の修正・契約の追加など）に実行すると、契約には触らず、その旨を1行出力します

確認のコマンド:

```bash
./vendor/bin/sail php -r 'echo PHP_VERSION;'                                   # 8.3.x
./vendor/bin/sail artisan tinker --execute="echo DB::scalar('select version()');"  # 8.0.x
bash scripts/verify.sh                                                         # 全スイート通過
```

---

## ワークツリーの初期化

`git worktree add` で作ったワークツリーには `vendor/`・`node_modules/`・`.env` がありません。ワークツリーのルートで「初回導入」の手順 1〜5 をそのまま実行します。コンテナと DB はワークツリーごとに分かれ、ほかのワークツリーと同時に起動できます。

`scripts/sail-worktree-init.sh` は、`compose.yaml` が公開するポートを 20000 番以降から選びます。ほかのワークツリーの `.env`・Docker のコンテナ（停止中を含む）・使用中のポートと重なる値は避けます。`.env` が既にあれば何も変えません。

ポートを変えるときは、`.env` のポートの行を書き換え（`APP_PORT` は `APP_URL` の番号も合わせる）、「起動と停止」のとおりコンテナを作り直します。

---

## 起動と停止

```bash
./vendor/bin/sail up -d --wait   # 起動
./vendor/bin/sail ps             # 状態と公開しているポート
./vendor/bin/sail stop           # 停止（コンテナを残す）
./vendor/bin/sail down           # 停止してコンテナを消す（DB のデータは残る）
```

- DB のボリュームを消す `down -v` は使いません（開発用 DB のデータが消えます。フックも止めます）
- `compose.yaml` か `.env` のポートを変えた後は、`sail up -d --wait` でコンテナを作り直します。起動中のコンテナや `sail restart` には反映されません
- Node.js の版（`compose.yaml` の `NODE_VERSION`）を変えた後は、`./vendor/bin/sail build` でイメージを作り直してから `sail up -d --wait` を実行します

---

## メールを見る

Sail を起動すると、Mailpit（送ったメールをブラウザで見る道具）も立ち上がります。開発環境でアプリが送ったメールは、宛先によらず全部 Mailpit に届き、外へは送られません。

画面は `http://localhost:<.env の FORWARD_MAILPIT_DASHBOARD_PORT>` です。`.env` を作ったときに `scripts/sail-worktree-init.sh` が表示した URL と同じです。次のコマンドで、試しのメールを1通送れます。

```bash
./vendor/bin/sail artisan tulpa:mail-test hanako@example.com
```

### 前からある環境で使う

`.env` が既にある環境では、メールは今までどおりログに出ます。Mailpit へ切り替えるには、`.env` の次の行を書き換えます（無い行は足します）。`FORWARD_MAILPIT_DASHBOARD_PORT` は、ほかの環境と重ならない番号にします。`MAIL_PORT` は Compose の中の番号なので、どの環境でも `1025` です。

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025
FORWARD_MAILPIT_DASHBOARD_PORT=8025
```

`MAIL_URL` の行があれば消し、コンテナを作り直します。

```bash
./vendor/bin/sail up -d --wait
```

`FORWARD_MAILPIT_DASHBOARD_PORT` の行が無いと、空いているポートを Docker が起動のたびに選びます。番号は `./vendor/bin/sail port mailpit 8025` で見られます。

### ログに戻す

`.env` の `MAIL_MAILER` を `log` にします。メールの全文が `storage/logs` に出ます。コンテナの作り直しは要りません。

### 気をつけること

- Mailpit には、宛先・氏名のほか、そのまま使える登録リンクと再設定リンクが残ります。画面にログインは無く、同じネットワークのほかの端末からも開けます。人に見せず、本物の個人情報を入れて試しません
- 残ったメールは、Mailpit の画面で全部消せます。`./vendor/bin/sail stop` か `./vendor/bin/sail down` で止めても消えます（DB のデータは残ります）
- 送れるのは、`APP_ENV` が `local` で、`MAIL_HOST` がちょうど `mailpit` のときだけです。`localhost` や `127.0.0.1` は、本物の送信サーバーが動いていることがあるので断ります
- デモの間は、Mailpit にも送りません
- Mailpit が止まっていても、画面とテストは動きます。メールだけが「送れなかった」になります。テストは Mailpit へ送りません

---

## テストと検証

検証の入口は `scripts/verify.sh` です。Laravel のスイートは、Sail を起動してから実行します。

```bash
bash scripts/verify.sh                        # 全スイート
bash scripts/verify.sh --group harness        # ハーネスのスイートだけ（Sail は要らない）
bash scripts/verify.sh --suite laravel-pest   # 一部だけ（複数指定可）
bash scripts/verify.sh --list                 # スイートの名前の一覧
```

| スイート | 確かめること | CI のジョブ（`ci` ワークフロー） |
|---|---|---|
| `laravel-pest` | Pest のテスト | `pest (mysql-8.0)`・`pest (mariadb-10.6)` |
| `laravel-arch` | Pest Architecture Testing（設計制約） | `pint-larastan` |
| `laravel-pint` | コードの整形 | `pint-larastan` |
| `laravel-larastan` | 静的解析 | `pint-larastan` |
| `laravel-build` | 生成物 `public/build` と再ビルドの一致 | `build` |
| `laravel-browser` | ブラウザテスト | `browser` |

ハーネスのスイート（ExecPlan の書式・フック・スクリプトのテスト）は、CI では `harness` ワークフローが回します。どのワークフローもすべての PR で回ります。

1つのテストだけを試すときは、`./vendor/bin/sail pest --filter '<名前>'` を使います。テストは開発用と別の `testing` DB を使います。設定のキャッシュがあるとテストが開発用 DB に接続するので、`artisan config:cache` と `artisan optimize` は使いません。

### ブラウザテスト

```bash
bash scripts/verify.sh --suite laravel-browser
```

- 画面なしの Chromium を、初回だけコンテナの中でダウンロードします（約300MB）。置き場はワークツリーごとの `.playwright-browsers/`（Git の対象外）です。ホストには入れません
- `npm run dev` の実行中は `public/hot` があり、ページは生成物 `public/build` でなく開発サーバの CSS を読みます。生成物を確かめるため、`npm run dev` を止めてから実行します。止めても `public/hot` が残っていれば消します
- 失敗時のスクリーンショットは `tests/Browser/Screenshots/`（Git の対象外）にあります

---

## CSS のビルド

Tailwind CSS などの生成物（`public/build`）はリポジトリに含めます（本番で Node.js を使わないため）。`resources/css/` や `resources/views/` を変えたら、Sail の中でビルドし、生成物もコミットします。`laravel-build` が再ビルドとの差分を検査します。

```bash
./vendor/bin/sail npm ci          # package-lock.json が変わったとき
./vendor/bin/sail npm run build
git add -A public/build
```

作業中に変更をすぐ反映させたいときは `./vendor/bin/sail npm run dev` を使い、終わったら止めてビルドします。

`public/build` がマージで衝突したら、手で直さずに作り直します。先にソース（`resources/`・`package.json`・`package-lock.json` など）の衝突を解き、上の3つのコマンドを実行してから、`bash scripts/verify.sh --suite laravel-build` で確かめます。

---

## 注意点

- この手順はローカル開発用です
- 本番導入時の手順、バックアップ、ログ運用、障害対応は別文書で整理します
- 開発用のデータを入れた DB で `./vendor/bin/sail artisan migrate:rollback` を実行すると、「リンクから届いた面談の補足があるので、マイグレーションを戻せない」と出て、そこで止まります。戻すと、リンクから届いた文と本人が書いた文の区別や、本文を消した人の記録が失われるためで、故障ではありません。戻すのをやめるなら `./vendor/bin/sail artisan migrate` で元へ進めます。戻すなら、リンクから届いた補足を次のコマンドで消してから、もう一度実行します。消した補足は元に戻りません。初回導入のように一度に `migrate` した DB では、ほかの表も全部消えるので、いくつかだけ戻すときは `--step=<数>` を付けます

  ```bash
  ./vendor/bin/sail artisan tinker --execute="App\Models\InterviewSupplement::where('source', 'link')->delete();"
  ```

- 面談のリマインダー（ExecPlan 038）より前へ `migrate:rollback` で戻すと、見込みエンジニアごとに選んだリマインダーの送り方が消えます。`migrate` で進め直しても、全員が既定の「担当者へ知らせる」になります。戻す前に、次のコマンドが `0` を出すことを確かめます。数えるのは、リマインダーの送信の記録（`engineer_lead_mails` の `interview_reminder_agent` と `interview_reminder_lead`）です。記録があるまま戻すと、途中で止まります。担当者宛ての記録だけがあるときは、止まる前に送り方も消えます

  ```bash
  ./vendor/bin/sail artisan tinker --execute="echo App\Models\EngineerLeadMail::whereIn('type', ['interview_reminder_agent', 'interview_reminder_lead'])->count();"
  ```

- 共有ホスティング前提の導入制約は [../architecture/hosting-and-operations-constraints.md](../architecture/hosting-and-operations-constraints.md) を参照してください

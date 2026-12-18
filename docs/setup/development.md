# 開発環境セットアップ

この文書は、Tulpa のコードや設計をローカルで確認したい開発者向けの暫定セットアップ手順です。

Tulpa はまだ開発中です。ここに書く内容は、完成版アプリの導入手順ではなく、実装作業やローカル確認のための手順として扱います。

---

## 現在の状態

Laravel 13 の雛形をリポジトリのルートに置き、Laravel Sail（PHP 8.3・MySQL 8.0）で起動できます。テスト・静的解析・CI・画面の土台は ExecPlan 006（Laravel 基盤と品質ゲート）で順に足していく途中です。

---

## 前提

- Docker（Laravel Sail を動かすため）
- Git
- python3（開発ハーネスのフックとスクリプトが使う）

開発環境は Laravel Sail で動かします。PHP・Composer・Node.js・MySQL はコンテナ内で動かし、ホストへ入れて回しません。開発用の DB は MySQL 8.0 です。MariaDB 10.6 との互換は CI で確かめます（この検査は ExecPlan 006 で導入します。今の CI は、すべての PR で回る `harness` ワークフローだけです。`harness` は検証の入口 `scripts/verify.sh` 経由で、ハーネスの全スイート（ExecPlan の書式検査、`plans.py` の単体テスト、フックのテスト3本、`verify.sh` 自身・`merge-pr.sh`・`execplan-run` のスクリプトのテスト）を回します）。

技術スタックの正本は [../requirements.md](../requirements.md) の「6. 技術スタック」です。

---

## 初回導入

新規クローンでは `vendor/bin/sail` がまだ無いので、最初の `composer install` だけを Composer の Docker イメージ（`laravelsail/php83-composer`）で実行します。`-u` で自分のユーザーとして実行し、root 所有のファイルを作らないようにします。コマンドはリポジトリのルートで実行します。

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

# 2. .env を作る（.env はコミットしない）
cp .env.example .env

# 3. コンテナを起動する（初回は Sail のイメージのビルドに数分かかる。--wait で MySQL の起動を待つ）
./vendor/bin/sail up -d --wait

# 4. アプリケーションキーを作り、DB を作る
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate
```

初回は MySQL が初期化の後に再起動するので、手順 4 の `migrate` が接続エラーで失敗することがあります。数秒待ってからやり直してください。

ブラウザで `http://localhost`（`APP_PORT` を変えたら `http://localhost:<APP_PORT>`）を開くと、Laravel のトップページが表示されます。

ホストのポート（`80`・`3306`・`5173`）がほかのプロセスで使われていて手順 3 が失敗するときは、`.env` の末尾に空いているポートを書いてから、手順 3 をやり直します。

```bash
cat >> .env <<'EOF'
APP_PORT=8081
APP_URL=http://localhost:8081
FORWARD_DB_PORT=33061
VITE_PORT=5174
EOF
```

確認のコマンド:

```bash
./vendor/bin/sail php -r 'echo PHP_VERSION;'                                   # 8.3.x
./vendor/bin/sail artisan tinker --execute="echo DB::scalar('select version()');"  # 8.0.x
```

止めるときは `./vendor/bin/sail stop`（コンテナを残す）か `./vendor/bin/sail down`（コンテナを消す）を使います。DB のボリュームを消す `down -v` は使いません（開発用 DB のデータが消えます。フックも止めます）。

---

## 注意点

- この手順はローカル開発用です
- Tailwind CSS などの生成物（`public/build`）はリポジトリに含めます。CSS やフロントエンドのソースを変えたら、Sail 内でビルドし、生成物もコミットします（CI が差分を検査します。この検査も ExecPlan 006 で導入します）
- 本番導入時の手順、バックアップ、ログ運用、障害対応は別文書で整理します
- 共有ホスティング前提の導入制約は [../architecture/hosting-and-operations-constraints.md](../architecture/hosting-and-operations-constraints.md) を参照してください

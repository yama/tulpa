#!/usr/bin/env bash
# Laravel のコマンド（php・vendor/bin/pest・npm など）を、ローカルでは Sail のコンテナ、CI ではランナーの上で実行する
# （ExecPlan 006 U2）。verify.sh の Laravel のスイートはこれを通す。
#
#   bash scripts/laravel-run.sh <コマンド> [引数…]
#   例: bash scripts/laravel-run.sh vendor/bin/pest --colors=never
#
# - ローカル: 設定のキャッシュ（bootstrap/cache/config.php）があれば失敗する（phpunit.xml の環境変数が無視され、
#   テストが開発用 DB に接続するため）。Sail のアプリのコンテナが起動していなければ起動方法を示して失敗する
#   （ホストの PHP・Node へ落ちない）。通れば ./vendor/bin/sail exec でコンテナの中で実行する
# - CI: 環境変数 CI と GITHUB_ACTIONS がどちらも厳密に true のときだけ、ランナーの上で直接実行する。
#   CI=1・CI=TRUE・GITHUB_ACTIONS が無い、などはローカルとして扱う
# - 最初の行に実行した場所（laravel-run: sail / laravel-run: ci-runner）を出す
# - laravel/pao（雛形の依存）が AI エージェントの環境で出力を JSON に替えるので、PAO_DISABLE=1 で止める。
#   誰が実行しても同じ形の出力にし、verify.sh の件数の取り出しを1つの形にするため
#
# 終了コード: コマンドの終了コード / 1 前提の失敗（設定のキャッシュ・Sail が起動していない） / 2 使い方の誤り

set -uo pipefail

if [ $# -eq 0 ]; then
  echo "使い方: bash scripts/laravel-run.sh <コマンド> [引数…]" >&2
  exit 2
fi

ROOT=$(git rev-parse --show-toplevel 2>/dev/null) || { echo "laravel-run: git リポジトリの中で実行する" >&2; exit 1; }
cd "$ROOT" || exit 1

on_ci=false
if [ "${CI:-}" = true ] && [ "${GITHUB_ACTIONS:-}" = true ]; then on_ci=true; fi

if [ -e bootstrap/cache/config.php ]; then
  echo "laravel-run: 設定のキャッシュ bootstrap/cache/config.php がある。テストが開発用 DB に接続するおそれがあるので実行しない" >&2
  if [ "$on_ci" = true ]; then
    echo "  消す: php artisan config:clear（ワークフローで config:cache・optimize を実行しない）" >&2
  else
    echo "  消す: ./vendor/bin/sail artisan config:clear" >&2
  fi
  exit 1
fi

if [ "$on_ci" = true ]; then
  echo "laravel-run: ci-runner"
  PAO_DISABLE=1 exec "$@"
fi

not_running() {
  echo "laravel-run: Sail のコンテナ（${service}）が起動していない。ホストの PHP・Node では実行しない" >&2
  echo "  起動: ./vendor/bin/sail up -d --wait（初回は docs/setup/development.md の「初回導入」）" >&2
  exit 1
}

service=${APP_SERVICE:-laravel.test}
[ -x vendor/bin/sail ] || not_running
running=$(./vendor/bin/sail ps --status running --services 2>/dev/null </dev/null) || not_running
found=0
while IFS= read -r s; do
  [ "$s" = "$service" ] && found=1
done <<<"$running"
[ "$found" = 1 ] || not_running

tty=()
if [ ! -t 0 ] || [ ! -t 1 ]; then tty=(-T); fi
echo "laravel-run: sail"
exec ./vendor/bin/sail exec ${tty[@]+"${tty[@]}"} -u sail -e PAO_DISABLE=1 "$service" "$@"

#!/usr/bin/env bash
# scripts/laravel-run.sh のテスト（ExecPlan 006 U2）
#
# 一時 Git リポジトリに laravel-run.sh を写し、偽の vendor/bin/sail（引数を記録し、ps の結果を環境変数で替える）と、
# 呼ばれたら記録する偽のホストのコマンド（PATH の php・npm・node・composer と vendor/bin/pest）を置いて呼ぶ。
# Sail も Docker も要らない。
#
#   bash scripts/tests/test-laravel-run.sh

set -uo pipefail

SRC=$(cd "$(dirname "$0")/.." && pwd)/laravel-run.sh
[ -f "$SRC" ] || { echo "laravel-run.sh が無い: $SRC" >&2; exit 1; }

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
ng() { fail=$((fail + 1)); echo "  NG   $1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
G=(git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= -c init.defaultBranch=main)

repo="$WORK/repo"
SAIL_LOG="$WORK/sail.log"
HOST_LOG="$WORK/host.log"
mkdir -p "$repo/scripts" "$repo/vendor/bin" "$repo/bootstrap/cache" "$WORK/hostbin" || exit 1
cp "$SRC" "$repo/scripts/laravel-run.sh" || exit 1

# 偽の Sail: 呼ばれた引数を1行に記録する。ps は FAKE_SAIL_PS の内容を出し、FAKE_SAIL_PS_RC で終わる。
# exec は FAKE_EXEC_RC で終わる（終了コードがそのまま返るかを見る）
cat >"$repo/vendor/bin/sail" <<EOF || exit 1
#!/usr/bin/env bash
{ printf 'sail'; printf ' [%s]' "\$@"; printf '\n'; } >>"$SAIL_LOG"
case "\$1" in
  ps) printf '%b' "\${FAKE_SAIL_PS:-}"; exit "\${FAKE_SAIL_PS_RC:-0}" ;;
  exec) echo "コンテナの中で実行した"; exit "\${FAKE_EXEC_RC:-0}" ;;
esac
exit 0
EOF
# 偽のホストのコマンド: 呼ばれたら記録する。PAO_DISABLE も記録する（CI で出力の形を揃えているか）
for c in php npm node composer; do
  cat >"$WORK/hostbin/$c" <<EOF || exit 1
#!/usr/bin/env bash
{ printf 'host $c PAO_DISABLE=%s' "\${PAO_DISABLE:-}"; printf ' [%s]' "\$@"; printf '\n'; } >>"$HOST_LOG"
echo "ホストで実行した"
exit "\${FAKE_HOST_RC:-0}"
EOF
done
cat >"$repo/vendor/bin/pest" <<EOF || exit 1
#!/usr/bin/env bash
{ printf 'host vendor/bin/pest PAO_DISABLE=%s' "\${PAO_DISABLE:-}"; printf ' [%s]' "\$@"; printf '\n'; } >>"$HOST_LOG"
echo "ホストで実行した"
exit "\${FAKE_HOST_RC:-0}"
EOF
chmod +x "$repo/vendor/bin/sail" "$repo/vendor/bin/pest" "$WORK"/hostbin/* || exit 1
printf 'vendor/\nbootstrap/cache/\n' >"$repo/.gitignore"
"${G[@]}" -C "$repo" init -q || exit 1
"${G[@]}" -C "$repo" add -A && "${G[@]}" -C "$repo" commit -qm fixture || exit 1

# run [環境変数…] -- [引数…] → $out・$err・$rc。CI・GITHUB_ACTIONS・APP_SERVICE は外から持ち込まない（CI のランナーでも同じ結果にする）
run() {
  local envs=()
  while [ $# -gt 0 ] && [ "$1" != -- ]; do envs+=("$1"); shift; done
  [ "${1:-}" = -- ] && shift
  : >"$SAIL_LOG"; : >"$HOST_LOG"
  out=$(cd "$repo" && env -u CI -u GITHUB_ACTIONS -u APP_SERVICE -u PAO_DISABLE PATH="$WORK/hostbin:$PATH" ${envs[@]+"${envs[@]}"} \
    bash scripts/laravel-run.sh "$@" 2>"$WORK/err" </dev/null)
  rc=$?
  err=$(cat "$WORK/err")
  sail_log=$(cat "$SAIL_LOG")
  host_log=$(cat "$HOST_LOG")
}
has() { case "$1" in *"$2"*) return 0 ;; *) return 1 ;; esac; }
first_line() { printf '%s' "${out%%$'\n'*}"; }
detail() { printf '終了コード: %s\nstdout:\n%s\nstderr:\n%s\nsail:\n%s\nhost:\n%s' "$rc" "$out" "$err" "$sail_log" "$host_log"; }
no_exec() { ! has "$sail_log" "[exec]" && [ -z "$host_log" ]; }

RUNNING='laravel.test\nmysql\n'

echo "== Sail が起動していなければ、起動方法を示して 1（ホストでもコンテナでも実行しない）"
run FAKE_SAIL_PS='' -- vendor/bin/pest
if [ "$rc" -eq 1 ] && has "$err" "./vendor/bin/sail up -d" && no_exec; then ok "起動していない（ps が空）"; else ng "起動していない（ps が空）" "$(detail)"; fi
run FAKE_SAIL_PS='mysql\n' -- vendor/bin/pest
if [ "$rc" -eq 1 ] && has "$err" "./vendor/bin/sail up -d" && no_exec; then ok "アプリのコンテナだけが起動していない"; else ng "アプリのコンテナだけが起動していない" "$(detail)"; fi
run FAKE_SAIL_PS='laravel.test.old\n' -- vendor/bin/pest
if [ "$rc" -eq 1 ] && no_exec; then ok "似た名前のサービスを起動中と取り違えない"; else ng "似た名前のサービス" "$(detail)"; fi
run FAKE_SAIL_PS="$RUNNING" FAKE_SAIL_PS_RC=1 -- vendor/bin/pest
if [ "$rc" -eq 1 ] && has "$err" "./vendor/bin/sail up -d" && no_exec; then ok "ps が失敗したら起動していない扱い"; else ng "ps が失敗した" "$(detail)"; fi
if has "$(run FAKE_SAIL_PS='' -- vendor/bin/pest; printf '%s' "$sail_log")" "[ps] [--status] [running] [--services]"; then ok "起動の確認は sail ps --status running --services"; else ng "起動の確認のコマンド" "$(detail)"; fi

echo "== 設定のキャッシュがあれば 1（Sail が起動していても、CI でも）"
: >"$repo/bootstrap/cache/config.php"
run FAKE_SAIL_PS="$RUNNING" -- vendor/bin/pest
if [ "$rc" -eq 1 ] && has "$err" "./vendor/bin/sail artisan config:clear" && no_exec; then ok "ローカルで設定のキャッシュがある（sail で消す案内）"; else ng "ローカルで設定のキャッシュがある" "$(detail)"; fi
run CI=true GITHUB_ACTIONS=true -- vendor/bin/pest
if [ "$rc" -eq 1 ] && has "$err" "消す: php artisan config:clear" && ! has "$err" "sail" && no_exec; then ok "CI で設定のキャッシュがある（ランナーの php で消す案内）"; else ng "CI で設定のキャッシュがある" "$(detail)"; fi
rm -f "$repo/bootstrap/cache/config.php"

echo "== ローカルで起動していれば vendor/bin/sail exec で実行し、ホストのコマンドを呼ばない"
run FAKE_SAIL_PS="$RUNNING" -- vendor/bin/pest --colors=never
want="sail [exec] [-T] [-u] [sail] [-e] [PAO_DISABLE=1] [laravel.test] [vendor/bin/pest] [--colors=never]"
if [ "$rc" -eq 0 ] && [ "$(first_line)" = "laravel-run: sail" ] && has "$sail_log" "$want" && [ -z "$host_log" ]; then ok "pest を Sail の中で実行"; else ng "pest を Sail の中で実行（期待: $want）" "$(detail)"; fi
run FAKE_SAIL_PS="$RUNNING" -- php -r 'echo 1;'
if [ "$rc" -eq 0 ] && has "$sail_log" "[laravel.test] [php] [-r] [echo 1;]" && [ -z "$host_log" ]; then ok "php も Sail の中で、引数を分けずに渡す"; else ng "php を Sail の中で実行" "$(detail)"; fi
run FAKE_SAIL_PS="$RUNNING" -- npm run build
if [ "$rc" -eq 0 ] && has "$sail_log" "[laravel.test] [npm] [run] [build]" && [ -z "$host_log" ]; then ok "npm も Sail の中で"; else ng "npm を Sail の中で実行" "$(detail)"; fi
run FAKE_SAIL_PS="$RUNNING" FAKE_EXEC_RC=7 -- vendor/bin/pest
if [ "$rc" -eq 7 ]; then ok "コマンドの終了コードを返す（Sail）"; else ng "コマンドの終了コード（Sail）" "$(detail)"; fi
run FAKE_SAIL_PS='app\n' APP_SERVICE=app -- vendor/bin/pest
if [ "$rc" -eq 0 ] && has "$sail_log" "[app] [vendor/bin/pest]"; then ok "APP_SERVICE のサービス名に従う"; else ng "APP_SERVICE" "$(detail)"; fi

echo "== CI=true かつ GITHUB_ACTIONS=true のときだけランナーで直接実行する"
run CI=true GITHUB_ACTIONS=true -- vendor/bin/pest --colors=never
if [ "$rc" -eq 0 ] && [ "$(first_line)" = "laravel-run: ci-runner" ] && has "$host_log" "host vendor/bin/pest PAO_DISABLE=1 [--colors=never]" && [ -z "$sail_log" ]; then ok "CI ではランナーで実行し、Sail を呼ばない"; else ng "CI ではランナーで実行" "$(detail)"; fi
run CI=true GITHUB_ACTIONS=true FAKE_HOST_RC=5 -- php -v
if [ "$rc" -eq 5 ] && has "$host_log" "host php PAO_DISABLE=1 [-v]"; then ok "コマンドの終了コードを返す（CI）"; else ng "コマンドの終了コード（CI）" "$(detail)"; fi

echo "== CI の値が厳密に true でなければローカルとして扱う"
for envs in "CI=1 GITHUB_ACTIONS=true" "CI=TRUE GITHUB_ACTIONS=true" "CI=true" "CI=true GITHUB_ACTIONS=1" "GITHUB_ACTIONS=true"; do
  # shellcheck disable=SC2086 # 環境変数の組を語に分ける
  run $envs FAKE_SAIL_PS='' -- vendor/bin/pest
  if [ "$rc" -eq 1 ] && has "$err" "./vendor/bin/sail up -d" && no_exec; then ok "$envs はローカル（起動していなければ失敗）"; else ng "$envs はローカル" "$(detail)"; fi
  run $envs FAKE_SAIL_PS="$RUNNING" -- vendor/bin/pest
  if [ "$rc" -eq 0 ] && [ "$(first_line)" = "laravel-run: sail" ] && [ -z "$host_log" ]; then ok "$envs はローカル（Sail の中で実行）"; else ng "$envs はローカル（Sail）" "$(detail)"; fi
done

echo "== 前提と使い方の誤り"
mv "$repo/vendor/bin/sail" "$WORK/sail.bak"
run FAKE_SAIL_PS="$RUNNING" -- vendor/bin/pest
if [ "$rc" -eq 1 ] && has "$err" "docs/setup/development.md" && [ -z "$host_log" ]; then ok "vendor/bin/sail が無ければ 1（ホストへ落ちない）"; else ng "vendor/bin/sail が無い" "$(detail)"; fi
mv "$WORK/sail.bak" "$repo/vendor/bin/sail"
run FAKE_SAIL_PS="$RUNNING" --
if [ "$rc" -eq 2 ] && has "$err" "使い方" && no_exec; then ok "引数なしは 2"; else ng "引数なし" "$(detail)"; fi
mkdir -p "$repo/sub"; : >"$SAIL_LOG"
out=$(cd "$repo/sub" && env -u CI -u GITHUB_ACTIONS FAKE_SAIL_PS="$RUNNING" bash ../scripts/laravel-run.sh vendor/bin/pest 2>&1 </dev/null); rc=$?
if [ "$rc" -eq 0 ] && has "$(cat "$SAIL_LOG")" "[vendor/bin/pest]"; then ok "サブディレクトリから呼んでもルートで実行"; else ng "サブディレクトリから" "$out"; fi

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

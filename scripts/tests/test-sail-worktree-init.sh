#!/usr/bin/env bash
# scripts/sail-worktree-init.sh のテスト（ExecPlan 006 U9）
#
# 一時 Git リポジトリに本物の compose.yaml と .env.example を写し、git worktree add でワークツリーを作って呼ぶ。
# docker は PATH の偽物（FAKE_PS・FAKE_INSPECT の中身を返す）。Sail も Docker も要らない。
#
#   bash scripts/tests/test-sail-worktree-init.sh

set -uo pipefail

TOP=$(cd "$(dirname "$0")/../.." && pwd)
for f in scripts/sail-worktree-init.sh compose.yaml .env.example; do
  [ -f "$TOP/$f" ] || { echo "$f が無い" >&2; exit 1; }
done

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
ng() { fail=$((fail + 1)); echo "  NG   $1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }

WORK=$(mktemp -d) && [ -d "$WORK" ] || exit 1
WORK=$(cd "$WORK" && pwd -P) || exit 1
listener=""
trap '[ -n "$listener" ] && kill "$listener" 2>/dev/null; rm -rf "$WORK"' EXIT
G=(git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= -c init.defaultBranch=main)

main="$WORK/main" a="$WORK/wt-a" b="$WORK/wt-b"
mkdir -p "$main/scripts" "$WORK/bin" || exit 1
cp "$TOP/scripts/sail-worktree-init.sh" "$main/scripts/" && cp "$TOP/compose.yaml" "$TOP/.env.example" "$main/" || exit 1
printf '.env\n' >"$main/.gitignore"
cat >"$WORK/bin/docker" <<'SH' || exit 1
#!/usr/bin/env bash
format='[{{json .HostConfig.PortBindings}},{{json .Config.Labels}}]'
case "$1 $2 ${3:-}" in
  "ps -aq ") [ "${FAKE_DOCKER_RC:-0}" -eq 0 ] || { echo "Cannot connect to the Docker daemon" >&2; exit 1; }
      [ -z "${FAKE_INSPECT:-}" ] || echo c1 ;;
  "inspect --format $format") printf '%s\n' "$FAKE_INSPECT" ;;
  *) echo "偽の docker: 知らない引数 $*" >&2; exit 9 ;;
esac
SH
chmod +x "$WORK/bin/docker" || exit 1
"${G[@]}" -C "$main" init -q && "${G[@]}" -C "$main" add -A && "${G[@]}" -C "$main" commit -qm fixture || exit 1
"${G[@]}" -C "$main" worktree add -q "$a" -b a && "${G[@]}" -C "$main" worktree add -q "$b" -b b || exit 1

# run <ディレクトリ> [環境変数…] → $out（標準出力と標準エラー）・$rc
run() {
  local dir=$1; shift
  out=$(cd "$dir" && env -u FAKE_INSPECT -u FAKE_DOCKER_RC PATH="$WORK/bin:$PATH" "$@" bash scripts/sail-worktree-init.sh 2>&1 </dev/null)
  rc=$?
}
has() { case "$1" in *"$2"*) return 0 ;; *) return 1 ;; esac; }
detail() { printf '終了コード: %s\n%s' "$rc" "$out"; }
value() { sed -n "s/^$2=//p" "$1/.env"; }
# 公開するポートの変数。スクリプトの読み方とは別に、compose.yaml の名前から数える
keys=$(grep -v '^ *#' "$TOP/compose.yaml" | grep -oE '\$\{[A-Z0-9_]*PORT\b' | tr -d '${' | sort -u)
ports() { local k; for k in $keys; do value "$1" "$k"; done; }
refused() { # refused <名前> <ディレクトリ> <出力に含む文字列>: 1 で終わり、理由を出し、.env を作らない
  if [ "$rc" -eq 1 ] && has "$out" "$3" && [ ! -e "$2/.env" ]; then ok "$1"; else ng "$1" "$(detail)"; rm -f "$2/.env"; fi
}

echo "== 2つのワークツリーで公開するポートがすべて違う"
run "$a"; a_rc=$rc a_out=$out
run "$b"
if [ "$a_rc" -eq 0 ] && [ "$rc" -eq 0 ]; then ok "どちらも .env を作って 0"; else ng "どちらも .env を作る" "$a_out"$'\n'"$(detail)"; fi
nkeys=$(printf '%s\n' "$keys" | grep -c .)
n=$( { ports "$a"; ports "$b"; } | grep -cE '^[0-9]+$')
u=$( { ports "$a"; ports "$b"; } | sort -u | grep -c .)
if [ "$nkeys" -ge 3 ] && [ "$n" -eq $((nkeys * 2)) ] && [ "$u" -eq "$n" ]; then ok "compose.yaml の変数（$(echo $keys)）がすべて入り、重ならない"; else ng "ポートの重なり・抜け" "変数 $nkeys・値 $n・種類 $u"; fi
if [ "$(value "$a" APP_URL)" = "http://localhost:$(value "$a" APP_PORT)" ]; then ok "APP_URL が APP_PORT に合う"; else ng "APP_URL" "$(detail)"; fi
# Mailpit へ向けるメールの3行は除く。値は下の「送ったメールは Mailpit へ」が確かめる
skip=$(printf '%s|' $keys)'APP_URL|MAIL_MAILER|MAIL_HOST|MAIL_PORT'
if [ "$(grep -vE "^($skip)=" "$a/.env")" = "$(grep -vE "^($skip)=" "$TOP/.env.example")" ]; then ok "ほかの行は .env.example のまま"; else ng "ほかの行が変わった"; fi

echo "== 送ったメールは Mailpit へ"
if [ "$(grep -E '^MAIL_(MAILER|HOST|PORT|URL)=' "$a/.env")" = $'MAIL_MAILER=smtp\nMAIL_HOST=mailpit\nMAIL_PORT=1025' ]; then ok ".env のメールの行が Mailpit を指す（1行ずつ）"; else ng ".env のメールの行" "$(grep '^MAIL_' "$a/.env")"; fi
if grep -qx 'MAIL_MAILER=log' "$a/.env.example"; then ok ".env.example は log のまま"; else ng ".env.example の MAIL_MAILER"; fi
if printf '%s\n' "$a_out" | grep -q "Mailpit.*http://localhost:$(value "$a" FORWARD_MAILPIT_DASHBOARD_PORT)\$"; then ok "画面の URL を表示する"; else ng "画面の URL" "$a_out"; fi

echo "== 既にある .env を変えない"
before=$(cksum <"$a/.env"); run "$a"
if [ "$rc" -eq 0 ] && has "$out" "既にある" && [ "$(cksum <"$a/.env")" = "$before" ]; then ok "2回目は何もしない"; else ng "2回目" "$(detail)"; fi
printf 'APP_PORT=80' >"$main/.env"; run "$main" FAKE_DOCKER_RC=1
if [ "$rc" -eq 0 ] && [ "$(cat "$main/.env")" = "APP_PORT=80" ]; then ok "手で書いた .env も変えない"; else ng "手で書いた .env" "$(detail)"; fi
rm "$main/.env"; ln -s no-such-file "$main/.env"; run "$main"
if [ "$rc" -eq 0 ] && [ -L "$main/.env" ] && [ ! -e "$main/no-such-file" ]; then ok "リンク切れの .env も変えない"; else ng "リンク切れの .env" "$(detail)"; fi
rm "$main/.env"

echo "== 使われているポートを避ける"
first=$(value "$b" APP_PORT) db=$(value "$b" FORWARD_DB_PORT)
again() { rm -f "$b/.env"; run "$b" "$@"; }
again
if [ "$(value "$b" APP_PORT)" = "$first" ]; then ok "空いていれば、同じディレクトリは同じポート"; else ng "同じディレクトリのポート" "$(detail)"; fi
for line in "APP_PORT=$first" "export APP_PORT = \"$first\" # 手で書いた" "APP_PORT=80"$'\n'"APP_PORT='$first'"; do
  printf '%s\n' "$line" >"$main/.env"; again
  if [ "$rc" -eq 0 ] && [ "$(value "$b" APP_PORT)" != "$first" ]; then ok "ほかのワークツリーの .env: ${line//$'\n'/ / }"; else ng "ほかのワークツリーの .env: $line" "$(detail)"; fi
done
rm "$main/.env"
again FAKE_INSPECT='[{"3306/tcp":[{"HostIp":"","HostPort":"'"$db"'"}],"80/tcp":null},null]'
if [ "$rc" -eq 0 ] && [ "$(value "$b" FORWARD_DB_PORT)" != "$db" ]; then ok "Docker のコンテナが公開するポート（停止中も ps -a で見える）"; else ng "Docker のポート" "$(detail)"; fi
again FAKE_INSPECT='[{"80/tcp":[{"HostIp":"","HostPort":""}]},{}]'
if [ "$rc" -eq 0 ] && [ "$(value "$b" APP_PORT)" = "$first" ]; then ok "ホスト側が決まっていないコンテナは数えない"; else ng "ホスト側が決まっていないコンテナ" "$(detail)"; fi
python3 -I -c 'import socket,sys,time
s=socket.socket(); s.bind(("127.0.0.1",int(sys.argv[1]))); s.listen(); print("ready",flush=True); time.sleep(60)' "$first" >"$WORK/ready" 2>&1 &
listener=$!
for _ in $(seq 50); do [ -s "$WORK/ready" ] && break; sleep 0.1; done
again
if grep -q ready "$WORK/ready" && [ "$rc" -eq 0 ] && [ "$(value "$b" APP_PORT)" != "$first" ]; then ok "ホストのプロセスが使っているポート"; else ng "ホストのプロセス" "$(detail)"; fi
kill "$listener" 2>/dev/null; wait "$listener" 2>/dev/null; listener=""

echo "== 同じリポジトリで同時に実行したら、順番を待つ"
rm -f "$b/.env"
python3 -I -c 'import fcntl,os,sys,time
fcntl.flock(os.open(sys.argv[1],os.O_RDONLY),fcntl.LOCK_EX); print("ready",flush=True); time.sleep(60)' "$main/.git" >"$WORK/locked" 2>&1 &
listener=$!
for _ in $(seq 50); do [ -s "$WORK/locked" ] && break; sleep 0.1; done
out=$(cd "$b" && PATH="$WORK/bin:$PATH" timeout 2 bash scripts/sail-worktree-init.sh 2>&1 </dev/null); rc=$?
if grep -q ready "$WORK/locked" && [ "$rc" -eq 124 ] && [ ! -e "$b/.env" ]; then ok "ほかの実行が終わるまで .env を作らない"; else ng "同時の実行" "$(detail)"; fi
kill "$listener" 2>/dev/null; wait "$listener" 2>/dev/null; listener=""
again
if [ "$rc" -eq 0 ] && [ -s "$b/.env" ]; then ok "ほかの実行が終われば作る"; else ng "同時の実行の後" "$(detail)"; fi

echo "== 確かめられないときは作らない"
again FAKE_INSPECT='[{"80/tcp":[{"HostIp":"","HostPort":"20000-32767"}]},{}]'; refused "空いている枠が無い" "$b" "空いているポートの枠が無い"
again FAKE_DOCKER_RC=1; refused "docker が失敗" "$b" "docker ps"
again FAKE_INSPECT='こわれた出力'; refused "docker inspect の出力を読めない" "$b" "docker inspect"
again FAKE_INSPECT='[{},{"com.docker.compose.project":"wt-b","com.docker.compose.project.working_dir":"/elsewhere/wt-b"}]'
refused "Compose のプロジェクト名が別のディレクトリと同じ" "$b" "/elsewhere/wt-b"
again FAKE_INSPECT='[{},{"com.docker.compose.project":"wt-b","com.docker.compose.project.working_dir":"'"$b"'"}]'
if [ "$rc" -eq 0 ]; then ok "自分のコンテナのプロジェクト名は通す"; else ng "自分のコンテナ" "$(detail)"; fi
for v in '${OTHER}' '127.0.0.1:8080' ''; do
  printf 'DB_PASSWORD=himitsu\nAPP_PORT=%s\n' "$v" >"$main/.env"; again
  refused "ほかの .env のポートが数字でない: '$v'" "$b" "$main/.env の APP_PORT"
  if has "$out" himitsu; then ng "ほかの値を表示した" "$out"; fi
done
rm "$main/.env"

echo "== compose.yaml の知らない書き方は作らない"
# compose <名前> <出力に含む文字列> <sed の式>: 本物を崩した compose.yaml で拒否する（崩れなければ失敗）
compose() {
  sed -E "$3" "$TOP/compose.yaml" >"$b/compose.yaml"
  if cmp -s "$TOP/compose.yaml" "$b/compose.yaml"; then ng "$1（compose.yaml を崩せていない）"; return; fi
  again; refused "$1" "$b" "$2"
}
compose "固定のポート" "知らない書き方" "s/'\\$\{APP_PORT:-80\}:80'/'8080:80'/"
compose "既定の無い変数" "知らない書き方" "s/APP_PORT:-80/APP_PORT/"
compose "アドレス付き" "知らない書き方" "s/'\\$\{APP_PORT/'127.0.0.1:\${APP_PORT/"
compose "引用符なし" "知らない書き方" "s/'(\\$\{APP_PORT:-80\}:80)'/\1/"
compose "長い形" "知らない書き方" "s/- '\\$\{APP_PORT:-80\}:80'/- target: 80/"
compose "フロー形式" "知らない書き方" "0,/ports:/s/ports:/ports: ['8080:80']/"
compose "引用符付きのキー" "知らない書き方" "0,/ports:/s/ports:/\"ports\":/"
compose "エスケープしたキー" "知らない書き方" "0,/ports:/s/ports:/\"p\\\\x6frts\":/"
compose "ホストのネットワーク" "知らない書き方" "s/image: sail.*/network_mode: host/"
compose "別のファイルの取り込み" "知らない書き方" "s/^services:/include: [other.yaml]\nservices:/"
compose "同じ変数が2回" "同じ変数が2回" "s/FORWARD_DB_PORT:-3306/APP_PORT:-80/"
compose "APP_PORT が無い" "APP_PORT が無い" "s/APP_PORT/WEB_PORT/"
compose "Mailpit の画面のポートが無い" "FORWARD_MAILPIT_DASHBOARD_PORT が無い" "s/FORWARD_MAILPIT_DASHBOARD_PORT/OTHER_PORT/"
sed "s/^\( *\)- '\${FORWARD_DB_PORT.*/&\n\1# 足したポート\n\1- \"\${FORWARD_MAIL_PORT:-8025}:8025\"/" "$TOP/compose.yaml" >"$b/compose.yaml"; again
if [ "$rc" -eq 0 ] && value "$b" FORWARD_MAIL_PORT | grep -qE '^[0-9]+$'; then ok "compose.yaml に足したポートも割り当てる"; else ng "足したポート" "$(detail)"; fi
cp "$TOP/compose.yaml" "$b/compose.yaml"
: >"$b/compose.override.yaml"; again; refused "compose.override.yaml がある" "$b" "compose.override.yaml"; rm "$b/compose.override.yaml"

echo "== .env.example と使い方"
grep -v '^APP_URL=' "$TOP/.env.example" >"$b/.env.example"; again; refused ".env.example に APP_URL が無い" "$b" "APP_URL"
{ cat "$TOP/.env.example"; echo 'APP_PORT=80'; } >"$b/.env.example"; again
if [ "$rc" -eq 0 ] && [ "$(grep -c '^APP_PORT=' "$b/.env")" -eq 1 ] && [ "$(value "$b" APP_PORT)" != 80 ]; then ok ".env.example にあるポートの行は置き換える"; else ng ".env.example のポートの行" "$(detail)"; fi
{ cat "$TOP/.env.example"; printf 'APP_PORT=80\nAPP_PORT=81\n'; } >"$b/.env.example"; again; refused ".env.example にポートの行が2つ" "$b" "APP_PORT"
grep -v '^MAIL_HOST=' "$TOP/.env.example" >"$b/.env.example"; again; refused ".env.example に MAIL_HOST が無い" "$b" "MAIL_HOST"
rm "$b/.env.example"; again; refused ".env.example が無い" "$b" ".env.example を読めない"
out=$(cd "$b" && bash scripts/sail-worktree-init.sh --force 2>&1); rc=$?
if [ "$rc" -eq 2 ] && has "$out" "使い方"; then ok "引数があれば 2"; else ng "引数" "$(detail)"; fi

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

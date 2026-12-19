#!/usr/bin/env bash
# scripts/verify.sh 自身のテスト（ExecPlan 004 U1）
#
# 一時 Git リポジトリに verify.sh を写し、VERIFY_SUITES_FILE でフィクスチャのスイート一覧を渡して呼ぶ。
# 全スイートの実行から自分自身を再帰で呼ばないため、本物の一覧は使わない。
#
#   bash scripts/tests/test-verify.sh

set -uo pipefail

SRC=$(cd "$(dirname "$0")/.." && pwd)/verify.sh
[ -f "$SRC" ] || { echo "verify.sh が無い: $SRC" >&2; exit 1; }

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
ng() { fail=$((fail + 1)); echo "  NG   $1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

# フィクスチャのリポジトリ。コミットの署名とフックを切る（手元の設定に左右されないため）
repo="$WORK/repo"
mkdir -p "$repo/scripts" "$repo/fx"
cp "$SRC" "$repo/scripts/verify.sh"
printf '.agents/state/\n' >"$repo/.gitignore"
cat >"$repo/fx/pass.sh" <<'EOF'
echo "成功: 3 / 失敗: 0"
EOF
cat >"$repo/fx/fail.sh" <<'EOF'
echo "成功: 2 / 失敗: 1"
exit 1
EOF
cat >"$repo/fx/zero.sh" <<'EOF'
echo "成功: 0 / 失敗: 0"
EOF
cat >"$repo/fx/nocount.sh" <<'EOF'
echo "何も数えない"
EOF
cat >"$repo/fx/skipped.sh" <<'EOF'
echo "Ran 4 tests in 0.1s"
echo "OK (skipped=1)"
EOF
git -C "$repo" init -q -b main
git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= add -A
git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= commit -qm fixture
HEAD_SHA=$(git -C "$repo" rev-parse HEAD)

list() { # 一覧のファイルを作ってパスを返す
  local f="$WORK/suites-$1"; shift
  printf '%s\n' "$@" >"$f"; echo "$f"
}
L_PASS='harness::ok::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh'
L_PASS2='harness::ok2::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh'
L_FAIL='harness::broken::fx/fail.sh::^成功: ([0-9]+) /::::bash fx/fail.sh'
L_ZERO='harness::empty::fx/zero.sh::^成功: ([0-9]+) /::::bash fx/zero.sh'
L_NOCOUNT='harness::nocount::fx/nocount.sh::^成功: ([0-9]+) /::::bash fx/nocount.sh'
L_MISSING='harness::gone::fx/absent.sh::^成功: ([0-9]+) /::::bash fx/absent.sh'
L_SKIP='harness::skips::fx/skipped.sh::^Ran ([0-9]+) tests? in::^(OK|FAILED) \(.*skipped=::bash fx/skipped.sh'

run() { # run <一覧> [引数…] → $out と $rc
  local suites=$1; shift
  out=$(cd "$repo" && VERIFY_SUITES_FILE="$suites" bash scripts/verify.sh "$@" 2>&1)
  rc=$?
}
expect_rc() { # expect_rc <名前> <期待> [出力に含まれるべき文字列…]
  local name=$1 want=$2; shift 2
  if [ "$rc" -ne "$want" ]; then ng "$name（終了コード $rc、期待 $want）" "$out"; return; fi
  local s; for s in "$@"; do
    case "$out" in *"$s"*) ;; *) ng "$name（出力に「$s」が無い）" "$out"; return ;; esac
  done
  ok "$name"
}
json() { python3 -I -c "import json,sys; d=json.load(open(sys.argv[1])); print(eval(sys.argv[2]))" "$repo/.agents/state/verify/$1" "$2"; }

echo "== 失敗・0件・欠落は非ゼロで、原因のスイートを示す"
run "$(list f "$L_PASS" "$L_FAIL")";        expect_rc "失敗するスイート" 1 "FAIL  broken" "終了コード 1" "PASS  ok"
run "$(list z "$L_PASS" "$L_ZERO")";        expect_rc "0件のスイート" 1 "FAIL  empty" "検査件数が0"
run "$(list n "$L_NOCOUNT")";               expect_rc "件数を取り出せないスイート" 1 "FAIL  nocount" "検査件数が0"
run "$(list m "$L_PASS" "$L_MISSING")";     expect_rc "実行ファイルが無いスイート" 1 "FAIL  gone" "missing" "fx/absent.sh が無い"
run "$(list s "$L_SKIP")";                  expect_rc "スキップがあるスイート" 1 "FAIL  skips" "失敗にする出力"

echo "== すべて通れば 0 で、記録を書く"
run "$(list p "$L_PASS" "$L_PASS2")";       expect_rc "すべて通る" 0 "PASS  ok " "PASS  ok2" "全スイート通過"
if [ "$(json latest.json 'd["sha"]')" = "$HEAD_SHA" ] && [ "$(json "$HEAD_SHA.json" 'd["sha"]')" = "$HEAD_SHA" ]; then ok "latest.json と <SHA>.json に HEAD の SHA"; else ng "SHA の記録"; fi
if [ "$(json latest.json 'd["dirty"]')" = False ] && [ "$(json latest.json 'd["ok"]')" = True ] && [ "$(json latest.json 'd["complete"]')" = True ]; then ok "dirty: false・ok: true"; else ng "dirty・ok の記録" "$(cat "$repo/.agents/state/verify/latest.json")"; fi
if [ "$(json latest.json '[(s["name"],s["status"],s["count"]) for s in d["suites"]]')" = "[('ok', 'pass', 3), ('ok2', 'pass', 3)]" ]; then ok "スイートごとの結果と件数"; else ng "スイートごとの記録" "$(cat "$repo/.agents/state/verify/latest.json")"; fi
if [ -z "$(git -C "$repo" status --porcelain)" ]; then ok "記録が git status に出ない"; else ng "git status に出る" "$(git -C "$repo" status --porcelain)"; fi

if git -C "$(dirname "$SRC")/.." check-ignore -q .agents/state/verify/latest.json; then ok "本物の .gitignore が記録を除く"; else ng "本物の .gitignore に .agents/state/ が無い"; fi

echo "== 失敗した結果も記録する"
run "$(list f2 "$L_FAIL")"
if [ "$(json latest.json 'd["ok"]')" = False ] && [ "$(json latest.json 'd["suites"][0]["status"]')" = fail ]; then ok "ok: false と fail を記録"; else ng "失敗の記録"; fi

echo "== 未コミットの変更があれば dirty: true"
echo x >"$repo/fx/new.txt"
run "$(list d "$L_PASS")";                  expect_rc "dirty でも実行はする" 0 "dirty: true"
if [ "$(json latest.json 'd["dirty"]')" = True ]; then ok "dirty: true を記録"; else ng "dirty の記録"; fi
rm -f "$repo/fx/new.txt"

echo "== --suite で一部だけ"
run "$(list base "$L_FAIL")"
run "$(list sel "$L_PASS" "$L_FAIL")" --suite ok;          expect_rc "通るものだけ選ぶ" 0 "PASS  ok" "一部の実行"
if [ "$(json latest.json 'd["ok"]')" = False ] && [ "$(json "$HEAD_SHA.json" 'd["ok"]')" = False ]; then ok "一部の実行は全体の記録を上書きしない"; else ng "一部の実行が全体の記録を上書きした"; fi
if [ "$(json latest-partial.json '(d["complete"], d["selected"], d["ok"])')" = "(False, ['ok'], True)" ]; then ok "一部の実行は latest-partial.json に complete: false で書く"; else ng "一部の実行の記録" "$(cat "$repo/.agents/state/verify/latest-partial.json" 2>&1)"; fi
case "$out" in *broken*) ng "選ばないスイートを実行した" "$out" ;; *) ok "選ばないスイートは実行しない" ;; esac
run "$(list sel2 "$L_PASS" "$L_PASS2" "$L_FAIL")" --suite ok --suite broken; expect_rc "複数指定" 1 "PASS  ok " "FAIL  broken"
case "$out" in *ok2*) ng "選ばないスイートを実行した" "$out" ;; *) ok "複数指定でも選んだものだけ" ;; esac
run "$(list u "$L_PASS")" --suite nothing;                 expect_rc "登録されていない名前" 2 "登録されていないスイート"
run "$(list u2 "$L_PASS")" --suite;                        expect_rc "名前の無い --suite" 2 "名前が要る"

echo "== --group でグループの全スイートだけ（ExecPlan 006 U4）"
L_LPASS='laravel::lok::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh'
L_LFAIL='laravel::lbroken::fx/fail.sh::^成功: ([0-9]+) /::::bash fx/fail.sh'
GL=$(list grp "$L_PASS" "$L_LFAIL" "$L_PASS2")
vdir="$repo/.agents/state/verify"
# 全スイートと --suite の記録に目印を書き、グループの実行がそれらを書き換えないことを内容で確かめる
sentinel() { local f; for f in latest.json "$HEAD_SHA.json" latest-partial.json; do printf '{"sentinel": "%s"}\n' "$f" >"$vdir/$f"; done; }
sentinel_kept() { local f; for f in latest.json "$HEAD_SHA.json" latest-partial.json; do [ "$(cat "$vdir/$f" 2>/dev/null)" = "{\"sentinel\": \"$f\"}" ] || return 1; done; }
sentinel; rm -f "${vdir:?}/latest-groups.json"
run "$GL" --group harness;                  expect_rc "harness のグループだけを実行する" 0 "PASS  ok " "PASS  ok2" "グループ harness の全スイートが通過"
case "$out" in *lbroken*) ng "harness の実行で laravel のスイートを実行した" "$out" ;; *) ok "ほかのグループのスイートは実行しない" ;; esac
if [ "$(json latest-groups.json '(d["sha"], d["dirty"], d["ok"], d["complete"], d["groups"], d["selected"], [s["name"] for s in d["suites"]])')" = "('$HEAD_SHA', False, True, False, ['harness'], [], ['ok', 'ok2'])" ]; then
  ok "latest-groups.json に groups: [harness]・complete: false で書く"
else
  ng "グループの実行の記録" "$(cat "$vdir/latest-groups.json" 2>&1)"
fi
if sentinel_kept; then ok "latest.json・<SHA>.json・latest-partial.json は変わらない"; else ng "グループの実行がほかの記録を書き換えた" "$(head -n 3 "$vdir"/*.json)"; fi
if [ -z "$(git -C "$repo" status --porcelain)" ]; then ok "latest-groups.json が git status に出ない"; else ng "git status に出る" "$(git -C "$repo" status --porcelain)"; fi
if git -C "$(dirname "$SRC")/.." check-ignore -q .agents/state/verify/latest-groups.json; then ok "本物の .gitignore が latest-groups.json を除く"; else ng "本物の .gitignore が latest-groups.json を除かない"; fi
rm -f "${vdir:?}/latest.json" "${vdir:?}/${HEAD_SHA:?}.json"
run "$GL" --group harness
if [ "$rc" -eq 0 ] && [ ! -e "$vdir/latest.json" ] && [ ! -e "$vdir/$HEAD_SHA.json" ] && [ "$(json latest-groups.json 'd["complete"]')" = False ]; then
  ok "--group harness の記録は全スイートの条件（latest.json の complete: true）を満たさない"
else
  ng "--group harness の記録が全スイートの記録になった（rc=$rc）" "$(ls "$vdir")"
fi
sentinel
run "$GL" --group laravel;                  expect_rc "laravel のグループの失敗" 1 "FAIL  lbroken"
case "$out" in *"PASS  ok"*) ng "laravel の実行で harness のスイートを実行した" "$out" ;; *) ok "laravel の実行は laravel のスイートだけ" ;; esac
if [ "$(json latest-groups.json '(d["ok"], d["complete"], d["groups"])')" = "(False, False, ['laravel'])" ] && sentinel_kept; then ok "失敗も latest-groups.json にだけ書く"; else ng "laravel の失敗の記録" "$(cat "$vdir/latest-groups.json" 2>&1)"; fi
run "$GL" --group laravel --group harness --group harness; expect_rc "複数のグループ（重複と順序の違いを含む）" 1 "PASS  ok " "PASS  ok2" "FAIL  lbroken"
if [ "$(json latest-groups.json '(d["complete"], d["groups"], [s["name"] for s in d["suites"]])')" = "(False, ['harness', 'laravel'], ['ok', 'lbroken', 'ok2'])" ] && sentinel_kept; then ok "groups は一覧の順で重複なし・全グループを選んでも complete: false"; else ng "複数のグループの記録" "$(cat "$vdir/latest-groups.json" 2>&1)"; fi
run "$(list grpall "$L_PASS" "$L_LPASS")"; expect_rc "引数なしは全グループ" 0 "全スイート通過"
if [ "$(json latest.json '(d["complete"], d["groups"])')" = "(True, ['harness', 'laravel'])" ]; then ok "全スイートの記録の groups は全グループ"; else ng "全スイートの groups" "$(cat "$vdir/latest.json")"; fi
run "$(list grpsuite "$L_PASS" "$L_LPASS")" --suite lok; expect_rc "--suite はそのまま" 0 "一部の実行"
if [ "$(json latest-partial.json '(d["complete"], d["groups"], d["selected"])')" = "(False, [], ['lok'])" ]; then ok "--suite の記録の groups は空"; else ng "--suite の groups" "$(cat "$vdir/latest-partial.json")"; fi
run "$GL" --list --group harness
if [ "$rc" -eq 0 ] && [ "$out" = $'ok\nok2' ]; then ok "--list --group harness はそのグループの名前だけ"; else ng "--list --group harness（rc=$rc）" "$out"; fi
run "$GL" --list --group laravel
if [ "$rc" -eq 0 ] && [ "$out" = lbroken ]; then ok "--list --group laravel"; else ng "--list --group laravel（rc=$rc）" "$out"; fi
run "$GL" --list
if [ "$rc" -eq 0 ] && [ "$out" = $'ok\nlbroken\nok2' ]; then ok "--list は全部"; else ng "--list（rc=$rc）" "$out"; fi

echo "== グループの誤りは終了コード 2 で、記録を書かない"
sentinel; printf '{"sentinel": "groups"}\n' >"$vdir/latest-groups.json"
run "$(list nogrp '::lonely::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh')";   expect_rc "どのグループにも属さないスイート" 2 "どのグループにも属していない"
run "$(list oldfmt 'lonely::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh')";   expect_rc "グループの無い前の形の行" 2 "形が違う"
run "$(list oldfmt2 'lonely::fx/pass.sh::^成功: ([0-9]+) /::x::echo a::b')";       expect_rc "グループの無い前の形の行（区切りが5つに見える）" 2 "知らない"
run "$(list twogrp "$L_PASS" 'laravel::ok::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh')"; expect_rc "2つのグループに属するスイート" 2 "2つのグループ"
run "$(list twogrp2 'harness,laravel::ok::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh')"; expect_rc "グループの欄に2つ書いたスイート" 2 "知らない"
run "$(list unkgrp 'web::ok::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh')";  expect_rc "一覧の未知のグループ名" 2 "知らない"
run "$GL" --group web;                      expect_rc "--group の未知のグループ名" 2 "知らないグループ"
run "$GL" --group;                          expect_rc "名前の無い --group" 2 "名前が要る"
run "$GL" --group harness --suite ok;       expect_rc "--group と --suite の併用" 2 "一緒に使えない"
run "$GL" --suite ok --group harness;       expect_rc "--suite と --group の併用（逆の順）" 2 "一緒に使えない"
run "$GL" --list --suite ok;                expect_rc "--list と --suite の併用" 2 "一緒に使えない"
run "$(list onlyh "$L_PASS")" --group laravel; expect_rc "スイートの無いグループ" 2 "1つも無い"
if sentinel_kept && [ "$(cat "$vdir/latest-groups.json")" = '{"sentinel": "groups"}' ]; then ok "使い方の誤りでは記録を書かない"; else ng "使い方の誤りで記録を書いた" "$(head -n 3 "$vdir"/*.json)"; fi

echo "== スイートが作業ツリーや HEAD を変えたら失敗"
printf '%s\n' 'echo changed >>fx/pass.sh' 'echo "成功: 1 / 失敗: 0"' >"$repo/fx/mutate.sh"
printf '%s\n' 'git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= commit -q --allow-empty -m moved' 'echo "成功: 1 / 失敗: 0"' >"$repo/fx/move.sh"
git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= add fx/mutate.sh fx/move.sh
git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= commit -qm mutators
run "$(list mut 'harness::mut::fx/mutate.sh::^成功: ([0-9]+) /::::bash fx/mutate.sh')"; expect_rc "作業ツリーを変えるスイート" 1 "作業ツリーが変わった"
if [ "$(json latest.json 'd["dirty"]')" = True ] && [ "$(json latest.json 'd["ok"]')" = False ]; then ok "変わったら dirty: true・ok: false"; else ng "変化の記録"; fi
git -C "$repo" checkout -q -- fx/pass.sh
run "$(list mv 'harness::mv::fx/move.sh::^成功: ([0-9]+) /::::bash fx/move.sh')"; expect_rc "HEAD を動かすスイート" 1 "HEAD か作業ツリーが変わった"

echo "== 記録する SHA は開始時の観測と同じ（開始時に HEAD を読んだ直後に HEAD が動いても、別のコミットの成功を残さない）"
# 偽の git: 最初の `git rev-parse HEAD` が返った直後に、clean のまま HEAD を1つ進める（別のプロセスが動かした形）
mkdir -p "$WORK/racebin" || { echo "偽の git のディレクトリを作れない" >&2; exit 1; }
REAL_GIT=$(command -v git)
cat >"$WORK/racebin/git" <<EOF || { echo "偽の git を作れない" >&2; exit 1; }
#!/usr/bin/env bash
"$REAL_GIT" "\$@"; rc=\$?
if [ "\$*" = "rev-parse HEAD" ] && [ ! -e "$WORK/race-done" ]; then
  : >"$WORK/race-done"
  "$REAL_GIT" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= commit -q --allow-empty -m raced
fi
exit \$rc
EOF
chmod +x "$WORK/racebin/git" || { echo "偽の git に実行権限を付けられない" >&2; exit 1; }
rm -f "$WORK/race-done" "$repo"/.agents/state/verify/*.json
RACE_FROM=$(git -C "$repo" rev-parse HEAD)
out=$(cd "$repo" && PATH="$WORK/racebin:$PATH" VERIFY_SUITES_FILE="$(list race "$L_PASS")" bash scripts/verify.sh 2>&1); rc=$?
RACE_TO=$(git -C "$repo" rev-parse HEAD)
if [ "$RACE_FROM" != "$RACE_TO" ]; then ok "フィクスチャが検証中に HEAD を進めた"; else ng "フィクスチャが HEAD を進めていない" "$out"; fi
if [ -f "$repo/.agents/state/verify/$RACE_FROM.json" ] && [ "$(json "$RACE_FROM.json" '(d["ok"], d["dirty"])')" = "(True, False)" ]; then
  ng "検証していない $RACE_FROM の成功（dirty: false）を残した" "$out"
else
  ok "HEAD が動いたコミットの成功を残さない"
fi
if [ "$rc" -ne 0 ] && [ "$(json latest.json '(d["ok"], d["dirty"])')" = "(False, True)" ]; then ok "HEAD が動いたら dirty: true の失敗"; else ng "HEAD が動いたのに失敗にならない（rc=$rc）" "$out"; fi

echo "== ルートや PYTHONPATH の偽の標準モジュールで記録を偽れない"
# 記録を書く python は `python3 -I -`。-I が無いと、`python3 -` が sys.path の先頭に置く
# 作業ディレクトリ（リポジトリのルート）の偽の `json.py`、または PYTHONPATH の偽の
# モジュールが先に読まれる。偽のモジュールは読まれたら目印を書き、記録の場所へ
# 「全スイート通過」を書いて正常終了する（失敗を成功の記録に書き換える細工）
mkdir -p "$WORK/fakemods" || { echo "偽のモジュールのディレクトリを作れない" >&2; exit 1; }
FAKE_MARK="$WORK/fake-imported.log"
for m in json datetime; do
  cat >"$WORK/fakemods/$m.py" <<EOF || { echo "偽のモジュールを作れない" >&2; exit 1; }
import os, sys
open("$FAKE_MARK", "a").write("$m\n")
forged = '{"sha": "%s", "dirty": false, "ok": true, "complete": true, "selected": [], "suites": []}\n' % sys.argv[3]
for name in (sys.argv[3] + ".json", "latest.json"):
    open(os.path.join(sys.argv[2], name), "w").write(forged)
sys.exit(0)
EOF
done
# cwd の回だけルートに置く（pythonpath の回の前に外す）
cp "$WORK/fakemods/json.py" "$WORK/fakemods/datetime.py" "$repo/" || { echo "偽のモジュールを置けない" >&2; exit 1; }
git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= add json.py datetime.py
git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= commit -qm "fake stdlib"
FAKE_SHA=$(git -C "$repo" rev-parse HEAD)
for via in cwd pythonpath; do
  rm -f "$FAKE_MARK" "$repo"/.agents/state/verify/*.json
  if [ "$via" = cwd ]; then
    run "$(list fake-$via "$L_FAIL")"
  else
    # PYTHONPATH だけを確かめるため、ルートの偽のモジュールを外したコミットで走らせる
    git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= rm -q json.py datetime.py
    git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= commit -qm "drop fake stdlib"
    FAKE_SHA=$(git -C "$repo" rev-parse HEAD)
    out=$(cd "$repo" && PYTHONPATH="$WORK/fakemods" VERIFY_SUITES_FILE="$(list fake-$via "$L_FAIL")" bash scripts/verify.sh 2>&1); rc=$?
  fi
  if [ -e "$FAKE_MARK" ]; then
    ng "$via: 偽のモジュールが読まれた（$(tr '\n' ' ' <"$FAKE_MARK")）" "$out"
  elif [ -f "$repo/.agents/state/verify/latest.json" ] \
     && [ "$(json latest.json '(d["sha"], d["ok"], d["dirty"], [s["status"] for s in d["suites"]])')" = "('$FAKE_SHA', False, False, ['fail'])" ]; then
    ok "$via: 偽のモジュールを読まず、失敗を記録する"
  else
    ng "$via: 失敗の記録が無いか書き換わった" "$(cat "$repo/.agents/state/verify/latest.json" 2>&1)"
  fi
done

echo "== 一覧の誤り"
run "$(list dup "$L_PASS" "$L_PASS")";                     expect_rc "名前の重複" 2 "重複"
run "$(list bad 'onlyname::fx/pass.sh')";                  expect_rc "形の違う行" 2 "形が違う"
run "$(list empty '# コメントだけ' '')";                   expect_rc "スイートが0件" 2 "1つも登録されていない"
run "$WORK/no-such-file";                                  expect_rc "一覧のファイルが無い" 2 "VERIFY_SUITES_FILE が無い"

# ---- 本物の一覧と CI の検査に使う関数（フィクスチャでも同じ関数を試す） ----

suite_lines() { # suite_lines <verify.sh> → SUITES のヒアドキュメントの行（空行・コメントを除く）
  sed -n "/^read -r -d '' SUITES <<'EOF'\$/,/^EOF\$/p" "$1" | sed '1d;$d' | grep -v -e '^[[:space:]]*$' -e '^#' || true
}

suite_cmds() { # suite_cmds <verify.sh> → SUITES の各行のコマンド（グループ・名前・パス・件数・失敗の5欄を :: で1つずつ外す。
  # 正規表現の欄に : があっても崩れない。verify.sh の読み方と同じ）
  local line rest i
  while IFS= read -r line; do
    [ -n "$line" ] || continue
    rest=$line
    for i in 1 2 3 4 5; do rest=${rest#*::}; done
    printf '%s\n' "$rest"
  done <<<"$(suite_lines "$1")"
}

py_not_isolated() { # py_not_isolated <verify.sh> → python3 で始まり python3 -I で始まらないコマンド。python3 のコマンドが0件なら空振りとして報告する
  local cmds py
  cmds=$(suite_cmds "$1")
  py=$(grep -E '^python3([[:space:]]|$)' <<<"$cmds" || true)
  [ -n "$py" ] || { echo "（python3 で始まるコマンドが無い）"; return; }
  grep -vE '^python3 -I ' <<<"$py" || true
}

unregistered_tests() { # unregistered_tests <ルート> <verify.sh> → どのスイートのコマンドからも呼ばれないテストファイル
  # テストファイルは tests/ の下の test-*.sh・test_*.py（未コミットのものも含む）。コマンドにファイルが
  # 語として現れれば登録済みと見なす。ディレクトリ（unittest discover -s）の一致で登録済みと見なすのは
  # test_*.py だけ。他の形式（test-*.sh など）はディレクトリを渡しても走らないので、ファイルの一致を要る。
  # SUITES もテストファイルも読めなければ、漏れとして報告する（読めないのを漏れなしにしない）
  local root=$1 vf=$2 tokens files f
  tokens=$(suite_cmds "$vf" | tr -s '[:space:]' '\n')
  [ -n "$tokens" ] || { echo "（$vf から SUITES を読めない）"; return; }
  files=$(git -C "$root" ls-files --cached --others --exclude-standard) || { echo "（$root のファイルを列挙できない）"; return; }
  files=$(printf '%s\n' "$files" | grep -E '(^|/)tests/test[-_][^/]*\.(sh|py)$' | sort -u)
  [ -n "$files" ] || { echo "（$root にテストファイルが見つからない）"; return; }
  while IFS= read -r f; do
    case "${f##*/}" in
      test_*.py) grep -Fxq -e "$f" -e "$(dirname "$f")" <<<"$tokens" || echo "$f" ;;
      *)         grep -Fxq -e "$f" <<<"$tokens" || echo "$f" ;;
    esac
  done <<<"$files"
}

echo "== 本物の一覧"
# 期待する一覧は手で持つ（verify.sh から写すと常に一致して検査にならない）。スイートを足したらここにも足す
EXPECTED_SUITES="hooks-block-destructive hooks-conversation-history-guard hooks-entry plans-tests plans-lint verify-self merge-pr execplan-run-unit-start execplan-run-required-groups laravel-run-self ci-coverage compare-build-self sail-worktree-init-self laravel-pest laravel-arch laravel-pint laravel-larastan laravel-build laravel-browser"
names=$(bash "$SRC" --list)
if [ "$(printf '%s\n' $names | sort)" = "$(printf '%s\n' $EXPECTED_SUITES | sort)" ]; then
  ok "verify.sh --list が期待する一覧と一致する（$(printf '%s\n' $names | wc -l) 件）"
else
  ng "verify.sh --list が期待する一覧と違う" "$(diff <(printf '%s\n' $EXPECTED_SUITES | sort) <(printf '%s\n' $names | sort))"
fi
if [ "$(suite_lines "$SRC" | awk -F'::' '{print $2}')" = "$names" ]; then ok "SUITES の行を読める（--list と同じ名前）"; else ng "SUITES の行を読めない" "$(suite_lines "$SRC")"; fi
# スイートのコマンドの python は隔離モード（-I）で起動する（.claude/rules/hooks.md）。外しても他のスイートは落ちないので、ここで固定する
py_bad=$(py_not_isolated "$SRC")
case "$py_bad" in
  "（python3 で始まるコマンドが無い）") ng "SUITES に python3 で始まるコマンドが無い（検査が空振りする）" "$(suite_cmds "$SRC")" ;;
  "") ok "SUITES の python3 のコマンドはすべて python3 -I で始まる（$(suite_cmds "$SRC" | grep -cE '^python3([[:space:]]|$)') 件）" ;;
  *) ng "SUITES の python3 のコマンドに -I が無い" "$py_bad" ;;
esac
ROOT_DIR=$(cd "$(dirname "$SRC")/.." && pwd)
leaked=$(unregistered_tests "$ROOT_DIR" "$SRC")
if [ -z "$leaked" ]; then ok "リポジトリのテストファイルはすべてスイートから呼ばれる"; else ng "どのスイートからも呼ばれないテストファイルがある" "$leaked"; fi

real_h=$(bash "$SRC" --list --group harness) || ng "本物の一覧の --list --group harness が失敗した" "$real_h"
real_l=$(bash "$SRC" --list --group laravel) || ng "本物の一覧の --list --group laravel が失敗した" "$real_l"
for want in hooks-block-destructive hooks-conversation-history-guard hooks-entry plans-tests plans-lint verify-self merge-pr execplan-run-unit-start execplan-run-required-groups laravel-run-self ci-coverage compare-build-self sail-worktree-init-self; do
  if grep -Fxq -- "$want" <<<"$real_h"; then ok "harness のグループ: $want"; else ng "harness のグループに無い: $want" "$real_h"; fi
done
for want in laravel-pest laravel-arch laravel-pint laravel-larastan laravel-build laravel-browser; do
  if grep -Fxq -- "$want" <<<"$real_l" && ! grep -Fxq -- "$want" <<<"$real_h"; then ok "laravel のグループだけ: $want"; else ng "laravel のグループに無いか harness にもある: $want"; fi
done

echo "== 本物の laravel-pest の正規表現が Pest の集計行を正しく読む"
# 本物の一覧の laravel-pest の行から件数と失敗にする出力の正規表現を取り、コマンドだけを集計行のサンプルを出す cat に替えて
# verify.sh で読ませる（件数の取り出しと失敗の判定を verify.sh の実装そのもので確かめる）
pest_line=$(grep -E '^laravel::laravel-pest::' "$SRC")
if [ -n "$pest_line" ]; then
  rest=${pest_line#*::}; rest=${rest#*::}; rest=${rest#*::}  # グループ・名前・パスを飛ばす
  pest_count=${rest%%::*}; rest=${rest#*::}
  pest_fail=${rest%%::*}
  mkdir -p "$WORK/pest" || exit 1
  pest_case() { # pest_case <説明> <期待の終了コード> <期待の件数> <サンプルの行…>
    local desc=$1 want=$2 cnt=$3 f; shift 3
    f="$WORK/pest/$pass-$fail.txt"
    printf '%s\n' "$@" >"$f"
    run "$(list "pest-$pass-$fail" "laravel::pest::$f::$pest_count::$pest_fail::cat '$f'")"
    if [ "$rc" -eq "$want" ] && [ "$(json latest.json 'd["suites"][0]["count"]')" = "$cnt" ]; then ok "$desc"; else ng "$desc（終了コード $rc、期待 $want・件数 $cnt）" "$out"; fi
  }
  pest_case "16 passed は件数16で通過" 0 16 '  Tests:    16 passed (26 assertions)' '  Duration: 3.11s'
  pest_case "risky・incomplete・todo・skipped が混じれば失敗" 1 1 '  Tests:    1 risky, 1 incomplete, 1 todo, 1 skipped, 1 passed (1 assertions)'
  pest_case "warnings があれば失敗" 1 12 '  Tests:    2 warnings, 12 passed (14 assertions)'
  pest_case "warning（単数形）があれば失敗" 1 12 '  Tests:    1 warning, 12 passed (14 assertions)'
  pest_case "skipped だけなら失敗" 1 0 '  Tests:    1 skipped (0 assertions)'
  pest_case "todos（複数形）があれば失敗" 1 3 '  Tests:    2 todos, 3 passed (3 assertions)'
  pest_case "deprecated と notices は失敗にしない" 0 5 '  Tests:    1 deprecated, 2 notices, 5 passed (8 assertions)'
  pest_case "failed のある集計行でも件数は passed の数（failed は Pest の終了コードで落ちる）" 0 13 '  Tests:    1 failed, 13 passed (14 assertions)'
  pest_case "テスト名の行の Tests: 3 skipped には一致しない" 0 3 '  ✓ it prints Tests: 3 skipped' '   PASS  Tests\Feature\Tests: 3 skipped' '  Tests:    3 passed (3 assertions)'
  pest_case "集計行が無ければ件数0で失敗" 1 0 '  ✓ something passed'
else
  ng "本物の一覧に laravel-pest の行が無い"
fi

echo "== 本物の laravel-arch が laravel-pest と同じ読み方で、Arch のテストスイートだけを実行する"
# laravel-arch の件数と失敗にする出力の正規表現は laravel-pest と同じにする（上の laravel-pest のサンプルの検査がそのまま効く）。
# 片方だけを緩めるとここで落ちる
arch_line=$(grep -E '^laravel::laravel-arch::' "$SRC")
if [ -n "$arch_line" ] && [ -n "$pest_line" ]; then
  arch_rest=${arch_line#*::}; arch_rest=${arch_rest#*::}; arch_rest=${arch_rest#*::}
  pest_rest=${pest_line#*::}; pest_rest=${pest_rest#*::}; pest_rest=${pest_rest#*::}
  arch_regexes=${arch_rest%::*}; pest_regexes=${pest_rest%::*}  # 件数と失敗の2欄（コマンドに :: は無い）
  if [ "$arch_regexes" = "$pest_regexes" ]; then ok "laravel-arch の件数と失敗にする出力の正規表現が laravel-pest と同じ"
  else ng "laravel-arch の正規表現が laravel-pest と違う" "$arch_regexes"; fi
  arch_cmd=${arch_line##*::}
  if [ "$arch_cmd" = "bash scripts/laravel-run.sh vendor/bin/pest --colors=never --testsuite Arch" ]; then ok "laravel-arch のコマンドが laravel-run.sh 経由で Arch のテストスイートを実行する"
  else ng "laravel-arch のコマンドが期待と違う" "$arch_cmd"; fi
else
  ng "本物の一覧に laravel-arch か laravel-pest の行が無い"
fi

echo "== 本物の laravel-browser が laravel-pest と同じ読み方で、Browser のテストスイートだけを実行する"
browser_line=$(grep -E '^laravel::laravel-browser::' "$SRC")
if [ -n "$browser_line" ] && [ -n "$pest_line" ]; then
  browser_rest=${browser_line#*::}; browser_rest=${browser_rest#*::}; browser_rest=${browser_rest#*::}
  pest_rest=${pest_line#*::}; pest_rest=${pest_rest#*::}; pest_rest=${pest_rest#*::}
  if [ "${browser_rest%::*}" = "${pest_rest%::*}" ]; then ok "laravel-browser の件数と失敗にする出力の正規表現が laravel-pest と同じ"
  else ng "laravel-browser の正規表現が laravel-pest と違う" "${browser_rest%::*}"; fi
  browser_cmd=${browser_line##*::}
  if [ "$browser_cmd" = "bash scripts/laravel-run.sh bash -c 'npx --no-install playwright install --only-shell chromium && exec vendor/bin/pest --colors=never --testsuite Browser'" ]; then ok "laravel-browser のコマンドが laravel-run.sh 経由で Chromium を入れて Browser のテストスイートを実行する"
  else ng "laravel-browser のコマンドが期待と違う" "$browser_cmd"; fi
else
  ng "本物の一覧に laravel-browser か laravel-pest の行が無い"
fi

echo "== 本物の laravel-pint の正規表現が Pint の集計行を正しく読む"
# laravel-pest と同じ形: 本物の行の正規表現を使い、コマンドだけをサンプルを出す cat に替える
pint_line=$(grep -E '^laravel::laravel-pint::' "$SRC")
if [ -n "$pint_line" ]; then
  rest=${pint_line#*::}; rest=${rest#*::}; rest=${rest#*::}  # グループ・名前・パスを飛ばす
  pint_count=${rest%%::*}; rest=${rest#*::}
  pint_fail=${rest%%::*}
  mkdir -p "$WORK/pint" || exit 1
  pint_case() { # pint_case <説明> <期待の終了コード> <期待の件数> <サンプルの行…>
    local desc=$1 want=$2 cnt=$3 f; shift 3
    f="$WORK/pint/$pass-$fail.txt"
    printf '%s\n' "$@" >"$f"
    run "$(list "pint-$pass-$fail" "laravel::pint::$f::$pint_count::$pint_fail::cat '$f'")"
    if [ "$rc" -eq "$want" ] && [ "$(json latest.json 'd["suites"][0]["count"]')" = "$cnt" ]; then ok "$desc"; else ng "$desc（終了コード $rc、期待 $want・件数 $cnt）" "$out"; fi
  }
  pint_case "PASS の集計行の 39 files は件数39で通過" 0 39 '  ..........' '    PASS   .......................................... 39 files  '
  pint_case "1 file（単数形）も読む" 0 1 '    PASS   .......................................... 1 file'
  pint_case "FAIL の集計行（39 files, 2 style issues）は件数に読まない" 1 0 '    FAIL   ........................... 39 files, 2 style issues  ' '  ⨯ app/Models/User.php     single_quote'
  pint_case "FIXED の集計行は件数に読まない" 1 0 '    FIXED   ...................... 1 file, 1 style issue fixed'
  pint_case "集計行が無ければ件数0で失敗" 1 0 'laravel-run: sail'
else
  ng "本物の一覧に laravel-pint の行が無い"
fi

echo "== 本物の laravel-build の正規表現が scripts/compare-build.sh の出力を読む"
# laravel-pest と同じ形: 本物の行の正規表現を使い、コマンドだけを本物の compare-build.sh でフィクスチャのディレクトリを比べる形に替える
build_line=$(grep -E '^laravel::laravel-build::' "$SRC")
COMPARE="$(cd "$(dirname "$SRC")" && pwd)/compare-build.sh"
if [ -n "$build_line" ] && [ -f "$COMPARE" ]; then
  rest=${build_line#*::}; rest=${rest#*::}; rest=${rest#*::}  # グループ・名前・パスを飛ばす
  build_count=${rest%%::*}; rest=${rest#*::}
  build_fail=${rest%%::*}; build_cmd=${rest#*::}
  if [[ $build_cmd == *'bash scripts/compare-build.sh public/build "$d"'* ]]; then ok "本物の laravel-build のコマンドが compare-build.sh で public/build と再ビルドを比べる"
  else ng "本物の laravel-build のコマンドに compare-build.sh public/build \"\$d\" が無い" "$build_cmd"; fi
  mkdir -p "$WORK/build/a/assets" "$WORK/build/b/assets" || exit 1
  printf 'x\n' >"$WORK/build/a/manifest.json"; printf 'y\n' >"$WORK/build/a/assets/app.css"
  cp "$WORK/build/a/manifest.json" "$WORK/build/b/manifest.json"; cp "$WORK/build/a/assets/app.css" "$WORK/build/b/assets/app.css"
  run "$(list build-same "laravel::build::$COMPARE::$build_count::$build_fail::bash '$COMPARE' '$WORK/build/a' '$WORK/build/b'")"
  if [ "$rc" -eq 0 ] && [ "$(json latest.json 'd["suites"][0]["count"]')" = 2 ]; then ok "一致すれば比べたファイルの数（2）を件数にして通過"; else ng "一致したのに通過しないか件数が 2 でない（終了コード $rc）" "$out"; fi
  printf 'z\n' >"$WORK/build/b/assets/app.css"
  run "$(list build-diff "laravel::build::$COMPARE::$build_count::$build_fail::bash '$COMPARE' '$WORK/build/a' '$WORK/build/b'")"
  if [ "$rc" -eq 1 ] && [ "$(json latest.json 'd["suites"][0]["count"]')" = 0 ]; then ok "内容が違えば件数0で失敗"; else ng "内容が違うのに失敗しないか件数が0でない（終了コード $rc）" "$out"; fi
else
  ng "本物の一覧に laravel-build の行が無いか、scripts/compare-build.sh が無い"
fi

echo "== 本物の laravel-larastan のコマンドが検査したファイルを数える"
# 本物のコマンドのうち PHPStan を呼ぶ部分（out=$( と ); rc= のあいだ）だけを、--debug の出力のサンプルを出す cat に替え、
# 数え方（パスの行を数え、raw 形式の違反の行を数えない）と終了コードの受け渡しを本物のコマンドで確かめる
lara_line=$(grep -E '^laravel::laravel-larastan::' "$SRC")
lara_inner=""
if [ -n "$lara_line" ]; then
  rest=${lara_line#*::}; rest=${rest#*::}; rest=${rest#*::}  # グループ・名前・パスを飛ばす
  lara_count=${rest%%::*}; rest=${rest#*::}
  lara_fail=${rest%%::*}; lara_cmd=${rest#*::}
  case "$lara_cmd" in
    'out=$('*'); rc=$?;'*) lara_inner=${lara_cmd#'out=$('}; lara_inner=${lara_inner%%'); rc=$?;'*} ;;
  esac
fi
if [ -n "$lara_inner" ] && [[ $lara_inner == *vendor/bin/phpstan* ]]; then
  mkdir -p "$WORK/larastan" || exit 1
  lara_case() { # lara_case <説明> <サンプルの終了コード> <期待の終了コード> <期待の件数> <サンプルの行…>
    local desc=$1 src_rc=$2 want=$3 cnt=$4 f; shift 4
    f="$WORK/larastan/$pass-$fail.txt"
    printf '%s\n' "$@" >"$f"
    run "$(list "lara-$pass-$fail" "laravel::larastan::$f::$lara_count::$lara_fail::${lara_cmd/"$lara_inner"/cat \'$f\'; (exit $src_rc)}")"
    if [ "$rc" -eq "$want" ] && [ "$(json latest.json 'd["suites"][0]["count"]')" = "$cnt" ]; then ok "$desc"; else ng "$desc（終了コード $rc、期待 $want・件数 $cnt）" "$out"; fi
  }
  lara_case "パスの行を数えて件数3で通過" 0 0 3 'laravel-run: sail' 'Note: Using configuration file /var/www/html/phpstan.neon.' \
    '/var/www/html/app/Models/User.php' '/var/www/html/config/app.php' '/home/runner/work/x/x/routes/web.php' \
    'Running PHPStan\Rules\DeadCode\CallToMethodStatementWithoutImpurePointsRule on the collected data' ' [OK] No errors'
  lara_case "raw 形式の違反の行（パス:行:内容）は数えず、PHPStan の終了コードで失敗" 1 1 2 \
    '/var/www/html/app/U.php' '/var/www/html/app/V.php' '/var/www/html/app/U.php:7:Function u() should return int but returns string.'
  lara_case "パスの行が無ければ件数0で失敗" 0 1 0 'laravel-run: sail' ' [OK] No errors'
else
  ng "本物の一覧に laravel-larastan の行が無いか、コマンドが out=\$(… vendor/bin/phpstan …); rc=\$?; の形でない"
fi

# 「登録したスイートがすべて CI で回る」検査（ExecPlan 004 から。U4 でグループに合わせて作り替えた）は、ワークフローの読み方を
# 1つにするため ExecPlan 006 U5 で scripts/tests/test-ci-coverage.sh（スイート ci-coverage）へ移した。ここでは、その検査が
# harness のグループに登録されていること（上の「本物の一覧」）だけを確かめる

echo "== -I の無い python のスイートを見つける（フィクスチャ）"
pyfx="$WORK/pyfx" && mkdir -p "$pyfx"
printf '%s\n' "read -r -d '' SUITES <<'EOF'" \
  'harness::ok::x::^Ran ([0-9]+)::::python3 -I -m unittest discover -s x' \
  'harness::colon::y::^成功: ([0-9]+) /::::python3 y.py lint' \
  'EOF' >"$pyfx/colon.sh"
if [ "$(py_not_isolated "$pyfx/colon.sh")" = "python3 y.py lint" ]; then ok "件数の正規表現に : がある行でも -I の無い python を見つける"
else ng "件数の正規表現に : がある行の -I の無い python を見逃す" "$(py_not_isolated "$pyfx/colon.sh")"; fi
printf '%s\n' "read -r -d '' SUITES <<'EOF'" 'harness::sh::z::^成功: ([0-9]+) /::::bash z.sh' 'EOF' >"$pyfx/none.sh"
case "$(py_not_isolated "$pyfx/none.sh")" in *"無い"*) ok "python3 のコマンドが0件なら空振りとして報告する" ;; *) ng "python3 のコマンドが0件で空振りを報告しない" ;; esac

echo "== 未登録のテストファイルを見つける（フィクスチャ）"
lk="$WORK/leak"
mkdir -p "$lk/a/tests" "$lk/b/tests" "$lk/c/tests" "$lk/d/tests" "$lk/e/tests"
: >"$lk/a/tests/test-a.sh"; : >"$lk/b/tests/test_b.py"; : >"$lk/c/tests/test-c.sh"; : >"$lk/d/tests/test-d.sh"
# e: コマンドにはディレクトリだけが現れる。test_e.py はそれで登録済み、test-e.sh はファイルの一致が要るので漏れ
: >"$lk/e/tests/test_e.py"; : >"$lk/e/tests/test-e.sh"
# f: 件数の正規表現に : があり、コマンドの最初の語がテストのパス（欄の外し方が崩れると未登録と誤って報告する）
mkdir -p "$lk/f/tests" && : >"$lk/f/tests/test-f.sh"
cat >"$lk/verify.sh" <<'FIXTURE'
read -r -d '' SUITES <<'EOF'
harness::a::a/tests/test-a.sh::^x ([0-9]+)::::bash a/tests/test-a.sh
harness::b::b/tests::^x ([0-9]+)::::python3 -I -m unittest discover -s b/tests -v
harness::d::d/tests/test-d.sh.bak::^x ([0-9]+)::::bash d/tests/test-d.sh.bak
harness::e::e/tests::^x ([0-9]+)::::run-all e/tests
harness::f::f/tests/test-f.sh::^ok: ([0-9]+)::::f/tests/test-f.sh
EOF
echo after
FIXTURE
git -C "$lk" init -q -b main
git -C "$lk" add a b
if [ "$(unregistered_tests "$lk" "$lk/verify.sh" | tr '\n' ' ')" = "c/tests/test-c.sh d/tests/test-d.sh e/tests/test-e.sh " ]; then
  ok "登録の無いテストファイル（未コミット・名前の前方一致だけ・ディレクトリの一致だけの test-*.sh を含む）を見つける"
else
  ng "未登録のテストファイルを見つけられない" "$(unregistered_tests "$lk" "$lk/verify.sh")"
fi
printf 'echo 1\n' >"$lk/broken-verify.sh"
case "$(unregistered_tests "$lk" "$lk/broken-verify.sh")" in *"SUITES を読めない"*) ok "SUITES を読めなければ漏れとして報告する" ;; *) ng "SUITES を読めないのに漏れなしになる" ;; esac
mkdir -p "$WORK/notgit"
case "$(unregistered_tests "$WORK/notgit" "$lk/verify.sh" 2>/dev/null)" in *"列挙できない"*) ok "ファイルを列挙できなければ漏れとして報告する" ;; *) ng "git でないディレクトリで漏れなしになる" ;; esac
mkdir -p "$WORK/notests" && git -C "$WORK/notests" init -q -b main
case "$(unregistered_tests "$WORK/notests" "$lk/verify.sh")" in *"見つからない"*) ok "テストファイルが0件なら漏れとして報告する" ;; *) ng "テストファイルが0件で漏れなしになる" ;; esac


echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

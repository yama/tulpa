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
json() { python3 -c "import json,sys; d=json.load(open(sys.argv[1])); print(eval(sys.argv[2]))" "$repo/.agents/state/verify/$1" "$2"; }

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

echo "== 本物の一覧"
names=$(bash "$SRC" --list)
for want in hooks-block-destructive hooks-conversation-history-guard hooks-entry plans-tests plans-lint verify-self; do
  case "$names" in *"$want"*) ok "登録済み: $want" ;; *) ng "未登録: $want" "$names" ;; esac
done

real_h=$(bash "$SRC" --list --group harness) || ng "本物の一覧の --list --group harness が失敗した" "$real_h"
real_l=$(bash "$SRC" --list --group laravel) || ng "本物の一覧の --list --group laravel が失敗した" "$real_l"
for want in hooks-block-destructive hooks-conversation-history-guard hooks-entry plans-tests plans-lint verify-self merge-pr execplan-run-unit-start execplan-run-required-groups laravel-run-self; do
  if grep -Fxq -- "$want" <<<"$real_h"; then ok "harness のグループ: $want"; else ng "harness のグループに無い: $want" "$real_h"; fi
done
for want in laravel-pest laravel-pint laravel-larastan; do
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
  pest_case "skipped だけなら失敗" 1 0 '  Tests:    1 skipped (0 assertions)'
  pest_case "todos（複数形）があれば失敗" 1 3 '  Tests:    2 todos, 3 passed (3 assertions)'
  pest_case "deprecated と notices は失敗にしない" 0 5 '  Tests:    1 deprecated, 2 notices, 5 passed (8 assertions)'
  pest_case "failed のある集計行でも件数は passed の数（failed は Pest の終了コードで落ちる）" 0 13 '  Tests:    1 failed, 13 passed (14 assertions)'
  pest_case "テスト名の行の Tests: 3 skipped には一致しない" 0 3 '  ✓ it prints Tests: 3 skipped' '   PASS  Tests\Feature\Tests: 3 skipped' '  Tests:    3 passed (3 assertions)'
  pest_case "集計行が無ければ件数0で失敗" 1 0 '  ✓ something passed'
else
  ng "本物の一覧に laravel-pest の行が無い"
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

echo "== 登録したスイートがすべて CI で回る"
# グループごとに回り方を確かめる（ExecPlan 006 U4。ci.yml の厳密な書き方は U5 の ci-coverage が確かめる）:
#   - harness のグループ: すべての pull_request で走るワークフロー（on の pull_request に絞り込みが無い）が、1行の
#     run: bash scripts/verify.sh --group harness を実行する。そのワークフローに if:・continue-on-error・shell:・env:・
#     needs:・working-directory:・VERIFY_SUITES_FILE があれば数えない（ステップやジョブを飛ばす・失敗を通す・別の場所で
#     動かす・一覧を差し替える余地を残さない）。引用符で始まるキー・要素と、同じ行で閉じない引用符の値も数えない（行で読めないため）
#   - laravel のグループ: すべての pull_request で走る ci.yml に --suite <名前> がある（下の ci_uncovered）
#   - どちらのグループにも無いスイート・両方にあるスイートは CI で回らないものとして落とす
# ワークフローは YAML の読み込みに依存を足さず、行で読む。コメント行と、複数行の run（| や >）の中身は構造として読まない
ci_uncovered() { # ci_uncovered <ワークフローの本文> <スイート名…>: CI で回らないスイート名を1行ずつ出す
  # 受け付ける書き方は2つだけ:
  #   - 折り返しの run: 行が「空白 --suite <名前>」だけ
  #   - 1行の run（ExecPlan 006 の書き方の約束）: 「run: bash scripts/verify.sh --suite <名前> …」で、
  #     verify.sh の後ろが --suite <名前> の並びだけ（行末の # 以降のコメントの中の --suite は数えない）
  local wf=$1 n tok='[[:space:]]+--suite[[:space:]]+[A-Za-z0-9_-]+'
  shift
  for n in "$@"; do
    grep -Eq -- "^[[:space:]]+--suite $n\$" <<<"$wf" && continue
    grep -Eq -- "^[[:space:]]*(-[[:space:]]+)?run:[[:space:]]+bash scripts/verify\.sh($tok)*[[:space:]]+--suite[[:space:]]+$n($tok)*[[:space:]]*(#.*)?\$" <<<"$wf" && continue
    printf '%s\n' "$n"
  done
}
read -r -d '' WF_PY <<'PY'
import re, sys

mode, path = sys.argv[1], sys.argv[2]
try:
    with open(path, encoding="utf-8") as f:
        lines = f.read().split("\n")
except OSError as e:
    print(f"読めない: {e}")
    sys.exit(1)


def indent(l):
    return len(l) - len(l.lstrip(" "))


def body(l):  # 行末のコメントを除く
    return re.sub(r"\s+#.*$", "", l).rstrip()


def fail(msg):
    print(msg)
    sys.exit(1)


if any("\t" in l[: indent(l) + 1] for l in lines):
    fail("字下げにタブがある")

# 構造の行（コメント行・空行・複数行のスカラーの中身を除く）。複数行のスカラーの中身は、指示子のある行の字下げ
# （リストの - の位置）より深い行をすべてとする（広く取る。中の run: を構造として数えないため）。キーの無いリストの
# 要素（- | や - >）もブロックスカラーとして扱う
BLOCK = re.compile(r"^\s*(?:-\s+)?(?:[^\s#|>][^:]*:\s*)?[|>][-+0-9]*$")
structural, content, base = [], [], None
for i, l in enumerate(lines):
    if base is not None:
        if l.strip() == "" or indent(l) > base:
            content.append(l)
            continue
        base = None
    if l.strip() == "" or l.lstrip().startswith("#"):
        continue
    structural.append((i, l))
    if BLOCK.match(body(l)):
        base = indent(l)

# on: の pull_request に絞り込みが無い
tops = [k for k, (i, l) in enumerate(structural) if indent(l) == 0]
on_keys = [k for k in tops if re.match(r"""^["']?(on|true|yes|y)["']?\s*:""", body(structural[k][1]), re.I)]
if len(on_keys) != 1 or body(structural[on_keys[0]][1]) != "on:":
    fail("トップレベルの on: がブロックの形で1つでない")
children = []
for i, l in structural[on_keys[0] + 1 :]:
    if indent(l) == 0:
        break
    children.append(l)
if not children:
    fail("on: の下が空")
ci = indent(children[0])
pr = [k for k, l in enumerate(children) if indent(l) == ci and body(l).strip() == "pull_request:"]
if len(pr) != 1:
    fail("on: に pull_request: が無い（または2つある）")
if pr[0] + 1 < len(children) and indent(children[pr[0] + 1]) > ci:
    fail("pull_request に絞り込み（paths・branches・types など）がある")
if mode == "trigger":
    print("OK")
    sys.exit(0)

# harness: 行で読む前提を崩す書き方が無い。引用符で始まるキー・要素（"if": のように BANNED をすり抜ける）と、
# 同じ行で閉じない引用符の値（複数行の引用符スカラーの中に run: の形の行を隠せる）は、読めないものとして落とす
KEYVAL = re.compile(r"^\s*(?:-\s+)?[^\s\"'#][^:]*:\s+([\"'].*)$")
CLOSED = {'"': re.compile(r'^"(?:[^"\\]|\\.)*"'), "'": re.compile(r"^'(?:[^']|'')*'")}
for _, l in structural:
    if re.match(r"^\s*(?:-\s+)?[\"']", l):
        fail("引用符で始まるキーか要素がある")
    m = KEYVAL.match(l.rstrip())
    if m and not CLOSED[m.group(1)[0]].match(m.group(1)):
        fail("同じ行で閉じない引用符の値がある")
# ステップやジョブを飛ばす・失敗を通す・別の場所で動かす・一覧を差し替える書き方が無い（複数行の中身も含めて探す）
BANNED = re.compile(r"^\s*(?:-\s+)?(if|continue-on-error|shell|env|needs|working-directory)\s*:")
for l in [l for _, l in structural] + content:
    m = BANNED.match(l)
    if m:
        fail(f"{m.group(1)}: がある")
    if "VERIFY_SUITES_FILE" in l:
        fail("VERIFY_SUITES_FILE がある")
RUN = re.compile(r"^(\s*(?:-\s+)?)run:\s+bash scripts/verify\.sh --group harness$")
for i, l in structural:
    m = RUN.match(body(l))
    if not m:
        continue
    col = len(m.group(1))
    nxt = next((x for x in lines[i + 1 :] if x.strip() != ""), None)
    if nxt is not None and indent(nxt) > col:
        continue  # 次の行へ続く（複数行の素のスカラー）。|| true などを足せるので数えない
    print("OK")
    sys.exit(0)
fail("1行の run: bash scripts/verify.sh --group harness が無い")
PY
wf_check() { python3 -I -c "$WF_PY" "$@"; } # wf_check <trigger|harness> <ワークフローのファイル>: 満たせば OK を出して 0、違えば理由を出して 1

coverage_gaps() { # coverage_gaps <ワークフローのディレクトリ> [一覧のファイル]: CI で回らないスイートを「名前: 理由」で1行ずつ出す
  local dir=$1 list=${2:-} all h l n f has_h=0 ci_wf=""
  all=$(cd "$(dirname "$SRC")/.." && VERIFY_SUITES_FILE=$list bash "$SRC" --list 2>&1) || { echo "!一覧: --list が失敗した: $all"; return; }
  h=$(cd "$(dirname "$SRC")/.." && VERIFY_SUITES_FILE=$list bash "$SRC" --list --group harness 2>&1) || { echo "!一覧: --list --group harness が失敗した: $h"; return; }
  l=$(cd "$(dirname "$SRC")/.." && VERIFY_SUITES_FILE=$list bash "$SRC" --list --group laravel 2>&1) || { echo "!一覧: --list --group laravel が失敗した: $l"; return; }
  for f in "$dir"/*.yml "$dir"/*.yaml; do
    [ -f "$f" ] || continue
    wf_check harness "$f" >/dev/null && has_h=1
  done
  if [ -f "$dir/ci.yml" ] && wf_check trigger "$dir/ci.yml" >/dev/null; then ci_wf=$(cat "$dir/ci.yml"); fi
  for n in $all; do
    if grep -Fxq -- "$n" <<<"$h" && grep -Fxq -- "$n" <<<"$l"; then echo "$n: 2つのグループにある"
    elif grep -Fxq -- "$n" <<<"$h"; then [ "$has_h" = 1 ] || echo "$n: すべての PR で verify.sh --group harness を回すワークフローが無い"
    elif grep -Fxq -- "$n" <<<"$l"; then [ -z "$(ci_uncovered "$ci_wf" "$n")" ] || echo "$n: すべての PR で走る ci.yml に --suite $n が無い"
    else echo "$n: どのグループにも無い"
    fi
  done
}

echo "-- ci_uncovered（laravel のグループの --suite の数え方。ExecPlan 004 からの検査）"
FX_WF=$'        run: >-\n          bash scripts/verify.sh\n          --suite folded\n      - name: One line\n        run: bash scripts/verify.sh --suite first --suite second # --suite in-comment\n        # --suite commented-out\n        run: echo --suite not-verify'
if [ "$(ci_uncovered "$FX_WF" folded first second)" = "" ]; then ok "折り返しの run と1行の run の --suite を数える（フィクスチャ）"; else ng "指定済みのスイートを CI で回らないと判定した" "$(ci_uncovered "$FX_WF" folded first second)"; fi
if [ "$(ci_uncovered "$FX_WF" in-comment commented-out not-verify absent fold firs)" = $'in-comment\ncommented-out\nnot-verify\nabsent\nfold\nfirs' ]; then ok "コメント・verify.sh 以外・未指定・名前の一部は数えない（フィクスチャ）"; else ng "CI で回らないスイートを見逃した" "$(ci_uncovered "$FX_WF" in-comment commented-out not-verify absent fold firs)"; fi

echo "-- wf_check（harness のグループを回すワークフローの見分け方）"
mkdir -p "$WORK/wf" || exit 1
cat >"$WORK/wf/good.yml" <<'EOF'
name: harness
on:
  pull_request:
  workflow_dispatch:
permissions:
  contents: read
jobs:
  harness:
    runs-on: ubuntu-latest
    steps:
      - name: Configure
        run: |
          git config --global user.name "ci"
      - name: Verify
        run: bash scripts/verify.sh --group harness
EOF
RUNLINE='        run: bash scripts/verify.sh --group harness'
wf_variant() { # wf_variant <名前> <python の文（s が good.yml の本文）>: good.yml を変えたフィクスチャのパスを返す
  python3 -I -c 'import sys; s=open(sys.argv[1],encoding="utf-8").read(); exec(sys.argv[3]); open(sys.argv[2],"w",encoding="utf-8").write(s)' \
    "$WORK/wf/good.yml" "$WORK/wf/$1.yml" "$2" && echo "$WORK/wf/$1.yml"
}
wf_expect() { # wf_expect <説明> <trigger|harness> <ok|ng> <ファイル>
  local desc=$1 mode=$2 want=$3 f=$4 r rc
  if [ -z "$f" ] || [ ! -f "$f" ]; then ng "$desc（フィクスチャを作れない）"; return; fi
  if cmp -s "$f" "$WORK/wf/good.yml" && [ "$f" != "$WORK/wf/good.yml" ]; then ng "$desc（置換が当たらずフィクスチャが good.yml のまま）"; return; fi
  r=$(wf_check "$mode" "$f" 2>&1); rc=$?
  if { [ "$want" = ok ] && [ "$rc" -eq 0 ]; } || { [ "$want" = ng ] && [ "$rc" -eq 1 ] && [ "$r" != OK ]; }; then ok "$desc"; else ng "$desc（rc=$rc、期待 $want）" "$r"; fi
}
wf_expect "すべての PR で --group harness を回す形は数える" harness ok "$WORK/wf/good.yml"
wf_expect "行末のコメントは許す" harness ok "$(wf_variant trailing "s=s.replace('--group harness\n','--group harness # 全部\n')")"
wf_expect "pull_request の paths で絞ると数えない" harness ng "$(wf_variant paths "s=s.replace('  pull_request:\n','  pull_request:\n    paths: [\"app/**\"]\n')")"
wf_expect "pull_request の paths-ignore で絞ると数えない" harness ng "$(wf_variant pathsig "s=s.replace('  pull_request:\n','  pull_request:\n    paths-ignore:\n      - docs/**\n')")"
wf_expect "pull_request の branches で絞ると数えない" harness ng "$(wf_variant branches "s=s.replace('  pull_request:\n','  pull_request:\n    branches: [main]\n')")"
wf_expect "pull_request の types で絞ると数えない" harness ng "$(wf_variant types "s=s.replace('  pull_request:\n','  pull_request:\n    types: [opened]\n')")"
wf_expect "絞り込みの前にコメント行があっても見つける" harness ng "$(wf_variant pathscomment "s=s.replace('  pull_request:\n','  pull_request:\n    # 絞る\n    paths: [x]\n')")"
wf_expect "pull_request が無い（push だけ）と数えない" harness ng "$(wf_variant push "s=s.replace('  pull_request:\n','  push:\n')")"
wf_expect "pull_request_target は数えない" harness ng "$(wf_variant prt "s=s.replace('  pull_request:\n','  pull_request_target:\n')")"
wf_expect "1行の on: [pull_request] は数えない（形を1つに限る）" harness ng "$(wf_variant flowon "s=s.replace('on:\n  pull_request:\n  workflow_dispatch:\n','on: [pull_request]\n')")"
wf_expect "コメントにした run は数えない" harness ng "$(wf_variant commented "s=s.replace('$RUNLINE','        # run: bash scripts/verify.sh --group harness\n        run: echo skip')")"
wf_expect "複数行の run（|）の中は数えない" harness ng "$(wf_variant literal "s=s.replace('$RUNLINE','        run: |\n          bash scripts/verify.sh --group harness')")"
wf_expect "複数行の run の中の run: の形の行も数えない" harness ng "$(wf_variant literalrun "s=s.replace('$RUNLINE','        run: |\n          echo start\n          run: bash scripts/verify.sh --group harness')")"
wf_expect "折り返しの run（>-）は数えない" harness ng "$(wf_variant folded "s=s.replace('$RUNLINE','        run: >-\n          bash scripts/verify.sh\n          --group harness')")"
wf_expect "次の行へ続く素のスカラー（|| true）は数えない" harness ng "$(wf_variant cont "s=s.replace('$RUNLINE','$RUNLINE\n          || true')")"
wf_expect "ステップの if: があると数えない" harness ng "$(wf_variant stepif "s=s.replace('$RUNLINE','        if: false\n$RUNLINE')")"
wf_expect "ジョブの if: があると数えない" harness ng "$(wf_variant jobif "s=s.replace('    runs-on:','    if: false\n    runs-on:')")"
wf_expect "continue-on-error があると数えない" harness ng "$(wf_variant coe "s=s.replace('$RUNLINE','        continue-on-error: true\n$RUNLINE')")"
wf_expect "shell: があると数えない" harness ng "$(wf_variant shell "s=s.replace('$RUNLINE','        shell: sh\n$RUNLINE')")"
wf_expect "env: があると数えない" harness ng "$(wf_variant env "s=s.replace('    runs-on:','    env:\n      FOO: bar\n    runs-on:')")"
wf_expect "VERIFY_SUITES_FILE があると数えない" harness ng "$(wf_variant vsf "s=s.replace('          git config --global user.name \"ci\"','          echo VERIFY_SUITES_FILE=x >>\"\$GITHUB_ENV\"')")"
wf_expect "--group harness に --suite を足すと数えない" harness ng "$(wf_variant plussuite "s=s.replace('--group harness\n','--group harness --suite plans-lint\n')")"
wf_expect "--group laravel は数えない" harness ng "$(wf_variant laravel "s=s.replace('--group harness\n','--group laravel\n')")"
wf_expect "--group を2つ並べると数えない" harness ng "$(wf_variant twogroups "s=s.replace('--group harness\n','--group harness --group laravel\n')")"
wf_expect "verify.sh を直接呼ばない run は数えない" harness ng "$(wf_variant echo "s=s.replace('run: bash scripts/verify.sh --group','run: echo bash scripts/verify.sh --group')")"
wf_expect "行末のコメントの中の --group harness は数えない" harness ng "$(wf_variant incomment "s=s.replace('--group harness\n','--suite plans-lint # --group harness\n')")"
wf_expect "引用符で囲んだ run は数えない（形を1つに限る）" harness ng "$(wf_variant quoted "s=s.replace('run: bash scripts/verify.sh --group harness','run: \"bash scripts/verify.sh --group harness\"')")"
wf_expect "引用符付きのキー \"if\": は数えない" harness ng "$(wf_variant qif "s=s.replace('$RUNLINE','        \"if\": false\n$RUNLINE')")"
wf_expect "引用符付きのキー 'continue-on-error': は数えない" harness ng "$(wf_variant qcoe "s=s.replace('$RUNLINE','        \'continue-on-error\': true\n$RUNLINE')")"
wf_expect "引用符付きのキー \"env\": は数えない" harness ng "$(wf_variant qenv "s=s.replace('    runs-on:','    \"env\":\n      FOO: bar\n    runs-on:')")"
wf_expect "キーの無いリストのブロックスカラー（- |）の中の run: の形の行は数えない" harness ng "$(wf_variant listlit "s=s.replace('$RUNLINE','        with:\n          args:\n            - |\n              run: bash scripts/verify.sh --group harness')")"
wf_expect "キーの無いリストのブロックスカラー（- >）の中の run: の形の行は数えない" harness ng "$(wf_variant listfold "s=s.replace('$RUNLINE','        with:\n          args:\n            - >-\n              run: bash scripts/verify.sh --group harness')")"
wf_expect "複数行の二重引用符スカラーの中の run: の形の行は数えない" harness ng "$(wf_variant dq "s=s.replace('$RUNLINE','        run: \"echo start\n          run: bash scripts/verify.sh --group harness\n          done\"\n$RUNLINE')")"
wf_expect "複数行の一重引用符スカラーの中の run: の形の行は数えない" harness ng "$(wf_variant sq "s=s.replace('$RUNLINE','        run: \'echo start\n          run: bash scripts/verify.sh --group harness\n          done\'\n$RUNLINE')")"
wf_expect "needs: があると数えない" harness ng "$(wf_variant needs "s=s.replace('    runs-on:','    needs: setup\n    runs-on:')")"
wf_expect "working-directory: があると数えない" harness ng "$(wf_variant wd "s=s.replace('$RUNLINE','        working-directory: docs\n$RUNLINE')")"
wf_expect "同じ行で閉じた引用符の値（with の python-version: \"3.12\"）は許す" harness ok "$(wf_variant qclosed "s=s.replace('      - name: Verify\n','      - name: Setup\n        with:\n          python-version: \"3.12\"\n          note: \'it\'\'s # ok\'\n      - name: Verify\n')")"
wf_expect "絞り込みの無いワークフローは trigger を満たす" trigger ok "$WORK/wf/good.yml"
wf_expect "paths で絞ったワークフローは trigger を満たさない" trigger ng "$WORK/wf/paths.yml"

echo "-- coverage_gaps（作り替えの前の検査が落としたものを、作り替えた後も落とす）"
mkdir -p "$WORK/cov" || exit 1
NL=$'\n'
cov_dir() { # cov_dir <名前> <harness.yml の元> <ci.yml の本文>: フィクスチャのワークフローのディレクトリを作ってパスを返す
  local d="$WORK/cov/$1"; mkdir -p "$d" && cp "$2" "$d/harness.yml" && printf '%s\n' "$3" >"$d/ci.yml" && echo "$d"
}
CI_OK=$'name: ci\non:\n  pull_request:\njobs:\n  pest:\n    name: pest\n    steps:\n      - name: Verify\n        run: bash scripts/verify.sh --suite lx'
CI_PATHS=${CI_OK/pull_request:/pull_request:${NL}    paths: [app\/**]}
COV_LIST=$(list cov 'harness::hx::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh' 'laravel::lx::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh')
COV_LIST2=$(list cov2 'harness::hx::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh' 'laravel::lx::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh' 'laravel::ly::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh')
cov_expect() { # cov_expect <説明> <期待（名前の一覧。1行ずつ）> <ディレクトリ> <一覧>
  local desc=$1 want=$2 got
  got=$(coverage_gaps "$3" "$4" | sed 's/:.*//')
  if [ "$got" = "$want" ]; then ok "$desc"; else ng "$desc（期待「$want」）" "$(coverage_gaps "$3" "$4")"; fi
}
cov_expect "--group harness のワークフローと ci.yml の --suite で全部回る" "" "$(cov_dir ok "$WORK/wf/good.yml" "$CI_OK")" "$COV_LIST"
cov_expect "laravel のスイートが ci.yml に無い" ly "$(cov_dir missing "$WORK/wf/good.yml" "$CI_OK")" "$COV_LIST2"
cov_expect "laravel のスイートが ci.yml のコメントにだけある" ly "$(cov_dir comment "$WORK/wf/good.yml" "${CI_OK}${NL}        # run: bash scripts/verify.sh --suite ly")" "$COV_LIST2"
cov_expect "laravel のスイートが ci.yml の行末のコメントにだけある" ly "$(cov_dir tail "$WORK/wf/good.yml" "${CI_OK} # --suite ly")" "$COV_LIST2"
cov_expect "laravel のスイートが ci.yml の verify.sh 以外の run にある" ly "$(cov_dir notverify "$WORK/wf/good.yml" "${CI_OK}${NL}        run: echo --suite ly")" "$COV_LIST2"
cov_expect "laravel のスイートの名前の一部だけが ci.yml にある" ly "$(cov_dir prefix "$WORK/wf/good.yml" "${CI_OK/--suite lx/--suite lx --suite l}")" "$COV_LIST2"
d=$(cov_dir other "$WORK/wf/good.yml" "$CI_OK") && printf '%s\n' "$(cat "$WORK/wf/good.yml")" '      - name: Extra' '        run: bash scripts/verify.sh --suite ly' >"$d/extra.yml"
cov_expect "laravel のスイートが ci.yml 以外のワークフローにだけある" ly "$d" "$COV_LIST2"
cov_expect "ci.yml を paths で絞ると laravel のスイートは回らない" lx "$(cov_dir cipaths "$WORK/wf/good.yml" "$CI_PATHS")" "$COV_LIST"
d=$(cov_dir noci "$WORK/wf/good.yml" "") && rm -f "${d:?}/ci.yml"
cov_expect "ci.yml が無いと laravel のスイートは回らない" lx "$d" "$COV_LIST"
cov_expect "--group harness のワークフローを paths で絞ると harness のスイートは回らない" hx "$(cov_dir hpaths "$WORK/wf/paths.yml" "$CI_OK")" "$COV_LIST"
cov_expect "--group harness が if: 付きなら harness のスイートは回らない" hx "$(cov_dir hif "$WORK/wf/stepif.yml" "$CI_OK")" "$COV_LIST"
cov_expect "--group harness がコメントにだけあると harness のスイートは回らない" hx "$(cov_dir hcomment "$WORK/wf/commented.yml" "$CI_OK")" "$COV_LIST"
cov_expect "--group harness が複数行の run の中にだけあると harness のスイートは回らない" hx "$(cov_dir hblock "$WORK/wf/literal.yml" "$CI_OK")" "$COV_LIST"
cov_expect "harness のスイートを --suite で並べただけでは回らない（--group harness が要る）" hx "$(cov_dir hsuite "$WORK/wf/laravel.yml" "${CI_OK}${NL}        run: bash scripts/verify.sh --suite hx")" "$COV_LIST"
cov_expect "どのグループにも属さないスイートがあれば一覧を読めず落とす" "!一覧" "$(cov_dir nogroup "$WORK/wf/good.yml" "$CI_OK")" "$(list covng '::hz::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh' 'laravel::lx::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh')"

echo "-- 本物のワークフローと一覧"
real_gaps=$(coverage_gaps "$(dirname "$SRC")/../.github/workflows")
total=0
for n in $names; do
  total=$((total + 1))
  g=$(grep -E -- "^$n: " <<<"$real_gaps")
  if [ -z "$g" ]; then ok "CI で回る: $n"; else ng "CI で回らない: $g"; fi
done
case "$real_gaps" in '!'*) ng "本物の一覧を読めない" "$real_gaps" ;; esac
if [ "$total" -ge 13 ]; then ok "本物の一覧の $total 本すべてを検査した"; else ng "本物の一覧が $total 本（13本以上のはず）"; fi
if wf_check harness "$(dirname "$SRC")/../.github/workflows/harness.yml" >/dev/null; then ok "harness.yml がすべての PR で --group harness を回す"; else ng "harness.yml が --group harness を回す形でない" "$(wf_check harness "$(dirname "$SRC")/../.github/workflows/harness.yml")"; fi
if ! wf_check harness "$(dirname "$SRC")/../.github/workflows/claude_hooks.yml" >/dev/null; then ok "paths で絞った claude_hooks.yml は数えない"; else ng "claude_hooks.yml を --group harness のワークフローと数えた"; fi

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

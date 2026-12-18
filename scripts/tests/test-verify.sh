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
L_PASS='ok::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh'
L_PASS2='ok2::fx/pass.sh::^成功: ([0-9]+) /::::bash fx/pass.sh'
L_FAIL='broken::fx/fail.sh::^成功: ([0-9]+) /::::bash fx/fail.sh'
L_ZERO='empty::fx/zero.sh::^成功: ([0-9]+) /::::bash fx/zero.sh'
L_NOCOUNT='nocount::fx/nocount.sh::^成功: ([0-9]+) /::::bash fx/nocount.sh'
L_MISSING='gone::fx/absent.sh::^成功: ([0-9]+) /::::bash fx/absent.sh'
L_SKIP='skips::fx/skipped.sh::^Ran ([0-9]+) tests? in::^(OK|FAILED) \(.*skipped=::bash fx/skipped.sh'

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

echo "== スイートが作業ツリーや HEAD を変えたら失敗"
printf '%s\n' 'echo changed >>fx/pass.sh' 'echo "成功: 1 / 失敗: 0"' >"$repo/fx/mutate.sh"
printf '%s\n' 'git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= commit -q --allow-empty -m moved' 'echo "成功: 1 / 失敗: 0"' >"$repo/fx/move.sh"
git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= add fx/mutate.sh fx/move.sh
git -C "$repo" -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= commit -qm mutators
run "$(list mut 'mut::fx/mutate.sh::^成功: ([0-9]+) /::::bash fx/mutate.sh')"; expect_rc "作業ツリーを変えるスイート" 1 "作業ツリーが変わった"
if [ "$(json latest.json 'd["dirty"]')" = True ] && [ "$(json latest.json 'd["ok"]')" = False ]; then ok "変わったら dirty: true・ok: false"; else ng "変化の記録"; fi
git -C "$repo" checkout -q -- fx/pass.sh
run "$(list mv 'mv::fx/move.sh::^成功: ([0-9]+) /::::bash fx/move.sh')"; expect_rc "HEAD を動かすスイート" 1 "HEAD か作業ツリーが変わった"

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

echo "== 本物の laravel-pest の正規表現が Pest の集計行を正しく読む"
# 本物の一覧の laravel-pest の行から件数と失敗にする出力の正規表現を取り、コマンドだけを集計行のサンプルを出す cat に替えて
# verify.sh で読ませる（件数の取り出しと失敗の判定を verify.sh の実装そのもので確かめる）
pest_line=$(grep -E '^laravel-pest::' "$SRC")
if [ -n "$pest_line" ]; then
  rest=${pest_line#*::}; rest=${rest#*::}
  pest_count=${rest%%::*}; rest=${rest#*::}
  pest_fail=${rest%%::*}
  mkdir -p "$WORK/pest" || exit 1
  pest_case() { # pest_case <説明> <期待の終了コード> <期待の件数> <サンプルの行…>
    local desc=$1 want=$2 cnt=$3 f; shift 3
    f="$WORK/pest/$pass-$fail.txt"
    printf '%s\n' "$@" >"$f"
    run "$(list "pest-$pass-$fail" "pest::$f::$pest_count::$pest_fail::cat '$f'")"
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
pint_line=$(grep -E '^laravel-pint::' "$SRC")
if [ -n "$pint_line" ]; then
  rest=${pint_line#*::}; rest=${rest#*::}
  pint_count=${rest%%::*}; rest=${rest#*::}
  pint_fail=${rest%%::*}
  mkdir -p "$WORK/pint" || exit 1
  pint_case() { # pint_case <説明> <期待の終了コード> <期待の件数> <サンプルの行…>
    local desc=$1 want=$2 cnt=$3 f; shift 3
    f="$WORK/pint/$pass-$fail.txt"
    printf '%s\n' "$@" >"$f"
    run "$(list "pint-$pass-$fail" "pint::$f::$pint_count::$pint_fail::cat '$f'")"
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
lara_line=$(grep -E '^laravel-larastan::' "$SRC")
lara_inner=""
if [ -n "$lara_line" ]; then
  rest=${lara_line#*::}; rest=${rest#*::}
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
    run "$(list "lara-$pass-$fail" "larastan::$f::$lara_count::$lara_fail::${lara_cmd/"$lara_inner"/cat \'$f\'; (exit $src_rc)}")"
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
# どのワークフローかの verify.sh の呼び出しに --suite <名前> があるか。受け付ける書き方は2つだけ:
#   - 折り返しの run（harness.yml）: 行が「空白 --suite <名前>」だけ
#   - 1行の run（ci.yml。ExecPlan 006 の書き方の約束）: 「run: bash scripts/verify.sh --suite <名前> …」で、
#     verify.sh の後ろが --suite <名前> の並びだけ（行末の # 以降のコメントの中の --suite は数えない）
ci_uncovered() { # ci_uncovered <ワークフローの本文> <スイート名…>: CI で回らないスイート名を1行ずつ出す
  local wf=$1 n tok='[[:space:]]+--suite[[:space:]]+[A-Za-z0-9_-]+'
  shift
  for n in "$@"; do
    grep -Eq -- "^[[:space:]]+--suite $n\$" <<<"$wf" && continue
    grep -Eq -- "^[[:space:]]*(-[[:space:]]+)?run:[[:space:]]+bash scripts/verify\.sh($tok)*[[:space:]]+--suite[[:space:]]+$n($tok)*[[:space:]]*(#.*)?\$" <<<"$wf" && continue
    printf '%s\n' "$n"
  done
}
FX_WF=$'        run: >-\n          bash scripts/verify.sh\n          --suite folded\n      - name: One line\n        run: bash scripts/verify.sh --suite first --suite second # --suite in-comment\n        # --suite commented-out\n        run: echo --suite not-verify'
if [ "$(ci_uncovered "$FX_WF" folded first second)" = "" ]; then ok "折り返しの run と1行の run の --suite を数える（フィクスチャ）"; else ng "指定済みのスイートを CI で回らないと判定した" "$(ci_uncovered "$FX_WF" folded first second)"; fi
if [ "$(ci_uncovered "$FX_WF" in-comment commented-out not-verify absent fold firs)" = $'in-comment\ncommented-out\nnot-verify\nabsent\nfold\nfirs' ]; then ok "コメント・verify.sh 以外・未指定・名前の一部は数えない（フィクスチャ）"; else ng "CI で回らないスイートを見逃した" "$(ci_uncovered "$FX_WF" in-comment commented-out not-verify absent fold firs)"; fi
wf=$(cat "$(dirname "$SRC")"/../.github/workflows/*.yml)
total=0
for n in $names; do
  total=$((total + 1))
  if [ -z "$(ci_uncovered "$wf" "$n")" ]; then ok "CI で回る: $n"; else ng "どのワークフローも --suite $n を指定していない"; fi
done
if [ "$total" -ge 10 ]; then ok "本物の一覧の $total 本すべてを検査した"; else ng "本物の一覧が $total 本（10本以上のはず）"; fi

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

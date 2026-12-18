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

# ---- 本物の一覧と CI の検査に使う関数（フィクスチャでも同じ関数を試す） ----

suite_lines() { # suite_lines <verify.sh> → SUITES のヒアドキュメントの行（空行・コメントを除く）
  sed -n "/^read -r -d '' SUITES <<'EOF'\$/,/^EOF\$/p" "$1" | sed '1d;$d' | grep -v -e '^[[:space:]]*$' -e '^#' || true
}

unregistered_tests() { # unregistered_tests <ルート> <verify.sh> → どのスイートのコマンドからも呼ばれないテストファイル
  # テストファイルは tests/ の下の test-*.sh・test_*.py（未コミットのものも含む）。コマンドにファイルが
  # 語として現れれば登録済みと見なす。ディレクトリ（unittest discover -s）の一致で登録済みと見なすのは
  # test_*.py だけ。他の形式（test-*.sh など）はディレクトリを渡しても走らないので、ファイルの一致を要る。
  # SUITES もテストファイルも読めなければ、漏れとして報告する（読めないのを漏れなしにしない）
  local root=$1 vf=$2 tokens files f
  tokens=$(suite_lines "$vf" | sed 's/^\([^:]*::\)\{4\}//' | tr -s '[:space:]' '\n')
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

ci_suites() { # ci_suites <ワークフローのディレクトリ> → 「すべての pull_request で走るワークフロー」が --suite で回すスイート名
  # pull_request に子のキー（paths・paths-ignore・branches・branches-ignore・types など）が1つでもあれば絞り込みありと見なし、数えない。
  # 読めない形の on: も数えない（漏れを通すより、検査を落として書き方を直させる）
  # ジョブ・ステップの if: は見ない。--suite を回すジョブ・ステップには if: を付けない
  # 隔離モード（-I）で起動する（.claude/rules/hooks.md）。ルートの偽の re.py などで「漏れなし」に偽れないため
  python3 -I - "$1" <<'PY'
import os, re, sys
d = sys.argv[1]
PR = r'''(?:pull_request|"pull_request"|'pull_request')'''

def strip_comment(s):
    if s.lstrip().startswith('#'):
        return ''
    return re.sub(r'\s+#.*$', '', s)

def indent(s):
    return len(s) - len(s.lstrip(' '))

def unfiltered_pr(lines):
    for i, raw in enumerate(lines):
        m = re.match(r'''^(?:on|"on"|'on'):(.*)$''', raw)
        if m:
            break
    else:
        return False
    inline = strip_comment(m.group(1)).strip()
    if inline:
        if re.fullmatch(PR, inline):
            return True
        fm = re.fullmatch(r'\[(.*)\]', inline)
        return bool(fm) and any(re.fullmatch(PR, x.strip()) for x in fm.group(1).split(','))
    block = []
    for raw in lines[i + 1:]:
        s = strip_comment(raw)
        if not s.strip():
            continue
        if not s[0].isspace():
            break
        block.append(s)
    if not block:
        return False
    base = indent(block[0])
    for k, s in enumerate(block):
        if indent(s) != base:
            continue
        body = s.strip()
        if re.fullmatch(r'-\s+' + PR, body):
            return True
        mm = re.fullmatch(PR + r'\s*:\s*(.*)', body)
        if mm:
            if mm.group(1).strip() not in ('', '{}', 'null', '~'):
                return False
            return not (k + 1 < len(block) and indent(block[k + 1]) > base)
    return False

for name in sorted(os.listdir(d)):
    if not name.endswith(('.yml', '.yaml')):
        continue
    with open(os.path.join(d, name), encoding='utf-8') as f:
        lines = f.read().splitlines()
    if not unfiltered_pr(lines):
        continue
    for line in lines:
        for s in re.findall(r'(?:^|\s)--suite\s+([A-Za-z0-9_.-]+)', strip_comment(line)):
            print(s)
PY
}

ci_missing() { # ci_missing <ワークフローのディレクトリ> <スイート名…> → 絞り込みの無いワークフローで回らないスイート名
  local dir=$1 got n; shift
  got=$(ci_suites "$dir") || { echo "（$dir のワークフローを読めない）"; return; }
  for n in "$@"; do
    grep -Fxq -- "$n" <<<"$got" || echo "$n"
  done
}

echo "== 本物の一覧"
# 期待する一覧は手で持つ（verify.sh から写すと常に一致して検査にならない）。スイートを足したらここにも足す
EXPECTED_SUITES="hooks-block-destructive hooks-conversation-history-guard hooks-entry plans-tests plans-lint verify-self merge-pr execplan-run-unit-start"
names=$(bash "$SRC" --list)
if [ "$(printf '%s\n' $names | sort)" = "$(printf '%s\n' $EXPECTED_SUITES | sort)" ]; then
  ok "verify.sh --list が期待する一覧と一致する（$(printf '%s\n' $names | wc -l) 件）"
else
  ng "verify.sh --list が期待する一覧と違う" "$(diff <(printf '%s\n' $EXPECTED_SUITES | sort) <(printf '%s\n' $names | sort))"
fi
if [ "$(suite_lines "$SRC" | sed 's/::.*//')" = "$names" ]; then ok "SUITES の行を読める（--list と同じ名前）"; else ng "SUITES の行を読めない" "$(suite_lines "$SRC")"; fi
# スイートのコマンドの python は隔離モード（-I）で起動する（.claude/rules/hooks.md）。外しても他のスイートは落ちないので、ここで固定する
suite_cmds=$(suite_lines "$SRC" | sed 's/^\([^:]*::\)\{4\}//')
py_cmds=$(grep -E '^python3([[:space:]]|$)' <<<"$suite_cmds" || true)
py_bad=$(grep -vE '^python3 -I ' <<<"$py_cmds" || true)
if [ -z "$py_cmds" ]; then ng "SUITES に python3 で始まるコマンドが無い（検査が空振りする）" "$suite_cmds"
elif [ -n "$py_bad" ]; then ng "SUITES の python3 のコマンドに -I が無い" "$py_bad"
else ok "SUITES の python3 のコマンドはすべて python3 -I で始まる（$(wc -l <<<"$py_cmds") 件）"; fi
ROOT_DIR=$(cd "$(dirname "$SRC")/.." && pwd)
leaked=$(unregistered_tests "$ROOT_DIR" "$SRC")
if [ -z "$leaked" ]; then ok "リポジトリのテストファイルはすべてスイートから呼ばれる"; else ng "どのスイートからも呼ばれないテストファイルがある" "$leaked"; fi

echo "== 未登録のテストファイルを見つける（フィクスチャ）"
lk="$WORK/leak"
mkdir -p "$lk/a/tests" "$lk/b/tests" "$lk/c/tests" "$lk/d/tests" "$lk/e/tests"
: >"$lk/a/tests/test-a.sh"; : >"$lk/b/tests/test_b.py"; : >"$lk/c/tests/test-c.sh"; : >"$lk/d/tests/test-d.sh"
# e: コマンドにはディレクトリだけが現れる。test_e.py はそれで登録済み、test-e.sh はファイルの一致が要るので漏れ
: >"$lk/e/tests/test_e.py"; : >"$lk/e/tests/test-e.sh"
cat >"$lk/verify.sh" <<'FIXTURE'
read -r -d '' SUITES <<'EOF'
a::a/tests/test-a.sh::^x ([0-9]+)::::bash a/tests/test-a.sh
b::b/tests::^x ([0-9]+)::::python3 -I -m unittest discover -s b/tests -v
d::d/tests/test-d.sh.bak::^x ([0-9]+)::::bash d/tests/test-d.sh.bak
e::e/tests::^x ([0-9]+)::::run-all e/tests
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

echo "== 絞り込みのあるワークフローだけで回るスイートを見つける（フィクスチャ）"
wfd="$WORK/workflows"
mkdir -p "$wfd"
wf_case() { # wf_case <ファイル名> <on: の部分> <スイート名>
  printf '%s\n' "name: x" "$2" "jobs:" "  j:" "    runs-on: ubuntu-latest" "    steps:" "      - run: >-" \
    "          bash scripts/verify.sh" "          --suite $3" >"$wfd/$1"
}
wf_case paths.yml        $'on:\n  pull_request:\n    paths:\n      - "src/**"'          s-paths
wf_case ignore.yml       $'on:\n  pull_request:\n    paths-ignore:\n      - "docs/**"'   s-ignore
wf_case branches.yml     $'on:\n  pull_request:\n    branches: [main]'                    s-branches
wf_case types.yml        $'on:\n  pull_request:\n    types: [opened]'                     s-types
wf_case push.yml         $'on:\n  push:\n  workflow_dispatch:'                            s-push
wf_case target.yml       $'on:\n  pull_request_target:'                                   s-target
wf_case all.yml          $'on:\n  pull_request:\n  workflow_dispatch:'                    s-all
wf_case comment.yml      $'on:\n  pull_request: # すべて\n  push:\n    branches: [main]' s-comment
wf_case scalar.yaml      'on: pull_request'                                               s-scalar
wf_case flow.yml         'on: [push, pull_request]'                                       s-flow
wf_case seq.yml          $'"on":\n  - push\n  - pull_request'                             s-seq
wf_case both-f.yml       $'on:\n  pull_request:\n    paths: ["x"]'                         s-both
wf_case both-u.yml       $'on:\n  pull_request:'                                           s-both
printf '%s\n' "name: c" "on:" "  pull_request:" "# --suite s-commented" "jobs: {}" >"$wfd/commented.yml"
got=$(ci_missing "$wfd" s-paths s-ignore s-branches s-types s-push s-target s-all s-comment s-scalar s-flow s-seq s-both s-commented s-none | tr '\n' ' ')
want="s-paths s-ignore s-branches s-types s-push s-target s-commented s-none "
if [ "$got" = "$want" ]; then ok "絞り込み付き・PR 以外・コメントの中だけのスイートを漏れとして返す"; else ng "CI の漏れの判定が違う" "得た: $got"$'\n'"期待: $want"; fi

echo "== 登録したスイートがすべて、すべての PR で走るワークフローで回る"
missing=$(ci_missing "$ROOT_DIR/.github/workflows" $names)
for n in $names; do
  if grep -Fxq -- "$n" <<<"$missing"; then ng "絞り込みの無い pull_request のワークフローが --suite $n を回さない"; else ok "CI で回る: $n"; fi
done
case "$missing" in *"読めない"*) ng "$missing" ;; esac

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

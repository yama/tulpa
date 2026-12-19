#!/usr/bin/env bash
# 検証の共通入口。ローカルと CI の両方がこれを呼ぶ（ExecPlan 004 U1。グループは ExecPlan 006 U4）
#
#   bash scripts/verify.sh                       # 登録された全スイート（全グループ）
#   bash scripts/verify.sh --group harness       # グループの全スイート（複数指定可。--suite と併用できない）
#   bash scripts/verify.sh --suite plans-lint    # 一部だけ（複数指定可）
#   bash scripts/verify.sh --list [--group 名前]  # 登録されたスイートの名前（--group でそのグループに絞る）
#
# スイートごとに成否・検査件数・所要時間を表示し、1つでも失敗・欠落・0件があれば非ゼロで終わる。
# 結果は HEAD の SHA と未コミット変更の有無（dirty）とともに書く。全スイートの実行は .agents/state/verify/<SHA>.json と
# latest.json に、--group でのグループの実行は latest-groups.json に、--suite での一部の実行は latest-partial.json に
# だけ書く（一部の結果で全体の記録を上書きしないため）。記録の groups は、実行したグループ（全スイートなら全グループ、
# --suite なら空）。complete: true は全スイートの実行だけ。グループの実行を単位の完了の根拠にできるのは、
# .agents/skills/execplan-run/required-groups.sh がそのグループで足りると判定した単位だけ（execplan-run の手順 3 の 5）。
# dirty: true の結果と、--suite の一部の実行の結果は、単位の完了の根拠にしない。スイートの実行中に HEAD か作業ツリーが
# 変わったら dirty: true にして失敗にする。
#
# 終了コード: 0 全部通過 / 1 失敗・欠落・0件がある / 2 使い方の誤り（一覧の誤りを含む）
#
# スイートの一覧は下の SUITES に持つ。後続の ExecPlan が行を足す。
# 環境変数 VERIFY_SUITES_FILE で別のファイルに差し替えられる（verify.sh 自身のテスト用）。
# 1行1スイートで、`グループ::名前::存在を確かめるパス::件数を取り出す正規表現::失敗にする正規表現::コマンド`。
#   - グループは SUITE_GROUPS のどれか1つ（harness: Sail 不要 / laravel: Sail か CI のランナーが要る）。空・未知の名前、
#     同じ名前のスイートを2つのグループに置くことは一覧の誤り（終了コード 2）
#   - 件数の正規表現は ERE で、最初の括弧が件数。出力の最後に一致した行を使う。取り出せないか0なら失敗
#   - 失敗にする正規表現は、出力のどこかに一致したら失敗（空なら使わない）。例: unittest のスキップ
#   - 存在を確かめるパスが無ければ「欠落」で失敗（登録したのに実行ファイルが無い）
#   - コマンドはリポジトリのルートで bash -c で実行する
#   - 空行と # で始まる行は飛ばす

set -uo pipefail

ROOT=$(git rev-parse --show-toplevel 2>/dev/null) || { echo "verify.sh: git リポジトリの中で実行する" >&2; exit 2; }
cd "$ROOT" || exit 2

# 知っているグループ（この順で記録の groups に書く）
SUITE_GROUPS=(harness laravel)

read -r -d '' SUITES <<'EOF'
harness::hooks-block-destructive::.claude/scripts/tests/test-block-destructive.sh::^成功: ([0-9]+) /::::bash .claude/scripts/tests/test-block-destructive.sh
harness::hooks-conversation-history-guard::.claude/scripts/tests/test-conversation-history-guard.sh::^成功: ([0-9]+) /::::bash .claude/scripts/tests/test-conversation-history-guard.sh
harness::hooks-entry::.claude/scripts/tests/test-hook-entry.sh::^成功: ([0-9]+) /::::bash .claude/scripts/tests/test-hook-entry.sh
harness::plans-tests::.agents/scripts/tests::^Ran ([0-9]+) tests? in::^(OK|FAILED) \(.*skipped=::python3 -I -m unittest discover -s .agents/scripts/tests -v
harness::plans-lint::.agents/scripts/plans.py::^問題なし（([0-9]+) 件の ExecPlan を検査）::::python3 -I .agents/scripts/plans.py lint
harness::verify-self::scripts/tests/test-verify.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-verify.sh
harness::merge-pr::scripts/tests/test-merge-pr.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-merge-pr.sh
harness::execplan-run-unit-start::.agents/skills/execplan-run/tests/test-unit-start.sh::^成功: ([0-9]+) /::::bash .agents/skills/execplan-run/tests/test-unit-start.sh
harness::execplan-run-required-groups::.agents/skills/execplan-run/tests/test-required-groups.sh::^成功: ([0-9]+) /::::bash .agents/skills/execplan-run/tests/test-required-groups.sh
harness::laravel-run-self::scripts/tests/test-laravel-run.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-laravel-run.sh
harness::ci-coverage::scripts/tests/test-ci-coverage.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-ci-coverage.sh
harness::compare-build-self::scripts/tests/test-compare-build.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-compare-build.sh
harness::sail-worktree-init-self::scripts/tests/test-sail-worktree-init.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-sail-worktree-init.sh
laravel::laravel-pest::vendor/bin/pest::^[[:space:]]*Tests:[[:space:]].*[^0-9]([0-9]+) passed::^[[:space:]]*Tests:.*[0-9]+ (skipped|incomplete|risky|todos?|warnings?)::bash scripts/laravel-run.sh vendor/bin/pest --colors=never
# laravel-arch: Pest Architecture Testing（tests/Arch。phpunit.xml の Arch のテストスイート。既定の実行の Unit・Feature には
# 含めない）。件数と失敗にする出力は laravel-pest と同じ（scripts/tests/test-verify.sh が一致を確かめる）
laravel::laravel-arch::tests/Arch::^[[:space:]]*Tests:[[:space:]].*[^0-9]([0-9]+) passed::^[[:space:]]*Tests:.*[0-9]+ (skipped|incomplete|risky|todos?|warnings?)::bash scripts/laravel-run.sh vendor/bin/pest --colors=never --testsuite Arch
laravel::laravel-pint::vendor/bin/pint::^[[:space:]]*PASS[[:space:]]+\.+[[:space:]]+([0-9]+) files?[[:space:]]*$::::bash scripts/laravel-run.sh vendor/bin/pint --test --no-ansi
# laravel-larastan: PHPStan は検査したファイルの数を出さないので、--debug が1行ずつ出す検査したファイルのパス（/ で始まり .php で
# 終わる行。raw 形式の違反の行は「パス:行:内容」なので数えない）を数え、終了コードは PHPStan のものを返す
laravel::laravel-larastan::vendor/bin/phpstan::^検査したファイル: ([0-9]+) 件$::::out=$(bash scripts/laravel-run.sh vendor/bin/phpstan analyse --debug --no-progress --no-ansi --memory-limit=1G --error-format=raw 2>&1); rc=$?; printf '%s\n' "$out"; printf '検査したファイル: %s 件\n' "$(grep -cE '^/.+\.php$' <<<"$out")"; exit "$rc"
# laravel-build: 生成物 public/build がソースからの再ビルドと一致するか。Node のメジャー版が .nvmrc と同じことを確かめ、
# npm ci の後に一時ディレクトリへ再ビルドし（マニフェストの中身は出力先で変わらない）、scripts/compare-build.sh で比べる。
# 件数は比べたファイルの数。Sail の中（ローカル）かランナーの上（CI）で、ビルドから比較までを1つのシェルで行う
laravel::laravel-build::package-lock.json::^比べたファイル: ([0-9]+) 件$::::bash scripts/laravel-run.sh bash -c 'set -uo pipefail; want=$(cat .nvmrc) || exit 1; got=$(node -p process.versions.node) || exit 1; [ "${got%%.*}" = "$want" ] || { echo "Node のメジャー版 ${got%%.*} が .nvmrc の $want と違う"; exit 1; }; npm ci --no-audit --no-fund || exit 1; d=$(mktemp -d) || exit 1; trap "rm -rf \"\$d\"" EXIT; npm run build -- --outDir "$d" --emptyOutDir || exit 1; bash scripts/compare-build.sh public/build "$d"'
# laravel-browser: Pest Browser Testing（tests/Browser。phpunit.xml の Browser のテストスイート）。件数と失敗にする出力は
# laravel-pest と同じ。先に、package-lock.json の Playwright に合う Chromium（画面なしの版）を入れる（入っていれば何もしない）。
# 入れる先は、ローカルでは Sail のコンテナから見た作業ツリーの .playwright-browsers（compose.yaml の
# PLAYWRIGHT_BROWSERS_PATH。.gitignore の対象）、CI ではランナーの既定の場所。ホストでは実行しない。
# package.json の playwright は ~1.65 に留める: 1.66.0 から run-server が標準入力を読み始め、閉じた標準入力で起動する
# pest-plugin-browser 4.3.1 からだと起動の直後に終了する（5 系は PHP 8.4 以上が要る）
laravel::laravel-browser::tests/Browser::^[[:space:]]*Tests:[[:space:]].*[^0-9]([0-9]+) passed::^[[:space:]]*Tests:.*[0-9]+ (skipped|incomplete|risky|todos?|warnings?)::bash scripts/laravel-run.sh bash -c 'npx --no-install playwright install --only-shell chromium && exec vendor/bin/pest --colors=never --testsuite Browser'
EOF

if [ -n "${VERIFY_SUITES_FILE:-}" ]; then
  [ -f "$VERIFY_SUITES_FILE" ] || { echo "verify.sh: VERIFY_SUITES_FILE が無い: $VERIFY_SUITES_FILE" >&2; exit 2; }
  SUITES=$(cat "$VERIFY_SUITES_FILE")
fi

is_group() { local g; for g in "${SUITE_GROUPS[@]}"; do [ "$g" = "$1" ] && return 0; done; return 1; }

names=() groups_of=() paths=() counts=() fails=() cmds=()
while IFS= read -r line; do
  case "$line" in ''|'#'*) continue ;; esac
  [[ $line == *::*::*::*::*::* ]] || { echo "verify.sh: スイートの行の形が違う（区切り :: が5つ要る。先頭はグループ）: $line" >&2; exit 2; }
  rest=$line
  g=${rest%%::*}; rest=${rest#*::}
  n=${rest%%::*}; rest=${rest#*::}
  p=${rest%%::*}; rest=${rest#*::}
  c=${rest%%::*}; rest=${rest#*::}
  f=${rest%%::*}; rest=${rest#*::}
  if [ -z "$n" ] || [ -z "$p" ] || [ -z "$c" ] || [ -z "$rest" ]; then
    echo "verify.sh: スイートの行の形が違う: $line" >&2; exit 2
  fi
  [ -n "$g" ] || { echo "verify.sh: スイート $n がどのグループにも属していない（行の先頭に ${SUITE_GROUPS[*]} のどれかを書く）" >&2; exit 2; }
  is_group "$g" || { echo "verify.sh: スイート $n のグループ $g は知らない（知っているのは ${SUITE_GROUPS[*]}）" >&2; exit 2; }
  for i in "${!names[@]}"; do
    [ "${names[$i]}" = "$n" ] || continue
    if [ "${groups_of[$i]}" != "$g" ]; then
      echo "verify.sh: スイート $n が2つのグループ（${groups_of[$i]} と $g）に属している" >&2; exit 2
    fi
    echo "verify.sh: スイートの名前が重複している: $n" >&2; exit 2
  done
  names+=("$n") groups_of+=("$g") paths+=("$p") counts+=("$c") fails+=("$f") cmds+=("$rest")
done <<<"$SUITES"
[ "${#names[@]}" -gt 0 ] || { echo "verify.sh: スイートが1つも登録されていない" >&2; exit 2; }

selected=() sel_groups=() list=0
while [ $# -gt 0 ]; do
  case "$1" in
    --suite)
      [ $# -ge 2 ] || { echo "verify.sh: --suite に名前が要る" >&2; exit 2; }
      found=0
      for n in ${names[@]+"${names[@]}"}; do [ "$n" = "$2" ] && found=1; done
      [ "$found" = 1 ] || { echo "verify.sh: 登録されていないスイート: $2（--list で一覧）" >&2; exit 2; }
      selected+=("$2"); shift 2 ;;
    --group)
      [ $# -ge 2 ] || { echo "verify.sh: --group に名前が要る（${SUITE_GROUPS[*]}）" >&2; exit 2; }
      is_group "$2" || { echo "verify.sh: 知らないグループ: $2（知っているのは ${SUITE_GROUPS[*]}）" >&2; exit 2; }
      sel_groups+=("$2"); shift 2 ;;
    --list) list=1; shift ;;
    -h|--help) sed -n '2,29p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "verify.sh: 知らない引数: $1" >&2; exit 2 ;;
  esac
done
if [ "${#selected[@]}" -gt 0 ] && [ "${#sel_groups[@]}" -gt 0 ]; then
  echo "verify.sh: --group と --suite は一緒に使えない（グループの実行と一部の実行は記録の書き先が違う）" >&2; exit 2
fi
if [ "$list" = 1 ] && [ "${#selected[@]}" -gt 0 ]; then
  echo "verify.sh: --list と --suite は一緒に使えない（絞るなら --group）" >&2; exit 2
fi

in_sel_groups() { # 引数のグループが --group で選ばれたか（選ばれていなければ偽）
  local g; for g in ${sel_groups[@]+"${sel_groups[@]}"}; do [ "$g" = "$1" ] && return 0; done
  return 1
}
# 記録に書くグループ（SUITE_GROUPS の順・重複なし）: 全スイートなら全部、--group なら選んだもの、--suite なら空
run_groups=()
for g in "${SUITE_GROUPS[@]}"; do
  if [ "${#selected[@]}" -eq 0 ] && { [ "${#sel_groups[@]}" -eq 0 ] || in_sel_groups "$g"; }; then run_groups+=("$g"); fi
done
group_mode=0; [ "${#sel_groups[@]}" -gt 0 ] && group_mode=1

if [ "$list" = 1 ]; then
  for i in "${!names[@]}"; do
    if [ "$group_mode" = 0 ] || in_sel_groups "${groups_of[$i]}"; then printf '%s\n' "${names[$i]}"; fi
  done
  exit 0
fi
if [ "$group_mode" = 1 ]; then
  for g in "${run_groups[@]}"; do
    has=0
    for i in "${!names[@]}"; do [ "${groups_of[$i]}" = "$g" ] && has=1; done
    [ "$has" = 1 ] || { echo "verify.sh: グループ $g にスイートが1つも無い" >&2; exit 2; }
  done
fi

is_selected() { # is_selected <番号>
  if [ "$group_mode" = 1 ]; then in_sel_groups "${groups_of[$1]}"; return; fi
  [ "${#selected[@]}" -eq 0 ] && return 0
  local s; for s in "${selected[@]}"; do [ "$s" = "${names[$1]}" ] && return 0; done
  return 1
}

git rev-parse -q --verify HEAD >/dev/null 2>&1 || { echo "verify.sh: HEAD のコミットが無い" >&2; exit 2; }
tree_state() { # HEAD と作業ツリーの状態（1行目が HEAD の SHA）。git が失敗したら止める（失敗を dirty: false と取り違えないため）
  local head st
  head=$(git rev-parse HEAD) || return 1
  st=$(git status --porcelain=v1 -z | od -An -c) || return 1
  printf '%s\n%s' "$head" "$st"
}
# 記録する SHA と dirty は、開始時の1回の観測（before）から取る。別々に読むと、そのあいだに HEAD が動いたとき
# 検証したのと違うコミットの記録になる。観測の後に HEAD が動けば、終わりの比較（after）で dirty: true の失敗になる
before=$(tree_state) || { echo "verify.sh: git status が失敗した" >&2; exit 2; }
sha=${before%%$'\n'*}
case "$before" in *$'\n'*) st=${before#*$'\n'} ;; *) st="" ;; esac
[ -n "$sha" ] || { echo "verify.sh: HEAD のコミットが無い" >&2; exit 2; }
if [ -n "$st" ]; then dirty=true; else dirty=false; fi

state_dir=.agents/state/verify
mkdir -p "$state_dir"
tmp=$(mktemp -d) || exit 2
trap 'rm -rf "$tmp"' EXIT
results="$tmp/results.tsv"
: >"$results"

overall=0
for i in "${!names[@]}"; do
  n=${names[$i]}
  is_selected "$i" || continue
  log="$tmp/$n.log"
  start=$(date +%s.%N)
  status=pass count=0 reason=""
  if [ ! -e "${paths[$i]}" ]; then
    status=missing reason="${paths[$i]} が無い"
  else
    bash -c "${cmds[$i]}" >"$log" 2>&1 </dev/null
    rc=$?
    m=$(grep -aE -- "${counts[$i]}" "$log" | tail -n 1)
    re=${counts[$i]}
    if [ -n "$m" ] && [[ $m =~ $re ]] && [ -n "${BASH_REMATCH[1]:-}" ]; then
      count=${BASH_REMATCH[1]}
    fi
    case "$count" in ''|*[!0-9]*) count=0 ;; esac
    if [ "$rc" -ne 0 ]; then
      status=fail reason="終了コード $rc"
    elif [ -n "${fails[$i]}" ] && grep -aEq -- "${fails[$i]}" "$log"; then
      status=fail reason="失敗にする出力（${fails[$i]}）がある"
    elif [ "$count" -eq 0 ]; then
      status=fail reason="検査件数が0か取り出せない"
    fi
  fi
  secs=$(awk -v s="$start" -v e="$(date +%s.%N)" 'BEGIN{printf "%.1f", e-s}')
  if [ "$status" = pass ]; then
    printf 'PASS  %-34s %6s 件  %6ss\n' "$n" "$count" "$secs"
  else
    overall=1
    printf 'FAIL  %-34s %6s 件  %6ss  %s: %s\n' "$n" "$count" "$secs" "$status" "$reason"
    if [ -f "$log" ]; then
      echo "----- $n の出力（最後の30行） -----"
      tail -n 30 "$log"
      echo "-----"
    fi
  fi
  printf '%s\t%s\t%s\t%s\t%s\n' "$n" "$status" "$count" "$secs" "$reason" >>"$results"
done

after=$(tree_state) || { echo "verify.sh: git status が失敗した" >&2; exit 2; }
if [ "$after" != "$before" ]; then
  overall=1 dirty=true
  echo "FAIL  スイートの実行中に HEAD か作業ツリーが変わった（この結果は根拠にならない）"
fi
if [ "${#selected[@]}" -eq 0 ] && [ "$group_mode" = 0 ]; then complete=true; else complete=false; fi
if [ "$complete" = true ]; then kind=all; elif [ "$group_mode" = 1 ]; then kind=groups; else kind=partial; fi

# **記録は隔離モード（-I）で書く。** `python3 -` は作業ディレクトリ（ここではリポジトリの
# ルート）を sys.path の先頭に置き、PYTHONPATH も読む。ルートに偽の `json.py` を置くと
# 標準ライブラリより先に読まれ、失敗した結果を「全スイート通過」の記録に書き換えられる
python3 -I - "$results" "$state_dir" "$sha" "$dirty" "$overall" "$complete" "$kind" "${run_groups[*]}" ${selected[@]+"${selected[@]}"} <<'PY' || { echo "verify.sh: 結果の記録に失敗した" >&2; exit 1; }
import json, os, sys, datetime
results, state_dir, sha, dirty, overall, complete, kind, groups = sys.argv[1:9]
selected = sys.argv[9:]
suites = []
with open(results, encoding="utf-8") as f:
    for line in f:
        name, status, count, secs, reason = line.rstrip("\n").split("\t")
        suites.append({"name": name, "status": status, "count": int(count), "seconds": float(secs), "reason": reason})
record = {
    "sha": sha,
    "dirty": dirty == "true",
    "ok": overall == "0",
    "complete": complete == "true",
    "selected": selected,
    "groups": groups.split(),
    "finished_at": datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds"),
    "suites": suites,
}
text = json.dumps(record, ensure_ascii=False, indent=2) + "\n"
names = {"all": (f"{sha}.json", "latest.json"), "groups": ("latest-groups.json",), "partial": ("latest-partial.json",)}[kind]
for name in names:
    tmp = os.path.join(state_dir, f"{name}.{os.getpid()}.tmp")
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(tmp, os.path.join(state_dir, name))
PY

if [ "$overall" -eq 0 ] && [ "$complete" = true ]; then
  echo "全スイート通過（$sha, dirty: $dirty）"
elif [ "$overall" -eq 0 ] && [ "$kind" = groups ]; then
  echo "グループ ${run_groups[*]} の全スイートが通過（グループの実行。complete: false。$sha, dirty: $dirty）"
elif [ "$overall" -eq 0 ]; then
  echo "選んだスイートが通過（一部の実行。単位の完了の根拠にしない。$sha, dirty: $dirty）"
else
  echo "失敗したスイートがある（$sha, dirty: $dirty）" >&2
fi
exit "$overall"

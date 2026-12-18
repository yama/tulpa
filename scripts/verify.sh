#!/usr/bin/env bash
# 検証の共通入口。ローカルと CI の両方がこれを呼ぶ（ExecPlan 004 U1）
#
#   bash scripts/verify.sh                       # 登録された全スイート
#   bash scripts/verify.sh --suite plans-lint    # 一部だけ（複数指定可）
#   bash scripts/verify.sh --list                # 登録されたスイートの名前
#
# スイートごとに成否・検査件数・所要時間を表示し、1つでも失敗・欠落・0件があれば非ゼロで終わる。
# 結果は HEAD の SHA と未コミット変更の有無（dirty）とともに書く。全スイートの実行は .agents/state/verify/<SHA>.json と
# latest.json に、--suite での一部の実行は latest-partial.json にだけ書く（一部の結果で全体の記録を上書きしないため）。
# dirty: true の結果と、一部の実行の結果は、単位の完了の根拠にしない。スイートの実行中に HEAD か作業ツリーが
# 変わったら dirty: true にして失敗にする。
#
# 終了コード: 0 全部通過 / 1 失敗・欠落・0件がある / 2 使い方の誤り
#
# スイートの一覧は下の SUITES に持つ。後続の ExecPlan が行を足す。
# 環境変数 VERIFY_SUITES_FILE で別のファイルに差し替えられる（verify.sh 自身のテスト用）。
# 1行1スイートで、`名前::存在を確かめるパス::件数を取り出す正規表現::失敗にする正規表現::コマンド`。
#   - 件数の正規表現は ERE で、最初の括弧が件数。出力の最後に一致した行を使う。取り出せないか0なら失敗
#   - 失敗にする正規表現は、出力のどこかに一致したら失敗（空なら使わない）。例: unittest のスキップ
#   - 存在を確かめるパスが無ければ「欠落」で失敗（登録したのに実行ファイルが無い）
#   - コマンドはリポジトリのルートで bash -c で実行する
#   - 空行と # で始まる行は飛ばす

set -uo pipefail

ROOT=$(git rev-parse --show-toplevel 2>/dev/null) || { echo "verify.sh: git リポジトリの中で実行する" >&2; exit 2; }
cd "$ROOT" || exit 2

read -r -d '' SUITES <<'EOF'
hooks-block-destructive::.claude/scripts/tests/test-block-destructive.sh::^成功: ([0-9]+) /::::bash .claude/scripts/tests/test-block-destructive.sh
hooks-conversation-history-guard::.claude/scripts/tests/test-conversation-history-guard.sh::^成功: ([0-9]+) /::::bash .claude/scripts/tests/test-conversation-history-guard.sh
hooks-entry::.claude/scripts/tests/test-hook-entry.sh::^成功: ([0-9]+) /::::bash .claude/scripts/tests/test-hook-entry.sh
plans-tests::.agents/scripts/tests::^Ran ([0-9]+) tests? in::^(OK|FAILED) \(.*skipped=::python3 -m unittest discover -s .agents/scripts/tests -v
plans-lint::.agents/scripts/plans.py::^問題なし（([0-9]+) 件の ExecPlan を検査）::::python3 .agents/scripts/plans.py lint
verify-self::scripts/tests/test-verify.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-verify.sh
merge-pr::scripts/tests/test-merge-pr.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-merge-pr.sh
execplan-run-unit-start::.agents/skills/execplan-run/tests/test-unit-start.sh::^成功: ([0-9]+) /::::bash .agents/skills/execplan-run/tests/test-unit-start.sh
laravel-run-self::scripts/tests/test-laravel-run.sh::^成功: ([0-9]+) /::::bash scripts/tests/test-laravel-run.sh
laravel-pest::vendor/bin/pest::^[[:space:]]*Tests:[[:space:]].*[^0-9]([0-9]+) passed::^[[:space:]]*Tests:.*[0-9]+ (skipped|incomplete|risky|todos?|warnings?)::bash scripts/laravel-run.sh vendor/bin/pest --colors=never
laravel-pint::vendor/bin/pint::^[[:space:]]*PASS[[:space:]]+\.+[[:space:]]+([0-9]+) files?[[:space:]]*$::::bash scripts/laravel-run.sh vendor/bin/pint --test --no-ansi
# laravel-larastan: PHPStan は検査したファイルの数を出さないので、--debug が1行ずつ出す検査したファイルのパス（/ で始まり .php で
# 終わる行。raw 形式の違反の行は「パス:行:内容」なので数えない）を数え、終了コードは PHPStan のものを返す
laravel-larastan::vendor/bin/phpstan::^検査したファイル: ([0-9]+) 件$::::out=$(bash scripts/laravel-run.sh vendor/bin/phpstan analyse --debug --no-progress --no-ansi --memory-limit=1G --error-format=raw 2>&1); rc=$?; printf '%s\n' "$out"; printf '検査したファイル: %s 件\n' "$(grep -cE '^/.+\.php$' <<<"$out")"; exit "$rc"
EOF

if [ -n "${VERIFY_SUITES_FILE:-}" ]; then
  [ -f "$VERIFY_SUITES_FILE" ] || { echo "verify.sh: VERIFY_SUITES_FILE が無い: $VERIFY_SUITES_FILE" >&2; exit 2; }
  SUITES=$(cat "$VERIFY_SUITES_FILE")
fi

names=() paths=() counts=() fails=() cmds=()
while IFS= read -r line; do
  case "$line" in ''|'#'*) continue ;; esac
  [[ $line == *::*::*::*::* ]] || { echo "verify.sh: スイートの行の形が違う（区切り :: が4つ要る）: $line" >&2; exit 2; }
  rest=$line
  n=${rest%%::*}; rest=${rest#*::}
  p=${rest%%::*}; rest=${rest#*::}
  c=${rest%%::*}; rest=${rest#*::}
  f=${rest%%::*}; rest=${rest#*::}
  if [ -z "$n" ] || [ -z "$p" ] || [ -z "$c" ] || [ -z "$rest" ]; then
    echo "verify.sh: スイートの行の形が違う: $line" >&2; exit 2
  fi
  for existing in ${names[@]+"${names[@]}"}; do
    [ "$existing" = "$n" ] && { echo "verify.sh: スイートの名前が重複している: $n" >&2; exit 2; }
  done
  names+=("$n") paths+=("$p") counts+=("$c") fails+=("$f") cmds+=("$rest")
done <<<"$SUITES"
[ "${#names[@]}" -gt 0 ] || { echo "verify.sh: スイートが1つも登録されていない" >&2; exit 2; }

selected=()
while [ $# -gt 0 ]; do
  case "$1" in
    --suite)
      [ $# -ge 2 ] || { echo "verify.sh: --suite に名前が要る" >&2; exit 2; }
      found=0
      for n in ${names[@]+"${names[@]}"}; do [ "$n" = "$2" ] && found=1; done
      [ "$found" = 1 ] || { echo "verify.sh: 登録されていないスイート: $2（--list で一覧）" >&2; exit 2; }
      selected+=("$2"); shift 2 ;;
    --list) printf '%s\n' "${names[@]}"; exit 0 ;;
    -h|--help) sed -n '2,21p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "verify.sh: 知らない引数: $1" >&2; exit 2 ;;
  esac
done

is_selected() {
  [ "${#selected[@]}" -eq 0 ] && return 0
  local s; for s in "${selected[@]}"; do [ "$s" = "$1" ] && return 0; done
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
  is_selected "$n" || continue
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
if [ "${#selected[@]}" -eq 0 ]; then complete=true; else complete=false; fi

# **記録は隔離モード（-I）で書く。** `python3 -` は作業ディレクトリ（ここではリポジトリの
# ルート）を sys.path の先頭に置き、PYTHONPATH も読む。ルートに偽の `json.py` を置くと
# 標準ライブラリより先に読まれ、失敗した結果を「全スイート通過」の記録に書き換えられる
python3 -I - "$results" "$state_dir" "$sha" "$dirty" "$overall" "$complete" ${selected[@]+"${selected[@]}"} <<'PY' || { echo "verify.sh: 結果の記録に失敗した" >&2; exit 1; }
import json, os, sys, datetime
results, state_dir, sha, dirty, overall, complete = sys.argv[1:7]
selected = sys.argv[7:]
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
    "finished_at": datetime.datetime.now(datetime.timezone.utc).isoformat(timespec="seconds"),
    "suites": suites,
}
text = json.dumps(record, ensure_ascii=False, indent=2) + "\n"
names = (f"{sha}.json", "latest.json") if complete == "true" else ("latest-partial.json",)
for name in names:
    tmp = os.path.join(state_dir, f"{name}.{os.getpid()}.tmp")
    with open(tmp, "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(tmp, os.path.join(state_dir, name))
PY

if [ "$overall" -eq 0 ] && [ "$complete" = true ]; then
  echo "全スイート通過（$sha, dirty: $dirty）"
elif [ "$overall" -eq 0 ]; then
  echo "選んだスイートが通過（一部の実行。単位の完了の根拠にしない。$sha, dirty: $dirty）"
else
  echo "失敗したスイートがある（$sha, dirty: $dirty）" >&2
fi
exit "$overall"

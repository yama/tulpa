#!/usr/bin/env bash
# .agents/skills/execplan-run/unit-start.sh のテスト（ExecPlan 004 U5）
#
# 一時 Git リポジトリ（bare の origin と、その clone）のフィクスチャで、単位の開始コミットが
# 「Plan of Work」U5 の手順 3 の定義どおりになることを確かめる。
#
#   bash .agents/skills/execplan-run/tests/test-unit-start.sh

set -uo pipefail

SRC=$(cd "$(dirname "$0")/.." && pwd)/unit-start.sh
[ -f "$SRC" ] || { echo "unit-start.sh が無い: $SRC" >&2; exit 1; }

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
ng() { fail=$((fail + 1)); echo "  NG   $1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
# 手元の設定（署名・フック・既定のブランチ名）に左右されないようにする
G=(git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= -c init.defaultBranch=main)
PLAN=.agents/plans/plan-009-test.md

repo=""
new_repo() { # new_repo <名前>: main に ExecPlan（U1〜U4 が未完了）と src/a.txt を置き、origin へ push して clone する
  local d="$WORK/$1"
  "${G[@]}" init -q --bare "$d/origin.git"
  "${G[@]}" init -q "$d/repo"
  repo="$d/repo"
  mkdir -p "$repo/.agents/plans" "$repo/src"
  cat >"$repo/$PLAN" <<'EOF'
# テスト用の ExecPlan

Status: todo

## Progress

- [ ] U1: 一
- [ ] U2: 二
- [ ] U3: 三
- [ ] U4: 四

## Validation and Acceptance

- [U1] 一
- [U2] 二
EOF
  printf 'a1\na2\na3\n' >"$repo/src/a.txt"
  gc add -A
  gc commit -qm base
  gc remote add origin "$d/origin.git"
  gc push -q origin main
  gc fetch -q origin
}
gc() { "${G[@]}" -C "$repo" "$@"; }
commit_all() { gc add -A; gc commit -qm "$1"; gc rev-parse HEAD; }
mark() { # mark <n>: U<n> を [x] にする
  sed -i "s/^- \[ \] U$1: \(.*\)/- [x] U$1: （2026-12-18 10:00 JST）\1 を終えた/" "$repo/$PLAN"
}
set_status() { sed -i "s/^Status: .*/Status: $1/" "$repo/$PLAN"; }
main_commit() { # main_commit <ファイル> <内容>: origin/main を進める（main で commit して push し、元のブランチへ戻る）
  local back
  back=$(gc rev-parse --abbrev-ref HEAD)
  gc checkout -q main
  printf '%s\n' "$2" >"$repo/$1"
  gc add -A; gc commit -qm "main: $1"
  gc push -q origin main
  gc checkout -q "$back"
  gc fetch -q origin
}
run() { # run [引数…] → $out・$err・$rc（作業ディレクトリはフィクスチャのリポジトリ）
  out=$(cd "$repo" && bash "$SRC" "$@" 2>"$WORK/err") ; rc=$?
  err=$(cat "$WORK/err")
}
expect_sha() { # expect_sha <説明> <期待する SHA> <単位番号>
  run "$PLAN" "$3"
  if [ "$rc" -eq 0 ] && [ "$out" = "$2" ]; then ok "$1"; else ng "$1" "rc=$rc 期待=$2 実際=$out $err"; fi
}

echo "== U1: このブランチの最初のコミット（着手のコミット）"
new_repo u1
gc checkout -q -b plan/009-test
set_status in_progress; START=$(commit_all "着手")
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
expect_sha "U1 は着手のコミット" "$START" 1
expect_sha "U を付けた単位番号でも同じ" "$START" U1
# 短い名前 origin/main のローカルブランチを紛れ込ませても、refs/remotes/origin/main を使う
gc branch origin/main "$START" 2>/dev/null
expect_sha "ローカルブランチ origin/main に取り違えない" "$START" 1
# 着手の直後（実装の前）でも求まる
gc checkout -q -b plan/009-only "$START"
expect_sha "着手のコミットだけのときも着手のコミット" "$START" 1
gc checkout -q plan/009-test

echo "== 中断前に実装をコミットしてから再開した単位: 直前の単位の Progress のコミット"
mark 1; C1=$(commit_all "U1 の Progress")
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装（中断前）" >/dev/null
set_status paused; commit_all "中断" >/dev/null
set_status in_progress; commit_all "再開" >/dev/null
echo more >>"$repo/src/u2.txt"; commit_all "U2 の実装（再開後）" >/dev/null
expect_sha "再開した U2 は U1 の Progress のコミット" "$C1" 2
files=$(gc diff --name-only "$C1..HEAD")
case "$files" in *src/u2.txt*) ok "中断前にコミットした実装がレビューの差分に入る" ;; *) ng "中断前の実装が差分に無い" "$files" ;; esac

echo "== 直前の単位の行に後から書き足した場合: 最初に [x] にしたコミットのまま"
mark 2; C2=$(commit_all "U2 の Progress")
sed -i 's/^\(- \[x\] U2: .*\)$/\1。理由を後から書き足した/' "$repo/$PLAN"; commit_all "U2 の行に書き足す" >/dev/null
echo impl >"$repo/src/u3.txt"; commit_all "U3 の実装" >/dev/null
expect_sha "U3 は U2 を最初に [x] にしたコミット" "$C2" 3
expect_sha "U2 は変わらず U1 の Progress のコミット" "$C1" 2

echo "== 境目で origin/main をマージした後の単位（衝突なし）: そのマージコミット"
new_repo merge
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; commit_all "U1 の Progress" >/dev/null
main_commit src/main-only.txt "main の変更"
gc merge -q --no-edit origin/main
M=$(gc rev-parse HEAD)
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
expect_sha "U2 は境目のマージコミット" "$M" 2
files=$(gc diff --name-only "$M..HEAD")
case "$files" in *src/main-only.txt*) ng "main の変更がレビューの差分に入った" "$files" ;; *) ok "main の変更がレビューの差分に入らない" ;; esac
case "$files" in *src/u2.txt*) ok "U2 の実装はレビューの差分に入る" ;; *) ng "U2 の実装が差分に無い" "$files" ;; esac
run --cc "$PLAN" 2
if [ "$rc" -eq 0 ] && [ -z "$out" ]; then ok "衝突の無いマージは --cc に何も出さない"; else ng "衝突の無いマージで --cc が何か出した" "rc=$rc $out $err"; fi

echo "== 境目で origin/main をマージし、衝突を解いた後の単位: マージコミットと git show --cc"
new_repo conflict
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
printf 'a1\nbranch\na3\n' >"$repo/src/a.txt"; commit_all "U1 の実装" >/dev/null
mark 1; commit_all "U1 の Progress" >/dev/null
main_commit src/a.txt $'a1\nmain\na3'
gc merge -q --no-edit origin/main >/dev/null 2>&1 && ng "フィクスチャが衝突しなかった"
printf 'a1\nbranch-and-main-resolved\na3\n' >"$repo/src/a.txt"
gc add -A; gc commit -qm "origin/main をマージ（衝突を解いた）" --no-edit
MC=$(gc rev-parse HEAD)
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
expect_sha "U2 は衝突を解いたマージコミット" "$MC" 2
run --cc "$PLAN" 2
if [ "$rc" -eq 0 ] && printf '%s\n' "$out" | grep -q '^diff --cc src/a.txt' && printf '%s\n' "$out" | grep -q 'branch-and-main-resolved' \
  && printf '%s\n' "$out" | grep -q "^commit $MC"; then
  ok "--cc が衝突を解いた箇所（git show --cc）を出す"
else
  ng "--cc に衝突の解決が出ない" "rc=$rc $out $err"
fi
files=$(gc diff "$MC..HEAD")
case "$files" in *branch-and-main-resolved*) ng "解いた変更が ..HEAD の差分に出た（フィクスチャの前提が崩れた）" ;; *) ok "解いた変更は ..HEAD の差分に出ない（--cc で渡す理由）" ;; esac
# 次の単位では、前の境目のマージは基点より前なので --cc に出ない
mark 2; C2=$(commit_all "U2 の Progress")
echo impl >"$repo/src/u3.txt"; commit_all "U3 の実装" >/dev/null
expect_sha "U3 は U2 の Progress のコミット" "$C2" 3
run --cc "$PLAN" 3
if [ "$rc" -eq 0 ] && [ -z "$out" ]; then ok "前の単位の境目のマージは次の単位の --cc に出ない"; else ng "前の境目のマージが --cc に出た" "$out"; fi

echo "== PR 分割の2本目の最初の単位: 直前の単位の [x] が main 側にあってもブランチの最初のコミット"
new_repo split
gc checkout -q -b plan/009-test-pr1
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; commit_all "U1 の Progress" >/dev/null
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
mark 2; set_status paused; commit_all "U2 の Progress と PR 分割の区切り" >/dev/null
gc checkout -q main
gc merge -q --no-ff --no-edit plan/009-test-pr1
gc push -q origin main
gc fetch -q origin
gc checkout -q -b plan/009-test-pr2 origin/main
set_status in_progress; B2=$(commit_all "再開（PR2）")
echo impl >"$repo/src/u3.txt"; commit_all "U3 の実装" >/dev/null
expect_sha "PR2 の最初の単位 U3 は PR2 のブランチの最初のコミット" "$B2" 3
files=$(gc diff --name-only "$B2..HEAD")
case "$files" in *src/u1.txt*|*src/u2.txt*) ng "PR1 の変更が差分に入った" "$files" ;; *) ok "PR1 の変更はレビューの差分に入らない" ;; esac

echo "== 単位の途中の origin/main のマージは止める"
new_repo midunit
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
mark 1; commit_all "U1 の Progress" >/dev/null
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
main_commit src/main-only.txt "main の変更"
gc merge -q --no-edit origin/main
run "$PLAN" 2
if [ "$rc" -eq 1 ] && [ -z "$out" ] && printf '%s\n' "$err" | grep -q '単位の途中'; then ok "実装の後のマージで終了コード 1"; else ng "単位の途中のマージを止めない" "rc=$rc out=$out $err"; fi
# 中断・再開のように ExecPlan だけを変えたコミットの後のマージは境目として扱う
new_repo planonly
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
mark 1; commit_all "U1 の Progress" >/dev/null
set_status paused; commit_all "中断" >/dev/null
main_commit src/main-only.txt "main の変更"
gc merge -q --no-edit origin/main
M=$(gc rev-parse HEAD)
expect_sha "ExecPlan だけを変えたコミットの後のマージは境目" "$M" 2

echo "== 使い方の誤りと求められない場合"
run; [ "$rc" -eq 2 ] && ok "引数なしは終了コード 2" || ng "引数なしで rc=$rc"
run "$PLAN" 0; [ "$rc" -eq 2 ] && ok "単位番号 0 は終了コード 2" || ng "単位番号 0 で rc=$rc"
run "$PLAN" x; [ "$rc" -eq 2 ] && ok "数でない単位番号は終了コード 2" || ng "数でない単位番号で rc=$rc"
run "$PLAN" 9; [ "$rc" -eq 1 ] && [ -z "$out" ] && ok "Progress に無い単位は終了コード 1" || ng "Progress に無い単位で rc=$rc out=$out"
run .agents/plans/plan-999-none.md 1; [ "$rc" -eq 1 ] && [ -z "$out" ] && ok "無い ExecPlan は終了コード 1" || ng "無い ExecPlan で rc=$rc"
gc checkout -q main
run "$PLAN" 1; [ "$rc" -eq 1 ] && [ -z "$out" ] && ok "origin/main に無いコミットが無ければ終了コード 1" || ng "ブランチのコミットが無いのに rc=$rc out=$out"
gc update-ref -d refs/remotes/origin/main
run "$PLAN" 1; [ "$rc" -eq 1 ] && printf '%s\n' "$err" | grep -q 'git fetch' && ok "refs/remotes/origin/main が無ければ終了コード 1" || ng "origin/main が無いのに rc=$rc $err"

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

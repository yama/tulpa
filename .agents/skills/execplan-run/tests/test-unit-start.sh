#!/usr/bin/env bash
# .agents/skills/execplan-run/unit-start.sh のテスト（ExecPlan 004 U5）
#
# 一時 Git リポジトリ（bare の origin と、その clone）のフィクスチャで、単位の開始コミットが
# 「Plan of Work」U5 の手順 3 の定義どおりになることを確かめる。
#
#   bash .agents/skills/execplan-run/tests/test-unit-start.sh

set -uo pipefail
# pipefail の下では、出力をパイプで grep -q へ渡さない。grep が一致で先に終わると前段が SIGPIPE（141）を受け、判定が反転する。ヒアストリングで渡す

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
expect_skip_stop() { # expect_skip_stop <説明> <単位番号> [メッセージに含まれるべき文字列…]: 飛ばした単位へ戻る範囲で止まる
  local name=$1 u=$2 want; shift 2
  run "$PLAN" "$u"
  if ! { [ "$rc" -eq 1 ] && [ -z "$out" ] && grep -q -- '飛ばした単位' <<<"$err"; }; then ng "$name" "rc=$rc out=$out $err"; return; fi
  for want in "$@"; do
    case "$err" in *"$want"*) ;; *) ng "$name（メッセージに「$want」が無い）" "$err"; return ;; esac
  done
  ok "$name"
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
run "$PLAN" 2
if [ "$rc" -eq 1 ] && [ -z "$out" ] && grep -q -- '既に \[x\]' <<<"$err"; then ok "HEAD で [x] の単位（U2）を指定すると終了コード 1"; else ng "[x] の単位で止まらない" "rc=$rc out=$out $err"; fi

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
if [ "$rc" -eq 0 ] && grep -q -- '^diff --cc src/a.txt' <<<"$out" && grep -q -- 'branch-and-main-resolved' <<<"$out" \
  && grep -q -- "^commit $MC" <<<"$out"; then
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

echo "== 片親と同じ内容で衝突を解いたマージも --cc に出す（git show --remerge-diff）"
for side in ours theirs; do
  new_repo "conflict-$side"
  gc checkout -q -b plan/009-test
  set_status in_progress; commit_all "着手" >/dev/null
  printf 'a1\nbranch\na3\n' >"$repo/src/a.txt"; commit_all "U1 の実装" >/dev/null
  mark 1; commit_all "U1 の Progress" >/dev/null
  main_commit src/a.txt $'a1\nmain\na3'
  gc merge -q --no-edit origin/main >/dev/null 2>&1 && ng "フィクスチャが衝突しなかった（$side）"
  gc checkout -q "--$side" -- src/a.txt
  gc add -A; gc commit -qm "origin/main をマージ（$side で解いた）" --no-edit
  MC=$(gc rev-parse HEAD)
  cc=$(gc show --cc --format= "$MC")
  case "$cc" in *"diff --cc"*) ng "（前提）$side で解いたのに git show --cc に差分が出た" ;; *) ok "（前提）$side で解くと git show --cc に差分が出ない" ;; esac
  run --cc "$PLAN" 2
  if [ "$rc" -eq 0 ] && grep -q -- "^commit $MC" <<<"$out" && grep -q -- 'remerge-diff' <<<"$out" \
    && grep -q -- '^diff --git a/src/a.txt' <<<"$out" && grep -q -- '^-<<<<<<<' <<<"$out"; then
    ok "--cc が $side で解いた衝突を出す"
  else
    ng "--cc に $side で解いた衝突が出ない" "rc=$rc $out $err"
  fi
done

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
if [ "$rc" -eq 1 ] && [ -z "$out" ] && grep -q -- '単位の途中' <<<"$err"; then ok "実装の後のマージで終了コード 1"; else ng "単位の途中のマージを止めない" "rc=$rc out=$out $err"; fi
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

echo "== U1 でも着手の後の origin/main のマージを開始にする"
new_repo u1merge
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
main_commit src/main-only.txt "main の変更"
gc merge -q --no-edit origin/main
M=$(gc rev-parse HEAD)
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
expect_sha "U1 は着手の後の origin/main のマージ" "$M" 1
files=$(gc diff --name-only "$M..HEAD")
case "$files" in *src/main-only.txt*) ng "main の変更が U1 のレビューの差分に入った" "$files" ;; *) ok "main の変更が U1 のレビューの差分に入らない" ;; esac

echo "== origin/main 以外のブランチのマージは境目にしない"
new_repo othermerge
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
mark 1; C1=$(commit_all "U1 の Progress")
gc checkout -q -b side
echo side >"$repo/src/side.txt"; commit_all "side ブランチ" >/dev/null
gc checkout -q plan/009-test
gc merge -q --no-ff --no-edit side
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
expect_sha "side のマージの後でも U2 は U1 の Progress のコミット" "$C1" 2
files=$(gc diff --name-only "$C1..HEAD")
case "$files" in *src/side.txt*) ok "side のマージの変更はレビューの差分に入る" ;; *) ng "side のマージの変更が差分に無い" "$files" ;; esac

echo "== 単位を飛ばす進め方（判断待ちの単位を飛ばして先へ、後で戻る）"
new_repo skip
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; C1=$(commit_all "U1 の Progress")
# U2 は判断待ちで飛ばし、U3 へ進む
echo impl >"$repo/src/u3.txt"; commit_all "U3 の実装" >/dev/null
expect_sha "U2 を飛ばした U3 は U1 の Progress のコミット" "$C1" 3
files=$(gc diff --name-only "$C1..HEAD")
case "$files" in *src/u3.txt*) ok "U3 の実装がレビューの差分に入る" ;; *) ng "U3 の実装が差分に無い" "$files" ;; esac
mark 3; C3=$(commit_all "U3 の Progress")
# 判断が出て U2 へ戻る
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
# 飛ばす前の境目（U1 の Progress）からの広い範囲を返す。git だけでは U2 の途中の実装と U3 の実装を見分けられないため
expect_sha "飛ばした後に戻った U2 は飛ばす前の境目（U1 の Progress のコミット）" "$C1" 2
files=$(gc diff --name-only "$C1..HEAD")
case "$files" in *src/u2.txt*) ok "戻った U2 の実装がレビューの差分に入る" ;; *) ng "U2 の実装が差分に無い" "$files" ;; esac
case "$files" in *src/u3.txt*) ok "先に進めた U3 の差分も入る（広い範囲）" ;; *) ng "広い範囲に U3 の差分が無い" "$files" ;; esac
mark 2; C2=$(commit_all "U2 の Progress")
echo impl >"$repo/src/u4.txt"; commit_all "U4 の実装" >/dev/null
expect_sha "戻った U2 の後の U4 は U2 の Progress のコミット" "$C2" 4

echo "== 単位を飛ばした後の境目で origin/main をマージした場合"
new_repo skipmerge
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; C1=$(commit_all "U1 の Progress")
main_commit src/main-only.txt "main の変更 1"
gc merge -q --no-edit origin/main
M1=$(gc rev-parse HEAD)
# U2 を飛ばして U3 へ（旧実装は基点がブランチの最初のコミットになり、このマージを「単位の途中」と誤判定した）
echo impl >"$repo/src/u3.txt"; commit_all "U3 の実装" >/dev/null
expect_sha "U2 を飛ばした U3 は境目のマージ" "$M1" 3
mark 3; commit_all "U3 の Progress" >/dev/null
main_commit src/main-only2.txt "main の変更 2"
gc merge -q --no-edit origin/main
M2=$(gc rev-parse HEAD)
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
# 飛ばす前の境目は C1（U1 の Progress）。C1..HEAD に origin/main のマージ M1・M2 があり、main の変更が混ざるので止める
expect_skip_stop "戻った U2 は、飛ばす前の境目からの範囲に origin/main のマージがあれば止まる" 2 \
  "$(gc rev-parse --short "$C1")..HEAD" "$(gc rev-parse --short "$M1")" "$(gc rev-parse --short "$M2")"
run --cc "$PLAN" 2
if [ "$rc" -eq 1 ] && [ -z "$out" ]; then ok "--cc も止まる"; else ng "--cc が止まらない" "rc=$rc $out $err"; fi

echo "== 飛ばす前に途中の実装をコミットした単位へ戻ると、途中の実装を含む広い範囲を返す"
new_repo skippartial
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; C1=$(commit_all "U1 の Progress")
echo partial >"$repo/src/u2.txt"; commit_all "U2 の途中の実装（この後に判断待ちで飛ばす）" >/dev/null
echo impl >"$repo/src/u3.txt"; commit_all "U3 の実装" >/dev/null
mark 3; C3=$(commit_all "U3 の Progress")
echo more >>"$repo/src/u2.txt"; commit_all "U2 の実装（戻った後）" >/dev/null
diff_out=$(gc diff "$C3..HEAD" -- src/u2.txt) || ng "gc diff "$C3..HEAD" が失敗した"
if grep -q -- '^+partial' <<<"$diff_out"; then ng "（前提）直前の境目からの差分に途中の実装が入っている"
else ok "（前提）直前の境目（U3 の Progress）からの差分には途中の実装 partial が入らない"; fi
expect_sha "途中の実装のある飛ばした U2 へ戻ると飛ばす前の境目（U1 の Progress のコミット）" "$C1" 2
diff_out=$(gc diff "$C1..HEAD" -- src/u2.txt) || ng "gc diff "$C1..HEAD" が失敗した"
if grep -q -- '^+partial' <<<"$diff_out"; then ok "返した範囲に途中の実装 partial が入る"
else ng "返した範囲に途中の実装が無い" "$(gc diff "$C1..HEAD" -- src/u2.txt)"; fi
run --cc "$PLAN" 2
if [ "$rc" -eq 0 ] && [ -z "$out" ]; then ok "範囲にマージが無ければ --cc は何も出さない"; else ng "--cc が何か出したか失敗した" "rc=$rc $out $err"; fi
# 戻った単位の後ろの単位は、ふつうに直前の境目から求まる
mark 2; C2=$(commit_all "U2 の Progress")
echo impl >"$repo/src/u4.txt"; commit_all "U4 の実装" >/dev/null
expect_sha "戻った U2 を終えた後の U4 は U2 の Progress のコミット" "$C2" 4

echo "== 飛ばす前の境目が無ければ（U1 を飛ばした）、戻った単位はブランチの最初のコミット"
new_repo skipclean
gc checkout -q -b plan/009-test
set_status in_progress; START=$(commit_all "着手")
echo partial >"$repo/src/u1.txt"; commit_all "U1 の途中の実装（この後に飛ばす）" >/dev/null
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
mark 2; commit_all "U2 の Progress" >/dev/null
echo more >>"$repo/src/u1.txt"; commit_all "U1 の実装（戻った後）" >/dev/null
expect_sha "U1 を飛ばして戻ると、ブランチの最初のコミット" "$START" 1
diff_out=$(gc diff "$START..HEAD" -- src/u1.txt) || ng "gc diff "$START..HEAD" が失敗した"
if grep -q -- '^+partial' <<<"$diff_out"; then ok "U1 の途中の実装が範囲に入る"; else ng "U1 の途中の実装が範囲に無い"; fi

echo "== ExecPlan だけで済む単位を先に進めても、戻った単位は飛ばす前の境目"
new_repo skipplanonly
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; C1=$(commit_all "U1 の Progress")
# U2 を飛ばし、ExecPlan の中だけで済む U3 を終える
mark 3; C3=$(commit_all "U3 の Progress（ExecPlan だけ）")
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
expect_sha "戻った U2 は飛ばす前の境目（U1 の Progress のコミット）" "$C1" 2

echo "== 一度 [x] にした単位を [ ] に戻し、revert で再び [x] にしたコミットは境目にしない"
new_repo redone
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; C1=$(commit_all "U1 の Progress")
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
# レビュー役が誤って U1 を [ ] に戻してコミットし、統括役が revert で [x] に戻した
sed -i 's/^- \[x\] U1: /- [ ] U1: /' "$repo/$PLAN"; UNDO=$(commit_all "誤って U1 を [ ] に戻した")
gc revert --no-edit "$UNDO" >/dev/null
grep -q '^- \[x\] U1: ' "$repo/$PLAN" && ok "（前提）revert で U1 が [x] に戻った" || ng "（前提）revert で U1 が [x] に戻らない"
expect_sha "revert の後も U2 は U1 を最初に [x] にしたコミット" "$C1" 2
files=$(gc diff --name-only "$(cd "$repo" && bash "$SRC" "$PLAN" 2 2>/dev/null)..HEAD")
case "$files" in *src/u2.txt*) ok "U2 の実装がレビューの差分に残る" ;; *) ng "U2 の実装が差分から外れた" "$files" ;; esac

echo "== 単位の途中に ExecPlan の状態行だけを変えるコミット（中断・再了承・再開）が入っても開始コミットは変わらない"
new_repo stateonly
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; C1=$(commit_all "U1 の Progress")
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
set_status paused; commit_all "中断（再了承を求める）" >/dev/null
sed -i 's/^- \[U2\] 二$/- [U2] 二（再了承で変えた）/' "$repo/$PLAN"; commit_all "再了承" >/dev/null
set_status in_progress; commit_all "再開" >/dev/null
expect_sha "状態行だけのコミットの後も U2 は U1 の Progress のコミット" "$C1" 2

echo "== 大きな ExecPlan（Progress が前、後ろが数百 KB）でも毎回同じ開始コミット"
new_repo large
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
echo impl >"$repo/src/u1.txt"; commit_all "U1 の実装" >/dev/null
mark 1; C1=$(commit_all "U1 の Progress")
# Progress の後ろに数百 KB の本文を足す（ExecPlan だけのコミットなので境目にはならない）
awk 'BEGIN { for (i = 0; i < 8000; i++) printf "- 本文の行 %05d: 境目の判定に関係しない長い本文。git show の出力がパイプの容量を超えるようにする。\n", i }' >>"$repo/$PLAN"
commit_all "本文を足す" >/dev/null
echo impl >"$repo/src/u2.txt"; commit_all "U2 の実装" >/dev/null
size=$(wc -c <"$repo/$PLAN")
[ "$size" -gt 300000 ] && ok "フィクスチャの ExecPlan が 300 KB を超える（$size バイト）" || ng "フィクスチャの ExecPlan が小さい（$size バイト）"
bad=0
for _ in 1 2 3 4 5 6 7 8 9 10; do
  run "$PLAN" 2
  { [ "$rc" -eq 0 ] && [ "$out" = "$C1" ]; } || { bad=$((bad + 1)); last="rc=$rc 実際=$out $err"; }
done
[ "$bad" -eq 0 ] && ok "10回とも U1 の Progress のコミット" || ng "10回のうち $bad 回が違った" "期待=$C1 ${last:-}"

echo "== --cc の出力が大きくても毎回出す"
new_repo largecc
gc checkout -q -b plan/009-test
set_status in_progress; commit_all "着手" >/dev/null
printf 'a1\nbranch\na3\n' >"$repo/src/a.txt"; commit_all "U1 の実装" >/dev/null
mark 1; commit_all "U1 の Progress" >/dev/null
main_commit src/a.txt $'a1\nmain\na3'
gc merge -q --no-edit origin/main >/dev/null 2>&1 && ng "フィクスチャが衝突しなかった"
{ printf 'a1\n'; awk 'BEGIN { for (i = 0; i < 8000; i++) printf "resolved-%05d 衝突を解いた行。git show --cc の出力をパイプの容量より大きくする\n", i }'; printf 'a3\n'; } >"$repo/src/a.txt"
gc add -A; gc commit -qm "origin/main をマージ（衝突を大きく解いた）" --no-edit
MC=$(gc rev-parse HEAD)
bad=0
for _ in 1 2 3 4 5 6 7 8 9 10; do
  run --cc "$PLAN" 2
  case $'\n'"$out" in
    *$'\n'"commit $MC"*$'\n'"diff --cc src/a.txt"*resolved-07999*) [ "$rc" -eq 0 ] || bad=$((bad + 1)) ;;
    *) bad=$((bad + 1)) ;;
  esac
done
[ "$bad" -eq 0 ] && ok "10回とも --cc が大きな衝突の解決を出す" || ng "10回のうち $bad 回 --cc が出さなかった"

echo "== 使い方の誤りと求められない場合"
run; [ "$rc" -eq 2 ] && ok "引数なしは終了コード 2" || ng "引数なしで rc=$rc"
run "$PLAN" 0; [ "$rc" -eq 2 ] && ok "単位番号 0 は終了コード 2" || ng "単位番号 0 で rc=$rc"
run "$PLAN" x; [ "$rc" -eq 2 ] && ok "数でない単位番号は終了コード 2" || ng "数でない単位番号で rc=$rc"
run "$PLAN" 9; [ "$rc" -eq 1 ] && [ -z "$out" ] && ok "Progress に無い単位は終了コード 1" || ng "Progress に無い単位で rc=$rc out=$out"
run .agents/plans/plan-999-none.md 1; [ "$rc" -eq 1 ] && [ -z "$out" ] && ok "無い ExecPlan は終了コード 1" || ng "無い ExecPlan で rc=$rc"
gc checkout -q main
run "$PLAN" 1; [ "$rc" -eq 1 ] && [ -z "$out" ] && ok "origin/main に無いコミットが無ければ終了コード 1" || ng "ブランチのコミットが無いのに rc=$rc out=$out"
gc update-ref -d refs/remotes/origin/main
run "$PLAN" 1; [ "$rc" -eq 1 ] && grep -q -- 'git fetch' <<<"$err" && ok "refs/remotes/origin/main が無ければ終了コード 1" || ng "origin/main が無いのに rc=$rc $err"

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

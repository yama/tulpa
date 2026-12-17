#!/usr/bin/env bash
# 単位の開始コミット（単位の境目）を git の履歴から求める（ExecPlan 004 U5。execplan-run の単位ループで使う）
#
#   bash .agents/skills/execplan-run/unit-start.sh <ExecPlan のパス> <単位番号>        # 開始コミットの40桁の SHA
#   bash .agents/skills/execplan-run/unit-start.sh --cc <ExecPlan のパス> <単位番号>   # 境目のマージで衝突を解いたものの git show --cc
#
# 単位番号は `5` でも `U5` でもよい。作業ブランチのワークツリーで、`git fetch` の後に実行する。
#
# 定義（ExecPlan 004「Plan of Work」U5 の手順 3）:
#   - 履歴は、このブランチの first-parent の履歴のうち `refs/remotes/origin/main..HEAD`（短い名前の取り違えを避ける）
#   - 基点 = 直前の単位（U<n-1>）の行を最初に `- [x]` にしたコミット（first-parent の親では `[x]` でなく、そのコミットで `[x]`）。
#     無ければ（U1、または PR 分割の2本目以降の最初の単位で直前の単位の `[x]` が main 側にある）このブランチの最初のコミット
#   - 開始コミット = 基点と、基点より後の `origin/main` のマージ（2番目の親が origin/main に含まれるマージ）のうち新しい方
#   - 後から直前の単位の行に書き足しても、最初に `[x]` にしたコミットのまま
#
# `origin/main` のマージは単位の境目（Progress を記録した直後）にだけ行う。基点とマージのあいだに、ExecPlan 以外の
# ファイルを変えたコミットがあれば、単位の途中でマージしたことになり、開始コミットをマージにすると実装がレビューの差分から
# 落ちるので、求めずに止める（終了コード 1）。
#
# `--cc` は、基点より後の `origin/main` のマージのうち、`git show --cc` に差分が出るもの（衝突を解いた・手で変えた）だけを出す。
# `<開始コミット>..HEAD` の差分にはマージで解いた変更が出ないので、レビューに一緒に渡す。出るものが無ければ何も出さない。
#
# 開始コミットはセッションやファイルに控えない。毎回このスクリプトで求め直す（中断して再開しても同じコミットになる）。
#
# 終了コード: 0 求めた / 1 求められない（このブランチにコミットが無い・単位が無い・単位の途中のマージ）/ 2 使い方の誤り
#
# 検証は .agents/skills/execplan-run/tests/test-unit-start.sh（一時 Git リポジトリのフィクスチャ）。

set -uo pipefail

usage() { sed -n '2,7p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }
die() { echo "unit-start.sh: $*" >&2; exit 1; }

mode=sha
if [ "${1:-}" = "--cc" ]; then mode=cc; shift; fi
case "${1:-}" in -h|--help) sed -n '2,27p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;; esac
[ $# -eq 2 ] || usage
plan=$1 unit=${2#U}
case "$unit" in ''|*[!0-9]*|0*) echo "unit-start.sh: 単位番号は 1 以上の整数か U<n>: $2" >&2; exit 2 ;; esac

root=$(git rev-parse --show-toplevel 2>/dev/null) || { echo "unit-start.sh: git リポジトリの中で実行する" >&2; exit 2; }
cd "$root" || exit 2
plan=${plan#./}
case "$plan" in /*) plan=${plan#"$root"/} ;; esac

main_ref=refs/remotes/origin/main
git rev-parse -q --verify "$main_ref^{commit}" >/dev/null || die "$main_ref が無い（git fetch してから実行する）"
git cat-file -e "HEAD:$plan" 2>/dev/null || die "HEAD に ExecPlan が無い: $plan"
git show "HEAD:$plan" | grep -qE "^- \[[ x]\] U$unit:" || die "$plan の Progress に U$unit の行が無い"

# このブランチの first-parent の履歴（古い順）
commits=$(git rev-list --first-parent --reverse "$main_ref..HEAD") || die "git rev-list が失敗した"
[ -n "$commits" ] || die "このブランチに $main_ref に無いコミットが無い"

is_done_at() { # is_done_at <コミット> <単位番号>: そのコミットの ExecPlan で単位が [x] か
  git show "$1:$plan" 2>/dev/null | grep -qE "^- \[x\] U$2:"
}
is_main_merge() { # is_main_merge <コミット>: 2番目の親が origin/main に含まれるマージか
  local p2
  p2=$(git rev-parse -q --verify "$1^2" 2>/dev/null) || return 1
  git merge-base --is-ancestor "$p2" "$main_ref"
}

# 基点
base=""
if [ "$unit" -gt 1 ]; then
  prev=$((unit - 1))
  for c in $commits; do
    if is_done_at "$c" "$prev" && ! is_done_at "$c^1" "$prev"; then base=$c; break; fi
  done
fi
first=${commits%%$'\n'*}
[ -n "$base" ] || base=$first

# 基点より後の origin/main のマージ。あいだに ExecPlan 以外を変えたコミットがあれば止める
start=$base merges=() changed_since_base=""
after=0
for c in $commits; do
  if [ "$after" = 0 ]; then [ "$c" = "$base" ] && after=1; continue; fi
  if is_main_merge "$c"; then
    if [ -n "$changed_since_base" ]; then
      die "$(git rev-parse --short "$c") は単位の途中の origin/main のマージ（それより前の $(git rev-parse --short "$changed_since_base") が ExecPlan 以外を変えている）。開始コミットを決められない。マージは単位の境目（Progress を記録した直後）にだけ行う"
    fi
    start=$c merges+=("$c")
  else
    others=$(git diff --name-only "$c^1" "$c" | grep -vxF -- "$plan" || true)
    [ -n "$others" ] && [ -z "$changed_since_base" ] && changed_since_base=$c
  fi
done

if [ "$mode" = sha ]; then
  echo "$start"
  exit 0
fi

for m in ${merges[@]+"${merges[@]}"}; do
  out=$(git show --cc --format='commit %H%n%s' "$m") || die "git show --cc が失敗した: $m"
  if printf '%s\n' "$out" | grep -q '^diff --cc '; then
    printf '%s\n' "$out"
  fi
done
exit 0

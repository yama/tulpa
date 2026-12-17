#!/usr/bin/env bash
# 単位の開始コミット（単位の境目）を git の履歴から求める（ExecPlan 004 U5。execplan-run の単位ループで使う）
#
#   bash .agents/skills/execplan-run/unit-start.sh <ExecPlan のパス> <単位番号>        # 開始コミットの40桁の SHA
#   bash .agents/skills/execplan-run/unit-start.sh --cc <ExecPlan のパス> <単位番号>   # 境目のマージで衝突を解いたものの git show --cc
#
# 単位番号は `5` でも `U5` でもよい。作業ブランチのワークツリーで、`git fetch` の後に実行する。
#
# 定義（ExecPlan 004「Plan of Work」U5 の手順 3。単位を飛ばす進め方（execplan-run の手順 7a の 2）にも対応する）:
#   - 履歴は、このブランチの first-parent の履歴のうち `refs/remotes/origin/main..HEAD`（短い名前の取り違えを避ける）
#   - 境目 = いずれかの単位の行を `- [ ]` から `- [x]` にしたコミット（first-parent の親で `[x]` でなく、そのコミットで `[x]`）
#   - 基点 = 最も新しい境目。無ければ（U1、PR 分割の2本目以降の最初の単位、ほかの単位がまだ終わっていない）このブランチの最初のコミット
#   - 開始コミット = 基点と、基点より後の `origin/main` のマージ（2番目の親が origin/main に含まれるマージ）のうち新しい方
#   - 単位番号は、その単位が HEAD でまだ `[x]` でないことの確認に使う（`[x]` なら終わった単位なので止める）
#   - 後から単位の行に書き足しても、ExecPlan の状態行だけを変えても（中断・再了承・再開）、境目にならない
#
# `origin/main` のマージは単位の境目（Progress を記録した直後）にだけ行う。基点とマージのあいだに、ExecPlan 以外の
# ファイルを変えたコミットがあれば、単位の途中でマージしたことになり、開始コミットをマージにすると実装がレビューの差分から
# 落ちるので、求めずに止める（終了コード 1）。origin/main 以外のブランチのマージは境目にしない。
#
# `--cc` は、基点より後の `origin/main` のマージのうち、`git show --cc` に差分が出るもの（衝突を解いた・手で変えた）だけを出す。
# `<開始コミット>..HEAD` の差分にはマージで解いた変更が出ないので、レビューに一緒に渡す。出るものが無ければ何も出さない。
#
# 開始コミットはセッションやファイルに控えない。毎回このスクリプトで求め直す（中断して再開しても同じコミットになる）。
#
# 終了コード: 0 求めた / 1 求められない（このブランチにコミットが無い・単位が無い・単位が [x]・単位の途中のマージ）/ 2 使い方の誤り
#
# 検証は .agents/skills/execplan-run/tests/test-unit-start.sh（一時 Git リポジトリのフィクスチャ）。
#
# 実装の注意: `git show … | grep -q` の形にしない。grep が早く終わると git show が SIGPIPE を受け、pipefail で
# 「一致しない」になる（大きな ExecPlan で結果が揺れる）。出力は変数に取ってから照合する。

set -uo pipefail

usage() { sed -n '2,7p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }
die() { echo "unit-start.sh: $*" >&2; exit 1; }

mode=sha
if [ "${1:-}" = "--cc" ]; then mode=cc; shift; fi
case "${1:-}" in -h|--help) sed -n '2,31p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;; esac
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

done_units() { # done_units <コミット>: そのコミットの ExecPlan で [x] の単位番号（空白区切り・前後に空白）。ファイルが無ければ空
  local text found u units=" "
  text=$(git show "$1:$plan" 2>/dev/null) || { echo " "; return 0; }
  found=$(sed -nE 's/^- \[x\] U([0-9]+):.*/\1/p' <<<"$text")   # 入力を最後まで読む（grep -q で途中で閉じない）
  for u in $found; do units+="$u "; done
  echo "$units"
}

head_text=$(git show "HEAD:$plan") || die "git show が失敗した: HEAD:$plan"
case $'\n'"$head_text" in
  *$'\n'"- [x] U$unit:"*) die "$plan の U$unit は HEAD で既に [x]（終わった単位）。未完了の単位を指定する" ;;
  *$'\n'"- [ ] U$unit:"*) ;;
  *) die "$plan の Progress に U$unit の行が無い" ;;
esac

# このブランチの first-parent の履歴（古い順）
commits=$(git rev-list --first-parent --reverse "$main_ref..HEAD") || die "git rev-list が失敗した"
[ -n "$commits" ] || die "このブランチに $main_ref に無いコミットが無い"
first=${commits%%$'\n'*}

# 基点: 最も新しい境目（いずれかの単位を [ ]→[x] にしたコミット）。first-parent の並びなので、各コミットの
# 1番目の親は1つ前のコミット（最初のコミットだけ親を直接見る）
base=$first
prev_done=$(done_units "$first^1")
for c in $commits; do
  cur_done=$(done_units "$c")
  for u in $cur_done; do
    case "$prev_done" in *" $u "*) ;; *) base=$c; break ;; esac
  done
  prev_done=$cur_done
done

is_main_merge() { # is_main_merge <コミット>: 2番目の親が origin/main に含まれるマージか
  local p2
  p2=$(git rev-parse -q --verify "$1^2" 2>/dev/null) || return 1
  git merge-base --is-ancestor "$p2" "$main_ref"
}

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
    names=$(git diff --name-only "$c^1" "$c") || die "git diff が失敗した: $c"
    others=$(grep -vxF -- "$plan" <<<"$names" || true)
    [ -n "$others" ] && [ -z "$changed_since_base" ] && changed_since_base=$c
  fi
done

if [ "$mode" = sha ]; then
  echo "$start"
  exit 0
fi

for m in ${merges[@]+"${merges[@]}"}; do
  out=$(git show --cc --format='commit %H%n%s' "$m") || die "git show --cc が失敗した: $m"
  case $'\n'"$out" in
    *$'\n'"diff --cc "*) printf '%s\n' "$out" ;;
  esac
done
exit 0

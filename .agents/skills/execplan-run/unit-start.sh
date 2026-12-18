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
#   - 境目 = いずれかの単位の行を `- [ ]` から `- [x]` にしたコミット（first-parent の親で `[x]` でなく、そのコミットで `[x]`）。
#     ただし、このブランチ（ブランチの最初のコミットの親を含む first-parent の範囲）で既に一度 `[x]` になった単位を
#     再び `[x]` にするコミットは境目にしない（レビュー役が誤って `[ ]` に戻したコミットを revert すると `[ ]`→`[x]` が
#     生じ、それを境目にすると単位の実装がレビューの差分から外れるため）
#   - 基点 = 最も新しい境目。無ければ（U1、PR 分割の2本目以降の最初の単位、ほかの単位がまだ終わっていない）このブランチの最初のコミット
#   - 開始コミット = 基点と、基点より後の `origin/main` のマージ（2番目の親が origin/main に含まれるマージ）のうち新しい方
#   - 単位番号は、その単位が HEAD でまだ `[x]` でないことの確認に使う（`[x]` なら終わった単位なので止める）
#   - 後から単位の行に書き足しても、ExecPlan の状態行だけを変えても（中断・再了承・再開）、境目にならない
#
# 飛ばした単位へ戻る場合（対象の単位より `Progress` で後ろの単位が HEAD で `[x]`）: 飛ばす前にコミットした途中の
# 実装は直前の境目より前にありうる。git の履歴だけでは、そのあいだのコミットが飛ばした単位の途中の実装か、
# 先に進めた単位の実装かを見分けられないので、広い方を返す:
#   - 開始コミット = 飛ばす前の境目（後ろの単位が初めて `[x]` になる前の最後の境目。無ければこのブランチの最初の
#     コミット）。先に進めた単位の差分もレビューの差分に入るが、途中の実装は抜けない
#   - その範囲（開始コミット..HEAD）の first-parent に `origin/main` のマージがあれば、main の変更が差分に混ざる
#     ので止める（終了コード 1。メッセージに `<飛ばす前の境目>..HEAD` とそのあいだのマージを出す）
#   - 後ろの単位がこのブランチより前（origin/main 側）で既に `[x]` なら、飛ばした範囲がこのブランチの外に
#     ありうるので止める
# 検出できない限界: 前の単位を飛ばした後に後ろの単位も飛ばす形（U1 を飛ばす → U2 の途中をコミット → U2 も飛ばす →
# U1 を終える → U2 に戻る）は、U2 より後ろの単位が [x] にならないので、通常の順の進み方と git の履歴で見分けられない
# （U2 の開始コミットは U1 の境目になり、途中の実装が抜ける）。これは規則で守る: 判断待ちで飛ばす単位の途中の
# 変更はコミットせずに捨てる（execplan-run の手順 7a の 2）。
#
# `origin/main` のマージは単位の境目（Progress を記録した直後）にだけ行う。基点とマージのあいだに、ExecPlan 以外の
# ファイルを変えたコミットがあれば、単位の途中でマージしたことになり、開始コミットをマージにすると実装がレビューの差分から
# 落ちるので、求めずに止める（終了コード 1）。origin/main 以外のブランチのマージは境目にしない。
#
# `--cc` は、基点より後の `origin/main` のマージのうち、衝突を解いた・手で変えたものの `git show --cc` と
# `git show --remerge-diff`（自動のマージの結果から、コミットした結果への差分。Git 2.36 以降）を出す。`--cc` は片親と
# 同じ内容で解いた衝突（ours / theirs を採った）を出さないので、`--remerge-diff` もあわせて出す。どちらかに差分が
# 出るものだけを出し、出るものが無ければ何も出さない。`--remerge-diff` が使えない git なら止める（終了コード 1）。
# `<開始コミット>..HEAD` の差分にはマージで解いた変更が出ないので、レビューに一緒に渡す。
#
# 開始コミットはセッションやファイルに控えない。毎回このスクリプトで求め直す（中断して再開しても同じコミットになる）。
#
# 終了コード: 0 求めた / 1 求められない（このブランチにコミットが無い・単位が無い・単位が [x]・単位の途中のマージ・
#             飛ばした単位へ戻る範囲に origin/main のマージがある・飛ばした範囲がこのブランチの外にありうる）/
#             2 使い方の誤り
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
case "${1:-}" in -h|--help) sed -n '2,46p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;; esac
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

# 対象の単位より Progress で後ろにある単位（HEAD の並び）。空白区切り・前後に空白
order=$(sed -nE 's/^- \[[ x]\] U([0-9]+):.*/\1/p' <<<"$head_text")
later=" " seen=0
for u in $order; do
  [ "$seen" = 1 ] && later+="$u "
  [ "$u" = "$unit" ] && seen=1
done
has_later_done() { # has_later_done <done_units の出力>: 後ろの単位のどれかが [x] か
  local u
  for u in $1; do case "$later" in *" $u "*) return 0 ;; esac; done
  return 1
}

# 基点: 最も新しい境目（いずれかの単位を [ ]→[x] にしたコミット）。first-parent の並びなので、各コミットの
# 1番目の親は1つ前のコミット（最初のコミットだけ親を直接見る）。あわせて、後ろの単位が初めて [x] になる前の
# 最後の境目（pre_skip。飛ばした単位へ戻る場合の確かめに使う）を控える
base=$first boundary="" pre_skip="" later_seen=0
prev_done=$(done_units "$first^1")
ever_done=$prev_done   # このブランチで一度でも [x] になった単位（前後に空白）
has_later_done "$prev_done" && later_seen=before_branch
for c in $commits; do
  cur_done=$(done_units "$c")
  if [ "$later_seen" = 0 ] && has_later_done "$cur_done"; then
    later_seen=1 pre_skip=$boundary
  fi
  for u in $cur_done; do
    case "$prev_done" in *" $u "*) continue ;; esac
    case "$ever_done" in *" $u "*) continue ;; esac   # 再び [x] にしただけ（revert など）は境目にしない
    base=$c boundary=$c
    break
  done
  for u in $cur_done; do
    case "$ever_done" in *" $u "*) ;; *) ever_done+="$u " ;; esac
  done
  prev_done=$cur_done
done

is_main_merge() { # is_main_merge <コミット>: 2番目の親が origin/main に含まれるマージか
  local p2
  p2=$(git rev-parse -q --verify "$1^2" 2>/dev/null) || return 1
  git merge-base --is-ancestor "$p2" "$main_ref"
}

# 飛ばした単位へ戻る場合: 飛ばす前の境目からの広い範囲を返す（途中の実装を抜かさない）
if has_later_done "$(done_units HEAD)"; then
  skip_msg="$plan の U$unit は飛ばした単位（Progress で後ろの単位が既に [x]）"
  [ "$later_seen" = before_branch ] && \
    die "$skip_msg。後ろの単位がこのブランチより前に [x] になっていて、飛ばす前の途中の実装がこのブランチの外にありうる。開始コミットを決められない"
  wide=${pre_skip:-$first}
  in_range=0 wide_merges=""
  for c in $commits; do
    if [ "$in_range" = 0 ]; then [ "$c" = "$wide" ] && in_range=1; continue; fi
    is_main_merge "$c" && wide_merges+=" $(git rev-parse --short "$c")"
  done
  if [ -n "$wide_merges" ]; then
    die "$skip_msg。飛ばす前の境目からの範囲 $(git rev-parse --short "$wide")..HEAD に origin/main のマージ（$wide_merges ）があり、main の変更がレビューの差分に混ざる。開始コミットを決められない。どこからレビューするかは人が決める（既定は $wide..HEAD）"
  fi
  # 範囲に origin/main のマージが無いので、--cc に出すものは無い
  [ "$mode" = sha ] && echo "$wide"
  exit 0
fi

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
  remerge=$(git show --remerge-diff --format= "$m") || die "git show --remerge-diff が失敗した（Git 2.36 以降が要る）: $m"
  cc_has=0 re_has=0
  case $'\n'"$out" in *$'\n'"diff --cc "*) cc_has=1 ;; esac
  case $'\n'"$remerge" in *$'\n'"diff --git "*) re_has=1 ;; esac
  [ "$cc_has" = 0 ] && [ "$re_has" = 0 ] && continue
  printf '%s\n' "$out"
  if [ "$re_has" = 1 ]; then
    printf '%s\n' "--- git show --remerge-diff $m（自動のマージの結果から、コミットした結果への差分） ---" "$remerge"
  fi
done
exit 0

#!/usr/bin/env bash
# コミット済みの生成物（public/build）と、ソースから再ビルドした生成物を比べる（ExecPlan 006 U6）。
# verify.sh の laravel-build が、一時ディレクトリへ再ビルドした後に呼ぶ。
#
#   bash scripts/compare-build.sh <コミット済みのディレクトリ> <再ビルドのディレクトリ>
#
# ファイルの一覧（ディレクトリからの相対パス）と内容（バイト単位）を比べる。シンボリックリンクなど通常のファイルでない
# ものは比べられないので違いとして扱う。
#
# 出力と終了コード:
#   0 一致: 「比べたファイル: <N> 件」
#   1 違い: 片方にだけあるファイル・内容の違うファイルを1行ずつ出す。どちらかのディレクトリが無い・空のときも 1
#   2 使い方の誤り（引数が2つでない）
#
# 実装の注意: `… | grep -q` の形にしない（pipefail の下で SIGPIPE が「一致しない」になる）。

set -uo pipefail

if [ $# -ne 2 ]; then
  echo "使い方: bash scripts/compare-build.sh <コミット済みのディレクトリ> <再ビルドのディレクトリ>" >&2
  exit 2
fi
committed=$1 rebuilt=$2

list_files() { # list_files <ディレクトリ>: 「<種別> <相対パス>」を NUL 区切りで並べ替えて出す（種別は find の %y。通常のファイルは f）
  (cd "$1" && find . -mindepth 1 ! -type d -printf '%y %P\0') | LC_ALL=C sort -z
}

problems=0
for d in "$committed" "$rebuilt"; do
  if [ ! -d "$d" ]; then
    echo "ディレクトリが無い: $d"
    problems=1
  fi
done
[ "$problems" -eq 0 ] || exit 1

c_list=$(mktemp) || exit 1
r_list=$(mktemp) || { rm -f "$c_list"; exit 1; }
trap 'rm -f "$c_list" "$r_list"' EXIT
list_files "$committed" >"$c_list" || { echo "一覧を作れない: $committed"; exit 1; }
list_files "$rebuilt" >"$r_list" || { echo "一覧を作れない: $rebuilt"; exit 1; }

declare -A in_c=() in_r=()
c_files=() r_files=()
while IFS= read -r -d '' e; do in_c["${e#* }"]=${e%% *}; c_files+=("${e#* }"); done <"$c_list"
while IFS= read -r -d '' e; do in_r["${e#* }"]=${e%% *}; r_files+=("${e#* }"); done <"$r_list"

for name in committed rebuilt; do
  if [ "$name" = committed ]; then n=${#c_files[@]} d=$committed; else n=${#r_files[@]} d=$rebuilt; fi
  if [ "$n" -eq 0 ]; then
    echo "ディレクトリが空: $d"
    problems=1
  fi
done
[ "$problems" -eq 0 ] || exit 1

compared=0
for f in "${c_files[@]}"; do
  if [ -z "${in_r[$f]+x}" ]; then
    echo "コミット済みにだけある: $f"
    problems=1
  elif [ "${in_c[$f]}" != f ] || [ "${in_r[$f]}" != f ]; then
    echo "通常のファイルでない: $f"
    problems=1
  elif ! cmp -s -- "$committed/$f" "$rebuilt/$f"; then
    echo "内容が違う: $f"
    problems=1
  else
    compared=$((compared + 1))
  fi
done
for f in "${r_files[@]}"; do
  if [ -z "${in_c[$f]+x}" ]; then
    echo "再ビルドにだけある: $f"
    problems=1
  fi
done

if [ "$problems" -ne 0 ]; then
  echo "生成物が再ビルドと一致しない。Sail の中で npm ci と npm run build をやり直し、public/build をコミットする"
  exit 1
fi
echo "比べたファイル: $compared 件"

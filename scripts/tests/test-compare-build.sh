#!/usr/bin/env bash
# scripts/compare-build.sh のテスト（ExecPlan 006 U6。verify.sh のスイート compare-build-self）
#
# フィクスチャのディレクトリで、一致で 0 と件数、内容の違い・コミット済みにだけあるファイル・再ビルドにだけあるファイル・
# 空か無いディレクトリ・通常のファイルでないもの・使い方の誤りで非ゼロと該当のファイル名の表示を確かめる。
#
#   bash scripts/tests/test-compare-build.sh

set -uo pipefail

SRC=$(cd "$(dirname "$0")/.." && pwd)/compare-build.sh
[ -f "$SRC" ] || { echo "compare-build.sh が無い: $SRC" >&2; exit 1; }

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
ng() { fail=$((fail + 1)); echo "  NG   $1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

n=0
pair() { # pair: 同じ中身の2つのディレクトリ（$a と $b）を作る
  n=$((n + 1)); a="$WORK/$n/committed" b="$WORK/$n/rebuilt"
  mkdir -p "$a/assets" "$b/assets"
  for d in "$a" "$b"; do
    printf '{"resources/css/app.css":{"file":"assets/app-1.css"}}\n' >"$d/manifest.json"
    printf '.bg-base-100{color:red}\n' >"$d/assets/app-1.css"
    printf 'x\n' >"$d/assets/name with space.txt"
  done
}

out="" rc=0
run() { out=$(bash "$SRC" "$@" 2>&1); rc=$?; }
expect() { # expect <説明> <期待の終了コード> <出力に含まれるべき行（改行区切り。空なら見ない）> [引数…]
  local desc=$1 want=$2 lines=$3 l missing=""; shift 3
  run "$@"
  if [ -n "$lines" ]; then
    while IFS= read -r l; do
      [ -n "$l" ] || continue
      grep -Fxq -- "$l" <<<"$out" || missing+="$l; "
    done <<<"$lines"
  fi
  if [ "$rc" -eq "$want" ] && [ -z "$missing" ]; then ok "$desc"; else ng "$desc（rc=$rc、期待 $want、欠けた行: ${missing:-なし}）" "$out"; fi
}

echo "== 一致"
pair
expect "同じ中身なら 0 で件数を出す" 0 "比べたファイル: 3 件" "$a" "$b"
if grep -Eq '^(内容が違う|コミット済みにだけある|再ビルドにだけある)' <<<"$out"; then ng "一致のときに違いを出した" "$out"; else ok "一致のときは違いを出さない"; fi

echo "== 違い"
pair; printf '.bg-base-100{color:blue}\n' >"$b/assets/app-1.css"
expect "内容の違い" 1 "内容が違う: assets/app-1.css" "$a" "$b"
pair; printf '.bg-base-100{color:red} \n' >"$b/assets/app-1.css"
expect "末尾の空白1つの違いも落とす" 1 "内容が違う: assets/app-1.css" "$a" "$b"
pair; rm "$b/assets/app-1.css"
expect "コミット済みにだけある（再ビルドで消えた）ファイル" 1 "コミット済みにだけある: assets/app-1.css" "$a" "$b"
pair; printf 'y\n' >"$b/assets/app-2.css"
expect "再ビルドにだけある（増えた）ファイル" 1 "再ビルドにだけある: assets/app-2.css" "$a" "$b"
pair; mv "$b/assets/app-1.css" "$b/assets/app-2.css"
expect "名前だけが変わった（ハッシュが変わった）ファイル" 1 $'コミット済みにだけある: assets/app-1.css\n再ビルドにだけある: assets/app-2.css' "$a" "$b"
pair; printf 'y\n' >"$b/assets/name with space.txt"
expect "空白を含む名前のファイルの違い" 1 "内容が違う: assets/name with space.txt" "$a" "$b"
pair; mkdir -p "$b/deep/er"; printf 'y\n' >"$b/deep/er/x.css"
expect "深い階層にだけ増えたファイル" 1 "再ビルドにだけある: deep/er/x.css" "$a" "$b"
pair; printf 'y\n' >"$a/.hidden"
expect "ドットで始まるファイルも比べる" 1 "コミット済みにだけある: .hidden" "$a" "$b"
pair; rm "$b/assets/app-1.css"; ln -s "$a/assets/app-1.css" "$b/assets/app-1.css"
expect "通常のファイルでないもの（シンボリックリンク）" 1 "通常のファイルでない: assets/app-1.css" "$a" "$b"
pair; printf '.bg-base-100{color:blue}\n' >"$b/assets/app-1.css"; rm "$b/manifest.json"; printf 'y\n' >"$b/extra.js"
expect "違いが複数あればすべて出す" 1 $'内容が違う: assets/app-1.css\nコミット済みにだけある: manifest.json\n再ビルドにだけある: extra.js' "$a" "$b"

echo "== 空・無いディレクトリ"
pair; rm -rf "$a"; mkdir -p "$a/assets"
expect "コミット済みが空（サブディレクトリだけ）" 1 "ディレクトリが空: $a" "$a" "$b"
pair; rm -rf "$b"; mkdir -p "$b"
expect "再ビルドが空" 1 "ディレクトリが空: $b" "$a" "$b"
pair
expect "コミット済みが無い" 1 "ディレクトリが無い: $WORK/none" "$WORK/none" "$b"
expect "再ビルドが無い" 1 "ディレクトリが無い: $WORK/none" "$a" "$WORK/none"
expect "ディレクトリでなくファイル" 1 "ディレクトリが無い: $a/manifest.json" "$a/manifest.json" "$b"

echo "== 使い方の誤り"
expect "引数が無い" 2 ""
expect "引数が1つ" 2 "" "$a"
expect "引数が3つ" 2 "" "$a" "$b" "$b"

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

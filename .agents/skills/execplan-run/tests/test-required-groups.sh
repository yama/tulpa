#!/usr/bin/env bash
# .agents/skills/execplan-run/required-groups.sh のテスト（ExecPlan 006 U4）
#
# 一時 Git リポジトリのフィクスチャで、変わったパスから harness / all を正しく出すこと、読めない範囲で非ゼロに
# なることを確かめる。
#
#   bash .agents/skills/execplan-run/tests/test-required-groups.sh

set -uo pipefail

SRC=$(cd "$(dirname "$0")/.." && pwd)/required-groups.sh
[ -f "$SRC" ] || { echo "required-groups.sh が無い: $SRC" >&2; exit 1; }

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
ng() { fail=$((fail + 1)); echo "  NG   $1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
# 手元の設定（署名・フック・既定のブランチ名）に左右されないようにする
G=(git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= -c init.defaultBranch=main)

repo="$WORK/repo"
gc() { "${G[@]}" -C "$repo" "$@"; }
put() { # put <パス> [内容]: ファイルを書く（ディレクトリも作る）
  mkdir -p "$repo/$(dirname "$1")" && printf '%s\n' "${2:-x}" >"$repo/$1"
}
commit() { gc add -A && gc commit -qm "$1"; }

# 雛形: ハーネスのファイルと Laravel のファイルの両方がある
"${G[@]}" init -q "$repo"
printf '.env\n/vendor\n.agents/state/\n' >"$repo/.gitignore"
for f in AGENTS.md CLAUDE.md README.md .agents/plans/plan-001.md .agents/skills/execplan-run/SKILL.md \
         .claude/hooks/a.sh .githooks/post-commit docs/a.md scripts/verify.sh scripts/laravel-run.sh \
         scripts/merge-pr.sh scripts/tests/test-verify.sh .github/workflows/ci.yml .github/workflows/harness.yml \
         app/Models/User.php routes/web.php composer.json phpunit.xml; do
  put "$f"
done
commit base
BASE=$(gc rev-parse HEAD)

out="" err="" rc=0
run() { # run [引数…] → $out・$err・$rc（作業ディレクトリはフィクスチャのリポジトリ）
  out=$(cd "$repo" && bash "$SRC" "$@" 2>"$WORK/err"); rc=$?
  err=$(cat "$WORK/err")
}
expect() { # expect <説明> <期待の出力> [引数…]: 終了コード 0 で出力が期待どおり
  local desc=$1 want=$2; shift 2
  run "$@"
  if [ "$rc" -eq 0 ] && [ "$out" = "$want" ]; then ok "$desc"; else ng "$desc（rc=$rc、出力「$out」、期待「$want」）" "$err"; fi
}
expect_fail() { # expect_fail <説明> <期待の終了コード> [引数…]: 非ゼロで、何も出力しない（harness を出さない）
  local desc=$1 want=$2; shift 2
  run "$@"
  if [ "$rc" -eq "$want" ] && [ -z "$out" ]; then ok "$desc"; else ng "$desc（rc=$rc、期待 $want、出力「$out」）" "$err"; fi
}
case_range() { # case_range <説明> <期待> <変更する関数>: BASE から枝を切り、変更してコミットし、BASE..HEAD を判定する
  local desc=$1 want=$2 change=$3
  gc checkout -q -B "t$pass-$fail" "$BASE"
  "$change"
  commit "$desc"
  expect "$desc" "$want" "$BASE..HEAD"
}

echo "== 範囲のモード"
c_harness() { put .agents/plans/plan-001.md y; put .claude/hooks/a.sh y; put .githooks/post-commit y; put docs/b.md; put CLAUDE.md y; put README.md y; put scripts/merge-pr.sh y; put scripts/tests/test-verify.sh y; }
case_range "ハーネスだけの変更は harness" harness c_harness
c_root_md() { put NOTES.md; }
case_range "ルートの新しい *.md（AGENTS.md 以外）は harness" harness c_root_md
c_laravel_one() { put docs/c.md; put app/Models/User.php y; }
case_range "Laravel のファイルを1つ含む変更は all" all c_laravel_one
c_verify() { put scripts/verify.sh y; }
case_range "scripts/verify.sh の変更は all" all c_verify
c_rename_in() { gc mv routes/web.php docs/web.php; }
case_range "許可リストの外から中へのリネームは all（リネーム元を見る）" all c_rename_in
c_rename_out() { gc mv docs/a.md app/a.md; }
case_range "許可リストの中から外へのリネームは all" all c_rename_out
c_new_top() { put newtop/x.txt; }
case_range "許可リストに無い新しいトップレベルのパスは all" all c_new_top
c_new_root_file() { put .nvmrc 22; }
case_range "ルートの新しい設定ファイルは all" all c_new_root_file
c_agents() { put AGENTS.md y; }
case_range "AGENTS.md だけの変更は all" all c_agents
c_laravel_run() { put scripts/laravel-run.sh y; }
case_range "scripts/laravel-run.sh だけの変更は all" all c_laravel_run
c_ci() { put .github/workflows/ci.yml y; }
case_range ".github/workflows/ci.yml だけの変更は all" all c_ci
c_harness_yml() { put .github/workflows/harness.yml y; }
case_range ".github/ は許可リストに無いので all" all c_harness_yml
c_new_script() { put scripts/new-tool.sh; }
case_range "scripts/ の新しいスクリプトは足すまで all" all c_new_script
c_delete_laravel() { gc rm -q composer.json; }
case_range "Laravel のファイルの削除は all" all c_delete_laravel
c_lookalike() { put docs-old/a.md; put .agents.bak; }
case_range "許可リストの名前に似たパス（docs-old/・.agents.bak）は all" all c_lookalike
c_docs_php() { put docs/sample.php '<?php'; }
case_range "docs/sample.php だけの変更は all（Pint が読む）" all c_docs_php
c_dot_php() { put .agents/fixtures/x.php '<?php'; }
case_range "ドットのディレクトリの下の *.php も all（狭い側）" all c_dot_php
# 生成物（laravel-build）が読むパス。U6 で HARNESS_ONLY を見直したときの確認を固定する
c_build_input() { put "$build_input" y; }
for build_input in resources/css/app.css resources/views/layouts/app.blade.php public/build/manifest.json \
                   package-lock.json vite.config.js .npmrc .nvmrc compose.yaml scripts/compare-build.sh \
                   tests/Fixtures/tailwind/outside-scan.md; do
  case_range "生成物に効くパス（$build_input）だけの変更は all" all c_build_input
done
# Arch（laravel-arch）と用語の検査（laravel-pest）が読むパス。U7 で HARNESS_ONLY を見直したときの確認を固定する
c_arch_input() { put "$arch_input" y; }
for arch_input in AGENTS.md phpunit.xml composer.json tests/Arch/ArchitectureTest.php tests/Fixtures/terms/a.txt \
                  tests/Fixtures/Arch/Clean/Models/Post.php config/app.php routes/web.php; do
  case_range "Arch と用語の検査が読むパス（$arch_input）だけの変更は all" all c_arch_input
done
# ブラウザテスト（laravel-browser）が読むパス。U8 で HARNESS_ONLY を見直したときの確認を固定する
c_browser_input() { put "$browser_input" y; }
for browser_input in package.json tests/Browser/x.txt tests/Fixtures/Browser/x.txt public/index.html .gitignore; do
  case_range "ブラウザテストが読むパス（$browser_input）だけの変更は all" all c_browser_input
done
c_space() { put "docs/名前 に空白.md"; }
case_range "空白や日本語を含むハーネスのパスは harness" harness c_space

gc checkout -q -B empty "$BASE"
expect "変わったパスが無い範囲は all（迷う側に倒す）" all "$BASE..HEAD"
gc checkout -q -B three "$BASE"; put app/x.php; commit three-a
THREE_SIDE=$(gc rev-parse HEAD)
gc checkout -q -B three2 "$BASE"; put docs/three.md; commit three-b
expect "三点の範囲（<左>...<右>）は右側の変更だけを見る" harness "$THREE_SIDE...HEAD"

echo "== 読めない範囲は非ゼロ"
expect_fail "無いリビジョン" 1 "deadbeef..HEAD"
expect_fail "右側が無いリビジョン" 1 "$BASE..nope"
expect_fail "片側の省略（..HEAD）" 1 "..HEAD"
expect_fail "右側の省略（BASE..）" 1 "$BASE.."
expect_fail "範囲でない1つのリビジョン" 1 "$BASE"
expect_fail "オプションに見える引数" 2 "--cached"
expect_fail "引数なし" 2
expect_fail "引数が多い" 2 "$BASE..HEAD" extra
(cd "$WORK" && bash "$SRC" "HEAD~1..HEAD" >"$WORK/out" 2>/dev/null); nrc=$?
if [ "$nrc" -eq 1 ] && [ ! -s "$WORK/out" ]; then ok "git リポジトリの外は終了コード 1"; else ng "git リポジトリの外で rc=$nrc"; fi

echo "== --worktree のモード"
gc checkout -q -B wt "$BASE"
expect "変更が無ければ all（迷う側に倒す）" all --worktree "$BASE"
put app/Models/User.php changed
expect "未コミットの Laravel のファイルの変更だけで all" all --worktree "$BASE"
gc checkout -q -- app/Models/User.php
put app/Http/New.php
expect "追跡外の Laravel のファイルだけで all" all --worktree "$BASE"
rm -f "$repo/app/Http/New.php"; rmdir "$repo/app/Http"
put docs/a.md changed; put .agents/plans/new.md
expect "ハーネスだけの未コミットの変更（変更と追跡外）で harness" harness --worktree "$BASE"
put docs/sample.php '<?php'
expect "追跡外の docs/sample.php だけで all（Pint が読む）" all --worktree "$BASE"
rm -f "$repo/docs/sample.php"
gc add docs/a.md
put vendor/autoload.php; put .env APP_PORT=1; put .agents/state/verify/latest.json '{}'
expect "無視されたファイル（vendor・.env・.agents/state）は見ない" harness --worktree "$BASE"
put routes/web.php staged; gc add routes/web.php; put routes/web.php  # index だけ変え、作業ツリーは BASE と同じ内容に戻す
expect "index にだけある Laravel のファイルの変更でも all" all --worktree "$BASE"
gc reset -q -- routes/web.php
put scripts/verify.sh y; commit wt-commit
expect "開始コミットの後のコミット済みの変更も見る" all --worktree "$BASE"
expect_fail "読めない開始コミット" 1 --worktree deadbeef
expect_fail "開始コミットが無い" 2 --worktree
expect_fail "範囲を --worktree に渡す" 1 --worktree "$BASE..HEAD"

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

#!/usr/bin/env bash
# 単位の完了に要る verify.sh のグループを、変わったパスから機械的に決める（ExecPlan 006 U4。execplan-run の検証で使う）
#
#   bash .agents/skills/execplan-run/required-groups.sh <リビジョンの範囲>          # 例: <開始コミット>..HEAD / origin/main...HEAD
#   bash .agents/skills/execplan-run/required-groups.sh --worktree <開始コミット>   # 開始コミットから作業ツリーまで（実装役がコミット前に使う）
#
# 出力（1行）: harness … 変わったパスがすべて下の HARNESS_ONLY の中（verify.sh --group harness の完全な実行で足りる）
#              all     … 1つでも外れた、または変わったパスが1つも無い（全スイートの verify.sh が要る）
# 迷う側は all に倒す: 許可リストは狭く持ち、知らないパス・新しいトップレベルのパスは all になる。
#
# 変わったパスの読み方:
#   - 範囲のモード: git diff --name-status --no-renames（リネームは消したパスと足したパスの2つに分かれるので、
#     リネーム元とリネーム先の両方を判定する）
#   - --worktree のモード: 開始コミットと作業ツリーの差分・開始コミットと index の差分（コミット済み・index・未コミットを
#     含む）と、追跡外のファイル
#     （git ls-files --others --exclude-standard。無視されたファイルは除く）
#
# 終了コード: 0 判定した / 1 範囲・開始コミットが読めない（git が失敗した）/ 2 使い方の誤り
#
# 検証は .agents/skills/execplan-run/tests/test-required-groups.sh（一時 Git リポジトリのフィクスチャ）。
#
# 実装の注意: `git … | grep -q` の形にしない（pipefail の下で SIGPIPE が「一致しない」になる）。出力は変数に取ってから見る。

set -uo pipefail

# ハーネスだけで足りるパス（verify.sh の laravel のグループのスイートが読まないもの）。ここが唯一の一覧。
# 末尾が / のものはその下のすべて、それ以外は完全一致。ルートの *.md は AGENTS.md を除いて別に扱う（下の is_harness_only）。
# 入れないもの: AGENTS.md（ExecPlan 006 U7 の用語の検査が読む）・scripts/verify.sh（スイートの一覧と判定）・
# scripts/laravel-run.sh（Laravel のスイートの実行）・.github/（ci.yml を含む）・Laravel のファイル・
# ルートの設定ファイル（.gitignore・.editorconfig など）。ハーネスのスクリプトは1本ずつ書く（新しいスクリプトは足すまで all）
# どこにあっても *.php は入れない（下の is_harness_only が一覧より先に all にする）: laravel-pint（pint --test）は
# ドットで始まるディレクトリの外の *.php をすべて読み、pint.json は preset だけで除外を足せない。docs/ の下の *.php も
# 読まれるので、docs/ を許可しても *.php は harness にしない（ドットのディレクトリの下も、狭い側に倒して all）
# 見直す時期: laravel のグループにスイートを足す単位（と、既存の laravel のスイートが読むパスを広げる単位）で、
# そのスイートがこの一覧のパスを読まないかを確かめ、読むならここから外すか除外を足す
# 見直しの記録: ExecPlan 006 U6（laravel-build）。Tailwind の自動のソース検出は Vite のルート以下（docs/・.agents/・
# ルートの *.md を含む）を読むが、resources/css/app.css の source(none) で止め、@source は resources/views だけ
# （tests/Feature/FrontendBuildTest.php が許可リストで固定）。ビルドが読むのは resources/・vite.config.js・package*.json・
# .nvmrc・.npmrc と scripts/compare-build.sh・scripts/laravel-run.sh で、どれもこの一覧に無いので変えない
# 見直しの記録: ExecPlan 006 U7（laravel-arch と、laravel-pest の用語の検査）。Arch が読むのは composer.json の autoload の
# 名前空間（app/・database/factories/・database/seeders/・tests/）と phpunit.xml・composer.json・vendor/、用語の検査が読むのは
# AGENTS.md（上のとおり一覧に入れない）と app/・config/・database/・resources/・routes/・tests/ で、どれもこの一覧に無いので変えない
# 見直しの記録: ExecPlan 006 U8（laravel-browser）。ブラウザテストが読むのは tests/・phpunit.xml・package*.json・compose.yaml・
# vendor/ と、トップページが使う Laravel のファイル（app/・config/・resources/・routes/・public/）で、どれもこの一覧に無いので変えない
HARNESS_ONLY=(
  .agents/
  .claude/
  .githooks/
  docs/
  scripts/after-commit-reminder.sh
  scripts/merge-pr.sh
  scripts/setup-git-hooks.sh
  scripts/tests/test-laravel-run.sh
  scripts/tests/test-merge-pr.sh
  scripts/tests/test-verify.sh
)

usage() { sed -n '2,5p' "$0" | sed 's/^# \{0,1\}//' >&2; exit 2; }
die() { echo "required-groups.sh: $*" >&2; exit 1; }

is_harness_only() { # is_harness_only <リポジトリのルートからのパス>
  local p=$1 a
  case "$p" in
    *.php) return 1 ;;  # Pint が読む（上の注記）
    AGENTS.md) return 1 ;;
    */*) ;;
    *.md) return 0 ;;
  esac
  for a in "${HARNESS_ONLY[@]}"; do
    case "$a" in
      */) [ "${p#"$a"}" != "$p" ] && return 0 ;;
      *) [ "$p" = "$a" ] && return 0 ;;
    esac
  done
  return 1
}

commit_of() { # commit_of <リビジョン>: コミットとして読めれば 0
  case "$1" in ''|-*) return 1 ;; esac
  git rev-parse -q --verify "$1^{commit}" >/dev/null 2>&1
}

[ $# -ge 1 ] || usage
mode=range
if [ "$1" = --worktree ]; then
  mode=worktree; shift
fi
[ $# -eq 1 ] || usage
arg=$1
case "$arg" in -*) usage ;; esac

top=$(git rev-parse --show-toplevel 2>/dev/null) || die "git リポジトリの中で実行する"
cd "$top" || die "リポジトリのルートへ移れない: $top"

tmp=$(mktemp) || die "一時ファイルを作れない"
trap 'rm -f "$tmp"' EXIT

if [ "$mode" = range ]; then
  # 範囲は <左>..<右> か <左>...<右> だけを受け付ける（片側の省略や1つのリビジョンは、作業ツリーとの差分などに
  # 化けるので読めないものとして扱う）
  case "$arg" in
    *...*) left=${arg%%...*} right=${arg#*...} ;;
    *..*) left=${arg%%..*} right=${arg#*..} ;;
    *) die "範囲は <左>..<右> か <左>...<右> で渡す: $arg" ;;
  esac
  commit_of "$left" || die "範囲の左側をコミットとして読めない: $left"
  commit_of "$right" || die "範囲の右側をコミットとして読めない: $right"
  git -c core.quotePath=false diff --no-ext-diff --no-renames --name-status -z "$arg" -- >"$tmp" \
    || die "git diff が失敗した: $arg"
  # -z の --name-status は「状態 NUL パス NUL」の並び（--no-renames なのでパスは常に1つ）
  paths=()
  expect=status
  while IFS= read -r -d '' field; do
    if [ "$expect" = status ]; then
      case "$field" in [ACDMTUX]*) ;; *) die "git diff の出力を読めない（状態: $field）" ;; esac
      expect=path
    else
      paths+=("$field"); expect=status
    fi
  done <"$tmp"
  [ "$expect" = status ] || die "git diff の出力を読めない（パスが欠けている）"
else
  commit_of "$arg" || die "開始コミットをコミットとして読めない: $arg"
  # 作業ツリーとの差分に加え、index との差分も見る（index にだけある変更は作業ツリーとの差分に出ないが、コミットに入る）
  git -c core.quotePath=false diff --no-ext-diff --no-renames --name-only -z "$arg" -- >"$tmp" \
    || die "git diff が失敗した: $arg"
  git -c core.quotePath=false diff --cached --no-ext-diff --no-renames --name-only -z "$arg" -- >>"$tmp" \
    || die "git diff --cached が失敗した: $arg"
  git -c core.quotePath=false ls-files -z --others --exclude-standard >>"$tmp" \
    || die "git ls-files が失敗した"
  paths=()
  while IFS= read -r -d '' field; do paths+=("$field"); done <"$tmp"
fi

if [ "${#paths[@]}" -eq 0 ]; then
  echo all
  exit 0
fi
for p in "${paths[@]}"; do
  is_harness_only "$p" || { echo all; exit 0; }
done
echo harness

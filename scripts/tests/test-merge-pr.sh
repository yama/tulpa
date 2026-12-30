#!/usr/bin/env bash
# scripts/merge-pr.sh のテスト（ExecPlan 004 U4）
#
# `gh` は PATH の先頭に置いた偽物に丸ごと差し替える（読み取りだけ偽物でマージだけ本物、という形にしない）。
# 偽の gh はフィクスチャのディレクトリから応答を返し、呼ばれた引数をすべて記録する。
# `git` は一時リポジトリ（bare の origin と、その clone）で本物を使う。
# 条件を1つずつ欠かしたフィクスチャで、マージせず非ゼロで終わり、欠けた条件を表示することを確かめる。
#
#   bash scripts/tests/test-merge-pr.sh

set -uo pipefail

SRC_DIR=$(cd "$(dirname "$0")/.." && pwd)
SRC="$SRC_DIR/merge-pr.sh"
REPO_ROOT=$(cd "$SRC_DIR/.." && pwd)
[ -f "$SRC" ] || { echo "merge-pr.sh が無い: $SRC" >&2; exit 1; }

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
ng() { fail=$((fail + 1)); echo "  NG   $1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT
G=(git -c user.name=t -c user.email=t@example.invalid -c commit.gpgsign=false -c core.hooksPath= -c init.defaultBranch=main)

# --- 一時リポジトリ ---------------------------------------------------------------
# main: merge-pr.sh と ExecPlan（031 は標準、032 は厳格。001・002 は書式導入前の番号なので使わない）
# 作業ブランチ: feature/x（docs だけ）・plan/032-strict（厳格の ExecPlan の作業ブランチ）・
#               feature/touch（厳格の ExecPlan を別のブランチから変える）・feature/relax（厳格→標準）
origin="$WORK/origin.git" repo="$WORK/repo"
"${G[@]}" init -q --bare "$origin"
"${G[@]}" init -q "$repo"
mkdir -p "$repo/scripts" "$repo/.agents/plans" "$repo/docs"
cp "$SRC" "$repo/scripts/merge-pr.sh"
# ExecPlan は plans.py のテストの雛形（make_plan）で作り、lint を通る形にする。merge-pr.sh は main の plans.py で読む
mkdir -p "$repo/.agents/scripts"
cp "$REPO_ROOT/.agents/scripts/plans.py" "$repo/.agents/scripts/plans.py"
mkplan() { # mkplan '<make_plan の引数の JSON>' [置き換え前 置き換え後]… → ExecPlan の本文
  python3 -I -c '
import json, sys
sys.path.insert(0, sys.argv[1])
import test_plans
text = test_plans.make_plan(**json.loads(sys.argv[2]))
pairs = sys.argv[3:]
for old, new in zip(pairs[0::2], pairs[1::2]):
    assert text.count(old) == 1, (old, text.count(old))
    text = text.replace(old, new)
sys.stdout.write(text)' "$REPO_ROOT/.agents/scripts/tests" "$@"
}
IMP_HDR='"レビュー強度": "重要 — テスト", "Scope": "`app/`・`tests/`", "Excluded": "`docs/`"'
IMP_TODO="{\"status\": \"in_progress\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$IMP_HDR}}"
IMP_DONE="{\"status\": \"done\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$IMP_HDR}}"
STRICT_HDR='"header_override": {"レビュー強度": "厳格 — テスト"}'
mkplan '{"status": "in_progress"}' >"$repo/.agents/plans/plan-031-standard.md"
mkplan "{\"status\": \"in_progress\", $STRICT_HDR}" >"$repo/.agents/plans/plan-032-strict.md"
mkplan "$IMP_TODO" >"$repo/.agents/plans/plan-004-important.md"
# 006 は題に改ページを入れた厳格（lint が拒む。読めない ExecPlan は人のマージ）
mkplan "{\"status\": \"in_progress\", $STRICT_HDR}" '# テスト用の ExecPlan' $'# 改ページ\f' >"$repo/.agents/plans/plan-006-ff.md"
# 013 は人の名前の了承の標準。017 は done の重要。018 は Scope に `/` で終わらないファイルを持つ重要
mkplan '{"status": "in_progress", "header_override": {"Scope": "`app/`", "Excluded": "なし"}}' >"$repo/.agents/plans/plan-013-std.md"
mkplan "$IMP_DONE" >"$repo/.agents/plans/plan-017-done.md"
mkplan "{\"status\": \"in_progress\", \"approved\": \"2026-12-21 yama\", \"header_override\": {\"レビュー強度\": \"重要 — テスト\", \"Scope\": \"\`config/app.php\`・\`app/\`\", \"Excluded\": \"なし\"}}" >"$repo/.agents/plans/plan-018-file.md"
# 020 は Scope の中に Excluded のある重要。021 は main で人の再了承を待つ重要
LEGACY_HDR='"レビュー強度": "重要 — テスト", "Scope": "`app/`", "Excluded": "`app/Legacy/`"'
mkplan "{\"status\": \"in_progress\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$LEGACY_HDR}}" >"$repo/.agents/plans/plan-020-legacy.md"
WAIT_PROGRESS='"progress": ["- [x] U1: （2026-12-21 10:00 JST）最初の単位", "- [ ] U2: 次の単位"]'
mkplan "{\"status\": \"paused\", \"approved\": \"2026-12-21 yama\", \"next_actor\": \"human — 再了承: 受け入れ条件を緩める\", $WAIT_PROGRESS, \"header_override\": {$IMP_HDR}}" >"$repo/.agents/plans/plan-021-wait.md"
# 022 は Excluded のディレクトリを `/` なしで書いた重要（Excluded は配下も除く向きに読む）
NOSLASH_HDR='"レビュー強度": "重要 — テスト", "Scope": "`app/`", "Excluded": "`app/Legacy`"'
mkplan "{\"status\": \"in_progress\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$NOSLASH_HDR}}" >"$repo/.agents/plans/plan-022-noslash.md"
# 023 は認証の中心のパス（守りのパス）と、app/Models/・app/Policies/ を Scope に持つ重要
# 認証の中心のパスは merge-pr.sh から読まずに書き下す（一覧から項目が消えたら落ちるように）
AUTH_PATHS=(app/Http/Middleware/ app/Http/Controllers/Auth/ app/Http/Requests/LoginRequest.php app/Providers/ bootstrap/
  config/auth.php config/session.php app/Enums/UserRole.php app/Actions/CreateFirstOwner.php
  app/Console/Commands/CreateOwnerCommand.php tests/Feature/UserRoleTest.php)
AUTH_SCOPE=$(printf '`%s`・' "${AUTH_PATHS[@]}")'`app/Models/`・`app/Policies/`'
AUTH_HDR="\"レビュー強度\": \"重要 — テスト\", \"Scope\": \"$AUTH_SCOPE\", \"Excluded\": \"なし\""
mkplan "{\"status\": \"in_progress\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$AUTH_HDR}}" >"$repo/.agents/plans/plan-023-auth.md"
mkdir -p "$repo/app/Providers"
printf '%s\n' '<?php' 'class MovedProvider {}' >"$repo/app/Providers/MovedProvider.php"
# 040〜047 は計画の PR の判定に使う: 040・041 は未了承、042・043 は了承済みで着手前、044・045 は paused、046 は done の厳格、047 は未了承の標準
gplan() { # gplan <強度> <status> <approved> [next_actor（空なら既定）] [置き換え前 置き換え後]… → Scope が app/・tests/ の ExecPlan
  local strength=$1 status=$2 approved=$3 next=${4:-}; shift 3; [ $# -gt 0 ] && shift
  local extra=""
  [ -n "$next" ] && extra=", \"next_actor\": \"$next\""
  [ "$status" = paused ] && extra="$extra, \"progress\": [\"- [x] U1: （2026-12-21 10:00 JST）最初の単位\", \"- [ ] U2: 次の単位\"]"
  mkplan "{\"status\": \"$status\", \"approved\": \"$approved\"$extra, \"header_override\": {\"レビュー強度\": \"$strength — テスト\", \"Scope\": \"\`app/\`・\`tests/\`\", \"Excluded\": \"なし\"}}" "$@"
}
OK_DATE='2026-12-21 yama' NEW_DATE='2026-12-28 yama'
gplan 重要 todo 未 >"$repo/.agents/plans/plan-040-imp-wait.md"
gplan 厳格 todo 未 >"$repo/.agents/plans/plan-041-strict-wait.md"
gplan 重要 todo "$OK_DATE" >"$repo/.agents/plans/plan-042-imp-ready.md"
gplan 厳格 todo "$OK_DATE" >"$repo/.agents/plans/plan-043-strict-ready.md"
gplan 重要 paused "$OK_DATE" >"$repo/.agents/plans/plan-044-imp-paused.md"
gplan 厳格 paused "$OK_DATE" >"$repo/.agents/plans/plan-045-strict-paused.md"
gplan 厳格 done "$OK_DATE" >"$repo/.agents/plans/plan-046-strict-done.md"
gplan 標準 todo 未 >"$repo/.agents/plans/plan-047-std-wait.md"
mkdir -p "$repo/docs/architecture"
printf '%s\n' '# 設計書' 1 2 3 >"$repo/docs/architecture/design.md"
printf '%s\n' '<?php' 'class MovedDoc {}' >"$repo/app/MovedDoc.php"
echo base >"$repo/docs/a.md"
"${G[@]}" -C "$repo" add -A
"${G[@]}" -C "$repo" commit -qm base
# origin の URL は GitHub の形にし、insteadOf で一時の bare リポジトリへ向ける
# （merge-pr.sh は origin の URL から owner/name を求めて gh に渡す）
"${G[@]}" -C "$repo" remote add origin https://github.com/o/r.git
"${G[@]}" -C "$repo" config url."$origin".insteadOf https://github.com/o/r.git
"${G[@]}" -C "$repo" push -q origin main

# 差分の同異: Codex が見たコミット C と head の組を作り、pairs.tsv に「名前・C・head・ブランチ・期待」を書く。
# 期待は same（同じ差分）か diff（同じと見なさない）
pairs="$WORK/pairs.tsv"
g() { "${G[@]}" -C "$repo" "$@"; }
commit() { g add -A && g commit -qm "$1" && g rev-parse HEAD; }
pair() { # pair <名前> <C> <期待>: 今のブランチの HEAD を head として push し、main へ戻る
  g push -q -f origin HEAD
  printf '%s\t%s\t%s\t%s\t%s\n' "$1" "$2" "$(g rev-parse HEAD)" "$(g branch --show-current)" "$3" >>"$pairs"
  g checkout -q main
}
block=$'start\n  a\n  b\n  c\nend'
printf '%s\n' "$block" "$block" "$block" {1..20} >"$repo/docs/long.md"
printf 'a\0b' >"$repo/docs/bin"
commit long >/dev/null; fork=$(g rev-parse HEAD)
topic() { # topic <ブランチ>: main が進む前の地点から切り、PR の変更を1つ積む
  g checkout -q -b "$1" "$fork"
  sed -i '0,/  c/s//  c\n  added/' "$repo/docs/long.md"
  printf 'a\0c' >"$repo/docs/bin"
  commit "$1"
}
# main を進める: PR と同じファイルの離れた箇所（行番号がずれる）と、別のファイル
sed -i '1i top' "$repo/docs/long.md"; sed -i 's/^20$/twenty/' "$repo/docs/long.md"
echo other >"$repo/docs/b.md"
commit advance >/dev/null; g push -q origin main
sync() { g merge -q --no-edit main >/dev/null; }
early=$(topic pair/merge); echo more >"$repo/docs/c.md"; C=$(commit more); sync; pair "main の取り込みだけ" "$C" same
SHA_SYNCED=$(tail -1 "$pairs" | cut -f3) SEEN_SAME=$C SEEN_OLD=$early
C=$(topic pair/rebase); g rebase -q main; pair "main の上への積み直しだけ" "$C" same
C=$(topic pair/revert); echo x >"$repo/docs/c.md"; commit x >/dev/null; g revert --no-edit HEAD >/dev/null; pair "足した変更を打ち消した" "$C" same
C=$(topic pair/more); sync; echo x >>"$repo/docs/b.md"; commit x >/dev/null; pair "取り込みの後に変更を足した" "$C" diff
C=$(topic pair/space); sync; sed -i 's/^  added$/   added/' "$repo/docs/long.md"; commit x >/dev/null; pair "空白だけの違い" "$C" diff
C=$(topic pair/eol); sync; sed -i 's/^  added$/  added /' "$repo/docs/long.md"; commit x >/dev/null; pair "行末の空白だけの違い" "$C" diff
C=$(topic pair/binary); sync; printf 'a\0d' >"$repo/docs/bin"; commit x >/dev/null; pair "バイナリの中身の違い" "$C" diff
C=$(topic pair/mode); sync; chmod +x "$repo/docs/long.md"; commit x >/dev/null; pair "実行権限の違い" "$C" diff
C=$(topic pair/moved); sync
python3 -I - "$repo/docs/long.md" <<'PY'
import sys
text = open(sys.argv[1]).read().replace("  added\n", "")
at = text.index("  c\n", text.index("  c\n") + 4) + 4   # 2つ目のブロック（1つ目と前後3行が同じ）
open(sys.argv[1], "w").write(text[:at] + "  added\n" + text[at:])
PY
commit x >/dev/null; pair "同じ変更を、前後の行が同じ別の箇所へ移した" "$C" diff
topic pair/unknown >/dev/null; pair "C が手元に無い" "$(printf '1%.0s' {1..40})" diff
# main が PR の変更のそば（差分の前後の行）の字下げだけを変えた: 衝突せず、木も一致するが、差分の前後の行が違う
C=$(topic pair/context)
g checkout -q main; sed -i '0,/^  a$/s//    a/' "$repo/docs/long.md"; commit indent >/dev/null; g push -q origin main
g checkout -q pair/context; sync; pair "main が変更のそばの字下げを変えた" "$C" diff
g revert --no-edit HEAD >/dev/null; g push -q origin main
# main に PR の変更の一部（バイナリ）だけが先に入った: 取り込みだけでも PR の差分は変わる
C=$(topic pair/part)
g checkout -q main; printf 'a\0c' >"$repo/docs/bin"; commit part >/dev/null; g push -q origin main
g checkout -q pair/part; sync; pair "main に PR の変更の一部が先に入った" "$C" diff

branch() { # branch <名前> <ファイル> <内容> → SHA
  "${G[@]}" -C "$repo" checkout -q -b "$1" main
  printf '%s\n' "$3" >"$repo/$2"
  "${G[@]}" -C "$repo" add -A
  "${G[@]}" -C "$repo" commit -qm "$1"
  "${G[@]}" -C "$repo" push -q origin "$1"
  "${G[@]}" -C "$repo" rev-parse HEAD
  "${G[@]}" -C "$repo" checkout -q main
}
SHA_X=$(branch feature/x docs/a.md changed)
SHA_PLAN=$(branch plan/032-strict docs/a.md plan-work)
SHA_TOUCH=$(branch feature/touch .agents/plans/plan-032-strict.md "$(mkplan "{\"status\": \"in_progress\", $STRICT_HDR}" '## Decision Log'$'\n\n本文' '## Decision Log'$'\n\n変えた')")
SHA_RELAX=$(branch feature/relax .agents/plans/plan-032-strict.md "$(mkplan '{"status": "in_progress", "header_override": {"レビュー強度": "標準 — 下げた"}}')")
# head 側だけが厳格: 新しい厳格の ExecPlan を足す PR と、標準から厳格へ上げる PR
SHA_NEWSTRICT=$(branch feature/new-strict .agents/plans/plan-003-new.md "$(mkplan "{$STRICT_HDR}")")
SHA_RAISE=$(branch feature/raise .agents/plans/plan-031-standard.md "$(mkplan '{"status": "in_progress", "header_override": {"レビュー強度": "厳格 — 上げた"}}')")

# 重要の ExecPlan（agent-authority.md「自律マージの条件」7）
imp_branch() { # imp_branch <名前> <ExecPlan> <ExecPlan の中身（空なら変えない）> <変えるファイル（パス=中身 で中身を指定）…> → SHA
  local name=$1 plan=$2 body=$3; shift 3
  "${G[@]}" -C "$repo" checkout -q -b "$name" main
  [ -n "$body" ] && printf '%s\n' "$body" >"$repo/$plan"
  local f p c
  for f in "$@"; do
    case $f in *=*) p=${f%%=*}; c=${f#*=} ;; *) p=$f; c=$name ;; esac
    mkdir -p "$repo/$(dirname "$p")"; printf '%s\n' "$c" >"$repo/$p"
  done
  "${G[@]}" -C "$repo" add -A
  "${G[@]}" -C "$repo" commit -qm "$name"
  "${G[@]}" -C "$repo" push -q origin "$name"
  "${G[@]}" -C "$repo" rev-parse HEAD
  "${G[@]}" -C "$repo" checkout -q main
}
P4=.agents/plans/plan-004-important.md
done4() { mkplan "$IMP_DONE" "$@"; }   # 全単位を終えた 004（置き換えを足せる）
DL=$'## Decision Log\n\n本文'
SHA_IMP=$(imp_branch plan/004-imp $P4 "$(done4 "$DL" "$DL"$'\n- 記録を足した')" app/x.php tests/XTest.php)
SHA_IMP_PAUSED=$(imp_branch plan/004-paused $P4 "$(mkplan "{\"status\": \"paused\", \"approved\": \"2026-12-21 yama\", \"progress\": [\"- [x] U1: （2026-12-21 10:00 JST）最初の単位\", \"- [ ] U2: 次の単位\"], \"header_override\": {$IMP_HDR}}")" app/x.php)
SHA_IMP_INPROG=$(imp_branch plan/004-inprog $P4 "" app/x.php)
SHA_IMP_OUT=$(imp_branch plan/004-out $P4 "$(done4)" app/x.php docs/a.md)
SHA_IMP_LANG=$(imp_branch plan/004-lang $P4 "$(done4)" app/x.php lang/ja.php)
SHA_IMP_AUTH=$(imp_branch plan/004-auth $P4 "$(done4)" app/x.php app/Policies/XPolicy.php)
DOWN_HDR='"レビュー強度": "標準 — 下げた", "Scope": "`app/`・`tests/`", "Excluded": "`docs/`"'
SHA_IMP_DOWN=$(imp_branch plan/004-down $P4 "$(mkplan "{\"status\": \"done\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$DOWN_HDR}}")" app/x.php lang/ja.php)
SHA_IMP_NOSLASH=$(imp_branch plan/022-ns .agents/plans/plan-022-noslash.md "$(mkplan "{\"status\": \"done\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$NOSLASH_HDR}}")" app/x.php app/Legacy/x.php)
U2_DONE='- [x] U2: （2026-12-16 11:00 JST）次の単位'
SHA_IMP_UNIT_DROP=$(imp_branch plan/004-unit-drop $P4 "$(done4 $'\n'"$U2_DONE" '')" app/x.php)
SHA_IMP_UNIT_ADD=$(imp_branch plan/004-unit-add $P4 "$(done4 "$U2_DONE" "$U2_DONE"$'\n- [x] U3: （2026-12-16 12:00 JST）足した単位')" app/x.php)
SHA_IMP_LEGACY=$(imp_branch plan/020-legacy .agents/plans/plan-020-legacy.md "$(mkplan "{\"status\": \"done\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$LEGACY_HDR}}")" app/x.php app/Legacy/x.php)
SHA_IMP_WAITBASE=$(imp_branch plan/021-w .agents/plans/plan-021-wait.md "$(mkplan "{\"status\": \"paused\", \"approved\": \"2026-12-21 yama\", $WAIT_PROGRESS, \"header_override\": {$IMP_HDR}}")" app/x.php)
SHA_IMP_STRICT=$(imp_branch plan/004-strict $P4 "$(done4 '重要 — テスト' '厳格 — 上げた')" app/x.php)
SHA_IMP_NEW=$(branch feature/imp-new .agents/plans/plan-010-new.md "$(mkplan "$IMP_TODO")")
SHA_IMP_RAISE=$(branch feature/imp-raise .agents/plans/plan-013-std.md "$(mkplan '{"status": "in_progress", "approved": "2026-12-21 yama", "header_override": {"レビュー強度": "重要 — 上げた", "Scope": "`app/`", "Excluded": "なし"}}')")
SHA_IMP_E1=$(imp_branch plan/013-e1 .agents/plans/plan-013-std.md "$(mkplan '{"status": "done", "header_override": {"Scope": "`app/`", "Excluded": "なし"}}' "$DL" "$DL"$'\n\nレビュー強度: 重要 — 本文の行')" app/x.php)
SHA_IMP_DONEBASE=$(imp_branch plan/017-d .agents/plans/plan-017-done.md "" app/x.php)
SHA_FILE_OK=$(imp_branch plan/018-ok .agents/plans/plan-018-file.md "$(mkplan "{\"status\": \"done\", \"approved\": \"2026-12-21 yama\", \"header_override\": {\"レビュー強度\": \"重要 — テスト\", \"Scope\": \"\`config/app.php\`・\`app/\`\", \"Excluded\": \"なし\"}}")" config/app.php)
SHA_FILE_X=$(imp_branch plan/018-x .agents/plans/plan-018-file.md "$(mkplan "{\"status\": \"done\", \"approved\": \"2026-12-21 yama\", \"header_override\": {\"レビュー強度\": \"重要 — テスト\", \"Scope\": \"\`config/app.php\`・\`app/\`\", \"Excluded\": \"なし\"}}")" config/app.phpx)
SHA_IMP_PROSE=$(branch feature/imp-prose .agents/plans/plan-019-prose.md "$(mkplan '{"status": "in_progress", "approved": "2026-12-21 yama", "header_override": {"レビュー強度": "重要 — テスト", "Scope": "`app/`（`app/Auth/` を除く）"}}')")
SHA_FF=$(branch plan/006-ff docs/a.md ff-work)
SHA_LS=$(branch feature/new-ls .agents/plans/plan-011-ls.md "$(mkplan "{$STRICT_HDR}" '# テスト用の ExecPlan' $'# 行区切り\u2028')")
SHA_OUT=$(branch feature/new-out .agents/plans/plan-012-out.md "$(mkplan '{}' $'GitHub: 未同期\n' $'GitHub: 未同期\nレビュー強度: 厳格 — 窓の外\n')")
SHA_BODYSTRICT=$(branch feature/body-strict .agents/plans/plan-015-body.md "$(mkplan '{}' "$DL" "$DL"$'\n\nレビュー強度: 厳格 — 本文の行')")

# 認証の中心のパス（守りのパス）を変える PR。head の ExecPlan は done で、変更はすべて Scope の中
P23=.agents/plans/plan-023-auth.md
AUTH_DONE=$(mkplan "{\"status\": \"done\", \"approved\": \"2026-12-21 yama\", \"header_override\": {$AUTH_HDR}}")
auth_file() { case $1 in */) printf '%sAdded.php' "$1" ;; *) printf '%s' "$1" ;; esac; }   # 一覧の項目 → 変えるファイル
SHA_AUTH=()
for i in "${!AUTH_PATHS[@]}"; do
  SHA_AUTH[i]=$(imp_branch "plan/023-auth-$i" $P23 "$AUTH_DONE" "$(auth_file "${AUTH_PATHS[i]}")")
done
SHA_AUTH_OTHER=$(imp_branch plan/023-other $P23 "$AUTH_DONE" app/Models/Client.php app/Policies/ClientPolicy.php)
SHA_AUTH_USER=$(imp_branch plan/023-user $P23 "$AUTH_DONE" app/Models/User.php)
SHA_AUTH_USERTEST=$(imp_branch plan/023-user-test $P23 "$AUTH_DONE" app/Models/User.php tests/Feature/UserRoleTest.php)
SHA_MW_NEW=$(imp_branch feature/mw-new "" "" app/Http/Middleware/Added.php)
g checkout -q -b feature/provider-moved main
mkdir -p "$repo/app/Support"; g mv app/Providers/MovedProvider.php app/Support/MovedProvider.php
SHA_MOVED=$(commit provider-moved); g push -q origin feature/provider-moved; g checkout -q main

# --- 偽の gh --------------------------------------------------------------------------
# 準備に失敗したら直ちに中止する（偽の gh が置けないと、PATH の後ろの本物の gh が呼ばれる）
mkdir -p "$WORK/bin" || { echo "偽の gh のディレクトリを作れない" >&2; exit 1; }
cat >"$WORK/bin/gh" <<'EOF' || { echo "偽の gh を作れない" >&2; exit 1; }
#!/usr/bin/env python3
# 偽の gh。フィクスチャ（bin/fixture-dir に書いたディレクトリ）から応答を返し、引数を calls.log に記録する
# o/r の main の ref は、本物の o/r にあたる bare の origin（bin/origin-dir）の main を返す
import json, os, re, subprocess, sys
here = os.path.dirname(os.path.abspath(__file__))
fx = open(os.path.join(here, "fixture-dir")).read().strip()
args = sys.argv[1:]
with open(os.path.join(fx, "calls.log"), "a") as log:
    log.write(json.dumps(args) + "\n")

def load(name):
    with open(os.path.join(fx, name)) as handle:
        return json.load(handle)

def fail(message):
    sys.stderr.write(message + "\n")
    sys.exit(1)

def pages(items, paginate):
    # gh api --paginate はページごとの配列を続けて出す。付けなければ最初の100件だけ
    chunks = [items[i:i + 100] for i in range(0, len(items), 100)] or [[]]
    if not paginate:
        chunks = chunks[:1]
    sys.stdout.write("".join(json.dumps(c) for c in chunks))

# ホストの固定: gh api は --hostname github.com、gh pr は -R github.com/o/r でなければ失敗する
if args[:1] == ["api"]:
    if args[1:3] != ["--hostname", "github.com"]:
        fail("偽の gh: gh api のホストが github.com に固定されていない: %s" % " ".join(args))
    args = ["api"] + args[3:]
elif args[:1] == ["pr"] and args[1:2] != ["list"]:
    if "-R" not in args or args[args.index("-R") + 1] != "github.com/o/r":
        fail("偽の gh: gh pr の -R が github.com/o/r ではない: %s" % " ".join(args))
if args[:2] == ["repo", "view"]:
    print("o/r"); sys.exit(0)
if args[:2] == ["pr", "view"]:
    print(json.dumps(load("pr.json"))); sys.exit(0)
if args[:2] == ["pr", "merge"]:
    print("merged"); sys.exit(0)
if args[:2] == ["pr", "edit"]:
    sys.exit(0)
if args[:1] == ["api"]:
    rest = args[1:]
    paginate = "--paginate" in rest
    rest = [a for a in rest if a != "--paginate"]
    if rest[0] == "graphql":
        query = next(a for a in rest if a.startswith("query="))
        if "checkRuns" in query:
            print(json.dumps(load("check-apps.json"))); sys.exit(0)
        if "reviewThreads" in query:
            cursor = next((a.split("=", 1)[1] for a in rest if a.startswith("cursor=")), "first")
            print(json.dumps(load("threads-%s.json" % cursor))); sys.exit(0)
        if "timelineItems" in query:
            print(json.dumps(load("times.json"))); sys.exit(0)
        fail("偽の gh: 知らない GraphQL")
    path = rest[0].split("?", 1)[0]
    if path == "repos/o/r/git/ref/heads/main":
        if os.path.exists(os.path.join(fx, "ref-fail")):
            fail("gh: Server Error (HTTP 502)")
        origin = open(os.path.join(here, "origin-dir")).read().strip()
        sha = subprocess.run(["git", "--git-dir", origin, "rev-parse", "refs/heads/main"],
                             stdout=subprocess.PIPE, check=True).stdout.decode().strip()
        if os.path.exists(os.path.join(fx, "ref-other")):
            sha = "1" * 40
        if rest[1:] == ["--jq", ".object.sha"]:
            print(sha)
        else:
            print(json.dumps({"ref": "refs/heads/main", "object": {"sha": sha, "type": "commit"}}))
        sys.exit(0)
    if path == "repos/o/r/labels/ai-merged":
        open(os.path.join(fx, "label-called"), "w").close()
        if os.path.exists(os.path.join(fx, "label")):
            print('{"name": "ai-merged"}'); sys.exit(0)
        fail("gh: Not Found (HTTP 404)")
    m = re.fullmatch(r"repos/o/r/collaborators/([^/]+)/permission", path)
    if m:
        name = os.path.join(fx, "perm-%s" % m.group(1))
        if not os.path.exists(name):
            fail("gh: Not Found (HTTP 404)")
        body = open(name).read().strip()
        if body in ("404", "500"):
            print('{"message": "error"}')
            fail("gh: error (HTTP %s)" % body)
        print(json.dumps({"permission": body, "role_name": "custom-" + body})); sys.exit(0)
    if path == "repos/o/r/issues/5/comments" and rest[1:3] == ["--method", "POST"]:
        # 書いたコメントは次の読み取りから見える
        if os.path.exists(os.path.join(fx, "post-fail")):
            fail("gh: Forbidden (HTTP 403)")
        if len(rest) != 5 or rest[3] != "-f" or not rest[4].startswith("body="):
            fail("偽の gh: コメントの引数が違う")
        comments = load("comments.json")
        comments.append({"id": 99, "user": {"login": "yama"}, "created_at": load("stamp.json"),
                         "updated_at": load("stamp.json"), "body": rest[4][5:]})
        with open(os.path.join(fx, "comments.json"), "w") as handle:
            json.dump(comments, handle)
        print("{}"); sys.exit(0)
    if "--method" in rest:
        fail("偽の gh: 知らない書き込み: %s" % " ".join(args))
    if path.endswith("/comments"):
        # comments-late.json があれば、後から判定が付いた形を返す:
        # late-from（N 回目の取得から）か、late-after-label（ラベルの確認＝最後の確認の後から）
        count_file = os.path.join(fx, "comments-count")
        count = int(open(count_file).read()) + 1 if os.path.exists(count_file) else 1
        with open(count_file, "w") as handle:
            handle.write(str(count))
        name = "comments.json"
        late_from = os.path.join(fx, "late-from")
        if os.path.exists(late_from) and count >= int(open(late_from).read()):
            name = "comments-late.json"
        if os.path.exists(os.path.join(fx, "late-after-label")) and os.path.exists(os.path.join(fx, "label-called")):
            name = "comments-late.json"
        pages(load(name), paginate); sys.exit(0)
    for suffix, name in (("/files", "files.json"), ("/reviews", "reviews.json")):
        if path.endswith(suffix):
            pages(load(name), paginate); sys.exit(0)
fail("偽の gh: 知らない呼び出し: %s" % " ".join(args))
EOF
chmod +x "$WORK/bin/gh" || { echo "偽の gh に実行権限を付けられない" >&2; exit 1; }
[ -x "$WORK/bin/gh" ] || { echo "偽の gh が実行できない" >&2; exit 1; }
printf '%s\n' "$origin" >"$WORK/bin/origin-dir" || { echo "origin-dir を書けない" >&2; exit 1; }

# 時計の固定: PATH の先頭に python3 の shim を置く。merge-pr.sh が `python3 -I -`（隔離モード）で
# 判定のコードを渡したときだけ、フィクスチャに now があれば、datetime.datetime.now をその時刻に固定する
# コードを先頭に足して本物の python3 へ渡し、固定したら目印（clock-fixed）を書く。
# 環境変数（PYTHONPATH の sitecustomize など）に頼らない（merge-pr.sh は -I で読まない）。
# 総当たりのケースは目印を確かめる（固定が外れても経過時間の偶然で通らないため）
REAL_PYTHON=$(command -v python3) || { echo "python3 が無い" >&2; exit 1; }
mkdir -p "$WORK/pybin" || { echo "python3 の shim のディレクトリを作れない" >&2; exit 1; }
cat >"$WORK/clock.py" <<'EOF' || { echo "時計の固定を作れない" >&2; exit 1; }
import datetime as _datetime
def _fix_clock(fx):
    import os
    path = os.path.join(fx, "now")
    if not os.path.exists(path):
        return
    fixed = _datetime.datetime.strptime(open(path).read().strip(), "%Y-%m-%dT%H:%M:%SZ").replace(
        tzinfo=_datetime.timezone.utc)
    class FixedDateTime(_datetime.datetime):
        @classmethod
        def now(cls, tz=None):
            return fixed.astimezone(tz) if tz else fixed.replace(tzinfo=None)
    _datetime.datetime = FixedDateTime
    open(os.path.join(fx, "clock-fixed"), "w").close()
EOF
cat >"$WORK/pybin/python3" <<EOF || { echo "python3 の shim を作れない" >&2; exit 1; }
#!/usr/bin/env bash
fx=\$(cat "\$(dirname "\$0")/../bin/fixture-dir" 2>/dev/null)
if [ "\$1" = -I ] && [ "\$2" = - ] && [ -n "\$fx" ] && [ -f "\$fx/now" ]; then
  shift 2
  { cat "$WORK/clock.py"; printf '_fix_clock(%s)\n' "\$("$REAL_PYTHON" -I -c 'import json, sys; print(json.dumps(sys.argv[1]))' "\$fx")"; cat; } \
    | "$REAL_PYTHON" -I - "\$@"
  exit \$?
fi
exec "$REAL_PYTHON" "\$@"
EOF
chmod +x "$WORK/pybin/python3" || { echo "python3 の shim に実行権限を付けられない" >&2; exit 1; }

# --- フィクスチャ ----------------------------------------------------------------------
# mkfx.py <出力先> <head の SHA> <ブランチ> <場合の名前> [<自動レビューの JSON>]:
#   すべての条件を満たす既定を作り、場合ごとに1つ欠かす。JSON は自動レビューの状態を決め、「今」を固定する:
#   codex（要約コメントの [status, コミット, 更新からの分]）・asked（依頼からの分か null）・ready（Ready 化と最後の push からの分）
cat >"$WORK/mkfx.py" <<'EOF'
import datetime, json, os, sys
out, head, branch, case = sys.argv[1:5]
auto = json.loads(sys.argv[5]) if len(sys.argv) > 5 else None
os.makedirs(out, exist_ok=True)
# 秒で切り捨てる（時刻の文字列は秒まで。自動レビューのケースで merge-pr.sh の「今」をこの値に固定する）
now = datetime.datetime.now(datetime.timezone.utc).replace(microsecond=0)
def ago(minutes):   # 分の端数は秒へ丸める
    return (now - datetime.timedelta(minutes=minutes)).strftime("%Y-%m-%dT%H:%M:%SZ")
OLD = "0" * 40
PREFIX = "（AI〔独立レビュー〕が作成したコメントです）判定: "

pr = {"number": 5, "state": "OPEN", "isDraft": False, "isCrossRepository": False,
      "mergeable": "MERGEABLE", "headRefName": branch, "headRefOid": head, "baseRefName": "main",
      "statusCheckRollup": [
          {"__typename": "CheckRun", "name": "harness", "status": "COMPLETED", "conclusion": "SUCCESS"},
          {"__typename": "CheckRun", "name": "CodeRabbit", "status": "COMPLETED", "conclusion": "SUCCESS"},
          {"__typename": "StatusContext", "context": "ci/other", "state": "SUCCESS"},
          {"__typename": "CheckRun", "name": "pint-larastan", "status": "COMPLETED", "conclusion": "SUCCESS"},
          {"__typename": "CheckRun", "name": "build", "status": "COMPLETED", "conclusion": "SUCCESS"},
          {"__typename": "CheckRun", "name": "pest (mysql-8.0)", "status": "COMPLETED", "conclusion": "SUCCESS"},
          {"__typename": "CheckRun", "name": "pest (mariadb-10.6)", "status": "COMPLETED", "conclusion": "SUCCESS"},
          {"__typename": "CheckRun", "name": "browser", "status": "COMPLETED", "conclusion": "SUCCESS"}]}
files = [{"filename": "docs/a.md"}]
reviews = [{"user": {"login": "someone"}, "commit_id": OLD, "state": "COMMENTED"}]
codex = ('<!-- codex-pull-request-review-summary -->\n<!-- codex-review-state:v1 '
         '{"code_review":{"commit_sha":"%s","has_any_findings":false,"status":"completed"}} -->\n要約')
judge = lambda verdict, sha, strength="強度: 標準": PREFIX + "%s %s\n%s\n範囲 main..%s" % (verdict, sha, strength, sha)
comments = [{"id": 1, "user": {"login": "chatgpt-codex-connector[bot]"}, "created_at": ago(50), "updated_at": ago(50),
             "body": codex % head},
            {"id": 2, "user": {"login": "yama"}, "created_at": ago(20), "body": judge("合格", head)}]
perms = {"yama": "admin"}
threads = {"first": {"nodes": [{"isResolved": True}], "pageInfo": {"hasNextPage": False, "endCursor": None}}}
age = 10    # Ready 化・push からの分
ready_age = push_age = None   # Ready 化と最後の push を離すときだけ別に決める（既定は age）
label = True
# head のチェックを付けたアプリ（GraphQL の checkSuites.app.slug）。チェック名から既定を決める
app_slugs = {"CodeRabbit": "coderabbitai"}
extra_runs = []       # rollup に出ない同じ head のチェック（GraphQL でだけ見える）
apps_head = head      # GraphQL が返す head
apps_paged = False    # checkSuites に続きのページがある
runs_paged = False    # checkRuns に続きのページがある
hidden_runs = set()   # GraphQL に出さないチェック名

if case == "draft": pr["isDraft"] = True
elif case == "fork": pr["isCrossRepository"] = True
elif case == "conflict": pr["mergeable"] = "CONFLICTING"
elif case == "checks-zero": pr["statusCheckRollup"] = []
elif case == "checks-running": pr["statusCheckRollup"][0].update(status="IN_PROGRESS", conclusion=None)
elif case == "checks-failed":
    pr["statusCheckRollup"].append({"__typename": "CheckRun", "name": "lint", "status": "COMPLETED", "conclusion": "FAILURE"})
elif case == "checks-cancelled":
    pr["statusCheckRollup"].append({"__typename": "CheckRun", "name": "lint", "status": "COMPLETED", "conclusion": "CANCELLED"})
elif case in ("checks-skipped", "checks-neutral"):
    # CI のチェック（期待するチェック harness）は SUCCESS だけを成功に数える（「すべて完了して成功」）
    pr["statusCheckRollup"][0]["conclusion"] = "SKIPPED" if case == "checks-skipped" else "NEUTRAL"
elif case in ("ci-other-skipped", "ci-other-neutral"):
    # harness 以外の CI のチェックも同じ
    pr["statusCheckRollup"].append({"__typename": "CheckRun", "name": "hooks", "status": "COMPLETED",
                                    "conclusion": "SKIPPED" if case == "ci-other-skipped" else "NEUTRAL"})
elif case in ("review-check-neutral", "review-check-skipped", "review-check-spoof", "review-check-spoof-mixed",
              "review-check-head-moved", "review-check-other-app-name", "review-check-paged",
              "review-check-app-null", "review-check-not-in-graphql", "review-check-runs-paged",
              "review-check-no-typename"):
    # 自動レビュー（CodeRabbit）のチェックの NEUTRAL・SKIPPED は「未実施」。待たずに進む
    pr["statusCheckRollup"][1]["conclusion"] = "SKIPPED" if case == "review-check-skipped" else "NEUTRAL"
    if case == "review-check-spoof":
        # 同じ名前のチェックを GitHub Actions のジョブが付けた（名前だけの偽装）
        app_slugs["CodeRabbit"] = "github-actions"
    if case == "review-check-spoof-mixed":
        # 本物の CodeRabbit の NEUTRAL に加えて、同じ名前の別のアプリのチェックがある
        extra_runs.append({"name": "CodeRabbit", "status": "COMPLETED", "conclusion": "NEUTRAL",
                           "slug": "github-actions"})
    if case == "review-check-other-app-name":
        # 本物のアプリでも、一覧に無い名前のチェックは CI と同じ扱い
        pr["statusCheckRollup"][1]["name"] = "CodeRabbit Extra"
        app_slugs["CodeRabbit Extra"] = "coderabbitai"
    if case == "review-check-head-moved": apps_head = "1" * 40
    if case == "review-check-paged": apps_paged = True
    if case == "review-check-runs-paged": runs_paged = True
    if case == "review-check-app-null":
        # チェックスイートのアプリが null（付けたアプリを確かめられない）
        app_slugs["CodeRabbit"] = None
    if case == "review-check-not-in-graphql":
        # rollup には CodeRabbit の NEUTRAL があるが、GraphQL の head のチェックには出ない
        hidden_runs.add("CodeRabbit")
    if case == "review-check-no-typename":
        # __typename が無い要素は CheckRun と見なさない（アプリを確かめても本物でも例外にしない）
        del pr["statusCheckRollup"][1]["__typename"]
elif case in ("review-check-running", "review-check-queued", "review-check-running-spoof", "review-check-running-mixed"):
    # 自動レビュー（CodeRabbit）のチェックが実行中。本物なら待たずに進む
    pr["statusCheckRollup"][1].update(status="QUEUED" if case == "review-check-queued" else "IN_PROGRESS",
                                      conclusion=None)
    if case == "review-check-running-spoof": app_slugs["CodeRabbit"] = "github-actions"
    if case == "review-check-running-mixed":
        extra_runs.append({"name": "CodeRabbit", "status": "IN_PROGRESS", "conclusion": None,
                           "slug": "github-actions"})
elif case == "checks-running-and-failed":
    pr["statusCheckRollup"][0].update(status="IN_PROGRESS", conclusion=None)
    pr["statusCheckRollup"][2]["state"] = "FAILURE"
elif case == "mergeable-unknown": pr["mergeable"] = "UNKNOWN"
elif case == "review-check-failure":
    # 自動レビューのチェックの FAILURE は未実施ではない（例外は NEUTRAL・SKIPPED と実行中だけ）。
    pr["statusCheckRollup"][1]["conclusion"] = "FAILURE"
elif case == "review-check-status-neutral":
    # コミットのステータス（StatusContext）は付けたアプリを確かめられないので例外にしない
    pr["statusCheckRollup"][1] = {"__typename": "StatusContext", "context": "CodeRabbit", "state": "NEUTRAL"}
elif case == "no-harness": pr["statusCheckRollup"][0]["name"] = "lint"
elif case == "no-ci":
    pr["statusCheckRollup"] = [c for c in pr["statusCheckRollup"] if c.get("name") != "pest (mariadb-10.6)"]
elif case == "ci-failed":
    [c for c in pr["statusCheckRollup"] if c.get("name") == "pest (mariadb-10.6)"][0]["conclusion"] = "FAILURE"
elif case == "no-build":
    pr["statusCheckRollup"] = [c for c in pr["statusCheckRollup"] if c.get("name") != "build"]
elif case == "build-failed":
    [c for c in pr["statusCheckRollup"] if c.get("name") == "build"][0]["conclusion"] = "FAILURE"
elif case == "no-browser":
    pr["statusCheckRollup"] = [c for c in pr["statusCheckRollup"] if c.get("name") != "browser"]
elif case == "browser-failed":
    [c for c in pr["statusCheckRollup"] if c.get("name") == "browser"][0]["conclusion"] = "FAILURE"
elif case == "thread": threads["first"]["nodes"].append({"isResolved": False})
elif case == "thread-page2":
    threads["first"]["pageInfo"] = {"hasNextPage": True, "endCursor": "c2"}
    threads["c2"] = {"nodes": [{"isResolved": False}], "pageInfo": {"hasNextPage": False, "endCursor": None}}
elif case == "no-pass": comments = comments[:1]
elif case == "sha-other": comments[1]["body"] = judge("合格", "1" * 40)
elif case == "sha-short": comments[1]["body"] = judge("合格", head[:7])
elif case == "perm-read": perms["yama"] = "read"
elif case == "perm-none": perms["yama"] = "none"
elif case == "perm-404": perms["yama"] = "404"
elif case == "perm-error": perms["yama"] = "500"
elif case == "later-fail":
    comments.append({"id": 3, "user": {"login": "yama"}, "created_at": ago(5), "body": judge("不合格", head)})
elif case in ("late-fail-second", "late-fail-before-merge"):
    # 最初の取得の後（2回目の取得から）か、ほかの確認がすべて済んだ後に、同じ head へ不合格が付く
    late = comments + [{"id": 3, "user": {"login": "yama"}, "created_at": ago(1), "body": judge("不合格", head)}]
    with open(os.path.join(out, "comments-late.json"), "w") as handle:
        json.dump(late, handle, ensure_ascii=False)
    if case == "late-fail-second":
        with open(os.path.join(out, "late-from"), "w") as handle:
            handle.write("2")
    else:
        open(os.path.join(out, "late-after-label"), "w").close()
elif case == "outsider-pass":
    # 書き込み権限の無い人の合格は数えない（メンテナの合格が無い）
    comments[1]["user"]["login"] = "outsider"; perms = {"outsider": "read"}
elif case == "no-label": label = False
elif case == "protected-101":
    files = [{"filename": "docs/f%03d.md" % i} for i in range(100)] + [{"filename": ".github/workflows/x.yml"}]
elif case == "renamed-from-protected":
    files = [{"filename": "docs/moved.sh", "previous_filename": ".claude/hooks/old.sh", "status": "renamed"}]
elif case in ("strict-touch", "strict-relax"):
    files = [{"filename": ".agents/plans/plan-032-strict.md"}]
elif case == "strict-new": files = [{"filename": ".agents/plans/plan-003-new.md", "status": "added"}]
elif case == "strict-raise": files = [{"filename": ".agents/plans/plan-031-standard.md"}]
elif case.startswith("imp-") or case in ("strict-ff", "strict-ls", "window-out", "body-strict"):
    P4 = ".agents/plans/plan-004-important.md"
    imp_cases = {   # 場合: (変更ファイル, 合格コメントの強度)
        "imp-ok": ([P4, "app/x.php", "tests/XTest.php"], "重要"),
        "imp-paused": ([P4, "app/x.php"], "重要"),
        "imp-inprog": (["app/x.php"], "重要"),
        "imp-out": ([P4, "app/x.php", "docs/a.md"], "重要"),
        "imp-lang": ([P4, "app/x.php", "lang/ja.php"], "重要"),
        "imp-auth": ([P4, "app/x.php", "app/Policies/XPolicy.php"], "重要"),
        "imp-unit-drop": ([P4, "app/x.php"], "重要"),
        "imp-unit-add": ([P4, "app/x.php"], "重要"),
        "imp-legacy": ([".agents/plans/plan-020-legacy.md", "app/x.php", "app/Legacy/x.php"], "重要"),
        "imp-waitbase": ([".agents/plans/plan-021-wait.md", "app/x.php"], "重要"),
        "imp-strict": ([P4, "app/x.php"], "重要"),
        "imp-comment-strict": ([P4, "app/x.php", "tests/XTest.php"], "厳格"),
        "imp-down": ([P4, "app/x.php"], "標準"),
        "imp-down-imp": ([P4, "app/x.php"], "重要"),
        "imp-noslash": ([".agents/plans/plan-022-noslash.md", "app/x.php", "app/Legacy/x.php"], "重要"),
        "imp-down-out": ([P4, "app/x.php", "lang/ja.php"], "標準"),
        "imp-comment-standard": ([P4, "app/x.php", "tests/XTest.php"], "標準"),
        "imp-new": ([".agents/plans/plan-010-new.md"], "重要"),
        "imp-raise": ([".agents/plans/plan-013-std.md"], "標準"),
        "imp-e1": ([".agents/plans/plan-013-std.md", "app/x.php"], "重要"),
        "imp-donebase": (["app/x.php"], "重要"),
        "imp-file-ok": ([".agents/plans/plan-018-file.md", "config/app.php"], "重要"),
        "imp-file-x": ([".agents/plans/plan-018-file.md", "config/app.phpx"], "重要"),
        "imp-prose": ([".agents/plans/plan-019-prose.md"], "重要"),
        "strict-ff": (["docs/a.md"], "標準"),
        "strict-ls": ([".agents/plans/plan-011-ls.md"], "標準"),
        "window-out": ([".agents/plans/plan-012-out.md"], "標準"),
        "body-strict": ([".agents/plans/plan-015-body.md"], "標準"),
    }
    names, strength = imp_cases[case]
    files = [{"filename": n} for n in names]
    comments[1]["body"] = judge("合格", head, "強度: " + strength)
elif case.startswith("diff-"):
    # 変更ファイルを一時リポジトリの差分（mkfx.py の隣の diff.tsv。diff_fx が書く）から作る。場合の名前の後ろが合格コメントの強度
    files = []
    with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "diff.tsv"), encoding="utf-8") as handle:
        for line in handle.read().splitlines():
            status, *names = line.split("\t")
            files.append({"filename": names[-1]})
            if status.startswith("R"):
                files[-1].update(status="renamed", previous_filename=names[0])
    # その後ろの語は、ほかの条件の欠け（チェックの失敗・未解決のスレッド・古い head の合格）
    _, strength, *broken = case.split("-")
    line = {"important": "強度: 重要", "standard": "強度: 標準", "strict": "強度: 厳格", "none": "範囲の説明だけ",
            "unknown": "強度: 不明", "empty": "強度:"}[strength]
    comments[1]["body"] = judge("合格", "1" * 40 if broken == ["old"] else head, line)
    if broken == ["failed"]: pr["statusCheckRollup"][0]["conclusion"] = "FAILURE"
    elif broken == ["thread"]: threads["first"]["nodes"].append({"isResolved": False})
    elif broken not in ([], ["old"]): sys.exit("知らない場合: " + case)
elif case == "old-touch": files = [{"filename": ".agents/plans/plan-001-old.md"}]
elif case == "strength-important": comments[1]["body"] = judge("合格", head, "強度: 重要")
elif case == "pass-trailing":
    # 1行目に余計な語が続く（「合格 <head> ではない」）。判定として読まない
    comments[1]["body"] = PREFIX + "合格 %s ではない\n強度: 標準" % head
elif case == "pass-trailing-later":
    comments.append({"id": 3, "user": {"login": "yama"}, "created_at": ago(5),
                     "body": PREFIX + "合格 %s ではない\n強度: 標準" % head})
elif case == "rollup-null-item": pr["statusCheckRollup"].append(None)
elif case == "threads-nodes-null": threads["first"]["nodes"] = None
elif case == "strength-strict": comments[1]["body"] = judge("合格", head, "強度: 厳格")
elif case == "strength-unknown": comments[1]["body"] = judge("合格", head, "強度: 不明")
elif case == "strength-missing": comments[1]["body"] = judge("合格", head, "範囲の説明だけ")
elif case in ("ref-fail", "ref-other", "post-fail"): open(os.path.join(out, case), "w").close()
elif case not in ("ok", "strict-branch", "times-repo-null"):
    sys.exit("知らない場合: " + case)

if auto:
    # 依頼のコメントの形は、merge-pr.sh の定数を読まずに書き下す
    ask = "（AI〔merge-pr.sh〕が作成したコメントです）\n\n%s の再レビューをお願いします。\n@codex review"
    bot = {"login": "chatgpt-codex-connector[bot]"}
    comments = comments[1:]
    if auto["codex"]:
        status, sha, age = auto["codex"]
        comments.append({"id": 10, "user": bot, "created_at": ago(90), "updated_at": ago(age),
                         "body": (codex % sha).replace('"completed"', '"%s"' % status)})
    if auto["asked"] is not None:
        comments.append({"id": 20, "user": {"login": "yama"}, "created_at": ago(auto["asked"]),
                         "updated_at": ago(auto["asked"]), "body": ask % head})
    ready_age = push_age = auto["ready"]
pr["changedFiles"] = len(files)
ready_age = age if ready_age is None else ready_age
push_age = age if push_age is None else push_age
times = {"data": {"repository": {"pullRequest": {
    "createdAt": ago(max(ready_age, push_age) + 60),
    "timelineItems": {"nodes": [{"__typename": "ReadyForReviewEvent", "createdAt": ago(ready_age)}]},
    "commits": {"nodes": [{"commit": {"oid": head, "committedDate": ago(push_age + 1),
                                      "checkSuites": {"nodes": [{"createdAt": ago(push_age)}]}}}]}}}}}
if case == "times-repo-null": times = {"data": {"repository": None}}
if auto:
    with open(os.path.join(out, "now"), "w") as handle:
        handle.write(now.strftime("%Y-%m-%dT%H:%M:%SZ"))
suites = []
for item in pr["statusCheckRollup"]:
    if not isinstance(item, dict) or item.get("__typename", "CheckRun") != "CheckRun":
        continue
    if item["name"] in hidden_runs:
        continue
    run = {"name": item["name"], "status": item["status"], "conclusion": item.get("conclusion")}
    slug = app_slugs.get(item["name"], "github-actions")
    suites.append({"app": None if slug is None else {"slug": slug},
                   "checkRuns": {"pageInfo": {"hasNextPage": runs_paged}, "nodes": [run]}})
for run in extra_runs:
    suites.append({"app": {"slug": run.pop("slug")},
                   "checkRuns": {"pageInfo": {"hasNextPage": False}, "nodes": [run]}})
check_apps = {"data": {"repository": {"pullRequest": {"commits": {"nodes": [{"commit": {
    "oid": apps_head, "checkSuites": {"pageInfo": {"hasNextPage": apps_paged}, "nodes": suites}}}]}}}}}
def dump(name, value):
    with open(os.path.join(out, name), "w") as handle:
        json.dump(value, handle, ensure_ascii=False)
dump("stamp.json", ago(0)); dump("pr.json", pr); dump("files.json", files); dump("reviews.json", reviews)
dump("comments.json", comments); dump("times.json", times); dump("check-apps.json", check_apps)
for key, value in threads.items():
    dump("threads-%s.json" % key, {"data": {"repository": {"pullRequest": {"reviewThreads": value}}}})
for login, value in perms.items():
    with open(os.path.join(out, "perm-" + login), "w") as handle:
        handle.write(value)
if label:
    open(os.path.join(out, "label"), "w").close()
EOF

n=0
run() { # run <場合> <head> <ブランチ> [merge-pr.sh の引数…] → $out・$rc・$fx
  local case=$1 head=$2 br=$3; shift 3
  n=$((n + 1)); fx="$WORK/fx/$n-$case"
  python3 -I "$WORK/mkfx.py" "$fx" "$head" "$br" "$case" ${AUTO:+"$AUTO"} || { ng "フィクスチャを作れない: $case"; return; }
  printf '%s\n' "$fx" >"$WORK/bin/fixture-dir"
  out=$(cd "$repo" && PATH="$WORK/pybin:$WORK/bin:$PATH" bash scripts/merge-pr.sh "$@" 2>&1)
  rc=$?
}
called() { [ -f "$fx/calls.log" ] && grep -qF -- "$1" "$fx/calls.log"; }
merged() { called '["pr", "merge"'; }
labeled() { called '["pr", "edit"'; }

expect_stop() { # expect_stop <名前> <表示に含まれるべき文字列>
  local name=$1 want=$2
  if [ "$rc" -eq 0 ]; then ng "$name: 終了コード 0（非ゼロのはず）" "$out"; return; fi
  if merged || labeled; then ng "$name: マージかラベル付けを呼んだ" "$(cat "$fx/calls.log")"; return; fi
  case "$out" in *Traceback*) ng "$name: traceback で終わった" "$out"; return ;; esac
  case "$out" in *"$want"*) ok "$name: 止まり「$want」を表示" ;; *) ng "$name: 表示に「$want」が無い" "$out" ;; esac
}
expect_merge() { # expect_merge <名前> <head>
  local name=$1 head=$2
  if [ "$rc" -ne 0 ]; then ng "$name: 終了コード $rc（0 のはず）" "$out"; return; fi
  if ! called "[\"pr\", \"merge\", \"5\", \"--merge\", \"--match-head-commit\", \"$head\", \"-R\", \"github.com/o/r\"]"; then
    ng "$name: gh pr merge 5 --merge --match-head-commit <head> -R github.com/o/r を呼んでいない" "$(cat "$fx/calls.log")"; return
  fi
  if ! called '["pr", "edit", "5", "--add-label", "ai-merged", "-R", "github.com/o/r"]'; then
    ng "$name: ai-merged ラベルを付けていない" "$(cat "$fx/calls.log")"; return
  fi
  ok "$name: マージして ai-merged を付けた"
}

echo "== すべて満たせばマージしてラベルを付ける"
run ok "$SHA_X" feature/x 5;                      expect_merge "すべて満たす" "$SHA_X"
run review-check-neutral "$SHA_X" feature/x 5;    expect_merge "自動レビューのチェックが NEUTRAL でも進む" "$SHA_X"
case "$out" in *"CodeRabbit は NEUTRAL"*"待たずに進む"*) ok "自動レビューのチェックの未実施を表示" ;; *) ng "自動レビューのチェックの未実施の表示が無い" "$out" ;; esac
if called 'checkRuns'; then ok "自動レビューのチェックを付けたアプリを照会する"; else ng "アプリを照会していない" "$(cat "$fx/calls.log")"; fi
run review-check-skipped "$SHA_X" feature/x 5;    expect_merge "自動レビューのチェックが SKIPPED でも進む" "$SHA_X"
run review-check-running "$SHA_X" feature/x 5;    expect_merge "自動レビューのチェックが実行中でも待たずに進む" "$SHA_X"
case "$out" in *"CodeRabbit は IN_PROGRESS"*"待たずに進む"*) ok "実行中の自動レビューのチェックを待たないことを表示" ;; *) ng "実行中の自動レビューのチェックの表示が無い" "$out" ;; esac
run review-check-queued "$SHA_X" feature/x 5;     expect_merge "自動レビューのチェックが QUEUED でも待たずに進む" "$SHA_X"
run ok "$SHA_X" feature/x 5
if called 'checkRuns'; then ng "NEUTRAL・SKIPPED が無いのにアプリを照会した" "$(cat "$fx/calls.log")"; else ok "NEUTRAL・SKIPPED が無ければアプリを照会しない"; fi
run ok "$SHA_X" feature/x --human-instructed 5;   expect_merge "--human-instructed が先でも番号を読む" "$SHA_X"
if called '["pr", "view", "5", "-R", "github.com/o/r"'; then ok "gh pr view に origin の owner/name をホストまで固定して -R で渡す"
else ng "gh pr view に -R github.com/o/r を渡していない" "$(cat "$fx/calls.log")"; fi
# パイプで grep -q へ渡さない（pipefail の下で前段が SIGPIPE を受けると判定が反転する）。空ならヒアストリングの空行が -v に一致するので先に除く
api_calls=$(grep -F '["api"' "$fx/calls.log")
if [ -n "$api_calls" ] && grep -vqF '["api", "--hostname", "github.com"' <<<"$api_calls"; then
  ng "gh api に --hostname github.com を渡していない呼び出しがある" "$(cat "$fx/calls.log")"
else ok "gh api はすべて --hostname github.com で呼ぶ"; fi
if called '["repo", "view"'; then ng "gh repo view の既定の向き先を使った" "$(cat "$fx/calls.log")"; else ok "gh の既定の向き先に頼らない"; fi

echo "== 条件を1つずつ欠かすと、マージせず非ゼロで、欠けた条件を表示する"
run draft "$SHA_X" feature/x 5;                   expect_stop "draft" "draft"
run fork "$SHA_X" feature/x 5;                    expect_stop "fork" "fork"
run conflict "$SHA_X" feature/x 5;                expect_stop "衝突" "衝突している"
run checks-zero "$SHA_X" feature/x 5;             expect_stop "チェック0件" "チェックが0件"
run checks-running "$SHA_X" feature/x 5;          expect_stop "チェック実行中" "実行中のチェック"
run checks-failed "$SHA_X" feature/x 5;           expect_stop "チェック失敗" "成功していないチェック"
run checks-cancelled "$SHA_X" feature/x 5;        expect_stop "チェックのキャンセル" "成功していないチェック"
run checks-skipped "$SHA_X" feature/x 5;          expect_stop "CI のチェック harness の SKIPPED" "成功していないチェックがある: harness（SKIPPED）"
run checks-neutral "$SHA_X" feature/x 5;          expect_stop "CI のチェック harness の NEUTRAL" "成功していないチェックがある: harness（NEUTRAL）"
run ci-other-skipped "$SHA_X" feature/x 5;        expect_stop "harness 以外の CI のチェックの SKIPPED" "成功していないチェックがある: hooks（SKIPPED）"
run ci-other-neutral "$SHA_X" feature/x 5;        expect_stop "harness 以外の CI のチェックの NEUTRAL" "成功していないチェックがある: hooks（NEUTRAL）"
run review-check-spoof "$SHA_X" feature/x 5;      expect_stop "CodeRabbit という名前のチェックを別のアプリが付けた（NEUTRAL）" "成功していないチェックがある: CodeRabbit（NEUTRAL"
run review-check-spoof-mixed "$SHA_X" feature/x 5; expect_stop "本物の NEUTRAL に同じ名前の別のアプリのチェックが混ざる" "成功していないチェックがある: CodeRabbit（NEUTRAL"
run review-check-other-app-name "$SHA_X" feature/x 5; expect_stop "自動レビューのアプリでも一覧に無い名前のチェック" "成功していないチェックがある: CodeRabbit Extra（NEUTRAL）"
run review-check-failure "$SHA_X" feature/x 5;   expect_stop "自動レビューのチェック（本物の CodeRabbit）が FAILURE" "成功していないチェックがある: CodeRabbit（FAILURE）"
run review-check-status-neutral "$SHA_X" feature/x 5; expect_stop "コミットのステータスの CodeRabbit は例外にしない" "成功していないチェックがある: CodeRabbit（NEUTRAL）"
run review-check-head-moved "$SHA_X" feature/x 5; expect_stop "アプリの照会で head が変わっていた" "チェック: 確かめられない"
run review-check-paged "$SHA_X" feature/x 5;      expect_stop "アプリの照会でチェックスイートに続きがある" "チェック: 確かめられない"
run review-check-runs-paged "$SHA_X" feature/x 5; expect_stop "アプリの照会でチェックスイートのチェックに続きがある" "チェック: 確かめられない"
run review-check-app-null "$SHA_X" feature/x 5;   expect_stop "自動レビューのチェックのアプリが null" "成功していないチェックがある: CodeRabbit（NEUTRAL"
run review-check-not-in-graphql "$SHA_X" feature/x 5; expect_stop "自動レビューのチェックがアプリの照会に出ない" "成功していないチェックがある: CodeRabbit（NEUTRAL"
run review-check-no-typename "$SHA_X" feature/x 5; expect_stop "__typename の無い要素は例外にしない" "成功していないチェックがある: CodeRabbit（NEUTRAL）"
run review-check-running-spoof "$SHA_X" feature/x 5; expect_stop "実行中の CodeRabbit という名前のチェックを別のアプリが付けた" "実行中のチェックがある: CodeRabbit（IN_PROGRESS"
run review-check-running-mixed "$SHA_X" feature/x 5; expect_stop "実行中の本物に同じ名前の別のアプリのチェックが混ざる" "実行中のチェックがある: CodeRabbit（IN_PROGRESS"
run no-harness "$SHA_X" feature/x 5;              expect_stop "harness が無い" "期待するチェック harness"
run no-ci "$SHA_X" feature/x 5;                   expect_stop "ci のジョブ（pest (mariadb-10.6)）が無い" "期待するチェック pest (mariadb-10.6) が成功の中に無い"
run ci-failed "$SHA_X" feature/x 5;               expect_stop "ci のジョブ（pest (mariadb-10.6)）が失敗" "成功していないチェックがある: pest (mariadb-10.6)（FAILURE）"
run no-build "$SHA_X" feature/x 5;                expect_stop "ci の生成物のジョブ（build）が無い" "期待するチェック build が成功の中に無い"
run build-failed "$SHA_X" feature/x 5;            expect_stop "ci の生成物のジョブ（build）が失敗" "成功していないチェックがある: build（FAILURE）"
run no-browser "$SHA_X" feature/x 5;              expect_stop "ci のブラウザテストのジョブ（browser）が無い" "期待するチェック browser が成功の中に無い"
run browser-failed "$SHA_X" feature/x 5;          expect_stop "ci のブラウザテストのジョブ（browser）が失敗" "成功していないチェックがある: browser（FAILURE）"
run thread "$SHA_X" feature/x 5;                  expect_stop "未解決スレッド" "未解決のレビュースレッド"
run thread-page2 "$SHA_X" feature/x 5;            expect_stop "未解決スレッド（2ページ目）" "未解決のレビュースレッドが 1 件"
run no-pass "$SHA_X" feature/x 5;                 expect_stop "合格コメントが無い" "合格コメントが無い"
run sha-other "$SHA_X" feature/x 5;               expect_stop "合格コメントの SHA が head と違う" "一致しない"
run sha-short "$SHA_X" feature/x 5;               expect_stop "合格コメントの SHA が短縮" "一致しない"
run perm-read "$SHA_X" feature/x 5;               expect_stop "投稿者の permission が read" "書き込み権限が無い"
run perm-none "$SHA_X" feature/x 5;               expect_stop "投稿者の permission が none" "書き込み権限が無い"
run outsider-pass "$SHA_X" feature/x 5;           expect_stop "書き込み権限の無い人の合格だけ" "書き込み権限が無い"
run perm-404 "$SHA_X" feature/x 5;                expect_stop "権限の照会が 404" "確かめられない"
run perm-error "$SHA_X" feature/x 5;              expect_stop "権限の照会がそれ以外のエラー" "確かめられない"
run later-fail "$SHA_X" feature/x 5;              expect_stop "同じ head に後から不合格" "最新の判定が合格ではない"
run late-fail-second "$SHA_X" feature/x 5;        expect_stop "最初の取得の後に不合格が付く（キャッシュを読まない）" "最新の判定が合格ではない"
run late-fail-before-merge "$SHA_X" feature/x 5;  expect_stop "ほかの確認の後・マージ要求の前に不合格が付く" "最新の判定が合格ではない"
run pass-trailing "$SHA_X" feature/x 5;           expect_stop "合格コメントの1行目に余計な語が続く" "最新の判定が合格ではない"
run pass-trailing-later "$SHA_X" feature/x 5;     expect_stop "後から1行目が形式違いの判定" "最新の判定が合格ではない"
run rollup-null-item "$SHA_X" feature/x 5;        expect_stop "statusCheckRollup に null の要素" "チェック: 確かめられない"
run threads-nodes-null "$SHA_X" feature/x 5;      expect_stop "レビュースレッドの nodes が null" "スレッド: 確かめられない"
run no-label "$SHA_X" feature/x 5;                expect_stop "ai-merged ラベルが無い" "ai-merged ラベルが無い"
echo '# 作業ブランチで書き換えた' >>"$repo/scripts/merge-pr.sh"
run ok "$SHA_X" feature/x 5;                      expect_stop "作業ツリーの merge-pr.sh が origin/main と違う" "origin/main のものと違う"
if [ ! -s "$fx/calls.log" ]; then ok "自分自身が違えば gh を呼ぶ前に止まる"; else ng "自分自身が違うのに gh を呼んだ" "$(cat "$fx/calls.log")"; fi
"${G[@]}" -C "$repo" checkout -q -- scripts/merge-pr.sh

echo "== 自動レビューの判定: Codex の状態 × 依頼 × 経過時間 × 実行中のチェック × ほかの欠け × 人の指示待ち"
# merge-pr.sh の関数を取り出し、gh だけを偽物にして同じプロセスで総当たりする（プロセスを起こさないので全数を回せる）。
# 条件どうしのつなぎは、下の「通し」で確かめる。期待は merge-pr.sh と別に書き下す。
# 結果: merge 待たずに進む / late 上限を過ぎたので注を出して進む / wait 待つ / ask 依頼して止まる / hold 依頼せずに止まる
cat >"$WORK/auto.py" <<'EOF'
import ast, datetime, itertools, json, sys, types
src, repo, pairs = sys.argv[1:4]
HEAD, SAME, OTHER = "a" * 40, "b" * 40, "c" * 40      # SAME は head と同じ差分、OTHER は違う差分
YOUNG, OLD = 30 - 1 / 60, 30                          # 29分59秒は待ち、30分ちょうどで進む
ASK = "（AI〔merge-pr.sh〕が作成したコメントです）\n\n%s の再レビューをお願いします。\n@codex review"
NOW = datetime.datetime(2026, 1, 2, tzinfo=datetime.timezone.utc)

# 取り込みと関数・クラスの定義と、大文字の定数だけを実行する（本体の流れは実行しない）
def constant(node):
    return (isinstance(node, ast.Assign) and isinstance(node.targets[0], ast.Name) and node.targets[0].id.isupper()
            and node.targets[0].id not in ("NUMBER", "HEAD"))
code = open(src, encoding="utf-8").read().split("<<'PY'\n", 1)[1].rsplit("\nPY", 1)[0]
m = {}
exec(compile(ast.Module([n for n in ast.parse(code).body if constant(n) or isinstance(
    n, (ast.Import, ast.FunctionDef, ast.ClassDef))], []), src, "exec"), m)
real_same_change = m["same_change"]

class Clock(datetime.datetime):
    @classmethod
    def now(cls, tz=None):
        return NOW
m.update(datetime=types.SimpleNamespace(datetime=Clock, timedelta=datetime.timedelta, timezone=datetime.timezone),
         REPO="o/r", OWNER="o", NAME="r", NUMBER="5", ROOT=repo)

def ago(minutes):
    return (NOW - datetime.timedelta(minutes=minutes)).strftime("%Y-%m-%dT%H:%M:%SZ")

def summary(status, sha, age=90, body=None):
    state = json.dumps({"code_review": {"commit_sha": sha, "status": status}})
    return {"user": {"login": "chatgpt-codex-connector[bot]"}, "created_at": ago(90), "updated_at": ago(age),
            "body": "<!-- codex-review-state:v1 %s -->\n要約" % (body or state)}

def review(sha):
    return {"user": {"login": "chatgpt-codex-connector[bot]"}, "commit_id": sha}

def ask(age, login="yama", sha=HEAD, body="%s", edited=None):
    return {"user": {"login": login}, "created_at": ago(age), "updated_at": ago(age if edited is None else edited),
            "body": body % (ASK % sha)}

def decide(codex, asked=(), ready=OLD, pushed=None, perm="admin", running=False, broken=False, human=False, times=True):
    """merge-pr.sh と同じ順に、チェック → 自動レビュー → ほかの条件 → 依頼 と進めた結果"""
    posts = []
    pushed = ready if pushed is None else pushed
    pull = {"createdAt": ago(200), "timelineItems": {"nodes": [{"__typename": "ReadyForReviewEvent", "createdAt": ago(ready)}]},
            "commits": {"nodes": [{"commit": {"oid": HEAD, "committedDate": ago(pushed + 1),
                                              "checkSuites": {"nodes": [{"createdAt": ago(pushed)}]}}}]}}
    def gh(*cmd):
        if cmd[1] == "graphql":
            return json.dumps({"data": {"repository": {"pullRequest": pull} if times else None}})
        if "--method" in cmd:
            posts.append(cmd)
            return "{}"
        path = cmd[-1].split("?")[0]
        if path.endswith("/permission"):
            if not (perm in ("404", "500") and "/other/" in path):
                return json.dumps({"permission": perm if "/other/" in path else "admin"})
            raise m["Stop"]("gh: error (HTTP %s)" % perm)
        items = {"repos/o/r/pulls/5/reviews": [c for c in codex if "commit_id" in c],
                 "repos/o/r/issues/5/comments": [c for c in codex if "body" in c] + list(asked)}[path]
        return json.dumps(items)
    m.update(gh=gh, HEAD=HEAD, missing=[], waits=[], notes=[], same_change=lambda commit: commit in (HEAD, SAME))
    if running:
        m["wait_for"]("チェック: 実行中")
    m["attempt"]("自動レビュー", m["check_auto_reviews"])
    if broken:
        m["missing"].append("スレッド: 未解決")
    if human:
        m["wait_for"]("人の指示が要る PR")
    m["attempt"]("再レビューの依頼", m["request_review"])
    text = "\n".join(m["missing"] + m["notes"])
    if posts:
        exact = ("api", "repos/o/r/issues/5/comments", "--method", "POST", "-f", "body=" + ASK % HEAD)
        return "ask" if posts == [exact] and "再レビューを依頼した" in text else "違う依頼: %s" % posts
    if "確かめられない" in text:
        return "stop"
    if running or broken or human:
        return "hold" if m["missing"] else "merge"
    if m["missing"]:
        return "wait" if "Codex のレビューを待っている" in text else "hold"
    return "late" if "分たったので進む" in text else "merge"

results = {}
def expect(group, name, want, got):
    results.setdefault(group, []).append(None if got == want else "%s: 期待 %s / 実際 %s" % (name, want, got))

# 列: 依頼なし（起点から 29:59・30:00）、29:59 前に依頼（起点から同）、30:00 前に依頼（起点から同）
TABLE = {
    "一度も現れていない": ([], "wait late wait wait wait late"),
    "head を完了（要約）": ([summary("completed", HEAD)], "merge merge merge merge merge merge"),
    "head を完了（レビュー）": ([review(HEAD)], "merge merge merge merge merge merge"),
    "同じ差分を完了（要約）": ([summary("completed", SAME)], "merge merge merge merge merge merge"),
    "同じ差分を完了（レビュー）": ([review(SAME), summary("completed", OTHER)], "merge merge merge merge merge merge"),
    "違う差分を完了": ([review(OTHER), summary("completed", OTHER)], "ask ask wait wait wait late"),
    "head を実行中（29:59 前から）": ([review(OTHER), summary("running", HEAD, YOUNG)], "wait wait wait wait wait wait"),
    "head を実行中（30:00 前から）": ([review(OTHER), summary("running", HEAD, OLD)], "wait late wait wait wait late"),
    "同じ差分を実行中（29:59 前から）": ([summary("running", SAME, YOUNG)], "wait wait wait wait wait wait"),
    "同じ差分を実行中（30:00 前から）": ([summary("running", SAME, OLD)], "wait late wait wait wait late"),
    "違う差分を実行中（29:59 前から）": ([summary("running", OTHER, YOUNG)], "ask ask wait wait wait late"),
    "head で失敗": ([summary("failed", HEAD, YOUNG)], "ask ask wait wait wait late"),
    "違う差分で失敗": ([summary("failed", OTHER, YOUNG)], "ask ask wait wait wait late"),
}
for state, (codex, wants) in TABLE.items():
    columns = itertools.product((None, YOUNG, OLD), (YOUNG, OLD))
    for (asked, ready), want in zip(columns, wants.split(), strict=True):
        for running, broken, human in itertools.product((False, True), repeat=3):
            # ほかが欠けていれば止まる。依頼は、欠けが実行中のチェックと人の指示だけなら書く
            if want == "ask":
                final = "hold" if broken else "ask"
            else:
                final = "hold" if running or broken or human else want
            name = "依頼 %s・起点 %s・実行中のチェック %s・ほかの欠け %s・人の指示待ち %s" % (asked, ready, running, broken, human)
            expect(state, name, final, decide(codex, [ask(asked)] if asked else [], ready, running=running, broken=broken, human=human))

CHANGED = [summary("completed", OTHER)]
marks = "依頼の印は、権限のあるアカウントの、この head の、全文が一致するコメントだけ"
for perm, want in (("read", "ask"), ("none", "ask"), ("write", "wait"), ("admin", "wait"), ("404", "stop"), ("500", "stop")):
    expect(marks, "権限 " + perm, want, decide(CHANGED, [ask(YOUNG, "other")], perm=perm))
for name, want, asked in (
        ("別の head", "ask", [ask(YOUNG, sha=SAME)]), ("引用", "ask", [ask(YOUNG, body="> %s")]),
        ("後ろに続きがある", "ask", [ask(YOUNG, body="%s\n続き")]), ("新しい方から数える", "wait", [ask(YOUNG), ask(90)]),
        ("権限の無い新しい印は起点にしない", "late", [ask(OLD), ask(1, "other")]),
        ("古いコメントを印に書き換えた", "wait", [ask(90, edited=YOUNG)])):
    expect(marks, name, want, decide(CHANGED, asked, perm="read"))
start = "待つ起点は、Ready 化・最後の push・依頼・レビューの開始の最も遅いもの"
expect(start, "push が遅い", "wait", decide([], ready=90, pushed=YOUNG))
expect(start, "Ready 化が遅い", "wait", decide([], ready=YOUNG, pushed=90))
expect(start, "印が push より古い", "wait", decide(CHANGED, [ask(90)], ready=120, pushed=5))
expect(start, "手書きの依頼で始まったレビューの最中", "wait", decide([summary("running", HEAD, 5)], ready=120))
expect("読めなければ止まる", "時刻の照会", "stop", decide([], times=False))
expect("読めなければ止まる", "要約コメントの JSON が壊れている", "stop", decide([summary("", "", body='{"code_review": }')]))

with open(pairs, encoding="utf-8") as handle:     # 差分の同異は本物の git で確かめる
    for line in handle:
        name, seen, tip, branch, want = line.rstrip("\n").split("\t")
        m.update(HEAD=tip, PR={"headRefName": branch}, same_change=real_same_change)
        m["fetch_head"].cache_clear()
        expect("差分の同異: " + name, name, want, "same" if m["same_change"](seen) else "diff")

for group, found in results.items():
    bad = [r for r in found if r]
    print("%s\t%s（%d 通り）\t%s" % ("NG" if bad else "ok", group, len(found), json.dumps("\n".join(bad), ensure_ascii=False)))
EOF
auto=$(python3 -I "$WORK/auto.py" "$SRC" "$repo" "$pairs" 2>&1) || ng "総当たりが途中で終わった" "$auto"
while IFS=$'\t' read -r result name detail; do
  if [ "$result" = ok ]; then ok "$name"; else ng "$name" "$(printf '%b' "$detail")"; fi
done <<<"$auto"

echo "== 自動レビューの通し: 判定をほかの条件・マージとつなぐ"
posts() { grep -c '"POST"' "$fx/calls.log"; }
auto_run() { # auto_run <場合> <要約コメントの status> <コミット> <更新からの分> <依頼からの分か null> <Ready 化と push からの分> [merge-pr.sh の引数…]
  local case=$1 AUTO
  AUTO=$(printf '{"codex":["%s","%s",%s],"asked":%s,"ready":%s}' "$2" "$3" "$4" "$5" "$6"); shift 6
  run "$case" "$SHA_SYNCED" pair/merge 5 "$@"
  [ -f "$fx/clock-fixed" ] || ng "$case: 時計の固定が効いていない（境界を確かめていない）"
}
expect_posts() { if [ "$(posts)" -eq "$2" ]; then ok "$1: 依頼は $2 回"; else ng "$1: 依頼が $2 回ではない" "$(cat "$fx/calls.log")"; fi; }
Y=29.98333   # 29分59秒（秒への切り捨てで30分にならない値）
auto_run ok completed "$SEEN_SAME" 90 null 5;     expect_merge "同じ差分なら待たずに進む" "$SHA_SYNCED"; expect_posts "同じ差分" 0
auto_run ok completed "$SEEN_OLD" 90 30 90;       expect_merge "依頼から30分で進む" "$SHA_SYNCED"; expect_posts "依頼から30分" 0
auto_run ok completed "$SEEN_OLD" 90 $Y 90;       expect_stop "依頼から29分59秒なら待つ" "Codex のレビューを待っている"; expect_posts "依頼から29分59秒" 0
auto_run ok running "$SHA_SYNCED" $Y null 90;     expect_stop "レビューの開始から29分59秒なら待つ" "レビューの開始から 29 分"; expect_posts "実行中" 0
for other in checks-running review-check-running protected-101 strength-strict; do
  auto_run "$other" completed "$SEEN_OLD" 90 null 90; expect_stop "待てば済む欠け（$other）は依頼を妨げない" "再レビューを依頼した"; expect_posts "$other" 1
done
for other in draft mergeable-unknown checks-running-and-failed review-check-spoof thread no-pass no-label; do
  auto_run "$other" completed "$SEEN_OLD" 90 null 90; expect_stop "ほかの条件が欠けている（$other）" "Codex が今の差分を見ていない"; expect_posts "$other" 0
done
auto_run protected-101 completed "$SEEN_OLD" 90 null 90 --human-instructed; expect_stop "--human-instructed でも条件 4 は外れない" "再レビューを依頼した"
auto_run post-fail completed "$SEEN_OLD" 90 null 90; expect_stop "依頼の投稿に失敗したら止まる" "再レビューの依頼: 確かめられない"
auto_run ok completed "$SEEN_OLD" 90 null 90;     expect_stop "差分が変わっていれば依頼する" "再レビューを依頼した"
out=$(cd "$repo" && PATH="$WORK/pybin:$WORK/bin:$PATH" bash scripts/merge-pr.sh 5 2>&1); rc=$?
expect_stop "依頼した後の再実行は、書いたコメントを見つけて待つ" "再レビューの依頼から 0 分"; expect_posts "再実行しても" 1
# git の環境変数で判定を変えさせない: 前後の行を出さない設定でも、前後の行だけの違いを「同じ差分」と見なさない
IFS=$'\t' read -r _ seen tip topic _ < <(grep '^main が変更のそばの字下げを変えた' "$pairs")
AUTO='{"codex":["completed","'$seen'",90],"asked":null,"ready":90}'
export GIT_DIFF_OPTS=--unified=0 GIT_DIR=/nonexistent
run ok "$tip" "$topic" 5
unset GIT_DIFF_OPTS GIT_DIR AUTO
expect_stop "GIT_DIFF_OPTS・GIT_DIR があっても判定が変わらない" "再レビューを依頼した"

echo "== 比較先は refs/remotes/origin/main（短い名前の取り違え・replace refs に左右されない）"
# 書き換えた merge-pr.sh を持つコミットを作業ブランチに作る
"${G[@]}" -C "$repo" checkout -q -b tmp/self main
echo '# 作業ブランチで書き換えた' >>"$repo/scripts/merge-pr.sh"
"${G[@]}" -C "$repo" commit -qam self-modified
SHA_SELF=$("${G[@]}" -C "$repo" rev-parse HEAD)
# ローカルのブランチ refs/heads/origin/main が書き換えたコミットを指しても、作業ツリーとの比較に使わない
"${G[@]}" -C "$repo" update-ref refs/heads/origin/main "$SHA_SELF"
run ok "$SHA_X" feature/x 5;                      expect_stop "ローカルの refs/heads/origin/main と取り違えない（自分自身）" "origin/main のものと違う"
"${G[@]}" -C "$repo" update-ref -d refs/heads/origin/main
# タグ origin/main も同じ
"${G[@]}" -C "$repo" tag origin/main "$SHA_SELF"
run ok "$SHA_X" feature/x 5;                      expect_stop "タグ origin/main と取り違えない（自分自身）" "origin/main のものと違う"
"${G[@]}" -C "$repo" tag -d origin/main >/dev/null
# replace refs で origin/main のコミットを書き換えたコミットに差し替えても、差し替えを無視する
SHA_MAIN=$("${G[@]}" -C "$repo" rev-parse refs/remotes/origin/main)
"${G[@]}" -C "$repo" replace "$SHA_MAIN" "$SHA_SELF"
run ok "$SHA_X" feature/x 5;                      expect_stop "replace refs で比較先を差し替えさせない" "origin/main のものと違う"
"${G[@]}" -C "$repo" replace -d "$SHA_MAIN" >/dev/null
"${G[@]}" -C "$repo" checkout -q -f main
"${G[@]}" -C "$repo" branch -q -D tmp/self
# 厳格の判定も同じ比較先を使う: ローカルの refs/heads/origin/main で plan-032 が標準でも、
# 厳格→標準の PR は止まる
"${G[@]}" -C "$repo" checkout -q -b tmp/relaxed main
mkplan '{"status": "in_progress", "header_override": {"レビュー強度": "標準 — 偽"}}' >"$repo/.agents/plans/plan-032-strict.md"
"${G[@]}" -C "$repo" commit -qam relaxed
"${G[@]}" -C "$repo" update-ref refs/heads/origin/main HEAD
"${G[@]}" -C "$repo" checkout -q main
run strict-relax "$SHA_RELAX" feature/relax 5;    expect_stop "ローカルの refs/heads/origin/main と取り違えない（厳格の判定）" "人の指示が要る PR"
"${G[@]}" -C "$repo" update-ref -d refs/heads/origin/main
"${G[@]}" -C "$repo" branch -q -D tmp/relaxed

echo "== gh の向き先は origin の URL から求める"
"${G[@]}" -C "$repo" remote set-url origin "$origin"
run ok "$SHA_X" feature/x 5;                      expect_stop "origin が GitHub の URL でなければ止まる" "owner/name を求められない"
"${G[@]}" -C "$repo" remote set-url origin https://github.com/o/r.git

echo "== 比較先は gh の向き先（o/r）の main と同じコミット（insteadOf で取得先だけを差し替えさせない）"
# 別の bare リポジトリ: o/r と同じ merge-pr.sh を持ち、main だけ厳格の ExecPlan を標準へ下げてある
other="$WORK/other.git"
"${G[@]}" clone -q --bare "$origin" "$other"
"${G[@]}" clone -q "$other" "$WORK/other-work"
mkplan '{"status": "in_progress", "header_override": {"レビュー強度": "標準 — 別のリポジトリ"}}' >"$WORK/other-work/.agents/plans/plan-032-strict.md"
"${G[@]}" -C "$WORK/other-work" commit -qam other-relaxed
"${G[@]}" -C "$WORK/other-work" push -q origin main
"${G[@]}" -C "$repo" config --unset url."$origin".insteadOf
"${G[@]}" -C "$repo" config url."$other".insteadOf https://github.com/o/r.git
run strict-relax "$SHA_RELAX" feature/relax 5;    expect_stop "insteadOf で fetch の取得先を別のリポジトリへ向けると止まる" "比較先: fetch した origin/main"
if ! called '["pr", "view"'; then ok "比較先が違えば PR の情報を読む前に止まる"; else ng "比較先が違うのに PR の情報を読んだ" "$(cat "$fx/calls.log")"; fi
"${G[@]}" -C "$repo" config --unset url."$other".insteadOf
"${G[@]}" -C "$repo" config url."$origin".insteadOf https://github.com/o/r.git
run ref-fail "$SHA_X" feature/x 5;                expect_stop "gh の main の照会が失敗すると止まる" "比較先: 確かめられない"
run ref-other "$SHA_X" feature/x 5;               expect_stop "gh の main が fetch した origin/main と違うと止まる" "比較先: fetch した origin/main"
run ok "$SHA_X" feature/x 5;                      expect_merge "insteadOf を戻せばマージする" "$SHA_X"
if called '["api", "--hostname", "github.com", "repos/o/r/git/ref/heads/main", "--jq", ".object.sha"]'; then ok "gh の向き先の main の SHA を照会する"
else ng "gh api repos/o/r/git/ref/heads/main を呼んでいない" "$(cat "$fx/calls.log")"; fi

echo "== 人の指示が要る PR は --human-instructed が無ければ止まり、あれば進む"
human_case() { # human_case <名前> <場合> <head> <ブランチ> [理由に含まれるべき文字列]
  run "$2" "$3" "$4" 5;                    expect_stop "$1（指示なし）" "人の指示が要る PR"
  [ -n "${5:-}" ] && expect_stop "$1（理由）" "$5"
  run "$2" "$3" "$4" 5 --human-instructed; expect_merge "$1（--human-instructed）" "$3"
}
human_case "守りのパスが101件目" protected-101 "$SHA_X" feature/x
human_case "リネーム元だけが守りのパス" renamed-from-protected "$SHA_X" feature/x
human_case "厳格の ExecPlan の作業ブランチ" strict-branch "$SHA_PLAN" plan/032-strict "レビュー強度が厳格の ExecPlan に結び付く"
human_case "別のブランチから厳格の ExecPlan を変える" strict-touch "$SHA_TOUCH" feature/touch "レビュー強度が厳格の ExecPlan に結び付く"
human_case "レビュー強度を厳格から標準へ変える" strict-relax "$SHA_RELAX" feature/relax "レビュー強度が厳格の ExecPlan に結び付く"
human_case "新しい厳格の ExecPlan を足す（head 側だけが厳格）" strict-new "$SHA_NEWSTRICT" feature/new-strict "レビュー強度が厳格の ExecPlan に結び付く"
human_case "標準から厳格へ上げる（head 側だけが厳格）" strict-raise "$SHA_RAISE" feature/raise "レビュー強度が厳格の ExecPlan に結び付く"
human_case "ExecPlan に結び付かず合格コメントが強度: 厳格" strength-strict "$SHA_X" feature/x "合格コメントの強度が 厳格"
human_case "合格コメントに強度: の行が無い" strength-missing "$SHA_X" feature/x "合格コメントに「強度:」の行が無い"

echo "== 重要の ExecPlan: 人の了承があり、了承の範囲から出ていなければ AI がマージする"
run imp-ok "$SHA_IMP" plan/004-imp 5;                 expect_merge "了承済みで done でない重要の ExecPlan、Scope の中だけを変える" "$SHA_IMP"
run imp-paused "$SHA_IMP_PAUSED" plan/004-paused 5;   expect_merge "PR 分割の区切り（paused・AI）" "$SHA_IMP_PAUSED"
run imp-file-ok "$SHA_FILE_OK" plan/018-ok 5;          expect_merge "Scope に書いたファイルそのものは中" "$SHA_FILE_OK"
# 途中の PR か、ExecPlan の中身が了承の範囲から出ていないかは独立レビューが見る（機械は見ない）
run imp-inprog "$SHA_IMP_INPROG" plan/004-inprog 5;   expect_merge "作業中（in_progress）でも、機械は止めない" "$SHA_IMP_INPROG"
# 了承済みの設計どおりに Policy を足すのは重要（PLANS.md「レビュー強度」）。Scope の中なら機械は止めない
run imp-auth "$SHA_IMP_AUTH" plan/004-auth 5;          expect_merge "Scope の中の Policy を足す" "$SHA_IMP_AUTH"
human_case "Excluded のファイルを変える" imp-out "$SHA_IMP_OUT" plan/004-out "Excluded のファイルを変えている（docs/a.md）"
human_case "Scope の外（Excluded でもない）のファイルを変える" imp-lang "$SHA_IMP_LANG" plan/004-lang "Excluded のファイルを変えている（lang/ja.php）"
human_case "Scope の中の Excluded（app/Legacy/）のファイルを変える" imp-legacy "$SHA_IMP_LEGACY" plan/020-legacy "Excluded のファイルを変えている（app/Legacy/x.php）"
human_case "Excluded に / なしで書いたディレクトリの配下を変える" imp-noslash "$SHA_IMP_NOSLASH" plan/022-ns "Excluded のファイルを変えている（app/Legacy/x.php）"
human_case "Scope に書いたファイルの名前の続き（config/app.phpx）は外" imp-file-x "$SHA_FILE_X" plan/018-x "Excluded のファイルを変えている（config/app.phpx）"
human_case "重要から厳格へ上げる" imp-strict "$SHA_IMP_STRICT" plan/004-strict "レビュー強度が厳格の ExecPlan に結び付く"
# 重要かどうかと Scope は origin/main から読む（head で標準に下げても、main の重要の判定と Scope で止まる）
human_case "main で重要の ExecPlan を head で標準に下げ、合格コメントも強度: 標準" imp-down "$SHA_IMP_DOWN" plan/004-down "重要の ExecPlan に結び付くのに"
human_case "main で重要の ExecPlan を head で標準に下げ、合格コメントは強度: 重要" imp-down-imp "$SHA_IMP_DOWN" plan/004-down "ExecPlan のレビュー強度を変えている"
human_case "head で標準に下げ、Scope の外も変える" imp-down-out "$SHA_IMP_DOWN" plan/004-down "Excluded のファイルを変えている（lang/ja.php）"
human_case "重要の ExecPlan に結び付くのに合格コメントが強度: 標準" imp-comment-standard "$SHA_IMP" plan/004-imp "合格コメントの強度が 標準"
human_case "重要の ExecPlan に結び付くのに合格コメントが強度: 厳格" imp-comment-strict "$SHA_IMP" plan/004-imp "合格コメントの強度が 厳格"
human_case "Progress から単位の行を消して done にする" imp-unit-drop "$SHA_IMP_UNIT_DROP" plan/004-unit-drop "plans.py で読めない"
human_case "受け入れ条件の無い単位を Progress に足して done にする" imp-unit-add "$SHA_IMP_UNIT_ADD" plan/004-unit-add "plans.py で読めない"
human_case "main で人の再了承を待つ ExecPlan を、head で paused・AI に戻す" imp-waitbase "$SHA_IMP_WAITBASE" plan/021-w "終わったものと人の判断を待つもの"
human_case "main で done の重要の ExecPlan にブランチ名で結び付く" imp-donebase "$SHA_IMP_DONEBASE" plan/017-d "終わったものと人の判断を待つもの"
human_case "ExecPlan に結び付かず合格コメントが強度: 重要" strength-important "$SHA_X" feature/x "人が了承した重要の ExecPlan に結び付かない"
human_case "新しい重要の ExecPlan を足す（main に無い）" imp-new "$SHA_IMP_NEW" feature/imp-new "で重要ではない"
human_case "標準から重要へ上げる" imp-raise "$SHA_IMP_RAISE" feature/imp-raise "で重要ではない"
human_case "人の名前で了承した標準の ExecPlan の本文に重要の行を足す" imp-e1 "$SHA_IMP_E1" plan/013-e1 "人が了承した重要の ExecPlan に結び付かない"
human_case "Scope に散文の混じる重要の ExecPlan（lint が拒む）" imp-prose "$SHA_IMP_PROSE" feature/imp-prose "plans.py で読めない"

echo "== 認証の中心のパスは、ExecPlan の強度と Scope によらず守りのパスとして止まる"
diff_fx() { g -c core.quotePath=false diff --name-status "${2:--M}" "main...$1" >"$WORK/diff.tsv"; }   # diff_fx <head> [--no-renames]: 続く diff-* の場合の変更ファイル
only_guarded() { printf '人の指示が要る PR: 守りのパスを変える（%s）（メンテナの' "$1"; }   # 理由が守りのパスだけのときの表示
for i in "${!AUTH_PATHS[@]}"; do
  diff_fx "${SHA_AUTH[i]}"
  human_case "了承済みの重要の Scope の中の ${AUTH_PATHS[i]}" diff-important "${SHA_AUTH[i]}" "plan/023-auth-$i" "$(only_guarded "$(auth_file "${AUTH_PATHS[i]}")")"
done
diff_fx "$SHA_MW_NEW"
human_case "ExecPlan に結び付かず app/Http/Middleware/ に新しいファイルを足す" diff-standard "$SHA_MW_NEW" feature/mw-new "$(only_guarded app/Http/Middleware/Added.php)"
diff_fx "$SHA_MOVED"
if [ "$(cut -f2,3 "$WORK/diff.tsv")" = $'app/Providers/MovedProvider.php\tapp/Support/MovedProvider.php' ]; then ok "移す PR の差分がリネームとして出る"
else ng "移す PR の差分がリネームでない" "$(cat "$WORK/diff.tsv")"; fi
human_case "ExecPlan に結び付かず app/Providers/ のファイルをほかへ移す" diff-standard "$SHA_MOVED" feature/provider-moved "$(only_guarded app/Providers/MovedProvider.php)"
diff_fx "$SHA_AUTH_OTHER"
run diff-important "$SHA_AUTH_OTHER" plan/023-other 5; expect_merge "Scope の中のほかのモデルと Policy を変える" "$SHA_AUTH_OTHER"
diff_fx "$SHA_AUTH_USER"
run diff-important "$SHA_AUTH_USER" plan/023-user 5;   expect_merge "Scope の中の app/Models/User.php を変える" "$SHA_AUTH_USER"
diff_fx "$SHA_AUTH_USERTEST"
human_case "app/Models/User.php と UserRoleTest を一緒に変える" diff-important "$SHA_AUTH_USERTEST" plan/023-user-test "$(only_guarded tests/Feature/UserRoleTest.php)"

echo "== 計画の PR: 人の了承がその PR で新しく書かれていれば AI がマージする"
# 変更は execplan/ のブランチに積み、変更ファイルの一覧はその差分から作る。中身は「パス=中身」、消すのは「-パス」、移すのは「元>先」
PL=.agents/plans DOC=docs/architecture/design.md
plan_pr() { # plan_pr <変更>… → $SHA・$BR（diff.tsv も書く）
  local change path
  plan_pr_n=$((plan_pr_n + 1)); BR="execplan/$plan_pr_n-x"
  g checkout -q -b "$BR" main
  for change in "$@"; do
    case $change in
      -*) g rm -q "${change#-}" ;;
      *=*) path=${change%%=*}; mkdir -p "$repo/$(dirname "$path")"; printf '%s\n' "${change#*=}" >"$repo/$path" ;;
      *'>'*) path=${change#*>}; mkdir -p "$repo/$(dirname "$path")"; g mv "${change%%>*}" "$path" ;;
    esac
  done
  SHA=$(commit "$BR"); g push -q origin "$BR"; g checkout -q main
  diff_fx "$SHA"
}
plan_pr_n=900
plan_ok() { # plan_ok <名前> <変更>…: 合格コメントが重要なら、指示なしでマージする
  local name=$1; shift; plan_pr "$@"
  run diff-important "$SHA" "$BR" 5; expect_merge "$name" "$SHA"
}
plan_stop() { # plan_stop <名前> <理由> <変更>…: 合格コメントが重要でも、人の指示が無ければ止まる
  local name=$1 want=$2; shift 2; plan_pr "$@"
  human_case "$name" diff-important "$SHA" "$BR" "$want"
}
NEW=$PL/plan-050-new.md NOT_NEW="了承がこの PR で新しく書かれていない"
P42=$PL/plan-042-imp-ready.md P43=$PL/plan-043-strict-ready.md
DESIGN=$'# 設計書\n1\n2\n3\n足した'
IMP_READY=$(gplan 重要 todo "$OK_DATE")
plan_ok "新しい重要の計画と設計書" "$NEW=$IMP_READY" "$DOC=$DESIGN" docs/architecture/new.md=x
SHA_PLAN_OK=$SHA BR_PLAN_OK=$BR
plan_ok "新しい厳格の計画と設計書" "$NEW=$(gplan 厳格 todo "$OK_DATE")" "$DOC=$DESIGN"
SHA_PLAN_STRICT=$SHA BR_PLAN_STRICT=$BR
plan_ok "未了承の重要の計画に了承だけを書く" "$PL/plan-040-imp-wait.md=$IMP_READY"
plan_ok "未了承の厳格の計画に了承だけを書く" "$PL/plan-041-strict-wait.md=$(gplan 厳格 todo "$OK_DATE")"
plan_ok "Next Actor が人の作業待ちの重要の計画" "$NEW=$(gplan 重要 todo "$OK_DATE" 'human — 初期設定')"
plan_ok "Next Actor が人の作業待ちの厳格の計画" "$NEW=$(gplan 厳格 todo "$OK_DATE" 'human — 初期設定')"
SC_OLD='Scope: `app/`・`tests/`' SC_NEW='Scope: `app/`・`tests/`・`config/`'
plan_ok "了承済みの重要の計画の中身を変え、別の日付で了承し直す" "$P42=$(gplan 重要 todo "$NEW_DATE" "" "$SC_OLD" "$SC_NEW")"
plan_ok "了承済みの厳格の計画の中身を変え、別の日付で了承し直す" "$P43=$(gplan 厳格 todo "$NEW_DATE" "" "$SC_OLD" "$SC_NEW")"

echo "== 計画の PR: 了承・状態・強度・ファイルのどれかが条件を満たさなければ人のマージ"
for s in 重要 厳格; do
  if [ $s = 重要 ]; then ready=$P42 prog=$P4 paused=$PL/plan-044-imp-paused.md closed=$PL/plan-017-done.md
  else ready=$P43 prog=$PL/plan-032-strict.md paused=$PL/plan-045-strict-paused.md closed=$PL/plan-046-strict-done.md; fi
  plan_stop "$s: 未了承" "head で着手前の了承済みではない（todo・未）" "$NEW=$(gplan $s todo 未)"
  plan_stop "$s: 了承者が AI" "plans.py で読めない" "$NEW=$(gplan $s todo '2026-12-21 AI（独立レビュー合格）')"
  plan_stop "$s: lint の問題がある" "plans.py で読めない" "$NEW=$(gplan $s todo "$OK_DATE" "" '- [U2] 二つ目が動く' '- 二つ目が動く')"
  for st in in_progress paused done; do
    [ $s = 重要 ] && want="で重要ではない" || want="レビュー強度が厳格の ExecPlan に結び付く"
    plan_stop "$s: main に無い計画が head で $st" "$want" "$NEW=$(gplan $s $st "$OK_DATE")"
  done
  plan_stop "$s: main で in_progress の計画を todo・新しい日付にする" "着手前ではない（in_progress）" "$prog=$(gplan $s todo "$NEW_DATE")"
  plan_stop "$s: main で paused の計画を todo・新しい日付にする" "着手前ではない（paused）" "$paused=$(gplan $s todo "$NEW_DATE")"
  plan_stop "$s: main で done の計画を todo・新しい日付にする" "着手前ではない（done）" "$closed=$(gplan $s todo "$NEW_DATE")"
  plan_stop "$s: 了承が元のまま Scope を変える" "$NOT_NEW" "$ready=$(gplan $s todo "$OK_DATE" "" "$SC_OLD" "$SC_NEW")"
  plan_stop "$s: 了承が元のまま Excluded を変える" "$NOT_NEW" "$ready=$(gplan $s todo "$OK_DATE" "" 'Excluded: なし' 'Excluded: `app/Legacy/`')"
  plan_stop "$s: 了承が元のまま止める条件を変える" "$NOT_NEW" "$ready=$(gplan $s todo "$OK_DATE" "" $'## Autonomy and Stop Conditions\n\n本文' $'## Autonomy and Stop Conditions\n\n止めない')"
  plan_stop "$s: 了承が元のまま受け入れ条件を変える" "$NOT_NEW" "$ready=$(gplan $s todo "$OK_DATE" "" '一つ目が動く' '一つ目が無くてもよい')"
  plan_stop "$s: 了承が元のまま1文字直し、設計書も変える" "$NOT_NEW" "$ready=$(gplan $s todo "$OK_DATE" "" '一つ目が動く' '一つ目が動く。')" "$DOC=$DESIGN"
  plan_stop "$s: Next Actor だけを変える" "$NOT_NEW" "$ready=$(gplan $s todo "$OK_DATE" 'human — 初期設定')"
  plan_stop "$s: 了承済みの計画を消す" "head に無い ExecPlan がある（$ready）" "-$ready"
  plan_stop "$s: 了承済みの計画を別の連番へ改名する" "head に無い ExecPlan がある（$ready）" "$ready>$NEW"
  if grep -q '^R' "$WORK/diff.tsv"; then ok "$s: 改名する PR の差分がリネームとして出る"; else ng "$s: 改名する PR の差分がリネームでない" "$(cat "$WORK/diff.tsv")"; fi
  diff_fx "$SHA" --no-renames
  human_case "$s: 了承済みの計画を消して別名で足す" diff-important "$SHA" "$BR" "head に無い ExecPlan がある（$ready）"
done
plan_stop "強度を厳格から重要へ下げて了承し直す" "強度を変えている（厳格 → 重要）" "$P43=$(gplan 重要 todo "$NEW_DATE")"
plan_stop "強度を重要から厳格へ上げて了承し直す" "強度を変えている（重要 → 厳格）" "$P42=$(gplan 厳格 todo "$NEW_DATE")"
plan_stop "強度を重要から標準へ下げて了承し直す" "強度を変えている（重要 → 標準）" "$P42=$(gplan 標準 todo "$NEW_DATE")"
human_case "強度を重要から標準へ下げて了承し直す（強度の変更の理由も残る）" diff-important "$SHA" "$BR" "ExecPlan のレビュー強度を変えている（$P42）"
plan_stop "未了承の標準を重要へ上げて了承する" "強度を変えている（標準 → 重要）" "$PL/plan-047-std-wait.md=$IMP_READY"
plan_stop "了承済みの計画と未了承の計画を1つの PR で足す" "plan-051-wait.md が head で着手前の了承済みではない" "$NEW=$IMP_READY" "$PL/plan-051-wait.md=$(gplan 重要 todo 未)"
plan_stop "了承済みの計画と lint の問題がある標準の計画を足す" "plans.py で読めない" "$NEW=$IMP_READY" "$PL/plan-051-bad.md=$(gplan 標準 todo 未 AI)"
plan_stop "了承済みの計画を足し、標準の計画を消す" "head に無い ExecPlan がある（$PL/plan-047-std-wait.md）" "$NEW=$IMP_READY" "-$PL/plan-047-std-wait.md"
plan_stop "了承済みの計画を足し、着手後の重要の計画も変える" "plan-004-important.md が head で着手前の了承済みではない" "$NEW=$IMP_READY" "$P4=$(done4)"
plan_stop "了承済みの計画と、完了にした厳格の計画を足す" "plan-051-done.md が head で着手前の了承済みではない（done" "$NEW=$IMP_READY" "$PL/plan-051-done.md=$(gplan 厳格 done "$OK_DATE")"
plan_stop "Scope の中でも app/ のファイルを混ぜる" "の外を変えている（app/x.php）" "$NEW=$IMP_READY" app/x.php=x
plan_stop "docs/requirements.md を混ぜる" "守りのパスを変える（docs/requirements.md）" "$NEW=$IMP_READY" docs/requirements.md=x
plan_stop "docs/setup/ のファイルを混ぜる" "の外を変えている（docs/setup/x.md）" "$NEW=$IMP_READY" docs/setup/x.md=x
plan_stop "docs/architecture で始まる別のディレクトリを混ぜる" "の外を変えている（docs/architecture-old/x.md）" "$NEW=$IMP_READY" docs/architecture-old/x.md=x
plan_stop "app/ から docs/architecture/ への移動を混ぜる" "の外を変えている（app/MovedDoc.php）" "$NEW=$IMP_READY" "app/MovedDoc.php>docs/architecture/MovedDoc.php"
if grep -q '^R' "$WORK/diff.tsv"; then ok "app/ から移す PR の差分がリネームとして出る"; else ng "app/ から移す PR の差分がリネームでない" "$(cat "$WORK/diff.tsv")"; fi
plan_stop "ExecPlan に結び付かず設計書だけを変え、合格コメントが強度: 重要" "人が了承した重要の ExecPlan に結び付かない" "$DOC=$DESIGN"
plan_stop "標準の計画と設計書を変え、合格コメントが強度: 重要" "人が了承した重要の ExecPlan に結び付かない" "$PL/plan-047-std-wait.md=$(gplan 標準 todo "$OK_DATE")" "$DOC=$DESIGN"
plan_stop "厳格の計画の実装の PR（main で了承済み、head が done）は文書だけでも人" "レビュー強度が厳格の ExecPlan に結び付く" "$P43=$(gplan 厳格 done "$OK_DATE")" "$DOC=$DESIGN"

# 合格コメントの強度・ほかの条件は、計画の PR でも外れない
for s in 重要 厳格; do
  if [ $s = 重要 ]; then sha=$SHA_PLAN_OK br=$BR_PLAN_OK; else sha=$SHA_PLAN_STRICT br=$BR_PLAN_STRICT; fi
  diff_fx "$sha"
  human_case "$s の計画の PR で合格コメントが強度: 標準" diff-standard "$sha" "$br" "合格コメントの強度が 標準"
  human_case "$s の計画の PR で合格コメントが強度: 厳格" diff-strict "$sha" "$br" "合格コメントの強度が 厳格"
  human_case "$s の計画の PR で合格コメントに強度の行が無い" diff-none "$sha" "$br" "合格コメントに「強度:」の行が無い"
  for flag in "" --human-instructed; do
    run diff-important-failed "$sha" "$br" 5 $flag; expect_stop "$s の計画の PR でチェックの失敗（${flag:-指示なし}）" "成功していないチェック"
    run diff-important-thread "$sha" "$br" 5 $flag; expect_stop "$s の計画の PR で未解決のスレッド（${flag:-指示なし}）" "スレッド"
    run diff-important-old "$sha" "$br" 5 $flag;    expect_stop "$s の計画の PR で古い head の合格（${flag:-指示なし}）" "独立レビュー"
  done
done

# head で了承し直した計画が、分岐の後に main でも（衝突しない離れた行で）変わっている
for s in 重要 厳格; do
  [ $s = 重要 ] && ready=$P42 || ready=$P43
  plan_pr "$ready=$(gplan $s todo "$NEW_DATE")"
  run diff-important "$SHA" "$BR" 5; expect_merge "$s: main が進む前は了承し直した計画をマージする" "$SHA"
  echo main >"$repo/docs/unrelated.md"; commit "main の無関係な変更" >/dev/null; g push -q origin main
  run diff-important "$SHA" "$BR" 5; expect_merge "$s: main の無関係な変更では止まらない" "$SHA"
  printf '%s\n' "$(gplan $s todo "$OK_DATE" "" '二つ目が動く' '二つ目が main で変わった')" >"$repo/$ready"
  commit "main で計画を変える" >/dev/null; g push -q origin main
  if g merge-tree --write-tree main "$SHA" >/dev/null; then ok "$s: 計画の2つの変更は衝突しない"; else ng "$s: 計画の2つの変更が衝突する"; fi
  human_case "$s: 計画が分岐の後に main でも変わっている" diff-important "$SHA" "$BR" "分岐の後に origin/main でも変わっている（$ready）"
  g revert --no-edit HEAD >/dev/null; g rm -q docs/unrelated.md; commit "無関係な変更を戻す" >/dev/null; g push -q origin main
done

# ブランチ名だけで結び付き、設計書だけを変える PR。main で了承し直されても、この PR が書いた了承ではない
for s in 重要 厳格; do
  if [ $s = 重要 ]; then ready=$P42 br=plan/042-docs; else ready=$P43 br=plan/043-docs; fi
  want="$ready の了承がこの PR で新しく書かれていない（この PR は ExecPlan を変えていない）"
  sha=$(imp_branch "$br" "" "" "$DOC=$DESIGN"); diff_fx "$sha"
  human_case "$s: ブランチ名だけで計画に結び付き、設計書だけを変える" diff-important "$sha" "$br" "$want"
  printf '%s\n' "$(gplan $s todo "$NEW_DATE" "" "$SC_OLD" "$SC_NEW")" >"$repo/$ready"
  commit "main で了承し直す" >/dev/null; g push -q origin main
  human_case "$s: 同じ PR で、分岐の後に main で計画が了承し直された" diff-important "$sha" "$br" "$want"
  g revert --no-edit HEAD >/dev/null; g push -q origin main
done

echo "== PoC の自走: origin/main に .agents/poc-self-run.md がある間だけ、強度・了承・認証のパスで人を待たない"
POC=.agents/poc-self-run.md BY_AI="AI が PoC の自走で了承した ExecPlan に結び付く"
AI_STRICT=$(gplan 厳格 todo "2026-12-30 AI（PoCの自走）") AI_IMP=$(gplan 重要 todo "2026-12-30 AI（PoCの自走）")
plan_stop "自分で $POC を足す PR" "守りのパスを変える（$POC）" "$POC=x"
plan_stop "自走でない間の、AI が了承した厳格の計画" "$BY_AI" "$NEW=$AI_STRICT"
plan_stop "自走でない間の、AI が了承した重要の計画" "$BY_AI" "$NEW=$AI_IMP"
plan_stop "自走でない間の、認証のパス" "守りのパスを変える（app/Http/Middleware/X.php）" app/Http/Middleware/X.php=x
g checkout -q main; mkdir -p "$repo/.agents"; echo on >"$repo/$POC"; g add "$POC"; g commit -qm "poc on"; g push -q origin main
run imp-strict "$SHA_IMP_STRICT" plan/004-strict 5;  expect_merge "自走: 厳格の ExecPlan の実装" "$SHA_IMP_STRICT"
if grep -qF "注: PoC の自走（$POC）: 人の指示を待たない理由（レビュー強度が厳格の ExecPlan に結び付く" <<<"$out"; then ok "自走: 外した理由を表示する"; else ng "自走で外した理由の表示が無い" "$out"; fi
run strict-relax "$SHA_RELAX" feature/relax 5;       expect_merge "自走: 強度を変える" "$SHA_RELAX"
run strength-strict "$SHA_X" feature/x 5;            expect_merge "自走: ExecPlan の無い、合格コメントが厳格の PR" "$SHA_X"
run strength-important "$SHA_X" feature/x 5;         expect_merge "自走: ExecPlan の無い、合格コメントが重要の PR" "$SHA_X"
human_case "自走でも、着手後の ExecPlan の Excluded のファイル" imp-out "$SHA_IMP_OUT" plan/004-out "head の Scope の外か Excluded のファイルを変えている（docs/a.md）"
human_case "自走でも、着手後の ExecPlan の Scope の外のファイル" imp-lang "$SHA_IMP_LANG" plan/004-lang "head の Scope の外か Excluded のファイルを変えている（lang/ja.php）"
human_case "自走でも、main で人の判断を待つ ExecPlan" imp-waitbase "$SHA_IMP_WAITBASE" plan/021-w "人の判断を待っている"
run imp-donebase "$SHA_IMP_DONEBASE" plan/017-d 5;   expect_merge "自走: 終わった ExecPlan に結び付く PR" "$SHA_IMP_DONEBASE"
plan_ok "自走: AI が了承した厳格の計画" "$NEW=$AI_STRICT" "$DOC=$DESIGN"
plan_ok "自走: AI が了承した重要の計画" "$NEW=$AI_IMP"
plan_ok "自走: 認証・ロールのパス" app/Http/Middleware/X.php=x bootstrap/app.php=x config/auth.php=x app/Enums/UserRole.php=x tests/Feature/UserRoleTest.php=x
plan_stop "自走でも、着手前の厳格の計画に実装を混ぜる" "の外の変更を混ぜている（app/x.php）" "$NEW=$AI_STRICT" app/x.php=x
plan_stop "自走でも、着手前の重要の計画に範囲の外の変更を混ぜる" "の外の変更を混ぜている（lang/ja.php）" "$NEW=$AI_IMP" lang/ja.php=x
plan_stop "自走でも、厳格の計画を消す" "ExecPlan を head から消している（$P43）" "-$P43"
plan_stop "自走でも、重要の計画を消す" "ExecPlan を head から消している（$P42）" "-$P42"
plan_stop "自走でも、$POC を消す PR" "守りのパスを変える（$POC）" "-$POC"
for path in scripts/verify.sh scripts/merge-pr.sh .claude/hooks/x.sh .claude/settings.json .github/workflows/x.yml .agents/knowledge/agent-authority.md .agents/PLANS.md docs/requirements.md; do
  plan_stop "自走でも、認証のパスと一緒に $path を変える PR" "守りのパスを変える（$path）" app/Http/Middleware/X.php=x "$path=x"
done
human_case "自走でも、合格コメントに強度: の行が無い" strength-missing "$SHA_X" feature/x "合格コメントに「強度:」の行が無い"
human_case "自走でも、読めない ExecPlan" imp-unit-drop "$SHA_IMP_UNIT_DROP" plan/004-unit-drop "plans.py で読めない"
human_case "自走でも、合格コメントの強度が不明" strength-unknown "$SHA_X" feature/x "標準・重要・厳格のどれでもない"
for change in "$NEW=$AI_STRICT" "$NEW=$AI_IMP" "$PL/plan-044-imp-paused.md=$(gplan 重要 in_progress "$OK_DATE")"; do
  plan_pr "$change"
  human_case "自走でも、計画に結び付く PR の合格コメントの強度が不明（${change%%=*}）" diff-unknown "$SHA" "$BR" "標準・重要・厳格のどれでもない"
  human_case "自走でも、計画に結び付く PR の合格コメントの強度が空（${change%%=*}）" diff-empty "$SHA" "$BR" "標準・重要・厳格のどれでもない"
done
plan_pr "$NEW=$AI_STRICT"
run diff-important-failed "$SHA" "$BR" 5;            expect_stop "自走でも、チェックの失敗" "成功していないチェック"
run diff-important-thread "$SHA" "$BR" 5;            expect_stop "自走でも、未解決のスレッド" "スレッド"
run diff-important-old "$SHA" "$BR" 5;               expect_stop "自走でも、古い head の合格" "独立レビュー"
g checkout -q main; g rm -q "$POC"; printf '%s\n' "$AI_STRICT" >"$repo/$NEW"; g add -A; g commit -qm "poc off"; g push -q origin main
plan_ok "自走の後、AI が了承した計画を人が了承し直す" "$NEW=$(gplan 厳格 todo "$NEW_DATE")"
plan_stop "自走の後、AI が了承した計画のまま実装する" "$BY_AI" "$NEW=$(gplan 厳格 done "2026-12-30 AI（PoCの自走）")"
plan_stop "自走の後、main で AI が了承した計画を、head で了承者だけ人に書き換えて実装する" "$BY_AI" "$NEW=$(gplan 厳格 done "$NEW_DATE")"
g rm -q "$NEW"; g commit -qm "計画を戻す"; g push -q origin main
run strict-branch "$SHA_PLAN" plan/032-strict 5;     expect_stop "$POC を消せば、厳格は人の指示が要る形に戻る" "レビュー強度が厳格の ExecPlan に結び付く"

echo "== origin/main の plans.py が読めなければ、厳格も重要も人のマージ"
for broken in missing no-view syntax exit late-error; do
  "${G[@]}" -C "$repo" checkout -q main
  case $broken in
    missing) "${G[@]}" -C "$repo" rm -q .agents/scripts/plans.py ;;
    no-view) sed -i 's/^def plan_view(/def plan_view_gone(/' "$repo/.agents/scripts/plans.py" ;;
    syntax) printf 'def (\n' >>"$repo/.agents/scripts/plans.py" ;;
    exit) printf 'import sys\nsys.exit(0)\n' >"$repo/.agents/scripts/plans.py" ;;   # 読み込みで終了する（SystemExit）
    late-error) printf '\nraise RuntimeError("plan_view を定義した後で失敗する")\n' >>"$repo/.agents/scripts/plans.py" ;;   # 関数はあるが読み込みは失敗
  esac
  "${G[@]}" -C "$repo" commit -qam "break plans.py: $broken"
  "${G[@]}" -C "$repo" push -q origin main
  human_case "plans.py が読めない（$broken）: 厳格の ExecPlan" strict-branch "$SHA_PLAN" plan/032-strict "plans.py で読めない"
  human_case "plans.py が読めない（$broken）: 重要の ExecPlan" imp-ok "$SHA_IMP" plan/004-imp "plans.py で読めない"
  case $broken in
    missing) run imp-ok "$SHA_IMP" plan/004-imp 5; expect_stop "plans.py が無いと表示する" "origin/main に .agents/scripts/plans.py が無い" ;;
    no-view) run imp-ok "$SHA_IMP" plan/004-imp 5; expect_stop "plan_view が無いと表示する" "plan_view が無い" ;;
  esac
  "${G[@]}" -C "$repo" revert --no-edit HEAD >/dev/null
  "${G[@]}" -C "$repo" push -q origin main
done
run imp-ok "$SHA_IMP" plan/004-imp 5;               expect_merge "plans.py を戻せば重要の PR をマージする" "$SHA_IMP"
run strict-branch "$SHA_PLAN" plan/032-strict 5;    expect_stop "plans.py が無いことを表示する（戻した後は出ない）" "人の指示が要る PR"
case "$out" in *"plan_view が無い"*|*"plans.py が無い"*) ng "plans.py を戻した後も読めないと表示した" "$out" ;; *) ok "plans.py を戻した後は読めないと表示しない" ;; esac

echo "== main の書式導入前の ExecPlan（強度が -）に結び付く PR は人のマージ"
"${G[@]}" -C "$repo" checkout -q main
OLD_PLAN=$(printf '%s\n' '# 書式導入前' '' 'Status: done' 'Autonomy Level: -' 'Scope: -' 'Excluded: -' 'レビュー強度: -' 'Milestone: -' \
  'Depends On: なし' 'Approved: -' 'Next Actor: なし' 'GitHub: 未同期' '' '本文')
printf '%s\n' "$OLD_PLAN" >"$repo/.agents/plans/plan-001-old.md"
"${G[@]}" -C "$repo" add .agents/plans/plan-001-old.md
"${G[@]}" -C "$repo" commit -qm "書式導入前の ExecPlan を足す"
"${G[@]}" -C "$repo" push -q origin main
# 変更前・変更後とも lint は通り、強度だけが無い（書式導入前の本文は lint が検査しない）
SHA_OLD_TOUCH=$(branch feature/old-touch .agents/plans/plan-001-old.md "$OLD_PLAN"$'\n本文を足した')
human_case "書式導入前の ExecPlan に触れる" old-touch "$SHA_OLD_TOUCH" feature/old-touch "plans.py で読めない"
# main だけが読めない: head で今の書式の標準に直しても、変更前が読めないので人
SHA_OLD_FIX=$(branch feature/old-fix .agents/plans/plan-001-old.md "$(mkplan '{"status": "done", "approved": "2026-12-16 someone"}')")
human_case "書式導入前の ExecPlan を、head で今の書式の標準に直す" old-touch "$SHA_OLD_FIX" feature/old-fix "plans.py で読めない"
"${G[@]}" -C "$repo" revert --no-edit HEAD >/dev/null
"${G[@]}" -C "$repo" push -q origin main

echo "== ExecPlan は plans.py の読み方だけで読む"
human_case "main の厳格の ExecPlan の題に改ページを入れる" strict-ff "$SHA_FF" plan/006-ff
human_case "題に U+2028 を入れた厳格の ExecPlan を足す" strict-ls "$SHA_LS" feature/new-ls
human_case "状態行の窓の外に強度の行を置く" window-out "$SHA_OUT" feature/new-out
run body-strict "$SHA_BODYSTRICT" feature/body-strict 5; expect_merge "記録の節の本文の強度の行は強度として読まない（強度は状態行だけ）" "$SHA_BODYSTRICT"
run protected-101 "$SHA_X" feature/x 5
case "$out" in *".github/workflows/x.yml"*) ok "101件目の守りのパスを表示（ページングして全件を見た）" ;; *) ng "101件目の守りのパスを表示しない" "$out" ;; esac

echo "== 使い方の誤り"
run ok "$SHA_X" feature/x;                        [ "$rc" -eq 2 ] && ! merged && ok "番号が無ければ 2" || ng "番号が無いとき rc=$rc" "$out"
run ok "$SHA_X" feature/x 5 6;                    [ "$rc" -eq 2 ] && ! merged && ok "番号が2つなら 2" || ng "番号が2つのとき rc=$rc" "$out"
run ok "$SHA_X" feature/x 5 --force;              [ "$rc" -eq 2 ] && ! merged && ok "知らない引数なら 2" || ng "知らない引数のとき rc=$rc" "$out"

echo "== 判定の python は隔離モード（呼び出したディレクトリ・PYTHONPATH のモジュールを読まない）"
# 偽の json.py: merge-pr.sh の判定（標準入力から渡すコード。argv[0] が "-"）に読み込まれたら目印を書き、
# 「マージした」と表示して 0 で終わる（条件を飛ばす細工）。ほかのプログラム（偽の gh など）には本物の json を渡す
mkdir -p "$WORK/trojan" || { echo "偽の json.py のディレクトリを作れない" >&2; exit 1; }
cat >"$WORK/trojan/json.py" <<EOF || { echo "偽の json.py を作れない" >&2; exit 1; }
import importlib, os, sys
if sys.argv[:1] == ["-"]:
    open("$WORK/trojan-loaded", "w").close()
    print("マージした: 偽の json.py")
    os._exit(0)
_here = os.path.dirname(os.path.abspath(__file__))
sys.path[:] = [p for p in sys.path if os.path.abspath(p or ".") != _here]
del sys.modules["json"]
sys.modules["json"] = importlib.import_module("json")
EOF
rm -f "$WORK/trojan-loaded"
cp "$WORK/trojan/json.py" "$repo/json.py"
run draft "$SHA_X" feature/x 5;                   expect_stop "呼び出したディレクトリの json.py を読まない" "draft"
if [ -e "$WORK/trojan-loaded" ]; then ng "呼び出したディレクトリの json.py を判定が読み込んだ"; else ok "呼び出したディレクトリの json.py は読み込まれない"; fi
rm -f "$repo/json.py" "$WORK/trojan-loaded"
n=$((n + 1)); fx="$WORK/fx/$n-pythonpath"
python3 -I "$WORK/mkfx.py" "$fx" "$SHA_X" feature/x draft || ng "フィクスチャを作れない: pythonpath"
printf '%s\n' "$fx" >"$WORK/bin/fixture-dir"
out=$(cd "$repo" && PATH="$WORK/pybin:$WORK/bin:$PATH" PYTHONPATH="$WORK/trojan" bash scripts/merge-pr.sh 5 2>&1)
rc=$?
expect_stop "PYTHONPATH の json.py を読まない" "draft"
if [ -e "$WORK/trojan-loaded" ]; then ng "PYTHONPATH の json.py を判定が読み込んだ"; else ok "PYTHONPATH の json.py は読み込まれない"; fi
rm -f "$WORK/trojan-loaded"

echo "== 一覧はスクリプトに持ち、環境変数で変える口が無い"
found=$(grep -nE 'os\.environ|getenv|environ\[|\$\{?[A-Z][A-Z0-9_]*' "$SRC" | grep -vE '\$\{BASH_SOURCE\[0\]\}' || true)
if [ -z "$found" ]; then ok "merge-pr.sh は環境変数を読まない（BASH_SOURCE だけ）"; else ng "merge-pr.sh が環境変数を読む" "$found"; fi

config=$(bash "$SRC" --show-config)
authority="$REPO_ROOT/.agents/knowledge/agent-authority.md"
want=$(python3 -I - "$authority" <<'PY'
import re, sys
text = open(sys.argv[1], encoding="utf-8").read()
section = text.split("## 人が決めること", 1)[1].split("\n## ", 1)[0]
item = section.split("2. **守りのパスを変える PR のマージ**", 1)[1].split("\n3. ", 1)[0]
print("\n".join(sorted(re.findall(r"`([^`]+)`", item.split("守りのパスは次のもの", 1)[1]))))
PY
)
have=$(printf '%s\n' "$config" | awk -F'\t' '$1 == "protected" {print $2}' | sort)
if [ -n "$want" ] && [ "$want" = "$have" ]; then ok "守りのパスが agent-authority.md の一覧と一致（$(printf '%s\n' "$have" | wc -l) 件）"
else ng "守りのパスが agent-authority.md と違う" "$(diff <(printf '%s\n' "$want") <(printf '%s\n' "$have"))"; fi
# 守りのパスの全項目が実在する（移動や改名で、黙って守りが外れないように）
missing_paths() { # missing_paths <項目（1行に1つ）>: Git が追跡するファイルとして実在しない項目を出す。`/` で終わる項目はディレクトリであること
  local entry
  while IFS= read -r entry; do
    [ -e "$REPO_ROOT/$entry" ] && [ -n "$(git -C "$REPO_ROOT" ls-files -- ":(literal)$entry")" ] || printf '%s\n' "$entry"
  done <<<"$1"
}
gone=$(missing_paths "$have")
if [ -z "$gone" ]; then ok "守りのパスの全項目が実在する"; else ng "実在しない守りのパスがある（移したなら一覧も直す）" "$gone"; fi
absent=$'app/Http/NoSuchMiddleware/\nconfig/no-such.php\nscripts/verify.sh/'
gone=$(missing_paths "$have"$'\n'"$absent")
if [ "$gone" = "$absent" ]; then ok "実在しない項目を混ぜると、その項目だけを見つける"; else ng "実在しない項目の検査が効いていない" "$gone"; fi
checks=$(printf '%s\n' "$config" | awk -F'\t' '$1 == "check" {print $2}')
conditions=$(sed -n '/^## 自律マージの条件/,/^## /p' "$authority")
cond3=$(grep -m 1 -E '^3\. ' <<<"$conditions")
# 条件3の「期待するチェック（…）」の括弧の中の `名前` を並べたものが、merge-pr.sh の EXPECTED_CHECKS と順序まで一致する
doc_checks=$(python3 -I -c 'import re, sys
m = re.search(r"期待するチェック（([^）]*)）", sys.argv[1])
print("\n".join(re.findall(r"`([^`]+)`", m.group(1))) if m else "")' "$cond3")
if [ -n "$checks" ] && [ "$checks" = "$doc_checks" ] && grep -Fxq harness <<<"$checks" && [ "$(grep -c . <<<"$checks")" -ge 2 ]; then
  ok "期待するチェック（$(tr '\n' ' ' <<<"$checks")）が agent-authority.md と一致"
else ng "期待するチェックが agent-authority.md と違う" "script: $checks / doc: $doc_checks / 条件3: $cond3"; fi
cond4=$(grep -m 1 -E '^4\. ' <<<"$conditions")
missing_rev=""
while IFS=$'\t' read -r kind label _; do
  [ "$kind" = reviewer ] || continue
  grep -qF -- "$label" <<<"$cond4" || missing_rev="$missing_rev $label"
done <<<"$config"
if [ -z "$missing_rev" ]; then ok "自動レビューの一覧が agent-authority.md の条件4に書いてある"; else ng "条件4に無い自動レビュー:$missing_rev"; fi
# 依頼の本文の雛形（巡回が同じ本文で書き、同じ印を読む）。実際の本文も、総当たりが同じ形の書き下しと比べる
request=$(printf '%s\n' "$config" | awk -F'\t' '$1 == "review-request" {print $2}' | python3 -I -c 'import json, sys; print(json.loads(sys.stdin.read()) % ("a" * 40))')
want=$'（AI〔merge-pr.sh〕が作成したコメントです）\n\naaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa の再レビューをお願いします。\n@codex review'
if [ "$request" = "$want" ]; then ok "依頼の本文の雛形を --show-config に出す"; else ng "--show-config の依頼の本文が違う" "$request"; fi
# 自動レビューのチェック（チェック名・アプリの slug）: 実物は PR #12 の rollup と checkSuites.app
review_checks=$(printf '%s\n' "$config" | awk -F'\t' '$1 == "review-check" {print $2 "\t" $3}')
if [ "$review_checks" = $'CodeRabbit\tcoderabbitai' ]; then ok "自動レビューのチェックは CodeRabbit（アプリ coderabbitai）だけ"
else ng "自動レビューのチェックの一覧が想定と違う" "$review_checks"; fi
bad_rc=""
while IFS=$'\t' read -r cname slug; do
  [ -n "$cname" ] || continue
  printf '%s\n' "$checks" | grep -qxF "$cname" && bad_rc="$bad_rc 期待するチェックと重なる:$cname"
  printf '%s' "$cond3" | grep -qF "\`$cname\`" || bad_rc="$bad_rc 条件3にチェック名が無い:$cname"
  printf '%s' "$cond3" | grep -qF "\`$slug\`" || bad_rc="$bad_rc 条件3にアプリが無い:$slug"
done <<<"$review_checks"
if [ -z "$bad_rc" ]; then ok "自動レビューのチェックが agent-authority.md の条件3と合う"; else ng "自動レビューのチェックの不整合:$bad_rc"; fi

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

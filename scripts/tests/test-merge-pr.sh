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
# main: merge-pr.sh と ExecPlan 2本（001 は標準、002 は厳格）
# 作業ブランチ: feature/x（docs だけ）・plan/002-strict（厳格の ExecPlan の作業ブランチ）・
#               feature/touch（厳格の ExecPlan を別のブランチから変える）・feature/relax（厳格→標準）
origin="$WORK/origin.git" repo="$WORK/repo"
"${G[@]}" init -q --bare "$origin"
"${G[@]}" init -q "$repo"
mkdir -p "$repo/scripts" "$repo/.agents/plans" "$repo/docs"
cp "$SRC" "$repo/scripts/merge-pr.sh"
printf '# 001\n\nStatus: in_progress\nレビュー強度: 標準 — テスト\n' >"$repo/.agents/plans/plan-001-standard.md"
printf '# 002\n\nStatus: in_progress\nレビュー強度: 厳格 — テスト\n' >"$repo/.agents/plans/plan-002-strict.md"
echo base >"$repo/docs/a.md"
"${G[@]}" -C "$repo" add -A
"${G[@]}" -C "$repo" commit -qm base
# origin の URL は GitHub の形にし、insteadOf で一時の bare リポジトリへ向ける
# （merge-pr.sh は origin の URL から owner/name を求めて gh に渡す）
"${G[@]}" -C "$repo" remote add origin https://github.com/o/r.git
"${G[@]}" -C "$repo" config url."$origin".insteadOf https://github.com/o/r.git
"${G[@]}" -C "$repo" push -q origin main

# 差分の同異: Codex が見たコミット C と head の組を作り、same.tsv に「名前・C・head・ブランチ・期待」を書く。
# 期待は merge（同じ差分なので待たずに進む）か ask（同じと見なさず依頼する）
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
early=$(topic pair/merge); echo more >"$repo/docs/c.md"; C=$(commit more); sync; pair "main の取り込みだけ" "$C" merge
SHA_SYNCED=$(tail -1 "$pairs" | cut -f3) SEEN_SAME=$C SEEN_OLD=$early
C=$(topic pair/rebase); g rebase -q main; pair "main の上への積み直しだけ" "$C" merge
C=$(topic pair/revert); echo x >"$repo/docs/c.md"; commit x >/dev/null; g revert --no-edit HEAD >/dev/null; pair "足した変更を打ち消した" "$C" merge
C=$(topic pair/more); sync; echo x >>"$repo/docs/b.md"; commit x >/dev/null; pair "取り込みの後に変更を足した" "$C" ask
C=$(topic pair/space); sync; sed -i 's/^  added$/   added/' "$repo/docs/long.md"; commit x >/dev/null; pair "空白だけの違い" "$C" ask
C=$(topic pair/eol); sync; sed -i 's/^  added$/  added /' "$repo/docs/long.md"; commit x >/dev/null; pair "行末の空白だけの違い" "$C" ask
C=$(topic pair/binary); sync; printf 'a\0d' >"$repo/docs/bin"; commit x >/dev/null; pair "バイナリの中身の違い" "$C" ask
C=$(topic pair/mode); sync; chmod +x "$repo/docs/long.md"; commit x >/dev/null; pair "実行権限の違い" "$C" ask
C=$(topic pair/moved); sync
python3 -I - "$repo/docs/long.md" <<'PY'
import sys
text = open(sys.argv[1]).read().replace("  added\n", "")
at = text.index("  c\n", text.index("  c\n") + 4) + 4   # 2つ目のブロック（1つ目と前後3行が同じ）
open(sys.argv[1], "w").write(text[:at] + "  added\n" + text[at:])
PY
commit x >/dev/null; pair "同じ変更を、前後の行が同じ別の箇所へ移した" "$C" ask
topic pair/unknown >/dev/null; pair "C が手元に無い" "$(printf '1%.0s' {1..40})" ask
# main に PR の変更の一部（バイナリ）だけが先に入った: 取り込みだけでも PR の差分は変わる
C=$(topic pair/part)
g checkout -q main; printf 'a\0c' >"$repo/docs/bin"; commit part >/dev/null; g push -q origin main
g checkout -q pair/part; sync; pair "main に PR の変更の一部が先に入った" "$C" ask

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
SHA_PLAN=$(branch plan/002-strict docs/a.md plan-work)
SHA_TOUCH=$(branch feature/touch .agents/plans/plan-002-strict.md $'# 002\n\nStatus: in_progress\nレビュー強度: 厳格 — 変えた')
SHA_RELAX=$(branch feature/relax .agents/plans/plan-002-strict.md $'# 002\n\nStatus: in_progress\nレビュー強度: 標準 — 下げた')
# head 側だけが厳格: 新しい厳格の ExecPlan を足す PR と、標準から厳格へ上げる PR
SHA_NEWSTRICT=$(branch feature/new-strict .agents/plans/plan-003-new.md $'# 003\n\nStatus: draft\nレビュー強度: 厳格 — 新しい')
SHA_RAISE=$(branch feature/raise .agents/plans/plan-001-standard.md $'# 001\n\nStatus: in_progress\nレビュー強度: 厳格 — 上げた')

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
        comments.append({"id": 99, "user": {"login": "yama"}, "created_at": load("stamp.json"), "body": rest[4][5:]})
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
#   codex（[種類, コミット] の並び。種類は review か要約コメントの status）・asked（依頼のコメントの並び）・
#   ready と pushed（Ready 化と最後の push からの分）・human（人の指示が要る PR にする）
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
reviews = [{"user": {"login": "coderabbitai[bot]"}, "commit_id": head, "state": "COMMENTED"},
           {"user": {"login": "someone"}, "commit_id": OLD, "state": "COMMENTED"}]
codex = ('<!-- codex-pull-request-review-summary -->\n<!-- codex-review-state:v1 '
         '{"code_review":{"commit_sha":"%s","has_any_findings":false,"status":"completed"}} -->\n要約')
judge = lambda verdict, sha, strength="強度: 標準": PREFIX + "%s %s\n%s\n範囲 main..%s" % (verdict, sha, strength, sha)
comments = [{"id": 1, "user": {"login": "chatgpt-codex-connector[bot]"}, "created_at": ago(50), "body": codex % head},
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
    files = [{"filename": ".agents/plans/plan-002-strict.md"}]
elif case == "strict-new": files = [{"filename": ".agents/plans/plan-003-new.md", "status": "added"}]
elif case == "strict-raise": files = [{"filename": ".agents/plans/plan-001-standard.md"}]
elif case == "pass-trailing":
    # 1行目に余計な語が続く（「合格 <head> ではない」）。判定として読まない
    comments[1]["body"] = PREFIX + "合格 %s ではない\n強度: 標準" % head
elif case == "pass-trailing-later":
    comments.append({"id": 3, "user": {"login": "yama"}, "created_at": ago(5),
                     "body": PREFIX + "合格 %s ではない\n強度: 標準" % head})
elif case == "rollup-null-item": pr["statusCheckRollup"].append(None)
elif case == "threads-nodes-null": threads["first"]["nodes"] = None
elif case == "strength-strict": comments[1]["body"] = judge("合格", head, "強度: 厳格")
elif case == "strength-missing": comments[1]["body"] = judge("合格", head, "範囲の説明だけ")
elif case in ("ref-fail", "ref-other", "post-fail"): open(os.path.join(out, case), "w").close()
elif case not in ("ok", "strict-branch", "times-repo-null"):
    sys.exit("知らない場合: " + case)

if auto:
    # 依頼のコメントの形は、merge-pr.sh の定数を読まずに書き下す
    ask = "（AI〔merge-pr.sh〕が作成したコメントです）\n\n%s の再レビューをお願いします。\n@codex review"
    bot = {"login": "chatgpt-codex-connector[bot]"}
    comments = comments[1:]
    for kind, sha in auto["codex"]:
        if kind == "review":
            reviews.append({"user": bot, "commit_id": sha, "state": "COMMENTED"})
        else:
            comments.append({"id": 10, "user": bot, "created_at": ago(50),
                             "body": (codex % sha).replace('"completed"', '"%s"' % kind)})
    for i, a in enumerate(auto["asked"]):
        perms[a.get("login", "yama")] = a.get("perm", "admin")
        comments.append({"id": 20 + i, "user": {"login": a.get("login", "yama")}, "created_at": ago(a["age"]),
                         "body": a.get("body", "%s") % (ask % a.get("sha", head))})
    ready_age, push_age = auto["ready"], auto["pushed"]
    if auto.get("human"): files = [{"filename": ".github/workflows/x.yml"}]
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

echo "== 自動レビュー: Codex の状態 × 依頼 × 経過時間 × ほかの条件 × 人の指示待ち"
# 期待は merge-pr.sh と別に書き下す。1ケースごとに偽の gh とリポジトリの写しを持ち、並列に走らせる。
# 結果: merge 待たずに進む / late 上限を過ぎたので注を出して進む / wait 待つ / ask 依頼して止まる / hold 依頼せずに止まる
cat >"$WORK/auto.py" <<'EOF'
import concurrent.futures, json, os, shutil, subprocess, sys
work, head, seen_same, seen_old, pairs = sys.argv[1:6]
YOUNG, OLD = 30 - 1 / 60, 30      # 29分59秒は待ち、30分ちょうどで進む
ASK = "（AI〔merge-pr.sh〕が作成したコメントです）\n\n%s の再レビューをお願いします。\n@codex review"
cases = []

def case(group, name, want, codex, asked=(), age=OLD, other="ok", flags=(), head=head, branch="pair/merge", **times):
    auto = {"codex": codex, "asked": list(asked), "ready": age, "pushed": age, **times}
    cases.append((group, name, want, auto, other, list(flags), head, branch))

# 列: 依頼なし（起点から 29:59・30:00）、29:59 前に依頼（起点から同）、30:00 前に依頼（起点から同）
TABLE = {
    "一度も現れていない": ([], "wait late wait wait late late"),
    "head を完了（要約）": ([("completed", head)], "merge merge merge merge merge merge"),
    "head を完了（レビュー）": ([("review", head)], "merge merge merge merge merge merge"),
    "同じ差分を完了（要約）": ([("completed", seen_same)], "merge merge merge merge merge merge"),
    "同じ差分を完了（レビュー）": ([("review", seen_same), ("completed", seen_old)], "merge merge merge merge merge merge"),
    "違う差分を完了": ([("review", seen_old), ("completed", seen_old)], "ask ask wait wait late late"),
    "head を実行中": ([("review", seen_old), ("running", head)], "wait late wait wait late late"),
    "head を実行中（初回）": ([("running", head)], "wait late wait wait late late"),
    "同じ差分を実行中": ([("running", seen_same)], "wait late wait wait late late"),
    "違う差分を実行中": ([("running", seen_old)], "ask ask wait wait late late"),
    "head で失敗": ([("failed", head)], "ask ask wait wait late late"),
    "違う差分で失敗": ([("failed", seen_old)], "ask ask wait wait late late"),
}
COLUMNS = [(asked, age) for asked in (None, YOUNG, OLD) for age in (YOUNG, OLD)]
for state, (codex, wants) in TABLE.items():
    for (asked, age), want in zip(COLUMNS, wants.split(), strict=True):
        for other in ("ok", "checks-running", "thread"):
            for human in (False, True):
                # ほかが欠けていればマージしない。依頼は、欠けが実行中のチェックと人の指示だけなら書く
                expected = "hold"
                if want == "ask" and other != "thread" or other == "ok" and not human:
                    expected = want
                case(state, "依頼 %s・起点 %s・%s・人の指示待ち %s" % (asked, age, other, human), expected, codex,
                     [{"age": asked}] if asked else [], age, other, human=human)

CHANGED = [("completed", seen_old)]
for other in ("draft", "fork", "conflict", "mergeable-unknown", "checks-zero", "checks-failed", "no-harness",
              "checks-running-and-failed", "review-check-failure", "review-check-spoof", "thread", "no-pass",
              "later-fail", "no-label"):
    case("ほかの条件が欠けていれば依頼しない", other, "hold", CHANGED, other=other)
for other in ("review-check-running", "review-check-neutral"):
    case("CodeRabbit は依頼を妨げない", other, "ask", CHANGED, other=other)
for other in ("protected-101", "strength-strict", "strength-missing"):
    case("人の指示待ちは依頼を妨げない", other, "ask", CHANGED, other=other)
human = ["--human-instructed"]
for codex, asked, want in ((CHANGED, [], "ask"), (CHANGED, [{"age": YOUNG}], "wait"), (CHANGED, [{"age": OLD}], "late"),
                           ([], [], "late"), ([("completed", seen_same)], [], "merge")):
    case("--human-instructed でも条件 4 は外れない", want, want, codex, asked, other="protected-101", flags=human)
case("--human-instructed でも条件 4 は外れない", "起点から 29:59", "wait", [], age=YOUNG, other="protected-101", flags=human)

marks = "依頼の印は、権限のあるアカウントの、この head の、全文が一致するコメントだけ"
for perm, want in (("read", "ask"), ("none", "ask"), ("write", "wait"), ("admin", "wait")):
    case(marks, "権限 " + perm, want, CHANGED, [{"age": YOUNG, "login": "other", "perm": perm}])
case(marks, "別の head", "ask", CHANGED, [{"age": YOUNG, "sha": seen_same}])
case(marks, "引用", "ask", CHANGED, [{"age": YOUNG, "body": "> %s"}])
case(marks, "後ろに続きがある", "ask", CHANGED, [{"age": YOUNG, "body": "%s\n続き"}])
case(marks, "新しい方から数える", "wait", CHANGED, [{"age": YOUNG}, {"age": 90}])
case(marks, "権限の無い新しい印は起点にしない", "late", CHANGED, [{"age": OLD}, {"age": 1, "login": "other", "perm": "read"}])
for perm in ("404", "500"):
    case(marks, "権限の照会が " + perm, "stop:自動レビュー: 確かめられない", CHANGED, [{"age": OLD, "login": "other", "perm": perm}])

case("起点は Ready 化と最後の push の遅い方", "push が遅い", "wait", [], ready=90, pushed=YOUNG)
case("起点は Ready 化と最後の push の遅い方", "Ready 化が遅い", "wait", [], ready=YOUNG, pushed=90)
broken = "読み書きに失敗したら止まる"
case(broken, "時刻の照会", "stop:自動レビュー: 確かめられない", [], other="times-repo-null")
case(broken, "依頼の投稿", "stop:再レビューの依頼: 確かめられない", CHANGED, other="post-fail")
with open(pairs) as handle:
    for line in handle:
        name, seen, tip, branch, want = line.rstrip("\n").split("\t")
        for kind in ("completed", "review"):
            case("差分の同異: " + name, kind, want, [(kind, seen)], head=tip, branch=branch)

SAY = {"merge": "", "late": "分たったので進む", "wait": "Codex のレビューを待っている", "ask": "再レビューを依頼した", "hold": ""}

def check(index):
    group, name, want, auto, other, flags, tip, branch = cases[index]
    home = os.path.join(work, "auto", str(index))
    fx = os.path.join(home, "fx")
    for part in ("bin", "pybin", "repo"):
        shutil.copytree(os.path.join(work, part), os.path.join(home, part))
    with open(os.path.join(home, "bin", "fixture-dir"), "w") as handle:
        handle.write(fx)
    subprocess.run([sys.executable, "-I", os.path.join(work, "mkfx.py"), fx, tip, branch, other, json.dumps(auto)], check=True)
    env = dict(os.environ, PATH="%s/pybin:%s/bin:%s" % (home, home, os.environ["PATH"]))
    done = subprocess.run(["bash", "scripts/merge-pr.sh", "5"] + flags, cwd=os.path.join(home, "repo"), env=env,
                          stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    with open(os.path.join(fx, "calls.log")) as handle:
        calls = [json.loads(line) for line in handle]
    merged = any(c[:2] == ["pr", "merge"] for c in calls)
    posts = [c for c in calls if "POST" in c]
    want, _, say = want.partition(":")
    problems = []
    if merged != (want in ("merge", "late")) or (done.returncode == 0) != merged:
        problems.append("マージしたか: %s（終了コード %d）" % (merged, done.returncode))
    post = ["api", "--hostname", "github.com", "repos/o/r/issues/5/comments", "--method", "POST", "-f", "body=" + ASK % tip]
    if other != "post-fail" and posts != ([post] if want == "ask" else []):
        problems.append("書いたコメント: %s" % posts)
    if (say or SAY[want]) not in done.stdout or "Traceback" in done.stdout:
        problems.append("表示が違う")
    if (want != "late") and SAY["late"] in done.stdout and want != "hold":
        problems.append("上限を過ぎたと表示した")
    if not os.path.exists(os.path.join(fx, "clock-fixed")):
        problems.append("時計の固定が効いていない")
    shutil.rmtree(home)
    return "%s（期待 %s）: %s\n%s" % (name, want, "、".join(problems), done.stdout) if problems else None

with concurrent.futures.ThreadPoolExecutor(os.cpu_count()) as pool:
    results = list(pool.map(check, range(len(cases))))
for group in dict.fromkeys(c[0] for c in cases):
    mine = [r for c, r in zip(cases, results) if c[0] == group]
    bad = [r for r in mine if r]
    print("%s\t%s（%d 通り）\t%s" % ("NG" if bad else "ok", group, len(mine), json.dumps("\n".join(bad), ensure_ascii=False)))
EOF
auto=$(python3 -I "$WORK/auto.py" "$WORK" "$SHA_SYNCED" "$SEEN_SAME" "$SEEN_OLD" "$pairs") || ng "総当たりが途中で終わった" "$auto"
while IFS=$'\t' read -r result name detail; do
  if [ "$result" = ok ]; then ok "$name"; else ng "$name" "$(printf '%b' "$detail")"; fi
done <<<"$auto"
changed=$(printf '{"codex":[["completed","%s"]],"asked":[],"ready":90,"pushed":90}' "$SEEN_OLD")
AUTO=$changed run ok "$SHA_SYNCED" pair/merge 5;  expect_stop "差分が変わっていれば依頼する" "再レビューを依頼した"
out=$(cd "$repo" && PATH="$WORK/pybin:$WORK/bin:$PATH" bash scripts/merge-pr.sh 5 2>&1); rc=$?
expect_stop "依頼した後の再実行は、書いたコメントを見つけて待つ" "再レビューの依頼から 0 分"
if [ "$(grep -c '"POST"' "$fx/calls.log")" -eq 1 ]; then ok "依頼は head ごとに1回"; else ng "依頼を2回書いた" "$(cat "$fx/calls.log")"; fi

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
# 厳格の判定も同じ比較先を使う: ローカルの refs/heads/origin/main で plan-002 が標準でも、
# 厳格→標準の PR は止まる
"${G[@]}" -C "$repo" checkout -q -b tmp/relaxed main
printf '# 002\n\nStatus: in_progress\nレビュー強度: 標準 — 偽\n' >"$repo/.agents/plans/plan-002-strict.md"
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
printf '# 002\n\nStatus: in_progress\nレビュー強度: 標準 — 別のリポジトリ\n' >"$WORK/other-work/.agents/plans/plan-002-strict.md"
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
human_case() { # human_case <名前> <場合> <head> <ブランチ>
  run "$2" "$3" "$4" 5;                    expect_stop "$1（指示なし）" "人の指示が要る PR"
  run "$2" "$3" "$4" 5 --human-instructed; expect_merge "$1（--human-instructed）" "$3"
}
human_case "守りのパスが101件目" protected-101 "$SHA_X" feature/x
human_case "リネーム元だけが守りのパス" renamed-from-protected "$SHA_X" feature/x
human_case "厳格の ExecPlan の作業ブランチ" strict-branch "$SHA_PLAN" plan/002-strict
human_case "別のブランチから厳格の ExecPlan を変える" strict-touch "$SHA_TOUCH" feature/touch
human_case "レビュー強度を厳格から標準へ変える" strict-relax "$SHA_RELAX" feature/relax
human_case "新しい厳格の ExecPlan を足す（head 側だけが厳格）" strict-new "$SHA_NEWSTRICT" feature/new-strict
human_case "標準から厳格へ上げる（head 側だけが厳格）" strict-raise "$SHA_RAISE" feature/raise
human_case "ExecPlan に結び付かず合格コメントが強度: 厳格" strength-strict "$SHA_X" feature/x
human_case "合格コメントに強度: の行が無い" strength-missing "$SHA_X" feature/x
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
# 自動レビューのチェック（チェック名・アプリの slug）: 実物は PR #12 の rollup と checkSuites.app
# 依頼の本文の雛形（巡回が同じ本文で書き、同じ印を読む）。実際の本文も、総当たりが同じ形の書き下しと比べる
request=$(printf '%s\n' "$config" | awk -F'\t' '$1 == "review-request" {print $2}' | python3 -I -c 'import json, sys; print(json.loads(sys.stdin.read()) % ("a" * 40))')
want=$'（AI〔merge-pr.sh〕が作成したコメントです）\n\naaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa の再レビューをお願いします。\n@codex review'
if [ "$request" = "$want" ]; then ok "依頼の本文の雛形を --show-config に出す"; else ng "--show-config の依頼の本文が違う" "$request"; fi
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

#!/usr/bin/env bash
# 自律マージの条件を確かめてから PR をマージする（ExecPlan 004 U4）
#
#   bash scripts/merge-pr.sh <番号>                      # 条件をすべて満たせばマージする
#   bash scripts/merge-pr.sh <番号> --human-instructed   # メンテナの指示でマージする PR（指示の受け方は agent-authority.md）
#   bash scripts/merge-pr.sh --show-config               # 守りのパス・期待するチェック・自動レビューの一覧と依頼の本文
#
# `.agents/knowledge/agent-authority.md`「自律マージの条件」を上から順に `gh` で確かめ、すべて満たしたときだけ、
# 確かめた head の SHA を `gh pr merge <番号> --merge --match-head-commit <SHA>` に渡してマージし、
# `ai-merged` ラベルを付ける。欠けた条件があれば、どれが欠けたかを表示して非ゼロで終わる。
#
# - 自分自身: fetch した後、作業ツリーのこのスクリプトが `origin/main` のものと違えば止まる
#   （作業ブランチで書き換えた判定で自分をマージしないため）。このスクリプトや守りのパスを変える PR を
#   `--human-instructed` でマージするときは、`origin/main` まで最新にした `main` のワークツリーから実行する
# - 比較先: fetch した `origin/main` が、gh の向き先（origin の URL から求めた owner/name）の main と
#   同じコミットでなければ止まる（insteadOf で fetch の取得先だけを別のリポジトリへ向けさせないため）
# - PoC の自走: `origin/main` に `.agents/poc-self-run.md` がある間は、「人が決めること」1 と、2 のうち認証・ロールの
#   パスでは人の指示を待たない（agent-authority.md「PoC の自走」）。規則・フック・CI・要件のパスは待つ
# - `--human-instructed` は「人が決めること」1・2 と条件 7（人の了承の確かめ）の判定だけを外す。条件 2〜6 は確かめる
# - 計画の PR（重要・厳格の ExecPlan を作る・了承する・着手前に変える PR）は、人の了承がその PR で新しく書かれていれば
#   AI がマージする（条件 7 の後半。plan_pr_problems）。了承の転記が本物かは機械では確かめられない
# - 守りのパスの一覧・期待するチェック名・自動レビューはこのファイルに持つ。
#   **環境変数で変える口は作らない**（比較先や一覧を差し替えて自分を通せないため）。
#   `agent-authority.md` の一覧と一致することは scripts/tests/test-merge-pr.sh が確かめる
# - Codex は push では見直さない。PR の差分が前回のレビューから変わっていれば、このスクリプトが head ごとに
#   1回だけ `@codex review` を書き、終了コード 1 で終わる（待つのは呼び出し側。30分たてば進む）
# - フック block-destructive は `gh pr merge` を止めてここへ誘導し、`--human-instructed` 付きの呼び出しは
#   人へ確認する（ask）
#
# 終了コード: 0 マージしてラベルを付けた / 1 欠けた条件がある・確かめられない / 2 使い方の誤り /
#             3 マージしたがラベルを付けられなかった（手で付ける）
#
# 検証は scripts/tests/test-merge-pr.sh（`gh` を偽物に丸ごと差し替え、git は一時リポジトリで本物を使う）。

set -uo pipefail

# git と gh の向き先と、git の出力の形を環境変数で変えさせない（比較先は常にこのリポジトリの origin/main）。
# 名前を並べると漏れる（GIT_DIFF_OPTS は差分の前後の行を変え、判定を変える）ので、GIT_ で始まるものをすべて外す
unset "${!GIT_@}" GH_REPO GH_HOST

command -v python3 >/dev/null 2>&1 || { echo "merge-pr.sh: python3 が要る" >&2; exit 2; }
here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd) || exit 2
self="$here/$(basename "${BASH_SOURCE[0]}")"
root=$(git -C "$here" rev-parse --show-toplevel 2>/dev/null) || { echo "merge-pr.sh: git リポジトリの中に置く" >&2; exit 2; }

# 判定の python は隔離モード（-I）で動かす。呼び出したディレクトリ（`python3 -` は sys.path の先頭が ''）や
# PYTHONPATH・ユーザーの site-packages に置いた json.py などを読ませない（PR のブランチに置いたモジュールで
# 条件を飛ばさせないため）
exec python3 -I - "$self" "$root" "$@" <<'PY'
import datetime
import functools
import json
import re
import subprocess
import sys
import types

# --- このファイルに持つ一覧（環境変数で変えない） -------------------------------

# 守りのパス（agent-authority.md「人が決めること」2）。`/` で終わるものは配下すべて
PROTECTED_PATHS = [
    ".agents/knowledge/agent-authority.md",
    ".agents/poc-self-run.md",
    ".agents/PLANS.md",
    ".agents/skills/",
    ".claude/skills",
    ".agents/scripts/plans.py",
    ".agents/scripts/tests/",
    "AGENTS.md",
    "CLAUDE.md",
    "CODEX.md",
    "docs/requirements.md",
    ".claude/hooks/",
    ".claude/settings.json",
    ".claude/agents/",
    ".claude/rules/",
    ".claude/scripts/tests/",
    ".github/",
    "scripts/verify.sh",
    "scripts/merge-pr.sh",
    "scripts/tests/",
    # 認証の中心のパス（認証・ロールの仕組みを持つファイル。誤りが外から見えにくいので、強度と Scope によらず止める）。
    # app/Models/User.php は業務の関連も持つので入れず、ロールとパスワードの性質を UserRoleTest で固定する
    "app/Http/Middleware/",
    "app/Http/Controllers/Auth/",
    "app/Http/Requests/LoginRequest.php",
    "app/Providers/",
    "bootstrap/",
    "config/auth.php",
    "config/session.php",
    "app/Enums/UserRole.php",
    "app/Actions/CreateFirstOwner.php",
    "app/Console/Commands/CreateOwnerCommand.php",
    "tests/Feature/UserRoleTest.php",
]

# PoC の自走（agent-authority.md「PoC の自走」）。このファイルが origin/main にある間だけ、下のパスと、
# 強度・了承の範囲の理由では人の指示を待たない。残りの守りのパス（規則・フック・CI・要件）は、この間も人がマージする
POC_FILE = ".agents/poc-self-run.md"
POC_OPEN_PATHS = [
    "app/Http/Middleware/",
    "app/Http/Controllers/Auth/",
    "app/Http/Requests/LoginRequest.php",
    "app/Providers/",
    "bootstrap/",
    "config/auth.php",
    "config/session.php",
    "app/Enums/UserRole.php",
    "app/Actions/CreateFirstOwner.php",
    "app/Console/Commands/CreateOwnerCommand.php",
    "tests/Feature/UserRoleTest.php",
]
assert set(POC_OPEN_PATHS) < set(PROTECTED_PATHS)
# PoC の自走で AI が了承した重要・厳格の ExecPlan の了承者（plans.py の POC_APPROVER と同じ）
POC_APPROVER = "AI（PoCの自走）"

# 期待するチェック（agent-authority.md「自律マージの条件」3）
# harness は harness.yml、ほかは ci.yml のジョブ（行列は「name (値)」）。ci.yml との一致は scripts/tests/test-ci-coverage.sh が確かめる
EXPECTED_CHECKS = ["harness", "pint-larastan", "build", "pest (mysql-8.0)", "pest (mariadb-10.6)", "browser"]

# 待つ自動レビューは Codex だけ（agent-authority.md「自律マージの条件」4）
CODEX_LOGIN = "chatgpt-codex-connector[bot]"
REVIEW_WAIT = datetime.timedelta(minutes=30)
# Codex への再レビューの依頼。投稿する形であり、依頼済みの印でもある（全文が一致するコメントだけを数える）。
# AI の明記・head の SHA・最後の行の `@codex review` という並びは、Codex が応じた実績のある形（PR #5・#6・#7）
REVIEW_REQUEST = "（AI〔merge-pr.sh〕が作成したコメントです）\n\n%s の再レビューをお願いします。\n@codex review"

# 待たない自動レビューのチェック（agent-authority.md「自律マージの条件」3 の例外）: チェック名 → アプリの slug。
# 未実施（UNPERFORMED）と実行中を条件 3 の欠けにしない。失敗は CI のチェックと同じく止める。
# 名前だけでは GitHub Actions のジョブ名などで偽装できるので、head の同じ名前のチェックを付けたアプリが
# すべてこの slug であることを GraphQL（checkSuites.app.slug）で確かめる。コミットのステータス
# （StatusContext）は付けたアプリを確かめられないので例外にしない。実物は PR #12（name: CodeRabbit、app: coderabbitai）
REVIEW_CHECKS = {"CodeRabbit": "coderabbitai"}
UNPERFORMED = ("NEUTRAL", "SKIPPED")
assert not set(REVIEW_CHECKS) & set(EXPECTED_CHECKS)

# 比較先は完全な ref 名で持つ。`origin/main` と短く書くと、ローカルの `refs/heads/origin/main` や
# タグ `origin/main` が優先される（git の ref の解決順）
COMPARE_REF = "refs/remotes/origin/main"
COMPARE_NAME = "origin/main"     # 表示用
SELF_PATH = "scripts/merge-pr.sh"
BASE_BRANCH = "main"
MERGED_LABEL = "ai-merged"
HUMAN_FLAG = "--human-instructed"
JUDGE_PREFIX = "（AI〔独立レビュー〕が作成したコメントです）判定: "
# 判定コメントの1行目は全体が完全一致するものだけを判定として読む（後ろに語が続くものは形式違い）
JUDGE_LINE = re.compile(re.escape(JUDGE_PREFIX) + r"(合格|不合格) ([0-9a-f]{40})")
# origin の URL から GitHub の owner/name を求める（gh の向き先を比較先と揃える）
ORIGIN_URL = re.compile(r"(?:https://github\.com/|ssh://git@github\.com/|git@github\.com:)"
                        r"([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?")
WRITE_PERMISSIONS = ("admin", "write")
PLAN_FILE = re.compile(r"^\.agents/plans/plan-[^/]*\.md$")
PLAN_DOCS = "docs/architecture/"   # 計画の PR が ExecPlan のほかに変えてよい場所（配下だけ）
PLAN_BRANCH = re.compile(r"^(?:plan|execplan)/([0-9]{3})-")
APPROVED_DATE = re.compile(r"^[0-9]{4}-[0-9]{2}-[0-9]{2} ")   # 日付と了承者。書式・実在・人の名前かは plan_view の lint が見る
FULL_SHA = re.compile(r"^[0-9a-f]{40}$")
FILES_LIMIT = 3000          # pulls/<番号>/files が返す上限
CHECKS_LIMIT = 100          # gh pr view の statusCheckRollup が返す上限

class Stop(Exception):
    """確かめる手段そのものが壊れた（gh / git の失敗）。欠けた条件として扱う"""


def unexpected(error):
    """想定外の例外（応答の形が違うなど）を「確かめられない」の理由にする。traceback で終わらせない"""
    return "想定外の応答（%s: %s）" % (type(error).__name__, error)


def usage(message=None):
    if message:
        print("merge-pr.sh: " + message, file=sys.stderr)
    print("使い方: bash scripts/merge-pr.sh <番号> [--human-instructed]", file=sys.stderr)
    sys.exit(2)


SELF, ROOT = sys.argv[1], sys.argv[2]
args = sys.argv[3:]
if args == ["--show-config"]:
    for path in PROTECTED_PATHS:
        print("protected\t" + path)
    for name in EXPECTED_CHECKS:
        print("check\t" + name)
    print("reviewer\tCodex\t" + CODEX_LOGIN)
    for check, slug in REVIEW_CHECKS.items():
        print("review-check\t%s\t%s" % (check, slug))
    print("review-request\t" + json.dumps(REVIEW_REQUEST))   # JSON の文字列。%s は head の40桁の SHA
    sys.exit(0)
human = HUMAN_FLAG in args
rest = [a for a in args if a != HUMAN_FLAG]
if len(rest) != 1 or not re.fullmatch(r"[1-9][0-9]*", rest[0]):
    usage("PR の番号を1つだけ渡す（受け取った引数: %s）" % " ".join(args))
NUMBER = rest[0]


# --- 外部コマンド -----------------------------------------------------------

def run(cmd, binary=False, stdin=b""):
    proc = subprocess.run(cmd, cwd=ROOT, input=stdin, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    out = proc.stdout if binary else proc.stdout.decode("utf-8", "replace")
    return proc.returncode, out, proc.stderr.decode("utf-8", "replace").strip()


# replace refs（`git replace`）で比較先の中身を差し替えさせない
GIT = ["git", "--no-replace-objects"]


def git(*cmd, binary=False, stdin=b""):
    rc, out, err = run(GIT + list(cmd), binary, stdin)
    if rc != 0:
        raise Stop("git %s が失敗した: %s" % (" ".join(cmd), err))
    return out


GH_HOSTNAME = "github.com"   # gh の向き先のホスト。既定のホスト（gh の設定）に左右させない


def gh_cmd(*cmd):
    """gh のコマンド列。`gh api` は --hostname で、`gh pr` は -R <ホスト>/<owner>/<name> でホストを固定する"""
    cmd = list(cmd)
    if cmd[:1] == ["api"]:
        cmd = ["api", "--hostname", GH_HOSTNAME] + cmd[1:]
    return ["gh"] + cmd


def repo_arg():
    """`gh pr … -R` に渡す値（ホストまで固定する）"""
    return "%s/%s" % (GH_HOSTNAME, REPO)


def gh(*cmd):
    rc, out, err = run(gh_cmd(*cmd))
    if rc != 0:
        raise Stop("gh %s が失敗した: %s" % (" ".join(cmd), err or out.strip()))
    return out


def json_values(text, what):
    """JSON の値を並べて返す（`gh api --paginate` はページごとの値を連結して出す）"""
    decoder = json.JSONDecoder()
    values, index = [], 0
    text = text.strip()
    try:
        while index < len(text):
            value, index = decoder.raw_decode(text, index)
            values.append(value)
            while index < len(text) and text[index].isspace():
                index += 1
    except ValueError:
        raise Stop("%s の応答が JSON として読めない" % what)
    if not values:
        raise Stop("%s の応答が空" % what)
    return values


def paged_list(endpoint, what):
    items = []
    for page in json_values(gh("api", "--paginate", endpoint), what):
        if not isinstance(page, list):
            raise Stop("%s の応答が配列ではない" % what)
        items.extend(page)
    return items


def graphql(query, what, **fields):
    cmd = ["api", "graphql", "-f", "query=" + query]
    for key, value in fields.items():
        if value is None:
            continue
        cmd += ["-F" if isinstance(value, int) else "-f", "%s=%s" % (key, value)]
    data = json_values(gh(*cmd), what)[0]
    if not isinstance(data, dict) or data.get("errors") or not isinstance(data.get("data"), dict):
        raise Stop("%s の GraphQL がエラーを返した" % what)
    return data["data"]


def parse_time(text):
    return datetime.datetime.strptime(text, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=datetime.timezone.utc)


missing = []      # 欠けた条件（表示して非ゼロで終わる）
waits = []        # missing のうち、head を変えずに満たせる待ち（実行中のチェック・人の指示）
notes = []        # 満たしたが知らせること


# --- 自分自身 ---------------------------------------------------------------

def file_at(rev, path, binary=False):
    """その版のファイルの中身。**その版にファイルが無ければ None**。それ以外の git の失敗は Stop"""
    git("rev-parse", "--verify", "--quiet", rev + "^{commit}")
    if not git("ls-tree", "--name-only", rev, "--", path).strip():
        return None
    return git("show", "%s:%s" % (rev, path), binary=binary)


def check_self():
    git("fetch", "--quiet", "origin", "+refs/heads/%s:%s" % (BASE_BRANCH, COMPARE_REF))
    upstream = file_at(COMPARE_REF, SELF_PATH, binary=True)
    if upstream is None:
        return "%s に %s が無い（自律マージは main に入ったスクリプトでだけ行う）" % (COMPARE_NAME, SELF_PATH)
    for path in (SELF, ROOT + "/" + SELF_PATH):
        try:
            with open(path, "rb") as handle:
                local = handle.read()
        except OSError:
            return "%s を読めない" % path
        if local != upstream:
            return ("作業ツリーの %s が %s のものと違う（書き換えた判定で自分をマージしないため。"
                    "main のワークツリーから実行する）" % (SELF_PATH, COMPARE_NAME))
    return None


try:
    reason = check_self()
except Stop as error:
    reason = str(error)
except Exception as error:   # 想定外でも traceback で終わらせない
    reason = unexpected(error)
if reason:
    print("マージしない。欠けた条件:")
    print("- 自分自身: " + reason)
    sys.exit(1)


# --- 比較先 ----------------------------------------------------------------------

def origin_repo():
    """origin の URL から owner/name を求める。gh の呼び出しはすべてこのリポジトリへ向ける
    （`-R` か `repos/<owner>/<name>`）。gh の既定の向き先と比較先（origin/main）をずらさないため"""
    url = git("config", "--get", "remote.origin.url").strip()
    match = ORIGIN_URL.fullmatch(url)
    if not match:
        raise Stop("origin の URL から GitHub の owner/name を求められない: %r" % url)
    return "%s/%s" % (match.group(1), match.group(2))


def check_compare_ref(repo):
    """fetch した比較先が gh の向き先（repo）の main と同じコミットかを確かめる。
    origin_repo() は insteadOf を当てる前の URL から求めるが、`git fetch origin` は当てた後の URL へ行く。
    ローカルの `url.<別>.insteadOf` で比較先だけ別のリポジトリの main にさせないため"""
    local = git("rev-parse", "--verify", "--quiet", COMPARE_REF + "^{commit}").strip()
    remote = gh("api", "repos/%s/git/ref/heads/%s" % (repo, BASE_BRANCH), "--jq", ".object.sha").strip()
    if not FULL_SHA.match(remote):
        raise Stop("%s の %s の SHA を読めない: %r" % (repo, BASE_BRANCH, remote))
    if local != remote:
        return ("fetch した %s（%s）が %s の %s（%s）と違う（origin の取得先が gh の向き先と違う。"
                "insteadOf などの設定を確かめる。確認中に main が進んだなら再実行）"
                % (COMPARE_NAME, local, repo, BASE_BRANCH, remote))
    return None


try:
    REPO = origin_repo()
    reason = check_compare_ref(REPO)
except Stop as error:
    reason = "確かめられない（%s）" % error
except Exception as error:   # 想定外でも traceback で終わらせない
    reason = "確かめられない（%s）" % unexpected(error)
if reason:
    print("マージしない。欠けた条件:")
    print("- 比較先: " + reason)
    sys.exit(1)


# --- PR の情報 ----------------------------------------------------------------

def load_pr(repo):
    fields = ("number,state,isDraft,isCrossRepository,mergeable,headRefName,headRefOid,"
              "baseRefName,changedFiles,statusCheckRollup")
    pr = json_values(gh("pr", "view", NUMBER, "-R", "%s/%s" % (GH_HOSTNAME, repo), "--json", fields), "gh pr view")[0]
    if not isinstance(pr, dict) or not FULL_SHA.match(str(pr.get("headRefOid", ""))):
        raise Stop("gh pr view の応答に head の SHA が無い")
    return pr


try:
    PR = load_pr(REPO)
except Exception as error:
    print("マージしない。欠けた条件:")
    print("- PR の情報: 確かめられない（%s）" % (error if isinstance(error, Stop) else unexpected(error)))
    sys.exit(1)
OWNER, NAME = REPO.split("/", 1)
HEAD = PR["headRefOid"]


def wait_for(text):
    """欠けた条件のうち、head を変えずに満たせるもの。再レビューの依頼を妨げない"""
    missing.append(text)
    waits.append(text)


def attempt(label, func):
    """1つの条件を確かめる。gh / git の失敗はその条件の欠けとして表示する"""
    try:
        func()
    except Stop as error:
        missing.append("%s: 確かめられない（%s）" % (label, error))
    except Exception as error:   # 応答の形が想定外（null の要素など）。traceback で終わらせない
        missing.append("%s: 確かめられない（%s）" % (label, unexpected(error)))


# --- 2. PR の形 ------------------------------------------------------------------

def check_shape():
    if PR.get("state") != "OPEN":
        missing.append("PR の形: open ではない（%s）" % PR.get("state"))
    if PR.get("isCrossRepository") is not False:
        missing.append("PR の形: fork からの PR（同じリポジトリのブランチからだけ）")
    if PR.get("isDraft") is not False:
        missing.append("PR の形: draft")
    if PR.get("baseRefName") != BASE_BRANCH:
        missing.append("PR の形: マージ先が %s ではない（%s）" % (BASE_BRANCH, PR.get("baseRefName")))
    mergeable = PR.get("mergeable")
    if mergeable == "CONFLICTING":
        missing.append("PR の形: %s と衝突している" % BASE_BRANCH)
    elif mergeable != "MERGEABLE":
        missing.append("PR の形: 衝突の有無がまだ分からない（%s。少し待って再実行）" % mergeable)


# --- 3. チェック -------------------------------------------------------------------

def check_checks():
    rollup = PR.get("statusCheckRollup")
    if rollup is None:
        rollup = []
    if not isinstance(rollup, list):
        raise Stop("statusCheckRollup が配列ではない")
    if len(rollup) >= CHECKS_LIMIT:
        raise Stop("チェックが %d 件以上あり全件を確かめられない" % CHECKS_LIMIT)
    if not rollup:
        missing.append("チェック: head に付いたチェックが0件")
        return
    pending, failed, succeeded = [], [], set()
    review_checks = []   # 未実施か実行中の自動レビューのチェック: (名前, 状態, 偽物のときの行き先)
    for item in rollup:
        if item.get("__typename") == "StatusContext":
            name, state = item.get("context"), item.get("state")
            if state == "SUCCESS":
                succeeded.add(name)
            elif state in ("PENDING", "EXPECTED"):
                pending.append(name)
            else:
                failed.append("%s（%s）" % (name, state))
            continue
        name = item.get("name")
        review_check = item.get("__typename") == "CheckRun" and name in REVIEW_CHECKS
        if item.get("status") != "COMPLETED":
            if review_check:
                review_checks.append((name, item.get("status"), pending))
            else:
                pending.append(name)
        elif item.get("conclusion") == "SUCCESS":
            succeeded.add(name)
        elif review_check and item.get("conclusion") in UNPERFORMED:
            review_checks.append((name, item.get("conclusion"), failed))
        else:
            # 「すべて完了して成功」（agent-authority.md「自律マージの条件」3）。CI のチェックは SKIPPED・NEUTRAL も
            # 成功に数えない。__typename が CheckRun でも StatusContext でもないものもここで不成立にする
            failed.append("%s（%s）" % (name, item.get("conclusion")))
    try:
        # 照会に失敗したら Stop（条件 3 の欠け）。ほかの欠けは finally で記録する
        apps = check_run_apps({name for name, _, _ in review_checks}) if review_checks else {}
        for name, state, otherwise in review_checks:
            if set(apps.get(name, [])) == {REVIEW_CHECKS[name]}:
                notes.append("チェック: 自動レビューの %s は %s。待たずに進む" % (name, state))
            else:
                otherwise.append("%s（%s。アプリ %s が付けたチェックと確かめられない）" % (name, state, REVIEW_CHECKS[name]))
    finally:
        if pending:
            wait_for("チェック: 実行中のチェックがある: " + "、".join(map(str, pending)))
        for name in EXPECTED_CHECKS:
            if name not in succeeded and name not in pending:
                missing.append("チェック: 期待するチェック %s が成功の中に無い" % name)
        if failed:
            missing.append("チェック: 成功していないチェックがある: " + "、".join(map(str, failed)))


CHECK_APPS_QUERY = """
query($owner: String!, $name: String!, $number: Int!) {
  repository(owner: $owner, name: $name) {
    pullRequest(number: $number) {
      commits(last: 1) {
        nodes { commit { oid checkSuites(first: 100) {
          pageInfo { hasNextPage }
          nodes { app { slug } checkRuns(first: 100) { pageInfo { hasNextPage } nodes { name } } }
        } } }
      }
    }
  }
}
"""


def check_run_apps(names):
    """head の、names の名前のチェック（CheckRun）を付けたアプリの slug を名前ごとに返す（全件。アプリが無ければ None）"""
    pr = graphql(CHECK_APPS_QUERY, "チェックを付けたアプリ",
                 owner=OWNER, name=NAME, number=int(NUMBER))["repository"]["pullRequest"]
    commits = pr["commits"]["nodes"]
    if not commits or commits[0]["commit"]["oid"] != HEAD:
        raise Stop("head のコミットが確認中に変わった")
    suites = commits[0]["commit"]["checkSuites"]
    if suites["pageInfo"]["hasNextPage"]:
        raise Stop("チェックスイートが100件以上あり全件を確かめられない")
    apps = {}
    for suite in suites["nodes"]:
        if suite["checkRuns"]["pageInfo"]["hasNextPage"]:
            raise Stop("チェックスイートのチェックが100件以上あり全件を確かめられない")
        slug = (suite.get("app") or {}).get("slug")
        for run in suite["checkRuns"]["nodes"]:
            if run["name"] in names:
                apps.setdefault(run["name"], []).append(slug)
    return apps


# --- 4. 自動レビュー ------------------------------------------------------------------

TIMES_QUERY = """
query($owner: String!, $name: String!, $number: Int!) {
  repository(owner: $owner, name: $name) {
    pullRequest(number: $number) {
      createdAt
      timelineItems(last: 100, itemTypes: [READY_FOR_REVIEW_EVENT, HEAD_REF_FORCE_PUSHED_EVENT]) {
        nodes { __typename ... on ReadyForReviewEvent { createdAt } ... on HeadRefForcePushedEvent { createdAt } }
      }
      commits(last: 1) {
        nodes { commit { oid committedDate checkSuites(first: 100) { nodes { createdAt } } } }
      }
    }
  }
}
"""


def review_base_time():
    """Ready 化と最後の push の遅い方。push の時刻は head のコミット日時・強制 push・
    チェックスイートの作成（push で作られる）のうち最も遅いもので見る（遅めに見て待つ側へ倒す）"""
    pr = graphql(TIMES_QUERY, "Ready 化と push の時刻",
                 owner=OWNER, name=NAME, number=int(NUMBER))["repository"]["pullRequest"]
    ready = [parse_time(n["createdAt"]) for n in pr["timelineItems"]["nodes"]
             if n.get("__typename") == "ReadyForReviewEvent"]
    pushed = [parse_time(n["createdAt"]) for n in pr["timelineItems"]["nodes"]
              if n.get("__typename") == "HeadRefForcePushedEvent"]
    commits = pr["commits"]["nodes"]
    if not commits or commits[0]["commit"]["oid"] != HEAD:
        raise Stop("head のコミットが確認中に変わった")
    commit = commits[0]["commit"]
    pushed.append(parse_time(commit["committedDate"]))
    pushed += [parse_time(s["createdAt"]) for s in commit["checkSuites"]["nodes"]]
    ready_at = max(ready) if ready else parse_time(pr["createdAt"])
    return max([ready_at] + pushed)


CODEX_STATE = re.compile(r"<!--\s*codex-review-state:v1\s*(\{.*?\})\s*-->", re.DOTALL)


def codex_commits():
    """Codex の完了したレビューの対象コミットと、実行中のレビューの対象コミット → 始まった時刻。
    Codex は指摘が無いとレビューを付けず、要約コメントにレビューしたコミットと状態（running・completed・failed）を書く。
    どちらも無ければ None（まだ一度も現れていない）"""
    by_codex = lambda item: (item.get("user") or {}).get("login") == CODEX_LOGIN
    reviews = paged_list("repos/%s/pulls/%s/reviews?per_page=100" % (REPO, NUMBER), "レビュー")
    found = [("completed", r.get("commit_id"), None) for r in reviews if by_codex(r)]
    for comment in filter(by_codex, issue_comments()):
        match = CODEX_STATE.search(comment.get("body") or "")
        if match:
            try:
                state = json.loads(match.group(1)).get("code_review") or {}
            except ValueError:
                raise Stop("Codex の要約コメントの状態を読めない")
            found.append((state.get("status"), state.get("commit_sha"), comment["updated_at"]))
    if not found:
        return None
    found = [f for f in found if FULL_SHA.match(str(f[1]))]
    return ({sha for status, sha, _ in found if status == "completed"},
            {sha: parse_time(at) for status, sha, at in found if status == "running"})


@functools.lru_cache(maxsize=None)
def fetch_head():
    """head のコミットを origin から手元に取る"""
    git("fetch", "--quiet", "origin", "refs/heads/" + PR["headRefName"])
    if git("rev-parse", "FETCH_HEAD").strip() != HEAD:
        raise Stop("fetch した head が PR の head と違う（確認中に push された）")


def patch_id(base, commit):
    """base からの差分の ID。行番号だけを無視し、空白も前後の行も区別する。バイナリは blob の ID で見分ける"""
    patch = git("diff-tree", "-r", "-p", "--full-index", "--no-ext-diff", base, commit, binary=True)
    return git("patch-id", "--verbatim", stdin=patch)


def same_change(commit):
    """commit と head で、main との merge-base からの差分が同じか（main の取り込みだけなら同じになる）。
    差分の ID は変更の位置を区別しないので、commit の差分を head の merge-base に当てると head の中身に
    なることも確かめる。commit が手元に無い・求められないなら、同じと見なさない"""
    if commit == HEAD:
        return True
    fetch_head()
    try:
        old, new = [git("merge-base", COMPARE_REF, c).strip() for c in (commit, HEAD)]
        merged = git("merge-tree", "--write-tree", "--merge-base=" + old, new, commit).strip()
        return merged == git("rev-parse", HEAD + "^{tree}").strip() and patch_id(old, commit) == patch_id(new, HEAD)
    except Stop:
        return False


def review_requested_at():
    """この head の再レビューを依頼した時刻（書き込み権限のあるアカウントの依頼だけを数える）。無ければ None。
    古いコメントを依頼の本文に書き換えても古い依頼にならないよう、更新の時刻で見る"""
    found = [c for c in issue_comments()
             if (c.get("body") or "").replace("\r\n", "\n").strip() == REVIEW_REQUEST % HEAD]
    writers = {login for login in {c["user"]["login"] for c in found} if permission(login) in WRITE_PERMISSIONS}
    return max((parse_time(c["updated_at"]) for c in found if c["user"]["login"] in writers), default=None)


def check_auto_reviews():
    """Codex が今の差分を見たか。見ていなければ、依頼が要る（UNSEEN）か、来るはずのレビューを30分まで待つ。
    一度も現れていなければ依頼せずに待つ（Ready 化で始まる自動レビューと重なるため）"""
    commits = codex_commits()
    completed, in_progress = commits or (set(), {})
    seen = next(filter(same_change, sorted(completed, key=lambda c: (c != HEAD, c))), None)
    if seen:
        if seen != HEAD:
            notes.append("自動レビュー: Codex がレビューした %s から PR の差分が変わっていないので進む" % seen)
        return
    requested = review_requested_at()
    started = max((at for commit, at in in_progress.items() if same_change(commit)), default=None)
    if commits and not requested and not started:
        missing.append(UNSEEN)
        return
    # 待つ起点は最も遅いもの。push より前に書かれた依頼や、手書きの依頼で始まったレビューの最中に進まないため
    start, origin = max((at, what) for at, what in (
        (review_base_time(), "Ready 化か最後の push"), (requested, "再レビューの依頼"), (started, "レビューの開始")) if at)
    elapsed = datetime.datetime.now(datetime.timezone.utc) - start
    minutes = int(elapsed.total_seconds() // 60)
    if elapsed >= REVIEW_WAIT:
        notes.append("自動レビュー: Codex が今の差分を見ていないが、%sから %d 分たったので進む" % (origin, minutes))
    else:
        missing.append("自動レビュー: Codex のレビューを待っている（%sから %d 分。30分まで待つ）" % (origin, minutes))


UNSEEN = "自動レビュー: Codex が今の差分を見ていない（ほかの条件がそろえば、再レビューを依頼する）"


def request_review():
    """ほかに欠けた条件が無い（waits を除く）ときだけ依頼する。
    head がこの後に変わると分かっているのに、Codex の利用枠を使わないため"""
    if UNSEEN not in missing or set(missing) - set(waits) != {UNSEEN}:
        return
    gh("api", "repos/%s/issues/%s/comments" % (REPO, NUMBER), "--method", "POST", "-f", "body=" + REVIEW_REQUEST % HEAD)
    missing[missing.index(UNSEEN)] = ("自動レビュー: Codex が今の差分を見ていないので、再レビューを依頼した"
                                      "（返るか30分たったら再実行する）")


# --- 5. スレッド -----------------------------------------------------------------

THREADS_QUERY = """
query($owner: String!, $name: String!, $number: Int!, $cursor: String) {
  repository(owner: $owner, name: $name) {
    pullRequest(number: $number) {
      reviewThreads(first: 100, after: $cursor) {
        nodes { isResolved }
        pageInfo { hasNextPage endCursor }
      }
    }
  }
}
"""


def check_threads():
    cursor, unresolved, pages = None, 0, 0
    while True:
        pages += 1
        if pages > 100:
            raise Stop("レビュースレッドのページが多すぎる")
        threads = graphql(THREADS_QUERY, "レビュースレッド", owner=OWNER, name=NAME,
                          number=int(NUMBER), cursor=cursor)["repository"]["pullRequest"]["reviewThreads"]
        unresolved += sum(1 for t in threads["nodes"] if t.get("isResolved") is not True)
        if not threads["pageInfo"]["hasNextPage"]:
            break
        cursor = threads["pageInfo"]["endCursor"]
        if not cursor:
            raise Stop("レビュースレッドの続きのカーソルが無い")
    if unresolved:
        missing.append("スレッド: 未解決のレビュースレッドが %d 件" % unresolved)


# --- 6. 独立レビュー ------------------------------------------------------------------

def issue_comments():
    """PR のコメント。**キャッシュしない**（確認のあいだに付いた判定を読み落とさないため。毎回取得し直す）"""
    return paged_list("repos/%s/issues/%s/comments?per_page=100" % (REPO, NUMBER), "コメント")


def permission(login):
    """書き込み権限の有無。`permission` は旧来の4値（admin・write・read・none）だけを見る"""
    out = gh("api", "repos/%s/collaborators/%s/permission" % (REPO, login))
    data = json_values(out, "%s の権限" % login)[0]
    value = data.get("permission") if isinstance(data, dict) else None
    if value not in ("admin", "write", "read", "none"):
        raise Stop("%s の権限の値が想定外: %r" % (login, value))
    return value


STRENGTH = {"passed": False, "value": None}   # head の合格と、その「強度:」の値（行が無ければ None）


def check_independent_review():
    judged = []
    for c in issue_comments():
        lines = (c.get("body") or "").replace("\r\n", "\n").split("\n")
        first = lines[0].strip()
        if not first.startswith(JUDGE_PREFIX):
            continue
        parts = first[len(JUDGE_PREFIX):].split()
        sha = parts[1] if len(parts) > 1 else ""
        full = JUDGE_LINE.fullmatch(first)
        # 1行目全体が形式どおりのものだけを判定として読む。形式違い（後ろに語が続くなど）は
        # 合格と数えない（同じ head にあれば、最新なら止まる）
        verdict = full.group(1) if full else "形式違い（%s）" % first[len(JUDGE_PREFIX):]
        second = lines[1].strip() if len(lines) > 1 else ""
        strength = second[len("強度:"):].strip() if second.startswith("強度:") else None
        judged.append({"verdict": verdict, "sha": sha, "strength": strength,
                       "claimed": parts[0] if parts else "",
                       "login": (c.get("user") or {}).get("login"),
                       "at": c.get("created_at") or "", "id": c.get("id") or 0})
    on_head = [j for j in judged if j["sha"] == HEAD]
    if not on_head:
        others = sorted({j["sha"] for j in judged if j["claimed"] == "合格"})
        if others:
            missing.append("独立レビュー: 合格コメントの SHA が head（%s）と一致しない（%s。40桁で完全一致が要る）"
                           % (HEAD, "、".join(others)))
        else:
            missing.append("独立レビュー: head の合格コメントが無い")
        return
    writers = {}
    for login in sorted({j["login"] for j in on_head}):
        writers[login] = permission(login) in WRITE_PERMISSIONS
    counted = [j for j in on_head if writers.get(j["login"])]
    if not counted:
        missing.append("独立レビュー: head の判定コメントの投稿者に書き込み権限が無い（%s）"
                       % "、".join(sorted(writers)))
        return
    latest = max(counted, key=lambda j: (j["at"], j["id"]))
    if latest["verdict"] != "合格":
        missing.append("独立レビュー: 同じ head の最新の判定が合格ではない（%s）" % latest["verdict"])
        return
    STRENGTH["passed"] = True
    STRENGTH["value"] = latest["strength"]


# --- 1. 人の指示が要る PR ----------------------------------------------------------------

def protected(path, entries=PROTECTED_PATHS):
    for entry in entries:
        if entry.endswith("/"):
            if path.startswith(entry):
                return True
        elif path == entry or path.startswith(entry + "/"):
            return True
    return False


PLANS_SCRIPT = ".agents/scripts/plans.py"
PLANS_MODULE = {}


def plans_module():
    """origin/main の plans.py を読み込む（作業ブランチで書き換えた読み方で自分を通さないため）。
    無い・plan_view が無い・読み込めないときは None（結び付く ExecPlan は読めないとして人のマージにする）"""
    if "loaded" not in PLANS_MODULE:
        PLANS_MODULE["loaded"] = None
        src = file_at(COMPARE_REF, PLANS_SCRIPT)
        if src is None:
            notes.append("%s に %s が無い（結び付く ExecPlan は読めないとして人のマージ）" % (COMPARE_NAME, PLANS_SCRIPT))
        else:
            module = types.ModuleType("merge_pr_plans")
            module.__file__ = "%s:%s" % (COMPARE_NAME, PLANS_SCRIPT)
            sys.modules[module.__name__] = module   # dataclass が自分のモジュールを引くため
            try:
                exec(compile(src, module.__file__, "exec"), module.__dict__)
            except BaseException as error:   # 読み込めない（SystemExit も含む）ことは表示して人のマージへ倒す
                notes.append("%s を読み込めない（%s）" % (module.__file__, error))
                module = None
            if module is not None and callable(getattr(module, "plan_view", None)):
                PLANS_MODULE["loaded"] = module
            elif module is not None:
                notes.append("%s に plan_view が無い（結び付く ExecPlan は読めないとして人のマージ）" % module.__file__)
    return PLANS_MODULE["loaded"]


def plan_view(rev, path):
    """その版の ExecPlan を plans.py の plan_view で読んだ結果。その版に無ければ None。読めなければ "unreadable" """
    text = file_at(rev, path)
    if text is None:
        return None
    module = plans_module()
    if module is None:
        return "unreadable"
    view = module.plan_view(path, text)
    if view["problems"] or view["strength"] is None:
        return "unreadable"
    return view


def under(path, entries, subtree=False):
    """entries のどれかの中にあるか（`/` で終わるものは配下、それ以外はそのファイルだけ）。
    subtree なら `/` の無いものも配下を含める（Excluded は止める向きに読む）"""
    return any(path.startswith(e) if e.endswith("/") else (path == e or (subtree and path.startswith(e + "/")))
               for e in entries)


def check_important(plan, base, paths, plans):
    """着手後の重要の ExecPlan に結び付く PR を AI がマージしてよいか（agent-authority.md「自律マージの条件」7）。欠けた理由の一覧。
    値は origin/main（了承が既に入っている版）からだけ読む。ExecPlan の中身が了承の範囲から出ていないかは独立レビューが見る。
    head が todo の ExecPlan には使わない（ExecPlan のファイルを Scope の外と数えないので、古い了承のまま中身を変えた PR が通る）"""
    if base is None or base["strength"] != "重要":
        return ["ExecPlan %s が %s で重要ではない（人の了承が main に入っていない）" % (plan, COMPARE_NAME)]
    reasons = []
    if base["status"] == "done" or (base["next_actor"] or "").startswith("human"):
        reasons.append("ExecPlan %s は %s で %s・%s（終わったものと人の判断を待つものは人がマージする）"
                       % (plan, COMPARE_NAME, base["status"], base["next_actor"]))
    outside = sorted(p for p in paths if p not in plans and (not under(p, base["scope"]) or under(p, base["excluded"], subtree=True)))
    if outside:
        reasons.append("ExecPlan %s の Scope の外か Excluded のファイルを変えている（%s）" % (plan, "、".join(outside)))
    return reasons


def poc_plan_problems(pending, started, views, paths, plans):
    """PoC の自走でも人の指示を待つ、重要・厳格の ExecPlan の理由（agent-authority.md「PoC の自走」）。
    Scope は head から読む（自走の間の再了承は AI が同じ PR で行うため。中身の変え方が妥当かは独立レビューが見る）"""
    found = []
    gone = [p for p in pending if views[p][1] is None]
    if gone:   # ExecPlan をやめるのは人（agent-authority.md「人が決めること」6）。改名とは見分けないので、改名も止める
        found.append("重要・厳格の ExecPlan を head から消している（%s）" % "、".join(gone))
    mixed = sorted({p for p in paths if p not in plans and not p.startswith(PLAN_DOCS)}) if len(pending) > len(gone) else []
    if mixed:   # 実装は in_progress にしてから行う。着手前のまま混ぜると、下の Scope の検査を通らない
        found.append("着手前の重要・厳格の ExecPlan に、ExecPlan と %s の外の変更を混ぜている（%s）" % (PLAN_DOCS, "、".join(mixed)))
    for plan in started:
        base, head = views[plan]
        if isinstance(base, dict) and (base["next_actor"] or "").startswith("human"):
            found.append("ExecPlan %s は %s で人の判断を待っている（%s）" % (plan, COMPARE_NAME, base["next_actor"]))
        if isinstance(base, dict) and base["status"] == "done" or not isinstance(head, dict):
            continue   # 終わった ExecPlan の記録の直しは、その Scope で縛らない。読めないものは呼び出し側が止める
        outside = sorted(p for p in paths if p not in plans
                         and (not under(p, head["scope"]) or under(p, head["excluded"], subtree=True)))
        if outside:
            found.append("ExecPlan %s の head の Scope の外か Excluded のファイルを変えている（%s）" % (plan, "、".join(outside)))
    return found


def plan_pr_problems(paths, plans, views, gated):
    """計画の PR として AI がマージしてよいか（agent-authority.md「自律マージの条件」7）。満たさない条件の一覧。空なら計画の PR。
    gated は結び付く重要・厳格の ExecPlan（1本以上）。全部が満たすこと。了承が本物か、了承の後に中身が変わっていないかは独立レビューが見る"""
    problems = []
    others = sorted({p for p in paths if p not in plans and not p.startswith(PLAN_DOCS)})
    if others:
        problems.append("ExecPlan と %s の外を変えている（%s）" % (PLAN_DOCS, "、".join(others)))
    touched = plans & set(paths)
    gone = sorted(p for p in touched | set(gated) if views[p][1] is None)
    if gone:
        problems.append("head に無い ExecPlan がある（%s）" % "、".join(gone))
    # head の了承と、main で別に変わった中身が、マージで誰も了承していない1つに混ざらないように
    bases = git("merge-base", "--all", COMPARE_REF, HEAD).split()
    moved = sorted(p for p in touched if any(file_at(b, p, binary=True) != file_at(COMPARE_REF, p, binary=True) for b in bases))
    if moved:
        problems.append("ExecPlan が分岐の後に %s でも変わっている（%s）" % (COMPARE_NAME, "、".join(moved)))
    for plan in gated:
        base, head = views[plan]
        if head is None:
            continue   # 上で挙げた
        if "unreadable" in (base, head):
            problems.append("%s を読めない" % plan)
            continue
        if head["status"] != "todo" or not APPROVED_DATE.match(head["approved"] or ""):
            problems.append("%s が head で着手前の了承済みではない（%s・%s）" % (plan, head["status"], head["approved"]))
        # ブランチ名だけで結び付く ExecPlan。main で了承し直されると head と Approved が違って見えるが、この PR が書いた了承ではない
        if plan not in touched:
            problems.append("%s の了承がこの PR で新しく書かれていない（この PR は ExecPlan を変えていない）" % plan)
            continue
        if base is None:
            continue   # この PR で足した ExecPlan。了承もこの PR で書かれている
        if base["status"] != "todo":
            problems.append("%s が %s で着手前ではない（%s）" % (plan, COMPARE_NAME, base["status"]))
        if base["strength"] != head["strength"]:
            problems.append("%s の強度を変えている（%s → %s）" % (plan, base["strength"], head["strength"]))
        if base["approved"] == head["approved"]:
            problems.append("%s の了承がこの PR で新しく書かれていない（Approved が %s と同じ）" % (plan, COMPARE_NAME))
    return problems


def check_human_needed():
    # reasons は人の指示が要る理由。eased は、PoC の自走の間だけ人の指示を待たない理由（終われば reasons と同じ）
    reasons, eased = [], []
    poc = file_at(COMPARE_REF, POC_FILE) is not None
    files = paged_list("repos/%s/pulls/%s/files?per_page=100" % (REPO, NUMBER), "変更ファイル")
    if len(files) >= FILES_LIMIT:
        raise Stop("変更ファイルが %d 件以上あり全件を確かめられない" % FILES_LIMIT)
    if PR.get("changedFiles") != len(files):
        raise Stop("変更ファイルの数が合わない（PR は %s 件、取得は %d 件）" % (PR.get("changedFiles"), len(files)))
    paths = []
    for f in files:
        for key in ("filename", "previous_filename"):
            if f.get(key):
                paths.append(f[key])
    guarded = sorted({p for p in paths if protected(p)})
    kept = [p for p in guarded if not protected(p, POC_OPEN_PATHS)]
    opened = [p for p in guarded if p not in kept]
    if kept:
        reasons.append("守りのパスを変える（%s）" % "、".join(kept))
    if opened:
        eased.append("守りのパスを変える（%s）" % "、".join(opened))

    fetch_head()
    plans = {p for p in paths if PLAN_FILE.match(p)}
    branch = PLAN_BRANCH.match(PR["headRefName"])
    if branch:
        prefix = ".agents/plans/plan-%s-" % branch.group(1)
        for rev in (COMPARE_REF, HEAD):
            listing = git("ls-tree", "-r", "--name-only", rev, "--", ".agents/plans")
            plans |= {p for p in listing.splitlines() if p.startswith(prefix) and p.endswith(".md")}
    views = {p: (plan_view(COMPARE_REF, p), plan_view(HEAD, p)) for p in sorted(plans)}
    unreadable = [p for p, pair in views.items() if "unreadable" in pair]
    if unreadable:
        reasons.append("plans.py で読めない ExecPlan に結び付く（lint の問題があるか、強度が無い: %s）" % "、".join(unreadable))
    strengths = {p: {v["strength"] for v in pair if isinstance(v, dict)} for p, pair in views.items()}
    strict = sorted(p for p in plans if "厳格" in strengths[p])
    gated = sorted(p for p in plans if strengths[p] & {"重要", "厳格"})
    # 着手前（head が todo）か、head から消えた重要・厳格の ExecPlan は、計画の PR の条件だけで決める（条件 7 の前半へ回さない）。
    # 計画の PR と言い切れるときに外すのは「厳格・重要に結び付く」理由だけ。守りのパス・読めない ExecPlan・強度の変更・合格コメントの強度は外さない
    pending = [p for p in gated if views[p][1] is None or (isinstance(views[p][1], dict) and views[p][1]["status"] == "todo")]
    problems = plan_pr_problems(paths, plans, views, gated) if pending else []
    plan_pr = bool(pending) and not problems
    if problems:
        eased.append("計画の PR の条件を満たさない（%s）" % "／".join(problems))
    if strict and not plan_pr:
        eased.append("レビュー強度が厳格の ExecPlan に結び付く（%s）" % "、".join(strict))
    important = sorted(p for p in plans if "重要" in strengths[p] and p not in strict and p not in unreadable)
    # 強度を変える PR は、変更前と変更後のどちらかが重要なら人がマージする（agent-authority.md「人が決めること」1。厳格は上で止まる）
    changed = sorted(p for p in important if all(isinstance(v, dict) for v in views[p])
                     and views[p][0]["strength"] != views[p][1]["strength"])
    if changed:
        eased.append("ExecPlan のレビュー強度を変えている（%s）" % "、".join(changed))
    for plan in (p for p in important if p not in pending):
        eased.extend(check_important(plan, views[plan][0], paths, plans))
    if poc:
        reasons.extend(poc_plan_problems(pending, [p for p in gated if p not in pending], views, paths, plans))
    # PoC の自走が終わった後に、AI の了承だけで進めさせない（人が了承し直す）
    by_ai = sorted(p for p in gated if any(isinstance(v, dict) and (v["approved"] or "").endswith(" " + POC_APPROVER)
                                           for v in (views[p][1:] if plan_pr else views[p])))   # 計画の PR は、人が了承し直した head を見る
    if by_ai:
        eased.append("AI が PoC の自走で了承した ExecPlan に結び付く（%s）" % "、".join(by_ai))

    # 合格が無いときは独立レビューの欠けとして表示済み。強度は合格コメントからだけ読む。
    # 重要の ExecPlan の PR は、独立レビューも 重要 と判定したときだけ AI がマージする（範囲から出ていれば厳格と書く）。
    # 計画の PR も同じ（了承の記録を確かめられなければ厳格と書く）。厳格の ExecPlan の計画の PR でも 重要 だけを通す。
    # 重要と判定した PR は、人が了承した重要の ExecPlan に結び付くか計画の PR のときだけ（ExecPlan の無い重要の PR は人がマージする）
    strength = STRENGTH["value"]
    if STRENGTH["passed"] and strength is None:
        reasons.append("合格コメントに「強度:」の行が無い")
    elif STRENGTH["passed"] and strength not in ("標準", "重要", "厳格"):   # 条件 6。PoC の自走でも外さない
        reasons.append("合格コメントの強度が %s（標準・重要・厳格のどれでもない）" % (strength or "空"))
    elif STRENGTH["passed"] and plan_pr and strength != "重要":
        eased.append("計画の PR なのに、合格コメントの強度が %s" % strength)
    elif STRENGTH["passed"] and important and strength != "重要":
        eased.append("重要の ExecPlan に結び付くのに、合格コメントの強度が %s" % strength)
    elif STRENGTH["passed"] and strength == "重要" and not important and not plan_pr:
        eased.append("合格コメントの強度が 重要 で、人が了承した重要の ExecPlan に結び付かない")
    elif STRENGTH["passed"] and strength == "厳格":
        eased.append("合格コメントの強度が %s" % strength)

    if poc and eased:
        notes.append("PoC の自走（%s）: 人の指示を待たない理由（%s）" % (POC_FILE, "／".join(eased)))
    elif not poc:
        reasons += eased
    if not reasons:
        return
    if human:
        notes.append("人の指示が要る PR（%s）。--human-instructed で進む" % "／".join(reasons))
    else:
        wait_for("人の指示が要る PR: %s（メンテナの指示があれば --human-instructed）" % "／".join(reasons))


# --- ラベル ----------------------------------------------------------------------

def check_label():
    rc, _, _ = run(gh_cmd("api", "repos/%s/labels/%s" % (REPO, MERGED_LABEL)))
    if rc != 0:
        missing.append("ラベル: リポジトリに %s ラベルが無い（作るのはメンテナ。マージの後に付けられないので止める）"
                       % MERGED_LABEL)


# --- 結果 ------------------------------------------------------------------------

# agent-authority.md「自律マージの条件」の順。1 は 6 の合格コメントの「強度:」を使うので 6 の後に見る。
# 再レビューの依頼は、ほかの条件をすべて見た後に決める
for label, func in (
    ("PR の形", check_shape),
    ("チェック", check_checks),
    ("自動レビュー", check_auto_reviews),
    ("スレッド", check_threads),
    ("独立レビュー", check_independent_review),
    ("人の指示が要る PR の判定", check_human_needed),
    ("ラベル", check_label),
    ("再レビューの依頼", request_review),
):
    attempt(label, func)

# 合否判定（マージ要求の直前）で独立レビューの判定コメントを取得し直す。ほかの確認のあいだに
# 同じ head へ不合格が付いたら止める（前に読んだ合格を使わない）
if not missing:
    before = dict(STRENGTH)
    STRENGTH.update(passed=False, value=None)
    attempt("独立レビュー（マージ直前の取得し直し）", check_independent_review)
    if not missing and STRENGTH != before:
        missing.append("独立レビュー（マージ直前の取得し直し）: 判定が確認中に変わった（再実行する）")

for note in notes:
    print("注: " + note)
if missing:
    print("マージしない。欠けた条件:")
    for item in missing:
        print("- " + item)
    sys.exit(1)

rc, out, err = run(gh_cmd("pr", "merge", NUMBER, "--merge", "--match-head-commit", HEAD, "-R", repo_arg()))
if rc != 0:
    print("マージに失敗した（%s）" % (err or out.strip()))
    sys.exit(1)
print("マージした: #%s（head %s）" % (NUMBER, HEAD))
rc, out, err = run(gh_cmd("pr", "edit", NUMBER, "--add-label", MERGED_LABEL, "-R", repo_arg()))
if rc != 0:
    print("マージしたが %s ラベルを付けられなかった。手で付ける: gh pr edit %s --add-label %s -R %s（%s）"
          % (MERGED_LABEL, NUMBER, MERGED_LABEL, repo_arg(), err or out.strip()))
    sys.exit(3)
print("%s ラベルを付けた" % MERGED_LABEL)
PY

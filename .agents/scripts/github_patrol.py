#!/usr/bin/env python3
"""GitHub の巡回（ExecPlan 012）。open な PR の、対応を待つ項目を集める。

  python3 .agents/scripts/github_patrol.py collect [--json] [--all]

GitHub と git から事実を読み、状態と許される操作は github_patrol_rules.py に決めさせる。ここでは決めない。
読み取りが1つでも失敗したら、一覧を出さずに終了コード 1 で終わる（「項目が無い」と取り違えないため）。
標準ライブラリと、認証済みの gh だけを使う。collect は GitHub に何も書かない。

チェックと自動レビューの読み方は scripts/merge-pr.sh と同じ定義を使う。一覧は --show-config から取り、
取れない判定は、同じ応答を両方に渡すテスト（tests/test_github_patrol.py）で一致を確かめる。
"""

from __future__ import annotations

import argparse
import datetime
import json
import re
import subprocess
import sys
from dataclasses import dataclass, field
from pathlib import Path
from urllib.parse import quote, unquote

import github_patrol_rules as rules
import plans

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / ".claude/hooks"))
import worktree_usage  # noqa: E402

GH_HOSTNAME = "github.com"
TIMEOUT_SECONDS = 120
EXCERPT_CHARS = 4000

# 巡回が push した head へ、Codex の再レビューを依頼するか（ExecPlan 012「人が決めること」1 の A）
REQUEST_CODEX_REVIEW = True
REQUESTED = "requested"  # 依頼の印の結果

# merge-pr.sh の同じ名前の定数と同じ値（--show-config に出ないもの）
REVIEW_WAIT = datetime.timedelta(minutes=30)
UNPERFORMED = ("NEUTRAL", "SKIPPED")
CHECKS_LIMIT = 100
CODEX_STATE = re.compile(r"<!--\s*codex-review-state:v1\s*(\{.*?\})\s*-->", re.DOTALL)

AI_TEXT = re.compile(r"（AI〔[^〕\n]*〕が作成した")
MARK_START = re.compile(r"<!--\s*github-patrol\b")
MARK = re.compile(r"<!-- github-patrol key=(\S+) outcome=(\S+) -->")
PATROL_ITEM = re.compile(r"^Patrol-Item: (\S+)$", re.MULTILINE)


class ReadError(Exception):
    """事実を読めなかった。"""


# --- 外部コマンド ---------------------------------------------------------------


def run(cmd: list[str]) -> tuple[int, str, str]:
    try:
        proc = subprocess.run(cmd, cwd=ROOT, capture_output=True, timeout=TIMEOUT_SECONDS)
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise ReadError(f"{cmd[0]} を実行できない: {exc}") from exc
    return proc.returncode, proc.stdout.decode("utf-8", "replace"), proc.stderr.decode("utf-8", "replace").strip()


def output(cmd: list[str]) -> str:
    code, out, err = run(cmd)
    if code != 0:
        raise ReadError(f"{' '.join(cmd[:6])} が失敗した: {err or out.strip()}")
    return out


def git(*args: str) -> str:
    return output(["git", *args])


def gh_api(*args: str) -> list[str]:
    return ["gh", "api", "--hostname", GH_HOSTNAME, *args]


def json_values(text: str) -> list:
    """JSON の値を並べて返す（gh api --paginate は、ページごとの値を続けて出す）。"""
    decoder, values, rest = json.JSONDecoder(), [], text.strip()
    while rest:
        value, end = decoder.raw_decode(rest)
        values.append(value)
        rest = rest[end:].lstrip()
    if not values:
        raise ReadError("応答が空")
    return values


def rest_list(endpoint: str) -> list[dict]:
    pages = json_values(output(gh_api("--paginate", endpoint)))
    if not all(isinstance(page, list) for page in pages):
        raise ReadError(f"{endpoint} の応答が配列ではない")
    return [item for page in pages for item in page]


def graphql(query: str, **fields: str | int) -> dict:
    args = [arg for key, value in fields.items() for arg in ("-F" if isinstance(value, int) else "-f", f"{key}={value}")]
    data = json_values(output(gh_api("graphql", "-f", f"query={query}", *args)))[0]
    if data.get("errors") or not data.get("data"):
        raise ReadError("GraphQL がエラーを返した")
    return data["data"]


def next_cursor(page_info: dict, current: str | None) -> str | None:
    """次のページのカーソル。最後のページなら None。続きがあるのに進めなければ失敗。"""
    if not page_info["hasNextPage"]:
        return None
    cursor = page_info["endCursor"]
    if not cursor or cursor == current:
        raise ReadError("ページの続きを読めない")
    return cursor


# --- 印とキー --------------------------------------------------------------------


def make_key(kind: str, *values: str | int) -> str:
    # `-` も符号化する（キーを HTML コメントの中に書くので、`--` を作らない）
    return ":".join([kind, *(quote(str(value), safe="").replace("-", "%2D") for value in values)])


def read_mark(body: str) -> tuple[str, str] | None:
    """本文の印の (キー, 結果)。書き手の権限と AI の印は、呼ぶ側が role で確かめる。"""
    lines = plans.split_lines(body.rstrip())
    in_code, _ = plans.code_block_lines(lines)
    plain = [line for line, code in zip(lines, in_code) if not code and not re.match(r" {0,3}>| {4}|\t", line)]
    match = None if in_code[-1] else MARK.fullmatch(lines[-1])
    if not match or sum(len(MARK_START.findall(line)) for line in plain) != 1:
        return None
    return match.group(1), match.group(2)


# --- リポジトリ --------------------------------------------------------------------


@dataclass
class Repo:
    """リポジトリと、merge-pr.sh の一覧。権限の問い合わせは、1回の実行の中で使い回す。"""

    name: str
    checks: list[str]
    reviewers: dict[str, str]  # 自動レビューの名前 → REST のログイン
    review_checks: dict[str, str]  # 自動レビューのチェック名 → 付けるアプリ
    permissions: dict[str, str | None] = field(default_factory=dict)

    def permission(self, login: str) -> str | None:
        if login not in self.permissions:
            code, out, err = run(gh_api(f"repos/{self.name}/collaborators/{quote(login, safe='')}/permission"))
            if code != 0 and "(HTTP 404)" in err:
                self.permissions[login] = None  # 存在しない名前
            elif code != 0:
                raise ReadError(f"{login} の権限を読めない: {err}")
            else:
                value = json_values(out)[0]["permission"]
                if value not in ("admin", "write", "read", "none"):
                    raise ReadError(f"{login} の権限の値が想定外: {value!r}")
                self.permissions[login] = value
        return self.permissions[login]

    def role(self, actor: dict | None, body: str = "") -> str:
        """書き手か、閉じた人の分類。actor は GraphQL の author・resolvedBy と、REST の user。"""
        actor = actor or {}
        typename, login = actor.get("__typename") or actor.get("type"), actor.get("login")
        is_user = typename == "User" and login and not login.endswith("[bot]")
        return rules.role(typename=typename, login=login, permission=self.permission(login) if is_user else None,
                          ai_text=bool(AI_TEXT.match(body)))


def load_repo() -> Repo:
    rows = [line.split("\t") for line in output(["bash", str(ROOT / "scripts/merge-pr.sh"), "--show-config"]).splitlines()]
    repo = Repo(name=plans.origin_repo(ROOT),
                checks=[row[1] for row in rows if row[0] == "check"],
                reviewers={row[1]: row[2] for row in rows if row[0] == "reviewer"},
                review_checks={row[1]: row[2] for row in rows if row[0] == "review-check"})
    if not repo.checks or "Codex" not in repo.reviewers:
        raise ReadError("merge-pr.sh --show-config に、期待するチェックか Codex が無い")
    return repo


# --- PR -----------------------------------------------------------------------------


@dataclass
class PullRequest:
    number: int
    info: dict  # gh pr view の応答
    report_only: list[str]  # 報告だけにする理由。無ければ空
    commits: list[list[str]]  # base..head のコミットごとの Patrol-Item のキー（新しい順）
    marks: set[tuple[str, str]]  # PR の会話の印
    comments: list[dict]  # PR の会話（REST）

    @property
    def head(self) -> str:
        return self.info["headRefOid"]

    @property
    def fixes(self) -> int:
        return sum(1 for keys in self.commits if keys)

    @property
    def gate(self) -> str:
        return rules.pr_gate(report_only=bool(self.report_only), fixes=self.fixes)


def load_pr(repo: Repo, number: int) -> PullRequest | None:
    """PR の事実。もう open でなければ None。"""
    fields = "state,isDraft,isCrossRepository,mergeable,headRefName,headRefOid,baseRefName,statusCheckRollup"
    info = json_values(output(["gh", "pr", "view", str(number), "-R", f"{GH_HOSTNAME}/{repo.name}", "--json", fields]))[0]
    if info["state"] != "OPEN":
        return None
    if info["isCrossRepository"] is not False:
        report_only, commits = ["fork の PR"], []
    else:
        base = f"refs/remotes/origin/{info['baseRefName']}"
        git("fetch", "--quiet", "--no-write-fetch-head", "origin",
            f"+refs/heads/{info['baseRefName']}:{base}", f"refs/heads/{info['headRefName']}")
        log = git("log", "-z", "--format=%B", f"{base}..{info['headRefOid']}")
        commits = [PATROL_ITEM.findall(message) for message in log.split("\0")[:-1]]
        reasons = [plan_in_progress(info["headRefName"], info["headRefOid"]), worktree_in_use(info["headRefName"])]
        report_only = [reason for reason in reasons if reason]
    comments = rest_list(f"repos/{repo.name}/issues/{number}/comments?per_page=100")
    marks = {mark for c in comments if (mark := read_mark(c["body"] or "")) and repo.role(c["user"], c["body"]) == rules.AI}
    return PullRequest(number, info, report_only, commits, marks, comments)


def plan_in_progress(branch: str, head: str) -> str | None:
    """作業中の ExecPlan のブランチなら、その理由。ExecPlan を1つに決められないときも作業中とみなす。"""
    match = plans.IN_FLIGHT_BRANCH_RE.match(branch)
    if not match:
        return None
    paths = [path for path in git("ls-tree", "-r", "--name-only", head, "--", plans.PLANS_DIR).splitlines()
             if path.startswith(f"{plans.PLANS_DIR}/plan-{match.group(1)}-")]
    if len(paths) != 1:
        return f"ブランチの ExecPlan が head に {len(paths)} 件ある"
    status = plans.parse_plan(paths[0], git("show", f"{head}:{paths[0]}")).header.get("Status")
    return None if status == "done" else f"ExecPlan が done ではない（{status}）"


def worktree_in_use(branch: str) -> str | None:
    """ブランチのワークツリーを別のセッションが使っていれば、その理由。判定できないときも使っているとみなす。"""
    roots, current = {}, ""
    for line in git("worktree", "list", "--porcelain").splitlines():
        name, _, value = line.partition(" ")
        if name == "worktree":
            current = value
            roots[current] = None
        elif name == "branch":
            roots[current] = value
    linked = worktree_usage.linked_worktrees(str(ROOT))
    if linked is None:
        return "ワークツリーの一覧を読めない"
    try:
        procroot = worktree_usage.proc_root()
        table = worktree_usage.process_table(procroot)
        own, _ = worktree_usage.own_processes(procroot, table)
    except worktree_usage.Undecidable as exc:
        return f"ワークツリーの使用中を判定できない: {exc}"
    for root, ref in roots.items():
        if ref == f"refs/heads/{branch}":
            nested = [other for other in roots if other.startswith(root + "/")]
            users = worktree_usage.worktree_users(root, dict(linked).get(root), procroot, table, own, nested)
            if users:
                return f"別のセッションがワークツリーを使っている（{users[0]}）"
    return None


# --- レビュースレッド ------------------------------------------------------------------

COMMENTS_FIELDS = """
  pageInfo { hasNextPage endCursor }
  nodes { id url state body author { __typename login } }
"""

THREADS_QUERY = """
query($owner: String!, $name: String!, $number: Int!, $cursor: String) {
  repository(owner: $owner, name: $name) {
    pullRequest(number: $number) {
      reviewThreads(first: 50, after: $cursor) {
        pageInfo { hasNextPage endCursor }
        nodes { id isResolved path line resolvedBy { __typename login } comments(first: 50) { %s } }
      }
    }
  }
}
""" % COMMENTS_FIELDS

THREAD_COMMENTS_QUERY = """
query($thread: ID!, $cursor: String!) {
  node(id: $thread) { ... on PullRequestReviewThread { comments(first: 100, after: $cursor) { %s } } }
}
""" % COMMENTS_FIELDS


def load_threads(repo: Repo, number: int) -> list[tuple[dict, list[dict]]]:
    """スレッドと、そのコメントの全件。"""
    owner, name = repo.name.split("/")
    threads, cursor = [], None
    while True:
        fields = {"cursor": cursor} if cursor else {}
        page = graphql(THREADS_QUERY, owner=owner, name=name, number=number, **fields)
        page = page["repository"]["pullRequest"]["reviewThreads"]
        for node in page["nodes"]:
            threads.append((node, all_comments(node)))
        cursor = next_cursor(page["pageInfo"], cursor)
        if cursor is None:
            return threads


def all_comments(thread: dict) -> list[dict]:
    page, cursor = thread["comments"], None
    comments = list(page["nodes"])
    while cursor := next_cursor(page["pageInfo"], cursor):
        page = graphql(THREAD_COMMENTS_QUERY, thread=thread["id"], cursor=cursor)["node"]["comments"]
        comments += page["nodes"]
    # 未送信のレビューの下書きは、書いた本人（メンテナと同じアカウントの巡回）にだけ見える。まだ指示ではない
    return [c for c in comments if c["state"] != "PENDING"]


def thread_items(repo: Repo, pr: PullRequest) -> list[dict]:
    items = []
    for node, comments in load_threads(repo, pr.number):
        if not comments:
            continue
        prefix = make_key("thread", node["id"]) + ":"
        facts = []
        for c in comments:
            role, mark = repo.role(c["author"], c["body"]), None
            if role == rules.AI and (found := read_mark(c["body"])):
                key, result = found
                if key.startswith(prefix) and result in rules.END | {rules.HOLD}:
                    mark = (unquote(key.removeprefix(prefix)), result)
            facts.append(rules.Comment(c["id"], role, mark))
        thread = rules.Thread(
            comments=tuple(facts),
            closed_by=repo.role(node["resolvedBy"]) if node["isResolved"] else None,
            fixed_origins=frozenset(unquote(key.removeprefix(prefix)) for keys in pr.commits for key in keys
                                    if key.startswith(prefix)))
        start = rules.origin(thread)
        items.append(make_item(
            pr, "review-thread", make_key("thread", node["id"], start.id),
            url=next(c["url"] for c in comments if c["id"] == start.id),
            state=rules.thread_state(thread), ops=rules.thread_ops(thread, pr.gate),
            evidence={"path": node["path"], "line": node["line"], "origin": start.id, "closed_by": thread.closed_by},
            excerpt=[{"untrusted": True, "id": c["id"], "author": (c["author"] or {}).get("login"), "role": fact.role,
                      "url": c["url"], "text": c["body"][:EXCERPT_CHARS], "truncated": len(c["body"]) > EXCERPT_CHARS}
                     for c, fact in zip(comments, facts)]))
    return items


# --- チェック（merge-pr.sh の check_checks・check_run_apps・review_base_time と同じ読み方） --------------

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


def query_head(repo: Repo, pr: PullRequest, query: str) -> tuple[dict, dict]:
    """PR と、その head のコミット。"""
    owner, name = repo.name.split("/")
    data = graphql(query, owner=owner, name=name, number=pr.number)["repository"]["pullRequest"]
    commit = data["commits"]["nodes"][0]["commit"]
    if commit["oid"] != pr.head:
        raise ReadError(f"#{pr.number} の head が確認中に変わった")
    return data, commit


def check_apps(repo: Repo, pr: PullRequest) -> dict[str, set[str | None]]:
    """head のチェックの名前 → 付けたアプリ。"""
    suites = query_head(repo, pr, CHECK_APPS_QUERY)[1]["checkSuites"]
    if any(page["pageInfo"]["hasNextPage"] for page in [suites, *(suite["checkRuns"] for suite in suites["nodes"])]):
        raise ReadError(f"#{pr.number} のチェックが多すぎて、全件を確かめられない")
    apps: dict[str, set[str | None]] = {}
    for suite in suites["nodes"]:
        for check in suite["checkRuns"]["nodes"]:
            apps.setdefault(check["name"], set()).add((suite["app"] or {}).get("slug"))
    return apps


def parse_time(text: str) -> datetime.datetime:
    return datetime.datetime.strptime(text, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=datetime.timezone.utc)


def waited(repo: Repo, pr: PullRequest) -> bool:
    """Ready 化と最後の push の遅い方から、待ち時間が過ぎたか。"""
    data, commit = query_head(repo, pr, TIMES_QUERY)
    events = {"ReadyForReviewEvent": [], "HeadRefForcePushedEvent": []}
    for node in data["timelineItems"]["nodes"]:
        events[node["__typename"]].append(node["createdAt"])
    times = [*(events["ReadyForReviewEvent"] or [data["createdAt"]]), *events["HeadRefForcePushedEvent"],
             commit["committedDate"], *(suite["createdAt"] for suite in commit["checkSuites"]["nodes"])]
    return datetime.datetime.now(datetime.timezone.utc) - max(map(parse_time, times)) >= REVIEW_WAIT


def failing_checks(repo: Repo, pr: PullRequest) -> dict[str, list[dict]]:
    """head で成功していないチェックの名前 → 結論と URL。実行中のものは含めない。"""
    rollup = pr.info["statusCheckRollup"] or []
    if len(rollup) >= CHECKS_LIMIT:
        raise ReadError(f"#{pr.number} のチェックが多すぎて、全件を確かめられない")
    present, failed, unperformed = set(), {}, {}
    for item in rollup:
        if item.get("__typename") == "StatusContext":
            name, result, url = item["context"], item["state"], item.get("targetUrl")
            ignored = result in ("SUCCESS", "PENDING", "EXPECTED")
        else:
            name, result, url = item["name"], item.get("conclusion"), item.get("detailsUrl")
            ignored = item.get("status") != "COMPLETED" or result == "SUCCESS"
        present.add(name)
        if ignored:
            continue
        is_review = item.get("__typename") == "CheckRun" and name in repo.review_checks and result in UNPERFORMED
        (unperformed if is_review else failed).setdefault(name, []).append({"result": result, "url": url})
    if unperformed:
        # 自動レビューの未実施は失敗に数えない。名前だけを真似たチェックは数える
        apps = check_apps(repo, pr)
        for name, results in unperformed.items():
            if apps.get(name) != {repo.review_checks[name]}:
                failed.setdefault(name, []).extend(results)
    absent = [name for name in repo.checks if name not in present]
    if absent and waited(repo, pr):
        failed.update({name: [{"result": "未実行", "url": None}] for name in absent})
    return failed


def check_items(repo: Repo, pr: PullRequest) -> list[dict]:
    items = []
    for name, results in sorted(failing_checks(repo, pr).items()):
        key = make_key("pr-check", pr.number, name, pr.head)
        prefix = make_key("pr-check", pr.number, name) + ":"
        fixes = sum(1 for keys in pr.commits if any(k.startswith(prefix) for k in keys))
        # 衝突の有無がまだ分からないとき（UNKNOWN）も、直しに入らない
        state = rules.check_state(held=(key, rules.HOLD) in pr.marks, fixes=fixes,
                                  conflicting=pr.info["mergeable"] != "MERGEABLE")
        items.append(make_item(pr, "pr-check-failure", key, url=results[0]["url"], state=state,
                               ops=rules.check_ops(state, pr.gate),
                               evidence={"check": name, "results": results, "check_fixes": fixes,
                                         "mergeable": pr.info["mergeable"]}))
    return items


# --- 自動レビュー（merge-pr.sh の check_auto_reviews と同じ読み方） --------------------------------


def codex_caught_up(repo: Repo, pr: PullRequest) -> bool:
    """Codex のレビューが head に追い付いているか。"""
    login = repo.reviewers["Codex"]
    reviews = rest_list(f"repos/{repo.name}/pulls/{pr.number}/reviews?per_page=100")
    reviewed = {r["commit_id"] for r in reviews if (r["user"] or {}).get("login") == login}
    # 指摘が無いとレビューを付けず、要約コメントにレビューしたコミットを書く
    for c in pr.comments:
        match = CODEX_STATE.search(c["body"] or "") if (c["user"] or {}).get("login") == login else None
        if not match:
            continue
        try:
            review = json.loads(match.group(1)).get("code_review") or {}
        except ValueError:
            continue
        if review.get("status") == "completed":
            reviewed.add(review.get("commit_sha"))
    return pr.head in reviewed


def stale_review_items(repo: Repo, pr: PullRequest) -> list[dict]:
    if pr.info["isDraft"] or codex_caught_up(repo, pr):
        return []
    key = make_key("review-stale", pr.number, pr.head)
    head_is_patrol = bool(pr.commits and pr.commits[0])
    state = rules.stale_review_state(requested=(key, REQUESTED) in pr.marks)
    ops = rules.stale_review_ops(state, head_is_patrol=head_is_patrol, request_enabled=REQUEST_CODEX_REVIEW, gate=pr.gate)
    return [make_item(pr, "auto-review-stale", key, state=state, ops=ops, evidence={"head_is_patrol": head_is_patrol})]


# --- 項目 -----------------------------------------------------------------------------


def make_item(pr: PullRequest, kind: str, key: str, *, state: str, ops: set[str], evidence: dict,
              url: str | None = None, excerpt: list[dict] | None = None) -> dict:
    return {"kind": kind, "key": key, "url": url, "pr": pr.number, "state": state, "ops": sorted(ops),
            "evidence": {"branch": pr.info["headRefName"], "base": pr.info["baseRefName"], "head": pr.head,
                         "gate": pr.gate, "report_only": pr.report_only, "pr_fixes": pr.fixes, **evidence},
            "excerpt": excerpt or []}


def pr_items(repo: Repo, number: int) -> list[dict]:
    """PR 1つの項目を、GitHub を読み直して作る。"""
    pr = load_pr(repo, number)
    if pr is None:
        return []
    items = thread_items(repo, pr) + check_items(repo, pr) + stale_review_items(repo, pr)
    for item in items:
        item["url"] = item["url"] or f"https://{GH_HOSTNAME}/{repo.name}/pull/{number}"
    return items


def collect(repo: Repo) -> list[dict]:
    numbers = {pr["number"] for pr in rest_list(f"repos/{repo.name}/pulls?state=open&per_page=100")}
    return [item for number in sorted(numbers) for item in pr_items(repo, number)]


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="GitHub の巡回")
    commands = parser.add_subparsers(dest="command", required=True)
    command = commands.add_parser("collect", help="対応を待つ項目を集める（何も書かない）")
    command.add_argument("--json", action="store_true", help="JSON の配列で出す（既定は、状態とキーの一覧）")
    command.add_argument("--all", action="store_true", help="done の項目も出す")
    args = parser.parse_args(argv)
    try:
        items = [item for item in collect(load_repo()) if args.all or item["state"] != "done"]
    except Exception as exc:  # 想定外の形の応答も、読み取りの失敗として扱う
        print(f"github_patrol.py: 読み取りに失敗した（{type(exc).__name__}: {exc}）", file=sys.stderr)
        return 1
    if args.json:
        print(json.dumps(items, ensure_ascii=False, indent=2))
    else:
        for item in items:
            print(item["state"], ",".join(item["ops"]) or "-", item["key"], item["url"], sep="\t")
    return 0


if __name__ == "__main__":
    sys.exit(main())

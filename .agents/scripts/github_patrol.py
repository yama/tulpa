#!/usr/bin/env python3
"""GitHub の巡回（ExecPlan 012）。open な PR の、対応を待つ項目を集め、対応を書く。

  python3 .agents/scripts/github_patrol.py collect [--json] [--all]
  python3 .agents/scripts/github_patrol.py apply --key <キー> --op <操作> [--body-file <本文>] [--worktree <パス>]

GitHub と git から事実を読み、状態と許される操作は github_patrol_rules.py に決めさせる。ここでは決めない。
標準ライブラリと、認証済みの gh だけを使う。

collect は何も書かない。読み取りが1つでも失敗したら、一覧を出さずに終了コード 1 で終わる
（「項目が無い」と取り違えないため）。

apply は、GitHub を読み直して項目を作り直し、その操作が今も許されるときだけ書き、書いた物があることを確かめる。
終了コード: 0 書いて確かめた / 1 失敗（書いた後のこともある。次の collect が今の状態を返す） /
            2 使い方の誤り / 3 今は許されない操作。2 と 3 では何も書いていない

どちらも、このスクリプトのワークツリーを別のセッションが使っていれば、何もせずに終わる
（collect は 1、apply は 3）。apply は、メインの作業ツリーからは動かない。

チェックと自動レビューの読み方は scripts/merge-pr.sh と同じ定義を使う。一覧は --show-config から取り、
取れない判定は、同じ応答を両方に渡すテスト（tests/test_github_patrol.py）で一致を確かめる。
"""

from __future__ import annotations

import argparse
import datetime
import json
import os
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

# git と gh の向き先を変える環境変数。merge-pr.sh と同じものを外す
REDIRECTS = ("GIT_DIR", "GIT_WORK_TREE", "GIT_INDEX_FILE", "GIT_OBJECT_DIRECTORY", "GIT_ALTERNATE_OBJECT_DIRECTORIES",
             "GIT_NAMESPACE", "GIT_COMMON_DIR", "GIT_CONFIG", "GIT_CONFIG_GLOBAL", "GIT_CONFIG_SYSTEM", "GIT_CONFIG_COUNT",
             "GIT_CONFIG_PARAMETERS", "GH_REPO", "GH_HOST")
GH_HOSTNAME = "github.com"
TIMEOUT_SECONDS = 120
EXCERPT_CHARS = 4000

# 巡回が push した head へ、Codex の再レビューを依頼するか（ExecPlan 012「人が決めること」1 の A）
REQUEST_CODEX_REVIEW = True
# 依頼の本文。merge-pr.sh も同じ本文で依頼し、どちらも全文の一致を「依頼済み」と読む（二重に依頼しないため）。
# %s は head の SHA
REVIEW_REQUEST = "（AI〔merge-pr.sh〕が作成したコメントです）\n\n%s の再レビューをお願いします。\n@codex review"

# merge-pr.sh の同じ名前の定数と同じ値（--show-config に出ないもの）
REVIEW_WAIT = datetime.timedelta(minutes=30)
UNPERFORMED = ("NEUTRAL", "SKIPPED")
CHECKS_LIMIT = 100
CODEX_STATE = re.compile(r"<!--\s*codex-review-state:v1\s*(\{.*?\})\s*-->", re.DOTALL)

AI_LINE = "（AI〔巡回〕が作成したコメントです）"
AI_TEXT = re.compile(r"（AI〔[^〕\n]*〕が作成した")
MARK_START = re.compile(r"<!--\s*github-patrol\b")
MARK = re.compile(r"<!-- github-patrol key=(\S+) outcome=(\S+) -->")
PATROL_ITEM = re.compile(r"^Patrol-Item: (\S+)$", re.MULTILINE)
KEY = re.compile(r"thread:\S+|(?:pr-check|review-stale):([1-9][0-9]*):\S+")
BOT_MENTION = re.compile(r"@(?:codex|chatgpt-codex|coderabbit)", re.IGNORECASE)

REPLY_OPS = rules.END | {rules.HOLD}  # 本文を書く操作
OPS = sorted(REPLY_OPS | {"fix", "reopen", "request-review"})
PROTECTED_BRANCHES = ("main", "master")


class ReadError(Exception):
    """外部コマンドが失敗したか、応答から確かめられなかった。"""


class Refused(Exception):
    """今は許されない操作。何も書いていない。"""


# --- 外部コマンド ---------------------------------------------------------------


def run(cmd: list[str]) -> tuple[int, str, str]:
    try:
        proc = subprocess.run(cmd, cwd=ROOT, stdin=subprocess.DEVNULL, capture_output=True, timeout=TIMEOUT_SECONDS)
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


def fetch(*branches: str) -> None:
    """ブランチを origin/<名前> へ取ってくる。"""
    git("fetch", "--quiet", "--no-write-fetch-head", "origin", *(f"+refs/heads/{b}:refs/remotes/origin/{b}" for b in branches))


def patrol_items(commits: str) -> list[list[str]]:
    """範囲のコミットごとの Patrol-Item のキー（新しい順）。"""
    return [PATROL_ITEM.findall(message) for message in git("log", "-z", "--format=%B", commits).split("\0")[:-1]]


def is_ancestor(old: str, new: str) -> bool:
    """new が old を含むか。手元に無いコミットは、含まないとみなす。"""
    return run(["git", "merge-base", "--is-ancestor", old, new])[0] == 0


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
    """本文の印の (キー, 結果)。書き手の権限と AI の印は Repo.mark が確かめる。"""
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

    def mark(self, actor: dict | None, body: str) -> tuple[str, str] | None:
        """巡回が書いた印の (キー, 結果)。"""
        mark = read_mark(body)
        return mark if mark and self.role(actor, body) == rules.AI else None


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
        fetch(info["baseRefName"], info["headRefName"])
        commits = patrol_items(f"{base}..{info['headRefOid']}")
        reasons = [plan_in_progress(info["headRefName"], info["headRefOid"]), worktree_in_use(info["headRefName"])]
        report_only = [reason for reason in reasons if reason]
    comments = rest_list(f"repos/{repo.name}/issues/{number}/comments?per_page=100")
    marks = {mark for c in comments if (mark := repo.mark(c["user"], c["body"] or ""))}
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


def worktrees() -> dict[str, str | None]:
    """このリポジトリのワークツリーのパス → ブランチの ref。"""
    roots, current = {}, ""
    for line in git("worktree", "list", "--porcelain").splitlines():
        name, _, value = line.partition(" ")
        if name == "worktree":
            current = value
            roots[current] = None
        elif name == "branch":
            roots[current] = value
    return roots


def worktree_in_use(branch: str) -> str | None:
    """ブランチのワークツリーを別のセッションが使っていれば、その理由。"""
    roots = worktrees()
    return others_using(roots, [root for root, ref in roots.items() if ref == f"refs/heads/{branch}"])


def others_using(roots: dict[str, str | None], targets: list[str]) -> str | None:
    """targets のワークツリーを別のセッションが使っていれば、その理由。判定できないときも使っているとみなす。"""
    linked = worktree_usage.linked_worktrees(str(ROOT))
    if linked is None:
        return "ワークツリーの一覧を読めない"
    try:
        procroot = worktree_usage.proc_root()
        table = worktree_usage.process_table(procroot)
        own, _ = worktree_usage.own_processes(procroot, table)
    except worktree_usage.Undecidable as exc:
        return f"ワークツリーの使用中を判定できない: {exc}"
    for root in targets:
        nested = [other for other in roots if other.startswith(root + "/")]
        users = worktree_usage.worktree_users(root, dict(linked).get(root), procroot, table, own, nested)
        if users:
            return f"別のセッションがワークツリーを使っている（{users[0]}）"
    return None


def check_own_worktree(*, writing: bool) -> None:
    """巡回を同時に2つ走らせない。メインの作業ツリーには人や別のセッションがいるのが普通で見分けられないので、読むだけにする。"""
    roots = worktrees()
    main, own = next(iter(roots)), [root for root in roots if Path(root).resolve() == ROOT]
    if own == [main]:
        if writing:
            raise Refused("メインの作業ツリーからは書かない。巡回専用のワークツリーで実行する")
    elif reason := others_using(roots, own) if own else f"{ROOT} がワークツリーの一覧に無い":
        raise Refused(f"巡回のワークツリーを使えない: {reason}")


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
            key, result = repo.mark(c["author"], c["body"]) or ("", "")
            mark = (unquote(key.removeprefix(prefix)), result) if key.startswith(prefix) and result in REPLY_OPS else None
            facts.append(rules.Comment(c["id"], repo.role(c["author"], c["body"]), mark))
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
        items.append(make_item(pr, "pr-check-failure", key, state=state,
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


def is_review_request(repo: Repo, comment: dict, head: str) -> bool:
    """head の再レビューの依頼か。"""
    body = (comment["body"] or "").replace("\r\n", "\n").strip()
    return body == REVIEW_REQUEST % head and repo.role(comment["user"], body) == rules.AI


def stale_review_items(repo: Repo, pr: PullRequest) -> list[dict]:
    if pr.info["isDraft"] or codex_caught_up(repo, pr):
        return []
    key = make_key("review-stale", pr.number, pr.head)
    head_is_patrol = bool(pr.commits and pr.commits[0])
    state = rules.stale_review_state(requested=any(is_review_request(repo, c, pr.head) for c in pr.comments))
    ops = rules.stale_review_ops(state, head_is_patrol=head_is_patrol, request_enabled=REQUEST_CODEX_REVIEW, gate=pr.gate)
    return [make_item(pr, "auto-review-stale", key, state=state, ops=ops, evidence={"head_is_patrol": head_is_patrol})]


# --- 項目 -----------------------------------------------------------------------------


def make_item(pr: PullRequest, kind: str, key: str, *, state: str, ops: set[str], evidence: dict,
              url: str | None = None, excerpt: list[dict] | None = None) -> dict:
    # ブランチ・ファイル・チェックの名前と URL も、外の人が決められる
    return {"kind": kind, "key": key, "url": url, "pr": pr.number, "state": state, "ops": sorted(ops),
            "evidence": {"untrusted": True, "branch": pr.info["headRefName"], "base": pr.info["baseRefName"], "head": pr.head,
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


# --- 書き込み ---------------------------------------------------------------------------

THREAD_PR_QUERY = "query($thread: ID!) { node(id: $thread) { ... on PullRequestReviewThread { pullRequest { number } } } }"

# 書きかけのレビューは、書いた本人にだけ見える。数えるのは自分のもの
DRAFTS_QUERY = """
query($owner: String!, $name: String!, $number: Int!) {
  repository(owner: $owner, name: $name) { pullRequest(number: $number) { reviews(states: PENDING) { totalCount } } }
}
"""

REPLY_MUTATION = """
mutation($thread: ID!, $body: String!) {
  addPullRequestReviewThreadReply(input: {pullRequestReviewThreadId: $thread, body: $body}) {
    comment { url state body author { __typename login } }
  }
}
"""

RESOLVE_MUTATION = "mutation($thread: ID!) { %s(input: {threadId: $thread}) { thread { isResolved } } }"


def compose(key: str, op: str, text: str) -> str:
    """AI の印と巡回の印を付けた本文。書けない本文なら ValueError。"""
    if not text.strip():
        raise ValueError("本文が空")
    if MARK_START.search(text):
        raise ValueError("本文に巡回の印がある（印は apply が付ける）")
    if BOT_MENTION.search(text):
        raise ValueError("本文にレビューボットへのメンションがある")
    body = f"{AI_LINE}\n\n{text.strip()}\n\n<!-- github-patrol key={key} outcome={op} -->"
    if read_mark(body) != (key, op):
        raise ValueError("本文の形のせいで、付けた印を読み戻せない（閉じていないコードブロックか、箇条書きの行で始まるコードブロック）")
    return body


def confirm(written: bool, what: str) -> None:
    if not written:
        raise ReadError(f"書いた後の確かめで、{what}")


def apply(repo: Repo, key: str, op: str, body: str | None, worktree: Path | None) -> str:
    """操作を1つ書いて確かめ、書いた物（URL かコミット）を返す。"""
    thread = unquote(key.split(":")[1]) if key.startswith("thread:") else None
    number = graphql(THREAD_PR_QUERY, thread=thread)["node"]["pullRequest"]["number"] if thread else int(KEY.fullmatch(key)[1])
    item = next((item for item in pr_items(repo, number) if item["key"] == key), None)
    if item is None:
        raise Refused("この項目はもう無い")
    if op not in item["ops"]:
        raise Refused(f"今の状態は {item['state']} で、できる操作は {item['ops']}")
    if op == "fix":
        return push_fix(repo, key, item["evidence"]["branch"], item["evidence"]["head"], worktree)
    if op == "reopen":
        set_resolved(thread, False)
        return item["url"]
    if op == "request-review":
        head = item["evidence"]["head"]
        comment = post_comment(repo, number, REVIEW_REQUEST % head)
        confirm(is_review_request(repo, comment, head), "依頼を読み戻せない")
        return comment["html_url"]
    if not thread:
        comment = post_comment(repo, number, body)
        confirm(repo.mark(comment["user"], comment["body"]) == (key, op), "印を読み戻せない")
        return comment["html_url"]
    # 書きかけのレビューがあると、返信はその下書き（PENDING）に入り、ほかの人にも次の collect にも見えない
    owner, name = repo.name.split("/")
    drafts = graphql(DRAFTS_QUERY, owner=owner, name=name, number=number)["repository"]["pullRequest"]["reviews"]["totalCount"]
    if type(drafts) is not int:
        raise ReadError(f"#{number} の書きかけのレビューの数を読めない: {drafts!r}")
    if drafts:
        raise Refused(f"#{number} に書きかけのレビューがある。送信するか破棄するまで返信できない")
    comment = graphql(REPLY_MUTATION, thread=thread, body=body)["addPullRequestReviewThreadReply"]["comment"]
    # 上の確かめの後に、レビューが書き始められることがある
    confirm(comment["state"] != "PENDING" and repo.mark(comment["author"], comment["body"]) == (key, op), "印を読み戻せない")
    if op in rules.END:
        set_resolved(thread, True)
    return comment["url"]


def post_comment(repo: Repo, number: int, body: str) -> dict:
    endpoint = f"repos/{repo.name}/issues/{number}/comments"
    return json_values(output(gh_api("--method", "POST", endpoint, "-f", f"body={body}")))[0]


def set_resolved(thread: str, resolved: bool) -> None:
    name = "resolveReviewThread" if resolved else "unresolveReviewThread"
    data = graphql(RESOLVE_MUTATION % name, thread=thread)
    confirm(data[name]["thread"]["isResolved"] is resolved, "スレッドの開閉が変わっていない")


def push_fix(repo: Repo, key: str, branch: str, head: str, worktree: Path) -> str:
    """ワークツリーの、このキーを直したコミットだけを、PR のブランチへ push する。"""
    if branch in PROTECTED_BRANCHES:
        raise Refused(f"{branch} へは push しない")
    if worktree not in [Path(root).resolve() for root in worktrees()]:
        raise Refused(f"このリポジトリのワークツリーではない: {worktree}")
    if git("-C", str(worktree), "status", "--porcelain", "--untracked-files=normal"):
        raise Refused("ワークツリーに未コミットの変更がある")
    commit = git("-C", str(worktree), "rev-parse", "HEAD").strip()
    if not is_ancestor(head, commit):
        raise Refused(f"ワークツリーのコミットが PR の head（{head}）の続きではない")
    # head より前は見ない（ほかの人のコミットがありうる）
    items = patrol_items(f"{head}..{commit}")
    if not items or any(set(keys) != {key} for keys in items):
        raise Refused(f"未 push のコミットが無いか、`Patrol-Item: {key}` だけを持たないコミットがある")
    # pushurl と insteadOf を当てた後の、実際の向き先
    targets = [plans.ORIGIN_URL_RE.fullmatch(url) for url in git("remote", "get-url", "--push", "--all", "origin").splitlines()]
    if not targets or any(not target or "/".join(target.groups()) != repo.name for target in targets):
        raise Refused(f"origin の push の向き先が {repo.name} ではない（git remote get-url --push --all origin で確かめる）")
    git("push", "--quiet", "--no-follow-tags", "origin", f"{commit}:refs/heads/{branch}")
    fetch(branch)
    confirm(is_ancestor(commit, f"refs/remotes/origin/{branch}"), f"{branch} にコミット {commit} が無い")
    return commit


# --- コマンド ----------------------------------------------------------------------------


def run_collect(args: argparse.Namespace) -> int:
    try:
        check_own_worktree(writing=False)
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


def run_apply(args: argparse.Namespace) -> int:
    body = None
    try:
        if not KEY.fullmatch(args.key):
            raise ValueError(f"キーの形ではない: {args.key}")
        if (args.op in REPLY_OPS) != (args.body_file is not None):
            raise ValueError(f"--body-file は {sorted(REPLY_OPS)} で必須で、ほかでは渡さない")
        if (args.op == "fix") != (args.worktree is not None):
            raise ValueError("--worktree は fix で必須で、ほかでは渡さない")
        if args.body_file:
            body = compose(args.key, args.op, args.body_file.read_text(encoding="utf-8"))
    except (ValueError, OSError) as exc:
        print(f"github_patrol.py: 使い方の誤り: {exc}", file=sys.stderr)
        return 2
    try:
        check_own_worktree(writing=True)
        print(apply(load_repo(), args.key, args.op, body, args.worktree and args.worktree.resolve()))
    except Refused as exc:
        print(f"github_patrol.py: 今は許されない操作（何も書いていない）: {exc}", file=sys.stderr)
        return 3
    except Exception as exc:
        print(f"github_patrol.py: 失敗した（書いた後のこともある。collect で確かめる）（{type(exc).__name__}: {exc}）", file=sys.stderr)
        return 1
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="GitHub の巡回")
    commands = parser.add_subparsers(required=True)
    command = commands.add_parser("collect", help="対応を待つ項目を集める（何も書かない）")
    command.set_defaults(run=run_collect)
    command.add_argument("--json", action="store_true", help="JSON の配列で出す（既定は、状態とキーの一覧）")
    command.add_argument("--all", action="store_true", help="done の項目も出す")
    command = commands.add_parser("apply", help="項目1つに、許される操作を1つ書く")
    command.set_defaults(run=run_apply)
    command.add_argument("--key", required=True, help="collect の key")
    command.add_argument("--op", required=True, choices=OPS, help="collect の ops の1つ")
    command.add_argument("--body-file", type=Path, help=f"返信の本文（{'・'.join(sorted(REPLY_OPS))} で必須。印は付けない）")
    command.add_argument("--worktree", type=Path, help="直したコミットのあるワークツリー（fix で必須）")
    args = parser.parse_args(argv)
    for name in REDIRECTS:
        os.environ.pop(name, None)
    return args.run(args)


if __name__ == "__main__":
    sys.exit(main())

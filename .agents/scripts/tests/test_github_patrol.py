"""github_patrol.py が GitHub と git から事実を正しく読み、許される操作だけを書くことを確かめる。

本物の gh は呼ばない。応答は respond() が作り、github_patrol.py には関数として、merge-pr.sh には
PATH の先頭に置いた偽の gh として、同じ応答を渡す。書き込みは github() が受けて、応答の中身を変える。
git は一時リポジトリで本物を使う。
"""

from __future__ import annotations

import concurrent.futures
import contextlib
import copy
import datetime
import functools
import inspect
import io
import json
import os
import re
import shutil
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
REPO_ROOT = Path(__file__).resolve().parents[3]

import github_patrol as patrol  # noqa: E402

CODEX, CODERABBIT = "chatgpt-codex-connector", "coderabbitai"
OLD = "0" * 40
ORIGIN = "git@github.com:o/r.git"
REQUEST = "（AI〔merge-pr.sh〕が作成したコメントです）\n\n%s の再レビューをお願いします。\n@codex review"


def respond(args, fx):
    """偽の gh。(終了コード, 標準出力, 標準エラー) を返す。読み取りの呼び出しだけを知っている。"""
    pr = fx["pr"]
    if args[:2] == ["pr", "view"]:
        assert args[3:5] == ["-R", "github.com/o/r"], args
        return 0, json.dumps(pr["view"]), ""
    assert args[:3] == ["api", "--hostname", "github.com"], args
    rest = args[3:]
    if rest[0] == "graphql":
        query = next(a for a in rest if a.startswith("query="))
        cursor = next((a[len("cursor="):] for a in rest if a.startswith("cursor=")), "first")
        kinds = (("pullRequest { number }", "thread_pr"),
                 ("reviews(states: PENDING)", "drafts"), ("node(id", "thread_comments"), ("reviewThreads", "threads"), ("checkRuns", "apps"), ("timelineItems", "times"))
        data = pr[next(name for word, name in kinds if word in query)]
        return 0, json.dumps({"data": data.get(cursor, data)}), ""
    path = rest[-1].split("?")[0]
    if rest[0] == "repos/o/r/git/ref/heads/main":
        return 0, fx["main"], ""
    if path.endswith("/permission"):
        login = path.split("/")[4]
        if login in fx["permissions"]:
            return 0, json.dumps({"permission": fx["permissions"][login]}), ""
        return 1, '{"status": "404"}', "gh: %s is not a user (HTTP 404)" % login
    pages = {"repos/o/r/pulls": fx["open"], "repos/o/r/issues/5/comments": pr["comments"],
             "repos/o/r/pulls/5/reviews": pr["reviews"]}.get(path)
    if pages is None:
        return 1, "", "gh: Not Found (HTTP 404)"
    if "--paginate" not in rest:
        pages = pages[:1]
    return 0, "".join(json.dumps(page) for page in pages), ""


def github(args, fx):
    """書き込みを受けて中身が変わる偽の gh。書き込みは fx["writes"] に残す。PR の head は、本物の remote から読む。"""
    pr, view = fx["pr"], fx["pr"]["view"]
    if args[:2] == ["pr", "view"]:
        head = git(WORK / "o/r.git", "rev-parse", f"refs/heads/{view['headRefName']}")
        if head != view["headRefOid"]:  # push された。新しい head のチェックは fx["next_checks"]
            view.update(headRefOid=head, statusCheckRollup=fx["next_checks"])
            for kind in ("apps", "times"):
                pr[kind]["repository"]["pullRequest"]["commits"]["nodes"][0]["commit"]["oid"] = head
    fields = dict(value.split("=", 1) for flag, value in zip(args, args[1:]) if flag in ("-f", "-F"))
    if "mutation" not in fields.get("query", "") and "POST" not in args:
        return respond(args, fx)
    if "POST" in args:
        fx["writes"].append("comment")
        comment = {**pr_comment("maintainer", fields["body"]), "html_url": "https://github.com/o/r/pull/5#issuecomment-1"}
        pr["comments"][-1].append(comment)
        return 0, json.dumps(comment), ""
    name = next(n for n in ("addPullRequestReviewThreadReply", "unresolveReviewThread", "resolveReviewThread") if n in fields["query"])
    fx["writes"].append(name)
    thread = next(t for t in pr["threads"]["repository"]["pullRequest"]["reviewThreads"]["nodes"] if t["id"] == fields["thread"])
    if "body" in fields:
        comments = thread["comments"]["nodes"]
        drafts = pr["drafts"]["repository"]["pullRequest"]["reviews"]["totalCount"]
        comments.append(review_comment(len(comments) + 1, "maintainer", fields["body"], "PENDING" if drafts else "SUBMITTED"))
        return 0, json.dumps({"data": {name: {"comment": comments[-1]}}}), ""
    resolved = name == "resolveReviewThread"
    thread.update(isResolved=resolved, resolvedBy={"__typename": "User", "login": "maintainer"} if resolved else None)
    return 0, json.dumps({"data": {name: {"thread": {"isResolved": resolved}}}}), ""


# --- 一時リポジトリ ------------------------------------------------------------------


def git(cwd, *args):
    config = ["user.name=t", "user.email=t@example.invalid", "commit.gpgsign=false", "core.hooksPath=", "init.defaultBranch=main"]
    command = ["git", *(arg for value in config for arg in ("-c", value)), *args]
    return subprocess.run(command, cwd=cwd, check=True, capture_output=True, text=True).stdout.strip()


def thread_key(origin, thread="PRRT_1"):
    return patrol.make_key("thread", thread, origin)


def setUpModule():
    global WORK, REPO, PATROL, BIN, SHA
    temporary = tempfile.TemporaryDirectory()
    unittest.addModuleCleanup(temporary.cleanup)
    WORK = Path(temporary.name).resolve()
    REPO, PATROL, BIN, SHA = WORK / "repo", WORK / "patrol", WORK / "bin", {}
    git(WORK, "init", "-q", "--bare", "o/r.git")
    git(WORK, "init", "-q", "repo")
    (REPO / "scripts").mkdir()
    shutil.copy(REPO_ROOT / "scripts/merge-pr.sh", REPO / "scripts")
    (REPO / ".agents/plans").mkdir(parents=True)
    for number, status in (("001", "done"), ("002", "in_progress"), ("003", "done"), ("003", "in_progress")):
        (REPO / f".agents/plans/plan-{number}-{status.replace('_', '-')}.md").write_text(f"# 題\n\nStatus: {status}\n")
    git(REPO, "add", "-A")
    check = patrol.make_key("pr-check", 5, "pest (mysql-8.0)", OLD)
    git(REPO, "commit", "-qm", f"main に入っている修正\n\nPatrol-Item: {check}")
    fork = git(REPO, "rev-parse", "HEAD")
    (REPO / "main.txt").write_text("main\n")
    git(REPO, "add", "-A")
    git(REPO, "commit", "-qm", "main が進んだ")
    # origin の URL は本物の形のままにし、ssh の代わりのスクリプトが一時リポジトリへつなぐ。
    # 同じ URL への insteadOf・pushInsteadOf は、手元の git の設定で別の URL に変えられないため（最も長い一致が勝つ）
    git(REPO, "remote", "add", "origin", ORIGIN)
    git(REPO, "config", f"url.{ORIGIN}.insteadOf", ORIGIN)
    git(REPO, "config", f"url.{ORIGIN}.pushInsteadOf", ORIGIN)
    (WORK / "ssh").write_text(f"#!/bin/sh\n[ \"$1\" = git@github.com ] && cd '{WORK}' && eval \"git ${{2#git-}}\"\n")
    (WORK / "ssh").chmod(0o755)
    git(REPO, "config", "core.sshCommand", str(WORK / "ssh"))
    git(REPO, "config", "ssh.variant", "simple")
    branches = {
        "feature/x": ["人の変更"],
        "feature/fixed": [f"直す\n\nPatrol-Item: {thread_key('PRRC_1')}", f"直す\n\nPatrol-Item: {check}\nPatrol-Item: {check}",
                          f"もう一度\n\nPatrol-Item: {check}",
                          f"人の変更。文の中の Patrol-Item: {check} は数えない\n\n> Patrol-Item: {check}"],
        "feature/capped": [f"直す {i}\n\nPatrol-Item: {patrol.make_key('pr-check', 5, 'other', OLD)}" for i in range(5)],
        "plan/001-done": ["完了"], "plan/002-active": ["作業中"], "plan/003-two": ["2つある"], "plan/004-none": ["無い"],
    }
    for branch, messages in branches.items():
        git(REPO, "checkout", "-q", "-b", branch, "main")
        for message in messages:
            git(REPO, "commit", "-q", "--allow-empty", "-m", message)
        SHA[branch] = git(REPO, "rev-parse", "HEAD")
    # 変更を2つ積んだ後に、main を取り込んだだけの、巡回の head
    git(REPO, "checkout", "-q", "-b", "feature/synced", fork)
    for name in ("early", "same"):
        (REPO / f"{name}.txt").write_text("変更\n")
        git(REPO, "add", "-A")
        git(REPO, "commit", "-qm", name)
        SHA[name] = git(REPO, "rev-parse", "HEAD")
    git(REPO, "merge", "-q", "-m", f"取り込む\n\nPatrol-Item: {check}", "main")
    SHA["feature/synced"] = git(REPO, "rev-parse", "HEAD")
    git(REPO, "branch", "base/early", SHA["early"])
    git(REPO, "checkout", "-q", "main")
    git(REPO, "push", "-q", "origin", "--all")
    SHA["main"] = git(REPO, "rev-parse", "HEAD")
    git(REPO, "worktree", "add", "-q", "--detach", str(PATROL), "main")  # 巡回専用のワークツリー
    BIN.mkdir()
    (BIN / "gh").write_text(
        f"#!{sys.executable} -IS\nimport json, os, sys\n{inspect.getsource(respond)}\n"
        "code, out, err = respond(sys.argv[1:], json.load(open(os.environ['FAKE_GH'])))\n"
        "sys.stdout.write(out)\nsys.stderr.write(err)\nsys.exit(code)\n")
    (BIN / "gh").chmod(0o755)
    # 使用中の判定は、このプロセスだけがいる /proc で行う
    fake_proc("proc", {})
    environ = mock.patch.dict(os.environ, {"BLOCK_DESTRUCTIVE_PROC_ROOT": str(WORK / "proc")})
    environ.start()
    unittest.addModuleCleanup(environ.stop)


def fake_proc(name, others):
    """pid 100 が自分、others は {pid: cwd} の、偽の /proc。"""
    root = WORK / name
    for pid, cwd in {"100": REPO, **others}.items():
        (root / pid).mkdir(parents=True)
        (root / pid / "stat").write_text(f"{pid} (x) S 1 " + "0 " * 30)
        (root / pid / "cwd").symlink_to(cwd)
    (root / "self").symlink_to("100")
    return str(root)


# --- 応答 ------------------------------------------------------------------------------


def ago(minutes):
    return (datetime.datetime.now(datetime.timezone.utc) - datetime.timedelta(minutes=minutes)).strftime("%Y-%m-%dT%H:%M:%SZ")


def check_run(name, conclusion="SUCCESS", status="COMPLETED"):
    return {"__typename": "CheckRun", "name": name, "status": status, "conclusion": conclusion,
            "detailsUrl": "https://github.com/o/r/actions/runs/1"}


EXPECTED = ["harness", "pint-larastan", "build", "pest (mysql-8.0)", "pest (mariadb-10.6)", "browser"]
LAST_PAGE = {"hasNextPage": False, "endCursor": None}


def user(login):
    """GraphQL の author の形。レビューボットは型が Bot で、名前に [bot] が付かない。"""
    return {"__typename": "Bot" if login in (CODEX, CODERABBIT) else "User", "login": login}


def review_comment(number, login, body="指摘", state="SUBMITTED"):
    return {"id": f"PRRC_{number}", "url": f"https://github.com/o/r/pull/5#discussion_r{number}", "state": state,
            "body": body, "author": user(login) if login else None}


def review_thread(*comments, closed_by=None, resolved=None, page=LAST_PAGE):
    """resolvedBy は、ボットでも型が User で、名前に [bot] が付く。"""
    return {"id": "PRRT_1", "isResolved": bool(closed_by) if resolved is None else resolved, "path": "a.php", "line": None,
            "resolvedBy": {"__typename": "User", "login": closed_by} if closed_by else None,
            "comments": {"pageInfo": page, "nodes": list(comments)}}


def threads_page(*threads, page=LAST_PAGE):
    return {"repository": {"pullRequest": {"reviewThreads": {"pageInfo": page, "nodes": list(threads)}}}}


def pr_comment(login, body, minutes=60):
    """REST の user の形。"""
    return {"id": 1, "created_at": ago(minutes), "updated_at": ago(minutes), "body": body,
            "user": {"login": login, "type": "Bot" if login.endswith("[bot]") else "User"}}


def fixture(branch="feature/x"):
    """すべてのチェックが成功し、Codex が追い付き、スレッドの無い PR。"""
    head = SHA[branch]

    def commit(**fields):
        return {"repository": {"pullRequest": {"createdAt": ago(90), "timelineItems": {"nodes": []},
                                               "commits": {"nodes": [{"commit": {"oid": head, **fields}}]}}}}

    suites = [{"app": {"slug": CODERABBIT}, "checkRuns": {"pageInfo": LAST_PAGE, "nodes": [{"name": "CodeRabbit"}]}}]
    return {
        "main": SHA["main"], "permissions": {"maintainer": "admin", "writer": "write", "outsider": "read"}, "open": [[{"number": 5}]],
        "pr": {
            "view": {"number": 5, "state": "OPEN", "isDraft": False, "isCrossRepository": False, "mergeable": "MERGEABLE",
                     "headRefName": branch, "headRefOid": head, "baseRefName": "main", "changedFiles": 0,
                     "statusCheckRollup": [check_run(name) for name in [*EXPECTED, "CodeRabbit"]]},
            "threads": threads_page(),
            "thread_comments": {},
            "thread_pr": {"node": {"pullRequest": {"number": 5}}},
            "drafts": {"repository": {"pullRequest": {"reviews": {"totalCount": 0}}}},
            "comments": [[]],
            "reviews": [[{"user": {"login": f"{CODEX}[bot]", "type": "Bot"}, "commit_id": head}]],
            "apps": commit(checkSuites={"pageInfo": LAST_PAGE, "nodes": suites}),
            "times": commit(committedDate=ago(90), checkSuites={"nodes": [{"createdAt": ago(90)}]}),
        },
    }


@functools.cache
def show_config(command, changed):
    """merge-pr.sh の一覧。ファイルが変わらない間は1回だけ走らせる。"""
    proc = subprocess.run(command, capture_output=True, text=True)
    return proc.returncode, proc.stdout, proc.stderr


def patrol_main(argv, fx, *, fake=respond, environ=None, root=None):
    """(終了コード, 標準出力, 標準エラー)。gh だけを偽物にし、git と --show-config は一時リポジトリで本物を使う。"""
    real = patrol.run

    def run(cmd, *options, **more):
        if cmd[0] == "bash":
            return show_config(tuple(cmd), Path(cmd[1]).stat().st_mtime_ns)
        return fake(cmd[1:], fx) if cmd[0] == "gh" else real(cmd, *options, **more)

    out = io.StringIO()
    with mock.patch.multiple(patrol, ROOT=root or PATROL, run=run), mock.patch.dict(os.environ, environ or {}), \
            contextlib.redirect_stdout(out), contextlib.redirect_stderr(io.StringIO()) as err:
        try:
            code = patrol.main(argv)
        except SystemExit as exc:  # argparse の使い方の誤り
            code = exc.code
    return code, out.getvalue(), err.getvalue()


def collect(fx, *options, **kwargs):
    return patrol_main(["collect", *(options or ("--json", "--all"))], fx, **kwargs)


class 収集(unittest.TestCase):
    maxDiff = None

    def items(self, fx, *options, **kwargs):
        code, out, err = collect(fx, *options, **kwargs)
        self.assertEqual(code, 0, err)
        return json.loads(out)

    def item(self, fx, **kwargs):
        items = self.items(fx, **kwargs)
        self.assertEqual(len(items), 1, items)
        return items[0]

    def thread(self, *comments, branch="feature/x", **kwargs):
        fx = fixture(branch)
        fx["pr"]["threads"] = threads_page(review_thread(*comments, **kwargs))
        return self.item(fx)


def ai(outcome="noop", key=None, before="返信\n\n"):
    return f"（AI〔巡回〕が作成したコメントです）\n{before}<!-- github-patrol key={key or thread_key('PRRC_1')} outcome={outcome} -->"


class 印の読み方(収集):
    def assert_states(self, cases, expected):
        """形ごとに1つのスレッドを作り、1回で集める。"""
        fx = fixture()
        fx["pr"]["threads"] = threads_page(*(
            {**review_thread(review_comment(1, CODEX), review_comment(2, login, body.replace("PRRT_1", f"PRRT_1{i}"))),
             "id": f"PRRT_1{i}"} for i, (_, login, body) in enumerate(cases)))
        states = [item["state"] for item in self.items(fx)]
        self.assertEqual(dict(zip((name for name, _, _ in cases), states, strict=True)), {name: expected for name, _, _ in cases})

    def test_印として読む形(self):
        self.assert_states([
            ("write の権限", "writer", ai()),
            ("CRLF と末尾の空行", "maintainer", ai().replace("\n", "\r\n") + "\r\n\r\n"),
            ("引用の中の別の印は読まない", "maintainer", ai(before="> <!-- github-patrol key=x outcome=hold -->\n\n")),
            ("コードブロックの中の別の印は読まない", "maintainer", ai(before="```\n<!-- github-patrol key=x outcome=hold -->\n```\n")),
        ], "replied")
        self.assert_states([("保留", "maintainer", ai("hold"))], "hold")

    def test_印として読まない形(self):
        mark = ai().splitlines()[-1]
        self.assert_states([
            ("引用の中", "maintainer", ai(before="").replace("<!--", "> <!--")),
            ("コードブロックの中", "maintainer", ai(before="```\n") + "\n```"),
            ("閉じていないコードブロックの中", "maintainer", ai(before="```\n")),
            ("字下げのコードブロックの中", "maintainer", ai(before="\n    ")),
            ("2つある", "maintainer", ai(before=mark + "\n")),
            ("末尾に無い", "maintainer", ai() + "\n続き"),
            ("行の途中", "maintainer", ai(before="文 ")),
            ("別のスレッドのキー", "maintainer", ai(key=thread_key("PRRC_1", "PRRT_2"))),
            ("別の起点のキー", "maintainer", ai(key=thread_key("PRRC_9"))),
            ("知らない結果", "maintainer", ai("done")),
            ("権限の無い書き手", "outsider", ai()),
            ("存在しない書き手", "ghost-user", ai()),
            ("レビューボット", CODERABBIT, ai()),
        ], "open")

    def test_AIの印で始まらない本文は人の書き込み(self):
        item = self.thread(review_comment(1, CODEX), review_comment(2, "maintainer", ai().split("\n", 1)[1]))
        self.assertEqual((item["state"], item["key"]), ("open", thread_key("PRRC_2")))

    def test_PRの会話の印(self):
        fx = fixture()
        fx["pr"]["view"]["statusCheckRollup"][0] = check_run("harness", "FAILURE")
        fx["pr"]["reviews"] = [[]]
        head = SHA["feature/x"]
        check, stale = patrol.make_key("pr-check", 5, "harness", head), patrol.make_key("review-stale", 5, head)
        self.assertEqual([i["key"] for i in self.items(fx)], [check, stale])
        for login, old, expected in (("maintainer", False, ["hold", "requested"]), ("outsider", False, ["open", "open"]),
                                     ("maintainer", True, ["open", "open"])):  # 前の head の印
            target = OLD if old else head
            hold = ai("hold", check.replace(head, target))
            fx["pr"]["comments"] = [[pr_comment(login, hold)], [pr_comment(login, REQUEST % target)]]
            self.assertEqual([i["state"] for i in self.items(fx)], expected)

    def test_再レビューの依頼は全文の一致だけを読む(self):
        fx = fixture()
        fx["pr"]["reviews"] = [[]]
        request = REQUEST % SHA["feature/x"]
        for body, expected in ((request.replace("\n", "\r\n"), "requested"), (request + "\n続き", "open"), ("> " + request, "open"),
                               (ai("requested", patrol.make_key("review-stale", 5, SHA["feature/x"])), "open")):
            fx["pr"]["comments"] = [[pr_comment("maintainer", body)]]
            self.assertEqual(self.item(fx)["state"], expected, body)


class スレッドの読み方(収集):
    def test_閉じた人(self):
        for closed_by, expected in (("maintainer", ("done", "maintainer")), (f"{CODERABBIT}[bot]", ("done", "bot")),
                                    (f"{CODEX}[bot]", ("done", "bot")), ("outsider", ("closed", "other")),
                                    ("github-actions[bot]", ("closed", "other")), (CODERABBIT, ("closed", "other"))):
            with self.subTest(closed_by):
                item = self.thread(review_comment(1, CODERABBIT), closed_by=closed_by)
                self.assertEqual((item["state"], item["evidence"]["closed_by"]), expected)
        item = self.thread(review_comment(1, CODERABBIT), resolved=True)  # 消えたアカウント
        self.assertEqual((item["state"], item["evidence"]["closed_by"]), ("closed", "other"))

    def test_書き手と抜粋(self):
        item = self.thread(review_comment(1, CODEX, "あ" * (patrol.EXCERPT_CHARS + 1)), review_comment(2, "outsider"),
                           review_comment(3, None), review_comment(4, "maintainer", "直して"), review_comment(5, CODERABBIT))
        self.assertEqual([e["role"] for e in item["excerpt"]], ["bot", "other", "other", "maintainer", "bot"])
        self.assertEqual([e["truncated"] for e in item["excerpt"]], [True, False, False, False, False])
        self.assertTrue(all(e["untrusted"] is True for e in item["excerpt"]))
        self.assertEqual((item["key"], item["url"], item["ops"]),
                         (thread_key("PRRC_4"), "https://github.com/o/r/pull/5#discussion_r4", ["fix", "hold", "noop"]))

    def test_未送信の下書きは読まない(self):
        draft = review_comment(2, "maintainer", "書きかけ", state="PENDING")
        self.assertEqual(self.thread(review_comment(1, CODEX), draft)["key"], thread_key("PRRC_1"))
        fx = fixture()
        fx["pr"]["threads"] = threads_page(review_thread(draft))
        self.assertEqual(self.items(fx), [])

    def test_ページの続きを読む(self):
        more = {"hasNextPage": True, "endCursor": "next"}
        fx = fixture()
        fx["pr"]["threads"] = {"first": threads_page(review_thread(review_comment(1, CODEX), page=more), page=more),
                               "next": threads_page({**review_thread(review_comment(8, CODEX)), "id": "PRRT_2"})}
        fx["pr"]["thread_comments"] = {"next": {"node": {"comments": {
            "pageInfo": LAST_PAGE, "nodes": [review_comment(2, "maintainer")]}}}}
        self.assertEqual([i["key"] for i in self.items(fx)], [thread_key("PRRC_2"), thread_key("PRRC_8", "PRRT_2")])

    def test_既定はdoneを出さない(self):
        fx = fixture()
        fx["pr"]["threads"] = threads_page(review_thread(review_comment(1, CODEX), closed_by="maintainer"))
        self.assertEqual(self.items(fx, "--json"), [])
        self.assertEqual(len(self.items(fx, "--json", "--all")), 1)


class コミットとPRの条件(収集):
    def failing(self, branch):
        fx = fixture(branch)
        fx["pr"]["view"]["statusCheckRollup"][3] = check_run("pest (mysql-8.0)", "FAILURE")
        return fx

    def test_PatrolItemはbaseからheadまでを数える(self):
        item = self.item(self.failing("feature/fixed"))
        self.assertEqual((item["evidence"]["check_fixes"], item["evidence"]["pr_fixes"], item["state"]), (2, 3, "exhausted"))
        item = self.item(self.failing("feature/x"))
        self.assertEqual((item["evidence"]["check_fixes"], item["evidence"]["pr_fixes"], item["state"]), (0, 0, "open"))
        self.assertEqual(self.thread(review_comment(1, CODEX), branch="feature/fixed")["state"], "pushed")
        self.assertEqual(self.thread(review_comment(2, CODEX), branch="feature/fixed")["state"], "open")

    def test_PRの修正の上限(self):
        item = self.item(self.failing("feature/capped"))
        self.assertEqual((item["evidence"]["gate"], item["ops"]), ("capped", ["hold"]))

    def test_再レビューの依頼は巡回のheadだけ(self):
        for branch, ops in (("feature/capped", ["request-review"]), ("feature/fixed", []), ("feature/x", [])):
            fx = fixture(branch)
            fx["pr"]["reviews"] = [[]]
            self.assertEqual(self.item(fx)["ops"], ops, branch)
        fx["pr"]["view"]["isDraft"] = True
        self.assertEqual(self.items(fx), [])

    def test_衝突(self):
        for mergeable, state in (("CONFLICTING", "conflicting"), ("UNKNOWN", "conflicting"), ("MERGEABLE", "open")):
            fx = self.failing("feature/x")
            fx["pr"]["view"]["mergeable"] = mergeable
            self.assertEqual(self.item(fx)["state"], state)

    def test_報告だけにするPR(self):
        for branch, reasons in (("feature/x", 0), ("plan/001-done", 0), ("plan/002-active", 1), ("plan/003-two", 1), ("plan/004-none", 1)):
            with self.subTest(branch):
                item = self.item(self.failing(branch))
                self.assertEqual(len(item["evidence"]["report_only"]), reasons)
                self.assertEqual(item["ops"], [] if reasons else ["fix", "hold"])
        fx = self.failing("feature/fixed")
        fx["pr"]["view"]["isCrossRepository"] = True
        item = self.item(fx)
        self.assertEqual((item["evidence"]["gate"], item["evidence"]["pr_fixes"]), ("report-only", 0))  # fork のコミットは読まない

    def test_別のセッションが使うワークツリー(self):
        tree = WORK / "tree"
        git(REPO, "worktree", "add", "-q", str(tree), "feature/x")
        self.addCleanup(git, REPO, "worktree", "remove", "--force", str(tree))
        (tree / "docs").mkdir()
        for name, others, gate in (("proc-none", {}, "full"), ("proc-used", {"200": tree / "docs"}, "report-only"),
                                   ("proc-elsewhere", {"200": REPO}, "full")):
            with self.subTest(name):
                item = self.item(self.failing("feature/x"), environ={"BLOCK_DESTRUCTIVE_PROC_ROOT": fake_proc(name, others)})
                self.assertEqual(item["evidence"]["gate"], gate)
        item = self.item(self.failing("feature/x"), environ={"BLOCK_DESTRUCTIVE_PROC_ROOT": str(WORK / "無い")}, root=REPO)
        self.assertEqual(item["evidence"]["gate"], "report-only")  # 判定できない

    def test_外の人が決められる文字列に印が付く(self):
        fx = self.failing("feature/x")
        fx["pr"]["view"]["statusCheckRollup"].append(
            {"__typename": "StatusContext", "context": "外の名前", "state": "ERROR", "targetUrl": "https://example.invalid/x"})
        fx["pr"]["threads"] = threads_page(review_thread(review_comment(1, CODEX)))
        for item in self.items(fx):
            self.assertTrue(all(part["untrusted"] is True for part in [item["evidence"], *item["excerpt"]]))
            self.assertTrue(item["url"].startswith("https://github.com/o/r/pull/5"), item["url"])

    def test_向き先を変える環境変数を外す(self):
        names = ["GIT_DIR", "GIT_CONFIG_COUNT", "GIT_SSH_COMMAND", "GIT_DIFF_OPTS", "GIT_まだ無い名前", "GH_REPO", "GH_HOST"]

        def fake(args, fx):
            self.assertEqual([name for name in os.environ if name.startswith("GIT_") or name in names], [])
            return respond(args, fx)

        self.item(self.failing("feature/x"), fake=fake, environ=dict.fromkeys(names, "/無い"))

    def test_もう開いていないPRは項目にしない(self):
        fx = self.failing("feature/x")
        fx["pr"]["view"]["state"] = "MERGED"
        self.assertEqual(self.items(fx), [])


# --- merge-pr.sh との一致 ---------------------------------------------------------------


def scenarios():
    """名前 → 応答。待つかどうかが merge-pr.sh の出力に出るように、時刻の場面では Codex がまだ現れていない。"""
    cases = {}

    def case(name, *, rollup=None, replace=None, codex=True, minutes=90, times=None, app=None, committed=90, **view):
        fx = fixture()
        pr = fx["pr"]
        checks = pr["view"]["statusCheckRollup"]
        if rollup is not None:
            checks[:] = rollup
        for old, new in (replace or {}).items():
            checks[[c.get("name") for c in checks].index(old)] = new
        pr["view"].update(view)
        if not codex:
            pr["reviews"] = [[]]
        node = pr["times"]["repository"]["pullRequest"]
        commit = node["commits"]["nodes"][0]["commit"]
        commit["committedDate"], commit["checkSuites"]["nodes"][0]["createdAt"] = ago(committed), ago(minutes)
        for kind, age in (times or {}).items():
            node["timelineItems"]["nodes"].append({"__typename": kind, "createdAt": ago(age)})
        if app:
            suites = pr["apps"]["repository"]["pullRequest"]["commits"]["nodes"][0]["commit"]["checkSuites"]["nodes"]
            suites += [{"app": slug and {"slug": slug}, "checkRuns": {"pageInfo": LAST_PAGE, "nodes": [{"name": "CodeRabbit"}]}}
                       for slug in app]
        cases[name] = fx
        return fx

    case("すべて成功")
    case("結論の種類", rollup=[check_run(name, conclusion) for name, conclusion in zip(
        [*EXPECTED, "lint"], ("FAILURE", "SKIPPED", "NEUTRAL", "CANCELLED", "SUCCESS", "TIMED_OUT", "SKIPPED"))])
    case("実行中", replace={"harness": check_run("harness", None, "IN_PROGRESS"), "build": check_run("build", None, "QUEUED")})
    case("ステータス", rollup=[*map(check_run, EXPECTED), *(
        {"__typename": "StatusContext", "context": f"ci/{state}", "state": state, "targetUrl": ""}
        for state in ("SUCCESS", "PENDING", "EXPECTED", "FAILURE", "ERROR"))])
    for conclusion in ("NEUTRAL", "SKIPPED", "FAILURE"):
        case(f"自動レビューのチェックが {conclusion}", replace={"CodeRabbit": check_run("CodeRabbit", conclusion)})
    case("自動レビューを真似たチェック", replace={"CodeRabbit": check_run("CodeRabbit", "NEUTRAL")}, app=["github-actions"])
    case("アプリの分からないチェック", replace={"CodeRabbit": check_run("CodeRabbit", "NEUTRAL")}, app=[None])
    case("型の無いチェック", replace={"CodeRabbit": {"name": "CodeRabbit", "status": "COMPLETED", "conclusion": "NEUTRAL"}})
    case("自動レビューのチェックが実行中", replace={"CodeRabbit": check_run("CodeRabbit", None, "IN_PROGRESS")})
    case("Ready 化の直後でチェックが無い", rollup=[], codex=False, times={"ReadyForReviewEvent": 1})
    case("チェックが無いまま30分", rollup=[], codex=False)
    missing = [check_run(name) for name in EXPECTED[1:]]
    case("足りないまま25分", rollup=missing, codex=False, minutes=25)
    case("足りないまま35分", rollup=missing, codex=False, minutes=35)
    case("コミット日時だけが新しい", rollup=missing, codex=False, committed=1)
    case("強制 push の直後", rollup=missing, codex=False, times={"HeadRefForcePushedEvent": 1})
    case("作った直後", rollup=missing, codex=False)["pr"]["times"]["repository"]["pullRequest"]["createdAt"] = ago(1)
    return cases


def merge_pr(fx, work):
    """merge-pr.sh の出力と、成功していないとするチェックの名前・Codex の判定・Ready 化か最後の push から待つか。"""
    shutil.copytree(REPO, work / "repo", symlinks=True)
    (work / "fx.json").write_text(json.dumps(fx))
    environ = {**os.environ, "PATH": f"{BIN}:{os.environ['PATH']}", "FAKE_GH": str(work / "fx.json")}
    out = subprocess.run(["bash", "repo/scripts/merge-pr.sh", "5"], cwd=work, env=environ, capture_output=True, text=True).stdout

    def names(pattern):
        return {re.sub(r"（.*", "", name) for found in re.findall(pattern, out, re.MULTILINE) for name in found.split("、")}

    failed = names(r"^- チェック: 成功していないチェックがある: (.*)$")
    absent = names(r"^- チェック: 期待するチェック (.*) が成功の中に無い$") - names(r"^- チェック: 実行中のチェックがある: (.*)$")
    if "- チェック: head に付いたチェックが0件" in out:
        absent = set(EXPECTED)
    says = {"stop": "確かめられない", "unseen": "Codex が今の差分を見ていない（", "wait": "Codex のレビューを待っている", "late": "分たったので進む"}
    codex = next((kind for kind, text in says.items() if f"自動レビュー: {text}" in out or kind == "late" and text in out), "seen")
    waiting = "Codex のレビューを待っている（Ready 化か最後の pushから" in out
    return out, failed | (set() if waiting else absent), codex, waiting


def merge_all(cases, name):
    for case in cases:
        (WORK / name / case).mkdir(parents=True)
    with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
        return dict(zip(cases, pool.map(lambda case: merge_pr(cases[case], WORK / name / case), cases)))


class マージの条件との一致(収集):
    def test_同じ応答から同じ事実を読む(self):
        cases = scenarios()
        merged = merge_all(cases, "merge")
        seen = set()
        for name, fx in cases.items():
            with self.subTest(name):
                out, failed, codex, waiting = merged[name]
                self.assertIn("欠けた条件", out)
                for part in ("自分自身:", "比較先:", "PR の情報:", "チェック: 確かめられない", "- 自動レビュー: 確かめられない"):
                    self.assertNotIn(part, out)
                items = self.items(fx)
                self.assertEqual({i["evidence"]["check"] for i in items if i["kind"] == "pr-check-failure"}, failed, out)
                self.assertEqual(any(i["kind"] == "auto-review-stale" for i in items), codex != "seen", out)
                seen.add((bool(failed), codex != "seen", waiting))
        # 空振りしていない: 失敗の有無・追い付いたか・待つか、のどちらの側も通っている
        self.assertEqual([len(set(side)) for side in zip(*seen)], [2, 2, 2])

    def test_Codexの判定(self):
        """巡回の head での (merge-pr.sh の判定, 巡回の操作)。None は、追い付いていて項目が無い。"""
        ask, codex = ["request-review"], f"{CODEX}[bot]"
        head, same, early = SHA["feature/synced"], SHA["same"], SHA["early"]

        def summary(commit, status, minutes=60):
            return pr_comment(codex, '<!-- codex-review-state:v1 {"code_review":{"commit_sha":"%s","status":"%s"}} -->'
                              % (commit, status), minutes)

        def request(minutes, login="maintainer"):
            return pr_comment(login, REQUEST % head, minutes)

        table = {  # 名前: レビューしたコミット, 会話, push からの分, merge-pr.sh の判定, 巡回の操作
            "head を見た": ([head], [], 90, "seen", None),
            "head を見た（要約）": ([], [summary(head, "completed")], 90, "seen", None),
            "main を取り込んだだけ": ([same], [], 90, "seen", None),
            "main を取り込んだだけ（要約）": ([], [summary(same, "completed")], 90, "seen", None),
            "差分が変わった": ([early], [], 90, "unseen", ask),
            "差分が変わった直後": ([early], [], 1, "unseen", ask),
            "手元に無いコミットを見た": ([OLD], [], 90, "unseen", ask),
            "head で失敗": ([], [summary(head, "failed")], 90, "unseen", ask),
            "ほかの人の要約": ([early], [pr_comment("outsider", summary(head, "completed")["body"])], 90, "unseen", ask),
            "head を見ている": ([early], [summary(head, "running", 5)], 90, "wait", []),
            "head を見始めて30分を過ぎた": ([early], [summary(head, "running", 40)], 90, "late", []),
            "同じ差分を見ている": ([], [summary(same, "running", 5)], 90, "wait", []),
            "違う差分を見ている": ([], [summary(early, "running", 5)], 90, "unseen", ask),
            "依頼した": ([early], [request(5)], 90, "wait", []),
            "依頼が push より古い": ([early], [request(60)], 5, "wait", []),
            "依頼から30分を過ぎた": ([early], [request(40)], 90, "late", []),
            "権限の無い人の依頼": ([early], [request(5, "outsider")], 90, "unseen", ask),
            "一度も現れていない": ([], [], 25, "wait", []),
            # 役割の違い: merge-pr.sh は権限を読めずに止まり、巡回は権限の無い人として読む
            "存在しない人の依頼": ([early], [request(5, "ghost-user")], 90, "stop", ask),
            # 役割の違い: merge-pr.sh は依頼せずに進み、巡回は依頼する
            "一度も現れないまま30分を過ぎた": ([], [], 35, "late", ask),
        }
        cases = {}
        for name, (reviewed, comments, minutes, _, _) in table.items():
            cases[name] = fx = fixture("feature/synced")
            fx["pr"]["reviews"] = [[{"user": {"login": codex, "type": "Bot"}, "commit_id": commit} for commit in reviewed]]
            fx["pr"]["comments"] = [comments]
            fx["pr"]["times"]["repository"]["pullRequest"]["commits"]["nodes"][0]["commit"]["committedDate"] = ago(minutes)
        merged = merge_all(cases, "codex")
        for name, (_, _, _, codex_says, ops) in table.items():
            with self.subTest(name):
                self.assertEqual(merged[name][2], codex_says, merged[name][0])
                items = self.items(cases[name])
                self.assertEqual(items[0]["ops"] if items else None, ops)

    def test_差分はPRのマージ先と比べる(self):
        for base, count in (("main", 0), ("base/early", 1)):  # main の取り込みは、マージ先が main でなければ新しい差分
            fx = fixture("feature/synced")
            fx["pr"]["view"]["baseRefName"] = base
            fx["pr"]["reviews"] = [[{"user": {"login": f"{CODEX}[bot]", "type": "Bot"}, "commit_id": SHA["same"]}]]
            self.assertEqual([i["ops"] for i in self.items(fx)], [["request-review"]] * count, base)

    def test_取り出すのは定義だけ(self):
        scope = {}
        with mock.patch("subprocess.Popen", side_effect=AssertionError("外部プロセスが起動した")):
            exec(patrol.merge_definitions((REPO_ROOT / "scripts/merge-pr.sh").read_text()), scope)
        self.assertTrue({"gh", "request_review", "same_change"} <= set(scope))
        flow = {"SELF", "ROOT", "NUMBER", "REPO", "PR", "OWNER", "NAME", "HEAD"}
        self.assertEqual({n for n, value in scope.items() if n in flow or n.islower() and not callable(value)
                          and not inspect.ismodule(value) and not n.startswith("__")}, set())

    def test_取り出した関数から外へ書けない(self):
        with mock.patch.object(patrol, "ROOT", PATROL):
            repo = patrol.load_repo()
        merge = patrol.merge_rules(repo, patrol.PullRequest(5, fixture()["pr"]["view"], [], [], set(), []))
        scope = merge.request_review.__globals__
        scope.update(missing=[merge.UNSEEN], waits=[])
        with mock.patch("subprocess.Popen", side_effect=AssertionError("外部プロセスが起動した")):
            for call in (merge.request_review, merge.check_label, lambda: merge.gh("api", "x"), lambda: merge.git("push", "origin", "x"),
                         lambda: merge.run(["git", "-C", "rev-parse", "push"]), lambda: merge.run(["bash", "-c", "x"])):
                with self.assertRaisesRegex(patrol.ReadError, "許していないコマンド"):
                    call()
        self.assertIsNone(scope["subprocess"])  # run を通らない起動も塞ぐ

    def test_待つのは30分ちょうどまで(self):
        fx = fixture()
        del fx["pr"]["view"]["statusCheckRollup"][0]
        absent = fixture("feature/synced")  # Codex が一度も現れていない
        absent["pr"]["reviews"] = [[]]
        for times in (fx["pr"]["times"]["repository"]["pullRequest"], absent["pr"]["times"]["repository"]["pullRequest"]):
            commit = times["commits"]["nodes"][0]["commit"]
            times["createdAt"] = commit["committedDate"] = commit["checkSuites"]["nodes"][0]["createdAt"] = "2026-01-01T00:00:00Z"
        for clock, count in (((0, 29, 59), 0), ((0, 30, 0), 1)):
            now = datetime.datetime(2026, 1, 1, *clock, tzinfo=datetime.timezone.utc)
            stopped = type("Stopped", (datetime.datetime,), {"now": classmethod(lambda cls, tz, now=now: now)})
            with mock.patch.object(patrol.datetime, "datetime", stopped):
                self.assertEqual(len(self.items(fx)), count, clock)
                self.assertEqual(self.item(absent)["ops"], ["request-review"] * count, clock)

    def test_一覧と依頼の本文はmerge_prと同じ(self):
        config = subprocess.run(["bash", str(REPO_ROOT / "scripts/merge-pr.sh"), "--show-config"], capture_output=True, text=True).stdout
        self.assertEqual([json.loads(line.split("\t")[1]) for line in config.splitlines() if line.startswith("review-request\t")], [REQUEST])
        self.assertEqual([line.split("\t")[1] for line in config.splitlines() if line.startswith("check\t")], EXPECTED)


class 読み取りの失敗(収集):
    def assert_fails(self, fx, reason, **kwargs):
        code, out, err = collect(fx, **kwargs)
        self.assertEqual((code, out), (1, ""), err)
        self.assertIn(reason, err)

    def busy(self):
        """すべての読み取りを通る応答。"""
        fx = fixture()
        more = {"hasNextPage": True, "endCursor": "next"}
        fx["pr"]["threads"] = threads_page(review_thread(review_comment(1, "maintainer"), page=more))
        fx["pr"]["thread_comments"] = {"node": {"comments": {"pageInfo": LAST_PAGE, "nodes": []}}}
        fx["pr"]["view"]["statusCheckRollup"] = [check_run("CodeRabbit", "NEUTRAL")]
        return fx

    def test_どの呼び出しが失敗しても_何も出さない(self):
        calls = []
        collect(self.busy(), fake=lambda args, fx: calls.append(args) or respond(args, fx))
        self.assertEqual(len(calls), 9, calls)  # 一覧・PR・会話・スレッド・その続き・権限・アプリ・時刻・レビュー
        for index, call in enumerate(calls):
            for name, broken, reason in (("非ゼロ", (1, "", "gh: Server Error (HTTP 502)"), "HTTP 502"),
                                         ("壊れた JSON", (0, '[{"a": ', ""), "JSONDecodeError"),
                                         ("空", (0, "", ""), "空"), ("形の違う JSON", (0, '"x"', ""), "失敗")):
                count = iter(range(len(calls)))
                with self.subTest(name, call=call[3:5]):
                    self.assert_fails(self.busy(), reason, fake=lambda a, fx: broken if next(count) == index else respond(a, fx))

    def test_GraphQLのエラー(self):
        def fake(args, fx):
            code, out, err = respond(args, fx)
            return code, out[:-1] + ', "errors": [{"message": "x"}]}' if "graphql" in args else out, err

        self.assert_fails(fixture(), "GraphQL", fake=fake)

    def test_取り切れないページング(self):
        for cursor in (None, "same"):
            page = {"hasNextPage": True, "endCursor": cursor}
            fx = fixture()
            fx["pr"]["threads"] = threads_page(page=page)
            self.assert_fails(fx, "ページの続き")
            fx = self.busy()
            fx["pr"]["threads"] = threads_page(review_thread(review_comment(1, CODEX), page=page))
            fx["pr"]["thread_comments"]["node"]["comments"]["pageInfo"] = page
            self.assert_fails(fx, "ページの続き")
        fx = fixture()
        fx["pr"]["view"]["statusCheckRollup"] = [check_run(f"c{i}") for i in range(100)]
        self.assert_fails(fx, "多すぎ")
        for part in ("suites", "runs"):
            fx = self.busy()
            suites = fx["pr"]["apps"]["repository"]["pullRequest"]["commits"]["nodes"][0]["commit"]["checkSuites"]
            (suites if part == "suites" else suites["nodes"][0]["checkRuns"])["pageInfo"] = {"hasNextPage": True}
            self.assert_fails(fx, "全件を確かめられない")

    def test_Codexの要約が壊れている(self):
        fx = fixture()
        fx["pr"]["comments"] = [[pr_comment(f"{CODEX}[bot]", "<!-- codex-review-state:v1 {壊れた} -->")]]
        self.assert_fails(fx, "Codex の要約コメント")

    def test_headが確認中に変わった(self):
        fx = self.busy()
        fx["pr"]["times"] = copy.deepcopy(fx["pr"]["times"])
        fx["pr"]["times"]["repository"]["pullRequest"]["commits"]["nodes"][0]["commit"]["oid"] = OLD
        self.assert_fails(fx, "確認中に変わった")

    def test_知らない権限の値(self):
        fx = self.busy()
        fx["permissions"]["maintainer"] = "owner"
        self.assert_fails(fx, "想定外")

    def test_gitの失敗(self):
        fx = fixture()
        fx["pr"]["view"]["headRefName"] = "feature/消えた"
        self.assert_fails(fx, "git")

    def test_一覧の形が違う(self):
        script = PATROL / "scripts/merge-pr.sh"
        original = script.read_text()
        self.addCleanup(script.write_text, original)
        for pattern, changed in ((r"^EXPECTED_CHECKS = .*$", "EXPECTED_CHECKS = []"),
                                 (r"^( *print\(\"review-request.*)$", r"\1\n\1")):  # チェックが0件・依頼の本文が2つ
            script.write_text(re.sub(pattern, changed, original, flags=re.MULTILINE))
            self.assertNotEqual(script.read_text(), original)
            self.assert_fails(fixture(), "期待するチェック")


# --- 書き込み ------------------------------------------------------------------------------


class 書き込み(収集):
    """テストごとに、PR のブランチとワークツリーを1つ作る。"""

    def setUp(self):
        self.branch, self.tree = f"work/{self._testMethodName}", WORK / "apply" / self._testMethodName
        git(REPO, "worktree", "add", "-q", "-b", self.branch, str(self.tree), "feature/x")
        self.addCleanup(git, REPO, "worktree", "remove", "--force", str(self.tree))
        git(self.tree, "push", "-q", "origin", self.branch)
        SHA[self.branch] = SHA["feature/x"]
        self.fx = fixture(self.branch)
        self.fx.update(writes=[], next_checks=[check_run(name) for name in EXPECTED])
        self.threads(review_thread(review_comment(1, CODEX)))
        self.key = thread_key("PRRC_1")

    def threads(self, *threads):
        self.fx["pr"]["threads"] = threads_page(*threads)

    @property
    def comments(self):
        return self.fx["pr"]["threads"]["repository"]["pullRequest"]["reviewThreads"]["nodes"][0]["comments"]["nodes"]

    def commit(self, *keys, tree=None):
        tree = tree or self.tree
        with (tree / "fix.txt").open("a") as file:  # 差分が変わらなければ、再レビューは要らない
            file.write("直した\n")
        git(tree, "add", "fix.txt")
        git(tree, "commit", "-q", "-m", "直す\n\n" + "\n".join(f"Patrol-Item: {key}" for key in keys))

    def remote(self):
        return git(WORK / "o/r.git", "for-each-ref", "--format=%(refname) %(objectname)")

    def draft(self):
        """この PR にレビューを書きかけた。"""
        self.fx["pr"]["drafts"]["repository"]["pullRequest"]["reviews"]["totalCount"] = 1

    def apply(self, op, *, key=None, body="対応した。", code=0, worktree=None, fake=github, environ=None, root=None):
        argv = ["apply", "--key", key or self.key, "--op", op]
        if op == "fix":
            argv += ["--worktree", str(worktree or self.tree)]
        elif op not in ("reopen", "request-review"):
            (WORK / "body.md").write_text(body, encoding="utf-8")
            argv += ["--body-file", str(WORK / "body.md")]
        result, out, err = patrol_main(argv, self.fx, fake=fake, environ=environ, root=root)
        self.assertEqual(result, code, (out, err))
        self.assertEqual(bool(out), code == 0)
        return err

    def refused(self, op, reason, code=3, **kwargs):
        """何も書かずに断る。"""
        before = self.remote()
        self.assertIn(reason, self.apply(op, code=code, **kwargs))
        self.assertEqual((self.fx["writes"], self.remote()), ([], before))

    def state(self, key=None):
        """書いた後の collect が返す (状態, 操作)。項目が無ければ None。"""
        found = [i for i in self.items(self.fx, fake=github) if i["key"] == (key or self.key)]
        return (found[0]["state"], found[0]["ops"]) if found else None


class 通し(書き込み):
    def test_直して返信して閉じる(self):
        self.commit(self.key)
        self.commit(self.key)  # 検証で見つけた直しを足した
        self.apply("fix")
        self.assertEqual(self.state(), ("pushed", ["fixed"]))
        self.assertEqual(self.fx["writes"], [])
        self.assertEqual(self.fx["pr"]["view"]["headRefOid"], git(self.tree, "rev-parse", "HEAD"))
        self.apply("fixed", body="直した。\n\n```\n$ 実行\n```")
        self.assertEqual(self.state(), ("done", []))
        self.assertEqual(self.comments[-1]["body"], ai("fixed", before="\n直した。\n\n```\n$ 実行\n```\n\n"))
        self.assertEqual(self.fx["writes"], ["addPullRequestReviewThreadReply", "resolveReviewThread"])
        self.apply("fixed", code=3)  # 2回は書かない

    def test_直さずに閉じる(self):
        for op in ("wontfix", "noop"):
            self.threads(review_thread(review_comment(1, CODEX)))
            self.apply(op)
            self.assertEqual(self.state(), ("done", []))

    def test_保留する(self):
        self.apply("hold", body="人の判断が要る。")
        self.assertEqual((self.state(), self.fx["writes"]), (("hold", []), ["addPullRequestReviewThreadReply"]))

    def test_開き直して直す(self):
        self.threads(review_thread(review_comment(1, CODEX), review_comment(2, "maintainer", ai()),
                                   review_comment(3, "maintainer", "やはり直して"), closed_by="maintainer"))
        self.key = thread_key("PRRC_3")
        self.assertEqual(self.state(), ("closed", ["reopen"]))
        self.apply("reopen")
        self.assertEqual(self.state(), ("open", ["fix", "hold", "noop"]))
        self.commit(self.key)
        self.apply("fix")
        self.apply("fixed")
        self.assertEqual(self.state(), ("done", []))

    def failing(self):
        self.threads()
        self.fx["pr"]["view"]["statusCheckRollup"] = [check_run(EXPECTED[0], "FAILURE"), *map(check_run, EXPECTED[1:])]
        self.key = patrol.make_key("pr-check", 5, EXPECTED[0], SHA["feature/x"])

    def test_CIの失敗を直す(self):
        self.failing()
        git(self.tree, "switch", "-q", "--detach")  # スキルは、ブランチを作らずに直す
        self.fx["next_checks"] = self.fx["pr"]["view"]["statusCheckRollup"]  # 1回目は直らない
        self.commit(self.key)
        self.apply("fix")
        self.assertEqual(self.state(), None)
        self.key = self.key.replace(SHA["feature/x"], self.fx["pr"]["view"]["headRefOid"])
        self.assertEqual(self.state(), ("open", ["fix", "hold"]))
        self.fx["next_checks"] = [check_run(name) for name in EXPECTED]
        self.commit(self.key)
        self.apply("fix")
        self.assertEqual([i["kind"] for i in self.items(self.fx, fake=github)], ["auto-review-stale"])

    def test_CIの失敗を保留する(self):
        self.failing()
        self.draft()  # 会話のコメントはレビューに入らないので、書きかけのレビューがあっても書く
        self.apply("hold")
        self.assertEqual((self.state(), self.fx["writes"]), (("hold", []), ["comment"]))

    def test_再レビューを依頼する(self):
        self.commit(self.key)
        self.apply("fix")
        head = git(self.tree, "rev-parse", "HEAD")
        self.key = patrol.make_key("review-stale", 5, head)
        self.assertEqual(self.state(), ("open", ["request-review"]))
        other = json.dumps({**pr_comment("maintainer", "違う本文"), "html_url": "x"})
        self.assertIn("依頼を読み戻せない", self.apply(
            "request-review", code=1, fake=lambda args, fx: (0, other, "") if "POST" in args else github(args, fx)))
        self.apply("request-review")
        self.assertEqual(self.state(), ("requested", []))
        self.assertEqual([c["body"] for c in self.fx["pr"]["comments"][0]], [REQUEST % head])
        self.apply("request-review", code=3)
        self.assertEqual(self.fx["writes"], ["comment"])


class 拒否(書き込み):
    def test_読んだ後に状況が変わった(self):
        self.commit(self.key)
        self.assertEqual(self.state(), ("open", ["fix", "hold", "noop", "wontfix"]))
        proc = fake_proc("proc-apply", {"200": self.tree})
        self.refused("fix", "できる操作は []", environ={"BLOCK_DESTRUCTIVE_PROC_ROOT": proc})
        self.comments.append(review_comment(2, "maintainer", "待って"))
        for op in ("fix", "noop"):
            self.refused(op, "もう無い")
        self.comments.pop()
        self.threads(review_thread(review_comment(1, CODEX), closed_by="maintainer"))
        for op in ("fix", "noop"):
            self.refused(op, "done")
        self.threads(review_thread(review_comment(1, CODEX)))
        self.fx["pr"]["view"]["state"] = "MERGED"
        self.refused("noop", "もう無い")

    def test_detachedの修正用のワークツリーを別のセッションが使っている(self):
        git(self.tree, "checkout", "-q", "--detach")
        self.commit(self.key)
        (self.tree / "docs").mkdir()
        proc = fake_proc("proc-detached", {"200": self.tree / "docs"})
        self.refused("fix", "修正用のワークツリーを使えない", environ={"BLOCK_DESTRUCTIVE_PROC_ROOT": proc})
        self.apply("fix")

    def test_巡回のワークツリーが一覧に無い(self):
        with mock.patch.object(patrol, "worktrees", lambda: {str(REPO): None}):
            self.refused("noop", "一覧に無い")

    def test_別の巡回が修正用のワークツリーへ移っている(self):
        fix = Path(f"{PATROL}-pr9")
        git(REPO, "worktree", "add", "-q", "--detach", str(fix), "main")
        self.addCleanup(git, REPO, "worktree", "remove", "--force", str(fix))
        environ = {"BLOCK_DESTRUCTIVE_PROC_ROOT": fake_proc("proc-fixing", {"200": fix})}
        code, out, err = collect(self.fx, environ=environ)
        self.assertEqual((code, out), (1, ""))
        self.assertIn("巡回のワークツリーを使えない", err)
        self.refused("noop", "巡回のワークツリーを使えない", environ=environ)

    def test_巡回のワークツリーを別のセッションが使っている(self):
        (PATROL / "docs").mkdir()
        self.commit(self.key)
        for name, environ in (("使われている", fake_proc("proc-patrol", {"200": PATROL / "docs"})), ("判定できない", str(WORK / "無い"))):
            with self.subTest(name):
                environ = {"BLOCK_DESTRUCTIVE_PROC_ROOT": environ}
                code, out, err = collect(self.fx, environ=environ)
                self.assertEqual((code, out), (1, ""))
                self.assertIn("巡回のワークツリーを使えない", err)
                self.assertEqual(patrol_main(["check"], self.fx, environ=environ)[0], 1)
                for op in ("fix", "noop"):
                    self.refused(op, "巡回のワークツリーを使えない", environ=environ)

    def test_自分のセッションは別のセッションと数えない(self):
        proc = Path(fake_proc("proc-own", {"90": REPO, "200": PATROL, "201": PATROL}))
        (proc / "90/cmdline").write_text("claude\0")
        for pid, parent in (("100", "90"), ("200", "90"), ("201", "200")):  # 同じ claude の、別の枝の子と孫
            (proc / pid / "stat").write_text(f"{pid} (x) S {parent} " + "0 " * 30)
        self.apply("noop", environ={"BLOCK_DESTRUCTIVE_PROC_ROOT": str(proc)})
        self.assertEqual(self.state(), ("done", []))

    def test_メインの作業ツリーからは読むだけ(self):
        environ = {"BLOCK_DESTRUCTIVE_PROC_ROOT": fake_proc("proc-main", {"200": REPO})}
        self.assertEqual(self.items(self.fx, environ=environ, root=REPO)[0]["state"], "open")
        self.refused("noop", "メインの作業ツリーからは書かない", root=REPO)
        self.assertEqual([patrol_main(["check"], self.fx, root=root)[0] for root in (REPO, PATROL)], [1, 0])

    def test_PRのpushが上限に達した(self):
        for _ in range(5):
            self.commit(patrol.make_key("pr-check", 5, "other", OLD))
        git(self.tree, "push", "-q", "origin", self.branch)
        self.commit(self.key)
        self.refused("fix", "できる操作は ['hold', 'noop', 'wontfix']")

    def test_許されない操作と使い方の誤り(self):
        for op in ("fixed", "reopen", "request-review"):
            self.refused(op, "できる操作は")
        self.refused("merge", "invalid choice", code=2)
        for key in ("thread:", "thread::", "thread:T:", "thread::C", "pr-check:0:x:y", "pr-check:x:y:z", "issue:1:2", f"{self.key} x"):
            self.refused("noop", "キーの形ではない", code=2, key=key)
        for argv in (["--op", "fix"], ["--op", "noop"], ["--op", "reopen", "--worktree", "."], ["--op", "reopen", "--body-file", "x"],
                     ["--op", "noop", "--body-file", str(WORK / "無い")]):
            self.assertEqual(patrol_main(["apply", "--key", self.key, *argv], self.fx, fake=github)[0], 2, argv)
        self.assertEqual(self.fx["writes"], [])

    def test_書けない本文(self):
        for body, reason in (
                ("", "空"), (" \n", "空"), (ai(), "巡回の印"), ("```\n<!--github-patrol x -->\n```", "巡回の印"),
                ("@codex review", "メンション"), ("見て @CodeRabbitAI", "メンション"), ("`@chatgpt-codex-connector`", "メンション"),
                ("```\n閉じていない", "読み戻せない"), ("- ```\n  箇条書きの行で始まる\n  ```", "読み戻せない")):
            with self.subTest(body):
                self.refused("noop", reason, code=2, body=body)

    def test_pushできないコミット(self):
        base = SHA["feature/x"]
        other = thread_key("PRRC_9")
        self.refused("fix", "未 push のコミットが無い")
        for commits in ([[other]], [[]], [[self.key], []], [[other], [self.key]], [[self.key, other]]):
            with self.subTest(commits):
                git(self.tree, "reset", "-q", "--hard", base)
                for keys in commits:
                    self.commit(*keys)
                self.refused("fix", "だけを持たない")
        git(self.tree, "reset", "-q", "--hard", base)
        self.commit(self.key)
        (self.tree / "残り.txt").write_text("x")
        self.refused("fix", "未コミット")
        (self.tree / "残り.txt").unlink()
        git(self.tree, "reset", "-q", "--hard", "main")
        self.commit(self.key)
        self.refused("fix", "続きではない")

    def test_書きかけのレビューがあるPRには返信しない(self):
        self.draft()
        for op in ("hold", "hold", "noop", "wontfix"):
            self.refused(op, "書きかけのレビュー")
        self.assertEqual(self.state()[0], "open")
        self.commit(self.key)
        self.apply("fix")
        for _ in range(2):
            self.refused("fixed", "書きかけのレビュー")

    def test_書きかけのレビューの数を読めない(self):
        for count in (None, "0", False):
            self.fx["pr"]["drafts"]["repository"]["pullRequest"]["reviews"]["totalCount"] = count
            self.refused("noop", "数を読めない", code=1)

    def test_このリポジトリのワークツリーでない場所(self):
        clone = WORK / "clone"
        git(WORK, "clone", "-q", "--branch", self.branch, "o/r.git", str(clone))
        self.commit(self.key, tree=clone)
        (self.tree / "docs").mkdir()
        ran, real = [], patrol.run
        with mock.patch.object(patrol, "run", lambda cmd: ran.append(cmd) or real(cmd)):
            for path in (clone, self.tree / "docs", WORK / "無い"):
                self.refused("fix", "ワークツリーではない", worktree=path)
        self.assertTrue(ran)
        self.assertEqual([cmd for cmd in ran if "-C" in cmd], [])  # 相手の場所では git を動かさない

    def test_pushの向き先が別のリポジトリ(self):
        self.commit(self.key)
        git(REPO, "config", "--unset", f"url.{ORIGIN}.pushInsteadOf")  # 手元の設定から守るためのもの。ここでは外して試す
        self.addCleanup(git, REPO, "config", f"url.{ORIGIN}.pushInsteadOf", ORIGIN)
        git(WORK, "init", "-q", "--bare", "o/other.git")
        other = "git@github.com:o/other.git"
        for name, value in (("remote.origin.pushurl", other), ("remote.origin.pushurl", str(WORK / "o/other.git")),
                            (f"url.{other}.pushInsteadOf", ORIGIN)):
            with self.subTest(name, value=value):
                git(REPO, "config", name, value)
                try:
                    self.refused("fix", "向き先")
                finally:
                    git(REPO, "config", "--unset", name)
        git(REPO, "config", "remote.origin.pushurl", ORIGIN)
        self.addCleanup(git, REPO, "config", "--unset-all", "remote.origin.pushurl")
        git(REPO, "config", "--add", "remote.origin.pushurl", other)  # 2つ目だけが違う
        self.refused("fix", "向き先")
        self.assertEqual(git(WORK / "o/other.git", "for-each-ref"), "")

    def test_mainへはpushしない(self):
        self.fx["pr"]["view"].update(headRefName="main", baseRefName="feature/capped")
        git(self.tree, "reset", "-q", "--hard", "main")
        self.commit(self.key)
        self.refused("fix", "main へは push しない")

    def test_途中で進んだブランチを上書きしない(self):
        self.commit(self.key)
        moved = git(REPO, "commit-tree", "-p", SHA["feature/x"], "-m", "人の変更", "main^{tree}")
        git(REPO, "push", "-q", "origin", f"{moved}:refs/heads/moved")
        for when, code, reason in (("headRefOid", 3, "できる操作は []"), ("reviewThreads", 1, "git push")):  # PR の応答の直後、確かめた後
            def fake(args, fx):
                answer = github(args, fx)
                if when in str(args):
                    git(WORK / "o/r.git", "update-ref", f"refs/heads/{self.branch}", moved)
                return answer

            with self.subTest(when):
                git(WORK / "o/r.git", "update-ref", f"refs/heads/{self.branch}", SHA["feature/x"])
                self.assertIn(reason, self.apply("fix", code=code, fake=fake))
                self.assertIn(f"refs/heads/{self.branch} {moved}", self.remote())


class 中断(書き込み):
    def test_返信の後に閉じられない(self):
        unchanged = json.dumps({"data": {"resolveReviewThread": {"thread": {"isResolved": False}}}})
        for answer in ((1, "", "gh: Server Error (HTTP 502)"), (0, unchanged, "")):
            self.threads(review_thread(review_comment(1, CODEX)))
            self.apply("noop", code=1, fake=lambda a, fx: answer if "resolveReviewThread" in str(a) else github(a, fx))
            self.assertEqual(self.state(), ("replied", []))

    def test_確かめた後に書き始めたレビューに返信が入る(self):
        def fake(args, fx):
            answer = github(args, fx)
            if "reviews(states: PENDING)" in str(args):
                self.draft()
            return answer

        self.apply("noop", code=1, fake=fake)
        self.assertEqual(self.state()[0], "open")  # 下書きの中の返信は読まない
        for _ in range(2):  # 次の巡回からは書かない
            self.apply("noop", code=3)
        self.assertEqual(self.fx["writes"], ["addPullRequestReviewThreadReply"])

    def test_書いた物を読み戻せない(self):
        self.fx["permissions"]["maintainer"] = "read"  # 書いたアカウントに、印を認める権限が無い
        self.apply("noop", code=1)
        self.assertEqual(self.fx["writes"], ["addPullRequestReviewThreadReply"])

    def test_pushしたコミットがブランチに残っていない(self):
        self.commit(self.key)
        git(WORK / "o/r.git", "config", "core.hooksPath", str(WORK / "o/r.git/hooks"))  # 手元の全体の設定に左右されない
        hook = WORK / "o/r.git/hooks/post-receive"  # push の直後に、別の人がブランチを戻した
        hook.parent.mkdir(exist_ok=True)
        hook.write_text(f"#!/bin/sh\ngit update-ref refs/heads/{self.branch} {SHA['feature/x']}\n")
        hook.chmod(0o755)
        self.addCleanup(hook.unlink)
        self.assertIn("書いた後の確かめ", self.apply("fix", code=1))
        self.assertEqual(self.state()[0], "open")


if __name__ == "__main__":
    unittest.main()

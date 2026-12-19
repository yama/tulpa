"""巡回の定義を、起こりうる出来事の列を総当たりして確かめる。"""

from __future__ import annotations

import itertools
import sys
import unittest
from dataclasses import replace
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import github_patrol_rules as rules  # noqa: E402
from github_patrol_rules import AI, BOT, CAPPED, END, FULL, HOLD, MAINTAINER, OTHER, REPORT_ONLY, Comment, Thread  # noqa: E402

DEPTH = 6
OUTSIDE = ["maintainer:comment", "maintainer:close", "maintainer:reopen",
           "bot:comment", "bot:close", "bot:reopen", "other:comment", "other:close"]


def add(thread, role, mark=None):
    return replace(thread, comments=thread.comments + (Comment(str(len(thread.comments)), role, mark),))


def patrol(thread, op):
    """巡回の書き込み。返信と resolve は1つの操作。"""
    key = rules.origin(thread).id
    if op == "reopen":
        return replace(thread, closed_by=None)
    if op == "fix":
        return replace(thread, fixed_origins=thread.fixed_origins | {key})
    replied = add(thread, AI, (key, op))
    return replied if op == HOLD else replace(replied, closed_by=MAINTAINER)


def outside(thread, event):
    """巡回の外で起きること。起こりえなければ None。"""
    role, act = event.split(":")
    if act == "comment":
        return add(thread, role)
    if act == "close":
        return replace(thread, closed_by=role) if thread.closed_by is None else None
    return replace(thread, closed_by=None) if thread.closed_by else None


def reachable():
    """始まりの4通りから、DEPTH 回までの出来事で届くスレッドと、そこへの列。"""
    seen = {Thread((Comment("0", role),)): () for role in (MAINTAINER, BOT, OTHER, AI)}
    frontier = list(seen)
    for _ in range(DEPTH):
        following = []
        for thread in frontier:
            steps = [(event, outside(thread, event)) for event in OUTSIDE]
            for op in rules.thread_ops(thread, FULL):
                steps.append((f"patrol:{op}", patrol(thread, op)))
                if op in END:  # 返信の後、resolve の前に止まる
                    steps.append((f"patrol:{op}（中断）", add(thread, AI, (rules.origin(thread).id, op))))
            for name, after in steps:
                if after is not None and after not in seen:
                    seen[after] = seen[thread] + (name,)
                    following.append(after)
        frontier = following
    return seen


class スレッドの定義(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.threads = reachable()

    def test_総当たりが空振りしていない(self):
        states = {rules.thread_state(t) for t in self.threads}
        self.assertEqual(states, {"done", "external", "closed", "hold", "replied", "pushed", "open"})

    def test_操作の後は決めた状態になる(self):
        after = {"reopen": {"open", "pushed", "hold"}, "fix": {"pushed"}, HOLD: {HOLD}, **{op: {"done"} for op in END}}
        for thread, path in self.threads.items():
            for op in rules.thread_ops(thread, FULL):
                self.assertIn(rules.thread_state(patrol(thread, op)), after[op], (path, op))

    def test_状態ごとの操作(self):
        expected = {"open": {"fix", "noop", "hold"}, "pushed": {"fixed"}, "closed": {"reopen"},
                    "hold": set(), "replied": set(), "done": set(), "external": set()}
        for thread, path in self.threads.items():
            state = rules.thread_state(thread)
            refuse = {"wontfix"} if state == "open" and rules.origin(thread).role == BOT else set()
            self.assertEqual(rules.thread_ops(thread, FULL), expected[state] | refuse, path)

    def test_メンテナとレビューボットのほかが始めたスレッドには何もしない(self):
        for thread, path in self.threads.items():
            if rules.origin(thread).role not in (MAINTAINER, BOT):
                self.assertEqual(rules.thread_state(thread), "done" if thread.closed_by else "external", path)
                self.assertEqual(rules.thread_ops(thread, FULL), set(), path)

    def test_同じ起点の印は最後のものを読む(self):
        for marks, state in (((HOLD, "noop"), "replied"), (("noop", HOLD), "hold")):
            comments = [Comment("0", BOT)] + [Comment(str(i), AI, ("0", m)) for i, m in enumerate(marks, 1)]
            self.assertEqual(rules.thread_state(Thread(tuple(comments))), state)

    def test_人が閉じたスレッドは開き直さない(self):
        for thread, path in self.threads.items():
            marks = [c.mark[1] for c in thread.comments if c.mark]
            if thread.closed_by == MAINTAINER and (not marks or marks[-1] == HOLD):
                self.assertEqual(rules.thread_state(thread), "done", path)

    def test_返信の後に開いているスレッドは閉じ直さない(self):
        for thread, path in self.threads.items():
            if rules.thread_state(thread) == "replied":
                self.assertEqual(rules.thread_ops(thread, FULL), set(), path)

    def test_人の判断待ちを閉じられるのはメンテナだけ(self):
        for thread, path in self.threads.items():
            if rules.thread_state(thread) == "hold":
                self.assertEqual(rules.thread_ops(thread, FULL), set(), path)
                for role in (BOT, OTHER):
                    closed = replace(thread, closed_by=role)
                    self.assertEqual(rules.thread_ops(closed, FULL), {"reopen"}, path)
                    self.assertEqual(rules.thread_state(patrol(closed, "reopen")), "hold", path)

    def test_開いたスレッドへのメンテナの書き足しは必ず仕分けに戻る(self):
        for thread, path in self.threads.items():
            if thread.closed_by is None:
                after = add(thread, MAINTAINER)
                self.assertEqual(rules.thread_state(after), "open", path)
                self.assertNotIn("wontfix", rules.thread_ops(after, FULL), path)

    def test_巡回が閉じたスレッドへのメンテナの書き足しは開き直す(self):
        for thread, path in self.threads.items():
            for op in rules.thread_ops(thread, FULL) & END:
                after = add(patrol(thread, op), MAINTAINER)
                self.assertEqual(rules.thread_ops(after, FULL), {"reopen"}, path)

    def test_ボットと権限の無い人の書き足しは何も変えない(self):
        for thread, path in self.threads.items():
            for role in (BOT, OTHER):
                after = add(thread, role)
                self.assertEqual(rules.thread_state(after), rules.thread_state(thread), path)
                self.assertEqual(rules.thread_ops(after, FULL), rules.thread_ops(thread, FULL), path)

    def test_信じない人が閉じたら_取り下げと対応済みのほかは開き直す(self):
        for thread, path in self.threads.items():
            start = rules.origin(thread)
            if thread.closed_by or start.role not in (MAINTAINER, BOT):
                continue
            results = [c.mark[1] for c in thread.comments if c.mark and c.mark[0] == start.id]
            answered = bool(results) and results[-1] in END
            for role in (BOT, OTHER):
                withdrawn = role == BOT and start.role == BOT and not results  # ボットが自分の指摘を取り下げた
                closed = replace(thread, closed_by=role)
                self.assertEqual(rules.thread_state(closed), "done" if answered or withdrawn else "closed", path)
                self.assertEqual(rules.thread_ops(closed, FULL), set() if answered or withdrawn else {"reopen"}, path)

    def test_人が何もしなければ書き込みは止まる(self):
        def longest(thread):
            return max((1 + longest(patrol(thread, op)) for op in rules.thread_ops(thread, FULL)), default=0)

        for thread, path in self.threads.items():
            self.assertLessEqual(longest(thread), 3, path)  # 開き直す・直す・返信する

    def test_PRの条件は操作を狭めるだけ(self):
        for thread, path in self.threads.items():
            full = rules.thread_ops(thread, FULL)
            self.assertEqual(rules.thread_ops(thread, CAPPED), full - {"fix"}, path)
            self.assertEqual(rules.thread_ops(thread, REPORT_ONLY), set(), path)
            self.assertEqual(rules.thread_ops(thread, "知らない条件"), set(), path)

    def test_知らない書き手とコメントの無いスレッドは断る(self):
        for thread in (Thread(()), Thread((Comment("0", "知らない分類"),))):
            with self.assertRaises(ValueError):
                rules.thread_state(thread)


class 書き手の分類(unittest.TestCase):
    def test_GitHubが返す形ごとの分類(self):
        cases = [
            # 型, 名前, 権限, AI の印, 分類
            ("Bot", "coderabbitai", None, False, BOT),  # GraphQL の author
            ("User", "coderabbitai[bot]", "none", False, BOT),  # GraphQL の resolvedBy
            ("Bot", "chatgpt-codex-connector[bot]", None, False, BOT),  # REST の user
            ("User", "coderabbitai", "read", False, OTHER),  # 同じ名前のユーザー
            ("Bot", "github-actions", None, False, OTHER),
            ("User", "dependabot[bot]", "write", False, OTHER),
            ("User", "someone", "admin", False, MAINTAINER),
            ("User", "someone", "write", True, AI),
            ("User", "someone", "read", True, OTHER),  # 印を真似た外部の人
            ("User", "someone", None, False, OTHER),  # 権限の問い合わせが 404
            (None, None, None, False, OTHER),  # 削除されたアカウント
            ("Organization", "someone", "admin", False, OTHER),
        ]
        for typename, login, permission, ai_text, expected in cases:
            with self.subTest(typename=typename, login=login, permission=permission):
                actual = rules.role(typename=typename, login=login, permission=permission, ai_text=ai_text)
                self.assertEqual(actual, expected)


class チェックと自動レビューの定義(unittest.TestCase):
    def test_チェックを直すのは上限まで(self):
        for held, fixes, conflicting in itertools.product((False, True), range(4), (False, True)):
            state = rules.check_state(held=held, fixes=fixes, conflicting=conflicting)
            can_fix = not held and fixes < rules.MAX_FIXES_PER_CHECK and not conflicting
            self.assertEqual(rules.check_ops(state, FULL), {"fix", "hold"} if can_fix else set())
            self.assertEqual(rules.check_ops(state, CAPPED), {"hold"} if can_fix else set())
            self.assertEqual(rules.check_ops(state, REPORT_ONLY), set())

    def test_再レビューの依頼は巡回がpushしたheadに1回だけ(self):
        for requested, patrol_head, enabled in itertools.product((False, True), repeat=3):
            for gate in (FULL, CAPPED, REPORT_ONLY):
                state = rules.stale_review_state(requested=requested)
                ops = rules.stale_review_ops(state, head_is_patrol=patrol_head, request_enabled=enabled, gate=gate)
                expected = not requested and patrol_head and enabled and gate != REPORT_ONLY
                self.assertEqual(ops, {"request-review"} if expected else set())

    def test_保留と依頼は繰り返さない(self):
        held = rules.check_state(held=True, fixes=0, conflicting=False)
        self.assertEqual(rules.check_ops(held, FULL), set())
        requested = rules.stale_review_state(requested=True)
        self.assertEqual(rules.stale_review_ops(requested, head_is_patrol=True, request_enabled=True, gate=FULL), set())

    def test_PRの上限に達したら修正を止める(self):
        limit = rules.MAX_FIXES_PER_PR
        self.assertEqual(rules.pr_gate(report_only=False, fixes=limit - 1), FULL)
        self.assertEqual(rules.pr_gate(report_only=False, fixes=limit), CAPPED)
        self.assertEqual(rules.pr_gate(report_only=True, fixes=0), REPORT_ONLY)


if __name__ == "__main__":
    unittest.main()

"""GitHub の巡回（ExecPlan 012）の、状態と許される操作の定義。

この定義の正本はこのファイル。ExecPlan と SKILL.md は規則を書き写さず、ここを指す。
GitHub は読まない。読んだ事実を受け取り、状態と操作を返すだけの関数を置く。
"""

from __future__ import annotations

from dataclasses import dataclass

# 書き手の分類。MAINTAINER と AI は、write 以上の権限を持つアカウント（AI は本文が AI の印で始まるもの）
MAINTAINER, AI, BOT, OTHER = "maintainer", "ai", "bot", "other"
ROLES = {MAINTAINER, AI, BOT, OTHER}
REVIEW_BOTS = {"chatgpt-codex-connector", "coderabbitai"}
WRITE_PERMISSIONS = {"admin", "maintain", "write"}

# 巡回の印の結果。END は対応の終わり、HOLD は人の判断待ち
END = {"fixed", "wontfix", "noop"}
HOLD = "hold"

# PR の条件。REPORT_ONLY は書き込まない。CAPPED は新しい修正を push しない
REPORT_ONLY, CAPPED, FULL = "report-only", "capped", "full"

# 操作の後になるはずの状態。apply が書いた後に確かめる。push を見たボットがすぐ閉じると、fix の後は done になる。
# チェックの fix は head が変わるので、項目が消える
THREAD_AFTER = {"reopen": {"open", "pushed", "hold"}, "fix": {"pushed", "done"}, "hold": {"hold"},
                "fixed": {"done"}, "wontfix": {"done"}, "noop": {"done"}}
CHECK_AFTER = {"fix": set(), "hold": {"hold"}}
STALE_REVIEW_AFTER = {"request-review": {"requested"}}

MAX_FIXES_PER_PR = 5
MAX_FIXES_PER_CHECK = 2


@dataclass(frozen=True)
class Comment:
    id: str
    role: str
    mark: tuple[str, str] | None = None  # (起点のコメントの id, 結果)。権限のある書き手のものだけを渡す


@dataclass(frozen=True)
class Thread:
    comments: tuple[Comment, ...]
    closed_by: str | None = None  # 閉じていなければ None。閉じた人の分類（AI とメンテナは見分けられないので MAINTAINER）
    fixed_origins: frozenset[str] = frozenset()  # Patrol-Item のコミットが指す起点


def role(*, typename: str | None, login: str | None, permission: str | None, ai_text: bool = False) -> str:
    """書いた人・閉じた人の分類。permission は、ボットでないユーザーのリポジトリの権限。

    ボットの返り方は場所で違う。GraphQL の author は型が Bot で名前だけ、resolvedBy は型が User で
    名前の末尾に [bot] が付く。GitHub のユーザー名に角括弧は使えないので、[bot] は偽れない。
    """
    if not login:
        return OTHER
    name = login.removesuffix("[bot]")
    if typename == "Bot" or name != login:
        return BOT if name in REVIEW_BOTS else OTHER
    if typename != "User" or permission not in WRITE_PERMISSIONS:
        return OTHER
    return AI if ai_text else MAINTAINER


def pr_gate(*, report_only: bool, fixes: int) -> str:
    if report_only:
        return REPORT_ONLY
    return CAPPED if fixes >= MAX_FIXES_PER_PR else FULL


def origin(thread: Thread) -> Comment:
    """対応を求めるもと。メンテナの最後のコメント。無ければ、スレッドを始めたコメント。

    ボットの後書きは数えない（人の指示を上書きせず、AI との往復も始まらない）。
    """
    if not thread.comments or any(c.role not in ROLES for c in thread.comments):
        raise ValueError("コメントが無いか、知らない書き手の分類がある")
    maintainers = [c for c in thread.comments if c.role == MAINTAINER]
    return maintainers[-1] if maintainers else thread.comments[0]


def thread_state(thread: Thread) -> str:
    start = origin(thread)
    marks = [c.mark for c in thread.comments if c.mark]
    current = [result for key, result in marks if key == start.id]
    result = current[-1] if current else None
    if start.role not in (MAINTAINER, BOT):
        return "done" if thread.closed_by else "external"
    if thread.closed_by:
        return "done" if _closing_is_valid(thread, start, marks, result) else "closed"
    if result == HOLD:
        return "hold"
    if result in END:
        return "replied"  # 途中で止まったのか、人が開き直したのか見分けられない
    return "pushed" if start.id in thread.fixed_origins else "open"


def _closing_is_valid(thread: Thread, start: Comment, marks: list, result: str | None) -> bool:
    if result in END:
        return True
    if thread.closed_by == MAINTAINER:
        # 巡回が閉じたスレッドにメンテナが書き足したものは、閉じたことにしない。
        # 最後の印が終わりの印でなければ、閉じたのは人
        return not marks or marks[-1][1] == HOLD
    # ボットが閉じてよいのは、ボットが始めて、人の判断を待っていないスレッドだけ（取り下げ）
    return thread.closed_by == BOT and start.role == BOT and result is None


def thread_ops(thread: Thread, gate: str) -> set[str]:
    ops = {"closed": {"reopen"}, "pushed": {"fixed"}, "open": {"fix", "noop", "hold"}}.get(thread_state(thread), set())
    if "noop" in ops and origin(thread).role == BOT:
        ops = ops | {"wontfix"}  # メンテナの指摘を、AI が断って閉じない
    return _limit(ops, gate)


def check_state(*, held: bool, fixes: int, conflicting: bool) -> str:
    """head で成功していないチェック1つ。held は、この head に保留の印があること。fixes は同じチェックを直したコミットの数。"""
    if held:
        return "hold"
    if fixes >= MAX_FIXES_PER_CHECK:
        return "exhausted"
    return "conflicting" if conflicting else "open"


def check_ops(state: str, gate: str) -> set[str]:
    return _limit({"fix", "hold"} if state == "open" else set(), gate)


def stale_review_state(*, requested: bool) -> str:
    """Codex のレビューが追い付いていない head 1つ。requested は、この head に依頼の印があること。"""
    return "requested" if requested else "open"


def stale_review_ops(state: str, *, head_is_patrol: bool, request_enabled: bool, gate: str) -> set[str]:
    """依頼は head ごとに1回で、巡回が push した head にだけ行う。"""
    allowed = state == "open" and head_is_patrol and request_enabled
    return _limit({"request-review"} if allowed else set(), gate)


def _limit(ops: set[str], gate: str) -> set[str]:
    if gate == FULL:
        return set(ops)
    if gate == CAPPED:
        return ops - {"fix"}
    return set()

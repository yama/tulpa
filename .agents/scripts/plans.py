#!/usr/bin/env python3
"""ExecPlan（.agents/plans/plan-NNN-name.md）の書式検査と状態の集計。

書式の正本は .agents/PLANS.md。この検査はその写しで、食い違ったら PLANS.md を正とする。
各規則には PLANS.md の節に対応する識別子（RULE_*）を付け、エラーに表示する。

サブコマンド:
  lint    全 ExecPlan の書式・依存関係・Milestone と、todo の ExecPlan の大きさ・直しの回数を検査する
          （エラーがあれば終了コード 1。todo の ExecPlan があるのに Git の履歴で回数を数えられなければ 2）
  status  ExecPlan ごとの状態を表で出す（--json・--milestone・--ref）
  ready   着手できる ExecPlan を出す（既定で origin/main 上のファイルを読む。--exclude-in-flight で open PR のあるものも除く）
  graph   Depends On からの依存関係を出す

標準ライブラリだけを使う（python3 3.10 以上）。読み取りだけで、ファイルを書き換えない。
--exclude-in-flight だけは GitHub CLI（gh）で open PR を読む（テストでは環境変数 PLANS_GH_PR_LIST_FIXTURE の
ファイルを gh の出力の代わりに読む）。
"""

from __future__ import annotations

import argparse
import datetime
import json
import re
import subprocess
import sys
import unicodedata
from dataclasses import dataclass, field
from pathlib import Path

PLANS_DIR = ".agents/plans"
ROADMAP = "docs/architecture/mvp-implementation-roadmap.md"

# 規則の識別子。値は PLANS.md の節名（エラーから仕様へ辿るため）
RULE_FILENAME = "PLANS.md「ExecPlanの保存場所」"
RULE_HEADER = "PLANS.md「冒頭の状態行」"
RULE_LEGACY = "PLANS.md「書式導入前に完了した ExecPlan」"
RULE_SECTIONS = "PLANS.md「本文に必ず置く節」"
RULE_PROGRESS = "PLANS.md「Progress の書式」"
RULE_ACCEPTANCE = "PLANS.md「受け入れ条件に単位を結ぶ」"
RULE_PR_SPLIT = "PLANS.md「PR の分け方」"
RULE_DEPENDS = "PLANS.md「冒頭の状態行」Depends On"
RULE_MILESTONE = "PLANS.md「冒頭の状態行」Milestone"
RULE_STRENGTH = "PLANS.md「レビュー強度」"
RULE_DRIFT = "PLANS.md「更新のタイミング」"

# 下書き（Status: todo）の上限。指摘のたびに文を継ぎ足す迷走を止める。着手後は記録が増えるので当てない
TODO_MAX_BYTES = 40_000  # ファイルの大きさ（バイト）
TODO_MAX_REVISIONS = 4  # 直しのコミットの数。数え方は count_revisions
REVISION_BASE_REF = "origin/main"  # この参照に無いコミットを数える
# 了承の記録と同期で変わる状態行。これだけを変えるコミットは中身の直しではないので数えない
STATE_RECORD_KEYS = ("Status", "Approved", "Next Actor", "GitHub")

# 了承の範囲（PLANS.md「了承の効力」）の外にあるもの。作業中に変わってよいのは状態行のこの3項目の値と、記録の節の本文だけ。
# approval_view がこれらを除いた残りを返し、merge-pr.sh が origin/main と head で1文字でも違えば人のマージにする
APPROVAL_FREE_KEYS = ("Status", "Next Actor", "GitHub")
RECORD_SECTIONS = ("Progress", "Surprises & Discoveries", "Decision Log", "Outcomes & Retrospective")
# 重要の ExecPlan の Scope・Excluded は、バッククォートで囲んだパスを `・` で並べた列だけ（Excluded は `なし` も可）。
# 機械が読む値に散文を混ぜない（除く理由などは `## Scope Boundary` に書く）
PATH_LIST_RE = re.compile(r"^`[^`\s]+`(?:・`[^`\s]+`)*$")
# 行の区切りに見える制御文字と Unicode の行区切り（タブ・改行・復帰は除く）。読み手ごとに行の数え方が変わるので、どの ExecPlan にも置かない
INVISIBLE_BREAK_RE = re.compile("[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\x85\u2028\u2029]")
# やめた単位（PLANS.md「Progress の書式」: `- [x] U<n>: （日時）やめた。理由: …`）
CANCELLED_RE = re.compile(r"^（[^）]*）\s*やめた")

# --exclude-in-flight で open PR を取る上限。取得件数がこれに達したら、取りこぼしの恐れがあるので止める
GH_PR_LIMIT = 1000
GH_FIXTURE_ENV = "PLANS_GH_PR_LIST_FIXTURE"
GH_TIMEOUT_SECONDS = 120
IN_FLIGHT_BRANCH_RE = re.compile(r"^plan/(\d{3})-")
# origin の URL から GitHub の owner/name を求める（scripts/merge-pr.sh の ORIGIN_URL と同じ形）
ORIGIN_URL_RE = re.compile(r"(?:https://github\.com/|ssh://git@github\.com/|git@github\.com:)"
                           r"([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?")
RULE_STATE = "PLANS.md「許される組」"
APPROVAL_WAIT = "human — 着手の了承"
# PLANS.md「状態の表」の「許される組」。(Status, Approved の種類, Next Actor の種類)
ALLOWED_STATES = {
    ("todo", "未", "approval"): "了承待ち",
    ("todo", "date", "AI"): "了承済み",
    ("todo", "date", "human"): "了承済み・着手前の人の作業待ち",
    ("in_progress", "date", "AI"): "作業中",
    ("paused", "date", "AI"): "AI が再開してよい中断",
    ("paused", "date", "human"): "人の判断・作業待ち",
    ("done", "date", "なし"): "完了",
}

HEADER_KEYS = [
    "Status",
    "Autonomy Level",
    "Scope",
    "Excluded",
    "レビュー強度",
    "Milestone",
    "Depends On",
    "Approved",
    "Next Actor",
    "GitHub",
]
STATUSES = ("todo", "in_progress", "paused", "done")
REQUIRED_SECTIONS = [
    "Purpose / Big Picture",
    "Source Documents",
    "Scope Boundary",
    "Open Questions Check",
    "Terminology Check",
    "Design Priority",
    "Autonomy and Stop Conditions",
    "Quality Gates and Review",
    "Progress",
    "Surprises & Discoveries",
    "Decision Log",
    "Outcomes & Retrospective",
    "Context and Orientation",
    "Plan of Work",
    "Concrete Steps",
    "Validation and Acceptance",
    "Idempotence and Recovery",
    "Artifacts and Notes",
    "Interfaces and Dependencies",
]
# 書式（状態行・必須節・U<n>）を導入する前に完了した ExecPlan。PLANS.md「書式導入前に完了した ExecPlan」
LEGACY_IDS = ("001", "002")
LEGACY_PLACEHOLDER = "-"

FILENAME_RE = re.compile(r"^plan-(\d{3})-([a-z0-9]+(?:-[a-z0-9]+)*)\.md$")
AUTONOMY_RE = re.compile(r"^[ABC](（.+）)?$")
STRENGTH_RE = re.compile(r"^(標準|重要|厳格) — \S.*$")
MILESTONE_RE = re.compile(r"^M\d+$")
DEPENDS_RE = re.compile(r"^\d{3}(, \d{3})*$")
APPROVED_RE = re.compile(r"^\d{4}-\d{2}-\d{2} \S+$")
NEXT_HUMAN_RE = re.compile(r"^human — (\S.*)$")
GITHUB_RE = re.compile(r"^Issue #(\d+)$")
UNIT_TODO_RE = re.compile(r"^- \[ \] U(\d+): \S")
UNIT_DONE_RE = re.compile(r"^- \[x\] U(\d+): （\d{4}-\d{2}-\d{2} \d{2}:\d{2} JST）\S")
UNIT_ANY_RE = re.compile(r"^- \[[ x]\] U(\d+): (.*)$")
CHECKBOX_LIKE_RE = re.compile(r"\[[ xX]?\]")
UNIT_TIMESTAMP_RE = re.compile(r"^（(\d{4}-\d{2}-\d{2} \d{2}:\d{2}) JST）")
# コードフェンス（CommonMark の fenced code block）。4 字以上の字下げはコードブロックの中身で、フェンスではない。
# 開始は同じ記号 3 字以上（バッククォートの開始は情報文字列にバッククォートを含めない）。
# 終了は開始と同じ記号で開始以上の長さ、後ろは空白だけ（code_block_lines）
FENCE_OPEN_RE = re.compile(r"^ {0,3}(`{3,}(?!.*`)|~{3,})")
FENCE_CLOSE_RE = re.compile(r"^ {0,3}(`{3,}|~{3,})[ \t]*$")
# 中身を必ず書く節（PLANS.md「本文に必ず置く節」）
FILLED_SECTIONS = ["Autonomy and Stop Conditions", "Quality Gates and Review", "Idempotence and Recovery"]
# 直しの回数を数え直す記録（Decision Log の項目）。理由の無いものは数えない
REMAKE_RE = re.compile(r"^- Decision: 作り直し: \S")
ACCEPT_RE = re.compile(r"^- \[U(\d+)\] \S")
PR_SPLIT_RE = re.compile(r"^- PR(\d+): U([1-9]\d*)(?:-U([1-9]\d*))?(?:（.*）)?$")
ROADMAP_MILESTONE_RE = re.compile(r"^## \d+\.\d+ (M\d+)\. ")


@dataclass
class Problem:
    path: str
    line: int
    rule: str
    message: str

    def __str__(self) -> str:
        return f"{self.path}:{self.line}: {self.message} [{self.rule}]"


@dataclass
class Plan:
    path: str
    id: str | None
    title: str
    header: dict[str, str] = field(default_factory=dict)
    header_lines: dict[str, int] = field(default_factory=dict)
    sections: dict[str, int] = field(default_factory=dict)
    units: list[dict] = field(default_factory=list)
    accepted_units: set[str] = field(default_factory=set)
    accepted_lines: dict[str, int] = field(default_factory=dict)
    unlinked_acceptance: list[int] = field(default_factory=list)
    stray_progress: list[tuple[int, str]] = field(default_factory=list)
    unclosed_fence: int | None = None
    extra_header_lines: list[int] = field(default_factory=list)
    filled: dict[str, bool] = field(default_factory=dict)
    pr_split: list[dict] = field(default_factory=list)
    problems: list[Problem] = field(default_factory=list)

    @property
    def num(self) -> int | None:
        return int(self.id) if self.id is not None else None

    @property
    def is_legacy(self) -> bool:
        return self.id in LEGACY_IDS

    @property
    def depends_on(self) -> list[str]:
        value = self.header.get("Depends On", "")
        if not DEPENDS_RE.match(value):
            return []
        return [d.strip() for d in value.split(",")]

    def add(self, line: int, rule: str, message: str) -> None:
        self.problems.append(Problem(self.path, line, rule, message))


class PlansError(Exception):
    """入力を読めない・参照が無いなど、検査を続けられない状態。"""


# ---------------------------------------------------------------------------
# 読み取り
# ---------------------------------------------------------------------------


def section_lines(lines: list[str], sections: dict[str, int], name: str, *, skip_code: bool = False) -> list[tuple[int, str]]:
    """見出し name の直後から次の `## ` 見出しまでの (行番号, 行) を返す。行番号は 1 始まり。

    skip_code=True ならコードフェンス（フェンスの行を含む）の中の行を返さない（コード例を本文として数えない）。
    """
    if name not in sections:
        return []
    start = sections[name]  # 見出しの行番号（1 始まり）
    in_code, _ = code_block_lines(lines)
    out = []
    for idx in range(start, len(lines)):
        line = lines[idx]
        if not in_code[idx] and line.startswith("## "):
            break
        if not (skip_code and in_code[idx]):
            out.append((idx + 1, line))
    return out


def code_block_lines(lines: list[str]) -> tuple[list[bool], int | None]:
    """各行がコードフェンス（フェンスの行を含む）の中かを返す。閉じていないフェンスがあれば、その開始の行番号（1 始まり）も返す。

    フェンスの判定はここだけで行う（見出しの読み取りと section_lines が同じ判定を使う）。
    """
    in_code = []
    opener: str | None = None  # 開いているフェンスの記号の並び（例: "````"）
    opened_at: int | None = None
    for idx, line in enumerate(lines):
        if opener is None:
            m = FENCE_OPEN_RE.match(line)
            if m:
                opener, opened_at = m.group(1), idx + 1
            in_code.append(opener is not None)
            continue
        in_code.append(True)
        m = FENCE_CLOSE_RE.match(line)
        if m and m.group(1)[0] == opener[0] and len(m.group(1)) >= len(opener):
            opener, opened_at = None, None
    return in_code, opened_at


def split_lines(text: str) -> list[str]:
    """行に分ける。CRLF（チェックアウト時の改行の変換）も LF と同じ行として扱う。"""
    return text.replace("\r\n", "\n").split("\n")


def valid_date(text: str, fmt: str) -> bool:
    try:
        datetime.datetime.strptime(text, fmt)
    except ValueError:
        return False
    return True


def parse_plan(path: str, text: str) -> Plan:
    name = Path(path).name
    m = FILENAME_RE.match(name)
    lines = split_lines(text)
    invisible = [i + 1 for i, line in enumerate(lines) if INVISIBLE_BREAK_RE.search(line)]
    title = lines[0][2:].strip() if lines and lines[0].startswith("# ") else ""
    plan = Plan(path=path, id=m.group(1) if m else None, title=title)

    if not m:
        plan.add(1, RULE_FILENAME, f"ファイル名 `{name}` が `plan-{{連番3桁}}-{{英小文字・数字・ハイフン}}.md` の形ではない")
    if not title:
        plan.add(1, RULE_HEADER, "1行目が `# タイトル` ではない")
    for lineno in invisible:
        plan.add(lineno, RULE_HEADER, "制御文字や Unicode の行区切り（改ページ・U+2028 など）を置かない（読み手ごとに行の数え方が変わる）")

    # 状態行: 2行目は空行、3〜12行目に10項目を順に置く
    if len(lines) < 2 or lines[1] != "":
        plan.add(2, RULE_HEADER, "タイトルの次の行は空行にする")
    if not any(line.startswith(f"{k}: ") for line in lines[2:12] for k in HEADER_KEYS):
        plan.add(3, RULE_HEADER, "冒頭の状態行（Status から GitHub までの10行）が無い")
        return plan_rest(plan, lines)
    for i, key in enumerate(HEADER_KEYS):
        lineno = i + 3
        line = lines[lineno - 1] if lineno - 1 < len(lines) else ""
        prefix = f"{key}: "
        if not line.startswith(prefix):
            plan.add(lineno, RULE_HEADER, f"{lineno}行目は `{key}: …` にする（実際: `{line[:40]}`）")
            continue
        plan.header[key] = line[len(prefix):].strip()
        plan.header_lines[key] = lineno
    in_code, _ = code_block_lines(lines)
    for idx in range(12, len(lines)):
        if in_code[idx]:
            continue
        if lines[idx].startswith("## "):
            break
        if any(lines[idx].startswith(f"{k}: ") for k in HEADER_KEYS):
            plan.extra_header_lines.append(idx + 1)
    return plan_rest(plan, lines)


def plan_rest(plan: Plan, lines: list[str]) -> Plan:
    """見出し・Progress・受け入れ条件・PR Split を読む。"""
    in_code, plan.unclosed_fence = code_block_lines(lines)
    for idx, line in enumerate(lines):
        if not in_code[idx] and line.startswith("## "):
            heading = line[3:].strip()
            if heading in plan.sections:
                plan.add(idx + 1, RULE_SECTIONS, f"見出し `## {heading}` が重複している")
            else:
                plan.sections[heading] = idx + 1

    # Progress の単位。最初の単位行より前の段落（書式の説明など）だけを許し、
    # 単位行より後ろの単位以外の行・チェックボックスらしい行は check_body で報告する（黙って読み飛ばさない）
    started = False
    for lineno, line in section_lines(lines, plan.sections, "Progress"):
        um = UNIT_ANY_RE.match(line)
        if um:
            plan.units.append({"id": f"U{um.group(1)}", "done": line.startswith("- [x]"), "text": um.group(2), "line": lineno})
            started = True
        elif not line.strip():
            continue
        elif line.startswith("- ") or CHECKBOX_LIKE_RE.search(line) or started:
            plan.stray_progress.append((lineno, line))
            if line.startswith("- "):
                plan.units.append({"id": None, "done": line.startswith("- [x]"), "text": line, "line": lineno})

    for name in FILLED_SECTIONS:
        plan.filled[name] = any(line.strip() for _, line in section_lines(lines, plan.sections, name))

    for lineno, line in section_lines(lines, plan.sections, "Validation and Acceptance", skip_code=True):
        am = ACCEPT_RE.match(line)
        if am:
            plan.accepted_units.add(f"U{am.group(1)}")
            plan.accepted_lines.setdefault(f"U{am.group(1)}", lineno)
        elif line.startswith("- "):
            plan.unlinked_acceptance.append(lineno)

    for lineno, line in section_lines(lines, plan.sections, "PR Split"):
        if not line.strip():
            continue
        pm = PR_SPLIT_RE.match(line)
        if not pm:
            plan.add(lineno, RULE_PR_SPLIT, "`PR Split` の行は `- PR<n>: U<a>-U<b>（説明）` の形にする")
            continue
        first = int(pm.group(2))
        last = int(pm.group(3)) if pm.group(3) else first
        if last < first:
            plan.add(lineno, RULE_PR_SPLIT, f"PR{pm.group(1)} の範囲 U{first}-U{last} が逆順")
        plan.pr_split.append({"name": f"PR{pm.group(1)}", "first": first, "last": last, "line": lineno})
    return plan


def check_header(plan: Plan) -> None:
    h = plan.header
    ln = plan.header_lines
    legacy = plan.is_legacy and h.get("Status") == "done"
    if plan.is_legacy and h.get("Status") != "done" and "Status" in h:
        plan.add(ln["Status"], RULE_LEGACY, "書式導入前の ExecPlan の例外は `Status: done` に限る")

    def placeholder_ok(key: str) -> bool:
        return legacy and h.get(key) == LEGACY_PLACEHOLDER

    if "Status" in h and h["Status"] not in STATUSES:
        plan.add(ln["Status"], RULE_HEADER, f"Status は {' / '.join(STATUSES)} のどれか（実際: `{h['Status']}`）")
    if "Autonomy Level" in h and not (AUTONOMY_RE.match(h["Autonomy Level"]) or placeholder_ok("Autonomy Level")):
        plan.add(ln["Autonomy Level"], RULE_HEADER, "Autonomy Level は `A`・`B`・`C`（括弧で説明を付けてよい）")
    for key in ("Scope", "Excluded"):
        if key in h and (not h[key] or (h[key] == LEGACY_PLACEHOLDER and not legacy)):
            plan.add(ln[key], RULE_HEADER, f"{key} を空や `-` にしない")
    for lineno in plan.extra_header_lines:
        plan.add(lineno, RULE_HEADER, "状態行の項目は3〜12行目に1つずつ置く（重複している）")
    if h.get("レビュー強度", "").startswith("重要"):
        for key in ("Scope", "Excluded"):
            value = h.get(key, "")
            if key in h and not (PATH_LIST_RE.match(value) or (key == "Excluded" and value == "なし")):
                plan.add(ln[key], RULE_STRENGTH,
                         f"重要の ExecPlan の {key} はバッククォートのパスを `・` で並べた列だけにする"
                         f"{'（または `なし`）' if key == 'Excluded' else ''}。理由や例外は `## Scope Boundary` に書く")
    if "レビュー強度" in h and not (STRENGTH_RE.match(h["レビュー強度"]) or placeholder_ok("レビュー強度")):
        plan.add(ln["レビュー強度"], RULE_HEADER, "レビュー強度は `標準 — 理由`・`重要 — 理由`・`厳格 — 理由` のどれか")
    if "Milestone" in h and not (MILESTONE_RE.match(h["Milestone"]) or h["Milestone"] == "-"):
        plan.add(ln["Milestone"], RULE_MILESTONE, "Milestone は `M<数字>` か `-`")
    if "Depends On" in h and not (h["Depends On"] == "なし" or DEPENDS_RE.match(h["Depends On"])):
        plan.add(ln["Depends On"], RULE_DEPENDS, "Depends On は `なし` か `003, 004` の形（3桁の連番をカンマと空白で区切る）")
    elif len(plan.depends_on) != len(set(plan.depends_on)):
        plan.add(ln["Depends On"], RULE_DEPENDS, "Depends On に同じ連番が重複している")
    if "Approved" in h:
        ap = h["Approved"]
        ok = ap == "未" or placeholder_ok("Approved") or (APPROVED_RE.match(ap) and valid_date(ap.split()[0], "%Y-%m-%d"))
        if not ok:
            plan.add(ln["Approved"], RULE_HEADER, "Approved は `未` か `YYYY-MM-DD 了承者`（実在する日付）")
        elif (APPROVED_RE.match(ap) and ap.split(" ", 1)[1].startswith("AI")
              and h.get("レビュー強度", "").startswith(("重要", "厳格"))):
            plan.add(ln["Approved"], RULE_STRENGTH,
                     "%sの ExecPlan を AI が了承している（重要・厳格の了承・再了承は人だけ）" % h["レビュー強度"][:2])
    if "Next Actor" in h:
        na = h["Next Actor"]
        if not (na in ("AI", "なし") or NEXT_HUMAN_RE.match(na)):
            plan.add(ln["Next Actor"], RULE_HEADER, "Next Actor は `AI`・`human — 待っている判断`・`なし` のどれか")
    check_state_combination(plan, legacy)
    if "GitHub" in h and not (h["GitHub"] == "未同期" or GITHUB_RE.match(h["GitHub"])):
        plan.add(ln["GitHub"], RULE_HEADER, "GitHub は `未同期` か `Issue #<番号>`")


def state_key(header: dict[str, str]) -> tuple[str, str, str]:
    ap = header.get("Approved", "")
    approved = "未" if ap == "未" else ("-" if ap == LEGACY_PLACEHOLDER else "date")
    na = header.get("Next Actor", "")
    if na == APPROVAL_WAIT:
        actor = "approval"
    elif na.startswith(APPROVAL_WAIT):
        # 理由を「着手の了承」で始めない（了承待ちと見分けるため。PLANS.md「許される組」）。どの組にも当たらない
        actor = "approval+補足"
    else:
        actor = "human" if NEXT_HUMAN_RE.match(na) else na
    return header.get("Status", ""), approved, actor


def check_state_combination(plan: Plan, legacy: bool) -> None:
    """Status・Approved・Next Actor の組を PLANS.md「状態の表」の許可リストで検査する。"""
    h = plan.header
    if any(k not in h for k in ("Status", "Approved", "Next Actor")) or h["Status"] not in STATUSES:
        return  # 個々の値の誤りは check_header が報告する
    key = state_key(h)
    if legacy and key == ("done", "-", "なし"):
        return
    if key not in ALLOWED_STATES:
        shown = f"Status: {h['Status']}・Approved: {h['Approved']}・Next Actor: {h['Next Actor']}"
        hint = ""
        if key[2] == "approval+補足" and key[1] == "未":
            hint = "（了承待ちは補足を付けずに `human — 着手の了承` と書く。補足は Decision Log へ）"
        elif key[2] == "approval+補足":
            hint = "（了承済みの人待ちの理由は `着手の了承` で始めない。了承待ちと見分けられなくなる）"
        elif key[2] == "approval" or key[:2] == ("todo", "未"):
            hint = "（`human — 着手の了承` は `Approved: 未` とだけ組める）"
        plan.add(plan.header_lines["Status"], RULE_STATE, f"状態の組が状態の表に無い: {shown}{hint}")


def check_body(plan: Plan) -> None:
    if plan.is_legacy:
        return  # 書式導入前の ExecPlan は本文を検査しない（PLANS.md の例外。done であることは check_header が見る）
    if plan.unclosed_fence is not None:
        plan.add(plan.unclosed_fence, RULE_SECTIONS, "コードフェンスが閉じていない（以降の見出しを読めない）")
    for name in REQUIRED_SECTIONS:
        if name not in plan.sections:
            plan.add(1, RULE_SECTIONS, f"必須の節 `## {name}` が無い")

    for name in FILLED_SECTIONS:
        if name in plan.sections and not plan.filled.get(name):
            plan.add(plan.sections[name], RULE_SECTIONS, f"`## {name}` の中身が空")
    for lineno, line in plan.stray_progress:
        if not line.startswith("- "):
            plan.add(lineno, RULE_PROGRESS, f"Progress の単位行の後ろ、またはチェックボックスを含む行は `- [ ] U<n>: …` の形にする（折り返し・別の記法を使わない。実際: `{line[:40]}`）")
    if (plan.header.get("Status"), plan.header.get("Next Actor")) == ("paused", "AI") and plan.units and all(u["done"] for u in plan.units):
        plan.add(plan.header_lines["Status"], RULE_STATE, "全単位が完了しているのに `paused`・`AI`（`paused`・`AI` は未完了の単位が残るときだけ。全単位が完了したら `done`・`なし`）")
    if plan.header.get("Status") == "done":
        for unit in plan.units:
            if unit["id"] and not unit["done"]:
                plan.add(unit["line"], RULE_PROGRESS, f"`Status: done` なのに {unit['id']} が未完了（やめた単位も `[x]` にして理由を書く）")
    if "Progress" in plan.sections and not plan.units:
        plan.add(plan.sections["Progress"], RULE_PROGRESS, "Progress に単位（`- [ ] U1: …`）が1つも無い")
    seen: set[str] = set()
    expected = 1
    for unit in plan.units:
        line = unit["line"]
        if unit["id"] is None:
            plan.add(line, RULE_PROGRESS, f"Progress の行は `- [ ] U<n>: …` か `- [x] U<n>: （YYYY-MM-DD HH:MM JST）…` の形にする（実際: `{unit['text'][:40]}`）")
            continue
        full = f"- [{'x' if unit['done'] else ' '}] {unit['id']}: {unit['text']}"
        if unit["done"]:
            tm = UNIT_TIMESTAMP_RE.match(unit["text"])
            if not UNIT_DONE_RE.match(full) or not (tm and valid_date(tm.group(1), "%Y-%m-%d %H:%M")):
                plan.add(line, RULE_PROGRESS, f"完了した {unit['id']} は実在する日時の `（YYYY-MM-DD HH:MM JST）` で書き始める")
        if not unit["done"] and not UNIT_TODO_RE.match(full):
            plan.add(line, RULE_PROGRESS, f"{unit['id']} の説明が空")
        if unit["id"] in seen:
            plan.add(line, RULE_PROGRESS, f"{unit['id']} が重複している")
        elif unit["id"] != f"U{expected}":
            plan.add(line, RULE_PROGRESS, f"単位番号は U1 から順に振る（{unit['id']} の位置は U{expected}）")
        seen.add(unit["id"])
        expected += 1

    accept_line = plan.sections.get("Validation and Acceptance", 1)
    for lineno in plan.unlinked_acceptance:
        plan.add(lineno, RULE_ACCEPTANCE, "受け入れ条件の行は `- [U<n>] …` で始める")
    for unit_id in sorted(seen, key=lambda u: int(u[1:])):
        if unit_id not in plan.accepted_units:
            plan.add(accept_line, RULE_ACCEPTANCE, f"{unit_id} に受け入れ条件（`- [{unit_id}] …`）が無い")
    for unit_id in sorted(plan.accepted_units - seen, key=lambda u: int(u[1:])):
        plan.add(plan.accepted_lines.get(unit_id, accept_line), RULE_ACCEPTANCE, f"受け入れ条件の {unit_id} が Progress に無い")

    if plan.pr_split:
        covered: set[str] = set()
        for i, pr in enumerate(plan.pr_split, start=1):
            if pr["name"] != f"PR{i}":
                plan.add(pr["line"], RULE_PR_SPLIT, f"PR は PR1 から順に振る（{pr['name']} の位置は PR{i}）")
            if pr["last"] - pr["first"] + 1 > len(seen):
                # 展開する前に確かめる。Progress より広い範囲を1単位ずつ展開しない（最初の欠けた単位は len(seen)+1 歩以内に見つかる）
                nums = {int(u[1:]) for u in seen}
                gap = next(n for n in range(pr["first"], pr["last"] + 1) if n not in nums)
                plan.add(pr["line"], RULE_PR_SPLIT, f"{pr['name']} の U{gap} が Progress に無い（範囲 U{pr['first']}-U{pr['last']} が Progress の単位の数 {len(seen)} より広い）")
                covered.update(u for u in seen if pr["first"] <= int(u[1:]) <= pr["last"])  # 「どの PR にも入っていない」と二重に報告しない
                continue
            for u in pr_units(pr):
                if u not in seen:
                    plan.add(pr["line"], RULE_PR_SPLIT, f"{pr['name']} の {u} が Progress に無い")
                if u in covered:
                    plan.add(pr["line"], RULE_PR_SPLIT, f"{u} が複数の PR に入っている")
                covered.add(u)
        missing = [u for u in sorted(seen, key=lambda u: int(u[1:])) if u not in covered]
        if missing:
            plan.add(plan.sections["PR Split"], RULE_PR_SPLIT, f"どの PR にも入っていない単位がある: {', '.join(missing)}")
    elif "PR Split" in plan.sections:
        plan.add(plan.sections["PR Split"], RULE_PR_SPLIT, "`## PR Split` に PR の行が無い（分けないなら節ごと消す）")


def pr_units(pr: dict) -> list[str]:
    return [f"U{n}" for n in range(pr["first"], pr["last"] + 1)]


def roadmap_milestones(text: str) -> set[str]:
    """コードフェンスの外の `## 4.x Mn. …` 見出しだけをマイルストーンとして読む。"""
    lines = split_lines(text)
    in_code, _ = code_block_lines(lines)
    return {m.group(1) for idx, line in enumerate(lines) if not in_code[idx] and (m := ROADMAP_MILESTONE_RE.match(line))}


def check_collection(plans: list[Plan], milestones: set[str]) -> list[Problem]:
    problems: list[Problem] = []
    by_id: dict[str, Plan] = {}
    for plan in plans:
        if plan.id is None:
            continue
        if plan.id in by_id:
            problems.append(Problem(plan.path, 1, RULE_FILENAME, f"連番 {plan.id} が `{by_id[plan.id].path}` と重複している"))
        else:
            by_id[plan.id] = plan

    for plan in plans:
        ms = plan.header.get("Milestone")
        if ms and MILESTONE_RE.match(ms) and ms not in milestones:
            problems.append(
                Problem(plan.path, plan.header_lines["Milestone"], RULE_MILESTONE, f"Milestone `{ms}` がロードマップ（{ROADMAP}）の見出しに無い")
            )
        for dep in plan.depends_on:
            line = plan.header_lines.get("Depends On", 1)
            if dep == plan.id:
                problems.append(Problem(plan.path, line, RULE_DEPENDS, f"自分自身（{dep}）に依存している"))
            elif dep not in by_id:
                problems.append(Problem(plan.path, line, RULE_DEPENDS, f"依存先 {dep} の ExecPlan が無い"))

    # 循環（自己依存は上で報告済みなので、2者以上の循環を探す）
    graph = {pid: [d for d in p.depends_on if d in by_id and d != pid] for pid, p in by_id.items()}
    reported: set[frozenset] = set()
    state: dict[str, int] = {}  # 0 未訪問 / 1 訪問中 / 2 完了
    # 深さ優先探索を再帰せずに行う（長い依存の鎖でも再帰の上限に当たらない）
    for start in sorted(graph):
        if state.get(start, 0):
            continue
        state[start] = 1
        path = [start]
        frames = [iter(graph[start])]
        while frames:
            dep = next(frames[-1], None)
            if dep is None:
                frames.pop()
                state[path.pop()] = 2
            elif state.get(dep, 0) == 0:
                state[dep] = 1
                path.append(dep)
                frames.append(iter(graph[dep]))
            elif state[dep] == 1:
                cycle = path[path.index(dep):] + [dep]
                key = frozenset(cycle)
                if key not in reported:
                    reported.add(key)
                    p = by_id[dep]
                    problems.append(
                        Problem(p.path, p.header_lines.get("Depends On", 1), RULE_DEPENDS, "依存が循環している: " + " → ".join(cycle))
                    )
    return problems


def approval_view(path: str, text: str) -> dict:
    """1本の ExecPlan を、merge-pr.sh の自律マージの条件 7（agent-authority.md）のために読む。git は呼ばない。

    problems は、その1ファイルの lint の問題（ほかの ExecPlan・ロードマップとの照合は含めない）。
    approved_text は、状態行の APPROVAL_FREE_KEYS の値と RECORD_SECTIONS の本文（見出し行は残す）を除いた残り。
    これが変われば了承の範囲を変えたことになる。読み方は lint と同じ parse_plan だけを使う（読み手を2つにしない）。
    """
    plan = parse_plan(path, text)
    check_header(plan)
    check_body(plan)
    lines = split_lines(text)
    kept = list(lines)
    for key in APPROVAL_FREE_KEYS:
        lineno = plan.header_lines.get(key)
        if lineno:
            kept[lineno - 1] = f"{key}: "
    headings = sorted(plan.sections.values())
    dropped: set[int] = set()
    for name in RECORD_SECTIONS:
        start = plan.sections.get(name)
        if start is None:
            continue
        following = next((h for h in headings if h > start), len(lines) + 1)
        dropped.update(range(start, following - 1))  # 見出しの次の行から、次の見出しの手前まで（0始まり）
    h = plan.header
    strength = h.get("レビュー強度", "").split(" — ")[0]
    return {
        "problems": [str(p) for p in plan.problems],
        "strength": strength if strength in ("標準", "重要", "厳格") else None,
        "approved": h.get("Approved"),
        "status": h.get("Status"),
        "next_actor": h.get("Next Actor"),
        "scope": re.findall(r"`([^`\s]+)`", h.get("Scope", "")),
        "excluded": re.findall(r"`([^`\s]+)`", h.get("Excluded", "")),
        "cancelled": sorted(u["id"] for u in plan.units if u["id"] and u["done"] and CANCELLED_RE.match(u["text"])),
        "approved_text": "\n".join(line for i, line in enumerate(kept) if i not in dropped),
    }


def lint_texts(files: dict[str, str], roadmap_text: str | None) -> list[Problem]:
    plans = []
    problems: list[Problem] = []
    for path in sorted(files):
        plan = parse_plan(path, files[path])
        check_header(plan)
        check_body(plan)
        plans.append(plan)
        problems.extend(plan.problems)
    if roadmap_text is None:
        problems.append(Problem(ROADMAP, 1, RULE_MILESTONE, "ロードマップが無いため Milestone を検査できない"))
        milestones: set[str] = set()
    else:
        milestones = roadmap_milestones(roadmap_text)
        if not milestones:
            problems.append(Problem(ROADMAP, 1, RULE_MILESTONE, "ロードマップに `## 4.x Mn. …` の形のマイルストーン見出しが無い"))
    problems.extend(check_collection(plans, milestones))
    return problems


# ---------------------------------------------------------------------------
# ファイルの読み出し（作業ツリー / Git 参照）
# ---------------------------------------------------------------------------


def read_worktree(root: Path) -> tuple[dict[str, str], str | None]:
    plans_dir = root / PLANS_DIR
    if not plans_dir.is_dir():
        raise PlansError(f"{PLANS_DIR} が無い（--root を確かめる）")
    others = [p.name for p in sorted(plans_dir.iterdir()) if not (p.is_file() and p.suffix == ".md")]
    if others:
        raise PlansError(f"{PLANS_DIR} に ExecPlan 以外のファイルやディレクトリがある: {', '.join(others)}（ExecPlan は `plan-NNN-名前.md`）")
    files = {f"{PLANS_DIR}/{p.name}": decode(p.read_bytes(), f"{PLANS_DIR}/{p.name}") for p in sorted(plans_dir.glob("*.md"))}
    roadmap = root / ROADMAP
    if not roadmap.exists():
        return files, None
    if not roadmap.is_file():
        raise PlansError(f"{ROADMAP} がファイルではない")
    return files, decode(roadmap.read_bytes(), ROADMAP)


def decode(data: bytes, path: str) -> str:
    try:
        return data.decode("utf-8")
    except UnicodeDecodeError as exc:
        raise PlansError(f"{path} を UTF-8 として読めない（{exc.start} バイト目）") from exc


def git(root: Path, *args: str) -> bytes:
    result = subprocess.run(["git", "-C", str(root), *args], capture_output=True)
    if result.returncode != 0:
        raise PlansError(f"git {' '.join(args)} が失敗した: {result.stderr.decode('utf-8', 'replace').strip()}")
    return result.stdout


def read_ref(root: Path, ref: str) -> tuple[dict[str, str], str | None]:
    if not ref:
        raise PlansError("--ref が空（参照名を渡す）。作業ツリーでは代用しない")
    check = subprocess.run(
        ["git", "-C", str(root), "rev-parse", "--verify", "--quiet", f"{ref}^{{commit}}"], capture_output=True, text=True
    )
    if check.returncode != 0:
        raise PlansError(f"Git の参照 `{ref}` が無い（`git fetch` したか、--ref を確かめる）。作業ツリーでは代用しない")
    # 解決したコミットから全部を読む（途中で fetch されても、一覧と本文が別のコミットにならない）
    commit = check.stdout.strip()
    entries = [e for e in git(root, "ls-tree", "-z", commit, f"{PLANS_DIR}/").split(b"\0") if e]
    files: dict[str, str] = {}
    others = []
    for entry in entries:
        meta, _, raw_name = entry.partition(b"\t")
        name = decode(raw_name, "（ファイル名）")
        if meta.split()[1] != b"blob" or not name.endswith(".md"):
            others.append(name)
            continue
        files[name] = decode(git(root, "show", f"{commit}:{name}"), f"{ref}:{name}")
    if others:
        raise PlansError(f"{ref} の {PLANS_DIR} に ExecPlan 以外のファイルやディレクトリがある: {', '.join(others)}")
    # 無いときだけ None（lint が報告する）。読めない・git が失敗したときは元の診断で止める
    entry = git(root, "ls-tree", commit, "--", ROADMAP).split()
    if not entry:
        return files, None
    if entry[1] != b"blob":
        raise PlansError(f"{ref}:{ROADMAP} がファイルではない（{entry[1].decode()}）")
    return files, decode(git(root, "show", f"{commit}:{ROADMAP}"), f"{ref}:{ROADMAP}")


# ---------------------------------------------------------------------------
# 下書きの上限（大きさ・直しの回数）
# ---------------------------------------------------------------------------


@dataclass
class Change:
    """1つのコミットによる ExecPlan 1ファイルの変更。足したなら old、消したなら new の path と blob は None。"""

    commit: str
    old_path: str | None
    old_blob: str | None
    new_path: str | None
    new_blob: str | None


def check_todo_size(path: str, text: str) -> list[Problem]:
    size = len(text.encode("utf-8"))
    if size <= TODO_MAX_BYTES:
        return []
    return [Problem(path, 1, RULE_DRIFT, f"`Status: todo` の ExecPlan が大きすぎる（{size} バイト。上限 {TODO_MAX_BYTES} バイト）。"
                    "重複を消して正本を1か所にする・範囲を絞る・計画を分ける、のどれかで小さくする")]


def check_todo_revisions(root: Path, paths: list[str]) -> list[Problem]:
    """todo の ExecPlan の直しの回数を Git の履歴から数える。数えられなければ PlansError（黙って通さない）。"""
    if not paths:
        return []  # 数える対象が無い（履歴が浅くても、base が無くてもよい）
    changes = plan_changes(root)
    problems = []
    for path in paths:
        count = count_revisions(root, path, changes)
        if count > TODO_MAX_REVISIONS:
            problems.append(Problem(path, 1, RULE_DRIFT, f"`Status: todo` の ExecPlan を直したコミットが多すぎる（{count} 件。上限 {TODO_MAX_REVISIONS} 件）。"
                            "指摘ごとに直すのをやめ、原因を分類して作り直すか、範囲を絞るか、人に渡す。作り直したら `Decision Log` に "
                            "`- Decision: 作り直し: <原因と変えたこと>` を足してコミットする（その後から数え直す）"))
    return problems


def plan_changes(root: Path) -> list[Change]:
    """REVISION_BASE_REF に無いコミット（マージコミットを除く）による ExecPlan の変更を、古い順に返す。"""
    why = "todo の ExecPlan の直しの回数を数えられない"
    try:
        if git(root, "rev-parse", "--show-prefix").strip():
            raise PlansError("--root が Git リポジトリのルートではない")
        if git(root, "rev-parse", "--is-shallow-repository").strip() != b"false":
            raise PlansError("履歴が浅い（`git fetch --unshallow` する。CI は checkout の fetch-depth: 0）")
        base = git(root, "rev-parse", "--verify", f"{REVISION_BASE_REF}^{{commit}}").decode().strip()
        git(root, "merge-base", base, "HEAD")  # 共通の祖先が無ければ失敗する
    except PlansError as exc:
        raise PlansError(f"{why}（{REVISION_BASE_REF} との共通の祖先からの履歴が要る）: {exc}") from exc
    # --full-history: 付けないと、片方の親と同じ内容になったマージの、もう片方の側のコミットが省かれる
    commits = git(root, "rev-list", "--reverse", "--topo-order", "--full-history", "--no-merges", f"{base}..HEAD", "--", PLANS_DIR)
    return [c for commit in commits.decode().split() for c in commit_changes(root, commit)]


def commit_changes(root: Path, commit: str) -> list[Change]:
    fields = git(root, "diff-tree", "--root", "--no-commit-id", "-r", "-M", "--raw", "--no-abbrev", "-z", commit, "--", PLANS_DIR)
    tokens = iter(fields.decode("utf-8", "surrogateescape").split("\0")[:-1])
    changes = []
    for meta in tokens:  # `:旧mode 新mode 旧blob 新blob 状態` の次に path（改名は旧・新の2つ）
        _, _, old_blob, new_blob, status = meta.split(" ")
        old_path = next(tokens)
        new_path = next(tokens) if status.startswith("R") else old_path
        changes.append(Change(commit, None if status == "A" else old_path, None if status == "A" else old_blob,
                              None if status == "D" else new_path, None if status == "D" else new_blob))
    return changes


def plan_key(path: str) -> str:
    """同じ ExecPlan を見分ける鍵。連番は再利用しないので、名前を変えても連番で追える。"""
    m = FILENAME_RE.match(Path(path).name)
    return m.group(1) if m else path


def count_revisions(root: Path, path: str, changes: list[Change]) -> int:
    """path の ExecPlan を変えたコミットの数。初めて足したコミットと状態行だけを変えたコミットは数えず、作り直しの記録を新しく足したコミットで 0 に戻す。"""
    keys = {plan_key(path)}
    while True:  # 連番ごと変えた改名も、Git が改名と見分けたものは前の連番へたどる
        older = {plan_key(c.old_path) for c in changes if c.old_path and c.new_path and plan_key(c.new_path) in keys}
        if older <= keys:
            break
        keys |= older
    by_commit: dict[str, list[Change]] = {}
    for c in changes:
        if any(p and plan_key(p) in keys for p in (c.old_path, c.new_path)):
            by_commit.setdefault(c.commit, []).append(c)

    count = 0
    most = 0  # これまでの版にあった記録の数の最大。消して足し直した・書き換えただけの記録では数え直さない
    for i, group in enumerate(by_commit.values()):
        if len(group) == 1 and only_state_record(root, group[0]):
            continue
        most = max([most, *(remake_records(root, c.old_blob) for c in group if c.old_blob)])
        now = max((remake_records(root, c.new_blob) for c in group if c.new_blob), default=0)
        first_add = i == 0 and all(c.old_path is None for c in group)
        count = 0 if first_add or now > most else count + 1
        most = max(most, now)
    return count


def only_state_record(root: Path, change: Change) -> bool:
    """冒頭の決まった位置にある STATE_RECORD_KEYS の行の値だけを変えたか（改名・追加・削除・ほかの行や改行の変更があれば偽）。"""
    if change.old_path != change.new_path or change.old_blob == change.new_blob:
        return False
    versions = []
    for blob in (change.old_blob, change.new_blob):
        lines = git(root, "cat-file", "blob", blob).split(b"\n")
        for key in STATE_RECORD_KEYS:
            idx = HEADER_KEYS.index(key) + 2  # 状態行は3行目から（parse_plan と同じ位置）
            prefix = f"{key}: ".encode()
            if idx < len(lines) and lines[idx].startswith(prefix):
                lines[idx] = prefix
        versions.append(lines)
    return versions[0] == versions[1]


def remake_records(root: Path, blob: str) -> int:
    """その版の Decision Log にある作り直しの記録の数（コードフェンスの中と、同じ文の重複は数えない）。"""
    # 途中の版の文字化けで止めない（今の版が UTF-8 であることは read_worktree が確かめる）
    lines = split_lines(git(root, "cat-file", "blob", blob).decode("utf-8", "replace"))
    sections = parse_plan("", "\n".join(lines)).sections
    return len({line.strip() for _, line in section_lines(lines, sections, "Decision Log", skip_code=True) if REMAKE_RE.match(line)})


# ---------------------------------------------------------------------------
# 集計
# ---------------------------------------------------------------------------


def to_record(plan: Plan, by_id: dict[str, Plan]) -> dict:
    h = plan.header
    na = h.get("Next Actor", "")
    hm = NEXT_HUMAN_RE.match(na)
    gm = GITHUB_RE.match(h.get("GitHub", ""))
    approved = h.get("Approved")
    deps = plan.depends_on
    return {
        "id": plan.id,
        "path": plan.path,
        "title": plan.title,
        "status": h.get("Status"),
        "milestone": h.get("Milestone"),
        "depends_on": deps,
        "deps_satisfied": all(d in by_id and by_id[d].header.get("Status") == "done" for d in deps),
        "approved": approved if approved and APPROVED_RE.match(approved) else None,
        "next_actor": "AI" if na == "AI" else ("human" if hm else None),
        "next_actor_reason": hm.group(1) if hm else None,
        "review_strength": (h.get("レビュー強度", "").split(" — ")[0] or None) if h.get("レビュー強度") != LEGACY_PLACEHOLDER else None,
        "github_issue": int(gm.group(1)) if gm else None,
        "units": [{"id": u["id"], "done": u["done"], "text": u["text"]} for u in plan.units if u["id"]],
        "pr_split": [{"name": p["name"], "units": pr_units(p)} for p in plan.pr_split],
    }


def load_records(files: dict[str, str], roadmap_text: str | None, where: str) -> list[dict]:
    """集計の前に lint と同じ検査を通す。崩れた ExecPlan から状態を推測しない（Fail Fast）。"""
    if not files:
        raise PlansError(f"{where} の {PLANS_DIR} に ExecPlan が1つも無い")
    problems = lint_texts(files, roadmap_text)
    if problems:
        shown = "\n  ".join(str(p) for p in problems[:5])
        more = f"\n  ほか {len(problems) - 5} 件" if len(problems) > 5 else ""
        raise PlansError(f"{where} の ExecPlan が書式検査を通らないため集計しない（`plans.py lint` で確かめる）:\n  {shown}{more}")
    plans = [parse_plan(path, files[path]) for path in sorted(files)]
    by_id = {p.id: p for p in plans}
    return [to_record(p, by_id) for p in plans]


def is_ready(rec: dict) -> bool:
    """PLANS.md「着手できる ExecPlan と再開」のうち git だけで判定できる条件。"""
    if rec["approved"] is None or not rec["deps_satisfied"]:
        return False
    return rec["status"] in ("todo", "paused") and rec["next_actor"] == "AI"


def unfinished_on_ref(records: list[dict]) -> list[dict]:
    """main に in_progress があれば、途中の PR を誤ってマージしたことを示す（paused・human は判断待ちとして残してよい）。"""
    return [r for r in records if r["status"] == "in_progress"]


def origin_repo(root: Path) -> str:
    """origin の URL から owner/name を求める。gh pr list の取得先を origin に固定し、GH_REPO などに左右させない。
    求められなければ止める（別のリポジトリの open PR で作業中を判定しないため）。"""
    try:
        proc = subprocess.run(["git", "-C", str(root), "config", "--get", "remote.origin.url"],
                              capture_output=True, text=True, timeout=GH_TIMEOUT_SECONDS)
    except (OSError, subprocess.TimeoutExpired) as exc:
        raise PlansError(f"origin の URL を読めない（作業中の ExecPlan を判定できない）: {exc}") from exc
    url = proc.stdout.strip()
    m = ORIGIN_URL_RE.fullmatch(url) if proc.returncode == 0 else None
    if not m:
        raise PlansError(f"origin の URL から GitHub の owner/name を求められない（作業中の ExecPlan を判定できない）: {url!r}")
    return f"{m.group(1)}/{m.group(2)}"


def open_pr_heads(root: Path) -> list[dict]:
    """open PR の head を gh から全件取る。取れなければ止める（作業中を見落として重複着手しないため）。"""
    import os

    fixture = os.environ.get(GH_FIXTURE_ENV)
    if fixture is not None:
        # 本番で誤って設定したまま走らせたことに気づけるように、使ったことを必ず出す
        print(f"plans.py: open PR を gh ではなく {GH_FIXTURE_ENV}（{fixture}）から読む", file=sys.stderr)
        try:
            raw = Path(fixture).read_text(encoding="utf-8")
        except (OSError, UnicodeDecodeError) as exc:
            raise PlansError(f"{GH_FIXTURE_ENV} のファイルを読めない: {exc}") from exc
    else:
        repo = origin_repo(root)
        # ホストまで固定する（owner/name だけだと gh の既定のホストへ行く。origin が github.com であることは origin_repo が確かめた）
        cmd = ["gh", "pr", "list", "--repo", f"github.com/{repo}", "--state", "open", "--limit", str(GH_PR_LIMIT),
               "--json", "headRefName,isCrossRepository"]
        # 取得先は --repo で固定する。GH_REPO・GH_HOST で別のリポジトリ・ホストへ向けさせない
        env = {k: v for k, v in os.environ.items() if k not in ("GH_REPO", "GH_HOST")}
        try:
            proc = subprocess.run(cmd, cwd=root, capture_output=True, text=True, timeout=GH_TIMEOUT_SECONDS, env=env)
        except FileNotFoundError as exc:
            raise PlansError("--exclude-in-flight には gh が要る（作業中の ExecPlan を判定できない）") from exc
        except OSError as exc:
            raise PlansError(f"gh を起動できない（作業中の ExecPlan を判定できない）: {exc}") from exc
        except subprocess.TimeoutExpired as exc:
            raise PlansError(f"gh pr list が {GH_TIMEOUT_SECONDS} 秒で終わらない（作業中の ExecPlan を判定できない）") from exc
        if proc.returncode != 0:
            raise PlansError(f"gh pr list が失敗した（作業中の ExecPlan を判定できない）: {proc.stderr.strip()}")
        raw = proc.stdout
    try:
        prs = json.loads(raw)
    except json.JSONDecodeError as exc:
        raise PlansError(f"gh pr list の出力を JSON として読めない: {exc}") from exc
    if not isinstance(prs, list) or not all(
        isinstance(p, dict) and isinstance(p.get("headRefName"), str) and isinstance(p.get("isCrossRepository"), bool)
        for p in prs
    ):
        raise PlansError("gh pr list の出力の形が違う（headRefName と isCrossRepository を持つ配列のはず）")
    if len(prs) >= GH_PR_LIMIT:
        raise PlansError(f"open PR が {GH_PR_LIMIT} 件以上あり、取りこぼしの恐れがある（作業中の ExecPlan を判定できない）")
    return prs


def in_flight_ids(prs: list[dict]) -> set[str]:
    """同じリポジトリのブランチで、head が plan/{連番3桁}- の open PR を持つ ExecPlan の連番。fork の PR は数えない。"""
    ids = set()
    for pr in prs:
        if pr["isCrossRepository"]:
            continue
        m = IN_FLIGHT_BRANCH_RE.match(pr["headRefName"])
        if m:
            ids.add(m.group(1))
    return ids


def format_table(records: list[dict]) -> str:
    rows = [("連番", "Milestone", "Status", "依存", "了承", "Next Actor", "タイトル")]
    for r in records:
        deps = ",".join(r["depends_on"]) or "-"
        mark = "済" if r["deps_satisfied"] else "未"
        actor = r["next_actor"] or "なし"
        if r["next_actor_reason"]:
            actor += f"（{r['next_actor_reason']}）"
        rows.append((r["id"], r["milestone"] or "-", r["status"], f"{deps} {mark}" if r["depends_on"] else "-", "済" if r["approved"] else "未", actor, r["title"]))
    widths = [max(display_width(row[i]) for row in rows) for i in range(len(rows[0]) - 1)]
    return "\n".join(
        "  ".join(c + " " * (widths[i] - display_width(c)) for i, c in enumerate(row[:-1])) + "  " + row[-1] for row in rows
    )


def display_width(text: str) -> int:
    """端末での表示幅（全角は2）。"""
    return sum(2 if unicodedata.east_asian_width(ch) in ("W", "F") else 1 for ch in text)


def format_graph(records: list[dict]) -> str:
    """依存の浅い順（同じ深さは連番順）に、各 ExecPlan とその依存先を並べる。"""
    by_id = {r["id"]: r for r in records}
    depth: dict[str, int] = {}


    def deps_of(pid: str) -> list[str]:
        return [x for x in by_id[pid]["depends_on"] if x in by_id]

    # 深さ優先で依存先を1つずつたどり、全依存先の深さが決まってから親の深さを求める（後順）。
    # 再帰しないので、長い依存の鎖でも再帰の上限に当たらない
    for start in sorted(by_id):
        if start in depth:
            continue
        path = [start]
        on_path = {start}  # 今たどっている経路。ここに戻る辺は循環（lint が報告する。表示は止めない）
        frames = [iter(deps_of(start))]
        while frames:
            dep = next(frames[-1], None)
            if dep is None:
                frames.pop()
                pid = path.pop()
                on_path.discard(pid)
                depth[pid] = 1 + max((depth.get(x, 0) for x in deps_of(pid)), default=-1)
            elif dep not in depth and dep not in on_path:
                path.append(dep)
                on_path.add(dep)
                frames.append(iter(deps_of(dep)))
    lines = []
    for r in sorted(records, key=lambda r: (depth[r["id"]], r["id"])):
        head = f"{'  ' * depth[r['id']]}{r['id']} [{r['milestone'] or '-'} {r['status']}] {r['title']}"
        if r["depends_on"]:
            head += f"  ← {', '.join(r['depends_on'])}"
        lines.append(head)
    return "\n".join(lines)


# ---------------------------------------------------------------------------
# CLI
# ---------------------------------------------------------------------------


def default_root() -> Path:
    return Path(__file__).resolve().parents[2]


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(prog="plans.py", description="ExecPlan の書式検査と状態の集計")
    parser.add_argument("--root", type=Path, default=None, help="リポジトリのルート（既定: このスクリプトから見たルート）")
    sub = parser.add_subparsers(dest="command", required=True)
    sub.add_parser("lint", help="書式・依存関係・Milestone・下書きの上限を検査する")
    p_status = sub.add_parser("status", help="ExecPlan ごとの状態を出す")
    p_status.add_argument("--json", action="store_true")
    p_status.add_argument("--milestone")
    p_status.add_argument("--ref", help="作業ツリーではなく、この Git 参照の上のファイルを読む")
    p_ready = sub.add_parser("ready", help="着手できる ExecPlan を出す")
    p_ready.add_argument("--json", action="store_true")
    p_ready.add_argument("--ref", default="origin/main", help="この Git 参照の上のファイルで判定する（既定: origin/main）")
    p_ready.add_argument("--exclude-in-flight", action="store_true",
                         help="open PR（head が plan/{連番3桁}-）のある ExecPlan も除く。gh が要る。判定できなければ終了コード 2")
    p_graph = sub.add_parser("graph", help="依存関係を出す")
    p_graph.add_argument("--ref")
    args = parser.parse_args(argv)
    root = (args.root or default_root()).resolve()

    try:
        if args.command == "lint":
            files, roadmap = read_worktree(root)
            if not files:
                raise PlansError(f"{PLANS_DIR} に ExecPlan が1つも無い")
            problems = lint_texts(files, roadmap)
            todo = [path for path in files if parse_plan(path, files[path]).header.get("Status") == "todo"]
            for path in todo:
                problems += check_todo_size(path, files[path])
            for problem in problems:
                print(problem)
            # 履歴を読めずに止まるときも、ここまでの問題は出しておく
            revisions = check_todo_revisions(root, todo)
            for problem in revisions:
                print(problem)
            problems += revisions
            if problems:
                print(f"\n{len(problems)} 件の問題（{len(files)} 件の ExecPlan を検査）", file=sys.stderr)
                return 1
            # 件数は scripts/verify.sh が検査件数として取り出す（0件の検査を通さないため）
            print(f"問題なし（{len(files)} 件の ExecPlan を検査）")
            return 0

        ref = getattr(args, "ref", None)
        files, roadmap = read_ref(root, ref) if ref is not None else read_worktree(root)
        records = load_records(files, roadmap, f"`{ref}`" if ref else "作業ツリー")
        if args.command == "status":
            if args.milestone:
                records = [r for r in records if r["milestone"] == args.milestone]
            print(json.dumps(records, ensure_ascii=False, indent=2) if args.json else format_table(records))
        elif args.command == "ready":
            stuck = unfinished_on_ref(records)
            if stuck:
                names = ", ".join(f"{r['id']}（{r['status']}）" for r in stuck)
                raise PlansError(
                    f"`{ref or '作業ツリー'}` に作業途中の ExecPlan がある: {names}。途中の PR を誤ってマージしたときは "
                    "PLANS.md「状態の表」の「途中の PR を誤ってマージした」に従って直す"
                )
            records = [r for r in records if is_ready(r)]
            if args.exclude_in_flight:
                busy = in_flight_ids(open_pr_heads(root))
                records = [r for r in records if r["id"] not in busy]
            if args.json:
                print(json.dumps(records, ensure_ascii=False, indent=2))
            else:
                print("\n".join(f"{r['id']} {r['title']}" for r in records) or "着手できる ExecPlan は無い")
        elif args.command == "graph":
            print(format_graph(records))
        return 0
    except PlansError as exc:
        print(f"plans.py: {exc}", file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main())

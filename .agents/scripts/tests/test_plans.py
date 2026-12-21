"""plans.py の単体テスト。

実行: python3 -m unittest discover -s .agents/scripts/tests -v
本物のリポジトリは使わず、一時ディレクトリに ExecPlan とロードマップを置いて --root で指す。
"""

from __future__ import annotations

import contextlib
import io
import json
import os
import subprocess
import sys
import tempfile
import time
import unittest
from unittest import mock
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
REPO_ROOT = Path(__file__).resolve().parents[3]
import plans  # noqa: E402

ROADMAP_TEXT = """# ロードマップ

## 4. マイルストーン詳細

## 4.0 M0. 開発ハーネスの整備

## 4.1 M1. 基盤と主要データ
"""

SECTIONS_BEFORE_PROGRESS = [
    "Purpose / Big Picture",
    "Source Documents",
    "Scope Boundary",
    "Open Questions Check",
    "Terminology Check",
    "Design Priority",
    "Autonomy and Stop Conditions",
    "Quality Gates and Review",
]
SECTIONS_AFTER_PROGRESS = [
    "Surprises & Discoveries",
    "Decision Log",
    "Outcomes & Retrospective",
    "Context and Orientation",
    "Plan of Work",
    "Concrete Steps",
]
SECTIONS_LAST = ["Idempotence and Recovery", "Artifacts and Notes", "Interfaces and Dependencies"]


def make_plan(
    *,
    status: str = "todo",
    milestone: str = "M0",
    depends: str = "なし",
    approved: str | None = None,
    next_actor: str | None = None,
    progress: list[str] | None = None,
    acceptance: list[str] | None = None,
    pr_split: list[str] | None = None,
    header_override: dict[str, str] | None = None,
    drop_section: str | None = None,
) -> str:
    # 既定値は PLANS.md「状態の表」の許される組になるように決める
    if approved is None:
        approved = "未" if status == "todo" else "2026-12-16 someone"
    if next_actor is None:
        next_actor = "なし" if status == "done" else ("human — 着手の了承" if approved == "未" else "AI")
    header = {
        "Status": status,
        "Autonomy Level": "B（実行＋報告）",
        "Scope": "テスト",
        "Excluded": "なし",
        "レビュー強度": "標準 — テスト用",
        "Milestone": milestone,
        "Depends On": depends,
        "Approved": approved,
        "Next Actor": next_actor,
        "GitHub": "未同期",
    }
    header.update(header_override or {})
    out = ["# テスト用の ExecPlan", ""]
    out += [f"{k}: {v}" for k, v in header.items()]
    out.append("")
    for name in SECTIONS_BEFORE_PROGRESS:
        if name != drop_section:
            out += [f"## {name}", "", "本文", ""]
    if pr_split is not None:
        out += ["## PR Split", ""] + pr_split + [""]
    out += ["## Progress", "", "書式の説明文。", ""]
    if progress is None:
        if status == "done":
            progress = ["- [x] U1: （2026-12-16 10:00 JST）最初の単位", "- [x] U2: （2026-12-16 11:00 JST）次の単位"]
        else:
            progress = ["- [ ] U1: 最初の単位", "- [ ] U2: 次の単位"]
    out += progress
    out.append("")
    for name in SECTIONS_AFTER_PROGRESS:
        if name != drop_section:
            out += [f"## {name}", "", "本文", ""]
    out += ["## Validation and Acceptance", ""]
    out += acceptance if acceptance is not None else ["- [U1] 一つ目が動く", "- [U2] 二つ目が動く"]
    out.append("")
    for name in SECTIONS_LAST:
        if name != drop_section:
            out += [f"## {name}", "", "本文", ""]
    return "\n".join(out)


def plans_base() -> str:
    return f"refs/remotes/{plans.REVISION_BASE_REF}"


class RepoTestCase(unittest.TestCase):
    """一時ディレクトリにリポジトリの形を作り、plans.py を --root で動かす。"""

    def setUp(self) -> None:
        self._tmp = tempfile.TemporaryDirectory()
        self.root = Path(self._tmp.name)
        (self.root / plans.PLANS_DIR).mkdir(parents=True)
        roadmap = self.root / plans.ROADMAP
        roadmap.parent.mkdir(parents=True)
        roadmap.write_text(ROADMAP_TEXT, encoding="utf-8")
        # lint は todo の ExecPlan があると origin/main からの履歴を読む。開発者の Git 設定（署名・フック）は継承しない
        self.no_hooks = str(self.root / ".git" / "no-hooks")
        self.git("init", "-q", "-b", "main")
        self.commit("--allow-empty", "-m", "起点")
        self.git("update-ref", plans_base(), "HEAD")

    def git(self, *args: str) -> str:
        return subprocess.run(["git", "-C", str(self.root), *args], check=True, capture_output=True, text=True).stdout.strip()

    def commit(self, *args: str) -> None:
        self.git("-c", "user.name=t", "-c", "user.email=t@example.invalid", "-c", "commit.gpgsign=false",
                 "-c", f"core.hooksPath={self.no_hooks}", "commit", "-q", *args)

    def commit_all(self) -> None:
        self.git("add", "-A")
        self.commit("-m", "x")

    def tearDown(self) -> None:
        self._tmp.cleanup()

    def write(self, name: str, text: str) -> None:
        (self.root / plans.PLANS_DIR / name).write_text(text, encoding="utf-8")

    def run_cli(self, *args: str) -> tuple[int, str, str]:
        out, err = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            code = plans.main(["--root", str(self.root), *args])
        return code, out.getvalue(), err.getvalue()

    def assert_lint_fails(self, needle: str) -> str:
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 1, f"lint が失敗しなかった:\n{out}")
        self.assertIn(needle, out)
        return out


class LintStrictApprovalTest(RepoTestCase):
    """重要・厳格の ExecPlan を AI が了承したらエラー（PLANS.md「レビュー強度」）。"""

    def plan(self, strength: str, approved: str) -> str:
        # 重要の Scope・Excluded はパスの列だけ（PLANS.md「レビュー強度」）。ほかの強度でも同じ形にして揃える
        return make_plan(approved=approved, header_override={"Scope": "`app/`", "Excluded": "なし"}).replace(
            "レビュー強度: 標準 — テスト用", f"レビュー強度: {strength}")

    def test_strict_approved_by_ai_fails(self) -> None:
        for approver in ("AI", "AI（独立レビュー合格）"):
            with self.subTest(approver=approver):
                self.write("plan-003-a.md", self.plan("厳格 — テスト用", f"2026-12-16 {approver}"))
                self.assert_lint_fails("厳格の ExecPlan を AI が了承している")

    def test_important_approved_by_ai_fails(self) -> None:
        for approver in ("AI", "AI（独立レビュー合格）"):
            with self.subTest(approver=approver):
                self.write("plan-003-a.md", self.plan("重要 — テスト用", f"2026-12-16 {approver}"))
                self.assert_lint_fails("重要の ExecPlan を AI が了承している")

    def test_standard_approved_by_ai_and_strict_by_human_pass(self) -> None:
        for strength, approver in (("標準 — テスト用", "AI（独立レビュー合格）"), ("重要 — テスト用", "someone"),
                                   ("厳格 — テスト用", "someone")):
            with self.subTest(strength=strength):
                self.write("plan-003-a.md", self.plan(strength, f"2026-12-16 {approver}"))
                code, out, _ = self.run_cli("lint")
                self.assertEqual(code, 0, out)


class LintImportantFormatTest(RepoTestCase):
    """重要の ExecPlan の Scope・Excluded はパスの列だけ。見えない行区切りはどの ExecPlan にも置かない。"""

    def important(self, **header: str) -> str:
        base = {"レビュー強度": "重要 — テスト用", "Scope": "`app/`・`tests/`", "Excluded": "`docs/`"}
        base.update(header)
        return make_plan(status="in_progress", approved="2026-12-21 someone", header_override=base)

    def test_path_lists_pass(self) -> None:
        for excluded in ("`docs/`", "なし", "`docs/`・`config/auth.php`"):
            with self.subTest(excluded=excluded):
                self.write("plan-003-a.md", self.important(Excluded=excluded))
                code, out, _ = self.run_cli("lint")
                self.assertEqual(code, 0, out)

    def test_prose_fails(self) -> None:
        for key, value in (("Scope", "`app/`（`app/Auth/` を除く）"), ("Scope", "テスト"), ("Scope", "なし"),
                           ("Excluded", "`docs/`、`config/`"), ("Excluded", "`Scope Boundary` の「やらないこと」")):
            with self.subTest(key=key, value=value):
                self.write("plan-003-a.md", self.important(**{key: value}))
                self.assert_lint_fails(f"重要の ExecPlan の {key} はバッククォートのパスを")

    def test_standard_and_strict_keep_prose(self) -> None:
        for strength in ("標準 — テスト用", "厳格 — テスト用"):
            with self.subTest(strength=strength):
                self.write("plan-003-a.md", self.important(**{"レビュー強度": strength, "Scope": "`app/`（一部）"}))
                code, out, _ = self.run_cli("lint")
                self.assertEqual(code, 0, out)

    def test_invisible_line_breaks_fail(self) -> None:
        for char in ("\f", "\v", "\u2028", "\u2029", "\x85", "\x1c"):
            with self.subTest(char=repr(char)):
                self.write("plan-003-a.md", make_plan().replace("# テスト用の ExecPlan", "# テスト用の ExecPlan" + char))
                self.assert_lint_fails("制御文字や Unicode の行区切り")


class ApprovalViewTest(unittest.TestCase):
    """approval_view の了承の範囲（merge-pr.sh の自律マージの条件 7。agent-authority.md）。"""

    HEADER = {"レビュー強度": "重要 — テスト用", "Scope": "`app/`・`tests/`", "Excluded": "`docs/`"}

    def view(self, text: str) -> dict:
        return plans.approval_view(".agents/plans/plan-003-a.md", text)

    def base(self) -> str:
        return make_plan(status="in_progress", approved="2026-12-21 someone", header_override=self.HEADER)

    def done(self) -> str:
        return make_plan(status="done", approved="2026-12-21 someone", header_override=self.HEADER)

    def test_reads_values(self) -> None:
        v = self.view(self.base())
        self.assertEqual(v["problems"], [])
        self.assertEqual((v["strength"], v["approved"], v["status"], v["next_actor"]), ("重要", "2026-12-21 someone", "in_progress", "AI"))
        self.assertEqual((v["scope"], v["excluded"], v["cancelled"]), (["app/", "tests/"], ["docs/"], []))

    def test_state_and_records_are_outside_the_approval(self) -> None:
        done = self.done().replace("## Decision Log\n\n本文", "## Decision Log\n\n本文\n- 記録を足した")
        done = done.replace("GitHub: 未同期", "GitHub: Issue #12")
        self.assertEqual(self.view(self.base())["approved_text"], self.view(done)["approved_text"])

    def test_other_changes_are_inside_the_approval(self) -> None:
        cases = {
            "受け入れ条件": ("- [U1] 一つ目が動く", "- [U1] 一つ目がだいたい動く"),
            "停止条件の本文": ("## Autonomy and Stop Conditions\n\n本文", "## Autonomy and Stop Conditions\n\n止まらない"),
            "見出しの空白": ("## Autonomy and Stop Conditions", "##  Autonomy and Stop Conditions"),
            "Approved": ("Approved: 2026-12-21 someone", "Approved: 2026-12-22 someone"),
            "Scope": ("`app/`・`tests/`", "`app/`・`tests/`・`lang/`"),
            "記録の節の見出し": ("## Decision Log", "## Decision log"),
            "記録の節の後ろに節を足す": ("## Decision Log\n\n本文", "## Decision Log\n\n本文\n\n## 足した節\n\n本文"),
        }
        base = self.view(self.base())["approved_text"]
        for name, (old, new) in cases.items():
            with self.subTest(name=name):
                text = self.done()
                self.assertEqual(text.count(old), 1, old)
                self.assertNotEqual(base, self.view(text.replace(old, new))["approved_text"])

    def test_cancelled_units(self) -> None:
        text = self.done().replace("（2026-12-16 11:00 JST）次の単位", "（2026-12-16 11:00 JST）やめた。理由: 重い")
        self.assertEqual(self.view(text)["cancelled"], ["U2"])

    def test_body_problems(self) -> None:
        # Progress は記録の節で了承の本文の外。単位の増減と未完了の done は check_body の問題で止める（merge-pr.sh は読めないとして人のマージ）
        unit2 = "- [x] U2: （2026-12-16 11:00 JST）次の単位"
        cases = {
            "単位の行を消して done": (unit2 + "\n", ""),
            "受け入れ条件の無い単位を足して done": (unit2, unit2 + "\n- [x] U3: （2026-12-16 12:00 JST）足した単位"),
            "未完了の単位が残る done": (unit2, "- [ ] U2: 次の単位"),
        }
        for name, (old, new) in cases.items():
            with self.subTest(name=name):
                text = self.done()
                self.assertEqual(text.count(old), 1, old)
                self.assertTrue(self.view(text.replace(old, new))["problems"])

    def test_record_heading_position_is_inside_the_approval(self) -> None:
        # 見出しの行は了承の本文に残す。記録の節を別の位置へ動かせば違う
        text = self.done()
        moved = text.replace("## Decision Log\n\n本文\n\n", "").replace("## Context and Orientation", "## Decision Log\n\n本文\n\n## Context and Orientation")
        self.assertNotEqual(text, moved)
        self.assertNotEqual(self.view(text)["approved_text"], self.view(moved)["approved_text"])

    def test_problems_and_strength(self) -> None:
        self.assertTrue(self.view(self.base().replace("`app/`・`tests/`", "app 以下"))["problems"])
        self.assertIsNone(self.view(make_plan(header_override={"レビュー強度": "重要じゃない — テスト用"}))["strength"])


class LintValidTest(RepoTestCase):
    def test_valid_plan_passes(self) -> None:
        self.write("plan-003-valid.md", make_plan())
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)
        # 検査した ExecPlan の数を出す（scripts/verify.sh が検査件数として取り出す。ExecPlan 004 U1）
        self.assertEqual(out, "問題なし（1 件の ExecPlan を検査）\n")

    def test_count_matches_number_of_plans(self) -> None:
        self.write("plan-003-valid.md", make_plan())
        self.write("plan-004-valid.md", make_plan())
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)
        self.assertEqual(out, "問題なし（2 件の ExecPlan を検査）\n")

    def test_done_unit_with_timestamp_passes(self) -> None:
        self.write(
            "plan-003-valid.md",
            make_plan(progress=["- [x] U1: （2026-12-16 10:00 JST）終えた。検証: 通過。", "- [ ] U2: 次の単位"]),
        )
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_legacy_done_plan_with_placeholders_passes(self) -> None:
        legacy = "\n".join(
            ["# 古い ExecPlan", "", "Status: done", "Autonomy Level: -", "Scope: -", "Excluded: -", "レビュー強度: -",
             "Milestone: -", "Depends On: なし", "Approved: -", "Next Actor: なし", "GitHub: 未同期", "", "## Progress", "",
             "- [x] （2026-04-04 07:18Z）昔の書式の行"]
        )
        self.write("plan-001-legacy.md", legacy)
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_empty_plans_dir_is_an_error(self) -> None:
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("1つも無い", err)


class LintHeaderTest(RepoTestCase):
    def test_missing_header(self) -> None:
        self.write("plan-003-x.md", "# タイトル\n\n本文\n")
        out = self.assert_lint_fails("状態行")
        self.assertIn("plan-003-x.md:3:", out)

    def test_header_out_of_order(self) -> None:
        text = make_plan().replace("Scope: テスト\nExcluded: なし", "Excluded: なし\nScope: テスト")
        self.write("plan-003-x.md", text)
        out = self.assert_lint_fails("`Scope: …`")
        self.assertIn("plan-003-x.md:5:", out)

    def test_unknown_status(self) -> None:
        self.write("plan-003-x.md", make_plan(status="merged"))
        out = self.assert_lint_fails("Status は")
        self.assertIn("plan-003-x.md:3:", out)

    def test_bad_approved(self) -> None:
        self.write("plan-003-x.md", make_plan(approved="了承済み"))
        out = self.assert_lint_fails("Approved は")
        self.assertIn("plan-003-x.md:10:", out)

    def test_bad_next_actor(self) -> None:
        self.write("plan-003-x.md", make_plan(next_actor="人"))
        out = self.assert_lint_fails("Next Actor は")
        self.assertIn("plan-003-x.md:11:", out)

    def test_done_requires_next_actor_none(self) -> None:
        self.write("plan-003-x.md", make_plan(status="done", next_actor="AI"))
        self.assert_lint_fails("状態の組が状態の表に無い")
    def test_next_actor_none_requires_done(self) -> None:
        self.write("plan-003-x.md", make_plan(next_actor="なし"))
        self.assert_lint_fails("状態の組が状態の表に無い")
    def test_strength_needs_reason(self) -> None:
        self.write("plan-003-x.md", make_plan(header_override={"レビュー強度": "厳格"}))
        self.assert_lint_fails("レビュー強度は")

    def test_bad_depends_format(self) -> None:
        self.write("plan-003-x.md", make_plan(depends="3,4"))
        self.assert_lint_fails("Depends On は")

    def test_placeholder_not_allowed_for_strict_plan(self) -> None:
        self.write("plan-003-x.md", make_plan(approved="-"))
        self.assert_lint_fails("Approved は")

    def test_legacy_exception_requires_done(self) -> None:
        legacy = make_plan(status="todo", header_override={"Autonomy Level": "-"})
        self.write("plan-001-x.md", legacy)
        out = self.assert_lint_fails("`Status: done` に限る")
        self.assertIn("Autonomy Level は", out)


class LintFilenameTest(RepoTestCase):
    def test_filename_without_prefix(self) -> None:
        self.write("003-x.md", make_plan())
        out = self.assert_lint_fails("ファイル名")
        self.assertIn("003-x.md:1:", out)

    def test_filename_with_uppercase(self) -> None:
        self.write("plan-003-Bad.md", make_plan())
        self.assert_lint_fails("ファイル名")

    def test_duplicate_id(self) -> None:
        self.write("plan-003-a.md", make_plan())
        self.write("plan-003-b.md", make_plan())
        self.assert_lint_fails("連番 003 が")


class LintBodyTest(RepoTestCase):
    def test_missing_required_section(self) -> None:
        self.write("plan-003-x.md", make_plan(drop_section="Decision Log"))
        self.assert_lint_fails("必須の節 `## Decision Log` が無い")

    def test_progress_line_without_unit_id(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] 単位番号の無い行"], acceptance=[]))
        out = self.assert_lint_fails("Progress の行は")
        self.assertRegex(out, r"plan-003-x\.md:\d+: Progress の行は")

    def test_done_unit_without_timestamp(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [x] U1: 終えた", "- [ ] U2: 次"]))
        self.assert_lint_fails("（YYYY-MM-DD HH:MM JST）")

    def test_wrapped_unit_line(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: 最初の単位", "  折り返した2行目", "- [ ] U2: 次"]))
        self.assert_lint_fails("折り返し・別の記法を使わない")

    def test_unit_numbering(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: 一", "- [ ] U3: 三"], acceptance=["- [U1] a", "- [U3] c"]))
        self.assert_lint_fails("U1 から順に")

    def test_unit_without_acceptance(self) -> None:
        self.write("plan-003-x.md", make_plan(acceptance=["- [U1] 一つ目だけ"]))
        self.assert_lint_fails("U2 に受け入れ条件")

    def test_acceptance_for_unknown_unit(self) -> None:
        self.write("plan-003-x.md", make_plan(acceptance=["- [U1] a", "- [U2] b", "- [U9] 存在しない単位"]))
        self.assert_lint_fails("U9 が Progress に無い")

    def test_acceptance_line_without_unit(self) -> None:
        self.write("plan-003-x.md", make_plan(acceptance=["- [U1] a", "- [U2] b", "- 単位の無い条件"]))
        self.assert_lint_fails("`- [U<n>] …` で始める")

    def test_no_units(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=[], acceptance=[]))
        self.assert_lint_fails("単位（`- [ ] U1: …`）が1つも無い")

    def test_pr_split_valid(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U1（前半）", "- PR2: U2-U2"]))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_pr_split_prose_is_rejected(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["1つの PR に収める。"]))
        self.assert_lint_fails("`PR Split` の行は")

    def test_pr_split_missing_unit(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U1"]))
        self.assert_lint_fails("どの PR にも入っていない単位がある: U2")

    def test_pr_split_overlap(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U1-U2", "- PR2: U2"]))
        self.assert_lint_fails("U2 が複数の PR に入っている")


class LintCollectionTest(RepoTestCase):
    def test_missing_dependency(self) -> None:
        self.write("plan-003-x.md", make_plan(depends="099"))
        out = self.assert_lint_fails("依存先 099 の ExecPlan が無い")
        self.assertIn("plan-003-x.md:9:", out)

    def test_self_dependency(self) -> None:
        self.write("plan-003-x.md", make_plan(depends="003"))
        self.assert_lint_fails("自分自身（003）に依存している")

    def test_three_way_cycle(self) -> None:
        self.write("plan-003-a.md", make_plan(depends="005"))
        self.write("plan-004-b.md", make_plan(depends="003"))
        self.write("plan-005-c.md", make_plan(depends="004"))
        out = self.assert_lint_fails("依存が循環している")
        self.assertEqual(out.count("循環"), 1, out)

    def test_unknown_milestone(self) -> None:
        self.write("plan-003-x.md", make_plan(milestone="M9"))
        out = self.assert_lint_fails("Milestone `M9` がロードマップ")
        self.assertIn("plan-003-x.md:8:", out)

    def test_missing_roadmap(self) -> None:
        (self.root / plans.ROADMAP).unlink()
        self.write("plan-003-x.md", make_plan())
        self.assert_lint_fails("ロードマップが無い")


class StatusAndGraphTest(RepoTestCase):
    def setUp(self) -> None:
        super().setUp()
        self.write("plan-003-a.md", make_plan(status="done", next_actor="なし", approved="2026-12-16 someone"))
        self.write(
            "plan-004-b.md",
            make_plan(depends="003", milestone="M1", header_override={"GitHub": "Issue #12"}, pr_split=["- PR1: U1", "- PR2: U2"]),
        )
        self.write("plan-005-c.md", make_plan(depends="003, 004", milestone="M1"))

    def test_status_json_schema(self) -> None:
        code, out, _ = self.run_cli("status", "--json")
        self.assertEqual(code, 0)
        records = json.loads(out)
        self.assertEqual([r["id"] for r in records], ["003", "004", "005"])
        rec = records[1]
        for key in ("id", "path", "title", "status", "milestone", "depends_on", "deps_satisfied", "approved",
                    "next_actor", "next_actor_reason", "review_strength", "github_issue", "units", "pr_split"):
            self.assertIn(key, rec)
        self.assertEqual(rec["depends_on"], ["003"])
        self.assertTrue(rec["deps_satisfied"])
        self.assertEqual(rec["next_actor"], "human")
        self.assertEqual(rec["next_actor_reason"], "着手の了承")
        self.assertEqual(rec["review_strength"], "標準")
        self.assertEqual(rec["units"][0], {"id": "U1", "done": False, "text": "最初の単位"})
        self.assertEqual(records[0]["units"][0]["done"], True)
        self.assertEqual(records[1]["github_issue"], 12)
        self.assertEqual(records[1]["pr_split"], [{"name": "PR1", "units": ["U1"]}, {"name": "PR2", "units": ["U2"]}])
        self.assertIsNone(records[2]["github_issue"])
        self.assertEqual(records[2]["pr_split"], [])
        self.assertFalse(records[2]["deps_satisfied"])
        self.assertIsNone(records[0]["next_actor"])

    def test_status_milestone_filter(self) -> None:
        code, out, _ = self.run_cli("status", "--json", "--milestone", "M1")
        self.assertEqual([r["id"] for r in json.loads(out)], ["004", "005"])

    def test_graph_orders_by_depth(self) -> None:
        code, out, _ = self.run_cli("graph")
        self.assertEqual(code, 0)
        lines = out.strip().split("\n")
        self.assertTrue(lines[0].startswith("003 "))
        self.assertTrue(lines[1].startswith("  004 ") and lines[1].endswith("← 003"))
        self.assertTrue(lines[2].startswith("    005 ") and lines[2].endswith("← 003, 004"))


class ReadyTest(RepoTestCase):
    """一時 Git リポジトリの main 上のファイルで判定することを確かめる。"""

    def setUp(self) -> None:
        super().setUp()
        self.git("update-ref", "-d", plans_base())  # 参照が無い状態から始め、要るテストが自分で作る
        # --exclude-in-flight は origin の URL から gh pr list の取得先（owner/name）を求める
        self.git("remote", "add", "origin", "https://github.com/o/r.git")

    def test_fixture_commit_ignores_signing_and_hooks(self) -> None:
        # 署名が必須で署名プログラムが無い、pre-commit フックが失敗する、の両方でもフィクスチャはコミットできる
        self.git("config", "commit.gpgsign", "true")
        self.git("config", "gpg.program", "false")
        hook = self.root / ".git" / "hooks" / "pre-commit"
        hook.parent.mkdir(parents=True, exist_ok=True)
        hook.write_text("#!/bin/sh\nexit 1\n", encoding="utf-8")
        hook.chmod(0o755)
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        self.commit_all()
        self.assertEqual(self.ready_ids(), ["003"])

    def test_empty_ref_is_an_error(self) -> None:
        # シェル変数が空のまま `--ref "$REF"` を渡しても、作業ツリーで代用しない
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        self.commit_all()
        for command in ("ready", "status", "graph"):
            with self.subTest(command=command):
                code, _, err = self.run_cli(command, "--ref", "")
                self.assertEqual(code, 2)
                self.assertIn("--ref が空", err)

    def test_roadmap_directory_on_ref_is_not_reported_as_missing(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        (self.root / plans.ROADMAP).unlink()
        (self.root / plans.ROADMAP).mkdir()
        (self.root / plans.ROADMAP / "x.md").write_text("x\n", encoding="utf-8")
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "main")
        self.assertEqual(code, 2)
        self.assertIn("ファイルではない", err)

    def test_undecodable_roadmap_on_ref_is_reported_as_unreadable(self) -> None:
        # ロードマップが無いことと、読めないことを分ける（元の診断を返す）
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        (self.root / plans.ROADMAP).write_bytes(b"\xff\xfe")
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "main")
        self.assertEqual(code, 2)
        self.assertIn("UTF-8 として読めない", err)
        self.assertNotIn("ロードマップが無い", err)

    def ready_ids(self, ref: str = "main") -> list[str]:
        code, out, err = self.run_cli("ready", "--json", "--ref", ref)
        self.assertEqual(code, 0, err)
        return [r["id"] for r in json.loads(out)]

    def ready_in_flight(self, prs) -> tuple[int, str, str]:
        fixture = self.root / "gh-prs.json"
        fixture.write_text(prs if isinstance(prs, str) else json.dumps(prs), encoding="utf-8")
        with mock.patch.dict(os.environ, {plans.GH_FIXTURE_ENV: str(fixture)}):
            return self.run_cli("ready", "--json", "--ref", "main", "--exclude-in-flight")

    def two_ready_plans(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        self.write("plan-005-b.md", make_plan(approved="2026-12-16 someone"))
        self.commit_all()

    def test_exclude_in_flight_drops_plans_with_open_pr(self) -> None:
        self.two_ready_plans()
        prs = [{"headRefName": "plan/005-b", "isCrossRepository": False},
               {"headRefName": "docs/x", "isCrossRepository": False}]
        code, out, err = self.ready_in_flight(prs)
        self.assertEqual(code, 0, err)
        self.assertEqual([r["id"] for r in json.loads(out)], ["003"])
        self.assertEqual(self.ready_ids(), ["003", "005"])  # 付けなければ残る

    def run_with_fake_gh(self, stdout: str, keep_env: tuple = ()) -> tuple[int, str, str, list]:
        # gh だけを差し替え、渡った引数を控える（git は本物）。フィクスチャの環境変数は外す
        env = {k: v for k, v in os.environ.items()
               if k != plans.GH_FIXTURE_ENV and (k not in ("GH_REPO", "GH_HOST") or k in keep_env)}
        calls: list = []
        real_run = subprocess.run

        def fake(cmd, *a, **kw):
            if cmd and cmd[0] == "gh":
                calls.append((list(cmd), kw))
                return subprocess.CompletedProcess(cmd, 0, stdout=stdout, stderr="")
            return real_run(cmd, *a, **kw)

        with mock.patch.dict(os.environ, env, clear=True), mock.patch.object(plans.subprocess, "run", side_effect=fake):
            code, out, err = self.run_cli("ready", "--json", "--ref", "main", "--exclude-in-flight")
        return code, out, err, calls

    def test_exclude_in_flight_reads_past_the_default_30(self) -> None:
        # gh の既定の上限（30件）で切ると、31件目以降の作業中を見落とす。gh に渡す引数そのものを確かめる
        self.two_ready_plans()
        prs = [{"headRefName": f"docs/x{i}", "isCrossRepository": False} for i in range(40)]
        prs.append({"headRefName": "plan/005-b-pr2", "isCrossRepository": False})
        code, out, err, calls = self.run_with_fake_gh(json.dumps(prs))
        self.assertEqual(code, 0, err)
        self.assertEqual([r["id"] for r in json.loads(out)], ["003"])
        self.assertEqual(len(calls), 1)
        cmd, kw = calls[0]
        self.assertEqual(cmd[:3], ["gh", "pr", "list"])
        self.assertEqual(cmd[cmd.index("--limit") + 1], str(plans.GH_PR_LIMIT))
        self.assertEqual(cmd[cmd.index("--state") + 1], "open")
        self.assertEqual(cmd[cmd.index("--json") + 1], "headRefName,isCrossRepository")
        self.assertGreater(plans.GH_PR_LIMIT, 30)
        self.assertIn("timeout", kw)

    def test_exclude_in_flight_pins_the_repo_to_origin(self) -> None:
        # GH_REPO が別のリポジトリを指しても、取得先は origin の owner/name（--repo）に固定する
        self.two_ready_plans()
        prs = [{"headRefName": "plan/005-b", "isCrossRepository": False}]
        with mock.patch.dict(os.environ, {"GH_REPO": "other/elsewhere", "GH_HOST": "example.invalid"}):
            code, out, err, calls = self.run_with_fake_gh(json.dumps(prs), keep_env=("GH_REPO", "GH_HOST"))
        self.assertEqual(code, 0, err)
        self.assertEqual([r["id"] for r in json.loads(out)], ["003"])
        cmd, kw = calls[0]
        self.assertEqual(cmd[cmd.index("--repo") + 1], "github.com/o/r")
        self.assertNotIn("GH_REPO", kw["env"])
        self.assertNotIn("GH_HOST", kw["env"])

    def test_exclude_in_flight_stops_when_origin_is_not_github(self) -> None:
        self.two_ready_plans()
        for name, setup in (("origin が無い", ("remote", "remove", "origin")),
                            ("GitHub でない", ("remote", "set-url", "origin", "https://example.invalid/o/r.git"))):
            with self.subTest(name=name):
                self.git(*setup)
                code, out, err, calls = self.run_with_fake_gh("[]")
                self.assertEqual(code, 2)
                self.assertEqual(out, "")
                self.assertIn("owner/name を求められない", err)
                self.assertEqual(calls, [])
                if name == "origin が無い":
                    self.git("remote", "add", "origin", "https://github.com/o/r.git")

    def test_exclude_in_flight_stops_on_undecodable_fixture(self) -> None:
        self.two_ready_plans()
        fixture = self.root / "gh-prs.json"
        fixture.write_bytes(b"\xff")
        with mock.patch.dict(os.environ, {plans.GH_FIXTURE_ENV: str(fixture)}):
            code, out, err = self.run_cli("ready", "--json", "--ref", "main", "--exclude-in-flight")
        self.assertEqual(code, 2)
        self.assertEqual(out, "")
        self.assertIn("読めない", err)

    def test_exclude_in_flight_stops_when_gh_cannot_start(self) -> None:
        self.two_ready_plans()
        env = {k: v for k, v in os.environ.items() if k != plans.GH_FIXTURE_ENV}
        real_run = subprocess.run

        def denied(cmd, *a, **kw):
            if cmd and cmd[0] == "gh":
                raise PermissionError(13, "Permission denied", "gh")
            return real_run(cmd, *a, **kw)

        with mock.patch.dict(os.environ, env, clear=True), mock.patch.object(plans.subprocess, "run", side_effect=denied):
            code, out, err = self.run_cli("ready", "--json", "--ref", "main", "--exclude-in-flight")
        self.assertEqual(code, 2)
        self.assertEqual(out, "")
        self.assertIn("gh を起動できない", err)

    def test_exclude_in_flight_passes_just_below_the_limit(self) -> None:
        self.two_ready_plans()
        prs = [{"headRefName": f"docs/{i}", "isCrossRepository": False} for i in range(plans.GH_PR_LIMIT - 1)]
        code, out, err = self.ready_in_flight(prs)
        self.assertEqual(code, 0, err)
        self.assertEqual([r["id"] for r in json.loads(out)], ["003", "005"])

    def test_exclude_in_flight_announces_the_fixture(self) -> None:
        self.two_ready_plans()
        _, _, err = self.ready_in_flight([])
        self.assertIn(plans.GH_FIXTURE_ENV, err)

    def test_exclude_in_flight_stops_when_gh_hangs(self) -> None:
        self.two_ready_plans()
        env = {k: v for k, v in os.environ.items() if k != plans.GH_FIXTURE_ENV}
        real_run = subprocess.run

        def hangs(cmd, *a, **kw):
            if cmd and cmd[0] == "gh":
                raise subprocess.TimeoutExpired(cmd, kw.get("timeout"))
            return real_run(cmd, *a, **kw)

        with mock.patch.dict(os.environ, env, clear=True), mock.patch.object(plans.subprocess, "run", side_effect=hangs):
            code, out, err = self.run_cli("ready", "--json", "--ref", "main", "--exclude-in-flight")
        self.assertEqual(code, 2)
        self.assertEqual(out, "")
        self.assertIn("終わらない", err)

    def test_exclude_in_flight_ignores_fork_and_other_prefixes(self) -> None:
        self.two_ready_plans()
        prs = [{"headRefName": "plan/005-b", "isCrossRepository": True},
               {"headRefName": "execplan/003-a", "isCrossRepository": False},
               {"headRefName": "plan/03-a", "isCrossRepository": False}]
        code, out, err = self.ready_in_flight(prs)
        self.assertEqual(code, 0, err)
        self.assertEqual([r["id"] for r in json.loads(out)], ["003", "005"])

    def test_exclude_in_flight_stops_when_it_cannot_tell(self) -> None:
        self.two_ready_plans()
        cases = {
            "JSON でない": "not json",
            "形が違う": json.dumps([{"headRefName": "plan/005-b"}]),
            "配列でない": json.dumps({"headRefName": "plan/005-b", "isCrossRepository": False}),
            "上限に達した": json.dumps([{"headRefName": f"docs/{i}", "isCrossRepository": False}
                                        for i in range(plans.GH_PR_LIMIT)]),
        }
        for name, raw in cases.items():
            with self.subTest(name=name):
                code, out, _ = self.ready_in_flight(raw)
                self.assertEqual(code, 2)
                self.assertEqual(out, "")
        with mock.patch.dict(os.environ, {plans.GH_FIXTURE_ENV: str(self.root / "missing.json")}):
            code, _, err = self.run_cli("ready", "--json", "--ref", "main", "--exclude-in-flight")
        self.assertEqual(code, 2)
        self.assertIn("読めない", err)

    def test_exclude_in_flight_stops_when_gh_fails_or_is_missing(self) -> None:
        self.two_ready_plans()
        env = {k: v for k, v in os.environ.items() if k != plans.GH_FIXTURE_ENV}
        real_run = subprocess.run

        def gh_fails(cmd, *a, **kw):
            if cmd and cmd[0] == "gh":
                return subprocess.CompletedProcess(cmd, 1, stdout="", stderr="gh: not logged in")
            return real_run(cmd, *a, **kw)

        with mock.patch.dict(os.environ, env, clear=True), mock.patch.object(plans.subprocess, "run", side_effect=gh_fails):
            code, _, err = self.run_cli("ready", "--json", "--ref", "main", "--exclude-in-flight")
        self.assertEqual(code, 2)
        self.assertIn("gh pr list が失敗した", err)

        def no_gh(cmd, *a, **kw):
            if cmd and cmd[0] == "gh":
                raise FileNotFoundError("gh")
            return real_run(cmd, *a, **kw)

        with mock.patch.dict(os.environ, env, clear=True), mock.patch.object(plans.subprocess, "run", side_effect=no_gh):
            code, _, err = self.run_cli("ready", "--json", "--ref", "main", "--exclude-in-flight")
        self.assertEqual(code, 2)
        self.assertIn("gh が要る", err)

    def test_ready_requires_dependency_done_on_ref(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone", next_actor="human — 初期設定"))
        self.write("plan-004-b.md", make_plan(depends="003", approved="2026-12-16 someone"))
        self.commit_all()
        self.assertEqual(self.ready_ids(), [])
        # 作業ツリーで done にしても、main に入るまでは ready にならない
        self.write("plan-003-a.md", make_plan(status="done", next_actor="なし", approved="2026-12-16 someone"))
        self.assertEqual(self.ready_ids(), [])
        self.commit_all()
        self.assertEqual(self.ready_ids(), ["004"])

    def test_unapproved_is_not_ready(self) -> None:
        self.write("plan-003-a.md", make_plan())
        self.commit_all()
        self.assertEqual(self.ready_ids(), [])

    def test_approved_todo_waiting_for_human_is_not_ready(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone", next_actor="human — 初期設定"))
        self.write("plan-004-b.md", make_plan(approved="2026-12-16 someone"))
        self.commit_all()
        self.assertEqual(self.ready_ids(), ["004"])
    def test_paused_waiting_for_human_on_ref_is_not_ready(self) -> None:
        # 判断待ちのまま誤ってマージされても判断待ちを解かない。止めずに対象から外すだけ
        self.write("plan-003-a.md", make_plan(status="paused", next_actor="human — 判断待ち"))
        self.write("plan-004-b.md", make_plan(approved="2026-12-16 someone"))
        self.commit_all()
        self.assertEqual(self.ready_ids(), ["004"])

    def test_paused_for_ai_is_ready(self) -> None:
        self.write("plan-003-a.md", make_plan(status="paused"))
        self.commit_all()
        self.assertEqual(self.ready_ids(), ["003"])
    def test_in_progress_on_ref_is_an_error(self) -> None:
        # 途中の PR を誤ってマージしたときは、着手できる ExecPlan を推測せずに止める
        self.write("plan-003-a.md", make_plan(status="in_progress"))
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "main")
        self.assertEqual(code, 2)
        self.assertIn("作業途中の ExecPlan がある: 003（in_progress）", err)
    def test_default_ref_is_origin_main(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        self.commit_all()
        code, _, err = self.run_cli("ready")
        self.assertEqual(code, 2)
        self.assertIn("`origin/main` が無い", err)
        self.git("update-ref", "refs/remotes/origin/main", "HEAD")
        code, out, _ = self.run_cli("ready", "--json")
        self.assertEqual(code, 0)
        self.assertEqual([r["id"] for r in json.loads(out)], ["003"])

    def test_duplicate_ids_on_ref_are_an_error(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        self.write("plan-003-b.md", make_plan(status="done", next_actor="なし", approved="2026-12-16 someone"))
        self.write("plan-004-c.md", make_plan(depends="003", approved="2026-12-16 someone"))
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "main")
        self.assertEqual(code, 2)
        self.assertIn("連番 003 が", err)

    def test_non_ascii_filename_on_ref_is_checked(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        self.write("plan-004-日本語.md", "壊れた中身\n")
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "main")
        self.assertEqual(code, 2)
        self.assertIn("plan-004-日本語.md", err)

    def test_non_plan_entry_on_ref_is_an_error(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        (self.root / plans.PLANS_DIR / "archive").mkdir()
        (self.root / plans.PLANS_DIR / "archive" / "plan-009-old.md").write_text("x\n", encoding="utf-8")
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "main")
        self.assertEqual(code, 2)
        self.assertIn("archive", err)

    def test_missing_roadmap_on_ref_is_an_error(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        (self.root / plans.ROADMAP).unlink()
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "main")
        self.assertEqual(code, 2)
        self.assertIn("ロードマップが無い", err)

    def test_missing_ref_is_an_error(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone"))
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "origin/main")
        self.assertEqual(code, 2)
        self.assertIn("作業ツリーでは代用しない", err)

    def test_unreadable_plan_on_ref_is_an_error(self) -> None:
        self.write("plan-003-a.md", "# 状態行の無い ExecPlan\n")
        self.commit_all()
        code, _, err = self.run_cli("ready", "--ref", "main")
        self.assertEqual(code, 2)
        self.assertIn("書式検査を通らないため集計しない", err)


class LintReviewFindingsTest(RepoTestCase):
    """独立レビューで見つかった「落とすべきものを通す」穴を塞いだことを確かめる。"""

    def test_bullet_star_checkbox_in_progress(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "- [ ] U2: b", "* [ ] U3: c"]))
        self.assert_lint_fails("実際: `* [ ] U3: c`")

    def test_numbered_checkbox_in_progress(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "- [ ] U2: b", "1. [ ] U3: c"]))
        self.assert_lint_fails("実際: `1. [ ] U3: c`")

    def test_dash_without_space_in_progress(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "- [ ] U2: b", "-[ ] U3: c"]))
        self.assert_lint_fails("実際: `-[ ] U3: c`")

    def test_indented_unit_after_blank_line(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "- [ ] U2: b", "", "  - [ ] U3: c"]))
        self.assert_lint_fails("実際: `  - [ ] U3: c`")

    def test_unindented_continuation_line(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "続きの行", "- [ ] U2: b"]))
        self.assert_lint_fails("実際: `続きの行`")

    def test_paragraph_before_first_unit_is_allowed(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["説明の段落。", "", "- [ ] U1: a", "- [ ] U2: b"]))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_heading_inside_code_fence_is_not_a_section(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "```", "## メモ", "```", "- [ ] U2: b"]))
        out = self.assert_lint_fails("実際: ````")
        self.assertNotIn("U2 に受け入れ条件", out)

    def test_done_with_unchecked_unit(self) -> None:
        self.write("plan-003-x.md", make_plan(status="done", next_actor="なし", progress=["- [x] U1: （2026-12-16 10:00 JST）a", "- [ ] U2: b"]))
        self.assert_lint_fails("`Status: done` なのに U2 が未完了")

    def test_filled_section_empty(self) -> None:
        text = make_plan().replace("## Quality Gates and Review\n\n本文\n", "## Quality Gates and Review\n\n")
        self.write("plan-003-x.md", text)
        self.assert_lint_fails("`## Quality Gates and Review` の中身が空")

    def test_scope_placeholder_for_strict_plan(self) -> None:
        self.write("plan-003-x.md", make_plan(header_override={"Scope": "-"}))
        self.assert_lint_fails("Scope を空や `-` にしない")

    def test_empty_excluded(self) -> None:
        self.write("plan-003-x.md", make_plan(header_override={"Excluded": ""}))
        self.assert_lint_fails("Excluded を空や `-` にしない")

    def test_reversed_pr_range(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U1-U2", "- PR2: U2-U1"]))
        self.assert_lint_fails("範囲 U2-U1 が逆順")

    def test_impossible_approved_date(self) -> None:
        self.write("plan-003-x.md", make_plan(approved="9999-99-99 x"))
        self.assert_lint_fails("Approved は")

    def test_impossible_unit_timestamp(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [x] U1: （2026-99-99 99:99 JST）a", "- [ ] U2: b"]))
        self.assert_lint_fails("実在する日時")

    def test_duplicate_dependency(self) -> None:
        self.write("plan-003-a.md", make_plan())
        self.write("plan-004-b.md", make_plan(depends="003, 003"))
        self.assert_lint_fails("同じ連番が重複")

    def test_second_status_line(self) -> None:
        text = make_plan().replace("GitHub: 未同期\n", "GitHub: 未同期\nStatus: done\n")
        self.write("plan-003-x.md", text)
        self.assert_lint_fails("3〜12行目に1つずつ")

    def test_non_plan_file_in_plans_dir(self) -> None:
        self.write("plan-003-x.md", make_plan())
        self.write("plan-004-y.markdown", make_plan())
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("plan-004-y.markdown", err)

    def test_subdirectory_in_plans_dir(self) -> None:
        self.write("plan-003-x.md", make_plan())
        (self.root / plans.PLANS_DIR / "archive").mkdir()
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("archive", err)

    def test_invalid_utf8(self) -> None:
        (self.root / plans.PLANS_DIR / "plan-003-x.md").write_bytes(b"# \xff\xfe\n")
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("UTF-8", err)


class LintMoreRulesTest(RepoTestCase):
    """実装した規則それぞれに、崩れた入力で落ちるテストを1つずつ置く。"""

    def test_bad_milestone_format(self) -> None:
        self.write("plan-003-x.md", make_plan(milestone="m0"))
        self.assert_lint_fails("Milestone は `M<数字>` か `-`")

    def test_bad_github_line(self) -> None:
        self.write("plan-003-x.md", make_plan(header_override={"GitHub": "#12"}))
        self.assert_lint_fails("GitHub は")

    def test_bad_autonomy(self) -> None:
        self.write("plan-003-x.md", make_plan(header_override={"Autonomy Level": "D"}))
        self.assert_lint_fails("Autonomy Level は")

    def test_duplicate_heading(self) -> None:
        self.write("plan-003-x.md", make_plan() + "\n## Decision Log\n\n重複\n")
        self.assert_lint_fails("見出し `## Decision Log` が重複")

    def test_duplicate_unit(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "- [ ] U2: b", "- [ ] U2: c"]))
        self.assert_lint_fails("U2 が重複")

    def test_empty_unit_description(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "- [ ] U2: "]))
        self.assert_lint_fails("U2 の説明が空")

    def test_pr_numbering(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U1", "- PR3: U2"]))
        self.assert_lint_fails("PR1 から順に")

    def test_pr_unit_not_in_progress(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U1-U3"]))
        self.assert_lint_fails("PR1 の U3 が Progress に無い")

    def test_pr_split_without_lines(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=[]))
        self.assert_lint_fails("PR の行が無い")

    def test_missing_title(self) -> None:
        self.write("plan-003-x.md", make_plan().replace("# テスト用の ExecPlan", "タイトルの無い行", 1))
        self.assert_lint_fails("`# タイトル` ではない")

    def test_second_line_not_blank(self) -> None:
        self.write("plan-003-x.md", make_plan().replace("# テスト用の ExecPlan\n\n", "# テスト用の ExecPlan\n副題\n", 1))
        self.assert_lint_fails("タイトルの次の行は空行")

    def test_roadmap_heading_inside_code_fence_is_not_a_milestone(self) -> None:
        (self.root / plans.ROADMAP).write_text(ROADMAP_TEXT + "\n```\n## 4.9 M9. 見出しの例\n```\n", encoding="utf-8")
        self.write("plan-003-x.md", make_plan(milestone="M9"))
        self.assert_lint_fails("Milestone `M9` がロードマップ")

    def test_graph_waits_for_every_dependency_depth(self) -> None:
        # 003 → 004, 005、005 → 004、004 → 006。兄弟（004 と 005）の間の依存も深さに反映する（Codex の指摘の再現）
        for n, depends in ((3, "004, 005"), (4, "006"), (5, "004"), (6, "なし")):
            self.write(f"plan-{n:03d}-x.md", make_plan(depends=depends, milestone="M0"))
        code, out, err = self.run_cli("graph")
        self.assertEqual(code, 0, err)
        order = [line.split()[0] for line in out.strip().split("\n")]
        indent = {line.split()[0]: (len(line) - len(line.lstrip())) // 2 for line in out.strip().split("\n")}
        self.assertEqual(order, ["006", "004", "005", "003"])
        self.assertEqual(indent, {"006": 0, "004": 1, "005": 2, "003": 3})

    def test_long_dependency_chain_does_not_hit_recursion_limit(self) -> None:
        # 循環の検査と graph の深さの計算は再帰しない。連番の小さい方が鎖の先頭（003 → 004 → … → 999）なので、
        # 連番順に辿ると最初の1件で鎖を全部たどる
        for n in range(3, 1000):
            depends = "なし" if n == 999 else f"{n + 1:03d}"
            self.write(f"plan-{n:03d}-x.md", make_plan(depends=depends, milestone="M0"))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out[:500])
        code, out, err = self.run_cli("graph")
        self.assertEqual(code, 0, err)
        self.assertTrue(out.strip().split("\n")[-1].lstrip().startswith("003 "))

    def test_roadmap_without_milestones(self) -> None:
        (self.root / plans.ROADMAP).write_text("# 見出しだけ\n", encoding="utf-8")
        self.write("plan-003-x.md", make_plan(milestone="-"))
        self.assert_lint_fails("マイルストーン見出しが無い")

    def test_indented_backticks_are_not_a_fence(self) -> None:
        text = make_plan().replace("## Concrete Steps\n\n本文\n", "## Concrete Steps\n\n    ```bash を使う例\n")
        self.write("plan-003-x.md", text)
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_unclosed_fence(self) -> None:
        text = make_plan().replace("## Concrete Steps\n\n本文\n", "## Concrete Steps\n\n```bash\n")
        self.write("plan-003-x.md", text)
        self.assert_lint_fails("コードフェンスが閉じていない")

    def assert_concrete_steps_lint_ok(self, body: str) -> None:
        text = make_plan().replace("## Concrete Steps\n\n本文\n", f"## Concrete Steps\n\n{body}\n")
        self.write("plan-003-x.md", text)
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_longer_fence_is_not_closed_by_shorter_inner_fence(self) -> None:
        # 4 個のバッククォートの中にある 3 個のフェンスと `## Progress` は、外側を閉じず見出しにもならない
        self.assert_concrete_steps_lint_ok("````markdown\n```\n## Progress\n```\n````")

    def test_tilde_fence_is_not_closed_by_backticks(self) -> None:
        self.assert_concrete_steps_lint_ok("~~~markdown\n```\n## Progress\n```\n~~~")

    def test_backtick_fence_is_not_closed_by_tildes(self) -> None:
        self.assert_concrete_steps_lint_ok("```markdown\n~~~\n## Progress\n~~~\n```")

    def test_closing_fence_may_be_longer_than_opening(self) -> None:
        self.assert_concrete_steps_lint_ok("```\n## Progress\n`````")

    def test_shorter_closing_fence_leaves_fence_open(self) -> None:
        text = make_plan().replace("## Concrete Steps\n\n本文\n", "## Concrete Steps\n\n````\n```\n")
        self.write("plan-003-x.md", text)
        self.assert_lint_fails("コードフェンスが閉じていない")

    def test_fence_line_with_trailing_text_does_not_close(self) -> None:
        text = make_plan().replace("## Concrete Steps\n\n本文\n", "## Concrete Steps\n\n```\n``` 終わり\n")
        self.write("plan-003-x.md", text)
        self.assert_lint_fails("コードフェンスが閉じていない")

    def test_backticks_with_backtick_in_info_string_are_not_a_fence(self) -> None:
        # CommonMark ではインラインコード。フェンスとして開かない
        self.assert_concrete_steps_lint_ok("``` `x` ```")

    def test_nested_fence_inside_progress_keeps_following_units(self) -> None:
        # section_lines 側も同じ判定を使う。内側の短いフェンスで外側を閉じない
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "````", "```", "## メモ", "```", "````", "- [ ] U2: b"]))
        out = self.assert_lint_fails("実際: `````")
        self.assertNotIn("必須の節", out)
        self.assertNotIn("U2 に受け入れ条件", out)
        self.assertNotIn("U2 が Progress に無い", out)

    def test_acceptance_inside_code_fence_does_not_count(self) -> None:
        # コード例の `- [U2] …` を U2 の受け入れ条件として数えない
        self.write("plan-003-x.md", make_plan(acceptance=["- [U1] a", "```", "- [U2] コマンドの出力例", "```"]))
        self.assert_lint_fails("U2 に受け入れ条件")

    def test_crlf_plan_is_read_like_lf(self) -> None:
        (self.root / plans.PLANS_DIR / "plan-003-x.md").write_bytes(make_plan().replace("\n", "\r\n").encode("utf-8"))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_crlf_closing_fence_closes(self) -> None:
        text = make_plan().replace("## Concrete Steps\n\n本文\n", "## Concrete Steps\n\n```\n## Progress\n```\n")
        (self.root / plans.PLANS_DIR / "plan-003-x.md").write_bytes(text.replace("\n", "\r\n").encode("utf-8"))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_huge_pr_range_is_rejected_without_expanding(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U1-U100000000"]))
        start = time.monotonic()
        self.assert_lint_fails("PR1 の U3 が Progress に無い")
        self.assertLess(time.monotonic() - start, 5)

    def test_header_like_line_inside_fence_before_sections_is_not_duplicate(self) -> None:
        text = make_plan().replace("GitHub: 未同期\n", "GitHub: 未同期\n\n```\nStatus: 例\n## 例\n```\n", 1)
        self.write("plan-003-x.md", text)
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_header_like_line_after_fence_before_sections_is_duplicate(self) -> None:
        # フェンスの中の `## ` で走査を止めない
        text = make_plan().replace("GitHub: 未同期\n", "GitHub: 未同期\n\n```\n## 例\n```\nStatus: todo\n", 1)
        self.write("plan-003-x.md", text)
        self.assert_lint_fails("重複している")

    def test_zero_padded_unit_in_pr_split_is_rejected(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U01-U02"]))
        self.assert_lint_fails("`PR Split` の行は")

    def test_too_wide_range_is_reported_once(self) -> None:
        self.write("plan-003-x.md", make_plan(pr_split=["- PR1: U1-U5"]))
        out = self.assert_lint_fails("PR1 の U3 が Progress に無い")
        self.assertNotIn("どの PR にも入っていない", out)

    def test_roadmap_directory_is_not_reported_as_missing(self) -> None:
        (self.root / plans.ROADMAP).unlink()
        (self.root / plans.ROADMAP).mkdir()
        self.write("plan-003-x.md", make_plan())
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("ファイルではない", err)

    def test_checkbox_before_first_unit(self) -> None:
        self.write("plan-003-x.md", make_plan(progress=["* [ ] U1: 別の記法", "- [ ] U1: a", "- [ ] U2: b"]))
        self.assert_lint_fails("実際: `* [ ] U1: 別の記法`")

    def test_fence_inside_progress_hides_heading_only_inside(self) -> None:
        # フェンスの中の見出しを節の終わりと見なさない（section_lines 側）。Progress に後続の単位が残る
        self.write("plan-003-x.md", make_plan(progress=["- [ ] U1: a", "```", "## メモ", "```", "- [ ] U2: b"]))
        out = self.assert_lint_fails("実際: ````")
        self.assertNotIn("必須の節", out)
        self.assertNotIn("U2 に受け入れ条件", out)

    def test_new_low_number_plan_gets_no_legacy_exception(self) -> None:
        legacy = "\n".join(["# 新しい ExecPlan", "", "Status: done", "Autonomy Level: -", "Scope: -", "Excluded: -", "レビュー強度: -",
                            "Milestone: -", "Depends On: なし", "Approved: -", "Next Actor: なし", "GitHub: 未同期", ""])
        self.write("plan-000-new.md", legacy)
        self.assert_lint_fails("必須の節")


class CollectionCommandsTest(RepoTestCase):
    def test_status_refuses_broken_plans(self) -> None:
        self.write("plan-003-x.md", make_plan(depends="004,005"))
        code, _, err = self.run_cli("status", "--json")
        self.assertEqual(code, 2)
        self.assertIn("書式検査を通らない", err)

    def test_status_with_no_plans_is_an_error(self) -> None:
        code, _, err = self.run_cli("status")
        self.assertEqual(code, 2)
        self.assertIn("1つも無い", err)

    def test_graph_refuses_cycle(self) -> None:
        self.write("plan-003-a.md", make_plan(depends="004"))
        self.write("plan-004-b.md", make_plan(depends="003"))
        code, _, err = self.run_cli("graph")
        self.assertEqual(code, 2)
        self.assertIn("循環", err)


class StateTableTest(RepoTestCase):
    """PLANS.md「状態の表」の許される組だけが通る（許可リスト）。"""

    APPROVED = {"未": "未", "date": "2026-12-16 someone", "-": "-"}
    ACTORS = {"AI": "AI", "approval": "human — 着手の了承", "human": "human — 初期設定", "なし": "なし"}

    def test_every_combination(self) -> None:
        for status in plans.STATUSES:
            for akind, approved in self.APPROVED.items():
                for nkind, actor in self.ACTORS.items():
                    with self.subTest(status=status, approved=approved, actor=actor):
                        progress = None
                        if status == "done":
                            progress = ["- [x] U1: （2026-12-16 10:00 JST）a", "- [x] U2: （2026-12-16 11:00 JST）b"]
                        self.write("plan-003-x.md", make_plan(status=status, approved=approved, next_actor=actor, progress=progress))
                        code, out, _ = self.run_cli("lint")
                        if (status, akind, nkind) in plans.ALLOWED_STATES:
                            self.assertEqual(code, 0, out)
                        else:
                            self.assertEqual(code, 1, f"{status}/{approved}/{actor} が通った")
                            self.assertIn(plans.RULE_STATE if akind != "-" else "Approved", out)

    def test_table_matches_plans_md(self) -> None:
        # 許可リストが PLANS.md の表の各行と一致することを確かめる（表を変えたらツールも変える）
        text = (REPO_ROOT / ".agents/PLANS.md").read_text(encoding="utf-8")
        section = text.split("### 許される組", 1)[1].split("\n### ", 1)[0]
        approved = {"`未`": "未", "日付": "date", "`-`": "-"}
        actor = {"`AI`": "AI", "`human — 着手の了承`": "approval", "`human — <理由>`": "human", "`なし`": "なし"}
        rows = set()
        for line in section.splitlines():
            if line.startswith("| `"):
                cells = [c.strip() for c in line.strip("|").split("|")]
                rows.add((cells[0].strip("`"), approved[cells[1]], actor[cells[2]]))
        self.assertEqual(rows, set(plans.ALLOWED_STATES) | {("done", "-", "なし")})

    def test_approval_wait_with_supplement_is_rejected(self) -> None:
        self.write("plan-003-x.md", make_plan(approved="未", next_actor="human — 着手の了承（補足）"))
        self.assert_lint_fails("補足を付けずに")

    def test_approved_human_reason_must_not_start_with_approval_wait(self) -> None:
        # 了承済みの人待ちの理由は自由だが、`着手の了承` で始めると了承待ちと見分けられない（PLANS.md「許される組」）
        for actor in ("human — 着手の了承（補足）", "human — 着手の了承記録を転記する"):
            with self.subTest(actor=actor):
                self.write("plan-003-x.md", make_plan(approved="2026-12-16 someone", next_actor=actor))
                self.assert_lint_fails("`着手の了承` で始めない")

    def test_approved_human_reason_mentioning_approval_later_is_allowed(self) -> None:
        self.write("plan-003-x.md", make_plan(approved="2026-12-16 someone", next_actor="human — 初期設定（着手の了承の後に頼んだもの）"))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_paused_ai_with_every_unit_done_is_rejected(self) -> None:
        # 最後の PR は PR 分割の区切りではなく全単位の完了（`done`・`なし`）
        done = ["- [x] U1: （2026-12-16 10:00 JST）a", "- [x] U2: （2026-12-16 11:00 JST）b"]
        self.write("plan-003-x.md", make_plan(status="paused", progress=done, pr_split=["- PR1: U1", "- PR2: U2"]))
        self.assert_lint_fails("全単位が完了したら `done`・`なし`")

    def test_human_decision_on_fully_done_plan_goes_to_done(self) -> None:
        # 「人が判断した」で paused・human → paused・AI にする時点で全単位が完了なら done・なし（PLANS.md「許される組」の下の段落）
        done = ["- [x] U1: （2026-12-16 10:00 JST）a", "- [x] U2: （2026-12-16 11:00 JST）b"]
        self.write("plan-003-x.md", make_plan(status="paused", next_actor="human — 最終確認", progress=done))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)
        self.write("plan-003-x.md", make_plan(status="paused", next_actor="AI", progress=done))
        self.assert_lint_fails("全単位が完了したら `done`・`なし`")
        self.write("plan-003-x.md", make_plan(status="done", next_actor="なし", progress=done))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_paused_ai_with_remaining_unit_is_allowed(self) -> None:
        progress = ["- [x] U1: （2026-12-16 10:00 JST）a", "- [ ] U2: b"]
        self.write("plan-003-x.md", make_plan(status="paused", progress=progress, pr_split=["- PR1: U1", "- PR2: U2"]))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_legacy_exception_is_only_done_dash_none(self) -> None:
        done = ["- [x] U1: （2026-12-16 10:00 JST）a"]
        for approved, actor in (("-", "AI"), ("-", "human — 確認"), ("未", "なし")):
            with self.subTest(approved=approved, actor=actor):
                self.write("plan-001-x.md", make_plan(status="done", approved=approved, next_actor=actor, progress=done))
                code, out, _ = self.run_cli("lint")
                self.assertEqual(code, 1, out)


class TodoSizeTest(RepoTestCase):
    """下書きの大きさの上限（PLANS.md「更新のタイミング」）。"""

    def sized(self, size: int, **kwargs) -> str:
        text = make_plan(**kwargs)
        pad = size - len(text.encode("utf-8"))
        return text + "あ" * (pad // 3) + "a" * (pad % 3)  # 文字数でなくバイト数で数えることも確かめる

    def test_exactly_at_limit_passes(self) -> None:
        self.write("plan-003-a.md", self.sized(plans.TODO_MAX_BYTES))
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)

    def test_one_byte_over_fails_with_what_to_do(self) -> None:
        self.write("plan-003-a.md", self.sized(plans.TODO_MAX_BYTES + 1))
        out = self.assert_lint_fails(f"{plans.TODO_MAX_BYTES + 1} バイト")
        for hint in ("正本を1か所", "範囲を絞る", "計画を分ける"):
            self.assertIn(hint, out)

    def test_crlf_bytes_are_counted(self) -> None:
        text = self.sized(plans.TODO_MAX_BYTES).replace("\n", "\r\n")
        (self.root / plans.PLANS_DIR / "plan-003-a.md").write_bytes(text.encode("utf-8"))
        self.assert_lint_fails("大きすぎる")

    def test_other_statuses_have_no_limit(self) -> None:
        for status in ("in_progress", "paused", "done"):
            with self.subTest(status=status):
                self.write("plan-003-a.md", self.sized(plans.TODO_MAX_BYTES + 1, status=status))
                code, out, _ = self.run_cli("lint")
                self.assertEqual(code, 0, out)


class TodoRevisionsTest(RepoTestCase):
    """下書きの直しの回数の上限。origin/main に無いコミットを Git の履歴から数える。"""

    NAME = "plan-003-a.md"
    LIMIT = plans.TODO_MAX_REVISIONS

    def setUp(self) -> None:
        super().setUp()
        self.serial = 0
        self.records: list[str] = []
        self.body = [f"埋め草 {i}" for i in range(50)]  # 改名と見分けられるだけの共通部分
        self.git("checkout", "-q", "-b", "topic")

    def text(self, **kwargs) -> str:
        self.serial += 1
        log = "\n".join(["## Decision Log", "", *self.records, ""])
        return make_plan(**kwargs).replace("## Decision Log\n", log) + "\n".join([*self.body, f"版 {self.serial}", ""])

    def revise(self, times: int = 1, name: str = NAME, **kwargs) -> None:
        for _ in range(times):
            self.write(name, self.text(**kwargs))
            self.commit_all()

    def assert_count(self, count: int) -> None:
        """数えた回数を確かめる（上限の判定と別に、数え方そのものを見る）。"""
        (path,) = [f"{plans.PLANS_DIR}/{p.name}" for p in (self.root / plans.PLANS_DIR).iterdir()]
        self.assertEqual(plans.count_revisions(self.root, path, plans.plan_changes(self.root)), count)

    def assert_lint_passes(self) -> None:
        code, out, err = self.run_cli("lint")
        self.assertEqual(code, 0, out + err)

    def test_first_add_is_not_counted_and_limit_is_inclusive(self) -> None:
        self.revise()
        self.assert_count(0)
        self.revise(self.LIMIT)
        self.assert_count(self.LIMIT)
        self.assert_lint_passes()
        self.revise()
        out = self.assert_lint_fails(f"{self.LIMIT + 1} 件")
        for hint in ("指摘ごとに直すのをやめ", "原因を分類して作り直す", "範囲を絞る", "人に渡す"):
            self.assertIn(hint, out)

    def test_existing_plan_on_base_counts_every_change(self) -> None:
        self.revise()
        self.git("update-ref", plans_base(), "HEAD")
        self.assert_count(0)
        self.revise(self.LIMIT + 1)
        self.assert_lint_fails("直したコミットが多すぎる")

    def test_uncommitted_edit_is_not_counted(self) -> None:
        self.revise(1 + self.LIMIT)
        self.write(self.NAME, self.text())
        self.assert_lint_passes()

    def test_other_statuses_are_not_limited(self) -> None:
        self.revise(self.LIMIT + 2)
        for status in ("in_progress", "paused", "done"):
            with self.subTest(status=status):
                self.write(self.NAME, self.text(status=status))
                self.assert_lint_passes()

    def test_commits_not_touching_the_plan_are_not_counted(self) -> None:
        self.revise()
        for i in range(self.LIMIT + 1):
            (self.root / "other.txt").write_text(str(i), encoding="utf-8")
            self.write("plan-004-b.md", self.text(status="in_progress"))
            self.commit_all()
        self.assert_lint_passes()

    def test_merge_commits_and_base_side_commits_are_not_counted(self) -> None:
        self.revise()
        self.revise(self.LIMIT)
        self.git("checkout", "-q", "main")
        for i in range(3):
            (self.root / "main.txt").write_text(str(i), encoding="utf-8")
            self.commit_all()
        self.git("update-ref", plans_base(), "HEAD")
        self.git("checkout", "-q", "topic")
        self.git("-c", "user.name=t", "-c", "user.email=t@example.invalid", "merge", "-q", "--no-commit", "--no-ff", "main")
        self.write(self.NAME, self.text())  # 衝突の解決などでマージの中で変わっても数えない
        self.commit_all()
        self.assertEqual(len(self.git("rev-list", "--parents", "-1", "HEAD").split()), 3)
        self.assert_count(self.LIMIT)
        self.assert_lint_passes()

    def test_side_branch_commits_count_even_if_merge_discards_them(self) -> None:
        self.revise()
        self.git("checkout", "-q", "-b", "side")
        self.revise(self.LIMIT + 1)
        self.git("checkout", "-q", "topic")
        (self.root / "x.txt").write_text("x", encoding="utf-8")
        self.commit_all()
        self.git("-c", "user.name=t", "-c", "user.email=t@example.invalid", "merge", "-q", "-s", "ours", "-m", "m", "side")
        self.assert_count(self.LIMIT + 1)

    def test_remake_record_restarts_the_count(self) -> None:
        self.revise(1 + self.LIMIT + 1)
        self.records = ["- Decision: 作り直し: 規則の重複が原因なので、正本を1つにした"]
        self.write(self.NAME, self.text())
        self.assert_lint_fails("多すぎる")  # コミットするまでは効かない
        self.commit_all()
        self.assert_count(0)
        self.revise(self.LIMIT)
        self.assert_lint_passes()
        self.revise()
        self.assert_lint_fails("多すぎる")
        self.records.append("- Decision: 作り直し: 範囲を絞った")
        self.revise()
        self.assert_count(0)

    def test_editing_or_restoring_a_record_does_not_restart(self) -> None:
        self.records = ["- Decision: 作り直し: 一つ目"]
        self.revise(2)
        self.records = ["- Decision: 作り直し: 書き換えた"]
        self.revise()
        self.records = []
        self.revise()
        self.records = ["- Decision: 作り直し: 足し直した"]
        self.revise()
        self.assert_count(4)

    def test_record_already_on_base_does_not_restart(self) -> None:
        self.records = ["- Decision: 作り直し: 一つ目"]
        self.revise()
        self.git("update-ref", plans_base(), "HEAD")
        self.records = []
        self.revise()
        self.records = ["- Decision: 作り直し: 足し直した"]
        self.revise()
        self.assert_count(2)

    def test_malformed_records_do_not_restart(self) -> None:
        self.revise()
        good = "- Decision: 作り直し: 理由"
        for lines in (["- Decision: 作り直し: "], ["- Decision: 作り直し"], ["- Decision: 作り直し:理由"], ["  " + good], ["* " + good[2:]],
                      ["```", good, "```"], ["## Other", "", good]):
            with self.subTest(lines=lines):
                self.records = lines
                before = plans.count_revisions(self.root, f"{plans.PLANS_DIR}/{self.NAME}", plans.plan_changes(self.root))
                self.revise()
                self.assert_count(before + 1)

    def test_duplicated_record_line_does_not_restart(self) -> None:
        self.records = ["- Decision: 作り直し: 同じ文"]
        self.revise()
        self.records *= 2
        self.revise()
        self.assert_count(1)

    def edit(self, *pairs: tuple[str, str]) -> None:
        """今の版の一部だけを置き換えてコミットする。"""
        path = self.root / plans.PLANS_DIR / self.NAME
        text = path.read_text(encoding="utf-8")
        for old, new in pairs:
            self.assertEqual(text.count(old), 1, old)
            text = text.replace(old, new)
        path.write_text(text, encoding="utf-8")
        self.commit_all()

    APPROVE = (("Approved: 未", "Approved: 2026-12-16 AI（独立レビュー合格）"), ("Next Actor: human — 着手の了承", "Next Actor: AI"))
    UNAPPROVE = tuple((new, old) for old, new in APPROVE)

    def test_state_record_only_commits_are_not_counted(self) -> None:
        self.revise()
        self.edit(*self.APPROVE)
        self.edit(("GitHub: 未同期", "GitHub: Issue #12"))
        self.edit(("Status: todo", "Status: paused"))
        self.edit(("Status: paused", "Status: todo"))
        self.assert_count(0)

    def test_state_record_with_any_other_line_is_counted(self) -> None:
        others = {
            "本文": ("埋め草 1\n", "直した 1\n"),
            "Scope": ("Scope: テスト", "Scope: 広げた"),
            "Excluded": ("Excluded: なし", "Excluded: あり"),
            "レビュー強度": ("標準 — テスト用", "標準 — 別の理由"),
            "行の追加": ("GitHub: 未同期\n", "GitHub: 未同期\nStatus: todo\n"),
        }
        for name, other in others.items():
            for with_state in (True, False):
                with self.subTest(name=name, with_state=with_state):
                    self.git("checkout", "-q", "-B", "topic", plans.REVISION_BASE_REF)
                    (self.root / plans.PLANS_DIR).mkdir(exist_ok=True, parents=True)
                    self.revise()
                    self.edit(other, *(self.APPROVE if with_state else ()))
                    self.assert_count(1)

    def test_state_like_line_in_body_is_counted(self) -> None:
        self.body.append("Approved: 例")
        self.revise()
        self.edit(("Approved: 例", "Approved: 別の例"))
        self.assert_count(1)

    def test_standard_approval_cycle_passes(self) -> None:
        # execplan-create の手順 10: 了承・戻して直し・了承・戻して直し・了承（独立レビュー3回）
        self.revise()
        self.edit(*self.APPROVE)
        for i in (1, 2):
            self.edit(*self.UNAPPROVE, (f"埋め草 {i}\n", f"直した {i}\n"))
            self.edit(*self.APPROVE)
        self.assert_count(2)
        self.assert_lint_passes()

    def test_rename_keeps_the_count(self) -> None:
        for new in ("plan-003-b.md", "plan-005-a.md"):  # 連番が同じ改名と、連番ごと変えた改名
            with self.subTest(new=new):
                self.git("checkout", "-q", "-B", "topic", plans.REVISION_BASE_REF)
                (self.root / plans.PLANS_DIR).mkdir(exist_ok=True, parents=True)
                self.revise(1 + self.LIMIT)
                self.git("mv", f"{plans.PLANS_DIR}/{self.NAME}", f"{plans.PLANS_DIR}/{new}")
                self.revise(name=new)
                self.assert_count(self.LIMIT + 1)
                self.assert_lint_fails(new)

    def test_delete_and_readd_keeps_the_count(self) -> None:
        self.revise(1 + self.LIMIT)
        (self.root / plans.PLANS_DIR / self.NAME).unlink()
        self.commit_all()
        self.revise(name="plan-003-b.md")
        self.assert_count(self.LIMIT + 2)

    def test_git_config_does_not_change_the_count(self) -> None:
        self.git("config", "diff.renames", "false")
        self.git("config", "core.abbrev", "7")
        self.git("config", "core.quotePath", "true")
        self.test_rename_keeps_the_count()

    def test_missing_base_is_an_error(self) -> None:
        self.revise()
        self.git("update-ref", "-d", plans_base())
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("直しの回数を数えられない", err)

    def test_unrelated_base_is_an_error(self) -> None:
        self.revise()
        self.git("checkout", "-q", "--orphan", "other")
        self.commit("--allow-empty", "-m", "別の起点")
        self.git("update-ref", plans_base(), "HEAD")
        self.git("checkout", "-q", "topic")
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("共通の祖先", err)

    def test_no_git_repository_is_an_error_and_still_prints_problems(self) -> None:
        self.write(self.NAME, make_plan(milestone="M9"))
        (self.root / ".git").rename(self.root / "not-git")
        code, out, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("Milestone `M9`", out)
        self.assertIn("直しの回数を数えられない", err)

    def test_root_inside_another_repository_is_an_error(self) -> None:
        self.write(self.NAME, make_plan())
        sub = self.root / "sub"
        sub.mkdir()
        (self.root / ".agents").rename(sub / ".agents")
        (self.root / "docs").rename(sub / "docs")
        self.root = sub
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("ルートではない", err)

    def test_shallow_history_is_an_error_only_with_a_todo_plan(self) -> None:
        self.revise(3)
        clone = tempfile.TemporaryDirectory()
        self.addCleanup(clone.cleanup)
        subprocess.run(["git", "clone", "-q", "--depth", "1", "--branch", "topic", f"file://{self.root}", clone.name],
                       check=True, capture_output=True)
        self.root = Path(clone.name)
        self.git("update-ref", plans_base(), "HEAD")  # base が読めても、浅ければ数えない
        code, _, err = self.run_cli("lint")
        self.assertEqual(code, 2)
        self.assertIn("履歴が浅い", err)
        self.write(self.NAME, make_plan(status="done"))
        self.assert_lint_passes()

    def test_status_command_does_not_need_history(self) -> None:
        self.revise(1 + self.LIMIT + 1)
        self.git("update-ref", "-d", plans_base())
        code, _, err = self.run_cli("status")
        self.assertEqual(code, 0, err)


class RealRepositoryTest(unittest.TestCase):
    """このリポジトリ自身の ExecPlan が検査を通ること（CI でも lint を別に回すが、テストからも確かめる）。"""

    def test_repository_plans_pass_lint(self) -> None:
        out = io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(io.StringIO()):
            code = plans.main(["lint"])
        self.assertEqual(code, 0, out.getvalue())


if __name__ == "__main__":
    unittest.main()

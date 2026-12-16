"""plans.py の単体テスト。

実行: python3 -m unittest discover -s .agents/scripts/tests -v
本物のリポジトリは使わず、一時ディレクトリに ExecPlan とロードマップを置いて --root で指す。
"""

from __future__ import annotations

import contextlib
import io
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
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
    approved: str = "未",
    next_actor: str = "human — 着手の了承",
    progress: list[str] | None = None,
    acceptance: list[str] | None = None,
    pr_split: list[str] | None = None,
    header_override: dict[str, str] | None = None,
    drop_section: str | None = None,
) -> str:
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
    out += progress if progress is not None else ["- [ ] U1: 最初の単位", "- [ ] U2: 次の単位"]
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


class RepoTestCase(unittest.TestCase):
    """一時ディレクトリにリポジトリの形を作り、plans.py を --root で動かす。"""

    def setUp(self) -> None:
        self._tmp = tempfile.TemporaryDirectory()
        self.root = Path(self._tmp.name)
        (self.root / plans.PLANS_DIR).mkdir(parents=True)
        roadmap = self.root / plans.ROADMAP
        roadmap.parent.mkdir(parents=True)
        roadmap.write_text(ROADMAP_TEXT, encoding="utf-8")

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


class LintValidTest(RepoTestCase):
    def test_valid_plan_passes(self) -> None:
        self.write("plan-003-valid.md", make_plan())
        code, out, _ = self.run_cli("lint")
        self.assertEqual(code, 0, out)
        self.assertEqual(out, "")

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
        self.assert_lint_fails("`Next Actor: なし` にする")

    def test_next_actor_none_requires_done(self) -> None:
        self.write("plan-003-x.md", make_plan(next_actor="なし"))
        self.assert_lint_fails("`Status: done` のときだけ")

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
        self.assert_lint_fails("折り返さない")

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
        self.write("plan-004-b.md", make_plan(depends="003", milestone="M1"))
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

    def git(self, *args: str) -> None:
        subprocess.run(["git", "-C", str(self.root), *args], check=True, capture_output=True)

    def commit_all(self) -> None:
        self.git("add", "-A")
        self.git("-c", "user.name=t", "-c", "user.email=t@example.invalid", "commit", "-q", "-m", "x")

    def setUp(self) -> None:
        super().setUp()
        self.git("init", "-q", "-b", "main")

    def ready_ids(self, ref: str = "main") -> list[str]:
        code, out, err = self.run_cli("ready", "--json", "--ref", ref)
        self.assertEqual(code, 0, err)
        return [r["id"] for r in json.loads(out)]

    def test_ready_requires_dependency_done_on_ref(self) -> None:
        self.write("plan-003-a.md", make_plan(status="in_progress", next_actor="AI", approved="2026-12-16 someone"))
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

    def test_approved_todo_is_ready_even_if_next_actor_is_human(self) -> None:
        self.write("plan-003-a.md", make_plan(approved="2026-12-16 someone", next_actor="human — 着手の了承"))
        self.commit_all()
        self.assertEqual(self.ready_ids(), ["003"])

    def test_paused_waiting_for_human_is_not_ready(self) -> None:
        self.write("plan-003-a.md", make_plan(status="paused", approved="2026-12-16 someone", next_actor="human — 判断待ち"))
        self.write("plan-004-b.md", make_plan(status="paused", approved="2026-12-16 someone", next_actor="AI"))
        self.commit_all()
        self.assertEqual(self.ready_ids(), ["004"])

    def test_in_progress_is_not_ready(self) -> None:
        self.write("plan-003-a.md", make_plan(status="in_progress", approved="2026-12-16 someone", next_actor="AI"))
        self.commit_all()
        self.assertEqual(self.ready_ids(), [])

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
        self.assertIn("状態行を読めない", err)


class RealRepositoryTest(unittest.TestCase):
    """このリポジトリ自身の ExecPlan が検査を通ること（CI でも lint を別に回すが、テストからも確かめる）。"""

    def test_repository_plans_pass_lint(self) -> None:
        out = io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(io.StringIO()):
            code = plans.main(["lint"])
        self.assertEqual(code, 0, out.getvalue())


if __name__ == "__main__":
    unittest.main()

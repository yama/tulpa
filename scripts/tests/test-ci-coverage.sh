#!/usr/bin/env bash
# ci-coverage: 登録したスイートがすべて CI で回り、CI のチェック名が自律マージの期待するチェックと一致することを確かめる
# （ExecPlan 006 U5。ExecPlan 004 から scripts/tests/test-verify.sh にあった「登録したスイートがすべて CI で回る」検査を、
# ワークフローの読み方ごとここへ移して1つにまとめた）
#
#   bash scripts/tests/test-ci-coverage.sh
#
# 確かめること（本物の .github/workflows・scripts/verify.sh の一覧・scripts/merge-pr.sh の EXPECTED_CHECKS）:
#   - harness のグループ: すべての pull_request で走るワークフローが、steps の1行の run: bash scripts/verify.sh --group harness を
#     実行する。そのワークフローに if:・continue-on-error・shell:・env:・needs:・working-directory:・VERIFY_SUITES_FILE が無い
#   - laravel のグループ: すべての pull_request で走る ci.yml の、ちょうど1つのジョブの1行の run: bash scripts/verify.sh --suite …
#     にちょうど1回ずつ現れる（行列のジョブは行ごとに同じスイートを回してよい）。ci.yml の --suite は laravel のスイートだけ
#   - ci.yml の全ジョブのチェック名（name:、行列は行ごとに「name (値)」）と harness のジョブのチェック名を合わせたものが、
#     merge-pr.sh の EXPECTED_CHECKS と一致する（どちらかに欠けがあれば失敗）
#   - ci.yml の書き方の約束（ExecPlan 006 の Plan of Work U5）から外れたら失敗
#
# ワークフローは YAML の読み込みに依存を足さず（PyYAML・yq を使わない）、下の WF_PY が行で読む。行で読めない書き方は
# すべて失敗にする（fail-closed）: 字下げのタブ、文書の区切り・指示子、引用符で始まるキー・要素、同じ行で閉じない引用符の値、
# キー・要素・値が { [ & * ! ? % @ ` で始まるもの（1行で閉じる [a, b] も含む。ci.yml の行列の1行の配列だけは約束の形で読む）、
# 字下げの無いリスト・1行に2つの -・同じキーの重複・揃わない字下げ。行末が | か >（と [-+0-9]*）の行はキーの形を問わず
# ブロックスカラーの始まりとし、より深い行を構造として読まない（中の run: も数えない）。run は jobs.<id>.steps[].run だけを数える。

set -uo pipefail

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
VERIFY="$ROOT/scripts/verify.sh"
MERGE="$ROOT/scripts/merge-pr.sh"
[ -f "$VERIFY" ] || { echo "verify.sh が無い: $VERIFY" >&2; exit 1; }
[ -f "$MERGE" ] || { echo "merge-pr.sh が無い: $MERGE" >&2; exit 1; }

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "  ok   $1"; }
ng() { fail=$((fail + 1)); echo "  NG   $1"; [ -n "${2:-}" ] && printf '%s\n' "$2" | sed 's/^/       | /'; }

WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

read -r -d '' WF_PY <<'PY'
import collections, os, re, sys, unicodedata


class Bad(Exception):
    """行で読めない・約束から外れた書き方"""


KEY = re.compile(r"[A-Za-z0-9_][A-Za-z0-9_.-]*")
NAME = re.compile(r"[A-Za-z0-9._-]+")
MATRIX = re.compile(r"\[([A-Za-z0-9._-]+(?:, [A-Za-z0-9._-]+)*)\]")
BLOCK_END = re.compile(r"(?:^|[\s:])[|>][-+0-9]*$")
BLOCK_VALUE = re.compile(r"[|>][-+0-9]*")
INDICATORS = "{[&*!?%@`|>"
CLOSED = {'"': re.compile(r'^"(?:[^"\\]|\\.)*"'), "'": re.compile(r"^'(?:[^']|'')*'")}
HARNESS_RUN = "bash scripts/verify.sh --group harness"
VERIFY_RUN = re.compile(r"bash scripts/verify\.sh((?: --suite [A-Za-z0-9_-]+)+)")
HARNESS_BANNED = {"if", "continue-on-error", "shell", "env", "needs", "working-directory"}
CI_BANNED = {"continue-on-error", "shell", "defaults", "working-directory"}
# 検査が名前で見るキーと、GitHub Actions の構造のキー。大文字まじりの綴り（If:・Continue-on-error: など）は名前の検査を素通りするので
# 読まない（DB_HOST などの env の名前はここに無いので当たらない）
NAMED_KEYS = {"on", "pull_request", "pull_request_target", "push", "workflow_dispatch", "jobs", "name", "steps", "run", "if",
              "uses", "with", "strategy", "matrix", "include", "exclude", "fail-fast", "max-parallel", "permissions", "contents",
              "continue-on-error", "shell", "defaults", "working-directory", "env", "needs", "services", "runs-on", "container",
              "timeout-minutes", "concurrency", "outputs", "secrets", "id", "image"} | HARNESS_BANNED | CI_BANNED


def banned_line(keys):
    return re.compile(r"^\s*(?:-\s+)*(" + "|".join(map(re.escape, sorted(keys))) + r")\s*:")


def indent(l):
    return len(l) - len(l.lstrip(" "))


def body(l):  # 行末のコメントを除く
    return re.sub(r"\s+#.*$", "", l).rstrip()


class Entry:
    def __init__(self, col, kind, path, key=None, value="", line=None, ccol=None):
        self.col, self.kind, self.path, self.key, self.value, self.line = col, kind, path, key, value, line
        self.ccol = ccol      # 子の字下げ（要素はキーの位置。キーは最初の子で決まる）
        self.keys = set()
        self.cont = False     # 次の行へ続く素のスカラー
        self.block = False    # ブロックスカラーの始まり


def is_name_position(path):
    """環境変数・入力の名前を書く位置（直接の親が次のどれか）なら真。綴りを問わず名前の検査から外す:
    トップレベルの env、jobs.<id>.env、jobs.<id>.steps[].env・with、jobs.<id>.services.<id>.env、jobs.<id>.container.env。
    パスのどこかに env・with があるだけでは外さない（ジョブやサービスの id を env・with にしてその下を隠せるため）"""
    parent = path[:-1]
    if parent == ("env",):
        return True
    if len(parent) < 3 or parent[0] != "jobs" or not isinstance(parent[1], str):
        return False
    rest = parent[2:]
    return (rest == ("env",) or rest == ("container", "env")
            or (len(rest) == 3 and rest[0] == "steps" and isinstance(rest[1], tuple) and rest[2] in ("env", "with"))
            or (len(rest) == 3 and rest[0] == "services" and isinstance(rest[1], str) and rest[2] == "env"))


def is_matrix_path(path):
    return (len(path) == 5 and path[0] == "jobs" and isinstance(path[1], str)
            and path[2] == "strategy" and path[3] == "matrix" and path[4] not in ("include", "exclude"))


def parse(path):
    """(lines, nodes, structural, content) を返す。nodes はキーと要素のスカラー。読めなければ Bad"""
    try:
        with open(path, encoding="utf-8", newline="") as f:
            text = f.read()
    except (OSError, UnicodeDecodeError) as e:
        raise Bad(f"読めない: {e}")
    # 行の区切りは \n と \r\n だけ。YAML がほかに行の区切りや BOM と見なす文字（NEL・LS・PS・U+FEFF）と、タブ以外の制御文字
    # （単独の \r を含む）があれば読まない。split("\n") で読むと、その後ろが検査から隠れるため
    text = text.replace("\r\n", "\n")
    for k, c in enumerate(text):
        if c in "\u0085\u2028\u2029\ufeff" or (unicodedata.category(c) == "Cc" and c not in "\n\t"):
            raise Bad(f"{text.count(chr(10), 0, k) + 1} 行目: 行の区切りか制御文字（U+{ord(c):04X}）がある")
    lines = text.split("\n")
    if any("\t" in l[: indent(l) + 1] for l in lines):
        raise Bad("字下げにタブがある")
    nodes, structural, content, stack, root_keys = [], [], [], [], set()
    block_base, prev = None, None
    for i, l in enumerate(lines):
        if block_base is not None:
            if l.strip() == "" or indent(l) > block_base:
                content.append(l)
                continue
            block_base = None
        s = l.strip()
        if s == "" or s.startswith("#"):
            continue
        structural.append((i, l))
        ind = indent(l)
        if ind == 0 and (s.startswith("---") or s.startswith("...") or s.startswith("%")):
            raise Bad(f"{i + 1} 行目: 文書の区切りか指示子がある")
        b = body(l)
        rest, dash, kc = b[ind:], False, ind
        if rest == "-" or rest.startswith("- "):
            if rest == "-":
                raise Bad(f"{i + 1} 行目: 中身の無い - がある")
            dash = True
            after = rest[2:]
            kc = ind + 2 + indent(after)
            rest = after.lstrip(" ")
            if rest == "-" or rest.startswith("- "):
                raise Bad(f"{i + 1} 行目: 1行に - が2つある")
        raw_rest = l.rstrip()[kc:]
        if rest[:1] in ("\"", "'"):
            raise Bad(f"{i + 1} 行目: 引用符で始まるキーか要素がある")
        item_block = dash and BLOCK_VALUE.fullmatch(rest) is not None
        if rest[:1] and rest[0] in INDICATORS and not item_block:
            raise Bad(f"{i + 1} 行目: キーか要素が「{rest[0]}」で始まる")
        key, value, raw_value = None, rest, raw_rest
        m = None if item_block else re.search(r":(?=\s|$)", rest)
        if m:
            key, value, raw_value = rest[: m.start()], rest[m.end():].strip(), raw_rest[m.end():].strip()
            if not KEY.fullmatch(key):
                raise Bad(f"{i + 1} 行目: 読めないキー「{key}」")
        if key is None and not dash:
            # 前の行の値の続き（複数行の素のスカラー）。値のあるキーより深いときだけ
            if prev is None or prev.value == "" or prev.block or ind <= prev.col:
                raise Bad(f"{i + 1} 行目: キーの無い行が読めない")
            prev.cont = True
            if BLOCK_END.search(b):
                raise Bad(f"{i + 1} 行目: 続きの行がブロックスカラーで終わる")
            continue
        if dash:
            while stack and stack[-1].col > ind:
                stack.pop()
            if stack and stack[-1].col == ind:
                if stack[-1].kind != "item":
                    raise Bad(f"{i + 1} 行目: 字下げの無いリスト（- が親のキーと同じ位置）")
                stack.pop()
            parent = stack[-1] if stack else None
            if parent is None or parent.kind != "key" or parent.value != "":
                raise Bad(f"{i + 1} 行目: リストの親が読めない")
            if parent.ccol is None:
                parent.ccol = ind
            elif parent.ccol != ind:
                raise Bad(f"{i + 1} 行目: 字下げが揃っていない")
            item = Entry(ind, "item", parent.path + (("-", i),), line=i, ccol=kc)
            stack.append(item)
            owner, col = item, kc
            if key is None:
                node = Entry(kc, "scalar", item.path, value=value, line=i)
                check_value(node, raw_value, i)
                nodes.append(node)
                prev = node
                if BLOCK_END.search(b):
                    node.block, block_base = True, ind
                continue
        else:
            while stack and stack[-1].col >= ind:
                stack.pop()
            owner, col = (stack[-1] if stack else None), ind
            if owner is None:
                if ind != 0:
                    raise Bad(f"{i + 1} 行目: トップレベルのキーが字下げされている")
            elif owner.kind == "item":
                if ind != owner.ccol:
                    raise Bad(f"{i + 1} 行目: 字下げが揃っていない")
            else:
                if owner.value != "":
                    raise Bad(f"{i + 1} 行目: 値のあるキーの下にキーがある")
                if owner.ccol is None:
                    owner.ccol = ind
                elif owner.ccol != ind:
                    raise Bad(f"{i + 1} 行目: 字下げが揃っていない")
        keys = owner.keys if owner else root_keys
        if key in keys:
            raise Bad(f"{i + 1} 行目: 同じキー {key} が2つある")
        keys.add(key)
        node = Entry(col, "key", (owner.path if owner else ()) + (key,), key=key, value=value, line=i)
        # 直接の親が env・with の位置のキーは環境変数や入力の名前なので当てない（DB_HOST・NAME など）
        if key not in NAMED_KEYS and key.lower() in NAMED_KEYS and not is_name_position(node.path):
            raise Bad(f"{i + 1} 行目: 検査が名前で見るキー {key.lower()} を大文字まじりで書いている（{key}）")
        check_value(node, raw_value, i)
        stack.append(node)
        nodes.append(node)
        prev = node
        if BLOCK_END.search(b):
            node.block, block_base = True, ind
    return lines, nodes, structural, content


def check_value(node, raw_value, i):
    v = node.value
    if not v:
        return
    if v[0] in ("\"", "'"):
        if not CLOSED[v[0]].match(raw_value):
            raise Bad(f"{i + 1} 行目: 同じ行で閉じない引用符の値がある")
        return
    if BLOCK_VALUE.fullmatch(v):
        return
    if v[0] in INDICATORS:
        if v[0] == "[" and is_matrix_path(node.path) and MATRIX.fullmatch(v):
            return  # ci.yml の行列の1行の配列（書き方の約束の形）
        raise Bad(f"{i + 1} 行目: 値が「{v[0]}」で始まる")


def load(path):
    return parse(path)


def one_line(node, lines):
    """値が1行で終わる（続きの行も、より深い次の行も無い）"""
    if node.cont or node.block:
        return False
    nxt = next((x for x in lines[node.line + 1:] if x.strip() != ""), None)
    return nxt is None or indent(nxt) <= node.col


def children(nodes, path):
    return [n for n in nodes if len(n.path) == len(path) + 1 and n.path[: len(path)] == path]


def step_runs(nodes, job):
    """jobs.<job>.steps[].run だけ"""
    return [n for n in nodes if n.kind == "key" and n.key == "run" and len(n.path) == 5
            and n.path[:3] == ("jobs", job, "steps") and isinstance(n.path[3], tuple)]


def check_trigger(nodes):
    tops = [n for n in nodes if len(n.path) == 1 and n.kind == "key"]
    on = [n for n in tops if re.fullmatch(r"on|true|yes|y", n.key, re.I)]
    if len(on) != 1 or on[0].key != "on" or on[0].value != "":
        raise Bad("トップレベルの on: がブロックの形で1つでない")
    pr = [n for n in children(nodes, ("on",)) if n.key == "pull_request"]
    if len(pr) != 1:
        raise Bad("on: に pull_request: が無い")
    if pr[0].value != "" or children(nodes, ("on", "pull_request")):
        raise Bad("pull_request に絞り込み（paths・branches・types など）がある")


def check_harness(path):
    """すべての PR で --group harness を回すジョブのチェック名を返す"""
    lines, nodes, structural, content = load(path)
    check_trigger(nodes)
    for n in nodes:
        if n.key in HARNESS_BANNED:
            raise Bad(f"{n.key}: がある")
    banned = banned_line(HARNESS_BANNED)
    for l in content:
        m = banned.match(l)
        if m:
            raise Bad(f"{m.group(1)}: がある")
    if any("VERIFY_SUITES_FILE" in l for l in [l for _, l in structural] + content):
        raise Bad("VERIFY_SUITES_FILE がある")
    for job in [n.key for n in children(nodes, ("jobs",)) if n.kind == "key"]:
        kids = {n.key: n for n in children(nodes, ("jobs", job))}
        if "strategy" in kids:
            continue
        name = kids.get("name")
        if name is not None and not (NAME.fullmatch(name.value) and one_line(name, lines)):
            continue
        for r in step_runs(nodes, job):
            if r.value == HARNESS_RUN and one_line(r, lines):
                return name.value if name is not None else job
    raise Bad("steps の1行の run: bash scripts/verify.sh --group harness が無い")


def check_ci(path):
    """(スイートの出現回数, チェック名の一覧) を返す。書き方の約束から外れたら Bad"""
    lines, nodes, structural, content = load(path)
    check_trigger(nodes)
    perms = [n for n in nodes if n.path[:1] == ("permissions",)]
    if [(n.path, n.value) for n in perms] != [(("permissions",), ""), (("permissions", "contents"), "read")]:
        raise Bad("トップレベルの permissions が contents: read だけでない")
    for n in nodes:
        if n.key == "permissions" and len(n.path) != 1:
            raise Bad("ジョブやステップに permissions がある")
        if n.key in CI_BANNED:
            raise Bad(f"{n.key}: がある")
    banned = banned_line(CI_BANNED)
    for l in content:
        m = banned.match(l)
        if m:
            raise Bad(f"{m.group(1)}: がある")
    if any("VERIFY_SUITES_FILE" in l for l in [l for _, l in structural] + content):
        raise Bad("VERIFY_SUITES_FILE がある")
    top = {n.key: n for n in nodes if len(n.path) == 1}
    if "jobs" not in top or top["jobs"].value != "":
        raise Bad("jobs: がブロックの形でない")
    jobs = children(nodes, ("jobs",))
    if not jobs:
        raise Bad("ジョブが無い")
    counts, checks, accepted = collections.Counter(), [], set()
    for j in jobs:
        job = j.key
        if j.kind != "key" or j.value != "":
            raise Bad(f"ジョブ {job} がブロックの形でない")
        kids = {n.key: n for n in children(nodes, ("jobs", job))}
        name = kids.get("name")
        if name is None or not NAME.fullmatch(name.value) or not one_line(name, lines):
            raise Bad(f"ジョブ {job} に1行の name:（英数字・. _ - だけ）が無い")
        for k in ("if", "uses"):
            if k in kids:
                raise Bad(f"ジョブ {job} に {k}: がある")
        if "steps" not in kids:
            raise Bad(f"ジョブ {job} に steps: が無い")
        names = [name.value]
        if "strategy" in kids:
            for k in children(nodes, ("jobs", job, "strategy")):
                if k.key not in ("matrix", "fail-fast"):
                    raise Bad(f"ジョブ {job} の strategy に {k.key} がある（matrix と fail-fast だけ）")
            mpath = ("jobs", job, "strategy", "matrix")
            if "matrix" not in {k.key for k in children(nodes, mpath[:3])}:
                raise Bad(f"ジョブ {job} の strategy に matrix が無い")
            under = [n for n in nodes if n.path[:4] == mpath and len(n.path) > 4]
            if any(len(n.path) != 5 for n in under):
                raise Bad(f"ジョブ {job} の行列が1行の配列でない")
            if len(under) != 1:
                raise Bad(f"ジョブ {job} の行列のキーが1つでない")
            m = under[0]
            if m.key in ("include", "exclude"):
                raise Bad(f"ジョブ {job} の行列に {m.key} がある")
            mm = MATRIX.fullmatch(m.value)
            if not mm or not one_line(m, lines):
                raise Bad(f"ジョブ {job} の行列 {m.key} が1行の配列でない")
            values = mm.group(1).split(", ")
            if len(set(values)) != len(values):
                raise Bad(f"ジョブ {job} の行列の値が重複している")
            names = [f"{name.value} ({v})" for v in values]
        verify = []
        for r in step_runs(nodes, job):
            m = VERIFY_RUN.fullmatch(r.value)
            if not m:
                continue
            if not one_line(r, lines):
                raise Bad(f"ジョブ {job} の検証の run が1行で終わらない")
            if any(n.key == "if" for n in children(nodes, r.path[:4])):
                raise Bad(f"ジョブ {job} の検証のステップに if: がある")
            verify.append(m.group(1).split()[1::2])
            accepted.add(r.line)
        if len(verify) != 1:
            raise Bad(f"ジョブ {job} の検証のステップ（1行の run: bash scripts/verify.sh --suite …）がちょうど1つでない")
        counts.update(verify[0])
        checks.extend(names)
    for i, l in structural:
        if i not in accepted and ("verify.sh" in body(l) or "--suite" in body(l)):
            raise Bad(f"{i + 1} 行目: 1行の検証の run の外に verify.sh か --suite がある")
    for l in content:
        if "verify.sh" in l or "--suite" in l:
            raise Bad("複数行のスカラーの中に verify.sh か --suite がある")
    dup = [c for c, k in collections.Counter(checks).items() if k > 1]
    if dup:
        raise Bad("チェック名が重複している: " + ", ".join(dup))
    return counts, checks


def split(arg):
    return [x for x in arg.split("\n") if x != ""]


def ci_problems(counts, checks, laravel, expected):
    out = []
    for s in sorted(counts):
        if s not in laravel:
            out.append(f"!ci.yml: --suite {s} は laravel のグループのスイートでない")
    for s in laravel:
        if counts[s] == 0:
            out.append(f"{s}: すべての PR で走る ci.yml に --suite {s} が無い")
        elif counts[s] > 1:
            out.append(f"{s}: ci.yml に {counts[s]} 回ある（ちょうど1回）")
    for c in checks:
        if c not in expected:
            out.append(f"!checks: ci.yml のチェック名 {c} が EXPECTED_CHECKS に無い")
    return out


mode = sys.argv[1]
try:
    if mode == "trigger":
        check_trigger(load(sys.argv[2])[1])
    elif mode == "harness":
        check_harness(sys.argv[2])
    elif mode == "ci":
        problems = ci_problems(*check_ci(sys.argv[2]), split(sys.argv[3]), split(sys.argv[4]))
        if problems:
            print("\n".join(problems))
            sys.exit(1)
    elif mode == "coverage":
        wdir, harness, laravel, expected = sys.argv[2], split(sys.argv[3]), split(sys.argv[4]), split(sys.argv[5])
        out, hchecks = [], []
        for f in sorted(os.listdir(wdir)):
            if f.endswith((".yml", ".yaml")):
                try:
                    hchecks.append(check_harness(os.path.join(wdir, f)))
                except Bad:
                    pass
        for s in harness:
            if s in laravel:
                out.append(f"{s}: 2つのグループにある")
            elif not hchecks:
                out.append(f"{s}: すべての PR で verify.sh --group harness を回すワークフローが無い")
        try:
            counts, checks = check_ci(os.path.join(wdir, "ci.yml"))
        except Bad as e:
            out += [f"{s}: ci.yml を読めない" for s in laravel if s not in harness] + [f"!ci.yml: {e}"]
        else:
            out += [p for p in ci_problems(counts, checks, laravel, expected) if p.split(":")[0] not in harness]
            want = set(checks) | set(hchecks)
            out += [f"!checks: EXPECTED_CHECKS の {c} を出すジョブが無い" for c in expected if c not in want]
            out += [f"!checks: harness のチェック名 {c} が EXPECTED_CHECKS に無い" for c in sorted(set(hchecks)) if c not in expected]
        if out:
            print("\n".join(out))
            sys.exit(1)
    else:
        print(f"知らないモード: {mode}")
        sys.exit(2)
except Bad as e:
    print(e)
    sys.exit(1)
print("OK")
PY
# wf <trigger|harness> <ファイル> / wf ci <ファイル> <laravel のスイート（改行区切り）> <期待するチェック（改行区切り）>
# wf coverage <ディレクトリ> <harness のスイート> <laravel のスイート> <期待するチェック>: 満たせば OK を出して 0、違えば理由を出して 1
wf() { python3 -I -c "$WF_PY" "$@"; }

# --- harness のグループを回すワークフローの見分け方 ----------------------------------------------
echo "== harness: すべての PR で steps の1行の run: bash scripts/verify.sh --group harness を回すワークフロー"
mkdir -p "$WORK/wf" || exit 1
cat >"$WORK/wf/good.yml" <<'EOF'
name: harness
on:
  pull_request:
  workflow_dispatch:
permissions:
  contents: read
jobs:
  harness:
    runs-on: ubuntu-latest
    steps:
      - name: Setup
        uses: actions/setup-python@0000000000000000000000000000000000000000 # v0
        with:
          python-version: "3.12"
      - name: Configure
        run: |
          git config --global user.name "ci"
      - name: Verify
        run: bash scripts/verify.sh --group harness
EOF
RUNLINE='        run: bash scripts/verify.sh --group harness'
variant() { # variant <元> <名前> <python の文（s が元の本文）>: 元を変えたフィクスチャのパスを返す
  python3 -I -c 'import sys; s=open(sys.argv[1],encoding="utf-8").read(); exec(sys.argv[3]); open(sys.argv[2],"w",encoding="utf-8").write(s)' \
    "$1" "$WORK/wf/$2.yml" "$3" && echo "$WORK/wf/$2.yml"
}
wf_variant() { variant "$WORK/wf/good.yml" "$@"; }
wf_expect() { # wf_expect <説明> <trigger|harness> <ok|ng> <ファイル> [理由に含まれるべき文字列]
  local desc=$1 mode=$2 want=$3 f=$4 why=${5:-} r rc
  if [ -z "$f" ] || [ ! -f "$f" ]; then ng "$desc（フィクスチャを作れない）"; return; fi
  if cmp -s "$f" "$WORK/wf/good.yml" && [ "$f" != "$WORK/wf/good.yml" ]; then ng "$desc（置換が当たらずフィクスチャが good.yml のまま）"; return; fi
  r=$(wf "$mode" "$f" 2>&1); rc=$?
  if [ "$want" = ok ] && [ "$rc" -eq 0 ] && [ "$r" = OK ]; then ok "$desc"; return; fi
  if [ "$want" = ng ] && [ "$rc" -eq 1 ] && [ "$r" != OK ]; then
    case "$r" in *"$why"*) ok "$desc"; return ;; esac
  fi
  ng "$desc（rc=$rc、期待 $want${why:+「$why」}）" "$r"
}
wf_expect "すべての PR で --group harness を回す形は数える" harness ok "$WORK/wf/good.yml"
wf_expect "行末のコメントは許す" harness ok "$(wf_variant trailing "s=s.replace('--group harness\n','--group harness # 全部\n')")"
wf_expect "同じ行で閉じた引用符の値（python-version: \"3.12\"・'it''s # ok'）は許す" harness ok "$(wf_variant qclosed "s=s.replace('          python-version: \"3.12\"\n','          python-version: \"3.12\"\n          note: \'it\'\'s # ok\'\n')")"
wf_expect "pull_request の paths で絞ると数えない" harness ng "$(wf_variant paths "s=s.replace('  pull_request:\n','  pull_request:\n    paths:\n      - app/**\n')")" "絞り込み"
wf_expect "pull_request の paths（1行の配列）で絞ると数えない" harness ng "$(wf_variant pathsflow "s=s.replace('  pull_request:\n','  pull_request:\n    paths: [\"app/**\"]\n')")"
wf_expect "pull_request の paths-ignore で絞ると数えない" harness ng "$(wf_variant pathsig "s=s.replace('  pull_request:\n','  pull_request:\n    paths-ignore:\n      - docs/**\n')")" "絞り込み"
wf_expect "pull_request の branches で絞ると数えない" harness ng "$(wf_variant branches "s=s.replace('  pull_request:\n','  pull_request:\n    branches:\n      - main\n')")" "絞り込み"
wf_expect "pull_request の types で絞ると数えない" harness ng "$(wf_variant types "s=s.replace('  pull_request:\n','  pull_request:\n    types:\n      - opened\n')")" "絞り込み"
wf_expect "絞り込みの前にコメント行があっても見つける" harness ng "$(wf_variant pathscomment "s=s.replace('  pull_request:\n','  pull_request:\n    # 絞る\n    paths:\n      - x\n')")" "絞り込み"
wf_expect "pull_request の値（pull_request: null）は数えない" harness ng "$(wf_variant prnull "s=s.replace('  pull_request:\n','  pull_request: null\n')")" "絞り込み"
wf_expect "pull_request が無い（push だけ）と数えない" harness ng "$(wf_variant push "s=s.replace('  pull_request:\n','  push:\n')")" "pull_request: が無い"
wf_expect "pull_request_target は数えない" harness ng "$(wf_variant prt "s=s.replace('  pull_request:\n','  pull_request_target:\n')")" "pull_request: が無い"
wf_expect "1行の on: [pull_request] は数えない（形を1つに限る）" harness ng "$(wf_variant flowon "s=s.replace('on:\n  pull_request:\n  workflow_dispatch:\n','on: [pull_request]\n')")" "「[」"
wf_expect "true: を on: の代わりに書くと数えない" harness ng "$(wf_variant trueon "s=s.replace('on:\n','true:\n')")" "on: がブロックの形で1つでない"
wf_expect "コメントにした run は数えない" harness ng "$(wf_variant commented "s=s.replace('$RUNLINE','        # run: bash scripts/verify.sh --group harness\n        run: echo skip')")" "--group harness が無い"
wf_expect "複数行の run（|）の中は数えない" harness ng "$(wf_variant literal "s=s.replace('$RUNLINE','        run: |\n          bash scripts/verify.sh --group harness')")" "--group harness が無い"
wf_expect "複数行の run の中の run: の形の行も数えない" harness ng "$(wf_variant literalrun "s=s.replace('$RUNLINE','        run: |\n          echo start\n          run: bash scripts/verify.sh --group harness')")" "--group harness が無い"
wf_expect "折り返しの run（>-）は数えない" harness ng "$(wf_variant folded "s=s.replace('$RUNLINE','        run: >-\n          bash scripts/verify.sh\n          --group harness')")" "--group harness が無い"
wf_expect "次の行へ続く素のスカラー（|| true）は数えない" harness ng "$(wf_variant cont "s=s.replace('$RUNLINE','$RUNLINE\n          || true')")"
wf_expect "次の行へ続く素のスカラー（and true）は数えない" harness ng "$(wf_variant cont2 "s=s.replace('$RUNLINE','$RUNLINE\n          and more')")" "--group harness が無い"
wf_expect "ステップの if: があると数えない" harness ng "$(wf_variant stepif "s=s.replace('$RUNLINE','        if: false\n$RUNLINE')")" "if: がある"
wf_expect "ジョブの if: があると数えない" harness ng "$(wf_variant jobif "s=s.replace('    runs-on:','    if: false\n    runs-on:')")" "if: がある"
wf_expect "continue-on-error があると数えない" harness ng "$(wf_variant coe "s=s.replace('$RUNLINE','        continue-on-error: true\n$RUNLINE')")" "continue-on-error: がある"
wf_expect "shell: があると数えない" harness ng "$(wf_variant shell "s=s.replace('$RUNLINE','        shell: sh\n$RUNLINE')")" "shell: がある"
wf_expect "env: があると数えない" harness ng "$(wf_variant env "s=s.replace('    runs-on:','    env:\n      FOO: bar\n    runs-on:')")" "env: がある"
wf_expect "needs: があると数えない" harness ng "$(wf_variant needs "s=s.replace('    runs-on:','    needs: setup\n    runs-on:')")" "needs: がある"
wf_expect "working-directory: があると数えない" harness ng "$(wf_variant wd "s=s.replace('$RUNLINE','        working-directory: docs\n$RUNLINE')")" "working-directory: がある"
wf_expect "複数行の中身の if: も数えない" harness ng "$(wf_variant blockif "s=s.replace('          git config --global user.name \"ci\"','          if: false')")" "if: がある"
wf_expect "VERIFY_SUITES_FILE があると数えない" harness ng "$(wf_variant vsf "s=s.replace('          git config --global user.name \"ci\"','          echo VERIFY_SUITES_FILE=x >>\"\$GITHUB_ENV\"')")" "VERIFY_SUITES_FILE"
wf_expect "--group harness に --suite を足すと数えない" harness ng "$(wf_variant plussuite "s=s.replace('--group harness\n','--group harness --suite plans-lint\n')")" "--group harness が無い"
wf_expect "--group laravel は数えない" harness ng "$(wf_variant laravel "s=s.replace('--group harness\n','--group laravel\n')")" "--group harness が無い"
wf_expect "--group を2つ並べると数えない" harness ng "$(wf_variant twogroups "s=s.replace('--group harness\n','--group harness --group laravel\n')")" "--group harness が無い"
wf_expect "verify.sh を直接呼ばない run は数えない" harness ng "$(wf_variant echo "s=s.replace('run: bash scripts/verify.sh --group','run: echo bash scripts/verify.sh --group')")" "--group harness が無い"
wf_expect "行末のコメントの中の --group harness は数えない" harness ng "$(wf_variant incomment "s=s.replace('--group harness\n','--suite plans-lint # --group harness\n')")" "--group harness が無い"
wf_expect "引用符で囲んだ run は数えない（形を1つに限る）" harness ng "$(wf_variant quoted "s=s.replace('run: bash scripts/verify.sh --group harness','run: \"bash scripts/verify.sh --group harness\"')")" "--group harness が無い"
wf_expect "引用符付きのキー \"if\": は数えない" harness ng "$(wf_variant qif "s=s.replace('$RUNLINE','        \"if\": false\n$RUNLINE')")" "引用符で始まる"
wf_expect "引用符付きのキー 'continue-on-error': は数えない" harness ng "$(wf_variant qcoe "s=s.replace('$RUNLINE','        \'continue-on-error\': true\n$RUNLINE')")" "引用符で始まる"
wf_expect "引用符付きのキー \"env\": は数えない" harness ng "$(wf_variant qenv "s=s.replace('    runs-on:','    \"env\":\n      FOO: bar\n    runs-on:')")" "引用符で始まる"
wf_expect "キーの無いリストのブロックスカラー（- |）の中の run: の形の行は数えない" harness ng "$(wf_variant listlit "s=s.replace('$RUNLINE','        with:\n          args:\n            - |\n              run: bash scripts/verify.sh --group harness')")" "--group harness が無い"
wf_expect "キーの無いリストのブロックスカラー（- >）の中の run: の形の行は数えない" harness ng "$(wf_variant listfold "s=s.replace('$RUNLINE','        with:\n          args:\n            - >-\n              run: bash scripts/verify.sh --group harness')")" "--group harness が無い"
wf_expect "複数行の二重引用符スカラーの中の run: の形の行は数えない" harness ng "$(wf_variant dq "s=s.replace('$RUNLINE','        run: \"echo start\n          run: bash scripts/verify.sh --group harness\n          done\"\n$RUNLINE')")" "閉じない引用符"
wf_expect "複数行の一重引用符スカラーの中の run: の形の行は数えない" harness ng "$(wf_variant sq "s=s.replace('$RUNLINE','        run: \'echo start\n          run: bash scripts/verify.sh --group harness\n          done\'\n$RUNLINE')")" "閉じない引用符"
wf_expect "字下げのタブは読まない" harness ng "$(wf_variant tab "s=s.replace('$RUNLINE','\t$RUNLINE')")" "タブ"
wf_expect "行列のジョブは数えない（チェック名が行ごとに変わる）" harness ng "$(wf_variant matrix "s=s.replace('    runs-on:','    strategy:\n      matrix:\n        x: [a, b]\n    runs-on:')")" "--group harness が無い"
echo "-- 行で読めない書き方を拒否する（ExecPlan 006 U4 の Decision Log の残り。どれも直す前の読み方では通っていた）"
wf_expect "フロー形式の写像の値（defaults: {run: {shell: sh}}）" harness ng "$(wf_variant flowmap "s=s.replace('    runs-on:','    defaults: {run: {shell: sh}}\n    runs-on:')")" "値が「{」"
wf_expect "1行で閉じるフロー形式の配列の値（runs-on: [ubuntu-latest]）" harness ng "$(wf_variant flowseq1 "s=s.replace('    runs-on: ubuntu-latest','    runs-on: [ubuntu-latest]')")" "値が「[」"
wf_expect "複数行のフロー形式の配列（runs-on: [ / ubuntu-latest]）" harness ng "$(wf_variant flowseqml "s=s.replace('    runs-on: ubuntu-latest','    runs-on: [\n      ubuntu-latest]')")" "値が「[」"
wf_expect "複数行のフロー形式の写像（defaults: { / run: {shell: sh}}）" harness ng "$(wf_variant flowmapml "s=s.replace('    runs-on:','    defaults: {\n      run: {shell: sh}}\n    runs-on:')")" "値が「{」"
wf_expect "フロー形式の写像の要素（- {name: x, if: false}）" harness ng "$(wf_variant flowitem "s=s.replace('      - name: Verify\n','      - {name: Skip, if: false}\n      - name: Verify\n')")" "「{」"
wf_expect "アンカー付きのキー（&a if: false）" harness ng "$(wf_variant anchorkey "s=s.replace('$RUNLINE','        &a if: false\n$RUNLINE')")" "「&」"
wf_expect "アンカー付きの値（name: &n Verify）" harness ng "$(wf_variant anchorval "s=s.replace('      - name: Verify\n','      - name: &n Verify\n')")" "値が「&」"
wf_expect "エイリアスの値（timeout-minutes: *t）" harness ng "$(wf_variant alias "s=s.replace('    runs-on:','    timeout-minutes: *t\n    runs-on:')")" "値が「*」"
wf_expect "エイリアスのマージキーの値（<<: *skip）" harness ng "$(wf_variant mergekey "s=s.replace('$RUNLINE','        <<: *skip\n$RUNLINE')")" "読めないキー"
wf_expect "タグ付きのキー（!!str if: false）" harness ng "$(wf_variant tagkey "s=s.replace('$RUNLINE','        !!str if: false\n$RUNLINE')")" "「!」"
wf_expect "タグ付きの値（timeout-minutes: !!int 10）" harness ng "$(wf_variant tagval "s=s.replace('    runs-on:','    timeout-minutes: !!int 10\n    runs-on:')")" "値が「!」"
wf_expect "複合キー（? if / : false）" harness ng "$(wf_variant complex "s=s.replace('$RUNLINE','        ? if\n        : false\n$RUNLINE')")" "「?」"
wf_expect "キーの無い複合キー（- ? x）" harness ng "$(wf_variant complexitem "s=s.replace('      - name: Verify\n','      - ? x\n      - name: Verify\n')")" "「?」"
wf_expect "キーにコロンのあるブロックスカラー（a:b: |）の中の run: の形の行" harness ng "$(wf_variant colonblock "s=s.replace('$RUNLINE','        with:\n          a:b: |\n            run: bash scripts/verify.sh --group harness')")"
wf_expect "アンカー付きのブロックスカラー（args: &a |）の中の run: の形の行" harness ng "$(wf_variant anchorblock "s=s.replace('$RUNLINE','        with:\n          args: &a |\n            run: bash scripts/verify.sh --group harness')")" "「&」"
wf_expect "with: の下の run: は steps の run として数えない" harness ng "$(wf_variant withrun "s=s.replace('$RUNLINE','        with:\n  $RUNLINE')")" "--group harness が無い"
wf_expect "ジョブの直下の run: は数えない" harness ng "$(wf_variant jobrun "s=s.replace('$RUNLINE','        run: echo').replace('    runs-on:','    run: bash scripts/verify.sh --group harness\n    runs-on:')")" "--group harness が無い"
wf_expect "文書の区切り（---）の後の2つ目の文書" harness ng "$(wf_variant twodocs "s=s+'---\nname: other\n'")" "文書の区切り"
wf_expect "字下げの無いリスト（steps: と同じ位置の -）" harness ng "$(wf_variant indentless "s=s.replace('      - name: Verify\n$RUNLINE','    - name: Verify\n      run: bash scripts/verify.sh --group harness')")" "字下げの無いリスト"
wf_expect "同じキーの重複（run: を2つ）" harness ng "$(wf_variant dupkey "s=s.replace('$RUNLINE','$RUNLINE\n        run: echo skip')")" "同じキー"
wf_expect "1行に - が2つ（- - x）" harness ng "$(wf_variant dashdash "s=s.replace('      - name: Verify\n','      - - x\n      - name: Verify\n')")" "- が2つ"
echo "-- 行の区切りと制御文字・大文字まじりのキー（ExecPlan 006 U5 のレビューの推奨。BOM・単独の \\r・Run: 以外は直す前の読み方では通っていた）"
wf_expect "\\r\\n の行の区切りは読む" harness ok "$(wf_variant crlf "s=s.replace('\n','\r\n')")"
for cp in 2028 2029 0085; do
  wf_expect "U+$cp の後ろに if: false を隠す（- name: Verify<U+$cp>        if: false）" harness ng "$(wf_variant "sep$cp" "s=s.replace('      - name: Verify\n','      - name: Verify\u$cp        if: false\n')")" "U+$cp"
done
wf_expect "先頭の BOM（U+FEFF）" harness ng "$(wf_variant bom "s='\ufeff'+s")" "U+FEFF"
wf_expect "単独の \\r の後ろに if: false を隠す" harness ng "$(wf_variant cr "s=s.replace('      - name: Verify\n','      - name: Verify\r        if: false\n')")" "U+000D"
wf_expect "垂直タブ（U+000B）" harness ng "$(wf_variant vt "s=s.replace('      - name: Verify\n','      - name: Verify\x0b\n')")" "U+000B"
wf_expect "NUL（U+0000）" harness ng "$(wf_variant nul "s=s.replace('      - name: Verify\n','      - name: Verify\x00\n')")" "U+0000"
wf_expect "ステップの If: false（大文字まじり）" harness ng "$(wf_variant capif "s=s.replace('$RUNLINE','        If: false\n$RUNLINE')")" "大文字まじり"
wf_expect "ステップの Continue-on-error: true（大文字まじり）" harness ng "$(wf_variant capcoe "s=s.replace('$RUNLINE','        Continue-on-error: true\n$RUNLINE')")" "大文字まじり"
wf_expect "ジョブの ENV:（大文字）" harness ng "$(wf_variant capenv "s=s.replace('    runs-on:','    ENV:\n      FOO: bar\n    runs-on:')")" "大文字まじり"
wf_expect "Run: の検証（大文字まじり）は数えない" harness ng "$(wf_variant caprun "s=s.replace('        run: bash scripts/verify.sh --group harness','        Run: bash scripts/verify.sh --group harness')")" "大文字まじり"
wf_expect "with: の下の入力の名前（NAME・If）は大文字まじりでも当てない" harness ok "$(wf_variant capwith "s=s.replace('          python-version: \"3.12\"\n','          python-version: \"3.12\"\n          NAME: x\n          If: y\n')")"
# 名前（環境変数・入力）として綴りを問わないのは、直接の親が env・with の位置だけ。ジョブの id を with にしても、その下は名前でない
wf_expect "ジョブの id を with にして、その下のステップの If: false を隠す" harness ng "$(wf_variant jobwith "s=s.replace('  harness:\n','  with:\n').replace('$RUNLINE','        If: false\n$RUNLINE')")" "大文字まじり"
wf_expect "with: の下のさらに下（with.args.If）は名前の位置でない" harness ng "$(wf_variant withdeep "s=s.replace('          python-version: \"3.12\"\n','          python-version: \"3.12\"\n          args:\n            If: y\n')")" "大文字まじり"
wf_expect "絞り込みの無いワークフローは trigger を満たす" trigger ok "$WORK/wf/good.yml"
wf_expect "paths で絞ったワークフローは trigger を満たさない" trigger ng "$WORK/wf/paths.yml" "絞り込み"

# --- ci.yml の書き方の約束 ------------------------------------------------------------------------
echo "== ci: ci.yml の書き方の約束と、laravel のスイート・チェック名の網羅"
cat >"$WORK/wf/ci.yml" <<'EOF'
name: ci
# 頭のコメントの verify.sh --suite lx は数えない
on:
  pull_request:
  workflow_dispatch:
permissions:
  contents: read
jobs:
  lint:
    name: lint
    runs-on: ubuntu-latest
    steps:
      - name: Checkout
        uses: actions/checkout@0000000000000000000000000000000000000000 # v0
      - name: Verify
        run: bash scripts/verify.sh --suite la --suite lb
  pest:
    name: pest
    runs-on: ubuntu-latest
    strategy:
      fail-fast: false
      matrix:
        db: [mysql-8.0, mariadb-10.6]
    services:
      db:
        image: ${{ matrix.db == 'mariadb-10.6' && 'mariadb:10.6' || 'mysql:8.0' }}
        ports:
          - 3306:3306
        options: >-
          --health-cmd="mysqladmin ping -h 127.0.0.1 --protocol=tcp -ppassword"
    env:
      EXPECTED_DB_SERVER: ${{ matrix.db }}
    steps:
      - name: Prepare
        run: |
          cp .env.example .env
      - name: Verify
        run: bash scripts/verify.sh --suite lc # --suite ld はコメント
EOF
CI_LARAVEL=$'la\nlb\nlc'
CI_CHECKS=$'harness\nlint\npest (mysql-8.0)\npest (mariadb-10.6)'
ci_variant() { variant "$WORK/wf/ci.yml" "$@"; }
ci_expect() { # ci_expect <説明> <ok|ng> <ファイル> [理由に含まれるべき文字列] [laravel のスイート] [期待するチェック]
  local desc=$1 want=$2 f=$3 why=${4:-} r rc
  if [ -z "$f" ] || [ ! -f "$f" ]; then ng "$desc（フィクスチャを作れない）"; return; fi
  if cmp -s "$f" "$WORK/wf/ci.yml" && [ "$f" != "$WORK/wf/ci.yml" ]; then ng "$desc（置換が当たらずフィクスチャが ci.yml のまま）"; return; fi
  r=$(wf ci "$f" "${5-$CI_LARAVEL}" "${6-$CI_CHECKS}" 2>&1); rc=$?
  if [ "$want" = ok ] && [ "$rc" -eq 0 ] && [ "$r" = OK ]; then ok "$desc"; return; fi
  if [ "$want" = ng ] && [ "$rc" -eq 1 ] && [ "$r" != OK ]; then
    case "$r" in *"$why"*) ok "$desc"; return ;; esac
  fi
  ng "$desc（rc=$rc、期待 $want${why:+「$why」}）" "$r"
}
VLINE='        run: bash scripts/verify.sh --suite lc # --suite ld はコメント'
ci_expect "約束どおりの ci.yml は通る（コメント行と1行の run の行末コメントの --suite は数えない）" ok "$WORK/wf/ci.yml"
ci_expect "行末コメントの --suite ld を数えない（ld が無いと落ちる）" ng "$WORK/wf/ci.yml" "ld: すべての PR で走る ci.yml に --suite ld が無い" $'la\nlb\nlc\nld'
ci_expect "コメント行の --suite を数えない" ng "$(ci_variant cicomment "s=s.replace('$VLINE','        # run: bash scripts/verify.sh --suite lc\n        run: bash scripts/verify.sh --suite ld')")" "lc: すべての PR で走る ci.yml に --suite lc が無い" $'la\nlb\nlc\nld'
ci_expect "laravel のスイートが ci.yml に無い" ng "$(ci_variant cimissing "s=s.replace(' --suite lb','')")" "lb: すべての PR で走る ci.yml に --suite lb が無い"
ci_expect "laravel のスイートが2つのジョブに現れる" ng "$(ci_variant citwice "s=s.replace('--suite lc #','--suite lc --suite la #')")" "la: ci.yml に 2 回ある"
ci_expect "laravel のスイートが同じ1行に2回現れる" ng "$(ci_variant citwice1 "s=s.replace('--suite la --suite lb','--suite la --suite lb --suite lb')")" "lb: ci.yml に 2 回ある"
ci_expect "laravel でないスイート（harness のもの）を ci.yml で回す" ng "$(ci_variant ciharness "s=s.replace('--suite la --suite lb','--suite la --suite lb --suite hx')")" "--suite hx は laravel のグループのスイートでない"
ci_expect "ジョブのチェック名が EXPECTED_CHECKS に無い" ng "$WORK/wf/ci.yml" "ci.yml のチェック名 lint が EXPECTED_CHECKS に無い" "$CI_LARAVEL" $'harness\npest (mysql-8.0)\npest (mariadb-10.6)'
ci_expect "行列から組み立てたチェック名が EXPECTED_CHECKS に1つ欠ける" ng "$WORK/wf/ci.yml" "ci.yml のチェック名 pest (mariadb-10.6) が EXPECTED_CHECKS に無い" "$CI_LARAVEL" $'harness\nlint\npest (mysql-8.0)'
ci_expect "行列の無いチェック名（pest）だけでは行ごとの名前に足りない" ng "$WORK/wf/ci.yml" "pest (mysql-8.0) が EXPECTED_CHECKS に無い" "$CI_LARAVEL" $'harness\nlint\npest'
ci_expect "複数行の run（|）の中に --suite がある" ng "$(ci_variant cilit "s=s.replace('$VLINE','        run: |\n          bash scripts/verify.sh --suite lc')")" "検証のステップ"
ci_expect "複数行の run（>-）の中に verify.sh と --suite がある" ng "$(ci_variant cifold "s=s.replace('$VLINE','        run: >-\n          bash scripts/verify.sh\n          --suite lc')")" "検証のステップ"
ci_expect "検証のステップと別に、複数行の run の中に --suite がある" ng "$(ci_variant cilit2 "s=s.replace('          cp .env.example .env','          cp .env.example .env\n          bash scripts/verify.sh --suite lc')")" "複数行のスカラーの中に verify.sh か --suite"
ci_expect "verify.sh の1行の run が次の行へ続く（|| true）" ng "$(ci_variant cicont "s=s.replace('--suite la --suite lb\n','--suite la --suite lb\n          || true\n')")"
ci_expect "verify.sh の1行の run が次の行へ続く（and more）" ng "$(ci_variant cicont2 "s=s.replace('--suite la --suite lb\n','--suite la --suite lb\n          and more\n')")" "1行で終わらない"
ci_expect "verify.sh の別の形（--group laravel）" ng "$(ci_variant cigroup "s=s.replace('--suite la --suite lb','--group laravel')")" "検証のステップ"
ci_expect "verify.sh の別の形（引用符で囲んだ run）" ng "$(ci_variant ciquoted "s=s.replace('run: bash scripts/verify.sh --suite la --suite lb','run: \"bash scripts/verify.sh --suite la --suite lb\"')")" "検証のステップ"
ci_expect "verify.sh の後ろに --suite 以外がある" ng "$(ci_variant citail "s=s.replace('--suite la --suite lb','--suite la --suite lb || true')")" "検証のステップ"
ci_expect "検証でない run に --suite がある" ng "$(ci_variant ciecho "s=s.replace('          cp .env.example .env\n','          cp .env.example .env\n      - name: Echo\n        run: echo --suite lc\n')")" "1行の検証の run の外に verify.sh か --suite"
ci_expect "with: の下の run: は検証として数えない" ng "$(ci_variant ciwith "s=s.replace('$VLINE','        with:\n  $VLINE')")" "検証のステップ"
ci_expect "ステップの continue-on-error" ng "$(ci_variant cicoe "s=s.replace('$VLINE','        continue-on-error: true\n$VLINE')")" "continue-on-error: がある"
ci_expect "ジョブの continue-on-error" ng "$(ci_variant cicoejob "s=s.replace('    name: lint\n','    name: lint\n    continue-on-error: true\n')")" "continue-on-error: がある"
ci_expect "検証のステップの if:" ng "$(ci_variant ciif "s=s.replace('$VLINE','        if: false\n$VLINE')")" "検証のステップに if: がある"
ci_expect "ジョブの if:" ng "$(ci_variant cijobif "s=s.replace('    name: lint\n','    name: lint\n    if: false\n')")" "ジョブ lint に if: がある"
ci_expect "ジョブに name: が無い" ng "$(ci_variant cinoname "s=s.replace('    name: lint\n','')")" "ジョブ lint に1行の name:"
ci_expect "ジョブの name: に式がある" ng "$(ci_variant ciexprname "s=s.replace('    name: pest\n','    name: pest-\${{ matrix.db }}\n')")" "ジョブ pest に1行の name:"
ci_expect "ジョブの name: が次の行へ続く" ng "$(ci_variant cicontname "s=s.replace('    name: lint\n','    name: lint\n      more\n')")" "ジョブ lint に1行の name:"
ci_expect "行列が1行の配列でない（ブロックのリスト）" ng "$(ci_variant ciblockmatrix "s=s.replace('        db: [mysql-8.0, mariadb-10.6]\n','        db:\n          - mysql-8.0\n          - mariadb-10.6\n')")" "行列"
ci_expect "行列の include" ng "$(ci_variant ciinclude "s=s.replace('        db: [mysql-8.0, mariadb-10.6]\n','        db: [mysql-8.0]\n        include:\n          - db: mariadb-10.6\n')")" "行列"
ci_expect "行列の exclude" ng "$(ci_variant ciexclude "s=s.replace('        db: [mysql-8.0, mariadb-10.6]\n','        db: [mysql-8.0, mariadb-10.6]\n        exclude:\n          - db: mysql-8.0\n')")" "行列"
ci_expect "行列の include（1行の配列）" ng "$(ci_variant ciinclude1 "s=s.replace('        db: [mysql-8.0, mariadb-10.6]\n','        include: [mysql-8.0]\n')")" "値が「[」"
ci_expect "行列のキーが2つ" ng "$(ci_variant citwokeys "s=s.replace('        db: [mysql-8.0, mariadb-10.6]\n','        db: [mysql-8.0, mariadb-10.6]\n        php: [a]\n')")" "行列のキーが1つでない"
ci_expect "行列の値が式" ng "$(ci_variant ciexprmatrix "s=s.replace('        db: [mysql-8.0, mariadb-10.6]\n','        db: \${{ fromJSON(vars.DBS) }}\n')")" "1行の配列でない"
ci_expect "行列の外の1行の配列は拒否する" ng "$(ci_variant ciflowelse "s=s.replace('    runs-on: ubuntu-latest\n    steps:','    runs-on: [ubuntu-latest]\n    steps:')")" "値が「[」"
ci_expect "strategy に matrix と fail-fast 以外" ng "$(ci_variant cimaxpar "s=s.replace('      fail-fast: false\n','      fail-fast: false\n      max-parallel: 1\n')")" "max-parallel"
ci_expect "検証のステップが無いジョブ" ng "$(ci_variant cinoverify "s=s.replace('        run: bash scripts/verify.sh --suite la --suite lb\n','        run: echo none\n')")" "ジョブ lint の検証のステップ"
ci_expect "検証のステップが2つあるジョブ" ng "$(ci_variant citwoverify "s=s.replace('        run: bash scripts/verify.sh --suite la --suite lb\n','        run: bash scripts/verify.sh --suite la\n      - name: Verify2\n        run: bash scripts/verify.sh --suite lb\n')")" "ジョブ lint の検証のステップ"
ci_expect "再利用ワークフローのジョブ（uses:）" ng "$(ci_variant ciuses "s=s.replace('    name: lint\n','    name: lint\n    uses: ./.github/workflows/x.yml\n')")" "ジョブ lint に uses: がある"
ci_expect "shell:" ng "$(ci_variant cishell "s=s.replace('$VLINE','        shell: sh\n$VLINE')")" "shell: がある"
ci_expect "defaults:" ng "$(ci_variant cidefaults "s=s.replace('permissions:','defaults:\n  run:\n    working-directory: x\npermissions:')")" "defaults: がある"
ci_expect "VERIFY_SUITES_FILE" ng "$(ci_variant civsf "s=s.replace('      EXPECTED_DB_SERVER:','      VERIFY_SUITES_FILE: x\n      EXPECTED_DB_SERVER:')")" "VERIFY_SUITES_FILE"
ci_expect "permissions が contents: read だけでない" ng "$(ci_variant ciperm "s=s.replace('  contents: read\n','  contents: write\n')")" "permissions"
ci_expect "ジョブの permissions" ng "$(ci_variant cijobperm "s=s.replace('    name: lint\n','    name: lint\n    permissions:\n      contents: write\n')")" "permissions"
ci_expect "ci.yml を paths で絞る" ng "$(ci_variant cipaths "s=s.replace('  pull_request:\n','  pull_request:\n    paths:\n      - app/**\n')")" "絞り込み"
ci_expect "チェック名の重複（2つのジョブが同じ name:）" ng "$(ci_variant cidupname "s=s.replace('  pest:\n','  lint2:\n    name: lint\n    runs-on: ubuntu-latest\n    steps:\n      - name: Verify\n        run: bash scripts/verify.sh --suite lz\n  pest:\n')")" "チェック名が重複している: lint" $'la\nlb\nlc\nlz'
ci_expect "アンカー（&）とエイリアス（*）で検証のステップを写す" ng "$(ci_variant cialias "s=s.replace('      - name: Verify\n        run: bash scripts/verify.sh --suite la','      - &v\n        name: Verify\n        run: bash scripts/verify.sh --suite la')")" "「&」"
ci_expect "検証のステップの If:（大文字まじり）" ng "$(ci_variant cicapif "s=s.replace('$VLINE','        If: false\n$VLINE')")" "大文字まじり"
ci_expect "ジョブの IF:（大文字）" ng "$(ci_variant cicapjobif "s=s.replace('    name: lint\n','    name: lint\n    IF: false\n')")" "大文字まじり"
ci_expect "Continue-on-error:（大文字まじり）" ng "$(ci_variant cicapcoe "s=s.replace('$VLINE','        Continue-on-error: true\n$VLINE')")" "大文字まじり"
ci_expect "ジョブの Permissions:（大文字まじり）" ng "$(ci_variant cicapperm "s=s.replace('    name: lint\n','    name: lint\n    Permissions:\n      contents: write\n')")" "大文字まじり"
ci_expect "Shell:（大文字まじり）" ng "$(ci_variant cicapshell "s=s.replace('$VLINE','        Shell: sh\n$VLINE')")" "大文字まじり"
ci_expect "env の名前（DB_HOST・NAME・SHELL）は大文字でも当てない" ok "$(ci_variant cienvnames "s=s.replace('      EXPECTED_DB_SERVER:','      DB_HOST: x\n      NAME: y\n      SHELL: z\n      EXPECTED_DB_SERVER:')")"
ci_expect "トップレベルの env の名前（NAME・If）は当てない" ok "$(ci_variant citopenv "s=s.replace('permissions:','env:\n  NAME: x\n  If: y\npermissions:')")"
ci_expect "ステップの env・with の名前（NAME・If）は当てない" ok "$(ci_variant cistepenv "s=s.replace('$VLINE','        env:\n          NAME: x\n          If: y\n        with:\n          NAME: x\n          If: y\n$VLINE')")"
ci_expect "サービスの env の名前（If）は当てない" ok "$(ci_variant cisvcenv "s=s.replace('        ports:\n','        env:\n          If: y\n        ports:\n')")"
ci_expect "コンテナの env の名前（If）は当てない" ok "$(ci_variant cicontenv "s=s.replace('    name: lint\n','    name: lint\n    container:\n      image: x\n      env:\n        If: y\n')")"
ci_expect "ジョブの id を env にして、ジョブの If: false を隠す" ng "$(ci_variant cijobenv "s=s.replace('  lint:\n    name: lint\n','  env:\n    name: lint\n    If: false\n')")" "大文字まじり"
ci_expect "ジョブの id を with にして、検証のステップの If: false を隠す" ng "$(ci_variant cijobwith "s=s.replace('  lint:\n    name: lint\n','  with:\n    name: lint\n').replace('        run: bash scripts/verify.sh --suite la --suite lb\n','        If: false\n        run: bash scripts/verify.sh --suite la --suite lb\n')")" "大文字まじり"
ci_expect "サービスの id を env にして、その下の Image を隠す" ng "$(ci_variant cisvcidenv "s=s.replace('      db:\n        image:','      env:\n        Image: x\n        image:')")" "大文字まじり"
ci_expect "ジョブの env の下のさらに下（env.X.If）は名前の位置でない" ng "$(ci_variant cienvdeep "s=s.replace('      EXPECTED_DB_SERVER:','      X:\n        If: y\n      EXPECTED_DB_SERVER:')")" "大文字まじり"
ci_expect "U+2028 の後ろに検証のステップの if: false を隠す" ng "$(ci_variant cisep "s=s.replace('      - name: Verify\n        run: bash scripts/verify.sh --suite la','      - name: Verify\u2028        if: false\n        run: bash scripts/verify.sh --suite la')")" "U+2028"

# --- ワークフローのディレクトリ全体の網羅 ------------------------------------------------------------
echo "== coverage: グループごとに、すべての PR で回るワークフローがある"
mkdir -p "$WORK/cov" || exit 1
NL=$'\n'
cov_dir() { # cov_dir <名前> <harness.yml の元> <ci.yml の元>: フィクスチャのワークフローのディレクトリを作ってパスを返す
  local d="$WORK/cov/$1"; mkdir -p "$d" && cp "$2" "$d/harness.yml" && { [ -z "$3" ] || cp "$3" "$d/ci.yml"; } && echo "$d"
}
cov_expect() { # cov_expect <説明> <期待（「名前」か「!種類」の一覧。1行ずつ）> <ディレクトリ> [harness] [laravel] [期待するチェック]
  local desc=$1 want=$2 d=$3 got r
  r=$(wf coverage "$d" "${4-hx}" "${5-$CI_LARAVEL}" "${6-$CI_CHECKS}" 2>&1)
  got=$(printf '%s\n' "$r" | sed 's/:.*//' | grep -v '^OK$')
  if [ "$got" = "$want" ]; then ok "$desc"; else ng "$desc（期待「$want」）" "$r"; fi
}
cov_expect "--group harness のワークフローと約束どおりの ci.yml で全部回る" "" "$(cov_dir ok "$WORK/wf/good.yml" "$WORK/wf/ci.yml")"
cov_expect "laravel のスイートが ci.yml に無い" ld "$(cov_dir missing "$WORK/wf/good.yml" "$WORK/wf/ci.yml")" hx $'la\nlb\nlc\nld'
cov_expect "laravel のスイートが ci.yml のコメントにだけある" lc "$(cov_dir comment "$WORK/wf/good.yml" "$WORK/wf/cicomment.yml")" hx $'la\nlb\nlc\nld' "$CI_CHECKS"
d=$(cov_dir other "$WORK/wf/good.yml" "$WORK/wf/cimissing.yml") && printf '%s\n' "$(cat "$WORK/wf/good.yml")" '      - name: Extra' '        run: bash scripts/verify.sh --suite lb' >"$d/extra.yml"
cov_expect "laravel のスイートが ci.yml 以外のワークフローにだけある" lb "$d"
cov_expect "ci.yml を paths で絞ると laravel のスイートは全部回らない" $'la\nlb\nlc\n!ci.yml' "$(cov_dir cipaths "$WORK/wf/good.yml" "$WORK/wf/cipaths.yml")"
cov_expect "ci.yml が約束から外れると laravel のスイートは全部回らない" $'la\nlb\nlc\n!ci.yml' "$(cov_dir cilit "$WORK/wf/good.yml" "$WORK/wf/cilit.yml")"
cov_expect "ci.yml が無いと laravel のスイートは回らない" $'la\nlb\nlc\n!ci.yml' "$(cov_dir noci "$WORK/wf/good.yml" "")"
cov_expect "--group harness のワークフローを paths で絞ると harness のスイートは回らない" hx "$(cov_dir hpaths "$WORK/wf/paths.yml" "$WORK/wf/ci.yml")" hx "$CI_LARAVEL" $'lint\npest (mysql-8.0)\npest (mariadb-10.6)'
cov_expect "--group harness が if: 付きなら harness のスイートは回らない" hx "$(cov_dir hif "$WORK/wf/stepif.yml" "$WORK/wf/ci.yml")" hx "$CI_LARAVEL" $'lint\npest (mysql-8.0)\npest (mariadb-10.6)'
cov_expect "--group harness が with: の下にだけあると harness のスイートは回らない" hx "$(cov_dir hwith "$WORK/wf/withrun.yml" "$WORK/wf/ci.yml")" hx "$CI_LARAVEL" $'lint\npest (mysql-8.0)\npest (mariadb-10.6)'
cov_expect "harness のスイートを ci.yml の --suite に並べても回らない（--group harness が要り、ci.yml には置けない）" $'hx\n!ci.yml' "$(cov_dir hsuite "$WORK/wf/laravel.yml" "$WORK/wf/ciharness.yml")" hx "$CI_LARAVEL" $'lint\npest (mysql-8.0)\npest (mariadb-10.6)'
cov_expect "2つのグループにあるスイート" lc "$(cov_dir both "$WORK/wf/good.yml" "$WORK/wf/ci.yml")" $'hx\nlc'
cov_expect "EXPECTED_CHECKS に ci.yml のチェック名が欠ける" '!checks' "$(cov_dir chkmiss "$WORK/wf/good.yml" "$WORK/wf/ci.yml")" hx "$CI_LARAVEL" $'harness\nlint\npest (mysql-8.0)'
cov_expect "EXPECTED_CHECKS に harness のチェック名が欠ける" '!checks' "$(cov_dir chkharness "$WORK/wf/good.yml" "$WORK/wf/ci.yml")" hx "$CI_LARAVEL" $'lint\npest (mysql-8.0)\npest (mariadb-10.6)'
cov_expect "EXPECTED_CHECKS に、どのジョブも出さない名前がある（名前を変えた後の残り）" '!checks' "$(cov_dir chkstale "$WORK/wf/good.yml" "$WORK/wf/ci.yml")" hx "$CI_LARAVEL" "${CI_CHECKS}${NL}pest"

# --- 本物 ---------------------------------------------------------------------------------------
echo "== 本物のワークフロー・一覧・EXPECTED_CHECKS"
real_h=$(cd "$ROOT" && bash "$VERIFY" --list --group harness 2>&1) || ng "本物の一覧の --list --group harness が失敗した" "$real_h"
real_l=$(cd "$ROOT" && bash "$VERIFY" --list --group laravel 2>&1) || ng "本物の一覧の --list --group laravel が失敗した" "$real_l"
real_all=$(cd "$ROOT" && bash "$VERIFY" --list 2>&1) || ng "本物の一覧の --list が失敗した" "$real_all"
config=$(bash "$MERGE" --show-config 2>&1) || ng "merge-pr.sh --show-config が失敗した" "$config"
real_checks=$(awk -F'\t' '$1 == "check" {print $2}' <<<"$config")
if [ "$(printf '%s\n' "$real_h" "$real_l" | grep -c .)" -eq "$(grep -c . <<<"$real_all")" ]; then ok "本物の一覧のスイートはすべて harness か laravel にある"; else ng "どのグループにも無いスイートがある" "$real_all"; fi
if wf harness "$ROOT/.github/workflows/harness.yml" >/dev/null; then ok "harness.yml がすべての PR で --group harness を回す"; else ng "harness.yml が --group harness を回す形でない" "$(wf harness "$ROOT/.github/workflows/harness.yml")"; fi
r=$(wf ci "$ROOT/.github/workflows/ci.yml" "$real_l" "$real_checks" 2>&1)
if [ "$r" = OK ]; then ok "ci.yml が書き方の約束どおりで、laravel のスイートとチェック名を網羅する"; else ng "ci.yml が約束から外れるか網羅しない" "$r"; fi
r=$(wf coverage "$ROOT/.github/workflows" "$real_h" "$real_l" "$real_checks" 2>&1)
if [ "$r" = OK ]; then ok "本物の全スイートが CI で回り、EXPECTED_CHECKS がワークフローのチェック名と一致する"; else ng "CI で回らないスイートか、EXPECTED_CHECKS とのずれがある" "$r"; fi
n_h=$(grep -c . <<<"$real_h") n_l=$(grep -c . <<<"$real_l")
if [ "$n_h" -ge 12 ] && [ "$n_l" -ge 6 ]; then ok "本物の一覧の harness $n_h 本・laravel $n_l 本を検査した"; else ng "本物の一覧が harness $n_h 本・laravel $n_l 本（12本以上・6本以上のはず）"; fi
for want in laravel-pest laravel-arch laravel-pint laravel-larastan laravel-build laravel-browser; do
  if grep -Fxq -- "$want" <<<"$real_l"; then ok "laravel のグループ: $want"; else ng "laravel のグループに無い: $want" "$real_l"; fi
done

echo "---------------------------------------------"
echo "成功: $pass / 失敗: $fail"
if [ "$fail" -eq 0 ]; then echo "すべて期待どおり"; exit 0; fi
exit 1

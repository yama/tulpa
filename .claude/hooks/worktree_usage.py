"""ワークツリーを別のセッションが使っているかの判定。

**判定の持ち主はここ1つ。** 今の使い手は `block-destructive.py`（他人が使用中の
ワークツリーの remove / unlock / move・`rm -r` を止める）。ExecPlan の自走手順から
同じ判定を使うときも、ここを呼び、書き写さない（片方だけ直るのを避ける）。

■ 「使用中」の材料は2つ（どちらかに当たれば使用中）

1. git の lock —— `EnterWorktree` は `claude session <名前> (pid <pid> start <開始時刻>)`
   を書く。`/proc/<pid>/stat` の22番目（開始時刻）と突き合わせ、pid の再利用と
   異常終了で残った lock を見分ける
2. `/proc/*/cwd` —— 配下を cwd に持つプロセス。lock の付かない起動経路を補う

■ **自分のセッションの分は除く**

除かないと自分の片付け・自分のワークツリーでの再開まで止める。
自分 = この判定を走らせたプロセスの祖先のうち最も近い claude プロセスと、その子孫
（それより上の祖先には別セッションの親が居る）。
フックから呼べばフックを起動したセッションになる。

テストでは環境変数で `/proc` と git の共通ディレクトリを差し替える
（`test-block-destructive.sh` の `W-1` が使う）。
"""

import os
import re
import subprocess

WORKTREE_PROC_ENV = "BLOCK_DESTRUCTIVE_PROC_ROOT"          # テスト用の差し替え
WORKTREE_GIT_ENV = "BLOCK_DESTRUCTIVE_GIT_COMMON_DIR"      # 同上
CLAUDE_LOCK = re.compile(r"^claude session (.*) \(pid (\d+) start (\d+)\)")
DELETED_SUFFIX = " (deleted)"
GIT_STATUS_TIMEOUT = 5          # 秒。超えたら判定不能として扱う


class Undecidable(Exception):
    """判定材料が読めない。呼び出し側は止める側へ倒す"""


def git_output(cwd, args):
    """`cwd` で git を実行して標準出力を返す。

    戻り値は (判定できたか, 標準出力)。
    **外部コマンドの失敗・タイムアウトは握りつぶさない**（コア原則「隠蔽の禁止」）——
    判定できなければ (False, "") を返し、呼び出し側が止める側へ倒す。
    `--no-optional-locks` は他セッションと index ロックを取り合わないため
    """
    if not cwd or not isinstance(cwd, str) or not os.path.isdir(cwd):
        return False, ""
    try:
        proc = subprocess.run(
            ["git", "--no-optional-locks", "-C", cwd] + args,
            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            timeout=GIT_STATUS_TIMEOUT,
        )
    except Exception:                  # git が無い・実行できない・タイムアウト
        return False, ""
    if proc.returncode != 0:           # リポジトリ外・ref が無い・破損
        return False, ""
    return True, proc.stdout.decode("utf-8", "replace")


def _basename(value):
    return value.rsplit("/", 1)[-1]


def proc_root():
    return os.environ.get(WORKTREE_PROC_ENV) or "/proc"


def proc_stat(root, pid):
    """(ppid, 開始時刻) を返す。読めなければ None（プロセスが消えた等）。

    comm は括弧の中に空白を含みうるので、最後の `)` の後ろから数える
    """
    try:
        with open(os.path.join(root, pid, "stat")) as handle:
            text = handle.read()
    except OSError:
        return None
    fields = text.rsplit(")", 1)[-1].split()
    if len(fields) < 20:
        return None
    return fields[1], fields[19]       # 4番目（ppid）と22番目（starttime）


def proc_comm(root, pid):
    try:
        with open(os.path.join(root, pid, "comm")) as handle:
            return handle.read().strip()
    except OSError:
        return "?"


def is_claude(root, pid):
    """Claude Code のプロセスか（ネイティブ版 / node 版の両方）"""
    try:
        with open(os.path.join(root, pid, "cmdline"), "rb") as handle:
            argv = handle.read().decode("utf-8", "replace").split("\0")
    except OSError:
        return False
    try:
        exe = os.readlink(os.path.join(root, pid, "exe"))
    except OSError:
        exe = ""
    head = _basename(argv[0])
    if head == "claude" or "/claude/versions/" in exe:
        return True
    return head.startswith("node") and any("claude" in arg for arg in argv[1:])


def process_table(root):
    """{pid: (ppid, cwd)}。cwd が読めないプロセス（他ユーザー）は None。

    **`/proc` 自体が読めなければ判定できない**（Undecidable）
    """
    try:
        names = os.listdir(root)
    except OSError:
        raise Undecidable("%s が読めません" % root)
    table = {}
    for name in names:
        if not name.isdigit():
            continue
        stat = proc_stat(root, name)
        if stat is None:
            continue                   # 走査中に消えた
        try:
            cwd = os.readlink(os.path.join(root, name, "cwd"))
        except OSError:
            cwd = None
        table[name] = (stat[0], cwd)
    return table


def own_processes(root, table):
    """自分のセッションに属する pid の集合と、セッションの pid を返す。

    自分自身から祖先を辿り、最初の claude プロセスまでの鎖と、
    そのプロセスの子孫を「自分」とする。claude が見つからなければ鎖だけ
    """
    try:
        pid = os.readlink(os.path.join(root, "self"))
    except OSError:
        raise Undecidable("%s/self が読めません" % root)
    chain, session = [], None
    while pid and pid != "0" and pid not in chain:
        chain.append(pid)
        if is_claude(root, pid):
            session = pid
            break
        stat = proc_stat(root, pid)
        if stat is None:
            break
        pid = stat[0]
    own = set(chain)
    if session:
        children = {}
        for child, (parent, _) in table.items():
            children.setdefault(parent, []).append(child)
        # **鎖の上のプロセスも辿る。** 訪問済みを `own` で兼ねると、鎖の上のシェルの
        # 別の子（同じパイプラインの `| sed`）に降りず、自分を他人と読む
        visited, queue = {session}, [session]
        while queue:
            for child in children.get(queue.pop(), []):
                if child not in visited:
                    visited.add(child)
                    queue.append(child)
        own |= visited
    return own, session


def git_common_dir(cwd):
    """共通の git ディレクトリ（絶対パス）。読めなければ None"""
    common = os.environ.get(WORKTREE_GIT_ENV)
    if common:
        return common
    decided, out = git_output(cwd, ["rev-parse", "--path-format=absolute",
                                    "--git-common-dir"])
    if not decided or not out.strip():
        return None
    return out.strip()


def linked_worktrees(cwd):
    """このリポジトリの linked worktree を [(root, 管理ディレクトリ)] で返す。

    git が読めなければ None（判定できない）。main の作業ツリーは含めない
    """
    common = git_common_dir(cwd)
    if common is None:
        return None
    base = os.path.join(common, "worktrees")
    try:
        ids = sorted(os.listdir(base))
    except FileNotFoundError:
        return []
    except OSError:
        return None
    found = []
    for entry in ids:
        admin = os.path.join(base, entry)
        try:
            with open(os.path.join(admin, "gitdir")) as handle:
                gitdir = handle.read().strip()
        except OSError:
            return None
        # `worktree.useRelativePaths` で作ると、管理ディレクトリ基準の相対パスが入る
        if not os.path.isabs(gitdir):
            gitdir = os.path.join(admin, gitdir)
        found.append((os.path.normpath(os.path.dirname(gitdir)), admin))
    return found


def worktree_users(root, admin, procroot, table, own, nested=()):
    """root を使っている他セッションの証拠を返す（空なら使用中でない）。

    `nested` は root の配下にある別のワークツリー。そこを cwd に持つプロセスは root の
    利用者に数えない —— 本体の作業ツリーの下には `.claude/worktrees/` があるので、
    除かないと他のワークツリーの作業が全部「本体を使っている」に見える
    """
    evidence = []
    if admin:
        try:
            with open(os.path.join(admin, "locked")) as handle:
                lock = handle.read().strip()
        except OSError:
            lock = ""
        match = CLAUDE_LOCK.match(lock)
        if match and match.group(2) not in own:
            stat = proc_stat(procroot, match.group(2))
            if stat and stat[1] == match.group(3):
                evidence.append("lock: claude session %s (pid %s)"
                                % (match.group(1), match.group(2)))
    for pid, (_, cwd) in sorted(table.items(), key=lambda item: int(item[0])):
        if pid in own or not cwd:
            continue
        if cwd.endswith(DELETED_SUFFIX):
            cwd = cwd[:-len(DELETED_SUFFIX)]
        if any(cwd == inner or cwd.startswith(inner + "/") for inner in nested):
            continue
        if cwd == root or cwd.startswith(root + "/"):
            evidence.append("pid %s (%s) の cwd" % (pid, proc_comm(procroot, pid)))
    return evidence

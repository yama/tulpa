#!/usr/bin/env python3
"""破壊的コマンドの判定本体（block-destructive.sh から呼ばれる）。

標準入力に PreToolUse の JSON を受け取り、**止めるべきなら理由を1行だけ標準出力へ**
書いて終了する。通すときは何も書かない。異常終了（非ゼロ）は呼び出し側が
「判定不能」として deny に倒す。人へ確認を求める（ask）ときは、理由の先頭に
`ASK_PREFIX`（`ASK` とタブ）を付ける。今は `merge-pr.sh --human-instructed` だけで、
deny が1つでもあれば deny を返す。

**判定はシェルと同じ規則でトークン化してから行う。**
正規表現でコマンド文字列を走査する方式は、クォートの内側と実行を区別できない ——
`git commit -m "Drop table users_old"` が `DROP TABLE` に当たり、
`find . -iname "*soft-delete*.php"` が `-delete` に当たって止まってしまう。
引数の境界も、コマンド位置も、シェルの語彙でしか決まらない。

判定の組み立ては3段。

  1. **解析** —— コマンド文字列を「パイプライン → コマンド → 語」へ分解する。
     クォート（`'...'` / `"..."` / `$'...'`）は剥がして語の値にし、
     コマンド置換（`$( )` / backtick、入れ子を含む）とヒアドキュメントは
     別の断片として持つ。リダイレクトは演算子として扱い、その対象語は
     コマンドの引数に数えない
  2. **解決** —— ラッパー（`sudo` / `env` / `xargs` / `docker exec` / `bash -c` など）を
     剥がして「実際に実行されるコマンド名と引数」を出す。
     `docker compose exec app php artisan down -v` の `down` が
     compose のサブコマンドでないことは、ここで分かる
  3. **判定** —— 解決したコマンドごとに規則を当てる。ref 名もパス名も
     **語の値との一致**で見るため、文字列の中に現れた `main` は拾わない

**実行環境を見るのは `git reset --hard` とワークツリーの削除だけ。** 他は綴りだけで決める ——
`git reset --hard` は「何が失われるか」が作業ツリーと reset 先の中身でしか
決まらないため、フックへ渡る `cwd` で `git status` と reset 先のツリーを読む
（`check_reset_hard()`）。ワークツリーの削除（`git worktree remove/unlock/move`・
`rm -r`）は「他のセッションが使用中か」が lock と `/proc` でしか決まらない
（`check_worktree_in_use()`）。

**設計上の限界（トークン化でも解けないもの）。**
実行時の展開は追えない ——  `rm -rf $DIR` / `rm -rf sr*` / `git branch -D $BRANCH` の
対象は静的には決まらないので通る。`curl ... | bash` や `ssh host '...'` の中身、
`psql -f drop.sql` のファイル内容も見えない。**ここは仕組みで塞げない。**
一方、対象を「見えないまま消す」形（`xargs` 経由の `rm` / `git branch -D`、
`git push --all` / `--mirror` / `--prune`）は、名前を確かめられない時点で止める。

検証は .claude/scripts/tests/test-block-destructive.sh（すり抜けと誤爆の両方を持つ）。
**判定を触ったら必ず走らせる。**
"""

import importlib.util
import itertools
import json
import os
import re
import stat
import subprocess
import sys

# --- 判定に使う定数 -------------------------------------------------------


# **ワークツリーの使用中判定は隣の `worktree_usage.py` が持つ**。
# 同じディレクトリなのでパスを組んで読む。**読めなければ import の時点で落ち、入口の
# `.sh` が判定不能として deny する**（fail-closed のまま）
_WORKTREE_USAGE_PATH = os.path.join(os.path.dirname(os.path.abspath(__file__)),
                                    "worktree_usage.py")
_spec = importlib.util.spec_from_file_location("worktree_usage", _WORKTREE_USAGE_PATH)
worktree_usage = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(worktree_usage)
git_output = worktree_usage.git_output

PROTECTED_BRANCHES = {"main", "master"}

# それ自体の削除を止めるディレクトリ（配下の個別パスは通す）
PROTECTED_DIRS = {"app", "bootstrap", "config", "database", "docs", "public",
                  "resources", "routes", "tests", ".agents", ".claude", ".git"}

# `su` もここに入れる —— `-c` にコマンド文字列を取り、引数無しなら標準入力を
# スクリプトとして食う。シェルと同じ扱いで見ないと `su -c '<コマンド>'` が外れる
SHELLS = {"bash", "sh", "zsh", "dash", "ksh", "ash", "su"}

# 規則を持つコマンド。語としてこれが現れたら、そこからも解決して規則を当てる
# （`resolve_candidates()` の保険。ラッパーのオプション表の穴を致命傷にしない）
RULED_COMMANDS = SHELLS | {
    "rm", "git", "docker", "podman", "find", "dropdb", "artisan", "sail",
    "psql", "mysql", "mariadb", "mysqlsh", "sqlite3", "pgcli", "mycli",
    "gh", "merge-pr.sh",
}

# 標準入力を素通しするだけのラッパー。剥がして中のコマンドを見る
PASSTHROUGH = {
    "sudo", "doas", "nohup", "command", "builtin", "exec",
    "stdbuf", "nice", "ionice", "setsid", "time", "timeout", "unbuffer",
}

# 後ろの語をコマンドとして実行しうるもの。**保険（resolve_candidates）を
# 当てる条件**でもある —— これが無ければ先頭の語がコマンドで、後ろはデータ
# `find` も含める —— `-exec` / `-execdir` は後ろの語をコマンドとして実行する
WRAPPERS = PASSTHROUGH | {"env", "xargs", "docker", "podman", "find"}

# ラッパーが値を取るオプション（次の語を読み飛ばすために要る）
VALUE_OPTIONS = {
    "sudo": {"-u", "--user", "-g", "--group", "-p", "--prompt", "-C", "--close-from",
             "-D", "--chdir", "-R", "--chroot", "-T", "--command-timeout",
             "-r", "--role", "-t", "--type", "-h", "--host"},
    "timeout": {"-s", "--signal", "-k", "--kill-after"},
    "env": {"-u", "--unset", "-C", "--chdir"},
    "stdbuf": {"-i", "-o", "-e", "--input", "--output", "--error"},
    "nice": {"-n", "--adjustment"},
    "ionice": {"-c", "-n", "-p"},
    "xargs": {"-I", "-i", "-d", "-E", "-L", "-n", "-P", "-s", "-a",
              "--replace", "--delimiter", "--eof", "--max-lines",
              "--max-args", "--max-procs", "--max-chars", "--arg-file"},
    "git": {"-C", "-c", "--git-dir", "--work-tree", "--namespace",
            "--exec-path", "--config-env"},
    "docker": {"-H", "--host", "--context", "--config", "-l", "--log-level",
               "--tlscacert", "--tlscert", "--tlskey"},
    "compose": {"-f", "--file", "-p", "--project-name", "--profile",
                "--project-directory", "--env-file", "--parallel", "--progress",
                "--ansi"},
    "docker-exec": {"-e", "--env", "-u", "--user", "-w", "--workdir",
                    "-l", "--label", "--detach-keys", "--index", "--env-file"},
    "docker-run": {"-e", "--env", "-u", "--user", "-w", "--workdir",
                   "-l", "--label", "--name", "--entrypoint", "-p", "--publish",
                   "-v", "--volume", "--network", "--platform", "--env-file",
                   "--mount", "--add-host", "--device", "--restart"},
    "artisan": {"--env", "-d", "--define"},
    "php": {"-c", "-d", "-f", "-z"},
    "git-push": {"-o", "--push-option", "--receive-pack", "--exec", "--repo",
                 "--recurse-submodules", "--signed"},
    "git-branch": {"-u", "--set-upstream-to", "--contains", "--no-contains",
                   "--merged", "--no-merged", "--sort", "--format",
                   "--points-at", "-t", "--track"},
    "git-clean": {"-e", "--exclude"},
}

# シェルの予約語・複合コマンドの断片。コマンド名の手前に現れる
LEADING_KEYWORDS = {
    "{", "}", "!", "if", "then", "else", "elif", "fi", "while", "until",
    "do", "done", "case", "esac", "in", "select", "function", "coproc",
}

# 複合コマンドの開始・終了。**中の区切りはパイプラインを切らない**
# （`... | if false; then cat; else bash; fi` は全体がパイプの受け側）
COMPOUND_OPEN = {"if", "case", "while", "until", "for", "select"}
COMPOUND_CLOSE = {"fi", "esac", "done"}

# `env -S '<コマンド列>'`。値ではなく、分割して実行される引数列
ENV_SPLIT_STRING = {"-S", "--split-string"}

ENV_ASSIGN = re.compile(r"^[A-Za-z_][A-Za-z0-9_]*(\[[^]]*\])?\+?=")
PHP_BINARY = re.compile(r"^php[0-9.]*$")

# SQL を実行するクライアント。**DDL の検査はこの文脈でだけ行う** ——
# コマンド全体を走査すると `git commit -m "Drop table users_old"` が当たる
SQL_CLIENTS = {"psql", "mysql", "mariadb", "mysqlsh", "sqlite3", "pgcli", "mycli"}

# DDL。`TRUNCATE` は TABLE を省略できる（`TRUNCATE users`）。
# 関数形（`TRUNCATE(1.5, 2)` / `TRUNCATE (x)`）は空白+識別子を要求することで外す
DDL = re.compile(
    r"\bDROP\s+(DATABASE|TABLE|SCHEMA)\b"
    r"|\bTRUNCATE\s+(TABLE\s+)?[\"'`\w]",
    re.IGNORECASE,
)

# php -r / -R から直接叩かれると困るもの。**網羅はできない**
# （`array_map("unlink", glob("*"))` や backtick 実行など経路が無数にある）。
# php の実行を許す以上、任意コード実行そのものは止められない
PHP_DANGEROUS = re.compile(
    r"\b(system|exec|shell_exec|passthru|proc_open|unlink|rmdir)\s*\(",
    re.IGNORECASE,
)

# rm の対象として広すぎるもの（ルート・ホーム・カレント・親・ワイルドカード）。
# 末尾のグロブは `*` でも `**` でも同義（globstar が無ければ同じ範囲）
RM_TOO_BROAD = re.compile(r"^(/|~|\.|\.\.|\*)(/|/\*+|\*+)?$")
# 変数・コマンド置換で書いたカレント / ホーム
RM_EXPANDED_HOME = re.compile(
    r"^(\$HOME|\$\{HOME\}|\$PWD|\$\{PWD\}|\$\(pwd\)|`pwd`)(/|/\*+|\*+)?$"
)
# 中身を一括で消してはいけないディレクトリ。**配下を1本ずつ消すのは通す。**
# 並行セッションのワークツリーは、片付ける側からは自分のものと区別が付かない ——
# 一括で消すと他人の未コミットの作業ごと飛ぶ
# **接頭辞は問わない。** 相対・絶対・展開（`$PWD/...` / `$(pwd)/...`）のどれでも
# 末尾が `.claude/worktrees` なら一括スイープ。配下を名指しで消す形は末尾が一致しない
# **グロブの綴りは `*` だけではない。** `?*` / `{*,.*}` / `[a-z]*` も配下を一括で選ぶ。
# 直下の語がグロブ文字を含むなら、名指しではないのでスイープと見る
RM_NO_SWEEP = re.compile(
    r"^([^\s]*/)?\.claude/worktrees(/|\*+|/[^\s]*[*?\[{][^\s]*)?$"
)

_DIRS = "|".join(re.escape(d) for d in sorted(PROTECTED_DIRS))
# リポジトリの主要ディレクトリそのもの（相対・ワークスペース絶対・ホスト絶対）
RM_PROTECTED_DIR = re.compile(r"^(\./|\.\./)?(%s)(/|/\*+)?$" % _DIRS)
RM_PROTECTED_ABS = re.compile(
    r"^(/var/www/html|[^\s]*/tulpa)(/(%s))?(/|/\*+)?$" % _DIRS
)

MAX_DEPTH = 8

# --- マージの経路 ----------------------------------------------------------
# **マージは `scripts/merge-pr.sh` だけに通す**（`agent-authority.md`「自律マージの条件」）。
# スクリプトが条件を確かめてから `gh pr merge --match-head-commit` を呼ぶ。
# `gh pr merge` と、`gh api` で同じ操作をするもの（`pulls/<番号>/merge` への書き込み、
# GraphQL の `mergePullRequest`）は直接は止める。フックは Claude Code にだけ効く
# 安全網で、`gh pr merge` を包む別のスクリプトの中までは見えない
MERGE_SCRIPT = "merge-pr.sh"
HUMAN_INSTRUCTED = "--human-instructed"
MERGE_ADVICE = ("マージは bash scripts/merge-pr.sh <番号> を使ってください"
                "（自律マージの条件を確かめてからマージします）。"
                "メンテナの指示があるときだけ --human-instructed を付けます")

# `gh` の永続オプションで値を取るもの（`gh -R o/r pr merge 5`・`gh pr -R o/r merge 5`）。
# 根元（`gh` の直後）でもサブコマンドの後ろでも飛ばす。値を読み飛ばさないと
# `o/r` をサブコマンドと読み、`gh -R o/r pr merge 5` が素通りする
GH_ROOT_VALUE_OPTIONS = {"-R", "--repo", "--hostname"}
GH_PR_VALUE_OPTIONS = {"-R", "--repo"}
# `gh api` の値を取るオプション（`-X PUT` の値を endpoint と読まないため）
GH_API_VALUE_OPTIONS = {"-X", "--method", "-f", "--raw-field", "-F", "--field",
                        "-H", "--header", "--input", "-q", "--jq", "-t", "--template",
                        "--hostname", "--cache", "-p", "--preview"}
GH_API_FIELD_OPTIONS = {"-f", "--raw-field", "-F", "--field"}
GH_API_BODY_OPTIONS = GH_API_FIELD_OPTIONS | {"--input"}
# REST で main を動かす書き込み。**番号や ref 名の部分が空でも一致させる** ——
# 語の値は展開を除いたものなので、`pulls/$N/merge` は `pulls//merge` になる。
# 綴り（raw）も同じ式で見る（`pulls/${N}/merge`）
#   - PR のマージ（`PUT /repos/{owner}/{repo}/pulls/{number}/merge`）
#   - ブランチのマージ（`POST /repos/{owner}/{repo}/merges`。base に main を渡せる）
#   - main の ref の書き換え・削除（`PATCH|DELETE /repos/{owner}/{repo}/git/refs/heads/main`）
GH_PULL_MERGE = re.compile(r"(?:^|/)pulls/+(?:[^/?#\s]*/+)?merge/*(?:[?#].*)?$", re.IGNORECASE)
GH_REST_MAIN_WRITES = (
    GH_PULL_MERGE,
    re.compile(r"(?:^|/)merges/*(?:[?#].*)?$", re.IGNORECASE),
    re.compile(r"(?:^|/)git/+refs/+heads/+(?:main|master)?/*(?:[?#].*)?$", re.IGNORECASE),
)
# GraphQL でマージする mutation。自動マージの予約・マージキューへの投入・
# ブランチのマージ（`mergeBranch`。base に main を渡せる）もマージの経路なので含める。
# **限界**: `updateRef`・`updateRefs`・`deleteRef`・`createCommitOnBranch` も main を
# 動かせるが、対象の ref は不透明な ID か入力の値で決まり、綴りから main かどうかを
# 安く判定できない（全部止めると作業ブランチの操作まで止まる）。ここでは止めない。
# REST の `git/refs` への POST（新しい ref の作成）も同じ理由で止めない
GH_GRAPHQL_MERGE = re.compile(
    r"\b(mergePullRequest|enablePullRequestAutoMerge|enqueuePullRequest|mergeBranch)\b")
# GraphQL の中身を見られない形（ファイル・標準入力・展開から渡す）は止める（fail-closed）
GH_GRAPHQL_HIDDEN = ("gh api graphql のクエリを、中身を見られない形（ファイル・標準入力・"
                     "展開）で渡すのはブロックしました。クエリはクォートした文字列で"
                     "-f query='...' に直接書いてください")

# 判定本体は ask の理由をこの接頭辞付きで返す（入口の `.sh` が ask の JSON にする）。
# deny の理由はこの形で始まらない
ASK_PREFIX = "ASK\t"

# --- `git reset --hard` だけが見る実行環境 ---------------------------------
# **他の判定は綴りだけを見る（実行環境に依存させない）。ここだけが例外。**
# `git reset --hard` は ref を動かすだけで、元のコミットは reflog に残る ——
# **取り返しがつかないのは未コミットの内容だけ**（追跡ファイルの変更と、
# reset 先で追跡されているパスに在る未追跡ファイル）。したがって
# 「何が失われるか」は作業ツリーと reset 先のツリーを見ないと決まらない。

# 作業ツリーの位置を cwd から動かす／別の場所で実行しうるコマンド。
# 同じコマンド文字列にこれが混ざっていたら、cwd の状態を見ても意味が無い
CWD_MOVING_COMMANDS = {
    "cd", "pushd", "popd", "chroot", "nsenter",
    "ssh", "docker", "podman", "kubectl", "vagrant",
}
# 作業ディレクトリ・作業ツリーを引数で指すオプション
# （`git -C` / `git --work-tree` / `env -C` / `sudo -D` / `docker exec -w`）
CWD_MOVING_LONG = ("--chdir", "--workdir", "--work-tree", "--git-dir")
CWD_MOVING_SHORT = "CwD"

DIRTY_PATHS_SHOWN = 5           # 理由に並べるパスの数

# フック入力から受け取る実行環境。main() が入れる
HOOK_CWD = None                 # PreToolUse の cwd（取れなければ None）
HOOK_SCRIPT = ""                # 判定対象のコマンド全文
# 人へ確認を求める理由（最初の1件）。**deny が1つでもあれば deny を優先する**
ASK_REASON = None


# --- 解析（トークン化） ---------------------------------------------------

class Word:
    """1語。値・コマンド置換・展開の有無を分けて持つ。

    `value` は展開できない部分を除いたリテラル値（クォートは剥がす）。
    `raw` は元の綴りそのまま（`$PWD` のような形の判定に要る）。
    """

    __slots__ = ("value", "raw", "subs", "has_expansion", "quoted")

    def __init__(self):
        self.value = ""
        self.raw = ""
        self.subs = []          # 語の中のコマンド置換の中身（生テキスト）
        self.has_expansion = False
        self.quoted = False

    def is_option(self):
        # **クォートの有無は見ない。** シェルは `'-D'` も `-D` として渡すので、
        # ここでクォートを条件にすると `git branch '-D' main` が素通りする
        return self.value.startswith("-") and self.value != "-"

    def __repr__(self):  # pragma: no cover - デバッグ用
        return "Word(%r)" % self.value


class Command:
    """1コマンド分。語とヒアドキュメント本文、語以外の展開を持つ。

    `expansions` は「引数ではないが実行される」コマンド置換の中身。
    リダイレクトの対象語（`echo ok > "$(...)"`）と、**クォートしない区切りの
    ヒアドキュメント本文**（bash は渡す前に展開する）がここに入る。
    引数として数えると対象名の判定が狂うので、語とは別に持つ。

    `redirects` はリダイレクトの対象語そのもの。**この判定では読まない** ——
    「どのコマンドが何を対象に走るか」を見るとき、`rm -rf 2>&1 app` の `2>&1` を
    引数に数えると対象がずれるため、引数からは外してある。
    **`shell_scan.py` が `cat < <パス>` のような「読む」形を見るために使う**
    （あちらは対象名ではなくパスの出現を探すので、必要なものが逆になる）。
    """

    __slots__ = ("words", "heredocs", "expansions", "redirects")

    def __init__(self):
        self.words = []
        self.heredocs = []
        self.expansions = []
        self.redirects = []

    def __repr__(self):  # pragma: no cover - デバッグ用
        return "Command(%r)" % ([w.value for w in self.words],)


WORD_BREAK = set(" \t\n;&|<>()")


def _read_until(text, index, closing):
    """`closing` までを生のまま読む。閉じていなければ残り全部を返す"""
    end = text.find(closing, index)
    if end < 0:
        return text[index:], len(text)
    return text[index:end], end + 1


def _read_backtick(text, index):
    """backtick 置換を読む。`index` は開始の backtick の位置。

    **`\\``（エスケープした backtick）による入れ子を解く** ——
    単純に次の backtick まで読むと、`` `echo \\`...\\`` `` の入れ子で切れる
    。エスケープは外して中身に戻す
    """
    out = []
    i = index + 1
    n = len(text)
    while i < n:
        c = text[i]
        if c == "\\" and i + 1 < n:
            nxt = text[i + 1]
            if nxt in ("`", "\\", "$"):
                out.append(nxt)
                i += 2
                continue
            out.append(c)
            i += 1
            continue
        if c == "`":
            return "".join(out), i + 1
        out.append(c)
        i += 1
    return "".join(out), n


def _read_balanced(text, index, opening, closing):
    """対応する閉じ括弧までを生のまま読む（クォートと入れ子を追う）。

    `index` は開き括弧の位置。入れ子の `$( ... $( ... ) ... )` はここで解ける ——
    正規化で1段ずつ潰していた旧実装が途中で切れていた箇所。
    """
    depth = 0
    i = index
    n = len(text)
    start = index + 1
    while i < n:
        c = text[i]
        if c == "\\":
            i += 2
            continue
        if c == "'":
            _, i = _read_until(text, i + 1, "'")
            continue
        if c == '"':
            i = _skip_double_quoted(text, i + 1)
            continue
        if c == "`":
            _, i = _read_backtick(text, i)
            continue
        if c == "$" and text[i + 1:i + 2] == "{":
            # パラメータ展開の中の `)` や `}` は区切りではない
            _, i = _read_balanced(text, i + 1, "{", "}")
            continue
        if c == opening:
            depth += 1
        elif c == closing:
            depth -= 1
            if depth == 0:
                return text[start:i], i + 1
        i += 1
    return text[start:], n


def _skip_double_quoted(text, index):
    """二重引用符の中を読み飛ばして閉じ引用符の次の位置を返す"""
    i = index
    n = len(text)
    while i < n:
        c = text[i]
        if c == "\\":
            i += 2
            continue
        if c == "$" and text[i + 1:i + 2] == "(":
            _, i = _read_balanced(text, i + 1, "(", ")")
            continue
        if c == "$" and text[i + 1:i + 2] == "{":
            _, i = _read_balanced(text, i + 1, "{", "}")
            continue
        if c == "`":
            _, i = _read_backtick(text, i)
            continue
        if c == '"':
            return i + 1
        i += 1
    return n


ANSI_C_SIMPLE = {
    "a": "\a", "b": "\b", "e": "\x1b", "E": "\x1b", "f": "\f",
    "n": "\n", "r": "\r", "t": "\t", "v": "\v",
    "\\": "\\", "'": "'", '"': '"', "?": "?",
}


def _unescape_ansi_c(text):
    """`$'...'` のエスケープを解く。

    **16進・8進・Unicode も解く** —— `$'ma\\x69n'` は bash に渡ると `main` になる。
    名前付きだけを解いていると、綴りを変えるだけで保護名の一致が外れる
    
    """
    out = []
    i = 0
    n = len(text)
    while i < n:
        c = text[i]
        if c != "\\" or i + 1 >= n:
            out.append(c)
            i += 1
            continue
        nxt = text[i + 1]
        if nxt in ANSI_C_SIMPLE:
            out.append(ANSI_C_SIMPLE[nxt])
            i += 2
            continue
        if nxt in ("x", "u", "U"):
            width = {"x": 2, "u": 4, "U": 8}[nxt]
            digits = ""
            j = i + 2
            while j < n and len(digits) < width and text[j] in "0123456789abcdefABCDEF":
                digits += text[j]
                j += 1
            if digits:
                try:
                    out.append(chr(int(digits, 16)))
                except ValueError:
                    out.append(digits)
                i = j
                continue
        if nxt == "c" and i + 2 < n:
            # `\cX` は Ctrl-X。判定には効かないが、綴りとしては1文字
            out.append(chr(ord(text[i + 2].upper()) ^ 0x40))
            i += 3
            continue
        if nxt.isdigit():
            digits = ""
            j = i + 1
            while j < n and len(digits) < 3 and text[j] in "01234567":
                digits += text[j]
                j += 1
            if digits:
                try:
                    out.append(chr(int(digits, 8)))
                except ValueError:
                    out.append(digits)
                i = j
                continue
        out.append(nxt)
        i += 2
    return "".join(out)


def _read_dollar(text, index, word):
    """`$` で始まる部分を読む。読み終えた位置を返す"""
    nxt = text[index + 1:index + 2]
    if nxt == "(":
        if text[index + 2:index + 3] == "(":
            # 算術式展開 `$(( ))`。値は確定できないが、**中のコマンド置換は
            # 評価前に実行される**（`$(( $(git branch -D main) ))`）
            inner, end = _read_balanced(text, index + 1, "(", ")")
            word.subs.extend(collect_substitutions(inner))
            word.has_expansion = True
            return end
        inner, end = _read_balanced(text, index + 1, "(", ")")
        word.subs.append(inner)
        word.has_expansion = True
        return end
    if nxt == "'":
        inner, end = _read_until(text, index + 2, "'")
        word.value += _unescape_ansi_c(inner)
        word.quoted = True
        return end
    if nxt == '"':
        # ロケール翻訳 `$"..."`。中身は二重引用符と同じ
        return _read_double(text, index + 2, word)
    if nxt == "{":
        # パラメータ展開 `${ }`。値は確定できないが、**既定値などに書いた
        # コマンド置換は条件次第で実行される**（`${VAR:-$(git branch -D main)}`）
        inner, end = _read_balanced(text, index + 1, "{", "}")
        word.subs.extend(collect_substitutions(inner))
        word.has_expansion = True
        return end
    if nxt and (nxt.isalnum() or nxt in "_?@#*$!-"):
        i = index + 1
        n = len(text)
        if text[i].isalpha() or text[i] == "_":
            while i < n and (text[i].isalnum() or text[i] == "_"):
                i += 1
        else:
            i += 1
        word.has_expansion = True
        return i
    word.value += "$"
    return index + 1


def _read_double(text, index, word):
    """二重引用符の中身を語へ積む。閉じ引用符の次の位置を返す"""
    i = index
    n = len(text)
    word.quoted = True
    while i < n:
        c = text[i]
        if c == "\\":
            nxt = text[i + 1:i + 2]
            if nxt == "\n":
                i += 2
                continue
            if nxt in ('"', "\\", "$", "`"):
                word.value += nxt
                i += 2
                continue
            word.value += c
            i += 1
            continue
        if c == "$":
            i = _read_dollar(text, i, word)
            continue
        if c == "`":
            inner, i = _read_backtick(text, i)
            word.subs.append(inner)
            word.has_expansion = True
            continue
        if c == '"':
            return i + 1
        word.value += c
        i += 1
    return n


def _read_word(text, index):
    """1語を読む。メタ文字の手前で止まる"""
    word = Word()
    start = index
    i = index
    n = len(text)
    while i < n:
        c = text[i]
        if c in WORD_BREAK:
            break
        if c == "\\":
            nxt = text[i + 1:i + 2]
            if nxt == "\n":
                # 行継続は**削除**する。bash は空白を入れずに取り除くので、
                # 語の途中で折られた `ma\<改行>in` は `main` になる
                i += 2
                continue
            if nxt:
                word.value += nxt
                i += 2
                continue
            word.value += c
            i += 1
            continue
        if c == "'":
            inner, i = _read_until(text, i + 1, "'")
            word.value += inner
            word.quoted = True
            continue
        if c == '"':
            i = _read_double(text, i + 1, word)
            continue
        if c == "$":
            i = _read_dollar(text, i, word)
            continue
        if c == "`":
            inner, i = _read_backtick(text, i)
            word.subs.append(inner)
            word.has_expansion = True
            continue
        word.value += c
        i += 1
    word.raw = text[start:i]
    return word, i


def collect_substitutions(text):
    """テキストに含まれるコマンド置換の中身を集める（クォートは見ない）。

    ヒアドキュメント本文とリダイレクト対象のように、**語としては読まないが
    展開はされる**箇所に使う。二重引用符の中と同じで、`'...'` は展開を止めない
    """
    subs = []
    i = 0
    n = len(text)
    while i < n:
        c = text[i]
        if c == "\\":
            i += 2
            continue
        if c == "$" and text[i + 1:i + 2] == "(":
            if text[i + 2:i + 3] == "(":
                # 算術式展開。**中を見ずに読み飛ばさない** ——
                # 評価の前にコマンド置換が実行される
                inner, i = _read_balanced(text, i + 1, "(", ")")
                subs.extend(collect_substitutions(inner))
                continue
            inner, i = _read_balanced(text, i + 1, "(", ")")
            subs.append(inner)
            continue
        if c == "$" and text[i + 1:i + 2] == "{":
            # パラメータ展開。既定値などに書いた置換は条件次第で実行される
            inner, i = _read_balanced(text, i + 1, "{", "}")
            subs.extend(collect_substitutions(inner))
            continue
        if c == "`":
            inner, i = _read_backtick(text, i)
            subs.append(inner)
            continue
        i += 1
    return subs


def _remove_quotes(text):
    """シェルのクォート除去。**バックスラッシュを一律に消さない** ——
    単引用符の中では文字通りに残り、二重引用符の中では特定の文字の前でだけ働く
    （`<<'E\\OF'` の区切りは `E\\OF`）
    """
    out = []
    i = 0
    n = len(text)
    while i < n:
        c = text[i]
        if c == "$" and text[i + 1:i + 2] == "'":
            # ANSI-C クォート。`$` は綴りに残らない（`<<$\'EOF\'` の区切りは EOF）
            inner, i = _read_until(text, i + 2, "'")
            out.append(_unescape_ansi_c(inner))
            continue
        if c == "'":
            inner, i = _read_until(text, i + 1, "'")
            out.append(inner)
            continue
        if c == '"':
            i += 1
            while i < n and text[i] != '"':
                if text[i] == "\\" and i + 1 < n and text[i + 1] in '"\\$`':
                    out.append(text[i + 1])
                    i += 2
                    continue
                out.append(text[i])
                i += 1
            i += 1
            continue
        if c == "\\" and i + 1 < n:
            out.append(text[i + 1])
            i += 2
            continue
        out.append(c)
        i += 1
    return "".join(out)


def _read_heredoc_delimiter(text, index):
    """ヒアドキュメントの区切り語を読む。`(次の位置, 区切り, 本文を展開するか)`。

    **区切り語は展開されない。** `<<$x` の区切りは変数ではなく `$x` という文字列で、
    しかも `$` はクォートにならないので**本文は展開される**。
    語として読むと `$x` が消えて区切りが空になり、本文を丸ごと取り逃がしていた。
    展開の有無は、クォート・エスケープが綴りに含まれるかで決まる
    """
    i = index
    n = len(text)
    while i < n and text[i] in " \t":
        i += 1
    start = i
    while i < n and text[i] not in WORD_BREAK:
        if text[i] == "\\" and i + 1 < n:
            i += 2
            continue
        if text[i] == "'":
            _, i = _read_until(text, i + 1, "'")
            continue
        if text[i] == '"':
            i = _skip_double_quoted(text, i + 1)
            continue
        i += 1
    raw = text[start:i]
    delimiter = _remove_quotes(raw)
    return i, delimiter, raw == delimiter


def _read_heredoc_bodies(text, index, pending):
    """改行の直後からヒアドキュメント本文を回収する。次の位置を返す。

    **本文の持ち主は「`<<` を書いたコマンド」で、改行時点のコマンドではない。**
    `bash <<'EOF'; echo ok` のように本文より先に区切りが来ると、
    現在のコマンドは既に次のものへ入れ替わっている
    """
    i = index
    for delimiter, strip_tabs, expands, command in pending:
        lines = []
        while i <= len(text):
            end = text.find("\n", i)
            if end < 0:
                line, nxt = text[i:], len(text)
            else:
                line, nxt = text[i:end], end + 1
            # **終端は完全一致で見る。** bash は末尾に空白が付いた行を終端として
            # 扱わないので、`rstrip()` すると本文の途中で切り上げてしまい、
            # 続きの行を実行対象と誤認する（`<<-` のときだけ先頭タブを剥がす）
            probe = line.lstrip("\t") if strip_tabs else line
            if probe == delimiter or (end < 0 and not line):
                i = nxt
                break
            lines.append(line)
            i = nxt
            if end < 0:
                break
        body = "\n".join(lines)
        command.heredocs.append(body)
        # **区切りをクォートしなければ、本文は渡す前に展開される。**
        # `cat <<EOF` の中の `$(...)` は実行される（`<<'EOF'` / `<<\EOF` はされない）
        if expands:
            command.expansions.extend(collect_substitutions(body))
    return i


def parse_script(text):
    """コマンド文字列を「パイプライン → コマンド」へ分解する"""
    pipelines = []
    pipeline = []
    command = Command()
    pending_heredocs = []
    last_word_end = -1
    # 括弧・ブレースグループの中では、区切りが来てもパイプラインの所属を切らない ——
    # `echo '<script>' | (true; bash)` も `| { true; bash; }` も、
    # 中のどれもがパイプの受け側にいる
    paren_depth = 0
    group_depth = 0
    # `if` / `case` / ループの中も同じ —— `... | if false; then cat; else bash; fi`
    # はパイプの受け側が複合コマンド全体で、中のどれもが入力を受け取りうる
    compound_depth = 0

    def end_command(new_pipeline):
        nonlocal command, pipeline
        # **語が無くても、展開だけのコマンドは残す** ——
        # `>"$(git branch -D main)"` は語を持たないが、対象語は展開される
        if command.words or command.heredocs or command.expansions:
            pipeline.append(command)
        command = Command()
        if new_pipeline and pipeline:
            pipelines.append(pipeline)
            pipeline = []

    i = 0
    n = len(text)
    while i < n:
        c = text[i]
        if c == "\\" and text[i + 1:i + 2] == "\n":
            i += 2
            continue
        if c in " \t":
            i += 1
            continue
        if c == "\n":
            i += 1
            if pending_heredocs:
                i = _read_heredoc_bodies(text, i, pending_heredocs)
                pending_heredocs = []
            end_command(paren_depth + group_depth + compound_depth == 0)
            continue
        if c == ";":
            end_command(paren_depth + group_depth + compound_depth == 0)
            i += 1
            continue
        if c == "&":
            if text[i + 1:i + 2] == ">":
                # `&>` / `&>>` はリダイレクト。**区切りではない** ——
                # 区切り扱いすると語の間に置くだけで対象語が別コマンドへ逃げる
                i += 3 if text[i + 1:i + 3] == ">>" else 2
                i, word = _skip_redirect_target(text, i)
                if word is not None:
                    command.expansions.extend(word.subs)
                continue
            end_command(paren_depth + group_depth + compound_depth == 0)
            i += 2 if text[i + 1:i + 2] == "&" else 1
            continue
        if c == "|":
            if text[i + 1:i + 2] == "|":
                end_command(paren_depth + group_depth + compound_depth == 0)
                i += 2
            else:
                end_command(False)   # パイプは同じパイプラインのまま
                i += 2 if text[i + 1:i + 2] == "&" else 1
            continue
        if text[i:i + 2] == "((":
            # **`((` は算術評価で、中の `<<` はシフト演算子。ヒアドキュメントではない。**
            # 開始記号と読むと閉じる区切り行が無いため、**残り全部を本文として捨てる** ——
            # `(( i = 1 << N )); git branch -D main` の後半が見えなくなる。
            # 括弧の対応を数えて1語として読む（`$((...))` は `_read_word` 側が処理する）。
            # bash も `((` を算術として読むので、`((cmd) && x)` のような綴りの扱いは一致する
            start = i
            depth = 0
            while i < n:
                if text[i] == "(":
                    depth += 1
                elif text[i] == ")":
                    depth -= 1
                    if depth == 0:
                        i += 1
                        break
                i += 1
            arith = Word()
            arith.raw = text[start:i]
            arith.value = arith.raw
            # **算術の中のコマンド置換は実行される** —— `(( x = $(rm -rf app) ))`。
            # 1語として読むだけだと中身を見失う（`T-21` がこれを固定している）
            arith.subs = collect_substitutions(arith.raw)
            command.words.append(arith)
            last_word_end = i
            continue
        if c in "()":
            # サブシェル・関数定義の括弧。中のコマンドは別コマンドとして見るが、
            # **パイプラインの所属は切らない** —— `echo '...' | (true; bash)` は
            # 中のどれもがパイプの受け側で、切ると流し込みの判定が外れる
            end_command(False)
            paren_depth += 1 if c == "(" else -1
            paren_depth = max(paren_depth, 0)
            i += 1
            continue
        if c in "<>":
            if text[i + 1:i + 2] == "(":
                # プロセス置換 `<( ... )` / `>( ... )`。中身はコマンド
                inner, i = _read_balanced(text, i + 1, "(", ")")
                word = Word()
                word.subs.append(inner)
                word.has_expansion = True
                command.words.append(word)
                continue
            # 直前に隣接する数字だけの語は fd 指定（`2>&1` の `2`）。
            # 引数として数えると `rm -rf 2>&1 app` の対象がずれる
            if (command.words and last_word_end == i
                    and command.words[-1].value.isdigit()
                    and not command.words[-1].quoted
                    and not command.words[-1].has_expansion):
                command.words.pop()
            if text[i:i + 3] in ("<<<",):
                i += 3
                i, word = _skip_redirect_target(text, i)
                if word is not None:
                    # 置換で作った here-string（`<<< "$(...)"`）も本文になる
                    command.heredocs.extend(word_texts(word))
                    command.expansions.extend(word.subs)
                continue
            if text[i:i + 2] == "<<":
                i += 2
                strip_tabs = False
                if text[i:i + 1] == "-":
                    strip_tabs = True
                    i += 1
                i, delimiter, expands = _read_heredoc_delimiter(text, i)
                if delimiter:
                    pending_heredocs.append((delimiter, strip_tabs, expands, command))
                continue
            i += 2 if text[i:i + 2] in (">>", ">|", "<>", ">&", "<&") else 1
            i, word = _skip_redirect_target(text, i)
            # リダイレクトの対象語も展開される（`echo ok > "$(...)"`）
            if word is not None:
                command.expansions.extend(word.subs)
                # 対象語そのものは `redirects` へ。**引数には数えない**（上記）
                command.redirects.append(word)
            continue
        if c == "#":
            # **語の先頭に来る `#` は行末までコメント**（bash と同じ）。
            # ここを読むと `echo ok # git branch -D main` を実行と見なして誤爆する。
            # 改行そのものは残す —— ヒアドキュメント本文の回収が改行で起きるため
            newline = text.find("\n", i)
            i = newline if newline >= 0 else n
            continue
        word, i = _read_word(text, i)
        last_word_end = i
        if word.raw in ("{", "}"):
            # ブレースグループの境界（`awk '{print $1}'` のような語とは綴りで区別する）
            group_depth += 1 if word.raw == "{" else -1
            group_depth = max(group_depth, 0)
        elif word.raw in COMPOUND_OPEN:
            compound_depth += 1
        elif word.raw in COMPOUND_CLOSE:
            compound_depth = max(compound_depth - 1, 0)
        command.words.append(word)

    if pending_heredocs:
        _read_heredoc_bodies(text, n, pending_heredocs)
    end_command(True)
    return pipelines


def _skip_redirect_target(text, index):
    """リダイレクトの対象語を読み飛ばす（引数には数えない）"""
    i = index
    while i < len(text) and text[i] in " \t":
        i += 1
    if i < len(text) and text[i] not in WORD_BREAK:
        word, i = _read_word(text, i)
        return i, word
    return i, None


# --- 解決（ラッパーを剥がす） ---------------------------------------------

class Resolved:
    """実際に実行されるコマンド。

    `from_pipe` は「引数が標準入力から供給される」こと（`xargs`）。
    **対象を確かめられない**ので、削除系はこの時点で止める。
    """

    __slots__ = ("name", "args", "from_pipe", "nested", "docker_chain")

    def __init__(self, name, args, from_pipe=False):
        self.name = name
        self.args = args
        self.from_pipe = from_pipe
        self.nested = []         # 中で解析すべきスクリプト断片
        self.docker_chain = []   # docker のサブコマンド列（compose down など）


def basename(value):
    return value.rsplit("/", 1)[-1]


def skip_options(words, index, value_options):
    """オプションとその値を読み飛ばし、最初の非オプション語の位置を返す"""
    while index < len(words):
        word = words[index]
        if word.value == "--":
            return index + 1
        if not word.is_option():
            return index
        name = word.value.split("=", 1)[0]
        index += 1
        if "=" not in word.value and name in value_options:
            index += 1
    return index


SHELL_VALUE_OPTIONS = {"-o", "+o", "-O", "+O", "--init-file", "--rcfile"}


def scan_shell_args(args, shell="bash"):
    """シェルの引数を走査して `(-c のコード語, 標準入力を読むか)` を返す。

    bash の起動形は `bash [オプション] [--] [スクリプトファイル] [引数...]`。
    **`-c` があれば最初の被オプション語がコード**で、その後ろは位置パラメータ。
    無ければ最初の被オプション語は**スクリプトファイル**で、中身は見えない。

    `-c` は引数列全体から探す —— 値を取るオプションの表に頼ると
    `bash --init-file /dev/null -c '<script>'` で走査が止まる。
    逆に**位置パラメータをコードとして読まない** ——
    `bash deploy.sh '<コマンド>'` の第2引数は `$1` であって実行されない（同）
    """
    if shell == "su":
        # `su [オプション] [-] [ユーザー [引数...]]`。**`-` はログインシェルの指定**で
        # 標準入力ではなく、`-c` はユーザー名の後ろにも書ける（`su - dev -c '...'`）
        for index, word in enumerate(args):
            value = word.value
            if value.startswith("--command="):
                code = Word()
                code.value = code.raw = value.split("=", 1)[1]
                return code, False
            is_short = value.startswith("-") and not value.startswith("--")
            if (is_short and "c" in value[1:]) or value == "--command":
                for candidate in args[index + 1:]:
                    if not candidate.is_option():
                        return candidate, False
                return None, False
        return None, True

    index = 0
    while index < len(args):
        word = args[index]
        value = word.value
        if value == "--":
            return None, False         # 以降は被オプション（スクリプトファイル）
        if value == "-":
            return None, True          # `bash -` は標準入力を読む
        if not (value.startswith(("-", "+")) and value != "-"):
            # **スクリプトファイルに当たったら探索を止める。**
            # ここで止めないと、その後ろの `-c` を「シェルのオプション」と読み違え、
            # スクリプトへ渡す引数を実行と見なして誤爆する
            return None, False
        if not value.startswith("--"):
            if "c" in value[1:]:
                for candidate in args[index + 1:]:
                    if not candidate.is_option():
                        return candidate, False
                return None, False
            if "s" in value[1:]:
                return None, True      # `bash -s` は標準入力を読む
        name = value.split("=", 1)[0]
        index += 1
        # 値を取るオプションを飛ばす。**シェルの長オプションは数が閉じている**ので、
        # ここは表で足りる（`--init-file` / `--rcfile` だけが値を取る）
        if (name in SHELL_VALUE_OPTIONS and index < len(args)
                and not args[index].value.startswith(("-", "+"))):
            index += 1
    return None, True


def _resolve_docker(words, index, resolved):
    """docker のサブコマンド列を読む。中のコマンドへ潜るならその位置を返す"""
    i = skip_options(words, index + 1, VALUE_OPTIONS["docker"])
    chain = []
    if i < len(words) and words[i].value == "compose":
        chain.append("compose")
        i = skip_options(words, i + 1, VALUE_OPTIONS["compose"])
    if i >= len(words):
        resolved.docker_chain = chain
        return None
    sub = words[i].value
    chain.append(sub)
    if sub in ("volume", "system", "network", "image", "container", "builder"):
        # 2階層目まで読む（`docker volume prune` のように動詞が後ろに来る）
        j = skip_options(words, i + 1, set())
        if j < len(words):
            chain.append(words[j].value)
    resolved.docker_chain = chain
    if sub in ("exec", "run"):
        key = "docker-exec" if sub == "exec" else "docker-run"
        j = skip_options(words, i + 1, VALUE_OPTIONS[key])
        # 次の語はコンテナ名 / サービス名 / イメージ名。その先が中のコマンド
        if j + 1 < len(words):
            return j + 1
    return None


def resolve_candidates(words):
    """このコマンドで実行されうるものを全て返す（先頭が本命）。

    **ラッパーのオプション表の網羅に、判定の成否を賭けない。**
    `sudo -D /tmp git ...` のように値を取るオプションを1つ知らないだけで、
    解決は値（`/tmp`）をコマンド名と読み、規則が丸ごと外れる ——
    実際に `env -u` / `timeout` の位置引数 / `sudo -D` の3回、同じ形で外れた。

    そこで**規則を持つコマンド名が語として現れたら、そこからも解決して規則を当てる**。
    表は精度を上げるためのものへ格下げし、正しさの前提から外す。
    クォートした文字列は語の値が変わるので、`echo "rm -rf /"` は拾わない
    （1語で `rm -rf /` という値になり、コマンド名 `rm` とは一致しない）。
    """
    candidates = [resolve_command(words)]
    # **保険を当てるのは、ラッパーが挟まっているときだけ。**
    # 無条件に当てると、コマンドを引数として渡すだけの `echo rm -rf app` や
    # `grep rm -r app` を実行と見なして誤爆する。
    # 一方、解決がずれるのはラッパーのオプションを読み違えたときに限られる ——
    # ラッパーが無ければ先頭の語がコマンドで、後ろの語はデータ
    # **見るのは先頭のコマンド語だけ。** 語の並びのどこかにラッパー名があるかで
    # 判定すると、`printf '%s' env git branch -D main` のように**データとして
    # 書かれたラッパー名**で保険が起動し、誤爆する
    leading = None
    for word in words:
        if not word.value or word.value in LEADING_KEYWORDS or ENV_ASSIGN.match(word.value):
            continue
        leading = basename(word.value)
        break
    if leading not in WRAPPERS:
        return candidates
    for index, word in enumerate(words):
        if index == 0 or not word.value or word.is_option():
            continue
        name = basename(word.value)
        if name in RULED_COMMANDS or PHP_BINARY.match(name):
            candidates.append(resolve_command(words[index:]))
    return candidates


def resolve_command(words):
    """ラッパーを剥がして、実際に実行されるコマンドを返す"""
    resolved = Resolved("", [])
    index = 0
    guard = 0
    while index < len(words) and guard < 32:
        guard += 1
        word = words[index]
        value = word.value
        if not value or value in LEADING_KEYWORDS or ENV_ASSIGN.match(value):
            index += 1
            continue
        name = basename(value)
        if name in PASSTHROUGH:
            index = skip_options(words, index + 1, VALUE_OPTIONS.get(name, set()))
            # `timeout` は DURATION を位置引数で取る（`timeout 5 <コマンド>`）。
            # 飛ばさないと `5` をコマンド名と読んでしまう
            if name == "timeout" and index < len(words):
                index += 1
            continue
        if name == "env":
            index += 1
            while index < len(words):
                word = words[index]
                if ENV_ASSIGN.match(word.value):
                    index += 1
                    continue
                if not word.is_option():
                    break
                # `-u NAME` / `-C DIR` は値を取る。飛ばさないと値をコマンド名と読む
                option = word.value.split("=", 1)[0]
                inline = word.value.split("=", 1)[1] if "=" in word.value else None
                index += 1
                # **`-S` の値は「読み飛ばす値」ではなく、分割して実行される引数列**
                # （GNU env の `-S, --split-string=S`）。スクリプトとして解析する
                if option in ENV_SPLIT_STRING:
                    if inline is not None:
                        resolved.nested.append(inline)
                    elif index < len(words):
                        resolved.nested.append(words[index].value)
                        index += 1
                    continue
                if inline is None and option in VALUE_OPTIONS["env"]:
                    index += 1
            continue
        if name == "xargs":
            # 引数は標準入力から来る。**対象を確かめられない**
            resolved.from_pipe = True
            index = skip_options(words, index + 1, VALUE_OPTIONS["xargs"])
            continue
        if name in ("docker", "podman"):
            resolved.name = name
            resolved.args = words[index + 1:]
            nested = _resolve_docker(words, index, resolved)
            if nested is None:
                return resolved
            index = nested
            resolved = Resolved("", [], resolved.from_pipe)
            continue
        if name in SHELLS:
            # **解析するのは `-c` のコードだけ。** スクリプトファイルの中身は
            # 見えないし、その後ろの語は位置パラメータであって実行されない。
            # `-c` の探索は引数列全体を走査する（値を取るオプションの表に頼らない）
            resolved.name = name
            resolved.args = words[index + 1:]
            code, _ = scan_shell_args(resolved.args, name)
            if code is not None:
                # 置換の出力がそのままスクリプトになる形も見る（word_texts）
                resolved.nested.extend(word_texts(code))
            for word in resolved.args:
                # **展開を含む語は、中身がスクリプトとして渡されうる** ——
                # プロセス置換（`bash < <(echo '<コマンド>')`）はファイル名に見えるが、
                # 中身はシェルが読む。リテラルの引数（位置パラメータ）は対象外
                if word.subs and word is not code:
                    resolved.nested.extend(word_texts(word))
            return resolved
        if name == "eval":
            resolved.name = name
            resolved.args = words[index + 1:]
            # **引数は連結して1つのコマンド文字列として実行される。**
            # 連結してから置換を組み立て直す —— 語ごとに見ると
            # `eval git branch -D "$(printf main)"` の ref 名が別の断片に残る
            combined = Word()
            combined.value = " ".join(w.value for w in resolved.args)
            combined.raw = " ".join(w.raw for w in resolved.args)
            combined.subs = [sub for w in resolved.args for sub in w.subs]
            resolved.nested.extend(word_texts(combined))
            for word in resolved.args:
                # `eval "$(echo '<コマンド>')"` —— シェルの引数と同じ扱い
                resolved.nested.extend(word_texts(word))
            return resolved
        resolved.name = name
        resolved.args = words[index + 1:]
        return resolved
    return resolved


# --- 判定 ------------------------------------------------------------------

def _short_flags(word):
    """短オプションの束（`-uf`）から文字を返す。長オプションは対象外"""
    value = word.value
    if not word.is_option() or value.startswith("--"):
        return ""
    return value[1:].split("=", 1)[0]


def _has_long(words, full, minimum=3):
    """長オプションの略記を拾う（git は一意な接頭辞まで略せる）。

    `minimum` は `--` の後ろに要求する文字数。短くしすぎると別のオプションを
    巻き込む（`--d` は --delete とも --dry-run とも読める）
    """
    for word in words:
        if not word.is_option():
            continue
        name = word.value.split("=", 1)[0]
        if not name.startswith("--"):
            continue
        if len(name) - 2 >= minimum and full.startswith(name):
            return True
    return False


def _has_short(words, letters):
    for word in words:
        if any(letter in _short_flags(word) for letter in letters):
            return True
    return False


def operands(words, value_options):
    """オプションでない語（＝対象）だけを返す"""
    out = []
    index = 0
    while index < len(words):
        word = words[index]
        if word.value == "--":
            out.extend(words[index + 1:])
            break
        if word.is_option():
            name = word.value.split("=", 1)[0]
            index += 1
            if "=" not in word.value and name in value_options:
                index += 1
            continue
        out.append(word)
        index += 1
    return out


def script_word_values(script, depth=0):
    """スクリプト断片に現れる語の値を、入れ子のコマンド置換まで辿って集める。

    **語をつないだものも候補に含める** —— 置換の出力は語1つとは限らない
    （`$(echo rm -rf app)` の出力は `rm -rf app`）。
    コマンド名を除いた並び（`echo` / `printf` が出力する形）と、
    コマンド名を含む並びの両方を入れる
    """
    if depth > MAX_DEPTH:
        return []
    values = []
    for pipeline in parse_script(script):
        for command in pipeline:
            words = [word.value for word in command.words]
            values.extend(words)
            if len(words) > 1:
                values.append(" ".join(words))
                values.append(" ".join(words[1:]))
            for word in command.words:
                for sub in word.subs:
                    values.extend(script_word_values(sub, depth + 1))
    return values


def _substitution_spans(text):
    """テキスト中のコマンド置換の位置と中身を返す [(開始, 終了, 中身)]"""
    spans = []
    i = 0
    n = len(text)
    while i < n:
        c = text[i]
        if c == "\\":
            i += 2
            continue
        if c == "$" and text[i + 1:i + 2] == "(" and text[i + 2:i + 3] != "(":
            inner, end = _read_balanced(text, i + 1, "(", ")")
            spans.append((i, end, inner))
            i = end
            continue
        if c == "`":
            inner, end = _read_backtick(text, i)
            spans.append((i, end, inner))
            i = end
            continue
        i += 1
    return spans


# 組み立て直しの上限（置換の数 × 候補の数）。総当たりにはしない
REBUILD_SPANS = 3
REBUILD_CANDIDATES = 4
REBUILD_COMBINATIONS = 32


def word_texts(word):
    """語が持ちうるテキスト（リテラル値と、置換の中に書かれた語）。

    `bash -c "$(echo '<コマンド>')"` / `psql -c "$(printf '<SQL>')"` のように、
    **置換の出力がそのままコマンド文字列や SQL になる**形を拾うために要る。
    出力そのものは静的に決まらないが、置換の中に書いてあるものは見られる。

    **語からテキストを取り出す箇所は全てここを通す** ——
    シェルの引数・`eval` の引数・SQL の文脈と、同じ直し方を個別に書いていたため、
    当て忘れた場所が3巡にわたって指摘された
    """
    texts = [word.value] if word.value else []
    for sub in word.subs:
        texts.extend(script_word_values(sub))
    # **置換の位置を保ったまま組み立て直す。** 中身と周りのリテラルを別々に見ると、
    # `bash -c "$(printf rm) -rf app"` のように**出力が語の一部になる**形を落とす
    # 。総当たりにはせず、先頭いくつかに絞る
    spans = _substitution_spans(word.raw)[:REBUILD_SPANS]
    if spans:
        # **隣接する置換は同時に置き換える** —— 1つずつだと
        # `"$(printf r)$(printf m) -rf app"` がどちらの候補でも解決しない
        choices = []
        for _, _, inner in spans:
            values = script_word_values(inner)[:REBUILD_CANDIDATES]
            choices.append(values or [""])
        for combination in itertools.islice(itertools.product(*choices),
                                            REBUILD_COMBINATIONS):
            rebuilt = ""
            cursor = 0
            for (start, end, _), value in zip(spans, combination):
                rebuilt += word.raw[cursor:start] + value
                cursor = end
            rebuilt += word.raw[cursor:]
            texts.append(rebuilt.replace('"', "").replace("'", ""))
    return texts


def ref_candidates(word):
    """語から ref 名の候補を返す。

    refspec は複数の綴りを取る（`+main` / `HEAD:main` / `refs/heads/main` / `:main`）。
    **コマンド置換の中身も候補に含める** —— `git branch -D "$(echo main | tr -d Z)"` は
    展開結果が保護ブランチになる。変数（`$BRANCH`）は静的には決まらないので追わない
    """
    # **置換の位置を保った組み立ても候補に含める**（`"$(printf ma)in"` → `main`）。
    # 中身と周りを別々に見ると、ref 名の一部を置換で作る形を落とす
    values = word_texts(word)
    out = []
    for value in values:
        for part in value.lstrip("+").split(":"):
            part = part.strip().strip("'\"")
            for prefix in ("refs/heads/", "heads/"):
                if part.startswith(prefix):
                    part = part[len(prefix):]
            if part:
                out.append(part)
    return out


def hits_protected_ref(words):
    return any(candidate in PROTECTED_BRANCHES
               for word in words for candidate in ref_candidates(word))


def hits_ref_glob(words):
    """対象を名前で書かない形（`refs/heads/*`）"""
    return any("*" in word.value and "refs/heads/" in word.value for word in words)


def _normalize_path(text):
    """判定の前にパスの綴りを正規化する。

    **区切りの重複を潰す。** `app//` や `.claude/worktrees//` は同じ場所を指すのに、
    末尾の綴りを列挙する形の規則からは全て外れる。
    綴りの違いは**1か所で吸収する** —— 規則ごとに `/+` を足して回ると、次の綴りで同じことが起きる
    """
    return re.sub(r"/{2,}", "/", text)


def rm_target_is_dangerous(word):
    """rm の対象として広すぎるか"""
    if word.has_expansion:
        # 展開を含む語は、綴りのまま見る（`"$PWD"/*` → `$PWD/*`）。
        # 値だけを見ると展開部分が消えて `$TMP/*` が `/*` に化け、誤爆する
        probe = _normalize_path(word.raw.replace('"', "").replace("'", ""))
        # **一括スイープの判定は展開を含む語にも当てる** ——
        # `rm -rf "$PWD/.claude/worktrees"` はシェルが実パスへ展開する
        return bool(RM_EXPANDED_HOME.match(probe) or RM_TOO_BROAD.match(probe)
                    or RM_NO_SWEEP.match(probe))
    target = _normalize_path(word.value)
    if not target:
        return False
    return bool(RM_TOO_BROAD.match(target)
                or RM_PROTECTED_DIR.match(target)
                or RM_PROTECTED_ABS.match(target)
                or RM_NO_SWEEP.match(target))


def check_rm(resolved):
    if resolved.from_pipe:
        return ("xargs による一括削除をブロックしました"
                "（標準入力から渡される対象を検査できません）")
    args = resolved.args
    recursive = _has_short(args, "rR") or _has_long(args, "--recursive", 3)
    force = _has_short(args, "f") or _has_long(args, "--force", 3)
    if not recursive:
        return None
    targets = operands(args, set())
    if force:
        for word in targets:
            if rm_target_is_dangerous(word):
                return ("rm の対象が広すぎます（%s）。ルート・ホーム・カレント・"
                        "ワイルドカードとリポジトリの主要ディレクトリは指定できません"
                        % word.raw)
    # **名指しでも、他セッションが使用中のワークツリーは消させない**。
    # `-f` が無くてもディレクトリは消える。cd でずれうるなら末尾の一致でも当てる
    return check_worktree_in_use(targets, HOOK_CWD, cwd_may_move(HOOK_SCRIPT),
                                 False, "rm -r")


def check_find(resolved):
    args = resolved.args
    for index, word in enumerate(args):
        # 語の値そのものが `-delete` のときだけ拾う。
        # `-iname "*soft-delete*.php"` の値は別物なので当たらない
        if word.value == "-delete":
            return "find による一括削除をブロックしました"
        if word.value in ("-exec", "-execdir", "-ok", "-okdir"):
            if index + 1 < len(args) and basename(args[index + 1].value) == "rm":
                return "find による一括削除をブロックしました"
    return None


def check_docker(resolved):
    chain = resolved.docker_chain
    args = resolved.args
    if chain[-1:] == ["down"] and chain[:1] == ["compose"]:
        if _has_short(args, "v") or _has_long(args, "--volumes", 3):
            return "docker compose down -v をブロックしました（DBボリュームが削除されます）"
    if chain[:1] == ["volume"] and chain[1:2] and chain[1] in ("rm", "remove", "prune"):
        return "docker volume の削除をブロックしました（DBデータが失われます）"
    return None


def cwd_may_move(script, depth=0):
    """スクリプトのどこかで作業ツリーの場所が変わりうるか。

    `cd /other && git reset --hard` / `git -C <path> reset --hard` /
    `docker compose exec -w <path> app git reset --hard` のように、
    **フックへ渡る cwd と実際の対象がずれる形**を拾う。
    ずれる可能性があれば True —— 呼び出し側はそれを「判定できない」として deny する。
    **疑わしきは True**（fail-closed）
    """
    if not script:
        return False
    if depth > MAX_DEPTH:
        return True                    # 深追いできない＝判定できない
    for pipeline in parse_script(script.replace("\r\n", "\n")):
        for command in pipeline:
            for word in command.words:
                if basename(word.value) in CWD_MOVING_COMMANDS:
                    return True
            if _has_short(command.words, CWD_MOVING_SHORT):
                return True
            if any(_has_long(command.words, full, 3) for full in CWD_MOVING_LONG):
                return True
            # 置換・ヒアドキュメント・`bash -c` の中も同じ規則で見る
            fragments = [sub for word in command.words for sub in word.subs]
            fragments += command.expansions + command.heredocs
            for resolved in resolve_candidates(command.words):
                fragments += resolved.nested
            for fragment in fragments:
                if cwd_may_move(fragment, depth + 1):
                    return True
    return False


def worktree_dirty(top):
    """追跡ファイルに残っている未コミットの変更を返す。

    戻り値は (判定できたか, 変更のパス一覧)。
    **未追跡ファイルはここでは数えない**（`-uno`）—— `git reset --hard` は
    「作業ツリーに在るだけ」の未追跡ファイルには触れない。
    **触れるのは reset 先のツリーに同じパスが在るときだけ**で、そちらは
    `reset_conflicts()` が別に見る
    """
    decided, out = git_output(top, ["status", "--porcelain",
                                    "--untracked-files=no"])
    if not decided:
        return False, []
    return True, [line[3:].strip() for line in out.splitlines() if line.strip()]


def git_paths(top, args):
    """`git ... -z` が返すパスを**バイト列のまま**集めて返す。

    戻り値は (判定できたか, パスのリスト)。**デコードしない** —— UTF-8 でない名前を
    置換デコードすると、作業ツリーで別の名前を探して衝突を見逃す。表示用の変換は
    理由文を作るときだけ（`_display_path`）
    """
    if not top or not os.path.isdir(top):
        return False, []
    try:
        proc = subprocess.run(
            ["git", "--no-optional-locks", "-C", top] + args,
            stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
            timeout=worktree_usage.GIT_STATUS_TIMEOUT,
        )
    except Exception:                  # git が無い・実行できない・タイムアウト
        return False, []
    if proc.returncode != 0:
        return False, []
    return True, [path for path in proc.stdout.split(b"\0") if path]


def tracked_paths(top):
    """今の index に載っている（追跡中の）パスをリポジトリ相対のバイト列で返す。

    戻り値は (判定できたか, パスの集合)。`-z` で受けるのは、`core.quotePath` の
    クォートを解かずに済ませるため。`--full-name` が無いと cwd 相対になり、
    `git ls-tree` の出力（リポジトリ相対）と突き合わせられない
    """
    decided, paths = git_paths(top, ["ls-files", "-z", "--full-name"])
    return decided, set(paths)


def reset_target(rest):
    """`git reset --hard` の対象コミットの綴りを返す。

    戻り値は (判定できたか, ref)。**省略時は `HEAD`**（`git reset` の既定）。
    **綴りから対象が決まらない形は判定できない扱いにする**（fail-closed）——
    パス指定（`--` 以降）・`-p` は `--hard` と併用できないか意味が変わり、
    対象が2つ以上ある形・展開を含む語（`$BRANCH` / `$(...)`）は静的に決まらない
    """
    if _has_short(rest, "p") or _has_long(rest, "--patch", 3):
        return False, ""
    if any(word.value == "--" for word in rest):
        return False, ""
    targets = operands(rest, set())
    if not targets:
        return True, "HEAD"
    if len(targets) > 1:
        return False, ""
    word = targets[0]
    if word.subs or word.has_expansion or not word.value:
        return False, ""
    return True, word.value


def reset_conflicts(top, commit, tracked):
    """reset 先にあって今は追跡していないパスのうち、作業ツリーに何かが在るものを返す。

    戻り値は (判定できたか, 衝突するパス一覧)。

    **`git reset --hard <commit>` は、reset 先で追跡されているパスに在る
    未追跡ファイルを追跡版で上書きする**（`git checkout` と違って警告も確認も無い）。
    **ignore 済みのファイルも同じく上書きされる。** reflog は未コミットの内容を
    救わないので、**これは取り返しがつかない**（再現を `test-block-destructive.sh` の G-2 に置いた）。

    **未追跡ファイルを列挙しない。** 列挙すると ignore 済みの `vendor/` や
    `node_modules` まで辿り、期限切れで判定不能になる。代わりに
    「reset 先にあって index に無いパス」だけを作業ツリーで確かめる ——
    件数は reset 先との差分に比例し、作業ツリーの大きさには依らない。

    同じパスの上書きだけでなく、**ファイルとディレクトリが入れ替わる形**も見る ——
    未追跡の `lib`（ファイル）に対して reset 先が `lib/x.txt` を持つ場合も、
    reset 先がファイル `lib` を持つのに作業ツリーにディレクトリ `lib` が在る場合も、
    作業ツリー側を消さないと展開できない。

    **確かめられなかったパスは衝突なしと見なさない。** 調べるのはリポジトリの
    ルートを基準にした相対パスの lstat（ルートが深くても ENAMETOOLONG にならない）で、
    「無い」と分かった場合と、調べられなかった場合を分け、後者は判定不能にする
    """
    decided, paths = git_paths(top, ["ls-tree", "-r", "-z", "--name-only", commit])
    if not decided:
        return False, []
    incoming = sorted(path for path in paths if path not in tracked)
    if not incoming:
        return True, []
    try:
        root = os.open(top, os.O_RDONLY | getattr(os, "O_DIRECTORY", 0))
    except OSError:
        return False, []
    try:
        hits = []
        seen = set()
        for path in incoming:
            # reset 先のパスそのもの: ファイル・リンク・ディレクトリのどれが在っても衝突
            kind = _probe(root, path)
            if kind is None:
                return False, []
            if kind != "absent":
                if path not in seen:
                    seen.add(path)
                    hits.append(path)
                continue
            # 親: 追跡していない親の位置にファイル（リンク）が在れば、ディレクトリへ置き換わる
            parts = path.split(b"/")
            for i in range(1, len(parts)):
                parent = b"/".join(parts[:i])
                if parent in tracked or parent in seen:
                    continue
                kind = _probe(root, parent)
                if kind is None:
                    return False, []
                if kind in ("link", "other"):
                    seen.add(parent)
                    hits.append(parent)
                    break
                if kind == "absent":
                    break              # 親が無ければ、その下にも何も無い
        return True, [_display_path(path) for path in hits]
    finally:
        os.close(root)


def _probe(root, path):
    """ルートからの相対パス `path`（バイト列）に何が在るかを返す。

    "absent"（無いと分かった）/ "dir" / "link" / "other"（ファイルなど）、
    **調べられなかったら None**。途中がファイルで辿れない（ENOTDIR）のも「無い」——
    その位置は親の検査が拾う
    """
    try:
        info = os.lstat(path, dir_fd=root)
    except (FileNotFoundError, NotADirectoryError):
        return "absent"
    except OSError:
        return None
    if stat.S_ISLNK(info.st_mode):
        return "link"
    if stat.S_ISDIR(info.st_mode):
        return "dir"
    return "other"


def _display_path(path):
    """理由文に載せるための表示用の変換（判定には使わない）"""
    return path.decode("utf-8", "replace")


def _reset_denied(reason, advice=""):
    """ブロックの理由文を組み立てる（理由は必須、直し方は任意）"""
    return "git reset --hard をブロックしました（%s）%s" % (reason, advice)


def _reset_paths(paths):
    """理由に並べるパス（多ければ件数へ丸める）"""
    shown = ", ".join(paths[:DIRTY_PATHS_SHOWN])
    if len(paths) > DIRTY_PATHS_SHOWN:
        shown += " ほか%d件" % (len(paths) - DIRTY_PATHS_SHOWN)
    return shown


def check_reset_hard(rest):
    """`git reset --hard` を作業ツリーと reset 先の状態で判定する。

    | 状態 | 判定 |
    |---|---|
    | 追跡ファイルがクリーン かつ 未追跡が reset 先と衝突しない | 通す |
    | 追跡ファイルに未コミットの変更 | ブロック |
    | 未追跡ファイル（ignore 済みを含む）が reset 先のツリーに在る（上書きされる） | ブロック |
    | 追跡中のディレクトリが reset 先でファイルになる | ブロック（中身は確かめない。止める側の誤り） |
    | 判定できない（cwd・ref・git の実行） | ブロック（fail-closed） |

    通すのは「失われるものが無いと**実測できた**とき」だけ。
    ref が動くだけなら元のコミットは reflog に残る
    """
    if cwd_may_move(HOOK_SCRIPT):
        return _reset_denied("cd / -C / docker などで対象の作業ツリーが決まらず、"
                             "失われるものを判定できません",
                             "。そのディレクトリで単独のコマンドとして実行してください")
    decided, top = git_output(HOOK_CWD, ["rev-parse", "--show-toplevel"])
    top = top.strip()
    if not decided or not top:
        return _reset_denied("git が読めず、作業ツリーの状態を判定できません: cwd=%s"
                             % (HOOK_CWD or "不明"))
    decided, dirty = worktree_dirty(top)
    if not decided:
        return _reset_denied("git status が読めず、"
                             "未コミットの変更の有無を判定できません: cwd=%s" % top)
    if dirty:
        return _reset_denied("未コミットの変更が失われます: %s" % _reset_paths(dirty),
                             "。コミットするか別の場所へ退避してから実行してください")
    decided, ref = reset_target(rest)
    if not decided:
        return _reset_denied("reset 先が綴りから決まらず"
                             "（パス指定・-p・展開・対象が2つ以上）、"
                             "上書きされるものを判定できません")
    decided, commit = git_output(top, ["rev-parse", "--verify", "--quiet",
                                       ref + "^{commit}"])
    commit = commit.strip()
    if not decided or not commit:
        return _reset_denied("reset 先のコミットを解決できません: %s" % ref)
    decided, tracked = tracked_paths(top)
    if not decided:
        return _reset_denied("追跡中のファイルを列挙できず、"
                             "上書きされるものを判定できません: cwd=%s" % top)
    # **差分が無さそうでもツリーは引く。** 「reset 先に在るはずがない」と推論して
    # 通すと、ツリーを読めない状態（破損・巨大で timeout）まで通してしまう
    decided, hits = reset_conflicts(top, commit, tracked)
    if not decided:
        return _reset_denied("reset 先のツリーを列挙できず、"
                             "上書きされるものを判定できません: %s" % ref)
    if hits:
        # 衝突したパスには、追跡中のディレクトリが reset 先でファイルになる形も入る。
        # その中身が追跡ファイルだけなら失われないが、中を全部辿ると期限切れの
        # おそれがあるので確かめずに止める（止める側の誤り）。理由文でそう明かす
        return _reset_denied("reset 先の内容と衝突するため、未追跡のファイル"
                             "（ignore 済みを含む）が上書き・削除されるおそれがあります: %s"
                             % _reset_paths(hits),
                             "。退避するか別名にしてから実行してください。"
                             "追跡中のディレクトリがファイルに置き換わる場合は、"
                             "中身が追跡ファイルだけでも止めています")
    return None                        # 失われるものが無いと実測できた


# --- 使用中のワークツリー -----------------------------------
# **別のセッションが使っているワークツリーを消させない。** 名指しの削除でも、
# それが他人のものなら作業ごと消える（消された側は全フックが `not found` になり、
# 保護フックが黙って外れる）。
# **「使用中か」の判定は `worktree_usage.py` が持つ**（材料・「自分」の決め方もそちら）。
# ここに書き写さない。ここが持つのは「どのワークツリーに触るか」の綴りの読み取りだけ。

WORKTREE_COMPONENT = re.compile(r"(?:^|/)\.claude/worktrees/([^/]+)")
WORKTREE_USERS_SHOWN = 3


def _probe_text(word):
    """パス判定に使う綴り。展開を含む語は綴りのまま（`$PWD/.claude/...`）"""
    if word.has_expansion:
        return _normalize_path(word.raw.replace('"', "").replace("'", ""))
    return _normalize_path(word.value)


def _worktree_roots(word, base, worktrees, by_suffix):
    """語が触る（消す・動かす）ワークツリーの root を返す。

    | 綴り | 当て方 |
    |---|---|
    | 解決できるパス | root と同じ・root の祖先・root の配下 |
    | `.claude/worktrees/<名前>` を含む | 名前の一致（cwd がずれても、展開を含んでも当たる） |
    | `by_suffix` | root の末尾との一致（git の `<worktree>` 指定と、cd でずれた相対パス） |
    """
    text = _probe_text(word)
    if not text:
        return set()
    roots = {root for root, _ in worktrees}
    hits = set()
    component = WORKTREE_COMPONENT.search(text)
    if component:
        hits |= {r for r in roots if basename(r) == component.group(1)}
    if not word.has_expansion:
        target = None
        if os.path.isabs(text):
            target = os.path.normpath(text)
        elif base:
            target = os.path.normpath(os.path.join(base, text))
        if target:
            hits |= {r for r in roots
                     if r == target or r.startswith(target.rstrip("/") + "/")
                     or target.startswith(r + "/")}
            # 未登録でも `.claude/worktrees/<名前>` 自体は守る（メタデータだけ消えた形）
            inner = WORKTREE_COMPONENT.search(target)
            if inner:
                hits.add(target[:inner.end()])
        if by_suffix and not os.path.isabs(text):
            tail = "/" + text.strip("/")
            hits |= {r for r in roots if r.endswith(tail)}
    return hits


def check_worktree_in_use(words, base, by_suffix, strict, label):
    """消す・動かす対象に、他セッションが使用中のワークツリーが含まれるか。

    `strict` は「git が読めないときに deny するか」。`git worktree` 系は常に、
    `rm` は綴りが `.claude/worktrees/<名前>` を含むときだけ（普通の `rm -rf` を
    リポジトリ外で巻き込まないため）
    """
    worktrees = worktree_usage.linked_worktrees(base)
    if worktrees is None:
        if strict or any(WORKTREE_COMPONENT.search(_probe_text(w)) for w in words):
            return ("%s をブロックしました（git が読めず、対象のワークツリーが"
                    "使用中か判定できません: cwd=%s）" % (label, base or "不明"))
        return None
    admins = dict(worktrees)
    roots = set()
    for word in words:
        roots |= _worktree_roots(word, base, worktrees, by_suffix)
    if not roots:
        return None
    procroot = worktree_usage.proc_root()
    try:
        table = worktree_usage.process_table(procroot)
        own, _ = worktree_usage.own_processes(procroot, table)
    except worktree_usage.Undecidable as error:
        return ("%s をブロックしました（%s。ワークツリーが使用中か判定できません）"
                % (label, error))
    for root in sorted(roots):
        evidence = worktree_usage.worktree_users(root, admins.get(root), procroot, table, own)
        if evidence:
            shown = ", ".join(evidence[:WORKTREE_USERS_SHOWN])
            if len(evidence) > WORKTREE_USERS_SHOWN:
                shown += " ほか%d件" % (len(evidence) - WORKTREE_USERS_SHOWN)
            return ("別のセッションが使用中のワークツリーへの %s をブロックしました: "
                    "%s（%s）。そのセッションが終わってから片付けてください"
                    % (label, root, shown))
    return None


def check_git(resolved):
    args = resolved.args
    index = skip_options(args, 0, VALUE_OPTIONS["git"])
    if index >= len(args):
        return None
    sub = args[index].value
    rest = args[index + 1:]

    if sub == "push":
        force = (_has_long(rest, "--force", 3)
                 or _has_long(rest, "--force-with-lease", 3)
                 or _has_long(rest, "--force-if-includes", 3)
                 or _has_short(rest, "f"))
        targets = operands(rest, VALUE_OPTIONS["git-push"])
        # refspec 先頭の `+` は --force と等価（`git push origin +main`）
        force = force or any(w.value.startswith("+") for w in targets)
        delete = (_has_long(rest, "--delete", 3) or _has_short(rest, "d")
                  or any(":" in w.value and w.value.split(":", 1)[0].strip("+") == ""
                         for w in targets))
        if _has_long(rest, "--mirror", 3) or _has_long(rest, "--prune", 3):
            return ("git push --mirror / --prune をブロックしました"
                    "（リモートの保護ブランチが削除されます）")
        # **保護ブランチ宛は、強制・削除に限らず通常のプッシュも止める。**
        # 保護ブランチへの変更は必ず PR 経由にする。refspec を書かない `git push` は
        # 綴りからは宛先が分からず、ここでは判定できない —— **その形は `settings.json` の
        # allow に入れず、確認を残すことで塞ぐ**（この判定は綴りだけを見る純粋な解析で、
        # 実行環境に依存させない）
        label = "強制プッシュ" if force else "リモート削除" if delete else "プッシュ"
        if resolved.from_pipe:
            return ("xargs 経由の git push をブロックしました"
                    "（渡される ref 名を検査できません）")
        if _has_long(rest, "--all", 3) or hits_ref_glob(targets):
            return ("対象を書かない%sをブロックしました"
                    "（--all / refs/heads/* は保護ブランチを含みます）" % label)
        # **`HEAD` / `@` の単独指定は止める。** 現在のブランチを指すので綴りからは
        # 宛先が分からず、`main` にいれば `main` へ飛ぶ。`HEAD:topic` のように宛先を
        # 書いた形は通す
        if any(":" not in w.value and w.value.strip("+") in ("HEAD", "@")
               for w in targets):
            return ("宛先が綴りから決まらない git push をブロックしました"
                    "（HEAD / @ は現在のブランチを指すため、保護ブランチかを"
                    "判定できません）。ブランチ名を書いてください")
        if hits_protected_ref(targets):
            return ("保護ブランチへの%sをブロックしました: "
                    "main/master" % label)
        return None

    if sub == "branch":
        if not (_has_long(rest, "--delete", 3) or _has_short(rest, "dD")):
            return None
        if resolved.from_pipe:
            return ("xargs 経由の git branch -d/-D をブロックしました"
                    "（渡される ref 名を検査できません）")
        if hits_protected_ref(operands(rest, VALUE_OPTIONS["git-branch"])):
            return "保護ブランチのローカル削除をブロックしました: main/master"
        return None

    if sub == "update-ref":
        if not (_has_long(rest, "--delete", 3) or _has_short(rest, "d")):
            return None
        if resolved.from_pipe:
            return ("xargs 経由の git update-ref -d をブロックしました"
                    "（渡される ref 名を検査できません）")
        if hits_protected_ref(operands(rest, set())):
            return ("保護ブランチの削除（update-ref）をブロックしました: "
                    "main/master")
        return None

    if sub == "reset" and _has_long(rest, "--hard", 2):
        # **無条件では止めない。** 失われるのは未コミットの変更だけで、
        # クリーンな作業ツリーなら ref が動くだけ（元のコミットは reflog に残る）。
        # 無条件に止めていた頃は、誤ったブランチへ積んだコミットを戻す作業が
        # 止まり、`git checkout -B` での迂回を招いていた。
        # **失われるのは未追跡ファイルの側にもある** —— reset 先で追跡されている
        # パスは上書きされるので、対象のコミットも見る（`rest` を渡すのはこのため）
        return check_reset_hard(rest)

    if sub == "clean":
        if _has_short(rest, "f") or _has_long(rest, "--force", 3):
            return "git clean -f をブロックしました（未追跡ファイルが失われます）"

    if sub == "worktree":
        action = rest[0].value if rest else ""
        if action not in ("remove", "unlock", "move"):
            return None
        # **対象を名前で書かない形は止める。** 一覧を流し込む形は他人の作業ごと消す
        # 
        if resolved.from_pipe:
            return ("xargs 経由の git worktree %s をブロックしました"
                    "（渡されるパスを検査できません）。自分のワークツリーを名指しで"
                    "指定してください" % action)
        # **名指しでも、他セッションが使用中のものは止める**。
        # unlock は使用中の lock を外して remove を通す前段、move は場所を奪う。
        # git は `<worktree>` を root の末尾一致でも受けるので、末尾でも当てる
        targets = operands(rest[1:], set())
        if not targets:
            return None
        base = _git_cwd(args[:index])
        if base is None:
            return ("git worktree %s をブロックしました（--git-dir / --work-tree / "
                    "GIT_DIR= / 展開を含む -C で対象のリポジトリが決まらず、"
                    "ワークツリーが使用中か判定できません）。そのリポジトリへ移って"
                    "単独のコマンドとして実行してください" % action)
        return check_worktree_in_use(targets[:1], base, True, True,
                                     "git worktree " + action)
    return None


GIT_REPO_ENV = re.compile(r"^(GIT_DIR|GIT_COMMON_DIR|GIT_WORK_TREE)=")


def _git_cwd(options):
    """`git -C <path>` を反映した作業ディレクトリ。展開を含めば None（判定不能）。

    **リポジトリを差し替える形も None にする**。
    `--git-dir` / `--work-tree` / `GIT_DIR=` などは cwd と別のリポジトリを指せるので、
    cwd から引いたワークツリー一覧では使用中かを判定できない。解決せず deny に倒す
    """
    if _has_long(options, "--git-dir", 3) or _has_long(options, "--work-tree", 3):
        return None
    if any(GIT_REPO_ENV.match(value) for value in script_word_values(HOOK_SCRIPT)):
        return None
    base = HOOK_CWD
    index = 0
    while index < len(options):
        word = options[index]
        if word.value == "-C" and index + 1 < len(options):
            value = options[index + 1]
            if value.has_expansion or not base:
                return None
            base = os.path.join(base, value.value)
            index += 2
            continue
        index += 1
    return base


def artisan_command(resolved):
    """`php artisan <コマンド>` のコマンド名を返す。artisan でなければ None

    **Sail 経由（`sail artisan` / `sail art` / `sail php artisan`）も同じに見る。**
    M1 から artisan はコンテナの中で Sail 経由で呼ぶため
    """
    args = resolved.args
    if basename(resolved.name) == "sail":
        if not args:
            return None
        head = args[0].value
        if head in ("artisan", "art"):
            args = args[1:]
            index = skip_options(args, 0, VALUE_OPTIONS["artisan"])
            return args[index] if index < len(args) else None
        if PHP_BINARY.match(head):
            return artisan_command(Resolved(head, args[1:]))
        return None
    if PHP_BINARY.match(resolved.name):
        # php 自身のオプションを飛ばす（`php -d memory_limit=-1 artisan ...`）
        index = skip_options(args, 0, VALUE_OPTIONS["php"])
        if index >= len(args) or basename(args[index].value) != "artisan":
            return None
        args = args[index + 1:]
    elif resolved.name != "artisan":
        return None
    index = skip_options(args, 0, VALUE_OPTIONS["artisan"])
    if index >= len(args):
        return None
    return args[index]


def check_artisan(resolved):
    """ローカルでの config キャッシュ生成。

    キャッシュがあると phpunit.xml の <env> が無視され、テストが開発DBへ接続する。
    Symfony Console は一意な略記を受け付けるため `config:ca` も解決される
    （`config:clear` は config:cache の接頭辞にならないので当たらない）
    """
    word = artisan_command(resolved)
    if word is None:
        return None
    name = word.value
    if name == "optimize" or (name.startswith("config:") and "config:cache".startswith(name)):
        return ("ローカルでの config キャッシュ生成をブロックしました"
                "（テストが開発DBに接続します）。クリアは config:clear / optimize:clear")
    return None


def php_inline_code(resolved):
    """`php -r '<コード>'` のコードを返す（置換で作った形も組み立てる）"""
    if not PHP_BINARY.match(resolved.name):
        return None
    args = resolved.args
    for index, word in enumerate(args):
        if not word.is_option():
            continue
        flags = word.value
        if flags.startswith("--"):
            continue
        if "r" in flags[1:] or "R" in flags[1:]:
            if index + 1 < len(args):
                # 置換の出力がそのままコードになる形も候補にする
                return "\n".join(word_texts(args[index + 1]))
    return None


def check_php(resolved):
    code = php_inline_code(resolved)
    if code is None:
        return None
    if PHP_DANGEROUS.search(code):
        return "php -r からのシェル実行・ファイル削除をブロックしました"
    return None


def command_texts(command):
    """コマンドから取り出せるテキスト。

    個々の語・**語をつないだ形**・ヒアドキュメント本文。つないだ形が要るのは、
    パイプの先へ渡るのが「引数を並べた1つのテキスト」だから ——
    `echo DROP TABLE users | psql` も `echo git branch -D main | bash` も、
    語を別々に見ている限り危険な形にならない
    """
    texts = [t for word in command.words for t in word_texts(word)]
    values = [word.value for word in command.words]
    if len(values) > 1:
        texts.append(" ".join(values))
        texts.append(" ".join(values[1:]))   # `echo` が出力する形
    if len(values) > 2 and basename(values[0]) == "printf":
        texts.append(" ".join(values[2:]))   # `printf` は書式が1つ挟まる
    if len(values) > 1:
        # `echo -n <コマンド>` のように制御オプションが挟まる形
        rest = values[1:]
        while rest and rest[0].startswith("-"):
            rest = rest[1:]
        if rest:
            texts.append(" ".join(rest))
    return texts + command.heredocs


def sql_texts(command):
    """SQL として実行されうるテキストを返す。**SQL クライアントの文脈でだけ集める**。

    **解決結果ではなくコマンドの語から集める** —— 1コマンドに複数の候補があると、
    平坦化した候補列とコマンド列の対応が崩れ、SQL クライアントの語を取り違える
    （`echo git | psql -c '...'` で実際に外れた）
    """
    return command_texts(command)


def is_sql_context(resolved):
    if basename(resolved.name) in SQL_CLIENTS:
        return True
    word = artisan_command(resolved)
    if word is not None and word.value in ("tinker", "db"):
        return True
    return php_inline_code(resolved) is not None


def check_sql(pipeline, candidate_lists):
    """DDL の検査。**パイプライン単位**で見る（`echo '...' | psql` の形があるため）"""
    contexts = (r for candidates in candidate_lists for r in candidates)
    if not any(is_sql_context(r) for r in contexts):
        return None
    for command in pipeline:
        for text in sql_texts(command):
            match = DDL.search(text)
            if match:
                return ("破壊的コマンドをブロックしました: %s"
                        % " ".join(match.group(0).split()))
    return None


def is_shell_reading_stdin(resolved, depth=0):
    """`| bash` のように標準入力をスクリプトとして食う形か。

    `-c` は別経路（`resolved.nested`）で解析済み。
    **`bash -s <引数>` と `bash -` も標準入力を読む** —— どちらも後ろの語は
    位置パラメータであってスクリプトファイルではない
    """
    if resolved.name not in SHELLS:
        return False
    code, reads_stdin = scan_shell_args(resolved.args, basename(resolved.name))
    if reads_stdin:
        return True
    # **`-c` の中がさらに標準入力を読むシェルなら、外側も入力を渡す** ——
    # `echo '<コマンド>' | bash -c bash` は内側の bash がパイプを引き継ぐ
    if code is not None and depth < 3:
        for pipeline in parse_script(code.value):
            for command in pipeline:
                for inner in resolve_candidates(command.words):
                    if is_shell_reading_stdin(inner, depth + 1):
                        return True
    return False


def check_gh(resolved):
    """`gh pr merge` と、`gh api` で同じ操作をするものを止める"""
    args = resolved.args
    index = skip_options(args, 0, GH_ROOT_VALUE_OPTIONS)
    if index >= len(args):
        return None
    sub = args[index].value
    if sub == "pr":
        j = skip_options(args, index + 1, GH_PR_VALUE_OPTIONS)
        if j < len(args) and args[j].value == "merge":
            return "gh pr merge をブロックしました。" + MERGE_ADVICE
        return None
    if sub == "api":
        return check_gh_api(args[index + 1:])
    return None


def _strip_quotes(text):
    return text.replace('"', "").replace("'", "")


def _has_expansion_text(text):
    return "$" in text or "`" in text


def _graphql_query_hidden(field, field_option):
    """`-f`/`-F` の値の語が、GraphQL のクエリを見えない形で渡すなら True。

    名前の部分が展開なら何のフィールドか分からないので止める。
    `query` の値が展開を含むか、`-F query=@<ファイル>`（`@-` は標準入力）なら止める
    """
    raw = _strip_quotes(field.raw)
    raw_name = raw.split("=", 1)[0]
    if "=" not in field.value or _has_expansion_text(raw_name):
        return True
    name, value = field.value.split("=", 1)
    if name != "query":
        return False
    if field.has_expansion or field.subs:
        return True
    return field_option in ("-F", "--field") and value.startswith("@")


def check_gh_api(args):
    """`gh api` のマージ（REST の `pulls/<番号>/merge` への書き込みと GraphQL の mutation）"""
    method = None
    body = False
    has_input = False
    fields = []          # (オプション名, 値の語)
    endpoints = []
    index = 0
    while index < len(args):
        word = args[index]
        value = word.value
        if value == "--":
            endpoints.extend(args[index + 1:])
            break
        if not word.is_option():
            endpoints.append(word)
            index += 1
            continue
        name, has_inline, inline = value.partition("=")
        if not value.startswith("--") and len(value) > 2:
            # 短オプションに値を直付けする形（`-XPUT`）
            name, has_inline, inline = value[:2], "=", value[2:]
        option_value = inline if has_inline else None
        value_word = None
        index += 1
        if not has_inline and name in GH_API_VALUE_OPTIONS and index < len(args):
            value_word = args[index]
            option_value = value_word.value
            index += 1
        if name in ("-X", "--method"):
            method = (option_value or "").upper()
        if name in GH_API_BODY_OPTIONS:
            body = True
        if name == "--input":
            has_input = True
        if name in GH_API_FIELD_OPTIONS:
            if value_word is None:
                # `-fquery=...`・`--field=query=...` は値が同じ語にある
                value_word = Word()
                value_word.value = option_value or ""
                prefix_len = len(word.value) - len(value_word.value)
                value_word.raw = word.raw[prefix_len:] if len(word.raw) >= prefix_len else word.raw
                value_word.has_expansion = word.has_expansion
                value_word.subs = word.subs
            fields.append((name, value_word))
    # **mutation は語のどこに書いてあっても止める**（語に現れたものは拾う）
    if any(GH_GRAPHQL_MERGE.search(text) for word in args for text in word_texts(word)):
        return "gh api の GraphQL によるマージをブロックしました。" + MERGE_ADVICE
    # GraphQL のクエリを見えない形で渡すもの（`--input <ファイル>`・`-F query=@<ファイル>`・
    # `-f query="$(…)"`）は、中に mutation があっても見えないので止める
    is_graphql = any(basename(word.value).lower() == "graphql" for word in endpoints)
    if is_graphql and (has_input or any(_graphql_query_hidden(w, o) for o, w in fields)):
        return GH_GRAPHQL_HIDDEN
    # 値を付けた `gh api` は既定で POST になる。GET / HEAD だけが読み取り
    writes = method not in (None, "GET", "HEAD") or (method is None and body)
    if writes:
        for word in endpoints:
            texts = (word.value, _strip_quotes(word.raw))
            if any(pattern.search(text) for pattern in GH_REST_MAIN_WRITES for text in texts):
                return "gh api による PR のマージ・main への書き込みをブロックしました。" + MERGE_ADVICE
    return None


def shell_script_file(resolved):
    """`bash <スクリプト> ...` のスクリプトの位置を返す（`-c` / `-s` / `-` なら None）"""
    args = resolved.args
    index = 0
    while index < len(args):
        value = args[index].value
        if value == "--":
            return index + 1 if index + 1 < len(args) else None
        if value == "-":
            return None
        if value.startswith(("-", "+")):
            if not value.startswith("--") and ("c" in value[1:] or "s" in value[1:]):
                return None
            name = value.split("=", 1)[0]
            index += 1
            if name in SHELL_VALUE_OPTIONS and "=" not in value and index < len(args):
                index += 1
            continue
        return index
    return None


def note_merge_ask(resolved):
    """`merge-pr.sh` を `--human-instructed` 付きで呼ぶ形なら、人へ確認を求める。

    直接実行（`./scripts/merge-pr.sh`）とシェル経由（`bash` / `sh`）の両方を見る。
    `bash -c '...'` の中は入れ子の解析でここへ来る。**引数の順序は問わない**。
    引数に展開（`$H`・`"$FLAG"`・`$(...)`）があれば、実行時に `--human-instructed` になりうるので
    確認を求める（見えない形は確認する側に倒す）。`xargs` が標準入力から引数を足す形（`from_pipe`）も
    実行時の引数が見えないので確認を求める
    """
    global ASK_REASON
    name = basename(resolved.name)
    args = resolved.args
    if name in SHELLS and name != "su":
        index = shell_script_file(resolved)
        if index is None or basename(args[index].value) != MERGE_SCRIPT:
            return
        args = args[index + 1:]
    elif name != MERGE_SCRIPT:
        return
    hidden = any(word.has_expansion or word.subs for word in args)
    if (hidden or resolved.from_pipe or any(word.value == HUMAN_INSTRUCTED for word in args)) and ASK_REASON is None:
        ASK_REASON = ("merge-pr.sh の --human-instructed は、メンテナが「マージして」と"
                      "指示したときだけ使えます（人が決めること 1・2 の PR のマージ）。"
                      "指示があったか確かめてください")


def check_merge_sourced(resolved):
    """`source scripts/merge-pr.sh …`・`. scripts/merge-pr.sh …` を止める。

    読み込む形は ask の判定（`note_merge_ask`）の外にあり、`--human-instructed` を
    付けても確認を素通りする。スクリプトは実行して使うものなので、読み込む形は
    引数にかかわらず止める
    """
    if basename(resolved.name) not in ("source", "."):
        return None
    targets = operands(resolved.args, set())
    if targets and basename(targets[0].value) == MERGE_SCRIPT:
        return ("merge-pr.sh を source / . で読み込むのはブロックしました。"
                "bash scripts/merge-pr.sh <番号> で実行してください")
    return None


def check_resolved(resolved):
    """解決した1コマンドに規則を当てる"""
    name = basename(resolved.name)
    note_merge_ask(resolved)
    reason = check_merge_sourced(resolved)
    if reason:
        return reason
    if name == "gh":
        return check_gh(resolved)
    if name == "rm":
        return check_rm(resolved)
    if name == "find":
        return check_find(resolved)
    if name in ("docker", "podman"):
        return check_docker(resolved)
    if name == "git":
        return check_git(resolved)
    if name == "dropdb":
        return "破壊的コマンドをブロックしました: dropdb"
    return check_php(resolved) or check_artisan(resolved)


def check_pipeline(pipeline, depth):
    # 1コマンドにつき複数の候補を見る（`resolve_candidates()` の保険）
    candidate_lists = [resolve_candidates(command.words) for command in pipeline]

    reason = check_sql(pipeline, candidate_lists)
    if reason:
        return reason

    # `echo '<script>' | bash` —— 受け側がシェルなら、渡される文字列はスクリプト。
    # **ヒアドキュメント本文も同じ**（`cat <<EOF | bash` は本文が実行される）
    downstream = [r for candidates in candidate_lists[1:] for r in candidates]
    if any(is_shell_reading_stdin(r) for r in downstream):
        for command, candidates in zip(pipeline, candidate_lists):
            if any(is_shell_reading_stdin(r) for r in candidates):
                continue
            for text in command_texts(command):
                if not text:
                    continue
                reason = find_violation(text, depth + 1)
                if reason:
                    return reason

    for command, candidates in zip(pipeline, candidate_lists):
        # コマンド置換・プロセス置換の中身は、それ自体がコマンド。
        # 語にならない展開（リダイレクト対象・展開されるヒアドキュメント本文）も同じ
        subs = [sub for word in command.words for sub in word.subs]
        for sub in subs + command.expansions:
            reason = find_violation(sub, depth + 1)
            if reason:
                return reason

        # **コマンド位置が展開だけでできている形**（`$(echo '<コマンド>')`）。
        # 出力は語に分割されてコマンドとして実行される
        leading = next((w for w in command.words if w.value or w.subs), None)
        if leading is not None and not leading.value and leading.subs:
            for text in word_texts(leading):
                reason = find_violation(text, depth + 1)
                if reason:
                    return reason

        for resolved in candidates:
            # `bash <引数>` / `eval` の中身
            for script in resolved.nested:
                reason = find_violation(script, depth + 1)
                if reason:
                    return reason
            # ヒアドキュメントは**シェルへ渡すときだけ**スクリプトとして見る。
            # それ以外（PR 本文・SQL 以外の入力）は実行されないただのテキスト
            if resolved.name in SHELLS:
                for body in command.heredocs:
                    reason = find_violation(body, depth + 1)
                    if reason:
                        return reason
            reason = check_resolved(resolved)
            if reason:
                return reason
    return None


def find_violation(script, depth=0):
    if not script:
        return None
    if depth > MAX_DEPTH:
        # **上限に当たったら通さない。** 入れ子を深くするだけで検査を外せてしまう
        return ("入れ子が深すぎて判定できません（コマンド置換 %d 段）。"
                "書き方を分けてください" % MAX_DEPTH)
    # CRLF は改行1つとして扱う（`main\r` のような語が残ると一致しなくなる）
    script = script.replace("\r\n", "\n")
    for pipeline in parse_script(script):
        reason = check_pipeline(pipeline, depth)
        if reason:
            return reason
    return None


# --- 入口 ------------------------------------------------------------------

def extract_command(raw):
    """PreToolUse の JSON からコマンドを取り出す。

    **抽出の失敗は握りつぶさない。** 失敗を空文字と同じ扱いにすると、
    JSON の形が変わった日から警告もなく全ルールが無効になる。
    キーの欠損も失敗として扱う（`tool_input` の形が変わった場合を捕まえるため）
    """
    data = json.loads(raw)
    if not isinstance(data, dict):
        raise ValueError("JSON の最上位が辞書ではない")
    if data.get("tool_name") not in (None, "Bash"):
        return None            # Bash 以外は対象外（判定するものが無い）
    tool_input = data.get("tool_input")
    if not isinstance(tool_input, dict) or "command" not in tool_input:
        raise ValueError("tool_input.command が無い")
    command = tool_input["command"]
    if not isinstance(command, str):
        raise ValueError("tool_input.command が文字列ではない")
    return command


def extract_cwd(raw):
    """PreToolUse の JSON から cwd を取り出す。

    **無ければ None を返す。** `git reset --hard` の判定だけがこれを使い、
    None は「作業ツリーの状態を確かめられない」として deny 側へ倒れる
    （他の判定は綴りだけを見るので影響しない）
    """
    try:
        data = json.loads(raw)
    except Exception:
        return None
    if not isinstance(data, dict):
        return None
    cwd = data.get("cwd")
    return cwd if isinstance(cwd, str) and cwd else None


def main():
    global HOOK_CWD, HOOK_SCRIPT
    raw = sys.stdin.read()
    try:
        command = extract_command(raw)
    except Exception:
        print("コマンドの抽出に失敗したため破壊的コマンドの判定ができません"
              "（block-destructive.py）", end="")
        return 0
    if not command:
        return 0
    HOOK_CWD = extract_cwd(raw)
    HOOK_SCRIPT = command
    reason = find_violation(command)
    if reason:
        print(reason, end="")
    elif ASK_REASON:
        print(ASK_PREFIX + ASK_REASON, end="")
    return 0


if __name__ == "__main__":
    sys.exit(main())

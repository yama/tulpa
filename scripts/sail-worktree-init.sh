#!/usr/bin/env bash
# クローン・ワークツリーの .env を作り、Sail が公開するポートをほかと重ならない値にする（ExecPlan 006 U9）
#
#   bash scripts/sail-worktree-init.sh
#
# - .env が既にあれば何も変えずに 0 で終わる（何度実行しても安全）
# - 無ければ .env.example から作り、compose.yaml の ports が使う変数（APP_PORT・VITE_PORT・FORWARD_DB_PORT など）と
#   APP_URL を書く。変数の一覧はここに持たず compose.yaml から読む
# - メールは開発用の Mailpit へ渡す設定にする（.env.example は本番の導入でも写すので、log のまま）
# - ポートは 20000 + 1000 × (compose.yaml での順番) + 枠（0〜999）。OS が一時的に使うポート（Linux は 32768 から）より下。
#   枠はディレクトリの絶対パスのハッシュから始め、次のどれかと重なれば1つずつ進める
#     - 同じリポジトリのほかのワークツリーの .env のポート（まだ起動していないものも避ける。ポートの行だけを読む）
#     - Docker のコンテナが公開するポート（止まっているコンテナも含む。別のクローンやほかのプロジェクトも避ける）
#     - 今ホストで使われているポート（実際に開けるかで確かめる）
#   ハッシュから始めるのは、ここから見えない「まだ起動していない別のクローン」とも重なりにくくするため
# - Compose のプロジェクト名（ディレクトリ名から決まる）を、別のディレクトリのコンテナが使っていれば作らない
#   （コンテナと DB のボリュームを共有してしまうため）
# - 読み方を知らない形（compose.yaml の ports・ほかの .env のポートの値など）は、推測せず失敗にする
#
# 終了コード: 0 作った・既にある / 1 作れない（理由を表示。.env は作らない） / 2 使い方の誤り

set -uo pipefail

if [ $# -ne 0 ]; then
  echo "使い方: bash scripts/sail-worktree-init.sh（引数なし）" >&2
  exit 2
fi
ROOT=$(git rev-parse --show-toplevel 2>/dev/null) || { echo "sail-worktree-init: git リポジトリの中で実行する" >&2; exit 1; }
cd "$ROOT" || exit 1

exec python3 -I - <<'PY'
import contextlib, errno, fcntl, hashlib, json, os, re, socket, subprocess, sys

BASE, SLOTS, LIMIT = 20000, 1000, 32768
MAIL = {"MAIL_MAILER": "smtp", "MAIL_HOST": "mailpit", "MAIL_PORT": 1025}
OVERRIDES = [f"{stem}.override.{ext}" for stem in ("compose", "docker-compose") for ext in ("yaml", "yml")]


def die(message):
    sys.exit(f"sail-worktree-init: {message}（.env は作っていない）")


def run(*cmd):
    try:
        p = subprocess.run(cmd, stdin=subprocess.DEVNULL, capture_output=True, text=True)
    except OSError as e:
        die(f"{cmd[0]} を実行できない: {e.strerror}")
    if p.returncode != 0:
        die(f"{' '.join(cmd[:3])} が失敗した: {p.stderr.strip()[:500]}")
    return p.stdout


def read(path):
    try:
        with open(path, encoding="utf-8", newline="") as f:
            return f.read()
    except (OSError, UnicodeDecodeError) as e:
        die(f"{path} を読めない: {type(e).__name__}")


def published_ports(path):
    """compose.yaml の ports から [(変数名, 既定のポート)] を返す。'${変数:-既定}:コンテナ側' の形だけを受け付ける"""
    for name in OVERRIDES:
        if os.path.lexists(name):
            die(f"{name} がある。公開するポートを読み切れないので .env を手で作る")
    item = re.compile(r"""\s*- (['"])\$\{([A-Z][A-Z0-9_]*):-([0-9]+)\}:(?:[0-9]+|\$\{\2:-\3\})\1\s*""")
    found, inside = [], None
    for n, line in enumerate(read(path).splitlines(), 1):
        if not line.strip() or line.lstrip().startswith("#"):
            continue
        unknown = f"{path}:{n} は知らない書き方（ports は '${{変数:-既定}}:コンテナ側' の形だけ。scripts/sail-worktree-init.sh）"
        indent = len(line) - len(line.lstrip())
        if inside is not None and (indent > inside or line.lstrip().startswith("-")):
            m = item.fullmatch(line)
            if not m:
                die(unknown)
            found.append((m[2], int(m[3])))
            continue
        inside = None
        if re.search(r"\bports\b", line):
            if not re.fullmatch(r" +ports:\s*", line):
                die(unknown)
            inside = indent
        elif re.search(r"\b(extends|include|network_mode)\b|\\", line):
            die(unknown)
    names = [name for name, _ in found]
    for name in ("APP_PORT", "FORWARD_MAILPIT_DASHBOARD_PORT"):
        if name not in names:
            die(f"{path} の ports に {name} が無い")
    if len(set(names)) != len(names):
        die(f"{path} の ports に同じ変数が2回ある")
    if BASE + SLOTS * len(names) > LIMIT:
        die(f"{path} の ports が多すぎて割り当てられない")
    return found


def env_ports(path, names):
    """ほかのワークツリーの .env からポートの行だけを読む（同じキーが複数あればすべて）"""
    ports = set()
    for line in read(path).splitlines():
        m = re.fullmatch(r"\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)", line)
        if not m or m[1] not in names:
            continue
        v = re.fullmatch(r"""\s*(['"]?)([0-9]+)\1\s*(?:#.*)?""", m[2])
        if not v:
            die(f"{path} の {m[1]} が数字のポートでない")
        ports.add(int(v[2]))
    return ports


def project_name(directory):
    return re.sub(r"[^a-z0-9_-]", "", os.path.basename(directory).lower()).lstrip("_-")


def docker_ports(root):
    """すべてのコンテナ（停止中を含む）が公開するホストのポート"""
    ids = run("docker", "ps", "-aq").split()
    if not ids:
        return set()
    ports = set()
    for line in run("docker", "inspect", "--format", "[{{json .HostConfig.PortBindings}},{{json .Config.Labels}}]", *ids).splitlines():
        if not line.strip():
            continue
        try:
            bindings, labels = json.loads(line)
        except ValueError:
            die("docker inspect の出力を読めない")
        labels = labels or {}
        where = labels.get("com.docker.compose.project.working_dir")
        if labels.get("com.docker.compose.project") == project_name(root) and where and os.path.realpath(where) != root:
            die(f"Compose のプロジェクト名 {project_name(root)} を別のディレクトリ {where} が使っている。ディレクトリの名前を変える")
        for host in (b.get("HostPort", "") for bs in (bindings or {}).values() for b in bs or []):
            if host in ("", "0"):  # Docker が起動のたびに選ぶ。使用中かは in_use が見る
                continue
            m = re.fullmatch(r"([0-9]+)(?:-([0-9]+))?", host)
            if not m:
                die(f"docker inspect のポートを読めない: {host}")
            ports.update(range(int(m[1]), int(m[2] or m[1]) + 1))
    return ports


def in_use(port):
    for family, address in ((socket.AF_INET, "0.0.0.0"), (socket.AF_INET6, "::")):
        try:
            with socket.socket(family, socket.SOCK_STREAM) as s:
                if family == socket.AF_INET6:
                    s.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 1)
                s.bind((address, port))
        except OSError as e:
            if e.errno == errno.EADDRINUSE:
                return True
            if family == socket.AF_INET6 and e.errno in (errno.EAFNOSUPPORT, errno.EADDRNOTAVAIL):
                continue  # IPv6 の無いホスト
            die(f"ポート {port} が空いているか確かめられない: {e.strerror}")
    return False


def with_value(text, key, value, required=False):
    """KEY=… の行を置き換える。無ければ末尾に足す（required なら失敗）"""
    lines = [m for m in re.finditer(rf"^[ \t]*(?:export[ \t]+)?{key}[ \t]*=.*$", text, re.M)]
    if len(lines) > 1 or (lines and not lines[0][0].startswith(f"{key}=")) or (required and not lines):
        die(f".env.example の {key} の行が無いか、知らない書き方")
    if lines:
        return text[: lines[0].start()] + f"{key}={value}" + text[lines[0].end() :]
    return text + ("" if text.endswith("\n") else "\n") + f"{key}={value}\n"


def main():
    root = os.path.realpath(os.getcwd())
    # 同じリポジトリのワークツリーで同時に実行しても同じ枠を選ばないよう、共通の .git で順番を待つ（終われば外れる）
    lock = os.open(run("git", "rev-parse", "--git-common-dir").rstrip("\n"), os.O_RDONLY)
    fcntl.flock(lock, fcntl.LOCK_EX)
    if os.path.lexists(".env"):
        print("sail-worktree-init: .env が既にあるので変えない（ポートの重なりは確かめていない）")
        return
    published = published_ports("compose.yaml")
    names = [name for name, _ in published]
    used = {default for _, default in published} | docker_ports(root)
    for line in run("git", "worktree", "list", "--porcelain").splitlines():
        if line.startswith("worktree "):
            env = os.path.join(line[len("worktree ") :], ".env")
            if os.path.lexists(env):
                used |= env_ports(env, names)

    start = int(hashlib.sha256(root.encode("utf-8", "surrogateescape")).hexdigest(), 16) % SLOTS
    for i in range(SLOTS):
        slot = (start + i) % SLOTS
        ports = [BASE + SLOTS * n + slot for n in range(len(names))]
        if not any(p in used or in_use(p) for p in ports):
            break
    else:
        die("空いているポートの枠が無い")

    assigned = dict(zip(names, ports))
    url = f"http://localhost:{assigned['APP_PORT']}"
    text = with_value(read(".env.example"), "APP_URL", url, required=True)
    for name, value in MAIL.items():
        text = with_value(text, name, value, required=True)
    for name, port in assigned.items():
        text = with_value(text, name, port)
    try:
        with open(".env", "x", encoding="utf-8", newline="") as f:
            try:
                f.write(text)
                f.flush()
            except BaseException:
                with contextlib.suppress(OSError):
                    os.unlink(".env")
                raise
    except OSError as e:
        die(f".env を書けない: {e.strerror}")
    print("sail-worktree-init: .env を作った")
    for name, port in assigned.items():
        print(f"  {name}={port}")
    print(f"  APP_URL={url}")
    print(f"  送ったメールを見る画面（Mailpit）: http://localhost:{assigned['FORWARD_MAILPIT_DASHBOARD_PORT']}")


main()
PY

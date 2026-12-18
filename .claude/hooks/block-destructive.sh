#!/bin/bash
# PreToolUse (Bash): 破壊的コマンドをブロック
#
# 許可（settings.json の allow や、手元の権限モード）を絞る代わりに、実際に危険な操作だけを
# 止める。許可を広げるときの安全側はこのフックが担う。
#
# **このファイルは入口だけを持つ。判定は block-destructive.py にある。**
# 判定はシェルと同じ規則でトークン化してから行う ——
# 正規表現でコマンド文字列を走査する方式は、クォートの内側と実行を区別できず、
# `git commit -m "Drop table users_old"` を止めていた。
# 設計と既知の限界は block-destructive.py の冒頭に書いてある。
#
# 検証は .claude/scripts/tests/test-block-destructive.sh（すり抜けと誤爆の両方を持つ）。
# **判定を触ったら必ず走らせる。**

# **`cat /dev/stdin` にしてはいけない。`cat` で読む。**
# Claude Code はフックの stdin を**ソケット**で渡す。`/dev/stdin` は
# `/proc/self/fd/0` へのシンボリックリンクで、パスとして開き直す形になるため、
# ソケットでは `ENXIO`（そのようなデバイスやアドレスはありません）で失敗し、
# **$INPUT が空になる**。
# 空になると抽出が失敗し、フックは判定できない ——
# 握りつぶせば全通過、fail-closed にすれば全拒否。**どちらも壊れる。**
# `cat`（引数なし）は fd 0 をそのまま読むのでソケットでもパイプでも通る。
# 検証は .claude/scripts/tests/test-block-destructive.sh の「stdin がソケット」節。
INPUT=$(cat)

deny() {
  # 理由は JSON エンコーダで埋め、ASCII のバイト列として書き出す（ensure_ascii と
  # stdout.buffer）。パスにタブ・UTF-8 でないバイトが入っても、標準出力の文字コード
  # （ロケール）が何でも JSON を壊さない。-I なので PYTHONIOENCODING はもともと効かない。
  # エンコーダが使えないときは、動的な理由を埋めず固定の拒否 JSON を返す。
  # 固定 JSON は組み込みの printf で書く（外部コマンドに頼らない）。理由は \uXXXX で
  # 書いてあり ASCII だけ。それも書けなければ終了コード 2 で止める
  # **python3 は隔離モード（-I）で起動する。** 下の「判定本体の起動」の注記を参照
  if command -v python3 &>/dev/null \
     && printf '%s' "$1" | python3 -I -c '
import json, sys
reason = sys.stdin.buffer.read().decode("utf-8", "replace")
sys.stdout.buffer.write(json.dumps({"hookSpecificOutput": {
    "hookEventName": "PreToolUse",
    "permissionDecision": "deny",
    "permissionDecisionReason": reason,
}}).encode("ascii") + b"\n")
' 2>/dev/null; then
    exit 0
  fi
  printf '%s\n' '{"hookSpecificOutput": {"hookEventName": "PreToolUse", "permissionDecision": "deny", "permissionDecisionReason": "\u7834\u58ca\u7684\u30b3\u30de\u30f3\u30c9\u306e\u5224\u5b9a\u304c\u3067\u304d\u306a\u3044\u305f\u3081\u6b62\u3081\u307e\u3057\u305f\uff08block-destructive.sh\uff09\u3002python3 \u3068 block-destructive.py \u3092\u78ba\u8a8d\u3057\u3066\u304f\u3060\u3055\u3044"}}' || exit 2
  exit 0
}

# 人へ確認を求める（PreToolUse の permissionDecision: "ask"）。Claude Code が実行の直前に
# 人へ確認する。**JSON を作れなければ deny に倒す**（fail-closed。ask を素通りにしない）
ask() {
  if command -v python3 &>/dev/null \
     && printf '%s' "$1" | python3 -I -c '
import json, sys
reason = sys.stdin.buffer.read().decode("utf-8", "replace")
sys.stdout.buffer.write(json.dumps({"hookSpecificOutput": {
    "hookEventName": "PreToolUse",
    "permissionDecision": "ask",
    "permissionDecisionReason": reason,
}}).encode("ascii") + b"\n")
' 2>/dev/null; then
    exit 0
  fi
  deny "$1"
}

HOOK_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
JUDGE="$HOOK_DIR/block-destructive.py"

# **判定できないときは deny する（fail-closed）。** ここは規約の強制ではなく
# 安全側の担保で、許可を広げてよい根拠そのもの。
# 黙って通すと、許可の広さだけが残る。
if ! command -v python3 &>/dev/null; then
  deny "python3 が無いため破壊的コマンドの判定ができません（block-destructive.sh）。python3 を導入してください"
fi

if [ ! -f "$JUDGE" ]; then
  deny "判定本体が見つからないため破壊的コマンドの判定ができません: $JUDGE"
fi

# 判定本体は「止めるなら理由を1行」「通すなら無出力」で返す。
# 異常終了（非ゼロ）は判定不能なので deny に倒す
# **全体の期限（7秒）を settings.json の timeout（10秒）より先に切る。** git を何度も呼ぶ判定
# （reset --hard）は1回ごとに5秒の期限しか持たず、合計で外側の期限を越えうる。
# 外側で打ち切られると拒否が返らず、操作は通常の権限判定へ進んでしまう。
# 期限は coreutils の `timeout` に頼らず python3 で切る —— python3 は判定に必須なので、
# ここまで来た時点で必ずある（`timeout` の無い環境で期限なしになるのを防ぐ）。
# 期限切れはプロセスグループごと止め、終了コード 124 を返す
# **入口も判定本体も隔離モード（-I）で起動する。** `python3 -c` は作業ディレクトリを
# sys.path の先頭に置き、PYTHONPATH も読む。ブランチのルートに `subprocess.py` を置くと
# 標準ライブラリより先に読まれ、`sys.exit(0)` だけで無出力 = 通過（fail-open）にできる。
# -I は作業ディレクトリ・スクリプトのディレクトリ・PYTHON* の環境変数・ユーザーの
# site-packages を読まない。判定本体の隣のモジュールはパスを組んで読む（block-destructive.py）
REASON=$(printf '%s' "$INPUT" | python3 -I -c '
import os, signal, subprocess, sys
proc = subprocess.Popen([sys.executable, "-I", sys.argv[1]], stdin=sys.stdin,
                        stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                        start_new_session=True)
try:
    out, _ = proc.communicate(timeout=7)
except subprocess.TimeoutExpired:
    try:
        os.killpg(proc.pid, signal.SIGKILL)
    except OSError:
        pass
    sys.exit(124)             # 止まらない子（割り込めない I/O）を待たない
sys.stdout.buffer.write(out)
sys.exit(proc.returncode)
' "$JUDGE" 2>/dev/null)
STATUS=$?
if [ "$STATUS" -eq 124 ]; then
  deny "破壊的コマンドの判定が時間内に終わりませんでした（block-destructive.py）。単独のコマンドとして実行し直してください"
fi
if [ "$STATUS" -ne 0 ]; then
  deny "破壊的コマンドの判定が異常終了しました（block-destructive.py）。python3 .claude/hooks/block-destructive.py で再現できます"
fi

# 判定本体は ask の理由を「ASK<タブ>」で始めて返す（block-destructive.py の ASK_PREFIX）
ASK_PREFIX=$'ASK\t'
case "$REASON" in
  "$ASK_PREFIX"*) ask "${REASON#"$ASK_PREFIX"}" ;;
esac
[ -n "$REASON" ] && deny "$REASON"

exit 0

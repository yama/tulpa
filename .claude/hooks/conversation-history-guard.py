"""会話履歴（トランスクリプト）の読み取りかどうかを判定する。

止めるなら `hit` を1行、通すなら無出力で返す。入口は
`conversation-history-guard.sh`（設計の経緯はそちらの冒頭）。

**語の全体がパスと一致することを求める**（部分一致を取らない）。posix モードの
shlex はクォートを剥がすため、語の境界だけでは「値の中に混じっている」と
「対象そのもの」が分かれない —— 実際に読む形（`cat <パス>` / `grep foo <パス>` /
`< <パス>`）では語がパスそのもので、文中の言及は必ず前後に別の文字が付く。

実行されないテキスト（コメント・ヒアドキュメント本文・算術展開）の切り出しは
`shell_scan` が持つ。**切り出しを誤ると誤爆ではなく「すり抜け」になる**ので、
規則は他のフックと共有する。
"""

import json
import re
import sys

import shell_scan

# `.claude/projects/<スラッグ>/<UUID>.jsonl` の形。コンテナなどで CLAUDE_CONFIG_DIR を
# 設定する環境があるため、その変数経由の書き方も拾う。
# **語の全体に対して当てる。** グロブ（`*/*.jsonl`）は途中の文字として含まれる
TRANSCRIPT = re.compile(
    r"^\S*(?:\.claude|\$CLAUDE_CONFIG_DIR|\$\{CLAUDE_CONFIG_DIR\})"
    r"/projects/\S*\.jsonl$"
)


def hits_command(command):
    parsed = shell_scan.commands(command)
    if parsed is None:
        # 解析できない。`None` を返し、入口の .sh が「通した理由」を利用者へ出す
        # （判定できないものは通す。キャッシュ効率の保護であって安全側のガードではない）
        return None
    return any(TRANSCRIPT.match(text)
               for _values, texts in parsed
               for text in texts)


def main():
    data = json.load(sys.stdin)
    tool_input = data.get("tool_input") or {}

    command = tool_input.get("command")
    if isinstance(command, str) and command:
        hit = hits_command(command)
        if hit is None:
            print("unparsed", end="")
            return
        if hit:
            print("hit", end="")
            return

    # Read ツールは生のパスを受け取るので、そのまま当てる
    path = tool_input.get("file_path")
    if isinstance(path, str) and TRANSCRIPT.match(path):
        print("hit", end="")


if __name__ == "__main__":
    main()

#!/bin/bash
# PreToolUse (Bash / Read): 会話履歴（トランスクリプト）の読み取りをブロック
#
# Claude が自分の会話履歴を読むと、その内容がコンテキストへ二重に載り
# キャッシュ効率が大きく落ちる。実体は次の場所にある。
#   $CLAUDE_CONFIG_DIR/projects/<プロジェクトのスラッグ>/<セッションUUID>.jsonl
# 1 セッションで数MB に達するため、一度読むだけで影響が出る。
#
# **このファイルは入口だけを持つ。判定は conversation-history-guard.py にあり、
# コマンド文字列の切り出しは shell_scan.py が持つ。**
#
# 判定はパスの形（.claude/projects 配下の .jsonl）だけで行う。
# 「claude / session を含む .log」のような広い条件にすると、
# `grep session storage/logs/laravel.log` のようなアプリログの操作まで巻き込む。
#
# **正規表現でコマンド文字列を走査しない。** クォートの内側と実行を区別できず、
# パスを引数の文字列として含むだけのコマンド（コミットメッセージ・ドキュメントへの
# 追記・`sed` の置換文字列・ヒアドキュメント本文）まで deny する。
#
# **「実行されないテキスト」の切り出しを間違えると、誤爆ではなく「すり抜け」になる。**
# 本文やコメントを行末までで終わらせず残り全部を捨ててしまうと、後続の読み取りが
# 検査されない。規則は shell_scan.normalize() が1箇所で持つ。
#
# **既知の限界（意図的に deny 側へ倒している）**: 引数としてパスだけを渡す形は、
# 読む形と綴りが同じになる —— `grep "<パス>" documents/`（検索語がパスそのもの）は
# 止まる。分けるにはコマンドごとの引数構造を知る必要があり、**コマンドの一覧を持つ
# 検査は載っていないコマンドを素通しする**。誤って止めても言い換えれば済む側なので、
# 一覧を持たずに倒す。通したいときは前後に語を足す。
#
# **変数へ一度代入してから参照する書き方**（`D=~/.claude; cat $D/projects/x.jsonl`）は
# 文字列だけでは追えない。このフックは事故を防ぐためのもので、迂回を完全に塞ぐものではない。
#
# 検証は .claude/scripts/tests/test-conversation-history-guard.sh
# （誤爆と検知の両方を持つ）。**判定を触ったら必ず走らせる。**
# **shell_scan.py を触ったら test-block-destructive.sh も走らせる。**

# **`cat /dev/stdin` にしてはいけない。`cat` で読む。**
# Claude Code はフックの stdin をソケットで渡すため `/dev/stdin` は ENXIO で
# 失敗し入力が空になる。理由の詳細は `.claude/rules/hooks.md`。
INPUT=$(cat)

deny() {
  # JSON を壊さないよう、理由文字列から " と \ を除去する
  REASON=$(printf '%s' "$1" | tr -d '"\\')
  cat <<EOF
{
  "hookSpecificOutput": {
    "hookEventName": "PreToolUse",
    "permissionDecision": "deny",
    "permissionDecisionReason": "$REASON"
  }
}
EOF
  exit 0
}

REASON_TEXT='会話履歴（トランスクリプト）の読み取りをブロックしました。コンテキストへ二重に載りキャッシュ効率が落ちます。内容の確認は Claude の外（別のターミナル）で行ってください'

# **判定できないときは通す（fail-open）。** ここはキャッシュ効率の保護で、
# 安全側のガードではない —— 止める側の損が大きい。
# ただし**黙って通さない**（AGENTS.md「隠蔽の禁止」）。Read には block-destructive が
# 掛からないので、ここが壊れても他で気づけない。通した理由を systemMessage で利用者へ出す。
warn() {
  MSG=$(printf '%s' "会話履歴の読み取りガードが判定できず、通しました（$1）" | tr -d '"\\' | tr '\n\t' '  ')
  printf '{"systemMessage": "%s"}\n' "$MSG"
  exit 0
}

command -v python3 &>/dev/null || warn "python3 が見つかりません"

HOOK_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
JUDGE="$HOOK_DIR/conversation-history-guard.py"
[ -f "$JUDGE" ] || warn "判定本体が見つかりません: $JUDGE"

ERR_FILE=$(mktemp) || warn "一時ファイルを作れません"
# **隔離モード（-I）で起動する。** PYTHONPATH に偽の `json.py` などを置かれると、
# 標準ライブラリより先に読まれて判定を外せる。隣の shell_scan.py はパスを組んで読む
VERDICT=$(printf '%s' "$INPUT" | python3 -I "$JUDGE" 2>"$ERR_FILE")
STATUS=$?
ERR=$(tail -n 1 "$ERR_FILE" | cut -c1-200)
rm -f "$ERR_FILE"
[ "$STATUS" -eq 0 ] || warn "判定本体が異常終了しました（終了コード $STATUS）: ${ERR:-出力なし}"

[ "$VERDICT" = "hit" ] && deny "$REASON_TEXT"
[ "$VERDICT" = "unparsed" ] && warn "コマンドを解析できません"

exit 0

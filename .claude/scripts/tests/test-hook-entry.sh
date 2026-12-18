#!/bin/bash
# .claude/settings.json のフック登録（command）の入口テスト
#
# **フック本体が無ければ、黙って外れずに止まる（fail-closed）こと**を見る。
# 起動ディレクトリ（ワークツリー）を別のセッションに消されると、`$CLAUDE_PROJECT_DIR` が
# 消えた場所を指したまま全フックが `/bin/sh: …: not found` になる。
# このエラーは non-blocking のため、保護フックが何も検査しないままコマンドが通り続ける。
#
# 期待する形（イベントごとに exit 2 の意味が違う）:
#   PreToolUse   … exit 2（ツールの実行を拒否する）
#   PostToolUse  … exit 2（stderr が Claude に届く）
#   SessionStart … exit 2（stderr がユーザーに見える）
#   statusLine   … exit 0 で「フック本体が無い」を表示する（ブロックの概念が無い）
#
# 逆向き（本体があれば今までどおり動く・stdin が引き継がれる）も見る。
#
#   bash .claude/scripts/tests/test-hook-entry.sh

set -u

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$SCRIPT_DIR/../../.." && pwd)
SETTINGS="$ROOT/.claude/settings.json"
GONE=$(mktemp -d)
rmdir "$GONE"                          # 「消えた起動ディレクトリ」を作る

OK=0
NG=0
FAILED=()

ok() { OK=$((OK + 1)); printf '  ok   %s\n' "$1"; }
ng() { NG=$((NG + 1)); FAILED+=("$1"); printf '  NG   %s\n' "$1"; }

# 登録された command を「イベント<TAB>command」で1行ずつ返す
commands() {
  python3 -I - "$SETTINGS" <<'PY'
import json, sys
data = json.load(open(sys.argv[1], encoding="utf-8"))
if "statusLine" in data:
    print("statusLine\t" + data["statusLine"]["command"])
for event, groups in data["hooks"].items():
    for group in groups:
        for hook in group["hooks"]:
            print(event + "\t" + hook["command"])
PY
}

printf '\n== E-1 本体が無ければ止まる（fail-closed） ==\n'
count=0
while IFS=$'\t' read -r event cmd; do
  count=$((count + 1))
  name=$(printf '%s' "$cmd" | grep -o '[a-z-]*\.sh' | head -1)
  out=$(printf '{}' | CLAUDE_PROJECT_DIR="$GONE" sh -c "$cmd" 2>"$GONE.err")
  rc=$?
  err=$(cat "$GONE.err")
  if [ "$event" = "statusLine" ]; then
    if [ "$rc" -eq 0 ] && printf '%s' "$out" | grep -q 'フック本体が無い'; then
      ok "E-1 $event $name: 表示する"
    else
      ng "E-1 $event $name: rc=$rc out=$out"
    fi
  elif [ "$rc" -eq 2 ] && printf '%s' "$err" | grep -q 'フック本体が無い'; then
    ok "E-1 $event $name: exit 2"
  else
    ng "E-1 $event $name: rc=$rc err=$err"
  fi
done < <(commands)
rm -f "$GONE.err"
# 番兵: 登録を1本も読めずに緑になる形を落とす
if [ "$count" -ge 5 ]; then ok "E-1 登録を $count 本読んだ"; else ng "E-1 登録が $count 本しか読めない"; fi

printf '\n== E-2 本体があれば今までどおり動く（stdin を引き継ぐ） ==\n'
guard=$(commands | awk -F'\t' '$1 == "PreToolUse" && /block-destructive/ { print $2; exit }')
judge() {
  printf '%s' "$1" | python3 -I -c 'import sys, json; print(json.dumps({"tool_name":"Bash","tool_input":{"command":sys.stdin.read()}}))' \
    | CLAUDE_PROJECT_DIR="$ROOT" sh -c "$guard" 2>/dev/null
}
if judge 'git branch -D main' | grep -q '"deny"'; then
  ok 'E-2 block-destructive が判定する（deny）'
else
  ng 'E-2 block-destructive が判定しない（stdin が渡っていない）'
fi
if [ -z "$(judge 'git status')" ]; then
  ok 'E-2 無害なコマンドは通す'
else
  ng 'E-2 無害なコマンドが止まった'
fi

printf '\n---------------------------------------------\n'
printf '成功: %d / 失敗: %d\n' "$OK" "$NG"
if [ "$NG" -gt 0 ]; then
  printf '\n失敗した項目:\n'
  for f in "${FAILED[@]}"; do printf '  - %s\n' "$f"; done
  exit 1
fi
printf 'すべて期待どおり\n'

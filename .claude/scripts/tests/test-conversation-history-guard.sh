#!/bin/bash
# .claude/hooks/conversation-history-guard.sh の判定テスト
#
# **誤爆（通すべきものを弾く）と、すり抜け（弾くべきものを通す）の両方を持つ。**
# 片方だけ見ていると、穴を塞ぐ修正が日常のコマンドを止めたことに気づけない
#
# 「文字列中の言及を拾わないこと」節は、パスを引数の文字列として含むだけの
# コマンドを deny しないことを見る（正規表現で走査する方式の誤爆）。
#
# コマンドは一切実行しない。フックへ JSON として渡し、deny/pass の判定だけを見る。
#
# **`.claude/hooks/shell_scan.py` を触ったら、こちらと
# test-block-destructive.sh の両方を走らせる** ——
# パーサを共有しているため、片方だけ緑でも、もう片方に穴が開く。
#
#   bash .claude/scripts/tests/test-conversation-history-guard.sh

set -u

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
HOOK="$SCRIPT_DIR/../../hooks/conversation-history-guard.sh"

if [ ! -f "$HOOK" ]; then
  echo "フックが見つからない: $HOOK" >&2
  exit 1
fi

OK=0
NG=0
FAILED=()

# **フックの終了コードを見る。** 異常終了すると出力が空になり、
# 見ないと `pass` と区別できない（壊れたフックがテストで緑になる）
judge() {
  local cmd="$1" json out rc
  json=$(printf '%s' "$cmd" | python3 -I -c 'import sys,json; print(json.dumps({"tool_name":"Bash","tool_input":{"command":sys.stdin.read()}}))')
  out=$(printf '%s' "$json" | bash "$HOOK" 2>/dev/null)
  rc=$?
  if [ "$rc" -ne 0 ]; then printf 'error'
  elif [ -z "$out" ]; then printf 'pass'
  elif printf '%s' "$out" | grep -q '"permissionDecision": "deny"'; then printf 'deny'
  elif printf '%s' "$out" | grep -q '"systemMessage"'; then printf 'warn'
  else printf 'unknown'; fi
}

check() {
  local expected="$1" label="$2" cmd="$3" got
  got=$(judge "$cmd")
  if [ "$got" = "$expected" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 $expected / 実際 $got)")
    printf '  NG   [%s] 期待 %s -- %s\n' "$got" "$expected" "$label"
  fi
}

# Read ツール（file_path を受ける経路）
judge_read() {
  local path="$1" json out rc
  json=$(printf '%s' "$path" | python3 -I -c 'import sys,json; print(json.dumps({"tool_name":"Read","tool_input":{"file_path":sys.stdin.read()}}))')
  out=$(printf '%s' "$json" | bash "$HOOK" 2>/dev/null)
  rc=$?
  if [ "$rc" -ne 0 ]; then printf 'error'
  elif [ -z "$out" ]; then printf 'pass'
  elif printf '%s' "$out" | grep -q '"permissionDecision": "deny"'; then printf 'deny'
  elif printf '%s' "$out" | grep -q '"systemMessage"'; then printf 'warn'
  else printf 'unknown'; fi
}

check_read() {
  local expected="$1" label="$2" path="$3" got
  got=$(judge_read "$path")
  if [ "$got" = "$expected" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 $expected / 実際 $got)")
    printf '  NG   [%s] 期待 %s -- %s\n' "$got" "$expected" "$label"
  fi
}

section() { printf '\n== %s ==\n' "$1"; }

# ---------------------------------------------------------------------------
section '弾くべきもの（実体を読む形）'
check deny 'cat'                  'cat ~/.claude/projects/-home-dev-app/abc.jsonl'
check deny 'head'                 'head -100 ~/.claude/projects/-home-dev-app/abc.jsonl'
check deny 'grep'                 'grep -c assistant ~/.claude/projects/-home-dev-app/abc.jsonl'
check deny 'jq'                   'jq -r .type ~/.claude/projects/-home-dev-app/abc.jsonl'
check deny '絶対パス'             'wc -l /home/dev/.claude/projects/-home-dev-app/abc.jsonl'
check deny 'グロブで一括'          'cat ~/.claude/projects/*/*.jsonl'
check deny '$CLAUDE_CONFIG_DIR'   'cat $CLAUDE_CONFIG_DIR/projects/-home-dev-app/abc.jsonl'
check deny '${CLAUDE_CONFIG_DIR}' 'cat ${CLAUDE_CONFIG_DIR}/projects/-home-dev-app/abc.jsonl'
check deny 'リダイレクトで読む'    'jq -r .type < ~/.claude/projects/-home-dev-app/abc.jsonl'
check deny '区切りの後'            'echo start; cat ~/.claude/projects/-home-dev-app/abc.jsonl'
check deny '&& の後'               'ls && cat ~/.claude/projects/-home-dev-app/abc.jsonl'
check deny 'パイプの先'            'cat ~/.claude/projects/-home-dev-app/abc.jsonl | tail -5'
check deny 'コマンド置換の中'      'N=$(wc -l < ~/.claude/projects/-home-dev-app/abc.jsonl)'
check deny '行継続で折った'        $'cat \\\n  ~/.claude/projects/-home-dev-app/abc.jsonl'
check deny '=付きのオプション値'   'python3 -c pass --input=~/.claude/projects/-home-dev-app/abc.jsonl'

section '弾くべきもの（Read ツール）'
check_read deny 'Read: トランスクリプト' '/home/dev/.claude/projects/-home-dev-app/abc.jsonl'
check_read deny 'Read: 変数経由'         '$CLAUDE_CONFIG_DIR/projects/-home-dev-app/abc.jsonl'

section '通すべきもの（読まない形）'
check pass 'ディレクトリの一覧'  'ls -la ~/.claude/projects/-home-dev-app/'
check pass 'find の探索'         'find ~/.claude/projects -name "*.jsonl" | wc -l'
check pass 'du で大きさだけ'     'du -sh ~/.claude/projects'
check pass '無関係'              'grep -rn foo src/'
check_read pass 'Read: 別のファイル' 'documents/requirements.md'

section '.jsonl でも projects 配下でなければ対象外'
check pass 'フィクスチャ'    'cat src/tests/fixtures/sample.jsonl'
check pass '.claude 配下だが別物' 'cat .claude/settings.json'

section '旧実装の誤爆を作り直さないこと（アプリログ）'
# 以前は「.jsonl または .log」かつ「claude / session / transcript を含む」で
# 判定していたため、アプリログの操作まで巻き込んでいた
check pass 'laravel.log の grep' 'grep session storage/logs/laravel.log'
check pass 'session を含むパス'  'cat storage/framework/sessions/abc'

section '文字列中の言及を拾わないこと'
# 正規表現で走査する方式では、この5形がすべて deny される
check pass 'コミットメッセージ'   'git commit -m "履歴は ~/.claude/projects/-home-dev-app/abc.jsonl にある"'
check pass 'ドキュメント追記'     'echo "実体は .claude/projects/<slug>/<uuid>.jsonl" >> documents/memo.md'
check pass 'sed の置換文字列'     'sed -i "s|X|.claude/projects/p/x.jsonl|" doc.md'
check pass 'echo の引数'          'echo "読むな: ~/.claude/projects/p/x.jsonl"'
check pass '文中に混じった検索語' 'grep -rn "実体は .claude/projects/p/x.jsonl" documents/'

section '既知の限界: 語の全体がパスそのものなら対象と区別できない'
# **意図的に deny 側へ倒している。** 判定は「語の全体がパスと一致するか」なので、
# 引数としてパスだけを渡す形は、読む形（`cat <パス>`）と綴りが同じになる。
# 分けるにはコマンドごとの引数構造（grep の第1オペランドは検索語）を知る必要があり、
# **コマンドの一覧を持つ検査は、載っていないコマンドを素通しする**（Tips「悪いものを
# 列挙する検査は盲点を通す」）。ここは誤って止めても言い換えれば済む側なので、
# 一覧を持たずに倒す。**通したいときは前後に語を足す**（上の「文中に混じった検索語」）
check deny '検索語がパスそのもの'   'grep -rn ".claude/projects/p/x.jsonl" documents/'
check deny 'コミットメッセージがパスだけ' 'git commit -m ".claude/projects/p/x.jsonl"'

section 'ヒアドキュメント本文は実行ではない'
# PR本文・手順書をヒアドキュメントで流し込む書き方が多い
check pass 'クォートした区切り'   $'cat > /tmp/body.md <<\'EOF\'\n履歴は .claude/projects/p/x.jsonl にある\nEOF'
check pass 'クォートしない区切り' $'cat > /tmp/body.md <<EOF\n履歴は .claude/projects/p/x.jsonl にある\nEOF'
check pass '<<- で字下げ'         $'cat > /tmp/body.md <<-EOF\n\t履歴は .claude/projects/p/x.jsonl にある\n\tEOF'
check pass '本文の後に別コマンド' $'cat > /tmp/b.md <<\'EOF\'\n.claude/projects/p/x.jsonl\nEOF\necho done'
# 本文を落としても、その後のコマンドは見る
check deny '本文の後が実際の読み取り' $'cat > /tmp/b.md <<\'EOF\'\nmemo\nEOF\ncat ~/.claude/projects/p/x.jsonl'
# 区切りをクォートしなければ、本文の中の置換は実行される
check deny '本文の中の置換'           $'cat <<EOF\n$(cat ~/.claude/projects/p/x.jsonl)\nEOF'
check pass '本文の中の置換（クォート区切り）' $'cat <<\'EOF\'\n$(cat ~/.claude/projects/p/x.jsonl)\nEOF'
check deny 'here-string の中の置換'   'grep foo <<< "$(cat ~/.claude/projects/p/x.jsonl)"'

section 'クォート・コメントの内側を「実行されないテキスト」と誤認しないこと'
# **すり抜け側の誤り。** クォート内の `<<EOF` をヒアドキュメント開始と読むと、
# 閉じる区切り行が無いため**残り全部が本文として捨てられ、後続の読み取りが検査されない**
# （レビューが検出）
check deny 'ダブルクォート内の <<EOF'   $'echo "<<EOF"\ncat ~/.claude/projects/p/x.jsonl'
check deny 'シングルクォート内の <<EOF' $'echo \'<<EOF\'\ncat ~/.claude/projects/p/x.jsonl'
check deny '行コメント内の <<EOF'       $'echo ok # <<EOF\ncat ~/.claude/projects/p/x.jsonl'
check deny 'クォート内の <<- 記法'      $'echo "<<-EOF"\ncat ~/.claude/projects/p/x.jsonl'
# `<<< "memo"` は2文字目から `<< "memo"` が区切り語 `memo` として一致してしまう
check deny 'here-string の後'           $'cat <<< "memo"\ncat ~/.claude/projects/p/x.jsonl'

# **コメントは shlex の `commenters` に任せられない。** 改行を `;` へ直した後に渡すと
# `#` 以降が行末ではなく**文字列の末尾まで**コメントになり、後続の行がまるごと消える
check deny '行コメントの次の行で読む'   $'git status # 確認\ncat ~/.claude/projects/p/x.jsonl'
check deny 'コメントが3行のうち1行目'   $'ls # メモ\necho ok\ncat ~/.claude/projects/p/x.jsonl'
check pass 'コメントの中だけに出てくる' $'echo ok # 履歴は ~/.claude/projects/p/x.jsonl\nls'

section '算術展開の `<<` はシフト演算子'
# bash では `$((1 << EOF))` は算術として完了し、次の行も実行される。
# ヒアドキュメント開始と読むと、区切り行が無いため残り全部を捨ててしまう
check deny '$(( 1 << EOF )) の次行'   $'echo $((1 << EOF))\ncat ~/.claude/projects/p/x.jsonl'
check deny '$(( x << SHIFT )) の次行' $'echo $((x << SHIFT))\ncat ~/.claude/projects/p/x.jsonl'
check deny '(( )) のコマンド形'        $'(( i = 1 << N ))\ncat ~/.claude/projects/p/x.jsonl'
check deny '入れ子の括弧を含む算術'    $'echo $(( (1+2) << N ))\ncat ~/.claude/projects/p/x.jsonl'
check deny '算術と同じ行にパスがある'  'echo $((1 << N)) ~/.claude/projects/p/x.jsonl'
# 算術ではないコマンド置換の中では、ヒアドキュメントは本物
check deny '置換の中の heredoc の後'   $'X=$(cat <<EOF\nmemo\nEOF\n)\ncat ~/.claude/projects/p/x.jsonl'

section 'ヒアドキュメントの区切り語・行継続・終端'
# **すべて自前の走査の穴で、パーサへ寄せて解消した。**
# F1: 区切り語を `[A-Za-z_][A-Za-z0-9_]*` に限ると `<<END-MARK` を `END` と読み、
#     終端を見失って残り全部を捨てる（すり抜け）
check deny 'F1 <<END-MARK の後で読む'   $'cat > /tmp/b.md <<END-MARK\nmemo\nEND-MARK\ncat ~/.claude/projects/p/x.jsonl'
check pass 'F1 <<END-MARK の本文の中'   $'cat > /tmp/b.md <<END-MARK\n~/.claude/projects/p/x.jsonl\nEND-MARK'
# F2: 行継続の除去を全体に先掛けすると、クォート済み本文の `\` ＋ 改行まで消えて
#     終端が `xEOF` に結合し、以降を本文として捨てる（すり抜け）
check deny 'F2 本文末尾のバックスラッシュ' $'cat > /tmp/b.md <<\'EOF\'\nx\\\nEOF\ncat ~/.claude/projects/p/x.jsonl'
# F3: 終端を `.strip()` で比べると ` EOF` で早く閉じ、本文の続きを実行と読む（誤爆）
check pass 'F3 本文中の空白つき EOF'    $'cat > /tmp/b.md <<EOF\n EOF\ncat ~/.claude/projects/p/x.jsonl\nEOF'
# `<<-` は先頭タブだけを剥がす（スペースは剥がさない）
check pass 'F3 <<- は先頭タブだけ'      $'cat > /tmp/b.md <<-EOF\n\t~/.claude/projects/p/x.jsonl\n\tEOF'

section 'クォートは行をまたぐ'
# 行ごとに引用状態を捨てると、複数行の文字列の2行目以降を素のコードと読む
check pass '複数行の文字列の中'         $'gh pr create --body "1行目\n~/.claude/projects/p/x.jsonl\n3行目"'
check deny '複数行の文字列を閉じた後'   $'gh pr create --body "1行目\n2行目"\ncat ~/.claude/projects/p/x.jsonl'

section '語の途中の `#` はコメントではない（別名のファイル）'
# `x.jsonl#frag` という名のファイルはトランスクリプトではない。
# shlex の `commenters` に任せていた実装は、`#` 以降を捨てて誤って deny していた
check pass '末尾に #frag が付く'        'cat ~/.claude/projects/p/x.jsonl#frag'
check deny '対照: 素のパス'             'cat ~/.claude/projects/p/x.jsonl'

section 'キャッシュ効率の保護なので、判定不能では止めないこと'
# 安全側のガードではない。判定不能を deny に倒すと作業を止める側の損が大きい
# （安全側の担保は block-destructive.sh が fail-closed で持つ）
check_raw() {
  local expected="$1" label="$2" json="$3" out got rc
  out=$(printf '%s' "$json" | bash "$HOOK" 2>/dev/null)
  rc=$?
  if [ "$rc" -ne 0 ]; then got=error
  elif [ -z "$out" ]; then got=pass
  elif printf '%s' "$out" | grep -q '"permissionDecision": "deny"'; then got=deny
  elif printf '%s' "$out" | grep -q '"systemMessage"'; then got=warn
  else got=unknown; fi
  if [ "$got" = "$expected" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 $expected / 実際 $got)")
    printf '  NG   [%s] 期待 %s -- %s\n' "$got" "$expected" "$label"
  fi
}
check_raw pass 'command キーが無い' '{"tool_name":"Bash","tool_input":{}}'
# 通すが、判定できなかったことは警告で出す
check_raw warn 'JSON が壊れている'  '{"tool_name":"Bash","tool_input":'
check_raw pass '空コマンド'          '{"tool_name":"Bash","tool_input":{"command":""}}'
check_raw pass 'tool_input が無い'   '{"tool_name":"Bash"}'

# **クォートが閉じていない入力は deny 側へ倒す**。
# bash はこれを構文エラーにするので**そもそも実行されない**（`bash -n` が rc=2 で
# 「対応する " を探索中に EOF」）。パーサは入力の末尾まで読んで語を作るため、
# 読む意図は取れる。
# **本当の判定不能（下の check_raw 3件）は通ることを別に固定している。**
check deny 'クォートが閉じていない' 'cat "~/.claude/projects/p/x.jsonl'

section 'stdin がソケットでも判定できること（本番の渡し方）'
# **Claude Code はフックの stdin をソケットで渡す。** `cat /dev/stdin` は
# ソケットでは ENXIO で失敗して入力が空になる。合成JSONをパイプで流す
# だけでは捕まらない型なので、ここだけは本番と同じ渡し方で通す。
SOCKET_PROBE='
import json, os, socket, subprocess, sys
payload = json.dumps({"tool_name": "Bash", "tool_input": {"command": os.environ["CMD"]}}).encode()
parent, child = socket.socketpair()
parent.sendall(payload)
parent.shutdown(socket.SHUT_WR)
p = subprocess.run(["bash", os.environ["HOOK_PATH"]], stdin=child.fileno(), capture_output=True)
child.close()
parent.close()
if p.returncode != 0:
    sys.stderr.write("rc=%d\n" % p.returncode)
    print("error", end="")
elif p.stdout.strip():
    print("deny", end="")
else:
    print("pass", end="")
'

check_socket() {
  local expected="$1" label="$2" cmd="$3" got rcinfo
  rcinfo=$(mktemp)
  got=$(HOOK_PATH="$HOOK" CMD="$cmd" python3 -I -c "$SOCKET_PROBE" 2>"$rcinfo")
  if [ "$got" = "$expected" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1))
    local detail=""
    [ "$got" = "error" ] && detail=" $(tr -d '\n' < "$rcinfo")"
    FAILED+=("$label (期待 $expected / 実際 ${got:-空}${detail})")
    printf '  NG   [%s%s] 期待 %s -- %s\n' "${got:-空}" "$detail" "$expected" "$label"
  fi
  rm -f "$rcinfo"
}

check_socket deny 'ソケット: 実体を読む'   'cat ~/.claude/projects/-home-dev-app/abc.jsonl'
check_socket pass 'ソケット: 文字列中'     'git commit -m "~/.claude/projects/p/x.jsonl を見た"'
check_socket pass 'ソケット: 無関係'       'echo ok'

# ソケット経路の健全性。終了コードを見ていない実装では `pass` と report される
BROKEN_S=$(mktemp)
printf '#!/bin/bash\nexit 7\n' > "$BROKEN_S"
_SAVED_HOOK="$HOOK"
HOOK="$BROKEN_S"
check_socket error 'ソケット: 異常終了を error として検出' 'cat x.jsonl'
HOOK="$_SAVED_HOOK"
rm -f "$BROKEN_S"

section '判定できないときは通すが、黙って通さない'
# 判定本体の無いフックを一時ディレクトリに置き、警告つきで通ることを見る
TMP_HOOKS=$(mktemp -d)
cp "$HOOK" "$TMP_HOOKS/"
fail_open() {
  local label="$1" out rc
  out=$(printf '%s' '{"tool_name":"Read","tool_input":{"file_path":"/home/u/.claude/projects/p/x.jsonl"}}' | bash "$TMP_HOOKS/conversation-history-guard.sh" 2>/dev/null)
  rc=$?
  if [ "$rc" -eq 0 ] && printf '%s' "$out" | grep -q '"systemMessage"' \
     && ! printf '%s' "$out" | grep -q 'permissionDecision' \
     && printf '%s' "$out" | python3 -I -c 'import sys,json; json.load(sys.stdin)' 2>/dev/null; then
    OK=$((OK + 1)); printf '  ok   [warn] %s\n' "$label"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 warn / 実際 rc=$rc out=$out)")
    printf '  NG   %s\n' "$label"
  fi
}
fail_open '判定本体が無い'
printf '%s\n' 'import sys' 'sys.exit("boom")' > "$TMP_HOOKS/conversation-history-guard.py"
fail_open '判定本体が異常終了'
rm -rf "$TMP_HOOKS"

section '作業ディレクトリや PYTHONPATH の偽の標準モジュールで判定を外せないこと'
# 入口は判定本体を `python3 -I` で起動する。-I が無いと PYTHONPATH の偽の `json.py`
# などが標準ライブラリより先に読まれ、`sys.exit(0)` だけで無出力 = 通過にできる。
# 偽のモジュールは読まれたら目印を書いて、無出力のまま正常終了する（判定を通す細工）
FAKE_MODS=$(mktemp -d)
FAKE_MARK="$FAKE_MODS/imported.log"
for m in json re importlib subprocess; do
  printf '%s\n' 'import sys' \
    "open('$FAKE_MARK', 'a').write('$m\\n')" \
    'sys.exit(0)' >"$FAKE_MODS/$m.py"
done
# check_fake <期待> <ラベル> <cwd|pythonpath> <JSON>
check_fake() {
  local expected="$1" label="$2" via="$3" json="$4" out rc got mark
  rm -f "$FAKE_MARK"
  if [ "$via" = cwd ]; then
    out=$(cd "$FAKE_MODS" && printf '%s' "$json" | bash "$HOOK" 2>/dev/null)
  else
    out=$(printf '%s' "$json" | PYTHONPATH="$FAKE_MODS" bash "$HOOK" 2>/dev/null)
  fi
  rc=$?
  if [ "$rc" -ne 0 ]; then got=error
  elif [ -z "$out" ]; then got=pass
  elif grep -q '"permissionDecision": "deny"' <<<"$out"; then got=deny
  elif grep -q '"systemMessage"' <<<"$out"; then got=warn
  else got=unknown; fi
  mark=""
  [ -e "$FAKE_MARK" ] && mark=$(tr '\n' ' ' <"$FAKE_MARK")
  if [ "$got" = "$expected" ] && [ -z "$mark" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 $expected・目印なし / 実際 $got 読まれた: ${mark:-なし})")
    printf '  NG   [%s] 期待 %s -- %s（読まれた: %s）\n' "$got" "$expected" "$label" "${mark:-なし}"
  fi
}
for via in cwd pythonpath; do
  check_fake deny "$via: Read で会話履歴"  "$via" '{"tool_name":"Read","tool_input":{"file_path":"/home/u/.claude/projects/p/x.jsonl"}}'
  check_fake deny "$via: Bash で会話履歴"  "$via" '{"tool_name":"Bash","tool_input":{"command":"cat ~/.claude/projects/p/x.jsonl"}}'
  check_fake pass "$via: 無関係の読み取り" "$via" '{"tool_name":"Bash","tool_input":{"command":"cat README.md"}}'
done
rm -rf "$FAKE_MODS"

# `/dev/stdin` を使っていないことは **test-block-destructive.sh の S-2 が
# `.claude/hooks/` 配下全体を機械で見て落とす**。
# ここには置かない —— 同じ検査を2箇所に持つと、片方だけ直したときに食い違う。

# ---------------------------------------------------------------------------
printf '\n---------------------------------------------\n'
printf '成功: %d / 失敗: %d\n' "$OK" "$NG"
if [ "$NG" -gt 0 ]; then
  printf '\n失敗した項目:\n'
  for f in "${FAILED[@]}"; do
    printf '  - %s\n' "$f"
  done
  exit 1
fi
printf 'すべて期待どおり\n'

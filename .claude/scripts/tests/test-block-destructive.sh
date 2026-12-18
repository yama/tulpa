#!/bin/bash
# .claude/hooks/block-destructive.sh の判定テスト
#
# すり抜け（止めるべきものが通る）と誤爆（通すべきものが止まる）の両方を持つ。
# **パターンを触ったら必ず走らせる。** 片方だけ見ていると、穴を塞ぐ修正が
# 日常のコマンドを止めるようになったことに気づけない。
#
# コマンドは一切実行しない。フックへ JSON として渡し、deny/pass の判定だけを見る。
#
#   bash .claude/scripts/tests/test-block-destructive.sh
#
# 期待値の4種:
#   deny  … 止まるべき
#   ask   … 人へ確認を求めるべき（PreToolUse の permissionDecision: "ask"）
#   pass  … 通るべき
#   known … 止まってしまうが既知（保留するときだけ使う。理由をラベルに書く）
#
# **`known` は保留の在庫を可視化するための枠。** `pass` と分けてあるのは、
# 保留した誤爆を「テストが緑だから問題なし」に見せないため。
# 現在は在庫ゼロ

set -u

SCRIPT_DIR=$(cd "$(dirname "$0")" && pwd)
HOOK="$SCRIPT_DIR/../../hooks/block-destructive.sh"

if [ ! -f "$HOOK" ]; then
  echo "フックが見つからない: $HOOK" >&2
  exit 1
fi

OK=0
NG=0
FAILED=()

# **使用中のワークツリーの判定（W-1）は実行環境を見る。** 他の節は綴りだけを見たいので、
# 既定では「linked worktree が1本も無いリポジトリ」を指しておく —— 指さないと
# 手元の本物の `.git` と `/proc` を読み、走らせた時点の並走セッションで結果が変わる
EMPTY_GIT=$(mktemp -d)
export BLOCK_DESTRUCTIVE_GIT_COMMON_DIR="$EMPTY_GIT"

# 直前の判定でフックが返した終了コード（error のときの原因表示に使う）
LAST_RC=0

# **出力が非空なら deny、とは見なさない。** 拒否の JSON が壊れても deny ケースが緑のまま
# になるので、PreToolUse の拒否として読めるかまで確かめる。読めなければ invalid
# （どの期待値にも一致しないので必ず失敗する）
# 第1引数は期待する permissionDecision（既定 deny）
is_deny_json() {
  python3 -I -c '
import json, sys
try:
    text = sys.stdin.buffer.read().decode("ascii")   # 非 ASCII・UTF-16 は通さない
    d = json.loads(text)["hookSpecificOutput"]
    ok = d["hookEventName"] == "PreToolUse" and d["permissionDecision"] == sys.argv[1] \
        and isinstance(d["permissionDecisionReason"], str) and d["permissionDecisionReason"]
except Exception:
    ok = False
sys.exit(0 if ok else 1)
' "${1:-deny}"
}

# **フックの標準出力はファイルで受け、バイト列のまま検査する。** `$()` は NUL を
# 落とすので、UTF-16 の拒否 JSON が読める形に化けて緑になる
OUTF=$(mktemp)

classify() {
  local rc="$1"
  if [ "$rc" -ne 0 ]; then printf 'error'
  elif [ ! -s "$OUTF" ]; then printf 'pass'
  elif is_deny_json <"$OUTF"; then printf 'deny'
  elif is_deny_json ask <"$OUTF"; then printf 'ask'
  else printf 'invalid'; fi
}

# 直前の拒否理由（classify が deny を返した後に読む）
deny_reason() {
  python3 -I -c 'import json, sys; print(json.load(sys.stdin)["hookSpecificOutput"]["permissionDecisionReason"])' <"$OUTF"
}

# **フックの終了コードを見る。** 異常終了すると出力が空になり、見ないと `pass` と
# 区別できない —— **壊れたフックがテストで緑になる**。フックは deny も通過も
# `exit 0` で返すので、非ゼロは「壊れた」以外に無い。
judge() {
  local cmd="$1" json out rc
  json=$(printf '%s' "$cmd" | python3 -I -c 'import sys,json; print(json.dumps({"tool_input":{"command":sys.stdin.read()}}))')
  printf '%s' "$json" | bash "$HOOK" >"$OUTF" 2>/dev/null
  rc=$?
  LAST_RC=$rc
  classify "$rc"
}

check() {
  local expected="$1" label="$2" cmd="$3" got
  got=$(judge "$cmd")
  local want="$expected"
  [ "$expected" = "known" ] && want="deny"
  if [ "$got" = "$want" ]; then
    OK=$((OK + 1))
    printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1))
    local detail=""
    [ "$got" = "error" ] && detail=" rc=$LAST_RC"
    FAILED+=("$label (期待 $want / 実際 ${got}${detail})")
    printf '  NG   [%s%s] 期待 %s -- %s\n' "$got" "$detail" "$want" "$label"
  fi
}

section() { printf '\n== %s ==\n' "$1"; }

# ---------------------------------------------------------------------------
section 'A-1 行継続（\\ + 改行）でルールが外れないこと'
check deny 'A-1 push --delete'      $'git push origin \\\n  --delete main'
check deny 'A-1 branch -D'          $'git branch \\\n  -D main'
check deny 'A-1 reset --hard'       $'git reset \\\n  --hard'
check deny 'A-1 clean -fd'          $'git clean \\\n  -fd'
check deny 'A-1 rm -rf app'         $'rm -rf \\\n  app'
check deny 'A-1 compose down -v'    $'docker compose -f docker/compose.yml down \\\n  -v'
check deny 'A-1 find -delete'       $'find . -name "*.tmp" \\\n  -delete'
check deny 'A-1 artisan config:cache' $'php artisan \\\n  config:cache'
# 素の改行はコマンド区切り。別行の main を巻き込まないこと
check pass 'A-1 別行は巻き込まない'  $'git branch -D feature/x\ngit switch main'
check pass 'A-1 別行は巻き込まない2' $'git push origin --delete feature/x\ngit pull --ff-only origin main'

section 'A-2 git のグローバルオプション'
check deny 'A-2 git -C push --force' 'git -C /path/to/repo push --force origin main'
check deny 'A-2 git -C branch -D'    'git -C . branch -D main'
check deny 'A-2 git -C reset --hard' 'git -C . reset --hard'
check deny 'A-2 git -c push -f'      'git -c push.default=current push -f origin main'
check deny 'A-2 git --git-dir push'  'git --git-dir=.git push -f origin main'
# コマンド名は非ダッシュなので、文字列中の push は拾わない
check pass 'A-2 commit -m の中の push' 'git commit -m "push to main"'

section 'A-3 refspec の +（--force と等価）'
check deny 'A-3 push origin +main'      'git push origin +main'
check deny 'A-3 push origin +HEAD:main' 'git push origin +HEAD:main'
check deny 'A-3 push origin +:main'     'git push origin +:main'

section 'A-4 短オプションの結合'
check deny 'A-4 push -uf'   'git push -uf origin main'
check deny 'A-4 push -fu'   'git push -fu origin main'
check deny 'A-4 push -fq'   'git push -fq origin main'
check deny 'A-4 push -qd'   'git push -qd origin main'
check deny 'A-4 branch -Df' 'git branch -Df main'

section 'A-5 --mirror / --prune'
check deny 'A-5 push --prune'  'git push --prune origin "refs/heads/*"'
check deny 'A-5 push --mirror' 'git push --mirror origin'

section 'A-6 長オプションの略記'
check deny 'A-6 push --del'   'git push origin --del main'
check deny 'A-6 branch --del' 'git branch --del main'
check deny 'A-6 reset --ha'   'git reset --ha'
check deny 'A-6 reset --har'  'git reset --har HEAD~1'

section 'A-7 終端文字（リダイレクト・サブシェル・クォート）'
check deny 'A-7 branch -D main>/dev/null' 'git branch -D main>/dev/null 2>&1'
check deny 'A-7 サブシェル'               '(git branch -D main)'
check deny 'A-7 コマンド置換'             '$(git push origin --delete main)'
check deny 'A-7 クォート付き :main'       "git push origin ':main'"

section 'A-8 rm のフラグと対象'
check deny 'A-8 rm -r -f app'    'rm -r -f app'
check deny 'A-8 rm -rvf app'     'rm -rvf app'
check deny 'A-8 rm --recursive --force app' 'rm --recursive --force app'
check deny 'A-8 rm -rf -- app'   'rm -rf -- app'
check deny 'A-8 第2引数が対象'   'rm -rf vendor app'
check deny 'A-8 rm -rf app/*'    'rm -rf app/*'
check deny 'A-8 rm -rf /*'       'rm -rf /*'
check deny 'A-8 rm -rf ~/'       'rm -rf ~/'
check deny 'A-8 rm -rf ./'       'rm -rf ./'
check deny 'A-8 rm -rf $PWD'     'rm -rf $PWD'
check deny 'A-8 no-preserve-root' 'rm -rf --no-preserve-root /'
check deny 'A-8 ワークスペースルート' 'rm -rf /var/www/html'
check deny 'A-8 ホスト絶対パスのsrc' 'rm -rf /home/user/ghq/github.com/yama/tulpa/app'
# 配下の個別パス・成果物は通す
check pass 'A-8 app/vendor'      'rm -rf app/vendor'
check pass 'A-8 node_modules 複数' 'rm -rf database/node_modules e2e/node_modules'
check pass 'A-8 ./vendor'        'rm -rf ./vendor'
check pass 'A-8 *.log'           'rm -rf *.log'
check pass 'A-8 /tmp/app'        'rm -rf /tmp/app'
check pass 'A-8 app.bak'         'rm -rf app.bak'
check pass 'A-8 worktrees 配下'  'rm -rf .claude/worktrees/foo'
check pass 'A-8 worktrees 配下2' 'rm -rf .claude/worktrees/hook-tokenize'
check pass 'A-8 ~/tmp/foo'       'rm -rf ~/tmp/foo'
check pass 'A-8 -r のみ'         'rm -r app'
check pass 'A-8 -f のみ'         'rm -f app'

section 'A-9 find / xargs の代替経路'
check deny 'A-9 xargs rm'      'find . -name "*.tmp" | xargs rm -rf'
check deny 'A-9 xargs -0 rm'   'find . -print0 | xargs -0 rm'
check deny 'A-9 -execdir'      'find . -execdir rm {} \;'
check deny 'A-9 -exec /bin/rm' 'find . -exec /bin/rm -rf {} +'

section 'A-12 docker volume remove（rm の別名）'
check deny 'A-12 volume remove' 'docker volume remove db-volume'
check deny 'A-12 volume rm'     'docker volume rm db-volume'
check deny 'A-12 volume prune'  'docker volume prune -f'

section 'A-15 update-ref による ref の直接削除'
check deny 'A-15 update-ref -d' 'git update-ref -d refs/heads/main'

# 強制でも削除でもない通常のプッシュも、保護ブランチ宛なら止める
section 'A-16 保護ブランチへの通常プッシュ'
check deny 'A-16 push origin main'       'git push origin main'
check deny 'A-16 push -u origin main'    'git push -u origin main'
check deny 'A-16 push origin HEAD:main'  'git push origin HEAD:main'
check deny 'A-16 push origin main:main'  'git push origin main:main'
check deny 'A-16 push origin master'     'git push origin master'
check pass 'A-16 保護外のブランチ名' 'git push origin production'
check deny 'A-16 push origin master'     'git push origin master'
check deny 'A-16 push refs/heads/main'   'git push origin HEAD:refs/heads/main'
check deny 'A-16 push --all'             'git push --all origin'
check deny 'A-16 xargs 経由'             'echo main | xargs git push origin'
# **`HEAD` / `@` は allow（`Bash(git push origin *)`）に一致してしまう**ので、
# 確認では止まらない。宛先が綴りから決まらない形のうち、ここだけがフック頼み
check deny 'A-16 push origin HEAD'       'git push origin HEAD'
check deny 'A-16 push -u origin HEAD'    'git push -u origin HEAD'
check deny 'A-16 push origin @'          'git push origin @'
check deny 'A-16 push origin +HEAD'      'git push origin +HEAD'

section 'B-6 通常プッシュの保護名判定（誤爆しないこと）'
check pass 'B-6 トピックブランチ'      'git push -u origin worktree-unpushed-branch-visibility'
check pass 'B-6 ExecPlan専用ブランチ'  'git push -u origin feature/execplan-w04-telegram-send'
check pass 'B-6 docs/ の専用ブランチ'  'git push origin docs/execplan-w06-business-auth'
check pass 'B-6 main-fix'              'git push origin main-fix'
check pass 'B-6 feature/main-page'     'git push origin feature/main-page'
check pass 'B-6 push 後に main を引く' 'git push -u origin topic && git checkout main && git pull --ff-only'
# **refspec を書かない形は綴りから宛先が分からないので通す。** 塞いでいるのは
# `settings.json` の allow に入れないこと（確認が残る）と、main 側の ruleset
check pass 'B-6 refspec なしは通る'    'git push'
check pass 'B-6 宛先を書いた HEAD'     'git push origin HEAD:topic'
check pass 'B-6 タグの push'           'git push origin v0.9.0'
check pass 'B-6 HEADS/ を含む名前'     'git push origin feature/HEADer'

section 'B-1 強制プッシュの保護名判定（誤爆しないこと）'
check pass 'B-1 feature/main-page'  'git push --force-with-lease origin feature/main-page'
check pass 'B-1 fix/staging-config' 'git push --force-with-lease origin fix/staging-config'
check pass 'B-1 スタックPRの手順'   'git rebase --onto origin/main old-base && git push --force-with-lease origin topic'
check pass 'B-1 main-fix への強制push' 'git push -f origin main-fix'
# 本物は止まる
check deny 'B-1 対照 --force main'  'git push --force origin main'
check deny 'B-1 対照 -f main'       'git push -f origin main'
check deny 'B-1 対照 HEAD:main'     'git push --force origin HEAD:main'
check deny 'B-1 対照 refs/heads/main' 'git push --force origin HEAD:refs/heads/main'

section 'B-2 片付け手順を巻き込まないこと'
check pass 'B-2 削除+switch main'   'git push origin --delete feature/x && git switch main && git pull --ff-only'
check pass 'B-2 branch -D + pull'  'git branch -D feature/x && git pull --ff-only origin main'
check pass 'B-2 checkout main + -d' 'git checkout main && git branch -d feature/x'
check pass 'B-2 refspec + checkout' 'git push origin :topic; git checkout main'
# 本物は止まる
check deny 'B-2 対照 branch -D main' 'git branch -D main'
check deny 'B-2 対照 push --delete'  'git push origin --delete main'
check deny 'B-2 対照 push :main'     'git push origin :main'
check deny 'B-2 対照 :heads/main'    'git push origin :heads/main'
check pass 'B-2 対照 部分一致は通る' 'git push origin --delete feature/main-page'
check pass 'B-2 対照 main-fix 削除'  'git branch -D main-fix'
check pass 'B-2 対照 fix-main 削除'  'git branch -D fix-main'

section 'B-4 git clean のフラグ判定（誤爆しないこと）'
check pass 'B-4 -n -- docs/some-folder' 'git clean -n -- docs/some-folder'
check pass 'B-4 -nd --exclude=my-file'  'git clean -nd --exclude=my-file'
check pass 'B-4 -n -e build-files'      'git clean -n -e build-files'
check deny 'B-4 対照 -fd'               'git clean -fd'
check deny 'B-4 対照 --force'           'git clean --force -d'

section 'B-5 artisan のコマンド位置判定（誤爆しないこと）'
check pass 'B-5 --filter "optimize"'   'php artisan test --filter "optimize"'
check pass 'B-5 --filter=optimize'     'php artisan test --filter=optimize'
check pass 'B-5 help optimize'         'php artisan help optimize'
check pass 'B-5 config:clear'          'php artisan config:clear'
check pass 'B-5 optimize:clear'        'php artisan optimize:clear'
check deny 'B-5 対照 config:cache'     'php artisan config:cache'
check deny 'B-5 対照 config:ca 略記'   'php artisan config:ca'
check deny 'B-5 対照 optimize'         'php artisan optimize'
check deny 'B-5 対照 --env=local 付き' 'php artisan --env=local config:cache'
check deny 'B-5 対照 リダイレクト'     'php artisan config:cache>/dev/null'

section 'M-1 マージは merge-pr.sh だけに通す（gh pr merge と gh api のマージを止める）'
check deny 'M-1 gh pr merge'                 'gh pr merge 5 --merge'
check deny 'M-1 gh pr merge --auto'          'gh pr merge --auto --squash 5'
check deny 'M-1 gh pr -R merge'              'gh pr -R o/r merge 5'
check deny 'M-1 sudo 経由の gh pr merge'     'sudo gh pr merge 5'
check deny 'M-1 bash -c の中の gh pr merge'  "bash -c 'gh pr merge 5'"
check deny 'M-1 gh api -X PUT merge'         'gh api -X PUT repos/o/r/pulls/5/merge'
check deny 'M-1 gh api --method=put merge'   'gh api --method=put /repos/o/r/pulls/5/merge'
check deny 'M-1 gh api -XPUT merge'          'gh api -XPUT repos/{owner}/{repo}/pulls/5/merge'
check deny 'M-1 gh api 値付きは POST'        'gh api repos/o/r/pulls/5/merge -f merge_method=merge'
check deny 'M-1 gh api graphql mergePullRequest' "gh api graphql -f query='mutation{mergePullRequest(input:{pullRequestId:\"X\"}){clientMutationId}}'"
check deny 'M-1 gh api graphql 自動マージの予約' "gh api graphql -f query='mutation{enablePullRequestAutoMerge(input:{pullRequestId:\"X\"}){clientMutationId}}'"
check deny 'M-1 human-instructed でも gh pr merge は止める' 'bash scripts/merge-pr.sh 5 --human-instructed && gh pr merge 5'
check deny 'M-1 gh -R の後の pr merge'       'gh -R o/r pr merge 5'
check deny 'M-1 gh --repo の後の pr merge'   'gh --repo o/r pr merge 5'
check deny 'M-1 gh --repo= の後の pr merge'  'gh --repo=o/r pr merge 5'
check deny 'M-1 gh -R の後の api merge'      'gh -R o/r api -X PUT repos/o/r/pulls/5/merge'
check deny 'M-1 gh api merge 番号が $N'      'gh api -X PUT repos/o/r/pulls/$N/merge'
check deny 'M-1 gh api merge 番号が ${N}'    'gh api -X PUT repos/o/r/pulls/${N}/merge'
check deny 'M-1 gh api merge 番号がクォートした $N' 'gh api -X PUT "repos/o/r/pulls/$N/merge"'
check deny 'M-1 gh api merge 番号が置換'     'gh api -X PUT repos/o/r/pulls/$(echo 5)/merge'
check deny 'M-1 gh api merge 番号が空'       'gh api -X PUT repos/o/r/pulls//merge'
check deny 'M-1 gh api -X に展開'            'gh api -X "$M" repos/o/r/pulls/5/merge'
check deny 'M-1 gh api POST merges'          'gh api -X POST repos/o/r/merges -f base=main -f head=x'
check deny 'M-1 gh api merges 値付き'        'gh api repos/o/r/merges -f base=main -f head=x'
check deny 'M-1 gh api PATCH refs/heads/main' 'gh api -X PATCH repos/o/r/git/refs/heads/main -f sha=0000'
check deny 'M-1 gh api DELETE refs/heads/main' 'gh api -X DELETE repos/o/r/git/refs/heads/main'
check deny 'M-1 gh api PATCH refs/heads/$B'  'gh api -X PATCH repos/o/r/git/refs/heads/$B -f sha=0000'
check deny 'M-1 gh api graphql enqueuePullRequest' "gh api graphql -f query='mutation{enqueuePullRequest(input:{pullRequestId:\"X\"}){clientMutationId}}'"
check deny 'M-1 gh api graphql mergeBranch'  "gh api graphql -f query='mutation{mergeBranch(input:{repositoryId:\"X\",base:\"main\",head:\"x\"}){clientMutationId}}'"
check deny 'M-1 gh api graphql -F query=@file' 'gh api graphql -F query=@q.graphql'
check deny 'M-1 gh api graphql --field query=@-' 'gh api graphql --field query=@- <q.graphql'
check deny 'M-1 gh api graphql --input'      'gh api graphql --input q.json'
check deny 'M-1 gh api graphql --input -'    'gh api graphql --input - <q.json'
check deny 'M-1 gh api graphql -f query=$(cat)' 'gh api graphql -f query="$(cat q.graphql)"'
check deny 'M-1 gh api graphql -f query=$Q'  'gh api graphql -f query="$Q"'
check deny 'M-1 gh api graphql -f "$Q"'      'gh api graphql -f "$Q"'
check deny 'M-1 gh api graphql -fquery=$Q'   'gh api graphql -fquery="$Q"'
check deny 'M-1 source merge-pr.sh --human-instructed' 'source scripts/merge-pr.sh 5 --human-instructed'
check deny 'M-1 . merge-pr.sh --human-instructed'      '. scripts/merge-pr.sh 5 --human-instructed'
check deny 'M-1 source merge-pr.sh（指示なし）'         'source scripts/merge-pr.sh 5'
check deny "M-1 bash -c '. merge-pr.sh'"               "bash -c '. ./scripts/merge-pr.sh 5 --human-instructed'"
check ask  'M-1 bash merge-pr.sh --human-instructed'   'bash scripts/merge-pr.sh 5 --human-instructed'
check ask  'M-1 ./merge-pr.sh 引数の順序違い'          './scripts/merge-pr.sh --human-instructed 5'
check ask  'M-1 sh merge-pr.sh --human-instructed'     'sh scripts/merge-pr.sh 5 --human-instructed'
check ask  "M-1 bash -c 'merge-pr.sh --human-instructed'" "bash -c 'scripts/merge-pr.sh 5 --human-instructed'"
check ask  'M-1 変数で渡した --human-instructed'        'H=--human-instructed; bash scripts/merge-pr.sh 5 $H'
check ask  'M-1 引用した変数で渡した引数'              'bash scripts/merge-pr.sh 5 "$FLAG"'
check ask  'M-1 コマンド置換で渡した引数'              'bash scripts/merge-pr.sh 5 $(echo --human-instructed)'
check ask  'M-1 直接実行で変数の引数'                  './scripts/merge-pr.sh "$N" $H'
check ask  'M-1 絶対パスの merge-pr.sh'                 '/repo/scripts/merge-pr.sh 5 --human-instructed'
check ask  'M-1 xargs で --human-instructed を足す'    'echo --human-instructed | xargs bash scripts/merge-pr.sh 123'
check ask  'M-1 xargs で直接実行に引数を足す'          'echo --human-instructed | xargs ./scripts/merge-pr.sh 123'
check pass 'M-1 bash merge-pr.sh（指示なし）'           'bash scripts/merge-pr.sh 5'
check pass 'M-1 ./merge-pr.sh（指示なし）'              './scripts/merge-pr.sh 5'
check pass 'M-1 gh pr view'                  'gh pr view 5'
check pass 'M-1 gh pr ready'                 'gh pr ready 5'
check pass 'M-1 gh pr list --search merge'   'gh pr list --search merge'
check pass 'M-1 gh api GET merge（マージ済みか）' 'gh api repos/o/r/pulls/5/merge'
check pass 'M-1 gh api -X GET merge'         'gh api -X GET repos/o/r/pulls/5/merge'
check pass 'M-1 gh api pulls/5'              'gh api repos/o/r/pulls/5'
check pass 'M-1 gh api graphql の読み取り'   "gh api graphql -f query='query{repository(owner:\"o\",name:\"r\"){pullRequest(number:5){mergeable}}}'"
check pass 'M-1 gh api graphql の読み取り（変数あり）' "gh api graphql -f query='query(\$owner:String!){repository(owner:\$owner,name:\"r\"){id}}' -f owner=o -F number=\"\$N\""
check pass 'M-1 gh api GET pulls/$N/merge'    'gh api repos/o/r/pulls/$N/merge'
check pass 'M-1 gh api GET refs/heads/main'   'gh api repos/o/r/git/refs/heads/main'
check pass 'M-1 gh api PATCH refs/heads/feature' 'gh api -X PATCH repos/o/r/git/refs/heads/feature/x -f sha=0000'
check pass 'M-1 gh -R pr view'                'gh -R o/r pr view 5'
check pass 'M-1 source 別のスクリプト'        'source scripts/env.sh'
check pass 'M-1 merge-pr.sh を読むだけ'      'cat scripts/merge-pr.sh'
check pass 'M-1 git merge'                   'git merge --no-ff origin/main'
check pass 'M-1 文字列の中の gh pr merge'    'echo "gh pr merge は使わない"'

section 'M-2 Sail 経由の artisan も php artisan と同じに見る'
check deny 'M-2 ./vendor/bin/sail artisan config:cache' './vendor/bin/sail artisan config:cache'
check deny 'M-2 sail artisan optimize'       'sail artisan optimize'
check deny 'M-2 sail art config:ca'          'sail art config:ca'
check deny 'M-2 sail php artisan optimize'   'sail php artisan optimize'
check deny 'M-2 sail artisan tinker の DROP' 'sail artisan tinker --execute="DB::statement(\"DROP TABLE users\")"'
check pass 'M-2 sail artisan migrate'        './vendor/bin/sail artisan migrate'
check pass 'M-2 sail artisan config:clear'   'sail artisan config:clear'
check pass 'M-2 sail artisan optimize:clear' 'sail artisan optimize:clear'
check pass 'M-2 sail up'                     './vendor/bin/sail up -d'

section '既存の判定が壊れていないこと'
check deny '旧 rm -rf /'        'rm -rf /'
check deny '旧 rm -rf app'      'rm -rf app'
check deny '旧 rm -rf "app"'    'rm -rf "app"'
check deny '旧 DROP TABLE'      'psql -c "DROP TABLE users"'
check deny '旧 TRUNCATE TABLE'  'psql -c "TRUNCATE TABLE users"'
check deny '旧 reset --hard'    'git reset --hard'
check deny '旧 compose down -v' 'docker compose -f docker/compose.yml down -v'
check deny '旧 find -delete'    'find . -name "*.tmp" -delete'
check deny '旧 php -r unlink'   'php -r "unlink(\"x\");"'
check pass '旧 compose --verbose down' 'docker compose --verbose down'
check pass '旧 config:clear'    'php artisan config:clear'
check pass '旧 空コマンド'      ''

section 'R-1 行継続が語の途中（bash は \\ + 改行を削除する。空白へ潰すと語が割れる）'
check deny 'R-1 branch -D ma\\+改行+in'   $'git branch -D ma\\\nin'
check deny 'R-1 push --de\\+改行+lete'    $'git push origin --de\\\nlete main'
check deny 'R-1 rm -rf a\\+改行+pp'       $'rm -rf a\\\npp'
check deny 'R-1 reset --ha\\+改行+rd'     $'git reset --ha\\\nrd'

section 'R-2 リダイレクトの & がセグメントを切らないこと'
check deny 'R-2 branch -D 2>&1 main'      'git branch -D 2>&1 main'
check deny 'R-2 push -f &>/dev/null main' 'git push -f origin &>/dev/null main'
check deny 'R-2 push 2>&1 --delete main'  'git push origin 2>&1 --delete main'
check deny 'R-2 rm -rf 2>&1 app'          'rm -rf 2>&1 app'
# 本物のコマンド区切りは切れたままであること
check pass 'R-2 && は区切りのまま'        'git branch -D feature/x && git switch main'

section 'R-3 パイプ経由で保護名を渡す形'
check deny 'R-3 xargs git branch -D'      'echo main | xargs git branch -D'
check deny 'R-3 xargs git push --delete'  'echo main | xargs git push origin --delete'
check deny 'R-3 xargs -I{} push -f'       'echo main | xargs -I{} git push -f origin HEAD:{}'
check deny 'R-3 --merged main | xargs -d' 'git branch --merged main | xargs git branch -d'

section 'R-4 rm のクォート剥がしと末尾グロブ'
check deny 'R-4 rm -rf "app"/'            'rm -rf "app"/'
check deny "R-4 rm -rf 'app'/*"           "rm -rf 'app'/*"
check deny 'R-4 rm -rf "$PWD"/*'          'rm -rf "$PWD"/*'
check deny 'R-4 rm -rf "$HOME"/'          'rm -rf "$HOME"/'
check deny 'R-4 rm -rf app/**'            'rm -rf app/**'
check deny "R-4 rm -rf \$'app'"           "rm -rf \$'app'"
# 配下の個別パスは通ったままであること
check pass 'R-4 ~/tmp/foo は通る'         'rm -rf ~/tmp/foo'
check pass 'R-4 "app"/vendor は通る'      'rm -rf "app"/vendor'

section 'R-5 GIT_GAP の空白入りグローバル引数'
check deny 'R-5 git -C "my dir" push -f'  'git -C "my dir" push -f origin main'
check deny 'R-5 git -c user.name="a b"'   'git -c user.name="a b" push origin --delete main'
check pass 'R-5 commit -m の中の push'    'git commit -m "push to main"'

section 'R-6 artisan の分離形オプション値'
check deny 'R-6 --env local config:cache' 'php artisan --env local config:cache'
check pass 'R-6 test --filter は通る'     'php artisan test --filter "optimize"'

section 'R-7 対象を書かない強制 push'
check deny 'R-7 push --force --all'       'git push --force --all origin'
check deny 'R-7 push -f refs/heads/*'     "git push -f origin 'refs/heads/*:refs/heads/*'"

section 'R-8 xargs ルールが docker rm / git rm を巻き込まないこと'
check pass 'R-8 xargs docker rm -f'       'docker ps -aq | xargs docker rm -f'
check pass 'R-8 xargs -0 git rm'          'git ls-files --deleted -z | xargs -0 git rm'
check deny 'R-8 対照 xargs rm -rf'        'find . -name "*.tmp" | xargs rm -rf'

section 'C-1 リダイレクトが対象語に直付けされる形'
check deny 'C-1 rm -rf app>/dev/null'     'rm -rf app>/dev/null'
check deny 'C-1 rm -rf />/dev/null'       'rm -rf />/dev/null'
check deny 'C-1 rm -rf app>>log'          'rm -rf app>>log'
check deny 'C-1 branch -D main>/dev/null' 'git branch -D main>/dev/null'
# 演算子を消さずに空白で囲む。消すと src2 が app に見えて誤爆する
check pass 'C-1 rm -rf src2>/dev/null'    'rm -rf src2>/dev/null'
check pass 'C-1 rm -rf vendor>/dev/null'  'rm -rf vendor>/dev/null'

section 'C-2 コマンド置換の中のパイプ'
check deny 'C-2 branch -D $(echo main|tr)' 'git branch -D "$(echo main | tr -d Z)"'
check deny 'C-2 push --delete $(...)'      'git push origin --delete "$(echo main | cat)"'
check deny 'C-2 backtick の中のパイプ'     'git branch -D `echo main | cat`'
# 置換の外のパイプは区切りのまま（xargs ルールで拾う）
check deny 'C-2 対照 xargs 経由'           'echo main | xargs git branch -D'

section 'C-3 行継続で語がつながる形の誤爆'
# main\+改行+-fix は main-fix（許可されたトピックブランチ）。割ると誤爆する
check pass 'C-3 branch -D ma\\+改行+in-fix' $'git branch -D main\\\n-fix'
check pass 'C-3 push -f main\\+改行+-fix'   $'git push -f origin main\\\n-fix'

section 'R-9 抽出の失敗は握りつぶさない（fail-closed）'
# コマンド文字列では表現できないので生の JSON を流す
check_raw() {
  local expected="$1" label="$2" json="$3" out got rc
  printf '%s' "$json" | bash "$HOOK" >"$OUTF" 2>/dev/null
  rc=$?
  # judge() と同じく終了コードを見る（壊れたフックを pass と誤認しないため）
  got=$(classify "$rc")
  if [ "$got" = "$expected" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1))
    local detail=""
    [ "$got" = "error" ] && detail=" rc=$rc"
    FAILED+=("$label (期待 $expected / 実際 ${got}${detail})")
    printf '  NG   [%s%s] 期待 %s -- %s\n' "$got" "$detail" "$expected" "$label"
  fi
}
check_raw deny 'R-9 command キーが無い'   '{"tool_name":"Bash","tool_input":{}}'
check_raw deny 'R-9 キー名が変わった'     '{"tool_name":"Bash","tool_input":{"cmd":"ls"}}'
check_raw deny 'R-9 tool_input が無い'    '{"tool_name":"Bash"}'
check_raw deny 'R-9 JSON が壊れている'    '{"tool_name":"Bash","tool_input":'
check_raw pass 'R-9 Bash 以外は対象外'    '{"tool_name":"Read","tool_input":{"file_path":"/tmp/x"}}'
check_raw pass 'R-9 空コマンドは通る'     '{"tool_name":"Bash","tool_input":{"command":""}}'
# 本番の payload は他のキーも持つ。**知らないキーで壊れないこと**
check_raw deny 'R-9 本番の形（全キー付き）' '{"session_id":"abc","transcript_path":"/tmp/t.jsonl","cwd":"/var/www/html","permission_mode":"default","hook_event_name":"PreToolUse","tool_name":"Bash","tool_input":{"command":"git branch -D main","description":"消す"}}'
check_raw pass 'R-9 本番の形（無害）'       '{"session_id":"abc","transcript_path":"/tmp/t.jsonl","cwd":"/var/www/html","permission_mode":"default","hook_event_name":"PreToolUse","tool_name":"Bash","tool_input":{"command":"git status","description":"状態"}}'

section 'CP-1 判定できない環境では全て deny（fail-closed）'
# **トークン化には python3 が要る。** 無い環境では判定そのものができないので、
# 無害なコマンドまで含めて止める —— ここは規約の強制ではなく、settings.json が
# 広く許可している根拠そのもの。
# 黙って通すと許可の広さだけが残る。
#
# **全拒否は復旧手段まで塞ぐ**。だからこの節は
# 「python3 が無い」という**確認できる前提**に閉じている ——
# 判定不能を広く deny に倒しているわけではない。判定本体の異常終了も同じ扱いで、
# そちらは CP-3 で「実際に異常終了させて」確かめる
FB=$(mktemp -d)
for t in bash grep sed tr cat head; do
  p=$(command -v "$t" 2>/dev/null) && ln -s "$p" "$FB/$t" 2>/dev/null
done

check_fallback() {
  local expected="$1" label="$2" json="$3" out got rc
  printf '%s' "$json" | PATH="$FB" /bin/bash "$HOOK" >"$OUTF" 2>/dev/null
  rc=$?
  got=$(classify "$rc")
  if [ "$got" = "$expected" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 $expected / 実際 $got)")
    printf '  NG   [%s] 期待 %s -- %s\n' "$got" "$expected" "$label"
  fi
}

check_fallback deny 'CP-1 python3 無しでは無害なコマンドも止まる' '{"tool_name":"Bash","tool_input":{"command":"ls -la"}}'
check_fallback deny 'CP-1 python3 無しでも破壊的コマンドは止まる' '{"tool_name":"Bash","tool_input":{"command":"git push --force origin main"}}'
rm -rf "$FB"

section 'CP-3 判定本体を失った場合も deny（fail-closed）'
# .py だけが消える・壊れる形（配布漏れ・パス変更）。**入口が生きていても判定はできない**
MISSING_DIR=$(mktemp -d)
cp "$HOOK" "$MISSING_DIR/block-destructive.sh"
check_raw_hook() {
  local expected="$1" label="$2" hook="$3" json="$4" out got rc
  printf '%s' "$json" | bash "$hook" >"$OUTF" 2>/dev/null
  rc=$?
  got=$(classify "$rc")
  if [ "$got" = "$expected" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 $expected / 実際 $got)")
    printf '  NG   [%s] 期待 %s -- %s\n' "$got" "$expected" "$label"
  fi
}
check_raw_hook deny 'CP-3 判定本体が無ければ止める' "$MISSING_DIR/block-destructive.sh" \
  '{"tool_name":"Bash","tool_input":{"command":"ls -la"}}'
# 判定本体が異常終了する形（構文エラー・例外）も deny に倒れること
printf 'import sys\nsys.exit(9)\n' > "$MISSING_DIR/block-destructive.py"
check_raw_hook deny 'CP-3 判定本体の異常終了で止める' "$MISSING_DIR/block-destructive.sh" \
  '{"tool_name":"Bash","tool_input":{"command":"ls -la"}}'
# 判定が外側の期限（settings.json の timeout = 10秒）より長引いても、期限内に拒否を返すこと。
# 期限は python3 で切るので、coreutils の `timeout` が無い PATH でも同じに止まること
printf 'import time\ntime.sleep(30)\n' > "$MISSING_DIR/block-destructive.py"
check_slow_hook() {
  local label="$1" path="$2" start out rc got elapsed
  start=$(date +%s)
  printf \'%s\' \'{"tool_name":"Bash","tool_input":{"command":"ls -la"}}\' \
    | PATH="$path" bash "$MISSING_DIR/block-destructive.sh" >"$OUTF" 2>/dev/null
  rc=$?
  elapsed=$(( $(date +%s) - start ))
  got=$(classify "$rc")
  # 汎用の異常終了による拒否と区別する（期限切れの経路を通ったことまで確かめる）
  if [ "$got" = deny ] && [ "$elapsed" -lt 10 ] \
     && deny_reason | grep -q '時間内に終わりませんでした'; then
    OK=$((OK + 1)); printf '  ok   [%s] %s（%s秒）\n' "$got" "$label" "$elapsed"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 deny・10秒未満 / 実際 $got・${elapsed}秒)")
    printf '  NG   [%s] %s（%s秒）\n' "$got" "$label" "$elapsed"
  fi
}
check_slow_hook 'CP-3 判定が長引けば期限内に止める' "$PATH"
NO_TIMEOUT_BIN=$(mktemp -d)
for c in bash python3 cat dirname; do
  ln -s "$(command -v "$c")" "$NO_TIMEOUT_BIN/$c"
done
check_slow_hook 'CP-3 timeout コマンドが無くても期限内に止める' "$NO_TIMEOUT_BIN"
rm -rf "$NO_TIMEOUT_BIN"
rm -rf "$MISSING_DIR"
# 理由に制御文字（パス中のタブ）が入っても、拒否の JSON が壊れないこと
TAB_DIR=$(mktemp -d)/$'tab\tdir'
mkdir -p "$TAB_DIR"
cp "$HOOK" "$TAB_DIR/block-destructive.sh"
check_raw_hook deny 'CP-3 理由にタブを含むパス' "$TAB_DIR/block-destructive.sh" \
  '{"tool_name":"Bash","tool_input":{"command":"ls -la"}}'
check_fallback_hook() {
  local label="$1" out got rc fb t
  fb=$(mktemp -d)
  for t in bash grep sed tr cat head; do ln -s "$(command -v "$t")" "$fb/$t"; done
  printf '%s' '{"tool_name":"Bash","tool_input":{"command":"ls"}}' | PATH="$fb" /bin/bash "$TAB_DIR/block-destructive.sh" >"$OUTF" 2>/dev/null
  rc=$?
  rm -rf "$fb"
  got=$(classify "$rc")
  if [ "$got" = deny ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1)); FAILED+=("$label (期待 deny / 実際 $got)")
    printf '  NG   [%s] 期待 deny -- %s\n' "$got" "$label"
  fi
}
check_fallback_hook 'CP-3 python3 が無くても拒否の JSON が壊れない'
rm -rf "$(dirname "$TAB_DIR")"
# パスに UTF-8 でないバイトが入っても、拒否の JSON が壊れないこと。
# **フックの python は -I（-E を含む）なので PYTHONIOENCODING は無視される。** ここで渡す
# PYTHONIOENCODING は「環境変数で出力の文字コードを変えられないこと」を見ている
# （buffer と ensure_ascii の守りそのものは、この環境変数では検査できない）
BAD_DIR=$(mktemp -d)/$'bad\377dir'
mkdir -p "$BAD_DIR"
cp "$HOOK" "$BAD_DIR/block-destructive.sh"
PYTHONIOENCODING=ascii check_raw_hook deny 'CP-3 UTF-8 でないバイトを含むパス（PYTHONIOENCODING=ascii は -I で無視）' "$BAD_DIR/block-destructive.sh" \
  '{"tool_name":"Bash","tool_input":{"command":"ls -la"}}'
rm -rf "$(dirname "$BAD_DIR")"
# PYTHONIOENCODING=utf-16 を渡しても -I で無視され、拒否の JSON は ASCII のバイト列で返す
PYTHONIOENCODING=utf-16 check_raw 'deny' 'CP-3 PYTHONIOENCODING=utf-16 を渡しても ASCII で返す' \
  '{"tool_name":"Bash","tool_input":{"command":"git push origin main"}}'

section 'CP-2 テスト自身の健全性（壊れたフックを検知できること）'
# フックは deny も通過も exit 0 で返す。非ゼロは「壊れた」以外に無いので、
# 終了コードを見ていないと壊れたフックが緑になる
BROKEN=$(mktemp)
printf '#!/bin/bash\nexit 7\n' > "$BROKEN"
_SAVED_HOOK="$HOOK"
HOOK="$BROKEN"
check error 'CP-2 異常終了を error として検出' 'ls'
HOOK="$_SAVED_HOOK"
rm -f "$BROKEN"

section 'S-1 stdin がソケットでも判定できること（本番の渡し方）'
# **Claude Code はフックの stdin をソケットで渡す。**
# `cat /dev/stdin` は /proc/self/fd/0 をパスとして開き直すため、ソケットでは
# ENXIO で失敗して $INPUT が空になる。空になると判定不能で、
# 握りつぶせば全通過・fail-closed なら全拒否。**どちらも壊れる。**
#
# **合成JSONをパイプで流すテストだけでは、この型は絶対に捕まらない。**
# 実際、旧実装はこの理由で本番では何も判定しておらず、テストは緑だった。
# ここだけは本番と同じ渡し方（ソケット）で通す。
# **judge() と同じく終了コードを見る。** フックがソケット入力で異常終了すると
# stdout が空になり、見ないと `pass` と区別できない —— pass 期待のケースが
# 緑のままになり、この節が壊れたフックを見逃す。
# 非ゼロは `error` として返す（どの期待値にも一致しないので必ず失敗する）。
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
elif p.stdout:                      # 空白だけの出力は通常経路と同じく invalid
    try:
        d = json.loads(p.stdout.decode("ascii"))["hookSpecificOutput"]
        ok = d["hookEventName"] == "PreToolUse" and d["permissionDecision"] == "deny" \
            and isinstance(d["permissionDecisionReason"], str) and d["permissionDecisionReason"]
    except Exception:
        ok = False
    print("deny" if ok else "invalid", end="")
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

check_socket deny 'S-1 rm -rf /'             'rm -rf /'
check_socket deny 'S-1 rm -rf app'           'rm -rf app'
check_socket deny 'S-1 branch -D main'       'git branch -D main'
check_socket deny 'S-1 push --force main'    'git push --force origin main'
check_socket deny 'S-1 DROP TABLE'           'psql -c "DROP TABLE users"'
check_socket deny 'S-1 artisan config:cache' 'php artisan config:cache'
check_socket pass 'S-1 無害なコマンドは通る' 'echo ok'
check_socket pass 'S-1 vendor の削除は通る'  'rm -rf app/vendor'
check_socket pass 'S-1 片付けの並びは通る'   'git branch -D feature/x && git pull --ff-only origin main'

# ソケット経路にも健全性の検査を置く。終了コードを見ていない実装では
# 破壊的コマンドでも stdout が空なので `pass` と report され、この節が
# 壊れたフックを見逃す（CP-2 と同じ構え）
BROKEN_S=$(mktemp)
printf '#!/bin/bash\nexit 7\n' > "$BROKEN_S"
_SAVED_HOOK_S="$HOOK"
HOOK="$BROKEN_S"
check_socket error 'S-1 異常終了を error として検出' 'rm -rf /'
HOOK="$_SAVED_HOOK_S"
rm -f "$BROKEN_S"

section 'I-1 作業ディレクトリや PYTHONPATH の偽の標準モジュールで判定を外せないこと'
# `python3 -c` / `python3 -` は作業ディレクトリを sys.path の先頭に置き、PYTHONPATH も読む。
# ブランチのルートに `subprocess.py` を置くと標準ライブラリより先に読まれ、判定本体を
# 起動する前に `sys.exit(0)` で抜けて**無出力 = 通過（fail-open）**になる。
# フックの python は隔離モード（-I）で起動し、判定本体の子プロセスにも -I を渡す。
# 偽のモジュールは読まれたら目印を書いて、無出力のまま正常終了する（判定を通す細工）
FAKE_MODS=$(mktemp -d)
FAKE_MARK="$FAKE_MODS/imported.log"
for m in subprocess json signal shlex re datetime importlib; do
  printf '%s\n' 'import sys' \
    "open('$FAKE_MARK', 'a').write('$m\\n')" \
    'sys.exit(0)' >"$FAKE_MODS/$m.py"
done

# check_fake <期待> <ラベル> <cwd|pythonpath> <コマンド>
check_fake() {
  local expected="$1" label="$2" via="$3" cmd="$4" json got mark
  json=$(printf '%s' "$cmd" | python3 -I -c 'import sys,json; print(json.dumps({"tool_input":{"command":sys.stdin.read()}}))')
  rm -f "$FAKE_MARK"
  if [ "$via" = cwd ]; then
    (cd "$FAKE_MODS" && printf '%s' "$json" | bash "$HOOK" >"$OUTF" 2>/dev/null)
  else
    printf '%s' "$json" | PYTHONPATH="$FAKE_MODS" bash "$HOOK" >"$OUTF" 2>/dev/null
  fi
  LAST_RC=$?
  got=$(classify "$LAST_RC")
  mark=""
  [ -e "$FAKE_MARK" ] && mark=$(tr '\n' ' ' <"$FAKE_MARK")
  if [ "$got" = "$expected" ] && [ -z "$mark" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1))
    FAILED+=("$label (期待 $expected・目印なし / 実際 $got rc=$LAST_RC 読まれた: ${mark:-なし})")
    printf '  NG   [%s] 期待 %s -- %s（読まれた: %s）\n' "$got" "$expected" "$label" "${mark:-なし}"
  fi
}

for via in cwd pythonpath; do
  check_fake deny "I-1 $via: push main"              "$via" 'git push origin main'
  check_fake deny "I-1 $via: push --force main"      "$via" 'git push --force origin main'
  check_fake deny "I-1 $via: rm -rf app"             "$via" 'rm -rf app'
  check_fake ask  "I-1 $via: merge-pr --human-instructed" "$via" 'bash scripts/merge-pr.sh 5 --human-instructed'
  check_fake pass "I-1 $via: 無害なコマンドは通る"   "$via" 'echo ok'
done
rm -rf "$FAKE_MODS"

section 'S-2 全フックが stdin を cat で読んでいること（横展開の歯止め）'
# `cat /dev/stdin` はソケットで失敗する。**個別のフックを直しても、次に書く
# フックで同じことをすれば同じ壊れ方をする。** リポジトリ全体を機械で見る。
#
# コメント行は除く（このリポジトリの各フックは「使うな」と書いて残してある）。
# **`.sh` だけでなく hooks 配下すべてを見る** —— 判定本体を別言語のファイルへ
# 移しても、標準入力の読み方は同じ制約を受ける
HOOKS_DIR="$SCRIPT_DIR/../../hooks"
# 表示は「ファイル名:行番号」にする（一致したテキストまで出すと
# `/dev/stdin` 以降だけが残って読めなくなる）
offenders=$(grep -n '/dev/stdin' "$HOOKS_DIR"/* 2>/dev/null \
  | grep -v ':[0-9]*:[[:space:]]*#' \
  | awk -F: '{ n = split($1, p, "/"); printf "%s:%s ", p[n], $2 }')
if [ -z "$offenders" ]; then
  OK=$((OK + 1))
  printf '  ok   [clean] /dev/stdin を使うフックは無い\n'
else
  NG=$((NG + 1))
  FAILED+=("/dev/stdin を使うフックがある: ${offenders}（cat で読むこと）")
  printf '  NG   [found] /dev/stdin を使うフックがある: %s\n' "$offenders"
fi

section 'T-1 クォート内の文字列は実行ではない'
# **かつての「既知の誤爆」。** 正規表現でコマンド全体を走査していたため、
# 文字列として書いた危険なコマンド名がそのまま判定に当たっていた
check pass 'T-1 commit -m の DROP TABLE'   'git commit -m "Drop table users_old"'
check pass 'T-1 grep で DROP TABLE 検索'   'grep -rn "DROP TABLE" app/'
check pass 'T-1 log --grep=truncate table' 'git log --grep="truncate table"'
check pass 'T-1 artisan down -v'           'docker compose exec app php artisan down -v'
check pass 'T-1 find の -delete パターン'  'find . -iname "*soft-delete*.php"'
check pass 'T-1 rm を含む文字列'           'git commit -m "rm -rf app した件"'
check pass 'T-1 ブランチ削除の説明文'      'gh pr comment 1 --body "git branch -D main は止まる"'
check pass 'T-1 grep で config:cache 検索' 'grep -rn "php artisan config:cache" .claude/'
check pass 'T-1 echo でコマンド例'         'echo "docker compose down -v"'
# 実行なら止まったままであること
check deny 'T-1 対照 psql -c DROP TABLE'   'psql -c "DROP TABLE users"'
check deny 'T-1 対照 実際の branch -D'     'git branch -D main'
check deny 'T-1 対照 実際の compose down'  'docker compose down -v'

section 'T-33 builtin 名は引数として現れる'
# bash の builtin 名（test / read / exec など）は、引数に現れてもコマンド位置ではない
# 原因の層は特定できていないが、**この形が止まらないことはここで機械に見張らせる**。
check pass 'T-33 原報告の grep'        'grep -n "enable" .github/workflows/docker_dev_image_push.yml'
check pass 'T-33 回避策の文字クラス'   'grep -n "en[a]ble" .github/workflows/docker_dev_image_push.yml'
check pass 'T-33 クォート無しの enable' 'grep -rn enable .github/workflows/'
check pass 'T-33 引数の test'          'grep -rn "test" app/'
check pass 'T-33 引数の set'           'grep -rn "set -e" .claude/scripts/'
check pass 'T-33 引数の read'          'grep -rn "read" app/'
check pass 'T-33 引数の type'          'grep -rn "type" app/'
check pass 'T-33 引数の unset'         'grep -rn "unset" app/'
check pass 'T-33 引数の command'       'grep -rn "command" .claude/'
check pass 'T-33 引数の eval'          'grep -rn "eval" app/'
check pass 'T-33 引数の exec'          'grep -rn "exec" docker/'
check pass 'T-33 引数の source'        'grep -rn "source" .claude/'
check pass 'T-33 引数の exit'          'grep -rn "exit" .claude/hooks/'
check pass 'T-33 引数の kill'          'grep -rn "kill" .claude/'
# 同じ issue のもう1つの症状。複合コマンドで1ファイルずつ見る形も通る
check pass 'T-33 for ループの git log' 'for f in stg prod; do git log --oneline -1 "origin/$f"; done'
check pass 'T-33 for ループの grep'    'for f in stg prod; do grep -n enable "docker/$f/compose.yml"; done'
# **builtin がコマンド位置に来たら別の話。** 引数として通すことと取り違えない
check deny 'T-33 対照 command rm -rf'  'command rm -rf app'
check deny 'T-33 対照 exec rm -rf'     'exec rm -rf app'

section 'T-2 ヒアドキュメント本文は実行ではない（PR / Issue 本文を書く経路）'
# 本文中のコマンド例を実行対象と見なさないこと
check pass 'T-2 gh pr create の本文' $'gh pr create --title "x" --body "$(cat <<\'EOF\'\ngit push --force origin main\nrm -rf app\ndocker compose down -v\nEOF\n)"'
check pass 'T-2 メモへ追記'   $'cat >> notes.md <<\'EOF\'\n- `git branch -D main` は止まる\n- `rm -rf /` も止まる\nEOF'
# **シェルへ流し込むヒアドキュメントは実行される。** そこは止める
check deny 'T-2 対照 bash へ流す'    $'bash <<\'EOF\'\nrm -rf /\nEOF'
check deny 'T-2 対照 psql へ流す SQL' $'psql <<\'SQL\'\nDROP TABLE users;\nSQL'
check deny 'T-2 対照 here-string'    'psql <<< "TRUNCATE TABLE users"'

section 'T-3 コマンド位置の解決（ラッパーを剥がす）'
check deny 'T-3 sudo rm -rf /'            'sudo rm -rf /'
check deny 'T-3 env 経由の rm'            'env FOO=1 rm -rf app'
check deny 'T-3 bash -c の中身'           'bash -c "rm -rf app"'
check deny 'T-3 sh -lc の中身'            'sh -lc "git branch -D main"'
check deny 'T-3 eval の中身'              'eval "git push --force origin main"'
check deny 'T-3 パイプでシェルへ流す'     'echo "rm -rf /" | bash'
check deny 'T-3 docker exec 経由の rm'    'docker compose exec app rm -rf /var/www/html/app'
check deny 'T-3 docker exec 経由の config:cache' 'docker compose -f docker/compose.yml exec -u dev -w /var/www/html/app app php artisan config:cache'
# ラッパーの引数そのものは対象ではない
check pass 'T-3 docker exec の service 名' 'docker compose exec app composer test'
check pass 'T-3 bash -c の無害な中身'      'bash -c "ls -la app"'

section 'T-4 入れ子のコマンド置換'
check deny 'T-4 二重の $( )'        'git branch -D "$(echo "$(printf main)")"'
check deny 'T-4 置換の中の rm'      'echo "$(rm -rf app)"'
check pass 'T-4 置換の中は無害'     'echo "$(git branch --show-current)"'

section 'T-5 SQL は SQL クライアントの文脈でだけ見る（A-11 の TABLE 省略形）'
check deny 'T-5 TRUNCATE TABLE 無し' 'psql -c "TRUNCATE users"'
check deny 'T-5 mysql -e DROP'       'mysql -e "DROP DATABASE tulpa"'
check deny 'T-5 echo | psql'         'echo "DROP TABLE users" | psql'
check deny 'T-5 dropdb'              'dropdb tulpa'
check deny 'T-5 tinker --execute'    'php artisan tinker --execute="DB::statement(\"DROP TABLE users\")"'
check deny 'T-5 php -r の DDL'       'php -r "DB::statement(\"TRUNCATE TABLE users\");"'
# 関数としての TRUNCATE は SQL でも DDL ではない
check pass 'T-5 TRUNCATE 関数'       'psql -c "SELECT TRUNCATE(1.234, 2)"'
check pass 'T-5 テーブル一覧'        'psql -c "SELECT * FROM users"'

section 'T-8 語にならない展開も実行される'
# **クォートしない区切りのヒアドキュメント本文は、渡す前に展開される。**
# 本文をただのテキストとして扱うと、中の $( ) が素通りする
check deny 'T-8 <<EOF の中の $( )'      $'cat <<EOF\n$(git branch -D main)\nEOF'
check deny 'T-8 <<EOF の中の backtick'  $'cat <<EOF\n`rm -rf app`\nEOF'
# クォート・エスケープした区切りなら展開されない（PR本文を書く経路はこちら）
check pass "T-8 <<'EOF' は展開しない"   $'cat <<\'EOF\'\n$(git branch -D main)\nEOF'
check pass 'T-8 <<\\EOF は展開しない'   $'cat <<\\EOF\n$(git branch -D main)\nEOF'
# **リダイレクトの対象語も展開される。** 引数ではないが実行はされる
check deny 'T-8 > "$( )" の中身'        'echo ok > "$(git branch -D main)"'
check deny 'T-8 2> "$( )" の中身'       'ls 2> "$(rm -rf app)"'
check deny 'T-8 here-string の $( )'    'cat <<< "$(git push --force origin main)"'
# **サブシェルはパイプラインの所属を切らない**
check deny 'T-8 パイプの受け側が (bash)' "echo 'rm -rf app' | (bash)"
check deny 'T-8 パイプの受け側が (psql)' 'echo "DROP TABLE users" | (psql)'

section 'T-10 標準入力をスクリプトとして食う形'
check deny 'T-10 bash -s へパイプ'      'echo "rm -rf /" | bash -s dummy'
check deny 'T-10 bash - へパイプ'       'echo "rm -rf /" | bash -'
check deny 'T-10 heredoc をパイプ'      $'cat <<\'EOF\' | bash\nrm -rf /\nEOF'
check deny 'T-10 heredoc を bash -s へ' $'cat <<\'EOF\' | bash -s\ngit branch -D main\nEOF'
# スクリプトファイルを渡す形は標準入力を読まない（上流は実行されない）
check pass 'T-10 bash script.sh'        'echo "rm -rf /" | bash script.sh'
check pass 'T-10 heredoc を cat へ'     $'cat <<\'EOF\' | cat\nrm -rf /\nEOF'

section 'T-32 区切りの重複は綴りの違いにすぎない'
# **worktrees だけの話ではなかった。** 末尾の綴りを列挙する形だったため、
# 区切りが重複するだけで rm の規則が全て外れていた
check deny 'T-32 app//'                 'rm -rf app//'
check deny 'T-32 .git//'                'rm -rf .git//'
check deny 'T-32 database//'               'rm -rf database//'
check deny 'T-32 worktrees//'           'rm -rf .claude/worktrees//'
check deny 'T-32 worktrees///'          'rm -rf .claude/worktrees///'
check deny 'T-32 ワークスペース//'      'rm -rf /var/www/html//'
check deny 'T-32 //'                    'rm -rf //'
# 正規化しても配下の個別パスは通る
check pass 'T-32 app//vendor'           'rm -rf app//vendor'
check pass 'T-32 worktrees//名指し'     'rm -rf .claude/worktrees//hook-tokenize'

section 'T-31 ワークツリーの一括削除'
# **並行セッションのワークツリーは、片付ける側から見分けられない。**
# 一括で消すと他人の未コミットの作業ごと飛ぶ
check deny 'T-31 worktrees を丸ごと'    'rm -rf .claude/worktrees'
check deny 'T-31 worktrees/*'           'rm -rf .claude/worktrees/*'
check deny 'T-31 ./worktrees/*'         'rm -rf ./.claude/worktrees/*'
check deny 'T-31 絶対パスの worktrees'  'rm -rf /var/www/html/.claude/worktrees/*'
# 展開で実パスになる形
check deny 'T-31 "$PWD/..." のスイープ' 'rm -rf "$PWD/.claude/worktrees"'
check deny 'T-31 "$(pwd)/..." のスイープ' 'rm -rf "$(pwd)/.claude/worktrees"'
check deny 'T-31 $HOME 越しのスイープ'  'rm -rf $HOME/ghq/github.com/yama/tulpa/.claude/worktrees/*'
check pass 'T-31 "$PWD/..." で名指し'   'rm -rf "$PWD/.claude/worktrees/hook-tokenize"'
# グロブの綴りは `*` だけではない
check deny 'T-31 ?* のスイープ'         'rm -rf .claude/worktrees/?*'
check deny 'T-31 {*,.*} のスイープ'     'rm -rf .claude/worktrees/{*,.*}'
check deny 'T-31 [a-z]* のスイープ'     'rm -rf .claude/worktrees/[a-z]*'
check deny 'T-31 接頭辞つきグロブ'      'rm -rf .claude/worktrees/hook-*'
check deny 'T-31 worktrees* のスイープ' 'rm -rf .claude/worktrees*'
check deny 'T-31 xargs 経由の remove'   'git worktree list --porcelain | xargs git worktree remove'
check deny 'T-31 xargs 経由の unlock'   'git worktree list --porcelain | xargs git worktree unlock'
# 名指しの削除は、綴りではなく使用状況で決める（W-1）
check pass 'T-31 worktree list'         'git worktree list'
check pass 'T-31 worktree prune'        'git worktree prune'

section 'T-30 展開の出力がコードになる残りの場所'
# コマンド位置が展開だけでできている形
check deny 'T-30 $( ) がコマンド位置'   'echo ok; $(echo git branch -D main)'
check pass 'T-30 中身が無害'            'echo ok; $(echo ls -la)'
# プロセス置換をシェルが読む形
check deny 'T-30 bash < <( )'           'bash < <(echo git branch -D main)'
check deny 'T-30 bash <( )'             'bash <(echo rm -rf app)'
check pass 'T-30 位置パラメータは対象外' "bash deploy.sh 'git branch -D main'"
# php -r のコードを置換で作る形
check deny 'T-30 php -r "$( )"'         "php -r \"\$(printf 'system(\\\"rm -rf app\\\");')\""
# producer の制御オプション
check deny 'T-30 echo -n | bash'        'echo -n git branch -D main | bash'
check pass 'T-30 echo -n が無害'        'echo -n git status | bash'

section 'T-29 入れ子のシェルと eval の連結'
# `-c` の中がさらに標準入力を読むシェルなら、外側も入力を渡す
check deny 'T-29 bash -c bash へパイプ' "echo 'git branch -D main' | bash -c bash"
check pass 'T-29 中身が無害'            "echo 'ls -la' | bash -c bash"
# eval は引数を連結してから実行する。連結後に置換を組み立て直す
check deny 'T-29 eval の連結'           'eval git branch -D "$(printf main)"'
check pass 'T-29 eval の連結が無害'     'eval git branch --show-current "$(printf x)"'

section 'T-28 パイプの先へ渡るのは「つないだ1つのテキスト」'
# 語を別々に見ている限り危険な形にならない。実際に打ちうる形なので効く
check deny 'T-28 echo ... | bash'       'echo git branch -D main | bash'
check deny 'T-28 echo ... | psql'       'echo DROP TABLE users | psql'
check deny 'T-28 printf ... | sh'       "printf '%s' rm -rf app | sh"
check pass 'T-28 無害なつなぎ'          'echo git status --short | bash'
# 置換で作った here-string
check deny 'T-28 <<< "$( )" をシェルへ' "bash <<< \"\$(echo 'git branch -D main')\""
check deny 'T-28 <<< "$( )" を psql へ' "psql <<< \"\$(echo 'DROP TABLE users')\""
check pass 'T-28 <<< が無害'            "bash <<< \"\$(echo 'ls -la')\""

section 'T-27 ref 名の組み立てと保険の起動条件'
# ref 名の一部を置換で作る形
check deny 'T-27 "$(printf ma)in"'      'git branch -D "$(printf ma)in"'
check deny 'T-27 push の refspec'       'git push --force origin "$(printf ma)in"'
check pass 'T-27 組み立てても別名'      'git branch -D "$(printf ma)in-fix"'
# **保険は先頭のコマンド語がラッパーのときだけ起動する。**
# データとして書かれたラッパー名で起動すると誤爆する
check pass 'T-27 データとしての env'    "printf '%s\\n' env git branch -D main"
check pass 'T-27 データとしての sudo'   'echo sudo rm -rf app'
check deny 'T-27 対照 先頭が env'       'env FOO=1 rm -rf app'
check deny 'T-27 対照 先頭が sudo'      'sudo -D /tmp git branch -D main'

section 'T-26 複合コマンドと置換の出力'
# if / case / ループの中の区切りも、外側のパイプとの関係を切らない
check deny 'T-26 if の else 側'         "printf '%s' 'rm -rf app' | if false; then cat; else bash; fi"
check deny 'T-26 while の中'            "echo 'git branch -D main' | while read -r x; do bash; done"
check pass 'T-26 中身が無害'            "printf '%s' 'ls -la' | if false; then cat; else bash; fi"
# 置換の出力は語1つとは限らない
check deny 'T-26 複数語の出力'          "bash -c \"\$(echo rm -rf app)\""
check deny 'T-26 複数語の SQL'          "psql -c \"\$(echo DROP TABLE users)\""
# ヒアドキュメント区切りの ANSI-C クォート
check deny "T-26 <<\$'EOF' の終端"      $'cat <<$\'EOF\'\ntext\nEOF\ngit branch -D main'
# スクリプトファイルの後ろの -c はシェルのオプションではない
check pass 'T-26 script.sh -c 引数'     "bash deploy.sh -c 'git branch -D main'"
check deny 'T-26 対照 -c が先'          "bash -c 'git branch -D main' deploy.sh"

section 'T-24 保険は誤爆させない・引数はコードではない'
# **語スキャンの保険はラッパーが挟まっているときだけ当てる。**
# 無条件だと、コマンドを引数として渡すだけの形を実行と見なす
check pass 'T-24 echo の引数'           'echo rm -rf app'
check pass 'T-24 grep の引数'           'grep rm -r app'
check pass 'T-24 printf の引数'         "printf '%s' git branch -D main"
check pass 'T-24 xargs へ渡す文字列'    "echo 'rm -rf app' | cat"
# ラッパーがあれば従来どおり効く
check deny 'T-24 対照 sudo -D /tmp'     'sudo -D /tmp git branch -D main'
check deny 'T-24 対照 未知のオプション' 'sudo --unknown-opt value rm -rf app'
# シェルの位置パラメータはコードではない
check pass 'T-24 script.sh の引数'      "bash deploy.sh 'git branch -D main'"
check pass 'T-24 -c の後ろの \$0'       "bash -c 'echo ok' 'rm -rf app'"
check deny 'T-24 対照 -c のコード'      "bash -c 'git branch -D main' extra"
check deny 'T-24 対照 長オプション越し' "bash --init-file /dev/null -c 'rm -rf app'"

section 'T-25 綴りを変えても一致すること'
# ANSI-C クォートの16進・8進・Unicode は bash が展開する
check deny "T-25 \$'...\\x69...'"       "bash -c \$'git branch -D ma\\x69n'"
check deny "T-25 \$'...\\151...'"       "bash -c \$'git branch -D ma\\151n'"
check deny "T-25 \$'...\\u0069...'"     "bash -c \$'git branch -D ma\\u0069n'"
# 隣接する置換は同時に置き換える
check deny 'T-25 隣接する置換'          "bash -c \"\$(printf r)\$(printf m) -rf app\""
# ヒアドキュメント区切りのバックスラッシュは、単引用符の中では文字通り
check deny "T-25 <<'E\\OF' の終端"      $'cat <<\'E\\OF\'\ntext\nE\\OF\ngit branch -D main'

section 'T-23 置換の位置と区切りの綴り'
# 置換の出力が「語の一部」になる形。中身と周りを別々に見ると落ちる
check deny 'T-23 $( ) が語の一部'       "bash -c \"\$(printf rm) -rf app\""
check deny 'T-23 backtick が語の一部'   'bash -c "`printf rm` -rf app"'
check pass 'T-23 組み立てても無害'      "bash -c \"\$(cat deploy.sh) --dry-run\""
# **ヒアドキュメントの区切り語は展開されない。** `$x` は文字列であって変数ではなく、
# クォートでもないので本文は展開される
check deny 'T-23 <<$x の本文'           $'cat <<$x\n$(git branch -D main)\n$x'
check pass "T-23 <<'\$x' は展開しない"  $'cat <<\'$x\'\n$(git branch -D main)\n$x'

section 'T-22 語からテキストを取り出す窓口'
# 置換の出力がそのままコマンド文字列・SQL になる形。**同じ直し方を当て忘れた場所**
check deny 'T-22 eval "$( )"'           "eval \"\$(echo 'git branch -D main')\""
check deny 'T-22 psql -c "$( )"'        "psql -c \"\$(printf 'DROP TABLE users')\""
check deny 'T-22 mysql -e "$( )"'       "mysql -e \"\$(printf 'TRUNCATE users')\""
check pass 'T-22 置換の中が無害'        "eval \"\$(cat setup.sh)\""
# ブレースグループも、括弧と同じくパイプラインの所属を切らない
check deny 'T-22 { true; bash; } へ'    "echo 'rm -rf app' | { true; bash; }"
check pass 'T-22 中身が無害'            "echo 'ls -la' | { true; bash; }"
# ブレースグループと紛らわしい語を巻き込まないこと
check pass 'T-22 awk のブロック'        "awk '{print \$1}' access.log"
check pass 'T-22 find の {}'            'find . -name "*.tmp" -exec ls {} \;'
check pass 'T-22 ${ } の参照'           'echo "${HOME}/bin"'

section 'T-21 同じクラスの先回り確認（自己検査）'
# レビューで出た2つの外れ方（読み飛ばし / コマンド位置のずれ）で、
# 他に残っていないかを機械で押さえる
check deny 'T-21 su -c'                 "su -c 'rm -rf app'"
check deny 'T-21 su - dev -c'           "su - dev -c 'git branch -D main'"
check deny 'T-21 (( )) の中の置換'      '(( x = $(rm -rf app) ))'
# **算術コマンドの `<<` はシフト演算子。** ヒアドキュメント開始と読むと閉じる区切り行が
# 無いため**残り全部を本文として捨て、後続が見えなくなる**（`;` 区切りでは起きず、
# 改行区切りのときだけ起きるすり抜け）
check deny 'T-21 (( )) の次行が保護ブランチ削除' $'(( i = 1 << N ))\ngit branch -D main'
check deny 'T-21 (( )) の後に ; で削除'          '(( i = 1 << N )); git branch -D main'
check deny 'T-21 $(( )) の次行'                  $'echo $((1 << N))\ngit branch -D main'
check pass 'T-21 算術だけ'                       '(( i = 1 << N ))'
check pass 'T-21 算術の次行がトピックブランチ'   $'(( i = 1 << N ))\ngit branch -D feature/x'
check deny 'T-21 [[ ]] の中の置換'      '[[ -n $(git branch -D main) ]]'
check deny 'T-21 case の分岐'           'case x in y) rm -rf app;; esac'
check deny 'T-21 for ループの中'        'for f in a b; do rm -rf app; done'
check deny 'T-21 関数定義の中'          'cleanup() { rm -rf app; }'
check deny 'T-21 xargs -I{} bash -c'    "echo x | xargs -I{} bash -c 'rm -rf app'"
check deny 'T-21 find -exec bash -c'    "find . -exec bash -c 'rm -rf app' \\;"
check deny "T-21 \$'...' のスクリプト"  "bash -c \$'rm -rf app'"
check deny 'T-21 プロセス置換の中'      'diff <(git branch -D main) /dev/null'
check deny 'T-21 DDL の大文字小文字'    "psql -c 'DrOp TaBlE users'"
check deny 'T-21 ラッパーを重ねる'      'sudo sudo sudo sudo sudo rm -rf /'

section 'T-20 置換で作った断片'
# シェルへ渡す語が置換だけでできている形。出力そのものは静的に決まらないが、
# 置換の中に書かれた語は見られる
check deny 'T-20 bash -c "$( )"'        "bash -c \"\$(echo 'rm -rf app')\""
check deny 'T-20 sh -c の置換'          "sh -c \"\$(printf 'git branch -D main')\""
check pass 'T-20 置換の中が無害'        "bash -c \"\$(cat deploy.sh)\""
# リダイレクトだけのコマンドも展開は起きる
check deny 'T-20 リダイレクトのみ'      '>"$(git branch -D main)"'
check deny 'T-20 リダイレクトのみ2'     '> "$(rm -rf app)"'

section 'T-18 コメントは実行ではない'
# **語の先頭の `#` は行末までコメント。** 語スキャンの保険を入れた副作用で、
# コメントに書いたコマンド例を実行と見なして止めていた
check pass 'T-18 行末コメント'          'echo ok # git branch -D main'
check pass 'T-18 コメントの rm'         'ls -la  # rm -rf app した名残'
check pass 'T-18 行頭コメント'          $'# rm -rf / は危険\nls'
# 語の途中の `#` はコメントではない（bash と同じ）
check pass 'T-18 語の中の #'            'git log --grep=#123'
# コメントの後ろの行は実行される
check deny 'T-18 コメント行の次'        $'echo ok # 説明\ngit branch -D main'

section 'T-19 構文の境界'
# パラメータ展開の中の `)` は、外側のコマンド置換の閉じ括弧ではない
check deny 'T-19 ${ } の中の )'         'echo "$(echo ${__BD_UNUSED:-)}; git branch -D main)"'
# 旧式のネストは backtick をエスケープして書く
check deny 'T-19 エスケープ backtick'   'echo `echo \`git branch -D main\``'
# SQL クライアントの語を取り違えないこと（候補の平坦化で対応が崩れていた）
check deny 'T-19 echo git | psql'       "echo git | psql -c 'DROP TABLE users'"
check deny 'T-19 echo rm | psql'        "echo rm | psql -c 'TRUNCATE users'"

section 'T-15 表の網羅に判定を賭けない（方式変更）'
# **ラッパーのオプション表を1つ知らないだけで規則が丸ごと外れる**形が3巡続いた。
# 表は精度のためのものへ格下げし、規則を持つコマンド名が語として現れたら
# そこからも解決する（resolve_candidates）
check deny 'T-15 sudo -D /tmp 越し'     'sudo -D /tmp git branch -D main'
check deny 'T-15 sudo -T 5 越し'        'sudo -T 5 rm -rf /'
check deny 'T-15 未知のオプション越し'  'sudo --unknown-opt value rm -rf app'
check deny 'T-15 timeout の未知形'      'timeout --unknown 5 docker volume prune'
# シェルは「オプションでない語」を全てスクリプトとして見る（-c の位置に賭けない）
check deny 'T-15 bash --init-file -c'   "bash --init-file /dev/null -c 'git branch -D main'"
check deny 'T-15 bash --rcfile -c'      "bash --rcfile /dev/null -c 'rm -rf app'"
# 保険がクォートした文字列まで拾わないこと
check pass 'T-15 文字列の中の rm'       'git commit -m "rm -rf app を止める"'
check pass 'T-15 文字列の中の git'      'echo "git branch -D main は止まる"'
check pass 'T-15 bash script.sh'        'bash deploy.sh'
check pass 'T-15 which rm'              'which rm'

section 'T-16 サブシェルの中の区切り'
# 括弧の中の区切りは、外側のパイプとの関係を切らない
check deny 'T-16 (true; bash)'          "echo 'rm -rf app' | (true; bash)"
check deny 'T-16 (echo x && bash)'      "echo 'git branch -D main' | (echo x && bash)"
check pass 'T-16 括弧の中が無害'        "echo 'ls -la' | (true; bash)"

section 'T-17 入れ子の上限では通さない'
# 深くするだけで検査を外せないこと。上限に当たったら deny する
check deny 'T-17 置換9段'               'echo $(echo $(echo $(echo $(echo $(echo $(echo $(echo $(echo $(git branch -D main)))))))))'
check pass 'T-17 置換3段は通る'         'echo $(echo $(echo ok))'

section 'T-12 ヒアドキュメントの持ち主'
# 本文より先に区切りが来ると、改行の時点では次のコマンドへ入れ替わっている。
# `<<` を書いたコマンドに本文を付けないと、シェルへ渡る本文を取り逃がす
check deny 'T-12 `;` が先に来る'      $'bash <<\'EOF\'; echo ok\nrm -rf app\nEOF'
check deny 'T-12 `|` が先に来る'      $'bash <<\'EOF\' | cat\ngit branch -D main\nEOF'
check deny 'T-12 `&&` が先に来る'     $'bash <<\'EOF\' && echo ok\nrm -rf /\nEOF'
check deny 'T-12 psql への heredoc'   $'psql <<\'SQL\'; echo ok\nDROP TABLE users;\nSQL'
# 持ち主が cat なら本文は実行されない
check pass 'T-12 cat なら通る'        $'cat <<\'EOF\'; echo ok\nrm -rf app\nEOF'

section 'T-13 展開の内側で実行されるもの'
# 算術式展開・パラメータ展開の中のコマンド置換は、評価の前に実行される
check deny 'T-13 $(( $( ) ))'         'echo $(( $(git branch -D main) ))'
check deny 'T-13 ${VAR:-$( )}'        'echo ${__BD_UNUSED:-$(git branch -D main)}'
check deny 'T-13 ${VAR:=$( )}'        'echo ${__BD_UNUSED:=$(rm -rf app)}'
check pass 'T-13 中身が無害なら通る'  'echo ${HOME:-$(pwd)}'

section 'T-14 引数列として渡されるもの'
# `env -S` は「読み飛ばす値」ではなく、分割して実行される引数列
check deny 'T-14 env -S'              "env -S 'git branch -D main'"
check deny 'T-14 env --split-string=' "env --split-string='rm -rf /'"
# `bash -O shopt` のように値を取るオプションを挟んでも -c に辿り着くこと
check deny 'T-14 bash -O ... -c'      "bash -O extglob -c 'git branch -D main'"
check deny 'T-14 bash -o ... -c'      "bash -o errexit -c 'rm -rf app'"
check pass 'T-14 bash -O ... -c 無害' "bash -O extglob -c 'ls -la'"

section 'T-11 ヒアドキュメント終端の完全一致'
# bash は末尾に空白が付いた行を終端として扱わない。rstrip すると本文の途中で
# 切り上げ、続きの行を実行対象と誤認する（下は全体が本文なので通る）
check pass 'T-11 末尾空白は終端でない'  $'cat <<EOF\nEOF \ngit branch -D main\nEOF'
check pass 'T-11 インデントは終端でない' $'cat <<EOF\n  EOF\ngit branch -D main\nEOF'
# `<<-` は先頭タブを剥がして終端と見る。剥がせていれば後続の行はコマンドとして見える
check deny 'T-11 <<- のタブ剥がし'      $'cat <<-EOF\n\tbody\n\tEOF\ngit branch -D main'

section 'T-9 ラッパーの位置引数と値付きオプション'
# `timeout` は DURATION を位置引数で取る。飛ばさないと 5 をコマンド名と読む
check deny 'T-9 timeout 5 branch -D'    'timeout 5 git branch -D main'
check deny 'T-9 timeout -s KILL 5'      'timeout -s KILL 5 rm -rf app'
# `env -u NAME` / `-C DIR` は値を取る。飛ばさないと値をコマンド名と読む
check deny 'T-9 env -u HOME'            'env -u HOME git branch -D main'
check deny 'T-9 env -C /tmp'            'env -C /tmp rm -rf /'
check deny 'T-9 env --unset=HOME'       'env --unset=HOME git push --force origin main'
# 通常の使い方は通ること
check pass 'T-9 timeout 30 composer'    'timeout 30 composer test'
check pass 'T-9 env -u FOO ls'          'env -u FOO ls -la'

section 'T-7 クォートしても語の役割は変わらない（自己レビューで見つけた抜け）'
# シェルは `'-D'` も `-D` として渡す。クォートを条件にすると素通りする
check deny "T-7 branch '-D' main"     "git branch '-D' main"
check deny 'T-7 push "--force" main'  'git push "--force" origin main'
check deny "T-7 find '-delete'"       "find . -name '*.tmp' '-delete'"
check deny 'T-7 php のオプション付き'  'php -d memory_limit=-1 artisan config:cache'
check deny 'T-7 クォートしたコマンド名' "'rm' -rf /"
check deny 'T-7 バックスラッシュ回避'  '\rm -rf app'
# 語の値が違えば当たらないこと
check pass 'T-7 -iname のパターン'    'find . -iname "*soft-delete*.php"'

section 'T-6 トークン化しても解けないもの（設計上の限界。挙動を固定する）'
# **実行時の展開は追えない。** ここは仕組みで塞げないと明記した上で通す
check pass 'T-6 変数で書いた対象'   'rm -rf $DIR'
check pass 'T-6 グロブで書いた対象' 'rm -rf sr*'
check pass 'T-6 変数のブランチ名'   'git branch -D $BRANCH'
check pass 'T-6 curl | bash'        'curl -sSL https://example.com/x.sh | bash'

section 'G-1 reset --hard は作業ツリーの状態で判定する'
# **無条件では止めない。** クリーンな作業ツリーでの `git reset --hard` は ref を
# 動かすだけで、元のコミットは reflog に残る。**取り返しがつかないのは未コミットの
# 変更がある場合だけ**（reflog は未コミットの変更を救わない）。
# **判定に実行環境を見るのはこの規則だけ**なので、ここだけ本物のリポジトリを作って
# cwd として渡す（他の節は綴りだけで決まるため cwd を渡していない）。
RESET_TMP=$(mktemp -d)
trap 'rm -rf "$RESET_TMP" "$EMPTY_GIT" ${WT_TMP:+"$WT_TMP"}' EXIT

# 2コミットとリモート追跡 ref を持つクリーンなリポジトリを作り、パスを返す。
# **`HEAD~1` と `origin/main` が解決できる形にしておく** —— reset 先を解決できない
# 綴りは deny なので、解決できる形と混ぜると何を確かめたのか分からなくなる
reset_repo() {
  local dir="$RESET_TMP/$1"
  mkdir -p "$dir"
  git init -q -b work "$dir" >/dev/null 2>&1
  printf 'a\n' > "$dir/a.txt"
  reset_commit "$dir" init a.txt
  printf 'b\n' > "$dir/second.txt"
  reset_commit "$dir" second second.txt
  git -C "$dir" update-ref refs/remotes/origin/main HEAD >/dev/null 2>&1
  printf '%s' "$dir"
}

# <リポジトリ> <メッセージ> [追加するパス...]
reset_commit() {
  local dir="$1" message="$2"
  shift 2
  [ $# -gt 0 ] && git -C "$dir" add -- "$@" >/dev/null 2>&1
  git -C "$dir" -c user.name=t -c user.email=t@example.com \
    commit -qm "$message" >/dev/null 2>&1
}

# cwd を載せた JSON を渡す（judge() は cwd を載せない＝判定不能側の形）
judge_in() {
  local dir="$1" cmd="$2" json out rc
  json=$(printf '%s' "$cmd" | python3 -I -c 'import sys, json; print(json.dumps({"session_id":"t","hook_event_name":"PreToolUse","cwd":sys.argv[1],"tool_name":"Bash","tool_input":{"command":sys.stdin.read()}}))' "$dir")
  printf '%s' "$json" | bash "$HOOK" >"$OUTF" 2>/dev/null
  rc=$?
  LAST_RC=$rc
  classify "$rc"
}

check_in() {
  local expected="$1" label="$2" dir="$3" cmd="$4" got
  got=$(judge_in "$dir" "$cmd")
  if [ "$got" = "$expected" ]; then
    OK=$((OK + 1)); printf '  ok   [%s] %s\n' "$got" "$label"
  else
    NG=$((NG + 1))
    local detail=""
    [ "$got" = "error" ] && detail=" rc=$LAST_RC"
    FAILED+=("$label (期待 $expected / 実際 ${got}${detail})")
    printf '  NG   [%s%s] 期待 %s -- %s\n' "$got" "$detail" "$expected" "$label"
  fi
}

RESET_CLEAN=$(reset_repo clean)
RESET_DIRTY=$(reset_repo dirty);   printf 'b\n' >> "$RESET_DIRTY/a.txt"
RESET_STAGED=$(reset_repo staged); printf 'c\n' > "$RESET_STAGED/b.txt"
git -C "$RESET_STAGED" add b.txt >/dev/null 2>&1
RESET_UNTRACKED=$(reset_repo untracked); printf 'x\n' > "$RESET_UNTRACKED/new.txt"
RESET_PLAIN="$RESET_TMP/plain"; mkdir -p "$RESET_PLAIN"

# クリーンなら通る（ref を戻す作業が止まらないこと）
check_in pass 'G-1 クリーン + ref'    "$RESET_CLEAN" 'git reset --hard origin/main'
check_in pass 'G-1 クリーン + 引数なし' "$RESET_CLEAN" 'git reset --hard'
check_in pass 'G-1 クリーン + HEAD~1' "$RESET_CLEAN" 'git reset --hard HEAD~1'
check_in pass 'G-1 略記 --ha も同じ'  "$RESET_CLEAN" 'git reset --ha HEAD~1'
# **reset 先に無い未追跡ファイルなら通す。** そのファイルには触れない
# （消えるのは `git clean -f` の側。そちらは別に止めてある）。
# **reset 先に同じパスが在る場合は上書きされるので deny** —— G-2 で見る
check_in pass 'G-1 未追跡だけ'        "$RESET_UNTRACKED" 'git reset --hard'
check_in pass 'G-1 未追跡 + HEAD~1'   "$RESET_UNTRACKED" 'git reset --hard HEAD~1'
# 未コミットの変更があれば止まる（作業ツリー・index のどちらでも）
check_in deny 'G-1 追跡ファイルの変更' "$RESET_DIRTY" 'git reset --hard'
check_in deny 'G-1 index に載せた分'  "$RESET_STAGED" 'git reset --hard'
# 判定できない形は deny（fail-closed）
check_in deny 'G-1 リポジトリ外'      "$RESET_PLAIN" 'git reset --hard'
check_in deny 'G-1 存在しない cwd'    "$RESET_TMP/nope" 'git reset --hard'
check deny    'G-1 cwd が渡らない'    'git reset --hard'
# 対象の作業ツリーが cwd と別になりうる形も deny
check_in deny 'G-1 cd を挟む'         "$RESET_CLEAN" 'cd /tmp && git reset --hard'
check_in deny 'G-1 git -C'            "$RESET_CLEAN" 'git -C /tmp reset --hard'
check_in deny 'G-1 --work-tree'       "$RESET_CLEAN" 'git --work-tree=/tmp reset --hard'
check_in deny 'G-1 docker 経由'       "$RESET_CLEAN" 'docker compose exec app git reset --hard'
check_in deny 'G-1 bash -c の中の cd' "$RESET_CLEAN" "bash -c 'cd /tmp && git reset --hard'"
# `ssh host '<コマンド>'` の中身はもともと見えない（block-destructive.py の
# 「設計上の限界」）。**この変更で開いた穴ではない**ことを固定しておく
check_in pass 'G-1 ssh の中身は見えない（限界）' "$RESET_CLEAN" "ssh host 'git reset --hard'"
# 他の判定は変わらないこと（クリーンな cwd を渡しても緩まない）
check_in deny 'G-1 対照 clean -fd'    "$RESET_CLEAN" 'git clean -fd'
check_in deny 'G-1 対照 push main'    "$RESET_CLEAN" 'git push origin main'
check_in deny 'G-1 対照 branch -D'    "$RESET_CLEAN" 'git branch -D main'
check_in deny 'G-1 対照 rm -rf app'   "$RESET_CLEAN" 'rm -rf app'
# reset の他のモードは元から対象外
check_in pass 'G-1 reset --soft'      "$RESET_CLEAN" 'git reset --soft HEAD~1'
check_in pass 'G-1 status'            "$RESET_CLEAN" 'git status'

section 'G-2 未追跡ファイルが reset 先で上書きされる形'
# **`git reset --hard <commit>` は、reset 先で追跡されているパスに在る未追跡
# ファイルを追跡版で上書きする**（`git checkout` と違って警告も確認も無い）。
# reflog は未コミットの内容を救わないので、これは取り返しがつかない。
# `--untracked-files=no` だけで見ていた頃はここが素通りしていた。

# 指摘の再現: コミット1で追加 → コミット2で git rm → 同名の未追跡ファイルを置く
RESET_CONFLICT=$(reset_repo conflict)
printf 'tracked\n' > "$RESET_CONFLICT/doc.txt"
reset_commit "$RESET_CONFLICT" add-doc doc.txt
git -C "$RESET_CONFLICT" rm -q doc.txt >/dev/null 2>&1
reset_commit "$RESET_CONFLICT" drop-doc
printf 'untracked\n' > "$RESET_CONFLICT/doc.txt"
check_in deny 'G-2 reset 先に同名の追跡ファイル' "$RESET_CONFLICT" 'git reset --hard HEAD~1'
# 同じリポジトリでも、reset 先（HEAD）に doc.txt が無ければ上書きされない
check_in pass 'G-2 現在の HEAD には無い'        "$RESET_CONFLICT" 'git reset --hard'

# ファイルとディレクトリが入れ替わる形（どちらの向きも作業ツリー側が消える）
RESET_DIRSWAP=$(reset_repo dirswap)
mkdir -p "$RESET_DIRSWAP/lib"
printf 'x\n' > "$RESET_DIRSWAP/lib/x.txt"
reset_commit "$RESET_DIRSWAP" add-lib lib/x.txt
git -C "$RESET_DIRSWAP" rm -r -q lib >/dev/null 2>&1
reset_commit "$RESET_DIRSWAP" drop-lib
printf 'now a file\n' > "$RESET_DIRSWAP/lib"
check_in deny 'G-2 ディレクトリだった場所のファイル' "$RESET_DIRSWAP" 'git reset --hard HEAD~1'

RESET_FILESWAP=$(reset_repo fileswap)
printf 'note\n' > "$RESET_FILESWAP/note"
reset_commit "$RESET_FILESWAP" add-note note
git -C "$RESET_FILESWAP" rm -q note >/dev/null 2>&1
reset_commit "$RESET_FILESWAP" drop-note
mkdir -p "$RESET_FILESWAP/note"
printf 'memo\n' > "$RESET_FILESWAP/note/memo.txt"
check_in deny 'G-2 ファイルだった場所のディレクトリ' "$RESET_FILESWAP" 'git reset --hard HEAD~1'

# **ignore 済みのファイルも上書きされる**（警告も確認も無い）。reset 先と衝突すれば止める
RESET_IGNORED=$(reset_repo ignored)
mkdir -p "$RESET_IGNORED/build"
printf 'out\n' > "$RESET_IGNORED/build/out.txt"
reset_commit "$RESET_IGNORED" add-build build/out.txt
git -C "$RESET_IGNORED" rm -r -q build >/dev/null 2>&1
printf 'build/\n' > "$RESET_IGNORED/.gitignore"
reset_commit "$RESET_IGNORED" ignore-build .gitignore
mkdir -p "$RESET_IGNORED/build"
printf 'precious\n' > "$RESET_IGNORED/build/out.txt"
check_in deny 'G-2 ignore 済みでも reset 先と衝突すれば止める' "$RESET_IGNORED" 'git reset --hard HEAD~1'
# 対照: 衝突しない ignore 済み（reset 先に無い名前）だけなら通す。
# 大きな ignore 済みの置き場（vendor/ 相当）が在っても辿らない
rm -f "$RESET_IGNORED/build/out.txt"
printf 'other\n' > "$RESET_IGNORED/build/other.txt"
printf 'vendor/\n' >> "$RESET_IGNORED/.gitignore"
git -C "$RESET_IGNORED" add .gitignore >/dev/null 2>&1
reset_commit "$RESET_IGNORED" ignore-vendor .gitignore
mkdir -p "$RESET_IGNORED/vendor/pkg"
for i in $(seq 1 200); do printf 'x\n' > "$RESET_IGNORED/vendor/pkg/f$i.php"; done
check_in pass 'G-2 衝突しない ignore 済みは通す' "$RESET_IGNORED" 'git reset --hard HEAD~2'
# ignore 済みのファイルが、reset 先ではディレクトリになる形も止める
RESET_IGNSWAP=$(reset_repo ignswap)
mkdir -p "$RESET_IGNSWAP/cache"
printf 'c\n' > "$RESET_IGNSWAP/cache/c.txt"
reset_commit "$RESET_IGNSWAP" add-cache cache/c.txt
git -C "$RESET_IGNSWAP" rm -r -q cache >/dev/null 2>&1
printf 'cache\n' > "$RESET_IGNSWAP/.gitignore"
reset_commit "$RESET_IGNSWAP" ignore-cache .gitignore
printf 'now a file\n' > "$RESET_IGNSWAP/cache"
check_in deny 'G-2 ignore 済みのファイルがディレクトリへ置き換わる' "$RESET_IGNSWAP" 'git reset --hard HEAD~1'
# UTF-8 でない名前も、置換デコードせずに同じ名前で確かめる
RESET_RAWNAME=$(reset_repo rawname)
printf 'tracked\n' > "$RESET_RAWNAME/"$'bad\377.txt'
reset_commit "$RESET_RAWNAME" add-bad $'bad\377.txt'
git -C "$RESET_RAWNAME" rm -q $'bad\377.txt' >/dev/null 2>&1
reset_commit "$RESET_RAWNAME" drop-bad
printf 'untracked\n' > "$RESET_RAWNAME/"$'bad\377.txt'
check_in deny 'G-2 UTF-8 でない名前の衝突' "$RESET_RAWNAME" 'git reset --hard HEAD~1'
# ルートが深く、絶対パスが PATH_MAX（4096）を超えても衝突を見逃さない（ルート基準の相対で調べる）。
# ルートは 4096 未満（git は動く）、ルート + 名前で超える長さにする
DEEP="$RESET_TMP/deep"
for i in $(seq 1 20); do DEEP="$DEEP/$(printf 'd%.0s' $(seq 1 200))"; done
LONG_NAME=$(printf 'n%.0s' $(seq 1 200)).txt
mkdir -p "$DEEP"
(cd "$DEEP" && git init -q -b work . >/dev/null 2>&1)
printf 'a\n' > "$DEEP/a.txt"
reset_commit "$DEEP" init a.txt
(cd "$DEEP" && printf 'tracked\n' > "$LONG_NAME")
reset_commit "$DEEP" add-long "$LONG_NAME"
git -C "$DEEP" rm -q "$LONG_NAME" >/dev/null 2>&1
reset_commit "$DEEP" drop-long
(cd "$DEEP" && printf 'untracked\n' > "$LONG_NAME")
check_in deny 'G-2 深いルートでも衝突を止める' "$DEEP" 'git reset --hard HEAD~1'
check_in pass 'G-2 深いルートでも衝突しなければ通す' "$DEEP" 'git reset --hard'

# reset 先を解決できない・綴りから決まらない形は deny（fail-closed）
check_in deny 'G-2 存在しない ref'    "$RESET_CLEAN" 'git reset --hard no/such/ref'
check_in deny 'G-2 変数のref'         "$RESET_CLEAN" 'git reset --hard $BRANCH'
check_in deny 'G-2 置換のref'         "$RESET_CLEAN" 'git reset --hard "$(git rev-parse HEAD)"'
check_in deny 'G-2 パス指定つき'      "$RESET_CLEAN" 'git reset --hard HEAD -- a.txt'
check_in deny 'G-2 -p つき'           "$RESET_CLEAN" 'git reset --hard -p HEAD'
check_in deny 'G-2 対象が2つ'         "$RESET_CLEAN" 'git reset --hard HEAD HEAD~1'
# 解決できる綴りは通る（ハッシュ・@・オプション混じり）
check_in pass 'G-2 ハッシュ指定'      "$RESET_CLEAN" \
  "git reset --hard $(git -C "$RESET_CLEAN" rev-parse HEAD~1 2>/dev/null)"
check_in pass 'G-2 @ 指定'            "$RESET_CLEAN" 'git reset --hard @'
check_in pass 'G-2 -q つき'           "$RESET_CLEAN" 'git reset -q --hard HEAD~1'

section 'W-0 相対形式の gitdir も絶対パスで読む'
# `worktree.useRelativePaths` で作ったワークツリーは、管理ファイルに相対パスが入る。
# 相対のまま返すと、絶対パスで名指しされたワークツリーと一致せず使用中の確認へ進まない
REL_REPO=$(mktemp -d)
git -C "$REL_REPO" init -q
git -C "$REL_REPO" -c user.name=t -c user.email=t@t commit -q --allow-empty -m init
git -C "$REL_REPO" worktree add -q "$REL_REPO/wt" -b wt >/dev/null 2>&1
ADMIN="$REL_REPO/.git/worktrees/wt"
python3 -I -c 'import os,sys; print(os.path.relpath(sys.argv[1], sys.argv[2]))' "$REL_REPO/wt/.git" "$ADMIN" > "$ADMIN/gitdir"
got=$(BLOCK_DESTRUCTIVE_GIT_COMMON_DIR="$REL_REPO/.git" python3 -I -c '
import sys
sys.path.insert(0, sys.argv[1])
import worktree_usage
print("\n".join(root for root, _ in worktree_usage.linked_worktrees(sys.argv[2])))
' "$(dirname "$HOOK")" "$REL_REPO" 2>&1)
if [ "$got" = "$REL_REPO/wt" ]; then
  OK=$((OK + 1)); printf '  ok   %s\n' 'W-0 相対の gitdir を管理ディレクトリ基準で解決'
else
  NG=$((NG + 1)); FAILED+=("W-0 相対の gitdir (期待 $REL_REPO/wt / 実際 $got)")
  printf '  NG   %s -- %s\n' 'W-0 相対の gitdir' "$got"
fi
rm -rf "$REL_REPO"

section 'W-1 使用中のワークツリーは名指しでも消させない'
# **別のセッションが、作業中のワークツリーを消した。** 消された側は全フックが
# `not found` になり、保護フックが黙って外れた。材料は lock（pid と開始時刻）と
# `/proc/*/cwd`。**自分のセッションの分は通す** —— 誤ると自分の片付けまで止まる。
# 偽の `/proc` と `.git` を作り、環境変数で差し替える（本物を読むと並走状況で結果が揺れる）
WT_TMP=$(mktemp -d)
WT_REPO="$WT_TMP/repo"
WT_GIT="$WT_TMP/git"
WT_PROC="$WT_TMP/proc"
WT_DIR="$WT_REPO/.claude/worktrees"

# <名前> [lock の中身]
mkworktree() {
  mkdir -p "$WT_GIT/worktrees/$1" "$WT_DIR/$1/app"
  printf '%s/.git\n' "$WT_DIR/$1" > "$WT_GIT/worktrees/$1/gitdir"
  [ -n "${2:-}" ] && printf '%s\n' "$2" > "$WT_GIT/worktrees/$1/locked"
  return 0
}

# <pid> <ppid> <comm> <開始時刻> <cwd> <argv0> [exe]
# stat は `)` の後ろから数えて 2番目が ppid、20番目が開始時刻（本物の 4番目・22番目）
mkproc() {
  local dir="$WT_PROC/$1"
  mkdir -p "$dir"
  printf '%s (%s) S %s %s%s 0 0\n' "$1" "$3" "$2" \
    "$(printf '0 %.0s' $(seq 17))" "$4" > "$dir/stat"
  printf '%s\n' "$3" > "$dir/comm"
  printf '%s\0x\0' "$6" > "$dir/cmdline"
  ln -s "$5" "$dir/cwd"
  ln -s "${7:-/usr/bin/$6}" "$dir/exe"
}

mkworktree mine   'claude session mine (pid 100 start 1000)'
mkworktree other  'claude session other (pid 200 start 2000)'
mkworktree reused 'claude session reused (pid 300 start 3000)'
mkworktree dead   'claude session dead (pid 400 start 4000)'
mkworktree manual '人が付けた lock'
mkworktree busy
mkworktree gone
mkworktree idle

mkproc 1   0   init    1    /           init
# 自分のセッション（claude → Bash ツールのシェル → その子の dev サーバ、claude → フック）
mkproc 100 1   2.1.0   1000 "$WT_DIR/mine"     claude /opt/claude/versions/2.1.0
mkproc 101 100 bash    1001 "$WT_DIR/mine"     bash
mkproc 104 101 node    1004 "$WT_DIR/mine/app" node
mkproc 102 100 bash    1002 "$WT_DIR/mine"     bash
mkproc 103 102 python3 1003 "$WT_DIR/mine"     python3
# 鎖の上のシェル（102）の別の子。同じパイプラインの `| sed` の形
mkproc 105 102 sed     1005 "$WT_DIR/mine"     sed
ln -s 103 "$WT_PROC/self"
# 他人のセッション（lock あり・生存）
mkproc 200 1   2.1.0   2000 "$WT_DIR/other"    claude /opt/claude/versions/2.1.0
# lock の pid が再利用された別プロセス（開始時刻が違う）。cwd は無関係
mkproc 300 1   sleep   9999 /                  sleep
# lock の無いワークツリーを cwd に持つプロセス・消えたディレクトリを cwd に持つプロセス
mkproc 500 1   node    5000 "$WT_DIR/busy/app" node
mkproc 600 1   bash    6000 "$WT_DIR/gone (deleted)" bash
# git に登録されていない（メタデータだけ消えた）ディレクトリを使うプロセス
mkproc 700 1   bash    7000 "$WT_DIR/orphan"   bash
# claude を祖先に持たないプロセス（下の「自分が分からない」節で self に使う）
mkproc 900 1   python3 9000 /tmp               python3

export BLOCK_DESTRUCTIVE_GIT_COMMON_DIR="$WT_GIT"
export BLOCK_DESTRUCTIVE_PROC_ROOT="$WT_PROC"

# 自分のもの・使われていないものは通す（誤爆しないこと）
check_in pass 'W-1 自分の remove'          "$WT_REPO" 'git worktree remove .claude/worktrees/mine'
check_in pass 'W-1 自分の unlock'          "$WT_REPO" 'git worktree unlock .claude/worktrees/mine'
check_in pass 'W-1 自分の rm -rf'          "$WT_REPO" 'rm -rf .claude/worktrees/mine'
check_in pass 'W-1 自分の中で unlock .'    "$WT_DIR/mine" 'git worktree unlock .'
check_in pass 'W-1 使われていない remove'  "$WT_REPO" 'git worktree remove .claude/worktrees/idle'
check_in pass 'W-1 使われていない rm -rf'  "$WT_REPO" 'rm -rf .claude/worktrees/idle'
check_in pass 'W-1 pid が再利用された lock' "$WT_REPO" 'git worktree remove .claude/worktrees/reused'
check_in pass 'W-1 pid が死んだ lock'      "$WT_REPO" 'git worktree remove .claude/worktrees/dead'
# 形式の違う lock は材料にしない（git 自身が -f -f 無しの remove を拒む）
check_in pass 'W-1 人が付けた lock'        "$WT_REPO" 'git worktree remove .claude/worktrees/manual'
check_in pass 'W-1 無関係の rm -rf'        "$WT_REPO" 'rm -rf node_modules'
check_in pass 'W-1 worktree add'           "$WT_REPO" 'git worktree add .claude/worktrees/new'

# 他人が使用中なら止める（すり抜けないこと）
check_in deny 'W-1 他人の remove'          "$WT_REPO" 'git worktree remove .claude/worktrees/other'
check_in deny 'W-1 他人の remove -f -f'    "$WT_REPO" 'git worktree remove -f -f .claude/worktrees/other'
check_in deny 'W-1 名前（末尾一致）で指定' "$WT_REPO" 'git worktree remove other'
check_in deny 'W-1 他人の unlock'          "$WT_REPO" 'git worktree unlock .claude/worktrees/other'
check_in deny 'W-1 他人の move'            "$WT_REPO" 'git worktree move .claude/worktrees/other /tmp/x'
check_in deny 'W-1 git -C 越し'            "$WT_REPO" 'git -C .claude/worktrees worktree remove other'
# リポジトリを差し替える形は、cwd の一覧では判定できないので deny
check_in deny 'W-1 --git-dir= で別リポジトリ' "$WT_REPO" 'git --git-dir=/other/.git worktree remove -f -f /other/.claude/worktrees/w'
check_in deny 'W-1 --git-dir 分離形'       "$WT_REPO" 'git --git-dir /other/.git worktree remove /other/.claude/worktrees/w'
check_in deny 'W-1 --work-tree'            "$WT_REPO" 'git --work-tree=/other worktree unlock /other/.claude/worktrees/w'
check_in deny 'W-1 GIT_DIR= の前置き'      "$WT_REPO" 'GIT_DIR=/other/.git git worktree remove /other/.claude/worktrees/w'
check_in deny 'W-1 export GIT_DIR'         "$WT_REPO" 'export GIT_COMMON_DIR=/other/.git; git worktree move /other/.claude/worktrees/w /tmp/x'
# 差し替えが無ければ、自分のもの・未使用のものは通ったまま
check_in pass 'W-1 GIT_DIR 無しの未使用'   "$WT_REPO" 'GIT_TRACE=1 git worktree remove .claude/worktrees/idle'
check_in deny 'W-1 他人の rm -rf'          "$WT_REPO" 'rm -rf .claude/worktrees/other'
check_in deny 'W-1 -f 無しの rm -r'        "$WT_REPO" 'rm -r .claude/worktrees/other'
check_in deny 'W-1 絶対パスの rm -rf'      "$WT_REPO" "rm -rf $WT_DIR/other"
check_in deny 'W-1 配下の rm -rf'          "$WT_REPO" 'rm -rf .claude/worktrees/other/app'
check_in deny 'W-1 "$PWD/..." の rm -rf'   "$WT_REPO" 'rm -rf "$PWD/.claude/worktrees/other"'
check_in deny 'W-1 cd してから rm -rf'     "$WT_REPO" 'cd .claude/worktrees && rm -rf other'
check_in deny 'W-1 自分の中から他人を'     "$WT_DIR/mine" 'git worktree remove ../other'
# lock の無い起動経路は cwd で拾う
check_in deny 'W-1 cwd だけが材料'         "$WT_REPO" 'git worktree remove .claude/worktrees/busy'
check_in deny 'W-1 消えた cwd (deleted)'   "$WT_REPO" 'git worktree remove .claude/worktrees/gone'
check_in deny 'W-1 未登録のディレクトリ'   "$WT_REPO" 'rm -rf .claude/worktrees/orphan'

# 自分のセッションが分からなければ、lock の持ち主を他人として扱う（fail-closed）
ln -sfn 900 "$WT_PROC/self"
check_in deny 'W-1 claude が祖先に居ない'  "$WT_REPO" 'git worktree remove .claude/worktrees/mine'
ln -sfn 103 "$WT_PROC/self"

# 判定材料が読めなければ止める（fail-closed）
BLOCK_DESTRUCTIVE_PROC_ROOT="$WT_TMP/nope" \
  check_in deny 'W-1 /proc が読めない'     "$WT_REPO" 'git worktree remove .claude/worktrees/idle'
unset BLOCK_DESTRUCTIVE_GIT_COMMON_DIR
check_in deny 'W-1 git が読めない remove'  "$WT_TMP/nope" 'git worktree remove .claude/worktrees/idle'
check_in deny 'W-1 git が読めない rm'      "$WT_TMP/nope" 'rm -rf .claude/worktrees/idle'
# ただし worktrees と無関係の rm は、git が読めなくても巻き込まない
check_in pass 'W-1 git 外の rm -rf'        "$WT_TMP/nope" 'rm -rf node_modules'
unset BLOCK_DESTRUCTIVE_PROC_ROOT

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

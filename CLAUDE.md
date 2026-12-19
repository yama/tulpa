# CLAUDE.md

Claude Code エージェントへのエントリーポイントです。
**作業を始める前に、必ず [AGENTS.md](AGENTS.md) を読んでください。**

---

## このリポジトリの概要

**Tulpa** はフリーランスエンジニアとエージェントの業務をAIで繋ぐOSSです。
詳細は [docs/requirements.md](docs/requirements.md) を参照してください。

---

## 実装前の読書順

[AGENTS.md](AGENTS.md) に記載の通り、次の順で読んでから実装に入ること。

1. `AGENTS.md` — 設計原則・用語・コーディング規約
2. `docs/requirements.md` — MVP要件・フェーズ境界
3. `docs/context-loading-guide.md` — 対象領域の読書パス
4. 対象設計書 → `docs/architecture/open-questions.md`
5. 複雑な変更なら対象の ExecPlan

---

## このファイルに書くもの

**常に守る規則と、打つコマンドだけ。** 毎セッション全文が読み込まれるので、長いほど読み飛ばされる。
**200行以内に保つ。** 足す前に、次へ出せないかを先に見る。

| 出し先 | 何を | いつ読まれる |
|---|---|---|
| `AGENTS.md` | 全エージェント共通の原則・用語・規約 | 作業の最初 |
| `.claude/rules/*.md`（**`paths:` 必須**） | 特定のファイルに紐づく規則 | 該当ファイルを開いたとき |
| `.agents/skills/` | 手順 | スキルを起動したとき |
| `docs/`・`.agents/learnings/` | 設計・経緯・学び | 必要と判断したとき |

`paths:` を書かない rule は毎セッション読まれる（分けても減らない）。

---

## 出力ルール

- 体言止め・短文。敬語は要らない
- クッション言葉・ぼかし表現を使わない
- 「することができる」→「できる」のように冗長な表現を縮める
- 技術的な正確さは保つ。削るのは飾りだけ
- **変更したら必ず検証する。動くことを確かめるまで完了と見なさない**

---

## よく使うコマンド

**Laravel は Laravel Sail（Docker）で動かし、ホストへ PHP / Node を入れて回さない。**
初回導入・ワークツリーの初期化・ビルド・困ったときは [docs/setup/development.md](docs/setup/development.md)。

```bash
bash scripts/sail-worktree-init.sh        # .env を作り、ほかと重ならないポートを割り当てる（.env があれば何もしない）
./vendor/bin/sail up -d --wait            # 起動。止めるのは ./vendor/bin/sail stop（down -v は DB が消えるので使わない）
./vendor/bin/sail artisan <コマンド>      # composer・npm・php も同じ形。config:cache・optimize は使わない
./vendor/bin/sail npm run build           # CSS を変えたら実行し、public/build もコミットする
./vendor/bin/sail pint                    # 整形（検査は verify.sh の laravel-pint）
```

検証とハーネス:

```bash
python3 .agents/scripts/plans.py lint     # ExecPlan の書式・依存関係・Milestone の検査
python3 .agents/scripts/plans.py status   # ExecPlan ごとの状態（--json・--milestone M1）
python3 .agents/scripts/plans.py graph    # 依存関係
python3 .agents/scripts/plans.py ready    # 着手できる ExecPlan（origin/main 上で判定。先に git fetch。--exclude-in-flight で open PR のあるものも除く）
bash scripts/verify.sh                    # ローカルと CI で共通の検証入口（全スイート。Laravel のスイートは Sail の起動が要る）
bash scripts/verify.sh --group harness    # ハーネスのグループだけ（Sail 不要）。単位の完了にどちらが要るかは required-groups.sh が決める
bash scripts/verify.sh --suite plans-lint # 一部のスイートだけ（複数指定可。--list で名前の一覧）
bash scripts/merge-pr.sh <番号>           # 自律マージ（条件は .agents/knowledge/agent-authority.md。gh pr merge を直接使わない）
bash .agents/skills/execplan-run/unit-start.sh <ExecPlan のパス> <単位番号>  # 単位の開始コミット
bash .agents/skills/execplan-run/required-groups.sh <開始コミット>..HEAD     # 単位の完了に要る検証のグループ（harness / all）
python3 .agents/scripts/github_patrol.py collect    # 巡回の項目の一覧（何も書かない。書くのはスキル github-patrol から）
python3 -m unittest discover -s .agents/scripts/tests -v
bash .claude/scripts/tests/test-block-destructive.sh
bash .claude/scripts/tests/test-conversation-history-guard.sh
bash .claude/scripts/tests/test-hook-entry.sh
```

---

## Claude Code 固有の設定

### フック（`.claude/settings.json` → `.claude/hooks/`）

| フック | いつ | 何をする |
|---|---|---|
| `session-start.sh` | セッション開始 | 直近のコミット5件を表示する |
| `block-destructive.sh` | Bash の前 | `main` / `master` への push と削除、失うもののある `reset --hard`、`git clean -f`、重要なディレクトリの `rm -r`、DB を消すコマンド、別のセッションが使っているワークツリーの削除などを止める。`gh pr merge` などのマージは止めて `scripts/merge-pr.sh` へ誘導し、`merge-pr.sh --human-instructed` は人へ確認する |
| `conversation-history-guard.sh` | Bash・Read の前 | 会話履歴（`.claude/projects/**/*.jsonl`）の読み取りを止める。コンテキストへ二重に載るため |
| `after-commit.sh` | Bash の後 | `git commit` の後に学びの記録を促す（本体は `scripts/after-commit-reminder.sh`） |

- **`block-destructive` は python3 が要る。無ければ全て deny する**（fail-closed）
- **フックの判定・表示を触ったら必ずテストを走らせる**。どれを走らせるかと書き方の規則は `.claude/rules/hooks.md`（CI でも回る）
- 止められたら、理由を読んで別の安全な方法を取る。フックを外して通さない
- Codex など他のエージェントでコミット後のリマインダーを使うときは `bash scripts/setup-git-hooks.sh` を実行する

### スキルとサブエージェント

- スキルの正本は `.agents/skills/`。`.claude/skills` はそこへのシンボリックリンク
- ExecPlan は `execplan-create` で作り、`execplan-update` で記録し、了承済みなら `execplan-run` で自律実行する（実装役 `implementer`・レビュー役 `reviewer` は `.claude/agents/`）
- PR のレビューの指摘と CI の失敗への対応は `github-patrol`（定期実行は `/loop 10m /github-patrol`）
- 進捗と依存関係の正本は ExecPlan（`Depends On`）。マイルストーンの範囲と分割案は `docs/architecture/mvp-implementation-roadmap.md`
- 広い範囲の探索は `explore` サブエージェント（`.claude/agents/explore.md`、読み取り専用）へ任せる

### エージェント権限境界

何を自律的に行ってよいか、何は確認が必要かは
[`.agents/knowledge/agent-authority.md`](.agents/knowledge/agent-authority.md) を参照してください。

---

## エージェント自己改善の仕組み

学びの記録・昇格・棚卸しは `.agents/` ディレクトリ以下の仕組みを使います。
詳細は [`.agents/agent-improvement.md`](.agents/agent-improvement.md) を参照してください。

# 了承済みの ExecPlan を自律実行する execplan-run と検証の入口を用意する

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `.agents/skills/execplan-run/`（新設）・`.claude/agents/implementer.md` と `.claude/agents/reviewer.md`（新設）・`scripts/verify.sh` とそのテスト（新設）・`.github/workflows/harness.yml`・`.github/workflows/claude_hooks.yml`・`.gitignore`・`.agents/PLANS.md`・`.agents/skills/execplan-update/SKILL.md`・`.agents/knowledge/agent-authority.md`・`.agents/knowledge/agent-workflow.md`・`AGENTS.md` の ExecPlans 節・`CLAUDE.md`・`CODEX.md`・`.claude/hooks/block-destructive.py` とそのテスト（U6 の範囲）
Excluded: `.claude/hooks/` の判定ロジックのうち U6 以外の変更、GitHub 同期スクリプト（ExecPlan 005）、Laravel の検証（ExecPlan 006 で入口へ足す）、GitHub の設定変更
レビュー強度: 厳格 — 自律実行の権限と品質ゲートという守りの仕組みそのものを作るため
Milestone: M0
Depends On: 003
Approved: 2026-12-16 yamamoto
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、人が着手を了承した ExecPlan を、AI が `execplan-run` スキルで単位ごとに進められる。各単位では「実装 → 検証 → 独立レビュー → 修正 → 再検証」を回し、検証コマンドの終了コードとレビューの結果が揃ったときだけ単位を完了にする。完了の判断は実装した AI の自己申告に頼らない。

途中で止まっても、別のセッションが ExecPlan とブランチだけを見て続きから再開できる。依存関係が許す ExecPlan どうしは、別々のワークツリーで並行に進められる。人の判断が要る場面では ExecPlan を `paused` にして判断材料を残し、独立して進められる別の作業へ移る。

確認方法: リハーサル用の小さな ExecPlan を一時ブランチで用意し、`execplan-run` で1単位を進める。`Progress` に検証を通したコミットとレビュー結果が記録され、`scripts/verify.sh` の記録ファイルが残る。途中でセッションを終え、新しいセッションで `execplan-run` を呼ぶと、同じ単位の続きから再開する。

## Source Documents

- `AGENTS.md`「ExecPlans」「コミット運用」「GitHub 操作」「エージェント権限と自律度」
- `.agents/knowledge/agent-authority.md`: 自律実行・確認後に実行・禁止の3層、了承済み ExecPlan の範囲でのリモート操作、エスカレーション基準、Safe Authority Loop（ループの終了条件を先に決める）
- `.agents/PLANS.md`: 状態行（`Approved`・`Next Actor`・`Depends On`）、`Progress` の書式、`PR Split`
- `.agents/skills/execplan-create/SKILL.md`・`.agents/skills/execplan-update/SKILL.md`: 作る手順と記録の手順。`execplan-run` はこれらと重複させず、ループの進め方だけを持つ
- ExecPlan 003: `plans.py` の `ready`・`status --json`・`lint`
- `.claude/rules/hooks.md`、`.claude/hooks/block-destructive.py`・`worktree_usage.py`: `main` への push と、使用中のワークツリーの削除を止めるフック
- `.claude/agents/explore.md`: サブエージェント定義の書き方の前例
- `docs/architecture/open-questions.md`: このタスクに影響する `未解決` は無い

## Scope Boundary

やること:

- 検証の共通入口 `scripts/verify.sh`。ローカルと CI が同じものを呼ぶ
- `execplan-run` スキル: ExecPlan の選択、作業ブランチとワークツリーの用意、単位ごとのループ、記録、中断・再開、並行実行の決まり、人への判断依頼
- 実装役 `implementer` とレビュー役 `reviewer` のサブエージェント定義
- 権限規定と関連文書の更新（了承済み ExecPlan の自律範囲を `execplan-run` の手順に結びつける）

やらないこと:

- GitHub Issue・Projects の同期処理（ExecPlan 005）。`execplan-run` は同期スクリプトがあれば呼び、無ければ飛ばしたことを報告に書く
- Laravel 向けの検証（ExecPlan 006 が `scripts/verify.sh` に足す）
- 複数の ExecPlan を1つのセッションで同時に回すオーケストレーション。並行は「ExecPlan ごとに別セッション・別ワークツリー」で行う
- 依存先がマージされる前に着手する積み重ね PR（stacked PR）。依存は `main` に入ってから着手する
- 終了時に未記録の変更を止めるフックなどの追加。手順と検証記録で回し、取りこぼしが繰り返されたら別途検討する

## Open Questions Check

`docs/architecture/open-questions.md` の項目はアプリの設計の論点で、このタスクには影響しない。

## Terminology Check

役割名は「統括役」（`execplan-run` を実行するメインのセッション）、「実装役」（`implementer`）、「レビュー役」（`reviewer`）に統一する。「承認」はクライアントの稼働確認と紛れるため、ExecPlan の着手については「了承」を使う（`Approved` 行の日本語表記）。

## Design Priority

`AGENTS.md -> .agents/knowledge/agent-authority.md -> .agents/PLANS.md -> この ExecPlan`。自律範囲は権限規定より広げない。手順の都合で権限規定を変えたくなったら止めて人に渡す。

## Autonomy and Stop Conditions

AI が仮決めしてよいこと: スキル本文の構成、サブエージェントの返答形式、`verify.sh` の出力形式と記録ファイルの形式、検証スイートの名前、リハーサル用 ExecPlan の内容。

止めて人に渡す条件:

- 権限規定（`agent-authority.md`）の3層の境界を動かす必要が出たとき
- ブランチ保護・必須チェックの設定が要るとき（必要なチェック名を添えて人に渡す）
- リハーサル用 ExecPlan の了承と、途中でのセッションの切り替え（U5。人に依頼して待つ）
- リハーサルで使った一時ブランチ・ワークツリーを消すとき（削除は人の確認を取る）
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる（U1 で作るまでは、ExecPlan 003 の `Quality Gates and Review` のコマンドを使う）。`verify.sh` 自体のテストは、わざと失敗・0件実行・欠落するスイートを用意して、入口が失敗を返すことを確かめる。

レビューの観点:

- 統括役が検証を自分で実行し、実装役の報告をそのまま採用しない手順になっているか
- レビュー役に実装役の説明（なぜそう書いたか）を渡さず、差分・受け入れ条件・制約だけを渡す手順になっているか
- 止める条件・ループの上限・人に渡す材料が具体的か
- 権限規定と食い違う操作（マージ、`main` への push、了承前のリモート操作）が手順に紛れていないか
- 中断時に未コミットの変更や記録漏れが残らない手順か

## Progress

- [ ] U1: `scripts/verify.sh` を作り、既存のフックテスト・`plans.py` のテスト・`plans.py lint` をスイートとして登録し、入口自体のテストを書く。`harness`・`claude_hooks` ワークフローを入口経由にまとめる
- [ ] U2: `implementer` と `reviewer` のサブエージェント定義を作る
- [ ] U3: `execplan-run` スキルを書く（選択・準備・単位ループ・記録・完了・中断・再開・並行・PR の分割・人への依頼）
- [ ] U4: 権限規定・`execplan-update`・`AGENTS.md`・`CLAUDE.md`・`CODEX.md`・`agent-workflow.md` を `execplan-run` に合わせて更新する
- [ ] U5: リハーサル用 ExecPlan で1単位の実行と、中断・別セッションでの再開を通し、結果を `Artifacts and Notes` に残す
- [ ] U6: フック `block-destructive` に、`gh pr merge`・`gh pr ready` の拒否と、`sail artisan …` を `php artisan …` と同じに判定する対応を足し、フックのテストを足す

## Surprises & Discoveries

（まだ無し）

## Decision Log

- Decision: 統括役はメインのセッションが担い、実装役とレビュー役だけをサブエージェントにする。
  Rationale: ExecPlan の更新・コミット・push・同期は1か所で行わないと記録が食い違う。サブエージェントは ExecPlan の状態行と `Progress` を書き換えない。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: レビュー役のモデルは、ExecPlan の `レビュー強度` が厳格なら Fable、標準なら統括役と同じモデルにする。統括役が Agent 呼び出しのモデル指定で切り替え、定義ファイルは1つにする。
  Rationale: メンテナの決定（2026-12-16）。別のモデルにすると、実装役と同じ見落としをしにくい。
  Date/Author: 2026-12-16 / メンテナ決定
- Decision: 単位の完了は「統括役が実行した `verify.sh` が、その単位のコミットで終了コード 0」かつ「レビュー役の指摘のうち修正必須が0件」の両方で判断する。`Progress` にコミットの短縮 SHA とレビュー結果を書く。最終的な合否は PR 上の CI（同じ `verify.sh`）で決まる。
  Rationale: 実装役の自己申告を合否に使わないため。ローカルと CI が同じ入口を使えば、ローカルで通って CI で落ちる差が減る。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: 並行実行の単位は ExecPlan。ExecPlan ごとにブランチ `plan/<連番>-<名前>` とワークツリーを1つ持つ。着手の重複は「リモートに同じ連番のブランチがあるか」で判定し、あれば別の ExecPlan を選ぶ。
  Rationale: 専用のロック機構を作らずに済み、ブランチという既存の事実で判定できる。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: 検証・レビュー・修正のループは1単位あたり3回までにする。超えたら `Status: paused`・`Next Actor: human — <収束しない理由>` にする。
  Rationale: `agent-authority.md` の Safe Authority Loop（ループの終了条件を先に決める）に従う。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）

## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

Tulpa はフリーランスエージェント業務の OSS で、まだアプリのコードは無い。開発は ExecPlan（`.agents/plans/` の Markdown。仕様は `.agents/PLANS.md`）単位で進め、ExecPlan の冒頭の状態行が進捗の正本になる。状態行のうち、この ExecPlan に効くのは次の項目。

- `Status`: `todo` / `in_progress` / `paused` / `done`
- `Approved`: 人が着手を了承した日付と了承者。`未` なら自律実行しない。AI は自分で書き換えない
- `Next Actor`: `AI` か `human — <待っている判断>`
- `Depends On`: 先に `main` へ入っている必要がある ExecPlan の連番
- `レビュー強度`: `標準` / `厳格`

ExecPlan 003 で作る `python3 .agents/scripts/plans.py` は、`lint`（書式検査）、`status --json`（全 ExecPlan の状態）、`ready --json`（`.agents/PLANS.md`「了承の記録と、着手できる ExecPlan」の条件を `main` 上で満たす ExecPlan。了承済みの `todo` は `Next Actor` が `human — 着手の了承` のままでも含む）、`graph` を持つ。

権限は `.agents/knowledge/agent-authority.md` が正本。了承済みの ExecPlan を `execplan-run` で進めるときに限り、トピックブランチへの push、draft PR の作成・更新、同期スクリプト経由の Issue・Projects の更新、進捗コメントを確認なしで行える。マージ、Ready for review 化、GitHub の設定変更、依存パッケージの追加（ExecPlan に書かれていないもの）は人の判断。

Claude Code のフック（`.claude/hooks/`）が、`main` / `master` への push、失うもののある `git reset --hard`、使用中のワークツリーの削除などを止める。フックで止められたら、フックを外さずに別の安全な方法を取る。

既存のテストは `.claude/scripts/tests/test-*.sh`（フック）と、ExecPlan 003 の `.agents/scripts/tests/`（`plans.py`）。CI は `.github/workflows/claude_hooks.yml`（フック関連のパスだけ）と `harness.yml`（すべての PR）。

サブエージェントは `.claude/agents/*.md` に、YAML の前付け（`name`・`description`・`tools`・`model`）と本文で定義する（前例は `explore.md`）。スキルの正本は `.agents/skills/` で、`.claude/skills` はそこへのシンボリックリンク。Codex など Claude Code 以外のエージェントにはサブエージェントが無いことがある。その場合の代替（レビューを別セッションで行う）もスキルに書く。

## Plan of Work

U1: `scripts/verify.sh` は、登録されたスイートを順に実行し、スイートごとの成否・実行件数・所要時間を表示して、1つでも失敗・欠落・0件実行があれば非ゼロで終わる。結果は `.agents/state/verify/latest.json`（`.gitignore` に入れる）に、HEAD のコミット SHA と作業ツリーの未コミット変更の有無とともに書く。未コミットの変更がある状態の結果は、単位の完了の根拠にしない（記録に `dirty: true` が残る）。スイートの登録は `verify.sh` の中の一覧で持ち、後続の ExecPlan が足す。`--suite <名前>`（複数指定可）で一部だけを実行できる。CI の各ジョブも必ず `verify.sh --suite <名前>` を呼び、テストのコマンドをワークフローに直接書かない（ローカルと CI で入口を1つにするため）。`harness` ワークフローはハーネスのスイート（フックのテスト・`plans.py` のテストと `lint`・`verify.sh` 自身のテスト）だけを指定し、Laravel のスイートは ExecPlan 006 の `ci.yml` が指定する。`claude_hooks` ワークフローは `harness` に統合して消すか、残す理由を `Decision Log` に書く。

U2: `implementer` は、統括役から「ExecPlan のパス・単位番号・その単位の受け入れ条件・Scope と Excluded・作業ディレクトリ」を受け取り、その単位だけを実装し、`verify.sh` を実行し、変更したファイルと検証結果と気づいた想定外（`Surprises & Discoveries` の候補）を返す。ExecPlan の状態行と `Progress` は書き換えない。テストの削除・スキップ化・閾値の引き下げをしない。`reviewer` は読み取り専用で、差分（`git diff <単位の開始コミット>..HEAD`）・受け入れ条件・ExecPlan の制約・`AGENTS.md` の原則を受け取り、指摘を「修正必須 / 推奨 / 参考」に分けて、根拠（ファイルと行）を添えて返す。テストを実行してよい。

U3: `execplan-run` スキルの本文は、次の流れを短い手順で書く。

1. 選択: `git fetch` の後、引数で指定された ExecPlan か、`plans.py ready --json` の先頭を選ぶ。`Approved` が `未` なら止める。リモートに同じ連番のブランチがあり、自分の作業でなければ別の ExecPlan を選ぶ
2. 準備: `origin/main` から `plan/<連番>-<名前>` ブランチとワークツリーを作る（再開時は既存のものを使う。PR を分ける ExecPlan は `.agents/PLANS.md`「PR の分け方」のブランチ名と順序に従う）。ワークツリーの初期化（`.env` のポート割り当てなど）は `docs/setup/development.md` に従う。`Status: in_progress`・`Next Actor: AI` にしてコミットし、同期スクリプトがあれば `--plan <連番> --apply` で Issue を作ってから、push して draft PR を作る（本文に AI 作成の明記と、Issue があれば `Closes #<Issue>`）
3. 単位ループ: 未完了の最初の単位について、単位の開始コミットを控える → 実装役に依頼 → 統括役が実装をローカルでコミットする → 統括役がそのコミットで `verify.sh` を実行（未コミットの変更が無い状態で `dirty: false` の記録を残す）→ レビュー役に `<開始コミット>..HEAD` の差分で依頼（モデルは `レビュー強度` で選ぶ）→ 修正必須があれば実装役に修正を依頼し、修正もコミットしてから再検証・再レビュー（3回まで）→ 通ったら `execplan-update` の書式で `Progress` を記録して別のコミットにし、push する
4. 記録: 想定外は `Surprises & Discoveries`、仮決めは `Decision Log` にその場で書く
5. 同期: `.agents/scripts/github_sync.py` があれば、状態が変わるたびに `--plan <自分の連番> --apply` で実行する（ExecPlan 005）。他の ExecPlan は同期しない（作業ブランチ上の他の ExecPlan は古い写しのため）。無ければ飛ばし、飛ばしたことを報告に書く
6. 完了: 全単位が終わったら `verify.sh` を全スイートで実行し、`Status: done`・`Next Actor: なし` にし、`Outcomes & Retrospective` を書いて push する。Ready for review 化とマージは人が行う
7. 中断・判断待ち: `Progress` を最新にし、`Status: paused` と `Next Actor` を書き、判断に要る材料（選択肢・推奨・影響）を ExecPlan と PR に残してコミット・push する。その後 `plans.py ready` で次の ExecPlan があれば続ける
8. 再開: `in_progress` か `paused` の ExecPlan について、ブランチとワークツリーを見つけ、`git status --short` と `Progress` と最新のコミットを照合してから、未完了の最初の単位に戻る。未コミットの変更は捨てずに中身を確かめる
9. 並行: 別の ExecPlan を同時に進めるときは、別のセッションで同じスキルを呼ぶ。同じワークツリーを2つのセッションで使わない
10. PR の分割: `## PR Split` のある ExecPlan は、PR ごとの最後の単位で `Status: paused`・`Next Actor: human — PR<n> のレビューとマージ` にして止め、マージ後に `origin/main` から次の PR のブランチを切って再開する（`.agents/PLANS.md`「PR の分け方」）

U4: 権限規定の「了承済み ExecPlan の範囲でのリモート操作」から `execplan-run` の手順へリンクし、`execplan-update` と `execplan-run` の責務の境目（記録の書き方は `execplan-update`、ループと判断は `execplan-run`）を両方に書く。`CLAUDE.md` の予定コマンド欄の `verify.sh` を実在のコマンドへ移し、`CODEX.md` にサブエージェントが無い場合の進め方を1行で書く。

U5: リハーサル用の ExecPlan（例: `scripts/` に小さなシェル関数とテストを足すだけのもの）を一時ブランチで作り、人の了承を得て `execplan-run` を通す。1単位目の途中でセッションを終え、新しいセッションで再開できることを確かめる。リハーサルのブランチは `main` に入れない。リハーサル用 ExecPlan の連番は `900` 番台を使い（一時ブランチ限り）、実在の ExecPlan の連番と重ならないようにする。了承は、人が一時ブランチ上の `Approved` に書くことで代える（リハーサル限りの例外として `Decision Log` に書く）。

U6: 権限規定で人が行うと決めた操作（マージ・Ready for review 化）を、文書だけでなくフックで止める。`gh pr merge` と `gh pr ready` を deny にする。M1 では `artisan` を Sail 経由（`./vendor/bin/sail artisan`・`sail artisan`）で呼ぶため、既存の `check_artisan` の判定（`config:cache`・`optimize` の拒否など）を Sail 経由にも効かせる。`.claude/rules/hooks.md` に従ってテストを足す。

## Concrete Steps

作業ディレクトリはこの ExecPlan のワークツリーのルート。

    bash scripts/verify.sh
    # → スイートごとに PASS と実行件数、最後に「全スイート通過」と終了コード 0
    # → .agents/state/verify/latest.json に HEAD の SHA と結果が書かれる

    bash scripts/verify.sh --suite plans-lint
    # → そのスイートだけを実行する

    bash scripts/tests/test-verify.sh
    # → 失敗・0件・欠落のスイートで verify.sh が非ゼロを返すことを確かめるテストが通る

## Validation and Acceptance

- [U1] 失敗するスイート・テストを0件しか実行しないスイート・登録されているのに実行ファイルが無いスイートのそれぞれで、`verify.sh` が非ゼロで終わり、どのスイートが原因かを表示する（`scripts/tests/test-verify.sh` で確かめる）
- [U1] すべて通るとき `verify.sh` が終了コード 0 で終わり、`.agents/state/verify/latest.json` に HEAD の SHA・`dirty` の値・スイートごとの結果が書かれる。`git status` に `latest.json` が出ない
- [U1] PR で `harness` ワークフローが `verify.sh` を呼んで成功する。フックのテストもその中で実行されている（ジョブのログで件数を確かめる）
- [U2] `.claude/agents/implementer.md` と `reviewer.md` があり、`reviewer` の `tools` に編集系のツールが含まれない
- [U3] `.agents/skills/execplan-run/SKILL.md` があり、Claude Code で `/execplan-run` として呼び出せる（スキル一覧に出る）
- [U3] スキル本文に、選択・準備・単位ループ・記録・同期・完了・中断・再開・並行・PR の分割の手順と、ループ上限と止める条件がある（レビュー役が本文と権限規定を照合して食い違いが無いと返す）
- [U4] `agent-authority.md`・`execplan-update`・`execplan-run` の三者で、リモート操作の範囲と記録の責務が同じ内容で書かれている（レビュー役が照合する）。`plans.py lint` が通る
- [U5] リハーサル ExecPlan の1単位が完了し、その `Progress` 行に完了時刻・検証を通したコミットの SHA・レビュー結果が書かれている。そのコミットで `verify.sh` を実行し直すと終了コード 0 になる
- [U5] 1単位目の途中でセッションを終えた後、新しいセッションで `execplan-run` を呼ぶと、同じブランチ・ワークツリーで同じ単位から再開し、完了済みの単位をやり直さない
- [U6] フックのテストで、`gh pr merge 5`・`gh pr ready 5`・`./vendor/bin/sail artisan config:cache`・`sail artisan optimize` が deny になり、`gh pr view 5`・`./vendor/bin/sail artisan migrate` は deny にならない。`bash .claude/scripts/tests/test-block-destructive.sh` が通る

## Idempotence and Recovery

`verify.sh` は検証を実行して記録を上書きするだけで、何度実行しても安全。`execplan-run` の準備手順は、ブランチ・ワークツリー・draft PR が既にあれば作らずに使う。

中断後の再開: ブランチ `plan/004-execplan-run` とそのワークツリーで、`Progress` の未完了の最初の単位から再開する。U5 のリハーサル用ブランチは一時物で、`main` に入れない。消すときは人の確認を取る。

## Artifacts and Notes

（U5 のリハーサルの記録をここに残す）

## Interfaces and Dependencies

bash、python3、git、Claude Code の Agent（サブエージェント）機能。GitHub CLI `gh`（draft PR の作成。認証は人が済ませておく）。

`scripts/verify.sh` の外部仕様:

    bash scripts/verify.sh [--suite <名前>]...
    終了コード: 0 = 全スイート通過 / 1 = 失敗あり / 2 = 使い方の誤り
    記録: .agents/state/verify/latest.json
      { "sha": "<HEAD>", "dirty": false, "started_at": "…", "suites": [
          { "name": "hooks", "status": "pass", "tests": 598, "seconds": 41.2 } ] }

スイートは「実行コマンド」と「実行件数の取り出し方」の組で登録する。件数を取れないスイートは登録できない（0件実行を見逃さないため）。ExecPlan 006 が Laravel のスイート（Pint・Larastan・Pest・Browser・生成物の差分）を足す。

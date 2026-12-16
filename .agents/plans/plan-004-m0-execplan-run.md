# 了承済みの ExecPlan を自律実行する execplan-run と検証の入口を用意する

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `.agents/skills/execplan-run/`（新設）・`.agents/scripts/plans.py` とそのテスト（U1 の検査件数の出力と U3 の範囲）・`.claude/agents/implementer.md` と `.claude/agents/reviewer.md`（新設）・`scripts/verify.sh` とそのテスト（新設）・`.github/workflows/harness.yml`・`.github/workflows/claude_hooks.yml`・`.gitignore`・`.agents/PLANS.md`・`.agents/skills/execplan-update/SKILL.md`・`.agents/knowledge/agent-authority.md`・`.agents/knowledge/agent-workflow.md`・`AGENTS.md` の ExecPlans 節と GitHub 操作の節・`docs/context-loading-guide.md`・`CLAUDE.md`・`CODEX.md`・`.claude/hooks/block-destructive.py` とそのテスト（U6 の範囲）
Excluded: `.claude/hooks/` の判定ロジックのうち U6 以外の変更、GitHub 同期スクリプト（ExecPlan 005）、Laravel の検証（ExecPlan 006 で入口へ足す）、GitHub の設定変更
レビュー強度: 厳格 — 自律実行の権限と品質ゲートという守りの仕組みそのものを作るため
Milestone: M0
Depends On: 003
Approved: 2026-12-17 yamamoto
Next Actor: AI
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、人が着手を了承した ExecPlan を、AI が `execplan-run` スキルで単位ごとに進められる。各単位では「実装 → コミット → 検証 → 独立レビュー → 修正 → 再検証」を回し、検証コマンドの終了コードとレビューの結果が揃ったときだけ単位を完了にする。完了の判断は、統括役が自分で実行した検証とレビュー役の結果で行い、実装役の申告をそのまま使わない（統括役の記録の正しさは、PR 上の CI が同じ `verify.sh` を実行して裏づける）。

途中で止まっても、別のセッションが ExecPlan とブランチだけを見て続きから再開できる。依存関係が許す ExecPlan どうしは、別々のワークツリーで並行に進められる。人の判断が要る場面では ExecPlan を `paused` にして判断材料を残し、独立して進められる別の作業へ移る。

確認方法: `bash scripts/verify.sh` が全スイートを実行して終了コード 0 を返し、`python3 .agents/scripts/plans.py ready --json --exclude-in-flight` が作業中の ExecPlan を除いた一覧を返す。スキル全体の通し（1単位の実行と、中断・別セッションでの再開）は、この ExecPlan の後に最初に `execplan-run` で進める ExecPlan（005）の最初の単位で確かめ、その ExecPlan の `Artifacts and Notes` に残す。リハーサル用の一時ブランチや、ブランチ上の了承という抜け道を作らないため。

## Source Documents

- `AGENTS.md`「ExecPlans」「コミット運用」「GitHub 操作」「エージェント権限と自律度」
- `.agents/knowledge/agent-authority.md`: 自律実行・確認後に実行・禁止の3層、了承済み ExecPlan の範囲でのリモート操作、エスカレーション基準、Safe Authority Loop（ループの終了条件を先に決める）
- `.agents/PLANS.md`: 「状態の表」（ref ごとの正本・許される組・遷移・着手できる ExecPlan と再開・了承の効力）、「導入期の規則」（この ExecPlan 自体の進め方）、`Progress` の書式、「PR の分け方」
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

この ExecPlan 自体は `execplan-run` が無い状態で進めるので、`.agents/PLANS.md`「導入期の規則」の ExecPlan 004 の項に従う。

AI が仮決めしてよいこと: スキル本文の構成、サブエージェントの返答形式、`verify.sh` の出力形式と記録ファイルの形式、検証スイートの名前。

止めて人に渡す条件:

- 権限規定（`agent-authority.md`）の3層の境界を動かす必要が出たとき
- ブランチ保護・必須チェックの設定が要るとき（必要なチェック名を添えて人に渡す）
- 状態の表（`.agents/PLANS.md`）に無い組・遷移が要るとき（表を変えるのは人の判断）
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる（U1 で作るまでは `.agents/PLANS.md`「導入期の規則」のコマンド）。`verify.sh` 自体のテストは、失敗・0件・欠落するスイートをフィクスチャで用意して、入口が失敗を返すことを確かめる。

レビューの観点:

- 統括役が検証を自分で実行し、実装役の報告をそのまま採用しない手順になっているか
- レビュー役に実装役の説明（なぜそう書いたか）を渡さず、差分・受け入れ条件・制約だけを渡す手順になっているか
- 止める条件・ループの上限・人に渡す材料が具体的か
- 権限規定と食い違う操作（マージ、`main` への push、了承前のリモート操作）が手順に紛れていないか
- 中断時に未コミットの変更や記録漏れが残らない手順か
- スキル本文の状態の扱いが `.agents/PLANS.md`「状態の表」を書き写さず、指していて、表に無い遷移を作っていないか
- スキルに、選択・準備・単位ループ・記録・同期・完了・`done` の後の指摘対応・中断・再開・並行・PR の分割の手順と、ループ上限と止める条件があるか
- `agent-authority.md`・`execplan-update`・`execplan-run` の三者で、リモート操作の範囲と記録の責務が食い違っていないか

## Progress

- [ ] U1: `scripts/verify.sh` を作り、既存のフックテスト・`plans.py` のテスト・`plans.py lint` をスイートとして登録し、入口自体のテストを書く。`harness`・`claude_hooks` ワークフローを入口経由にまとめる
- [ ] U2: `implementer` と `reviewer` のサブエージェント定義を作る
- [ ] U3: `plans.py ready` に `--exclude-in-flight` を足し、作業中（open PR のある）ExecPlan を除けるようにする。テストは `gh` の出力をフィクスチャで差し替えて書く
- [ ] U4: `execplan-run` スキルを書く（選択・準備・単位ループ・記録・完了・中断・再開・並行・PR の分割・人への依頼）
- [ ] U5: 権限規定・`execplan-update`・`AGENTS.md`・`CLAUDE.md`・`CODEX.md`・`agent-workflow.md` を `execplan-run` に合わせて更新する
- [ ] U6: フック `block-destructive` に、`gh pr merge`（`gh api` 経由のマージを含む）で人に確認を求める（ask）対応と、`sail artisan …` を `php artisan …` と同じに判定する対応を足し、フックのテストを足す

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
- Decision: 並行実行の単位は ExecPlan。ExecPlan ごとに作業ブランチとワークツリーを1つ持つ。作業中かどうかは、作業ブランチを head とする open PR の有無で判定する（`.agents/PLANS.md`「状態の表」）。
  Rationale: メンテナの決定（2026-12-16）。`main` の ExecPlan を正本のまま保ち、専用のロック機構を作らずに、GitHub 上の既存の事実で判定できる。着手の最初のコミットで draft PR を作るので、作業中は必ず open PR を持つ。
  Date/Author: 2026-12-16 / メンテナ決定
- Decision: スキル全体の通し（実行・中断・再開）は、リハーサル用の一時 ExecPlan ではなく、次に進める実在の ExecPlan（005）の最初の単位で確かめる。
  Rationale: 一時ブランチ上の了承という抜け道と、一時ブランチの削除（人の確認が要る）を作らないため。機械で確かめられる部分（選択・作業中の除外・検証の入口）はこの ExecPlan のテストで確かめる。
  Date/Author: 2026-12-16 / Claude（独立レビューの指摘による）
- Decision: 検証・レビュー・修正のループは1単位あたり3回までにする。超えたら `Status: paused`・`Next Actor: human — <収束しない理由>` にする。
  Rationale: `agent-authority.md` の Safe Authority Loop（ループの終了条件を先に決める）に従う。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）

- Decision: AI は、人が PR ごとに「マージして」と指示したときだけマージしてよい（必須チェックの成功・未解決スレッド0件を確かめ、merge commit で）。U6 のフックは `gh pr merge` を deny ではなく ask にする。
  Rationale: メンテナの決定（2026-12-17）。受け入れ条件の緩和に当たるため、この指示を再了承として扱う（`.agents/PLANS.md`「了承の効力」）。フックは指示の有無を判定できないので、実行の直前に人が承認する形にした。
  Date/Author: 2026-12-17 / メンテナ決定
## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

Tulpa はフリーランスエージェント業務の OSS で、まだアプリのコードは無い。開発は ExecPlan（`.agents/plans/` の Markdown。仕様は `.agents/PLANS.md`）単位で進め、ExecPlan の冒頭の状態行が進捗の正本になる。状態の意味・遷移・どの ref が正本かは `.agents/PLANS.md`「状態の表」だけが定義する。スキルはそこを指し、書き写さない。

ExecPlan 003 で作った `python3 .agents/scripts/plans.py` は、`lint`（書式検査）、`status --json`（全 ExecPlan の状態）、`ready --json`（`.agents/PLANS.md`「着手できる ExecPlan と再開」のうち git だけで判定できる条件を `origin/main` 上で満たす ExecPlan）、`graph` を持つ。

権限は `.agents/knowledge/agent-authority.md` が正本。了承済みの ExecPlan を `execplan-run` で進めるときに限り、トピックブランチへの push、draft PR の作成・更新、同期スクリプト経由の Issue・Projects の更新、進捗コメントを確認なしで行える。マージは人の PR ごとの指示があるときだけ（条件は権限規定）。GitHub の設定変更、依存パッケージの追加（ExecPlan に書かれていないもの）は人の判断。PR は作業中は draft、全単位の完了で `execplan-run` が Ready for review にする。

Claude Code のフック（`.claude/hooks/`）が、`main` / `master` への push、失うもののある `git reset --hard`、使用中のワークツリーの削除などを止める。フックで止められたら、フックを外さずに別の安全な方法を取る。

既存のテストは `.claude/scripts/tests/test-*.sh`（フック）と、ExecPlan 003 の `.agents/scripts/tests/`（`plans.py`）。CI は `.github/workflows/claude_hooks.yml`（フック関連のパスだけ）と `harness.yml`（すべての PR）。

サブエージェントは `.claude/agents/*.md` に、YAML の前付け（`name`・`description`・`tools`・`model`）と本文で定義する（前例は `explore.md`）。スキルの正本は `.agents/skills/` で、`.claude/skills` はそこへのシンボリックリンク。Codex など Claude Code 以外のエージェントにはサブエージェントが無いことがある。その場合の代替（レビューを別セッションで行う）もスキルに書く。

## Plan of Work

U1: `scripts/verify.sh` は、登録されたスイートを順に実行し、スイートごとの成否・検査件数・所要時間を表示して、1つでも失敗・欠落・0件があれば非ゼロで終わる。検査件数は、テストのスイートなら実行したテストの数、検査のスイート（`plans.py lint`・後の Pint・Larastan・生成物の差分など）なら検査した対象（ExecPlan・ファイル）の数で、どちらも0なら失敗にする。結果は `.agents/state/verify/<SHA>.json` と `latest.json`（どちらも `.gitignore` に入れる）に、HEAD のコミット SHA と作業ツリーの未コミット変更の有無とともに書く。未コミットの変更がある状態の結果は、単位の完了の根拠にしない（記録に `dirty: true` が残る）。スイートの登録は `verify.sh` の中の一覧で持ち、後続の ExecPlan が足す。`--suite <名前>`（複数指定可）で一部だけを実行できる。スイートの一覧は環境変数で別のファイルに差し替えられるようにし、`verify.sh` 自身のテストはフィクスチャの一覧で `verify.sh` を呼ぶ（全スイートの実行から自分自身を再帰で呼ばない）。`plans.py lint` は成功時に検査した ExecPlan の数を出す（件数の取り出しに使う）。CI の各ジョブも必ず `verify.sh --suite <名前>` を呼び、テストのコマンドをワークフローに直接書かない（ローカルと CI で入口を1つにするため）。`harness` ワークフローはハーネスのスイート（フックのテスト・`plans.py` のテストと `lint`・`verify.sh` 自身のテスト）だけを指定し、Laravel のスイートは ExecPlan 006 の `ci.yml` が指定する。`claude_hooks` ワークフローは `harness` に統合して消すか、残す理由を `Decision Log` に書く。

U2: `implementer` は、統括役から「ExecPlan のパス・単位番号・その単位の受け入れ条件・Scope と Excluded・作業ディレクトリ」を受け取り、その単位だけを実装し、`verify.sh` を実行し、変更したファイルと検証結果と気づいた想定外（`Surprises & Discoveries` の候補）を返す。ExecPlan の状態行と `Progress` は書き換えない。テストの削除・スキップ化・閾値の引き下げをしない。`reviewer` は読み取り専用で、差分（`git diff <単位の開始コミット>..HEAD`）・受け入れ条件・ExecPlan の制約・`AGENTS.md` の原則を受け取り、指摘を「修正必須 / 推奨 / 参考」に分けて、根拠（ファイルと行）を添えて返す。テストを実行してよい。

U3: `plans.py ready` に `--exclude-in-flight` を足す。open PR を全件（`gh pr list` の既定の上限 30 件で切らず、ページングするか十分大きな `--limit` で取得し、取得件数が上限に達したらエラーにする）取得した結果（`headRefName`・`isCrossRepository`）から、同じリポジトリ（`isCrossRepository` が false）で head が `plan/{連番3桁}-` で始まる open PR を持つ ExecPlan を除く。`gh` が無い・認証が無い・失敗したときは、作業中を判定できないので終了コード 2 で止める（作業中を見落として重複着手しないため）。テストでは、`gh` の出力を環境変数で指定したフィクスチャファイルに差し替える。

U4: `execplan-run` スキルの本文は、次の流れを短い手順で書く。

1. 選択: `git fetch` の後、引数で連番が指定されればその ExecPlan、無ければ `plans.py ready --json --exclude-in-flight` の先頭を選ぶ。了承は `origin/main` 上の `Approved` だけで判断し、`未` なら止める。指定された ExecPlan に open PR があれば、新しく始めずに再開（8）へ進む。open PR が無ければ、指定が無いときと同じ着手の条件（`plans.py ready --json` にその連番が含まれること）を確かめ、含まれなければ理由を示して止める。指定が無いときは作業中の ExecPlan を選ばない（`.agents/PLANS.md`「着手できる ExecPlan と再開」）
2. 準備: `origin/main` から作業ブランチ（名前は `.agents/PLANS.md`「ExecPlanの保存場所」の規則でファイル名から導く）とワークツリーを作る。ワークツリーの初期化（`.env` のポート割り当てなど）は ExecPlan 006 が `docs/setup/development.md` に書く。それまでは初期化は要らない。同じ名前のブランチが open PR 無しでリモートに残っていれば、作らずに止めて人に渡す（`.agents/PLANS.md`「PR を閉じてやり直す」）。状態を着手の遷移（`.agents/PLANS.md`「状態の表」）どおりに変えてコミットし、同期スクリプトがあれば `--plan <連番> --apply` で Issue を作ってから、**すぐ push して draft PR を作る**（本文に AI 作成の明記と、Issue があれば `Closes #<Issue>`。`ai-generated` ラベルを付ける）。draft PR が作業中の印になる
3. 単位ループ: 未完了の最初の単位について、単位の開始コミットを控える → 実装役に依頼 → 統括役が実装をローカルでコミットする → 統括役がそのコミットで `verify.sh` を実行（未コミットの変更が無い状態で `dirty: false` の記録を残す）→ レビュー役に `<開始コミット>..HEAD` の差分で依頼（モデルは `レビュー強度` で選ぶ）→ 修正必須があれば実装役に修正を依頼し、修正もコミットしてから再検証・再レビュー（3回まで）→ 通ったら `execplan-update` の書式で `Progress` を記録して別のコミットにし、push する
4. 記録: 想定外は `Surprises & Discoveries`、仮決めは `Decision Log` にその場で書く
5. 同期: `.agents/scripts/github_sync.py` があれば、状態が変わるたびに `--plan <自分の連番> --apply` で実行する（ExecPlan 005）。他の ExecPlan は同期しない（作業ブランチ上の他の ExecPlan は古い写しのため）。無ければ飛ばし、飛ばしたことを報告に書く
6. 完了: 全単位が終わったら `verify.sh` を全スイートで実行し、完了の遷移どおりに状態を変え、`Outcomes & Retrospective` を書いて push し、PR を Ready for review にする（Codex の自動レビューが始まる）。自律ではマージしない。人に「マージして」と指示されたら、権限規定の条件を確かめてからマージする
6a. `done` の後のレビュー指摘: 人の依頼で同じ作業ブランチで直す。状態の扱いは `.agents/PLANS.md`「状態の表」の該当行に従う
7. 中断・判断待ち: `Progress` を最新にし、`Status: paused` と `Next Actor` を書き、判断に要る材料（選択肢・推奨・影響）を ExecPlan と PR に残してコミット・push する。その後 `plans.py ready --exclude-in-flight` で次の ExecPlan があれば続ける
8. 再開: 人が連番を指定したときだけ行う。その ExecPlan の open PR のブランチとワークツリーを見つけ（ワークツリーが無ければ作る。別のセッションが使っているワークツリーは使わない）、`paused`・`human` なら人の判断を確かめて記録し（`.agents/PLANS.md`「着手できる ExecPlan と再開」）、`git status --short` と `Progress` と最新のコミットを照合してから、未完了の最初の単位に戻る。未コミットの変更は捨てずに中身を確かめる
9. 並行: 別の ExecPlan を同時に進めるときは、別のセッションで同じスキルを呼ぶ。同じワークツリーを2つのセッションで使わない
10. PR の分割: `## PR Split` のある ExecPlan は `.agents/PLANS.md`「PR の分け方」に従う。PR<n> がマージされると `main` 上で `paused`・`AI` になり、`ready` に現れるので、次の PR のブランチを `origin/main` から切って続ける

U5: 権限規定の「了承済み ExecPlan の範囲でのリモート操作」から `execplan-run` の手順へリンクし、`execplan-update` と `execplan-run` の責務の境目（記録の書き方は `execplan-update`、ループと判断は `execplan-run`）を両方に書く。`CLAUDE.md` の予定コマンド欄の `verify.sh` を実在のコマンドへ移し、`CODEX.md` にサブエージェントが無い場合の進め方を1行で書く。

U6: マージは人の指示があるときだけ行う操作なので、フックでも人の確認を挟む。`gh pr merge` と、`gh api` で同じ操作をするもの（`pulls/<番号>/merge` への書き込み、GraphQL の `mergePullRequest`）に ask（Claude Code が人に確認を求める）を返す。フックは指示の有無を判定できないため、deny にせず、実行の直前に人が承認する形にする。Ready for review 化は `execplan-run` が行う操作なので止めない。フックは Claude Code にだけ効く安全網で、権限の境界そのものは `agent-authority.md` が持つ（Codex などには効かないことを `agent-authority.md` に書く）。M1 では `artisan` を Sail 経由（`./vendor/bin/sail artisan`・`sail artisan`）で呼ぶため、既存の `check_artisan` の判定（`config:cache`・`optimize` の拒否など）を Sail 経由にも効かせる。`.claude/rules/hooks.md` に従ってテストを足す。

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
- [U3] フィクスチャで `plan/005-…` を head とする open PR があるとき、`plans.py ready --json --exclude-in-flight` が 005 を返さず、`--exclude-in-flight` を付けないと返す
- [U3] 31件以上の open PR を返すフィクスチャで、31件目以降にある作業中の ExecPlan も除かれる
- [U3] `gh` の失敗をフィクスチャで再現すると、`--exclude-in-flight` 付きの `ready` が終了コード 2 で止まる。`python3 -m unittest discover -s .agents/scripts/tests` が通る
- [U4] `test -f .claude/skills/execplan-run/SKILL.md` が成功し（`.agents/skills/` へのシンボリックリンク経由）、前付けの `name` が `execplan-run`
- [U5] `grep -rn "ExecPlan 004 で用意する" AGENTS.md CLAUDE.md CODEX.md .agents docs --exclude-dir=plans` が何も返さない（用意したものを未来形で書いた注記が残っていない）。`plans.py lint` が通る
- [U6] フックのテストで、`gh pr merge 5 --merge`・`gh api -X PUT repos/o/r/pulls/5/merge`・`gh api graphql -f query='mutation{mergePullRequest(…)}'` が ask になり、`./vendor/bin/sail artisan config:cache`・`sail artisan optimize` が deny になり、`gh pr view 5`・`gh pr ready 5`・`./vendor/bin/sail artisan migrate` は deny にも ask にもならない。`bash .claude/scripts/tests/test-block-destructive.sh` が通る

## Idempotence and Recovery

`verify.sh` は検証を実行して記録を上書きするだけで、何度実行しても安全。`execplan-run` の準備手順は、open PR のある作業ブランチとそのワークツリーが既にあれば作らずに使う。open PR の無い同名のブランチが残っていれば使わずに止める（`.agents/PLANS.md`「状態の表」の「PR を閉じてやり直す」）。

中断後の再開: この ExecPlan の作業ブランチとそのワークツリーで、`Progress` の未完了の最初の単位から再開する。

## Artifacts and Notes

（まだ無し）

## Interfaces and Dependencies

bash、python3、git、Claude Code の Agent（サブエージェント）機能。GitHub CLI `gh`（draft PR の作成。認証は人が済ませておく）。

`scripts/verify.sh` の外部仕様:

    bash scripts/verify.sh [--suite <名前>]...
    終了コード: 0 = 全スイート通過 / 1 = 失敗あり / 2 = 使い方の誤り
    記録: .agents/state/verify/latest.json
      { "sha": "<HEAD>", "dirty": false, "started_at": "…", "suites": [
          { "name": "hooks", "status": "pass", "count": 598, "seconds": 41.2 } ] }

スイートは「実行コマンド」と「検査件数の取り出し方」の組で登録する。検査件数はテストの数か、検査した対象（ExecPlan・ファイル）の数。件数を取れないスイートは登録できない（0件を見逃さないため）。ExecPlan 006 が Laravel のスイート（Pint・Larastan・Pest・Browser・生成物の差分）を足す。

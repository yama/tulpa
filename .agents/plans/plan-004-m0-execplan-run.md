# 了承済みの ExecPlan を自律実行する execplan-run と検証の入口を用意する

Status: done
Autonomy Level: B（実行＋報告）
Scope: `.agents/skills/execplan-run/`（新設）・`.agents/scripts/plans.py` とそのテスト（U1 の検査件数の出力と U3 の範囲）・`.claude/agents/implementer.md` と `.claude/agents/reviewer.md`（新設）・`scripts/verify.sh` とそのテスト（新設）・`.github/workflows/harness.yml`・`.github/workflows/claude_hooks.yml`・`.gitignore`・`.agents/PLANS.md`・`.agents/skills/execplan-update/SKILL.md`・`.agents/skills/execplan-create/SKILL.md`・`.agents/knowledge/agent-authority.md`・`.agents/knowledge/agent-workflow.md`・`AGENTS.md` の ExecPlans 節と GitHub 操作の節・`docs/context-loading-guide.md`・`CLAUDE.md`・`CODEX.md`・`.claude/hooks/block-destructive.py`・`.claude/hooks/block-destructive.sh` とそのテスト（U4 の範囲）・`scripts/merge-pr.sh` とそのテスト（新設。U4）
Excluded: `.claude/hooks/` の判定ロジックのうち U4 以外の変更、GitHub 同期スクリプト（ExecPlan 005）、Laravel の検証（ExecPlan 006 で入口へ足す）、GitHub の設定変更
レビュー強度: 厳格 — 自律実行の権限と品質ゲートという守りの仕組みそのものを作るため
Milestone: M0
Depends On: 003
Approved: 2026-12-18 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、了承済みの ExecPlan を、AI が `execplan-run` スキルで単位ごとに進められる。各単位では「実装 → コミット → 検証 → 独立レビュー → 修正 → 再検証」を回し、検証コマンドの終了コードとレビューの結果が揃ったときだけ単位を完了にする。完了の判断は、統括役が自分で実行した検証とレビュー役の結果で行い、実装役の申告をそのまま使わない（統括役の記録の正しさは、PR 上の CI が同じ `verify.sh` を実行して裏づける）。

途中で止まっても、別のセッションが ExecPlan とブランチだけを見て続きから再開できる。依存関係が許す ExecPlan どうしは、別々のワークツリーで並行に進められる。人の判断が要る場面では ExecPlan を `paused` にして判断材料を残し、独立して進められる別の作業へ移る。

確認方法: `bash scripts/verify.sh` が全スイートを実行して終了コード 0 を返し、`python3 .agents/scripts/plans.py ready --json --exclude-in-flight` が作業中の ExecPlan を除いた一覧を返す。スキル全体の通し（1単位の実行と、中断・別セッションでの再開）は、この ExecPlan の後に最初に `execplan-run` で進める ExecPlan（005）の最初の単位で確かめ、その ExecPlan の `Artifacts and Notes` に残す。リハーサル用の一時ブランチや、ブランチ上の了承という抜け道を作らないため。

## Source Documents

- `AGENTS.md`「ExecPlans」「コミット運用」「GitHub 操作」「エージェント権限と自律度」
- `.agents/knowledge/agent-authority.md`: 「人が決めること」「自律マージの条件」、自律実行・確認後に実行・禁止の3層、エスカレーション基準、Safe Authority Loop（ループの終了条件を先に決める）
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

- 権限規定（`agent-authority.md`）の「人が決めること」「自律マージの条件」を動かす必要が出たとき
- ブランチ保護・必須チェックの設定が要るとき（必要なチェック名を添えて人に渡す）
- 状態の表（`.agents/PLANS.md`）に無い組・遷移が要るとき（表を変えるのは人の判断）
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる（U1 で作るまでは `.agents/PLANS.md`「導入期の規則」のコマンド）。`verify.sh` 自体のテストは、失敗・0件・欠落するスイートをフィクスチャで用意して、入口が失敗を返すことを確かめる。

レビューの観点:

- 統括役が検証を自分で実行し、実装役の報告をそのまま採用しない手順になっているか
- レビュー役に実装役の説明（なぜそう書いたか）を渡さず、差分・受け入れ条件・制約だけを渡す手順になっているか
- 止める条件・ループの上限・人に渡す材料が具体的か
- 権限規定と食い違う操作（条件を確かめないマージ、`main` への push、了承前のリモート操作）が手順に紛れていないか
- `merge-pr.sh` が条件のどれか1つでも欠けたらマージせず、欠けた条件を表示するか（条件ごとに欠けたフィクスチャで確かめる）
- 完了時の独立レビューに、閉じたレビュースレッドとその対応（直した／直さない理由）が渡り、不当な見送りを修正必須にする手順になっているか
- 中断時に未コミットの変更や記録漏れが残らない手順か
- スキル本文の状態の扱いが `.agents/PLANS.md`「状態の表」を書き写さず、指していて、表に無い遷移を作っていないか
- スキルに、選択・準備・単位ループ・記録・同期・完了・`done` の後の指摘対応・中断・再開・並行・PR の分割・判断のまとめの手順と、ループ上限と止める条件があるか
- `agent-authority.md`・`execplan-update`・`execplan-run` の三者で、リモート操作の範囲と記録の責務が食い違っていないか

## Progress

- [x] U1: （2026-12-17 20:10 JST）`scripts/verify.sh` を作り、既存のフックテスト・`plans.py` のテスト・`plans.py lint` をスイートとして登録し、入口自体のテストを書く。`harness`・`claude_hooks` ワークフローを入口経由にまとめる。一部の実行は `latest-partial.json` にだけ書き、実行中に HEAD か作業ツリーが変われば失敗にする。`claude_hooks` は残した（`Decision Log`）。検証: `scripts/verify.sh` 全スイート通過（b41fcb4、dirty: false。フック 532・75・8 件、`plans.py` のテスト 126 件、lint 4 件、`test-verify.sh` 41 件）。CI の `harness` でも同じ6スイートの件数をジョブのログで確かめた（50fc59c）。レビュー: 1回目 修正必須0・推奨4（直した）、2回目 修正必須0・推奨0
- [x] U2: （2026-12-17 21:00 JST）`implementer` と `reviewer` のサブエージェント定義を作る。`reviewer` の `tools` は `Read, Grep, Glob, Bash`（編集系なし）。実装役は ExecPlan のファイルを書き換えず、レビュー役は全スイートの `verify.sh` を走らせない。検証: `scripts/verify.sh` 全スイート通過（8238101、dirty: false）。レビュー: 1回目 修正必須1・推奨4（直した。1件は U5 用に Surprises へ）、2回目 修正必須0・推奨0
- [x] U3: （2026-12-17 22:30 JST）`plans.py ready` に `--exclude-in-flight` を足し、作業中（open PR のある）ExecPlan を除けるようにする。テストは `gh` の出力をフィクスチャで差し替えて書く。`gh` の不在・失敗・時間切れ・不正な出力・上限到達は終了コード 2。`lint` は厳格で了承者が `AI` で始まるものをエラーにする。検証: `scripts/verify.sh` 全スイート通過（690b84a、dirty: false。`plans.py` のテスト 136 件）。レビュー: 1回目 修正必須1（`--limit` をテストが確かめていない。直した）、2回目 修正必須0・推奨0。変異テスト6種で落ちることを確かめた
- [x] U4: （2026-12-18 01:30 JST）自律マージの条件を確かめてからマージする `scripts/merge-pr.sh` を作り、フック `block-destructive` で `gh pr merge`（`gh api` 経由のマージを含む）を止めてこのスクリプトへ誘導する。`sail artisan …` を `php artisan …` と同じに判定する対応も足し、それぞれテストを書く。検証: `scripts/verify.sh` 全スイート通過（0f0448f、dirty: false。フック 605 件、`merge-pr.sh` のテスト 73 件）。レビュー: 1回目 修正必須4（`gh -R` の後のマージ・変数の番号・比較先の取り違え・1行目の完全一致。直した）、2回目 修正必須0・推奨1（insteadOf で比較先だけを別のリポジトリへ向けられる。直した）、3回目 修正必須0・推奨0。実装は実装役（汎用のエージェントに `implementer.md` を読ませた）
- [x] U5: （2026-12-18 01:20 JST）`execplan-run` スキルを書く（選択・準備・単位ループ・記録・完了と自律マージ・中断・再開・並行・PR の分割・人への依頼と判断のまとめ）。検証: `scripts/verify.sh` 全スイート通過（83d16de、dirty: false。`execplan-run-unit-start` 44 件）。実ブランチで `unit-start.sh … 5` を繰り返し、毎回 cacafb1。レビュー: 1回目 修正必須3（`pipefail` と `grep -q` で開始コミットが揺れる・判断待ちの単位を飛ばす進め方と開始コミットの定義の食い違い・PR 分割の区切りで判断待ちと全スイートの確認が抜ける。直した）、2回目 修正必須0・推奨0（参考4件は U6 で直す: 6a で止まる経路の注記、区切りで Outcomes を書かない、`git restore` で新しいファイルが確認なしに消える戻し方の順序、Plan of Work の本文への読み替えの反映）
- [x] U6: （2026-12-18 01:54 JST）権限規定・`execplan-create`・`execplan-update`・`AGENTS.md`・`CLAUDE.md`・`CODEX.md`・`agent-workflow.md` を `execplan-run` と `merge-pr.sh` に合わせて更新する。検証: `scripts/verify.sh` 全スイート通過（e182c6f、dirty: false）。受け入れ条件の grep は出力なし。`CLAUDE.md` 108 行。レビュー: 1回目 修正必須1（`CLAUDE.md` の「完了の根拠は verify.sh だけ」が他の文書と食い違う。直した）・推奨3（戻し方のリネーム・コピー、フックの表のマージの誘導、「人の判断が要る」の添え書き。直した）、2回目 修正必須0・推奨0。U5 レビューの参考4件もこの単位で直した。Scope 外の `docs/architecture/mvp-implementation-roadmap.md` 377 行目の未来形は後続の小さな PR

## Surprises & Discoveries

- Observation: 実装役とレビュー役の「コミットしない」「何も変更しない」はプロンプトでの禁止だけで、機械では止まらない（どちらも `Bash` を持つ）。
  Evidence: U2 の独立レビューの推奨。U5 の単位ループで、実装役・レビュー役が返った後に統括役が HEAD と `git status --porcelain` を確かめる手順を入れる。実装役が未コミットのまま全スイートの `verify.sh` を走らせると直前の SHA の記録が `dirty: true` で上書きされるので、単位の完了の判断には統括役がコミットした後に自分で走らせた SHA の記録だけを使う、とも書く。

- Observation: セッションの途中で作った `.claude/agents/reviewer.md` は、そのセッションの Agent ツールから `reviewer` として呼べない（サブエージェントの定義はセッションの開始時に読み込まれる）。U3 のレビューは汎用のエージェントに `reviewer.md` を読ませて行った。
  Evidence: 2026-12-17、`Agent type 'reviewer' not found`。U5 の `SKILL.md` に、呼べないときは汎用のエージェントに定義を読ませる代替を書く。
- Observation: `merge-pr.sh` が `main` に入るまで（この ExecPlan のマージまで）、AI が PR をマージする経路が無い。この作業ブランチのフック（U4）は `gh pr merge` を止め、`merge-pr.sh` は作業ツリーの自分が `origin/main` のものと違えば止まる。メンテナが「マージして」と指示した PR #13（学びの記録）もマージできず、メンテナに頼んだ。
  Evidence: 2026-12-18。`merge-pr.sh` 冒頭の「自分自身」の項。フックは `$CLAUDE_PROJECT_DIR` のもの（このワークツリー）が動く。設計どおり止まる側に倒れているので直さない。この ExecPlan のマージで解消する。
- Observation: U1〜U4 の `Progress` に書いた時刻が、記録したコミットの時刻と合わない（どれも後ろにずれ、U4 は U5 より後になる）。正しい時刻は各単位の記録コミット（U1 f1321be・U2 5c180cb・U3 37fe148・U4 cacafb1）の日時。U5 以降は記録時に `date` で求めた。
  Evidence: 2026-12-18 の最終の独立レビュー。`Progress` の既存の行は書き換えない（`execplan-run` 手順 6a）ので、ここに注記する。
- Observation: 最終の独立レビュー（`done` の後）で、フックが展開で渡した引数（`merge-pr.sh 5 $H`・`"$FLAG"`）に確認を出さず、`--human-instructed` が人の確認なしに通りうると分かった。引数に展開があれば確認を求めるよう直した（`note_merge_ask`、テスト4件）。あわせて `agent-authority.md` のエスカレーション基準を判断のまとめ（手順 7a）と状態の表に合わせた。
  Evidence: `execplan-run` 手順 6a（単位を足さない規模なので `done` のまま）。フックのテスト 605 → 609 件。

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
- Decision: AI に任せる範囲を広げる（`agent-authority.md`「人が決めること」「自律マージの条件」）。上の「人の指示があればマージ」の決定を置き換える。`execplan-run` は完了時に自動レビューの指摘対応 → 最後の head で独立レビュー → `scripts/merge-pr.sh` の順で進める。`merge-pr.sh` は条件を機械的に確かめ（チェック0件は不成立、合格コメントは40桁の SHA と投稿者で照合、厳格は base と head の両方で判定、自分自身は `origin/main` のものだけ）、`--match-head-commit` でマージする。フックは `gh pr merge` を deny にしてスクリプトへ誘導し、`--human-instructed` だけ ask にする。U4 と U6 の順を入れ替え、マージの仕組みを先に作る（スキルと文書がそれを前提にするため）。
  Rationale: メンテナの決定（2026-12-17。「人の判断がまだまだ多い。できるだけ AI に任せたい」）。これまでの判断はほぼすべて推奨案のまま選ばれていた。人の承認を外す代わりに、安全網を機械で確かめる形にした。独立レビュー（Fable）の修正必須9件（必須チェックが0件で条件が空振りする、`merge-pr.sh` ができるまでの期間、強度の引き下げの抜け道、PR のブランチのスクリプトで自分をマージできる、守りのパスの漏れ、合格後のコミットで SHA が合わなくなる順序など）を反映した。この ExecPlan は厳格のままで、メンテナがこの変更の組み込みを指示したことを再了承として扱う（`.agents/PLANS.md`「了承の効力」）。
  Date/Author: 2026-12-17 / メンテナ決定
- Decision: U5 に「判断のまとめ」を足す。判断が要る点をその場で人に聞かず、「人が決めること」に当たらないものは AI が決めて記録し、当たるものは PR に材料を残して依存しない単位と ExecPlan を進め（状態の組は増やさない）、作業が尽きたときに1回にまとめて出す。起きてしまった事故だけは待たずに伝える。
  Rationale: メンテナの決定（2026-12-17。「細かい判断が必要な状況が続き、AI 自走が効かない」）。その日の質問を分類すると、仕組みが無くて聞いたもの（PR #6 とこの ExecPlan で解消）、一度きりの準備（済み）、本当に人が決めること（残る）に分かれた。残るものは件数ではなく割り込みの回数を減らす。業務ルールの扱い（`.agents/PLANS.md`「書き方の追加ルール」の業務ルールの項）と「人が決めること」の範囲は変えない。単位の中身と受け入れ条件を足す変更で、了承の範囲内だが、念のためメンテナが U5 への組み込みを指示したことを再了承として扱う（`.agents/PLANS.md`「了承の効力」）。
  Date/Author: 2026-12-17 / メンテナ決定
- Decision: `claude_hooks` ワークフローは消さずに残し、`verify.sh --suite hooks-…` 経由にする。同じ3本は `harness` でもすべての PR で回る。
  Rationale: 消すと `.claude/rules/hooks.md` と `docs/setup/development.md` の記述を直す必要があり、どちらも `Scope` の外（厳格の `Scope` を広げるのは人の再了承）。残しても重複して回るだけで害は無く、`Plan of Work` U1 は残す理由を書けば残してよいとしている。消すかどうかは人への依頼のまとめで出す。
  Date/Author: 2026-12-17 / AI
- Decision: `claude_hooks` ワークフローを消す。上の「消さずに残す」を置き換える。
  Rationale: メンテナの決定（2026-12-18）。`harness` が `verify.sh` 経由で同じ3本をすべての PR で回すので二重。`.claude/rules/hooks.md`・`docs/setup/development.md` の記述は、004 の後のハーネスの PR（`harness/cleanup-after-004`）で合わせて直した。ブランチ保護の必須チェックは `harness` だけで、変更は要らない。
  Date/Author: 2026-12-18 / メンテナ決定
- Decision: `merge-pr.sh` は、自動レビューの「対象コミット」に、レビューの `commit_id` に加えて Codex の要約コメントの `codex-review-state` の `code_review.commit_sha`（status が completed）を数える。「最後の push」の時刻は API から直接取れないので、head のコミット日時・強制 push のイベント・head のチェックスイートの作成時刻のうち最も遅いものを使う（遅めに見積もり、待つ側へ倒す）。
  Rationale: Codex は指摘が無いとレビューを付けず、要約コメントにだけ対象コミットを書く（PR 6〜12 で確かめた）。待つ側へ倒せば、追い付く前にマージする失敗は起きない。
  Date/Author: 2026-12-17 / AI
- Decision: `merge-pr.sh` に、仕様に無い止める条件を足す（PR が open でない・マージ先が `main` でない・`mergeable` が UNKNOWN・取得した変更ファイルの数が `changedFiles` と違う・変更ファイルが3000件以上・チェックが100件以上・確かめている間に head が変わった）。終了コードは 0 マージした・1 欠けた条件がある・2 使い方の誤り・3 マージしたがラベルを付けられなかった。フックは `mergePullRequest` に加えて自動マージの予約（`enablePullRequestAutoMerge`）も deny にする。
  Rationale: どれも判定できないときに止める側への追加で、自律の範囲を広げない（`agent-authority.md` の条件を緩めない）。自動マージの予約は、条件を確かめないマージと同じ結果になる。
  Date/Author: 2026-12-17 / AI
- Decision: ask を返すために、フックの入口 `.claude/hooks/block-destructive.sh` にも `ask()` を足す（`permissionDecision: "ask"`。JSON を作れなければ deny に倒す）。
  Rationale: 判定本体（`.py`）だけでは ask を返せない。`Excluded` は「`.claude/hooks/` の判定ロジックのうち U4 以外の変更」で、U4 のための入口の変更は範囲内と読む。
  Date/Author: 2026-12-17 / AI
- Decision: 単位の開始コミット（`.agents/skills/execplan-run/unit-start.sh`）は、直前の単位の `[x]` が無い場合（U1・PR 分割の2本目）も、ブランチの最初のコミットより後の `origin/main` のマージがあればそれを開始にする。単位の途中で `origin/main` をマージしていた（基点とマージのあいだに ExecPlan 以外を変えたコミットがある）ときは、開始コミットを返さず止める（終了コード 1）。
  Rationale: 前者は「main の変更をレビューの差分に入れない」という手順 3 の意図に合わせた読み方。後者は、定義どおりマージを開始にすると、マージより前の実装がレビューの差分から黙って落ちるため（Fail Fast）。止める側への追加で、自律の範囲は広げない。
  Date/Author: 2026-12-18 / AI
- Decision: `Scope` に `.claude/hooks/block-destructive.sh` を足す（再了承）。`Approved` を 2026-12-18 に書き換えた（AI がメンテナの指示を転記）。
  Rationale: メンテナの指示（2026-12-18、セッション内の選択「Scope の再了承を今決める」で「足す」を選んだ）。PR #12 の「判断待ち」の1件目。
  Date/Author: 2026-12-18 / メンテナ決定
- Decision: 単位の開始コミットの基点を、Plan of Work U5 の手順 3 の「直前の単位の行を最初に `- [x]` にしたコミット」から、「first-parent の履歴で、いずれかの単位の行を `[ ]`→`[x]` にした最も新しいコミット（直前の境目）」に読み替える。開始コミットは、それとその後の `origin/main` のマージのうち新しい方（どちらも無ければブランチの最初のコミット）。指定した単位が HEAD で `[x]` なら止める。手順 3 の対象も「判断待ちに依存しない最初の未完了の単位」にする。
  Rationale: 独立レビューの修正必須。手順 7a の 2（判断待ちの単位を飛ばして依存しない単位を先に進める）と、「直前の単位」の定義が両立しない（飛ばした単位の `[x]` が無く、差分に前の単位が混ざるか誤って止まる）。単位を順に進める場合は、直前の境目が直前の単位の `[x]` と一致するので結果は変わらない。`Scope`・止める条件・受け入れ条件は変えない。
  Date/Author: 2026-12-18 / AI
- Decision: 自動レビュー（PR #12、b94c65f）の指摘への対応で、判断待ちで飛ばした単位へ戻ったとき、飛ばす前の境目から基点までに ExecPlan 以外の変更があれば `unit-start.sh` は止める（終了コード 1、手順 7 で人に渡す）。`merge-pr.sh` は完了済みで SUCCESS 以外のチェック（SKIPPED・NEUTRAL を含む）を不成立にする（権限規定の条件 3 の文言どおり。規定は変えない）。
  Rationale: git の履歴だけでは、飛ばした単位の途中の実装と、先に進めた単位の実装を見分けられない。推測で開始コミットを決めると途中の実装がレビューから抜ける（Codex の指摘）。止める側に倒す。飛ばした単位へ戻る流れを自律で続ける形（飛ばすときに印のコミットを置く、または飛ばす前の境目から差分を取る）は後続の ExecPlan の候補。SKIPPED・NEUTRAL は自動レビューの上限などで出るが、待って再実行すれば満たせる。
  Date/Author: 2026-12-18 / AI
- Decision: 上の項目のうち「飛ばした単位へ戻ったら止める」を改める。戻ったときは止めず、飛ばす前の境目（後ろの単位が初めて `[x]` になる前の最後の境目。無ければブランチの最初のコミット）から HEAD までを返す（先に進めた単位の差分も入るが、途中の実装は抜けない）。その範囲に `origin/main` のマージがあれば止め、人がレビューの開始コミットを決め、指示を `Decision Log` に結んでその単位に限りその範囲をレビュー役に渡して続ける（`execplan-run` 7a の 2・8 の 3〜4）。判断待ちで飛ばす単位の途中の変更はコミットせず捨てる。前の単位を飛ばした後に後の単位も飛ばす形は git の履歴で見分けられないので、この規則で守る。
  Rationale: 最終の独立レビュー（3095f24）の修正必須。止めるだけでは、止まった後に続ける道が無く、メンテナが決めた判断のまとめ（7a）の流れがコードを変える単位で行き止まりになる。広い範囲は取りこぼさない側。main の変更が混ざる場合だけ人に寄せる。
  Date/Author: 2026-12-18 / AI
- Decision: 上の「SUCCESS 以外のチェックを不成立にする」を、自動レビューが付けるチェックに限って改める。`merge-pr.sh` の `REVIEW_CHECKS`（チェック名・アプリの slug・自動レビューの名前。今は `CodeRabbit`・`coderabbitai`・CodeRabbit）に当たる CheckRun の NEUTRAL・SKIPPED は「未実施」として条件 3 の欠けにせず、そのレビューを条件 4（30分待てば無いものとして進む）で扱う。同じ名前のチェックを付けたアプリが head ですべてその slug であることを GraphQL（`checkSuites.app.slug`）で確かめ、別のアプリが混ざれば、またはコミットのステータス（StatusContext）なら例外にしない。CI のチェックは今どおり SUCCESS だけ。`agent-authority.md` の条件 3・4 の文言を合わせた。
  Rationale: メンテナの決定（2026-12-18）。CodeRabbit は無料枠で「使えたら使う」位置づけで、利用上限で NEUTRAL を残すと再実行しても満たせず、`merge-pr.sh` が条件 3 で止まり続ける（PR #2〜#11・#14 の CodeRabbit のチェックは NEUTRAL）。チェック名だけだとワークフローのジョブ名で偽装できるので、アプリの slug と組で見る。
  Date/Author: 2026-12-18 / メンテナ決定
- Decision: 上の項目に IN_PROGRESS も含める（2026-12-18、メンテナ決定）。`REVIEW_CHECKS` の名前とアプリが両方合う CheckRun が実行中（status が COMPLETED 以外。QUEUED・PENDING を含む）なら、条件 4 と同じ起点（Ready 化と最後の push の遅い方）から30分は条件 3 で止め、過ぎたら「未実施。条件 4 で扱う」の注を出して通す。アプリの確かめ方は NEUTRAL・SKIPPED と同じで、別のアプリが混ざれば実行中のチェックとして止まる。CI のチェックは今どおり実行中なら止まる。`agent-authority.md` の条件 3・4 を合わせた。
  Rationale: メンテナの決定（2026-12-18）。PR #12 では CodeRabbit のチェックが IN_PROGRESS のまま残り、NEUTRAL・SKIPPED だけを例外にしても条件 3 の「実行中」で止まり続ける。すぐ通さず30分待つのは、動いている CodeRabbit の結果を取りこぼさないため。
  Date/Author: 2026-12-18 / メンテナ決定
- Decision: `merge-pr.sh` の判定の python を隔離モード（`python3 -I -`）で動かす。テストの時計の固定は、環境変数ではなく PATH の先頭の `python3` の shim で行い、境界のケースでは固定が効いた目印を確かめる。
  Rationale: 独立レビュー（ffbdb9f）の参考。`python3 -` は呼び出したディレクトリを sys.path の先頭に置くので、PR のブランチのルートに `json.py` などを置けば判定を差し替えて条件を飛ばせた（PYTHONPATH でも同じ）。統括役の判断で同じ PR で直す（別の PR にすると穴の開いた期間ができる）。フックと `verify.sh` の `python3 -c`・`python3 -` も同じ形だが、この PR では直さず報告する。
  Date/Author: 2026-12-18 / AI
- Decision: 守りに関わる python の呼び出しを隔離モード（`-I`）にする。`block-destructive.sh` の入口の3か所（`deny`・`ask`・判定の起動）と、判定本体の子プロセス（`[sys.executable, "-I", …]`）、`verify.sh` の記録（`python3 -I -`）、`conversation-history-guard.sh` の判定（`python3 -I "$JUDGE"`）、`after-commit.sh`。-I はスクリプトのディレクトリも sys.path に置かないため、`conversation-history-guard.py` は `shell_scan.py` をパスを組んで読む。`merge-pr.sh` の `-I`（`harness/neutral-auto-review-checks` の Decision Log の項目「`merge-pr.sh` の判定の python を隔離モードで動かす」）で残すと書いた呼び出しを塞ぐもので、`merge-pr.sh` には触らない。回帰テストは偽の標準モジュールを作業ディレクトリと PYTHONPATH の両方に置き、判定が変わらないことと偽のモジュールが読まれないことを見る。
  Rationale: 独立レビューで確かめた穴。`python3 -c`・`python3 -` は作業ディレクトリを sys.path の先頭に置き、PYTHONPATH も読む。重さで2つに分かれる。**fail-open になるもの**: `block-destructive` はブランチのルートに `sys.exit(0)` だけの `subprocess.py` を置くと判定を起動する前に無出力で終わり、`git push origin main` も通る（守りが外れる）。`verify.sh` はルートの偽の `json.py` で、失敗したスイートを「全スイート通過・dirty: false」の記録に書き換えられる（単位の完了の根拠を偽れる）。`conversation-history-guard` は PYTHONPATH だけが効き、会話履歴の読み取りを通せる（キャッシュ効率の保護で、もともと fail-open の設計）。**影響の小さいもの**: `after-commit.sh` はリマインダーを出さなくなるだけ。揃えておかないと、次に書く呼び出しが同じ形を写す。
  Date/Author: 2026-12-18 / AI

## Outcomes & Retrospective

**できたこと**（U1〜U6 すべて完了。各単位は統括役が自分で全スイートを通し、独立レビューに合格してから記録した）

- `scripts/verify.sh`: ローカルと CI で共通の検証入口。スイートの一覧・`--suite`・`--list`、HEAD ごとの記録（`.agents/state/verify/`）、実行中の作業ツリーの変化を `dirty` として失敗にする。`harness.yml` もこれを呼ぶ（8 スイート）
- `.claude/agents/implementer.md`・`reviewer.md`: 実装役と、読み取り専用のレビュー役
- `plans.py ready --exclude-in-flight`（open PR のある ExecPlan を除く。判定できなければ終了コード 2）と、厳格の AI 了承を拒否する lint
- `scripts/merge-pr.sh`: 自律マージの条件を `gh` で確かめてからマージする唯一の入口。フック `block-destructive` が `gh pr merge` などの直接のマージを止めて誘導し、`--human-instructed` は人へ確認する
- `execplan-run` スキルと `unit-start.sh`（単位の開始コミットを git の履歴から求める）。判断のまとめ（「決めてほしいこと」「AI が決めたこと」）で、人への確認を区切りに寄せる
- 関連文書を実物に合わせた

**振り返り**

- 独立レビューは6単位すべてで、push 前に修正必須か推奨を見つけた（例: `gh -R` の後のマージがフックを素通りする、`pipefail` と `grep -q` で開始コミットが揺れる、判断待ちの単位を飛ばす進め方と開始コミットの定義の食い違い）。レビュー役に変異テストと障害注入をさせると、テストの穴が見つかった。学びは PR #13 に記録した
- 実装役・レビュー役の禁止事項はプロンプトだけで守られる。統括役が返った後に HEAD と作業ツリーを確かめる手順を `execplan-run` に入れた（`Surprises & Discoveries`）
- この ExecPlan が `main` に入るまで、AI が PR をマージする経路が無い（`Surprises & Discoveries` の最後）。マージで解消する
- 再了承は1回（`Scope` に `block-destructive.sh` を足す）。判断のまとめの考え方に沿って、区切りでまとめて聞いた

**残したこと**

- `claude_hooks.yml` は `harness.yml` と同じフックのテストを二重に回す。メンテナの判断で 004 では残した（2026-12-18）。消すなら `.claude/rules/hooks.md` と `docs/setup/development.md` も直す小さな PR（済。`harness/cleanup-after-004` で消した。`Decision Log`）
- `docs/architecture/mvp-implementation-roadmap.md` 377 行目に `--exclude-in-flight` を未来形で書いた注記が残る（Scope 外。済。`harness/cleanup-after-004` で直した）
- `execplan-run` 6a: 完了の後に衝突を解いてから単位を足すと、`unit-start.sh` が「単位の途中のマージ」で止まる（止まる側）。扱いは後続の ExecPlan の候補

## Context and Orientation

Tulpa はフリーランスエージェント業務の OSS で、まだアプリのコードは無い。開発は ExecPlan（`.agents/plans/` の Markdown。仕様は `.agents/PLANS.md`）単位で進め、ExecPlan の冒頭の状態行が進捗の正本になる。状態の意味・遷移・どの ref が正本かは `.agents/PLANS.md`「状態の表」だけが定義する。スキルはそこを指し、書き写さない。

ExecPlan 003 で作った `python3 .agents/scripts/plans.py` は、`lint`（書式検査）、`status --json`（全 ExecPlan の状態）、`ready --json`（`.agents/PLANS.md`「着手できる ExecPlan と再開」のうち git だけで判定できる条件を `origin/main` 上で満たす ExecPlan）、`graph` を持つ。

権限は `.agents/knowledge/agent-authority.md` が正本。了承済みの ExecPlan を `execplan-run` で進めるときに限り、トピックブランチへの push、draft PR の作成・更新、同期スクリプト経由の Issue・Projects の更新、進捗コメントを確認なしで行える。マージは権限規定の「自律マージの条件」を満たすときに行う。人の判断が要るのは権限規定の「人が決めること」だけ。PR は作業中は draft、全単位の完了で `execplan-run` が Ready for review にする。

Claude Code のフック（`.claude/hooks/`）が、`main` / `master` への push、失うもののある `git reset --hard`、使用中のワークツリーの削除などを止める。フックで止められたら、フックを外さずに別の安全な方法を取る。

既存のテストは `.claude/scripts/tests/test-*.sh`（フック）と、ExecPlan 003 の `.agents/scripts/tests/`（`plans.py`）。CI は `.github/workflows/claude_hooks.yml`（フック関連のパスだけ）と `harness.yml`（すべての PR）。

サブエージェントは `.claude/agents/*.md` に、YAML の前付け（`name`・`description`・`tools`・`model`）と本文で定義する（前例は `explore.md`）。スキルの正本は `.agents/skills/` で、`.claude/skills` はそこへのシンボリックリンク。Codex など Claude Code 以外のエージェントにはサブエージェントが無いことがある。その場合の代替（レビューを別セッションで行う）もスキルに書く。

## Plan of Work

U1: `scripts/verify.sh` は、登録されたスイートを順に実行し、スイートごとの成否・検査件数・所要時間を表示して、1つでも失敗・欠落・0件があれば非ゼロで終わる。検査件数は、テストのスイートなら実行したテストの数、検査のスイート（`plans.py lint`・後の Pint・Larastan・生成物の差分など）なら検査した対象（ExecPlan・ファイル）の数で、どちらも0なら失敗にする。結果は `.agents/state/verify/<SHA>.json` と `latest.json`（どちらも `.gitignore` に入れる）に、HEAD のコミット SHA と作業ツリーの未コミット変更の有無とともに書く。未コミットの変更がある状態の結果は、単位の完了の根拠にしない（記録に `dirty: true` が残る）。スイートの登録は `verify.sh` の中の一覧で持ち、後続の ExecPlan が足す。`--suite <名前>`（複数指定可）で一部だけを実行できる。スイートの一覧は環境変数で別のファイルに差し替えられるようにし、`verify.sh` 自身のテストはフィクスチャの一覧で `verify.sh` を呼ぶ（全スイートの実行から自分自身を再帰で呼ばない）。`plans.py lint` は成功時に検査した ExecPlan の数を出す（件数の取り出しに使う）。CI の各ジョブも必ず `verify.sh --suite <名前>` を呼び、テストのコマンドをワークフローに直接書かない（ローカルと CI で入口を1つにするため）。`harness` ワークフローはハーネスのスイート（フックのテスト・`plans.py` のテストと `lint`・`verify.sh` 自身のテスト）だけを指定し、Laravel のスイートは ExecPlan 006 の `ci.yml` が指定する。`claude_hooks` ワークフローは `harness` に統合して消すか、残す理由を `Decision Log` に書く。

U2: `implementer` は、統括役から「ExecPlan のパス・単位番号・その単位の受け入れ条件・Scope と Excluded・作業ディレクトリ」を受け取り、その単位だけを実装し、`verify.sh` を実行し、変更したファイルと検証結果と気づいた想定外（`Surprises & Discoveries` の候補）を返す。ExecPlan の状態行と `Progress` は書き換えない。テストの削除・スキップ化・閾値の引き下げをしない。`reviewer` は読み取り専用で、差分（`git diff <単位の開始コミット>..HEAD`）・受け入れ条件・ExecPlan の制約・`AGENTS.md` の原則を受け取り、指摘を「修正必須 / 推奨 / 参考」に分けて、根拠（ファイルと行）を添えて返す。テストを実行してよい。

U3: `plans.py ready` に `--exclude-in-flight` を足す。open PR を全件（`gh pr list` の既定の上限 30 件で切らず、ページングするか十分大きな `--limit` で取得し、取得件数が上限に達したらエラーにする）取得した結果（`headRefName`・`isCrossRepository`）から、同じリポジトリ（`isCrossRepository` が false）で head が `plan/{連番3桁}-` で始まる open PR を持つ ExecPlan を除く。`gh` が無い・認証が無い・失敗したときは、作業中を判定できないので終了コード 2 で止める（作業中を見落として重複着手しないため）。テストでは、`gh` の出力を環境変数で指定したフィクスチャファイルに差し替える。あわせて `plans.py lint` に、`レビュー強度` が厳格で `Approved` の了承者が `AI` で始まる ExecPlan をエラーにする検査を足す（厳格の自己了承を塞ぐ。`.agents/PLANS.md`「レビュー強度」）。

U4: `scripts/merge-pr.sh <番号> [--human-instructed]` は、`agent-authority.md`「自律マージの条件」を上から順に `gh` で確かめ、すべて満たしたときだけ、確かめた head の SHA を `gh pr merge <番号> --merge --match-head-commit <SHA>` に渡してマージし、`ai-merged` ラベルを付ける。欠けた条件があれば、どれが欠けたかを表示して非ゼロで終わる。確かめ方:

- チェック: head に付いたチェックがすべて完了して成功し（失敗・実行中・キャンセルが0件）、期待するチェック名（スクリプトに持つ。今は `harness`）が成功の中にある。0件は不成立。自動レビューが付けるチェック（名前とアプリの slug で見る）の NEUTRAL・SKIPPED と、30分たっても実行中のものだけは未実施として自動レビューの条件へ回す（Decision Log 2026-12-18）
- 自動レビュー: 期待する自動レビュー（スクリプトに一覧で持つ。今は CodeRabbit と Codex。リポジトリに入っていないものは一覧から外す）のレビューの対象コミットが head と一致する。一致しなければ、Ready 化と最後の push の遅い方から30分未満なら止まり、30分以上なら進む
- スレッド: 未解決のレビュースレッドが0件（GraphQL の `reviewThreads` を全件たどる）
- 独立レビュー: 1行目が `（AI〔独立レビュー〕が作成したコメントです）判定: 合格 <40桁の SHA>` のコメントで、SHA が head と完全一致し、投稿者がリポジトリの書き込み権限を持つもの（`gh api repos/{owner}/{repo}/collaborators/{login}/permission` の `permission` が `admin` か `write`。この項目は旧来の4値 `admin`・`write`・`read`・`none` だけを返し、maintain は `write`、triage は `read` に丸められる。`role_name` はカスタムロールの名前が入るので使わない。200 以外の応答・JSON として読めない応答・それ以外の値は止める。`author_association` は組織への所属や招待を表すだけで書き込み権限を保証しないので使わない。`agent-authority.md`「人」の定義）。同じ head に後から `判定: 不合格` があれば最新を採る。2行目の `強度:` が `厳格` か、行が無ければ、下の「人の指示が要る PR」として扱う
- PR の形: 同じリポジトリのブランチからで（fork は止まる）、draft でなく、衝突していない
- 人の指示が要る PR: PR が変えたファイル（`gh api` の `pulls/<番号>/files` をページングして全件。リネーム元のパスも含める）に守りのパスがあるか、PR が変えた `.agents/plans/plan-*.md` のすべてとブランチ名（`plan/NNN-`・`execplan/NNN-`）から導く ExecPlan のどれかが、`origin/main` か head のどちらかで `レビュー強度` が厳格なら、`--human-instructed` が無ければ止まる
- 自分自身: fetch した後、作業ツリーの `scripts/merge-pr.sh` が `origin/main` のものと違えば止まる（作業ブランチで書き換えた判定で自分をマージしないため）。`merge-pr.sh` 自体や守りのパスを変える PR を `--human-instructed` でマージするときは、`main` のワークツリーから実行する。守りのパスの一覧と期待するチェック名はスクリプトに持ち、`agent-authority.md` の一覧と一致することをテストで確かめる。この ExecPlan 自身の PR は `origin/main` にスクリプトが無いので、人のマージになる（厳格のため、どのみち人）

`gh` の呼び出しはテストで丸ごと差し替える（`PATH` の先頭に偽の `gh` を置く。読み取りだけ偽物でマージだけ本物、という形にしない）。`origin/main` との比較先や守りのパスの一覧を環境変数で変える口は作らない。フック `block-destructive` は、`gh pr merge` と、`gh api` で同じ操作をするもの（`pulls/<番号>/merge` への書き込み、GraphQL の `mergePullRequest`）を deny にし、`merge-pr.sh` を使うよう案内する。`merge-pr.sh` を `--human-instructed` 付きで呼ぶ形（`bash`・`sh`・`./` での直接実行・`bash -c '…'`・引数の順序違い）には ask（Claude Code が実行の直前に人へ確認する）を返す。Ready for review 化は止めない。フックは Claude Code にだけ効く安全網で、`gh pr merge` を包む別のスクリプトは止められない（`agent-authority.md`「自律マージの条件」の限界に書いてある）。M1 では `artisan` を Sail 経由（`./vendor/bin/sail artisan`・`sail artisan`）で呼ぶため、既存の `check_artisan` の判定（`config:cache`・`optimize` の拒否など）を Sail 経由にも効かせる。`.claude/rules/hooks.md` に従ってテストを足す。

U5: `execplan-run` スキルの本文は、次の流れを短い手順で書く。

1. 選択: `git fetch` の後、引数で連番が指定されればその ExecPlan、無ければ `plans.py ready --json --exclude-in-flight` の先頭を選ぶ。了承は `origin/main` 上の `Approved` だけで判断し、`未` なら止める。指定された ExecPlan に open PR があれば、新しく始めずに再開（8）へ進む。open PR が無ければ、指定が無いときと同じ着手の条件（`plans.py ready --json` にその連番が含まれること）を確かめ、含まれなければ理由を示して止める。指定が無いときは作業中の ExecPlan を選ばない（`.agents/PLANS.md`「着手できる ExecPlan と再開」）
2. 準備: `origin/main` から作業ブランチ（名前は `.agents/PLANS.md`「ExecPlanの保存場所」の規則でファイル名から導く）とワークツリーを作る。ワークツリーの初期化（`.env` のポート割り当てなど）は ExecPlan 006 が `docs/setup/development.md` に書く。それまでは初期化は要らない。同じ名前のブランチが open PR 無しでリモートに残っていれば、作らずに止めて人に渡す（マージされていないブランチを消すのは人。`agent-authority.md`「人が決めること」6、`.agents/PLANS.md`「PR を閉じてやり直す」）。状態を着手の遷移（`.agents/PLANS.md`「状態の表」）どおりに変えてコミットし、同期スクリプトがあれば `--plan <連番> --apply` で Issue を作ってから、**すぐ push して draft PR を作る**（本文に AI 作成の明記と、Issue があれば `Closes #<Issue>`。`ai-generated` ラベルを付ける）。draft PR が作業中の印になる
3. 単位ループ: 判断待ちに依存しない最初の未完了の単位について、単位の開始コミット（単位の境目）を git の履歴から求める（このブランチの first-parent の履歴で、いずれかの単位の行を `[ ]`→`[x]` にした最も新しいコミット（直前の境目。`Decision Log` の読み替え。単位を順に進めるなら直前の単位を `[x]` にしたコミットと同じ）と、その後の `origin/main` のマージのうち新しい方。どちらも無ければ、つまりこのブランチの最初の単位（U1、または PR 分割の2本目以降の最初の単位）なら、このブランチの最初のコミット（着手か再開のコミット）。セッションに控えないので、中断して再開しても同じコミットになり、中断前にコミットした実装もレビューの差分に入る。`origin/main` のマージ（`.agents/PLANS.md`「状態の表」の「`main` と衝突した」）は単位の境目、つまり `Progress` を記録した直後にだけ行う。境目のマージで衝突を解いたら、そのマージコミットの combined diff（`git show --cc <マージ>`。衝突を解いた箇所だけが出る）も次の単位のレビューに渡す。`..HEAD` の差分にはマージで解いた変更が出ないため。求め方のコマンドは U5 で `SKILL.md` に書き、受け入れ条件の場合でテストする） → 実装役に依頼 → 統括役が実装をローカルでコミットする → 統括役がそのコミットで `verify.sh` を実行（未コミットの変更が無い状態で `dirty: false` の記録を残す）→ レビュー役に `<開始コミット>..HEAD` の差分で依頼（モデルは `レビュー強度` で選ぶ）→ 修正必須があれば実装役に修正を依頼し、修正もコミットしてから再検証・再レビュー（3回まで）→ 通ったら `execplan-update` の書式で `Progress` を記録して別のコミットにし、push する
4. 記録: 想定外は `Surprises & Discoveries`、仮決めは `Decision Log` にその場で書く
5. 同期: `.agents/scripts/github_sync.py` があれば、状態が変わるたびに `--plan <自分の連番> --apply` で実行する（ExecPlan 005）。他の ExecPlan は同期しない（作業ブランチ上の他の ExecPlan は古い写しのため）。無ければ飛ばし、飛ばしたことを報告に書く
6. 完了: PR 本文の「判断待ち」が残っていれば完了にせず、手順 7 で `paused`・`human` にする。全単位が終わったら `verify.sh` を全スイートで実行し、完了の遷移どおりに状態を変え、`Outcomes & Retrospective` を書いて push し、PR を Ready for review にする（Codex と CodeRabbit の自動レビューが始まる）。自動レビューの指摘を直して返信し、スレッドを resolved にする（`agent-authority.md`「人が決めること」に当たる指摘だけ人に渡す）。最後の head で PR 全体の差分（base..head）と、閉じたスレッドとその対応を独立レビューに渡し、合格の結果を PR のコメントに残す（書式は `agent-authority.md`「自律マージの条件」。合格の後にコミットを足さない。足したらやり直し、3回で収まらなければ人に渡す）。`scripts/merge-pr.sh <番号>` でマージする。厳格の ExecPlan と守りのパスを変える PR はスクリプトが止めるので、人の指示を待つあいだ、依存しない次の着手できる ExecPlan へ進む。マージ後、次の着手できる ExecPlan があれば続ける
6a. `done` の後のレビュー指摘: 自律で同じ作業ブランチで直し、6 の独立レビューとマージをやり直す。状態の扱いは `.agents/PLANS.md`「状態の表」の該当行に従う
7. 中断・判断待ち: `Progress` を最新にし、`Status: paused` と `Next Actor` を書き、判断に要る材料（選択肢・推奨・影響）を ExecPlan と PR に残してコミット・push する。その後 `plans.py ready --exclude-in-flight` で次の ExecPlan があれば続ける
7a. 判断のまとめ: 判断が要る点に気づいても、その場で人に聞かない。`agent-authority.md`「人が決めること」に当たらないものは AI が推奨案で決めて `Decision Log` に書く（業務ルールは `Decision Log` で決めず、`.agents/PLANS.md`「書き方の追加ルール」の業務ルールの項に従って `open-questions.md` と設計書で扱う）。当たるもの（推奨案が決まらないものは 7）は、選択肢・推奨案・影響・止まる作業を PR 本文の「判断待ち」に書き、`in_progress`・`AI` のまま同じ ExecPlan の依存しない単位を先に進める。依存しない単位が尽きたら手順 7 で `paused`・`human — <理由>` にし、依存しない別の ExecPlan へ進む。人への依頼は、そのセッションで進められる作業が尽きたとき（または人が状況を尋ねたとき）に1回にまとめて出す。中身は「決めてほしいこと」と「AI が決めたこと」（このセッションで決めたもの。人は覆せる）の2つ。「決めてほしいこと」は、open PR の本文の「判断待ち」、`plan/` ブランチの open PR 上の ExecPlan（`git show origin/<ブランチ>:<パス>`）で `Next Actor` が `human` のもの、人のマージ待ちの PR（`plan/` ブランチの Ready の open PR のうち、厳格か守りのパスを変えるもの。ExecPlan の状態では絞らない。最後の PR は `done`、PR 分割の途中の PR は `paused`・`AI` のまま待つため。draft は作業中なので含めない。セッションをまたいでも `gh` と `git` で求められる）を集め、番号を付け、推奨案のままなら番号だけで答えられる形にする。ただし、起きてしまった事故（秘密情報の漏えいやその疑い、`main` の破損、途中の PR の誤マージ、共有の資源の破壊）は待たずにすぐ伝える
8. 再開: 人が連番を指定したときだけ行う。その ExecPlan の open PR のブランチとワークツリーを見つけ（ワークツリーが無ければ作る。別のセッションが使っているワークツリーは使わない）、`paused`・`human` なら人の判断を確かめて記録し（`.agents/PLANS.md`「着手できる ExecPlan と再開」）、`git status --short` と `Progress` と最新のコミットを照合してから、未完了の最初の単位に戻る。未コミットの変更は捨てずに中身を確かめる
9. 並行: 別の ExecPlan を同時に進めるときは、別のセッションで同じスキルを呼ぶ。同じワークツリーを2つのセッションで使わない
10. PR の分割: `## PR Split` のある ExecPlan は `.agents/PLANS.md`「PR の分け方」に従う。PR<n> の最後の単位を終えたら、6 と同じ手順で自動レビューの指摘対応・独立レビュー・`merge-pr.sh` を行う。PR<n> がマージされると `main` 上で `paused`・`AI` になり、`ready` に現れるので、次の PR のブランチを `origin/main` から切って続ける

U6: 権限規定の「自律実行可」と「自律マージの条件」から `execplan-run` の手順と `merge-pr.sh` へリンクし、「`merge-pr.sh` が `main` に入るまでは自律マージをしない」の段落を消す。`execplan-create` の「ExecPlan 004 の後は」の注記を実在の `reviewer` に合わせる。`execplan-update` と `execplan-run` の責務の境目（記録の書き方は `execplan-update`、ループと判断は `execplan-run`）を両方に書く。`CLAUDE.md` の予定コマンド欄の `verify.sh` を実在のコマンドへ移し、`CODEX.md` にサブエージェントが無い場合の進め方を1行で書く。`.agents/PLANS.md`「状態の表」の「人の判断が要る」の遷移に、「依存しない単位が尽きたとき（`execplan-run` の判断のまとめ）」と添える。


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
- [U3] `レビュー強度` が厳格で `Approved` の了承者が `AI` で始まる ExecPlan で `plans.py lint` が失敗し、標準なら通る（単体テスト）
- [U4] `scripts/tests/test-merge-pr.sh` で、`gh` のフィクスチャから条件を1つずつ欠かしたとき、それぞれで `merge-pr.sh` がマージせず非ゼロで終わり、欠けた条件を表示する: draft・fork・衝突・チェック0件・チェック実行中・チェック失敗・`harness` が無い・未解決スレッド・自動レビューが古い head で30分未満・合格コメントが無い・合格コメントの SHA が head と違う（短縮 SHA を含む）・合格コメントの投稿者の `permission` が `read` か `none`・権限の照会が 404 かそれ以外のエラーになる・同じ head に後から不合格がある・作業ツリーの `merge-pr.sh` が `origin/main` と違う・リポジトリに `ai-merged` ラベルが無い（マージの前に止まる）
- [U4] すべて満たすと `gh pr merge <番号> --merge --match-head-commit <head の SHA>` を呼び、`ai-merged` ラベルを付ける。自動レビューが古い head のままでも30分以上たっていれば進む
- [U4] 守りのパスを変える PR（101件以上のファイルのうち101件目にある場合と、リネーム元だけが守りのパスの場合を含む）、厳格の ExecPlan の作業ブランチの PR、別のブランチから厳格の ExecPlan を変える PR、`レビュー強度` を厳格から標準へ変える PR、ExecPlan に結び付かず合格コメントが `強度: 厳格` の PR、合格コメントに `強度:` の行が無い PR は、`--human-instructed` が無ければ止まり、あれば呼ぶ。`merge-pr.sh` に、比較先や守りのパスの一覧を環境変数で変える口が無い（`grep` で確かめる）。守りのパスの一覧が `agent-authority.md` の一覧と一致する
- [U4] フックのテストで、`gh pr merge 5 --merge`・`gh api -X PUT repos/o/r/pulls/5/merge`・`gh api graphql -f query='mutation{mergePullRequest(…)}'` が deny になる。`bash scripts/merge-pr.sh 5 --human-instructed`・`./scripts/merge-pr.sh --human-instructed 5`・`sh scripts/merge-pr.sh 5 --human-instructed`・`bash -c 'scripts/merge-pr.sh 5 --human-instructed'` が ask になり、`bash scripts/merge-pr.sh 5` は deny にも ask にもならない。`./vendor/bin/sail artisan config:cache`・`sail artisan optimize` が deny になり、`gh pr view 5`・`gh pr ready 5`・`./vendor/bin/sail artisan migrate` は deny にも ask にもならない。`bash .claude/scripts/tests/test-block-destructive.sh` が通る
- [U5] `test -f .claude/skills/execplan-run/SKILL.md` が成功し（`.agents/skills/` へのシンボリックリンク経由）、前付けの `name` が `execplan-run`
- [U5] `execplan-run` の `SKILL.md` に、単位の開始コミットを「Plan of Work」の単位ループの定義どおりに git の履歴から求めるコマンドがあり、開始コミットをセッションの記憶やファイルに控える手順が無い。そのコマンドを、一時 Git リポジトリのフィクスチャで次の場合に実行すると、期待するコミットを返す（テストで確かめる）: 中断前に実装をコミットしてから再開した単位（直前の単位の `Progress` のコミット）、U1（着手のコミット）、PR 分割の2本目の最初の単位（直前の単位の `[x]` が `main` 側にあってもブランチの最初のコミット）、単位の境目で `origin/main` をマージした後の単位（そのマージコミット。main の変更がレビューの差分に入らない。衝突を解いたマージなら、レビューに渡す入力に `git show --cc` の結果が含まれる）、直前の単位の行に後から理由を書き足した場合（最初に `[x]` にしたコミットのまま）
- [U5] 同じ `SKILL.md` が「判断のまとめ」の手順と、人への依頼の雛形（見出し「決めてほしいこと」「AI が決めたこと」）を持つ（`grep` で確かめる）。手順は、判断が要る点をその場で人に聞かない・人が決めることは PR 本文の「判断待ち」に書いて同じ ExecPlan の依存しない単位を `in_progress`・`AI` のまま進める・起きてしまった事故は待たずに伝える、を含み、業務ルールを `Decision Log` で決める手順を持たない
- [U6] `grep -rnE "ExecPlan 004 で用意する|ExecPlan 004 の後は|ExecPlan 004 で足す|merge-pr.sh. が .main. に入るまで" AGENTS.md CLAUDE.md CODEX.md .agents docs --exclude-dir=plans` が何も返さない（用意したものを未来形で書いた注記と、導入前の暫定の段落が残っていない）。`plans.py lint` が通る
## Idempotence and Recovery

`verify.sh` は検証を実行して記録を上書きするだけで、何度実行しても安全。`execplan-run` の準備手順は、open PR のある作業ブランチとそのワークツリーが既にあれば作らずに使う。open PR の無い同名のブランチが残っていれば使わずに止める（`.agents/PLANS.md`「状態の表」の「PR を閉じてやり直す」）。

中断後の再開: この ExecPlan の作業ブランチとそのワークツリーで、`Progress` の未完了の最初の単位から再開する。単位の開始コミットは「Plan of Work」の単位ループと同じく git の履歴から求め直すので、中断前にコミットした実装もレビューの差分（`<開始コミット>..HEAD`）に入る。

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

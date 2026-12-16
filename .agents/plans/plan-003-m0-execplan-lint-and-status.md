# ExecPlan の書式検査・状態集計とハーネスの CI を用意する

Status: done
Autonomy Level: B（実行＋報告）
Scope: `.agents/scripts/plans.py`・`.agents/scripts/tests/`（新設）・`.agents/PLANS.md`・`.agents/skills/execplan-create/`・`.agents/skills/execplan-update/`・`.agents/plans/plan-001-*.md` と `plan-002-*.md` の冒頭の状態行・`.github/workflows/harness.yml`（新設）・`docs/architecture/mvp-implementation-roadmap.md` の依存関係の図・`CLAUDE.md` のコマンド欄
Excluded: `.claude/hooks/` の判定ロジック、既存 ExecPlan 001・002 の本文の書き換え、GitHub の設定変更（ブランチ保護・必須チェック）、Laravel
レビュー強度: 厳格 — CI と ExecPlan の検査という守りの仕組みそのものを作るため
Milestone: M0
Depends On: なし
Approved: 2026-12-16 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

Tulpa では ExecPlan（`.agents/plans/` の Markdown）を進捗の正本にする。この ExecPlan を完了すると、ExecPlan の書式の崩れ、依存関係の循環や参照切れ、ロードマップに無いマイルストーンの指定を、人の目ではなくコマンドで検出できる。あわせて、全 ExecPlan の状態と「次に誰が動くか」・依存関係の図を ExecPlan から集計して見られ、依存が満たされ AI が着手できる ExecPlan を機械的に選べる。Tulpa は WBS を持たないので、この集計が進捗一覧の唯一の出どころになる。

確認方法は次のとおり。`python3 .agents/scripts/plans.py lint` がリポジトリの全 ExecPlan で終了コード 0 を返し、わざと崩した ExecPlan では行番号つきのエラーと終了コード 1 を返す。`python3 .agents/scripts/plans.py status` が ExecPlan ごとの状態表を出す。PR を出すと GitHub Actions の `harness` ワークフローが走り、検査かテストが落ちれば PR のチェックが失敗する。

後続の ExecPlan 004（`execplan-run`）と 005（GitHub 同期）は、このツールの JSON 出力を入力に使う。

## Source Documents

- `AGENTS.md`「ExecPlans」「GitHub 操作」: 進捗の正本は ExecPlan で、Issue・Projects は写しという原則
- `.agents/PLANS.md`「冒頭の状態行」「本文に必ず置く節」「PR の分け方」「Progress の書式」「受け入れ条件に単位を結ぶ」: 検査する書式の正本
- `.agents/skills/execplan-create/references/execplan-template.md`: 必須の節の一覧
- `docs/architecture/mvp-implementation-roadmap.md`「4.0 M0」「4.1.1」: M0 の範囲、マイルストーン ID の見出し（`## 4.x Mn.`）、計画時点の依存関係の図。WBS は持たず、状態は ExecPlan だけが持つ方針
- `.agents/agent-improvement.md`「書く前に『仕組みで防げないか』を問う」: 注意書きより機械的な検査を優先する方針
- `.claude/rules/hooks.md`・`.github/workflows/claude_hooks.yml`: 既存のハーネスのテストと CI の書き方（Actions は SHA で固定、`permissions: contents: read`）
- `docs/architecture/open-questions.md`: このタスクに影響する `未解決` は無い

## Scope Boundary

やること:

- ExecPlan を読み取るパーサと、`lint`・`status`・`ready`・`graph` の4つのサブコマンド。`status` と `ready` は `--json` で機械可読な出力を返す。`status` は `--milestone M1` で絞れる
- `Milestone` 行がロードマップに実在するマイルストーン ID かの検査
- ロードマップ「4.1.1」の手書きの依存関係図を、`graph` への案内に置き換える
- 既存の ExecPlan 001・002 を、検査を通る状態行に揃える（本文は触らない）
- ツール自体の単体テストと、PR ごとに走る `harness` ワークフロー

やらないこと:

- ExecPlan の自動生成・自動書き換え（`lint --fix` のような機能）。書き換えは人か `execplan-update` が行う
- 検証の共通入口（`scripts/verify.sh`）。ExecPlan 004 で作り、そのとき `harness` ワークフローを入口経由に差し替える
- GitHub との通信。ExecPlan 005 の範囲
- ExecPlan 編集時に検査を走らせるフック。CI とスキルの手順で足りるかを運用で見て、取りこぼしが繰り返されたら別途検討する

## Open Questions Check

`docs/architecture/open-questions.md` の `未解決`（運用目標）はアプリの運用設計の論点で、このタスクには影響しない。`運用確定`・`将来送り` にも該当なし。

## Terminology Check

アプリの用語（稼働記録など）は扱わない。ExecPlan の状態名（`todo` / `in_progress` / `paused` / `done`）と見出し名は `.agents/PLANS.md` の表記をそのまま使い、別名を作らない。

## Design Priority

`AGENTS.md -> .agents/PLANS.md -> 雛形 -> この ExecPlan 内の補足判断`。検査ルールと `.agents/PLANS.md` が食い違ったら `.agents/PLANS.md` を正とし、ツールを合わせる。`.agents/PLANS.md` 側を直すべきだと判断したら、変更点を `Decision Log` に書いてから両方を直す。

## Autonomy and Stop Conditions

AI が仮決めしてよいこと: パーサの実装方法、エラーメッセージの文言、`status` の表の列、`--json` のスキーマ（`Interfaces and Dependencies` の最小項目を満たす範囲）、テストの構成、001・002 に入れる値（下の方針の範囲）。

止めて人に渡す条件:

- `.agents/PLANS.md` の書式そのもの（状態の種類、状態行の項目）を変えないと検査が成り立たないと分かったとき
- 既存 ExecPlan 001・002 の本文を書き換えないと検査を通せないとき
- ブランチ保護・必須チェックの設定が要るとき（設定は人が行う。必要なチェック名を `Outcomes & Retrospective` に書いて渡す）
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに次を実行し、すべて終了コード 0 であることを確かめる。

    python3 -m unittest discover -s .agents/scripts/tests -v
    python3 .agents/scripts/plans.py lint
    bash .claude/scripts/tests/test-hook-entry.sh

`unittest` は Python 3.12 以降、テストが1件も実行されないと終了コード 5 を返す。CI は Python 3.12 を使い、0 件実行を失敗として扱えることを確かめる。

レビューの観点:

- 検査が「通るべきものを落とす」より「落とすべきものを通す」方が危険。各ルールに、崩れた入力で失敗するテストがあるか
- 読めない ExecPlan・解釈できない行を黙って飛ばしていないか（Fail Fast。飛ばすなら理由を出力する）
- 依存の循環検出が自己参照・3者以上の循環を捕まえるか
- ワークフローが PR の差分の場所に関係なく走り、必須チェックにできる形か

## Progress

- [x] U1: （2026-12-16 20:10 JST）ExecPlan のパーサと `lint` の状態行・必須節・Progress 書式・`[U<n>]` 対応・ファイル名の検査を作り、単体テストを書いた。検証: unittest 91 件・`lint` 通過（3b30133）。レビュー: Fable 2 回（初回は修正必須 2 件で修正、再レビューで修正必須 0 件）。
- [x] U2: （2026-12-16 20:10 JST）`Depends On` の参照切れ・自己依存・循環・重複と、`Milestone` のロードマップ照合を足した。検証: U1 と同じ（3b30133）。レビュー: 同上。
- [x] U3: （2026-12-16 20:10 JST）`status`・`ready`（既定 `origin/main`）・`graph` を作り、集計の前に `lint` と同じ検査を通すようにした。`graph` の出力が旧図と同じ関係であることを確かめ、ロードマップ 4.1.1 を案内に置き換えた。検証: 同上（3b30133）。レビュー: 同上。
- [x] U4: （2026-12-16 20:10 JST）001・002 に状態行を入れ（差分は状態行の 11 行だけ）、`PLANS.md` に例外を書いた。リポジトリで `lint` 終了コード 0。検証: 同上（3b30133）。レビュー: 同上。
- [x] U5: （2026-12-16 20:10 JST）`harness.yml` を作り、`CLAUDE.md`・スキル・`PLANS.md` を実在のコマンドに合わせた。PR #5 で成功（run 49780621248・49782710505）、`lint` を壊した一時コミットで失敗（run 49782568865）を確かめて取り消した。テスト 0 件の `unittest discover` は終了コード 5。レビュー: 同上。

## Surprises & Discoveries

- 独立レビュー（Fable）が、規則を1つずつ壊した 56 種の変異でテストを回し、16 種が生き残った（規則はあるのにテストが無い・アサーションが弱い）。崩れた入力を約 60 種作って検査し、Progress の単位らしい行（`* [ ]`・`1. [ ]`・空行後の字下げ・コードフェンス内の見出し）を黙って読み飛ばす穴も見つかった。どれも塞いでテストを足した（47 件 → 84 件）。
  Evidence: `.agents/scripts/tests/test_plans.py` の `LintReviewFindingsTest`・`LintMoreRulesTest`・`CollectionCommandsTest`
- PR #4 を Ready for review にすると Codex の自動レビューが走り、004 の単位ループの順序（検証・レビューの前にコミットする）の矛盾を指摘した。PR #4 のブランチで直した。
  Evidence: PR #4 のコミット `be20e5b`

## Decision Log

- Decision: ツールは python3 の標準ライブラリだけで書き、`.agents/scripts/plans.py` に置く。
  Rationale: python3 はフック（`block-destructive`）の必須依存としてすでに前提になっている。Laravel 導入後はホストで PHP を回さない方針（`CLAUDE.md`）のため、ホストで動くハーネスに PHP は使わない。標準ライブラリに限れば CI でも追加の依存なしに動く。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: 依存の充足は「依存先の ExecPlan が指定の Git 参照（既定 `origin/main`）で `Status: done`」で判定する。
  Rationale: 依存先のコードが `main` に入っていることが着手の条件。マージ済みかどうかを別に記録しなくても、`main` 上のファイルを読めば判定でき、二重管理にならない。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: 001・002 のように書式導入前に完了した ExecPlan は、状態行の不明な値を `-` で埋めることを許し、その許可は `Status: done` の ExecPlan に限る。必須節の検査は連番 003 以降に適用する。この例外は `.agents/PLANS.md` に明記する。
  Rationale: 過去の記録の本文を後から作り直すのは事実の捏造になりうる。例外を書式の仕様として明記すれば、黙って飛ばす検査にはならない。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: この ExecPlan は、ExecPlan 自体を追加する PR #4 がマージされる前に、そのブランチ（`worktree-m0-m1-execplans`）から `plan/003-execplan-lint-and-status` を切って進める。ワークツリーも PR #4 と同じものを使う。PR は `main` 向けに作り、PR #4 のマージ後は差分が 003 の分だけになる。
  Rationale: メンテナが「スムーズな開発のために進めて」と指示した（2026-12-16）。003 の仕様（`PLANS.md` の書式）は PR #4 にしか無く、`main` から切ると検査対象が存在しない。PR を積み重ねない規則（`.agents/PLANS.md`「PR の分け方」）の一度限りの例外で、PR #4 は文書だけの変更のため衝突の危険は小さい。
  Date/Author: 2026-12-16 / Claude（メンテナの指示による例外）
- Decision: `ready` が読む参照に旧形式（`plan-` の無いファイル名・状態行なし）の ExecPlan があると、黙って飛ばさず終了コード 2 で止める。
  Rationale: Fail Fast。現在の `origin/main` は旧形式なので、PR #4 とこの ExecPlan が `main` に入るまで `ready` はエラーになる。入れば解消する。
  Date/Author: 2026-12-16 / Claude
- Decision: `status`・`ready`・`graph` は、読んだ ExecPlan の集まりに `lint` と同じ検査を通し、問題が1件でもあれば集計せず終了コード 2 で止める。
  Rationale: 独立レビューで、`Depends On: 004,005`（空白なし）や連番の重複がある入力から `ready` が「着手可」を返すと分かった。004 は `ready` の先頭を着手対象に選ぶため、崩れた入力から状態を推測しない。
  Date/Author: 2026-12-16 / Claude（レビューの指摘による）
- Decision: ツールが課していて `PLANS.md` に無かった規則（PR Split の箇条書きの形、単位番号は U1 から連番、Progress の説明段落は最初の単位の前だけ、タイトルの次は空行、やめた単位は `[x]` にして理由を書く・`done` は全単位 `[x]`）を `PLANS.md` に書き足した。
  Rationale: Design Priority（`PLANS.md` が正本）。状態の種類と状態行の項目は変えていないため、止める条件には当たらない。
  Date/Author: 2026-12-16 / Claude（レビューの指摘による）

- Decision: PR #4 の再構成（`.agents/PLANS.md`「状態の表」）を取り込み、`lint` に状態の組の許可リストを足した。`ready` は `Next Actor: AI` を必須にし、`main` 上に `in_progress` があればエラーで止める（`paused`・`human` は判断待ちとして残し、対象から外すだけ。CodeRabbit の指摘で、判断待ちを誤マージの扱いで解かないようにした）。
  Rationale: 状態の定義を表に一本化し、表に無い組をツールが黙って通さないため（独立レビューで、表に無い13通りの組が lint を通ると分かった）。`done` の後のレビュー指摘として、状態は `done` のまま記録する（`.agents/PLANS.md`「状態の表」の遷移）。
  Date/Author: 2026-12-16 / Claude（メンテナの決定: PR #5 のマージ前に直す）

- Decision: コードフェンスの判定を `code_block_lines` の1か所にまとめ、CommonMark の規則で閉じる（開始と同じ記号で開始以上の長さ、後ろは空白だけ。バッククォートの開始は情報文字列にバッククォートを含めない）。見出しの読み取りと `section_lines` の両方がこれを使う。
  Rationale: 2か所でフェンスらしい行ごとに真偽値を反転していたため、4個のバッククォートの中の3個のフェンスで外側を閉じたと誤認し、コード例の中の `## Progress` を見出しとして読んで正しい文書を落としていた（Codex の指摘）。判定を重複させていたことが根本の原因。`done` の後のレビュー指摘として、状態は `done` のまま記録する。
  Date/Author: 2026-12-17 / Claude（レビューの指摘による）

- Decision: CodeRabbit の指摘を原因で3つに分けて直した。(1) フェンスの判定の適用漏れと改行: 受け入れ条件とロードマップのマイルストーン見出しもフェンスの外だけを読み、CRLF を LF と同じ行として読む。(2) 入力を黙って別の物で代用・展開しない（Fail Fast）: 空の `--ref` はエラー、参照は1度だけコミットに解決して一覧と本文を同じコミットから読む、ロードマップは「無い」と「読めない」を分ける、PR Split の範囲は展開する前に Progress の単位の数と比べる、循環の検査と `graph` の深さは再帰しない。(3) 状態の表とツールの食い違い: 最後の分割 PR は `done`・`なし`（全単位が完了した `paused`・`AI` を `lint` が拒否する）、了承済みの人待ちの理由を `着手の了承` で始めない規則を PLANS.md に書いた（ツールはもともと拒否していた）、`--exclude-in-flight` が 004 までは無いことを PLANS.md と CLAUDE.md に書いた。テストのフィクスチャのコミットは開発者の署名・フック設定を継承しない。
  Rationale: 指摘ごとではなく、同じ原因の未指摘箇所（例: 循環検査の再帰）もまとめて直すため。状態の組の許可リストは変えていない。受け入れ条件 U3（計画時点の図との比較）と U5（一時コミットで失敗を確かめる）は実施済みで、書き換えると削除に当たるため変えず、人に判断を渡した。
  Date/Author: 2026-12-17 / Claude（レビューの指摘による）

- Decision: 再レビューの指摘で3点を直した。`graph` の深さは依存先を1つずつたどる後順で求める（前の修正で兄弟の依存先をまとめて積んだため、兄弟どうしの依存を循環と同じに読み飛ばし、深さを誤っていた。Codex の指摘）。`harness` はスキップされたテストがあれば失敗にする（テストをスキップにして検証を通さない、の機械的な担保。U5 に条件を足した）。PLANS.md に、`gh pr list` は `--limit` で全件を取ること、後続の PR の単位をすべてやめるときは再了承を受けて `done`・`なし` にすることを書いた。
  Rationale: 再帰をやめる変更で後順の性質を落としたのが原因で、元の再帰と同じ順序（全依存先が決まってから親）を反復で再現した。今後の自分の修正は、push の前に独立レビューに通す。
  Date/Author: 2026-12-17 / Claude（レビューの指摘による）

- Decision: push 前の独立レビュー（厳格。修正必須 0 件・要修正 1 件）の指摘で、`paused`・`AI` は未完了の単位が残るときだけ使えると PLANS.md「状態の表」の「許される組」の下に書き、全単位が `[x]` なら「人が判断した」「再了承」「途中の PR を誤ってマージした」でも `done`・`なし` にすると定めた（`lint` の検査の根拠を表の側に置いた）。あわせて、状態行の重複の走査もフェンスを見る、広すぎる PR 範囲を二重に報告しない、PR Split の先頭 0 の単位番号を拒否する、ロードマップがディレクトリのときは「無い」と取り違えずに止める、`harness` のスキップ判定を結果の最後の行だけで行う、を直した。`--root` がリポジトリのサブディレクトリのときの `read_ref` は、大きな音で失敗するだけなので直していない。
  Rationale: 規則がツールにだけあり状態の表に無いと、表どおりの遷移でツールが落ちる。状態の組の許可リストは変えていない。
  Date/Author: 2026-12-17 / Claude（独立レビューの指摘による）
## Outcomes & Retrospective

達成: ExecPlan の書式・依存・Milestone を `plans.py lint` と PR ごとの `harness` ワークフローで機械的に検査できるようになった。状態・依存関係・着手できる ExecPlan は `plans.py status / graph / ready` で ExecPlan から集計できる（WBS の代わり）。`status --json`・`ready --json` は 004・005 の入力になる。

人に渡すこと:

- 必須チェックの設定（ブランチ保護）: `main` への PR で `harness` ジョブ（ワークフロー `harness`）を必須にする。設定は人が行う
- `ready` は `origin/main` を読むため、PR #4 とこの ExecPlan が `main` に入るまでは終了コード 2 で止まる（旧形式のファイルが残っているため）。入れば解消する

残課題: 字下げや `* ` の箇条書きの受け入れ条件は検査対象外（参考扱い）。ExecPlan 編集時に検査を走らせるフックは作っていない（CI とスキルの手順で足りるかを運用で見る）。

学び: 実装者が書いたテストだけでは「落とすべきものを通す」穴が残った。独立レビューが規則を1つずつ壊す変異と崩れた入力で確かめたことで 16 種の見逃しが見つかった。守りの仕組みには変異で確かめるレビューが効く。Progress は単位ごとではなく最後にまとめて記録した（同じセッションで全単位を続けて終えたため。各行の日時はまとめて記録した時刻）。

## Context and Orientation

ExecPlan は `.agents/plans/plan-{連番3桁}-{名前}.md` に置く Markdown で（連番は `plan-` の直後の3桁から読む）、仕様は `.agents/PLANS.md`、雛形は `.agents/skills/execplan-create/references/execplan-template.md` にある。タイトル（`# ` で始まる1行目）の直下に、次の10行の状態行が並ぶ。

    Status: todo | in_progress | paused | done
    Autonomy Level: A（…）| B（…）| C（…）
    Scope: …
    Excluded: …
    レビュー強度: 標準 | 厳格 — 理由
    Milestone: M0 | M1 | … | -
    Depends On: 003, 004 | なし
    Approved: 未 | YYYY-MM-DD 了承者
    Next Actor: AI | human — 待っている判断 | なし（done のときだけ）
    GitHub: 未同期 | Issue #12

本文には雛形の `## ` 見出し（`Purpose / Big Picture`、`Source Documents`、`Scope Boundary`、`Open Questions Check`、`Terminology Check`、`Design Priority`、`Autonomy and Stop Conditions`、`Quality Gates and Review`、`Progress`、`Surprises & Discoveries`、`Decision Log`、`Outcomes & Retrospective`、`Context and Orientation`、`Plan of Work`、`Concrete Steps`、`Validation and Acceptance`、`Idempotence and Recovery`、`Artifacts and Notes`、`Interfaces and Dependencies`）が並ぶ。`## PR Split` は任意。

`Progress` の各行は `- [ ] U<n>: …` か `- [x] U<n>: （YYYY-MM-DD HH:MM JST）…` の形で、1単位1行。`Validation and Acceptance` の各条件行は `[U<n>]` で始まり、全単位に1つ以上の条件が要る。`Progress` の行頭の `U<n>:` は 2026-12-16 に `.agents/PLANS.md` へ追加した書式で、001・002 には無い（001・002 は単位番号の検査の対象外にする）。

Tulpa は WBS を持たない。マイルストーンは `docs/architecture/mvp-implementation-roadmap.md` に `## 4.0 M0. 開発ハーネスの整備` のような見出しで定義され、各マイルストーンの節に「ExecPlan の分割案」がある。ロードマップは状態を持たず、ExecPlan と対応づけるのは ExecPlan の `Milestone` 行だけ。ロードマップ「4.1.1」には計画作成時の依存関係の図が手書きで残っており、この ExecPlan で `graph` への案内に置き換える（正本は各 ExecPlan の `Depends On`）。

既存のハーネスのテストは `.claude/scripts/tests/` の bash スクリプトで、`.github/workflows/claude_hooks.yml` がフック関連のパスを触った PR でだけ回している。Actions はコミット SHA で固定し、`persist-credentials: false`・`permissions: contents: read` にしている。新しいワークフローもこれに倣う。

## Plan of Work

U1 では `.agents/scripts/plans.py` に、ExecPlan ファイルを読んで「タイトル・状態行の辞書・見出しの一覧・Progress の単位一覧・受け入れ条件の `[U<n>]` 一覧」を返すパーサを書く。`lint` はこの結果に規則を当て（ファイル名が `plan-{連番3桁}-{英小文字・数字・ハイフン}.md` の形で、連番が重複しないことも検査する）、`ファイル:行: メッセージ` の形でエラーを出す。規則は `.agents/PLANS.md` の各節に対応させ、どの規則がどの節に基づくかをコード上の識別子で辿れるようにする。

U2 では `Depends On` の連番が実在するか、自分自身を含む循環が無いかを検査し、ロードマップの見出しからマイルストーン ID を読んで、`Milestone` 行がそのどれか（または `-`）であるかを検査する。

U3 では `status`（人向けの表。`--milestone` で絞れる）、`graph`（`Depends On` からの依存関係図をテキストで出す）、`ready`（`.agents/PLANS.md`「着手できる ExecPlan と再開」の条件のうち git だけで判定できるもの: `Approved` が日付、依存がすべて `done`、`Status` が `todo` か `paused`、`Next Actor: AI`。`main` 上の `in_progress` はエラー）を作る。依存先の状態は `--ref`（既定 `origin/main`）の `git show <ref>:<path>` で読む。参照が無い（fetch していない等）ときは黙って作業ツリーで代用せず、エラーで止める。

U4 では 001・002 に状態行を入れ、`.agents/PLANS.md` に「書式導入前の完了済み ExecPlan の例外」を書く。

U5 では `harness` ワークフローを作る。すべての PR で走らせ（パスで絞らない）、`unittest` と `lint` を実行する。既存の `claude_hooks` ワークフローはそのまま残す（ExecPlan 004 で検証の入口へまとめる）。最後に `CLAUDE.md` の「ExecPlan 003・004 で入る予定のコマンド」のうち `plans.py` の行を、実在するコマンドとして上の欄へ移す。

## Concrete Steps

作業ディレクトリはこの ExecPlan のワークツリーのルート。

    python3 .agents/scripts/plans.py lint
    # → 全 ExecPlan が通れば何も出さず終了コード 0

    python3 .agents/scripts/plans.py status
    # → 連番・タイトル・Milestone・Status・Next Actor・依存の充足の表

    python3 .agents/scripts/plans.py graph
    # → Depends On からの依存関係図

    python3 .agents/scripts/plans.py ready --json
    # → 着手可能な ExecPlan の配列（JSON）

    python3 -m unittest discover -s .agents/scripts/tests -v
    # → 全テスト OK、終了コード 0

## Validation and Acceptance

- [U1] 状態行の欠落・順序違い・未知の `Status` 値・`Approved` の不正な形・`Next Actor` の不正な形、必須節の欠落、Progress の書式違反、受け入れ条件の無い単位、`plan-` で始まらないファイル名・連番の重複を含むテスト用 ExecPlan それぞれで、`lint` が該当行を示すエラーと終了コード 1 を返す（単体テストで確かめる）
- [U2] 存在しない連番への依存、自己依存、3つの ExecPlan の循環、ロードマップに無い `Milestone` のそれぞれで `lint` が失敗する（単体テスト）
- [U3] リポジトリで `plans.py graph` を実行すると、003〜011 の依存関係がロードマップ「4.1.1」に計画時点で書いた図と同じ関係で出る。その後ロードマップの図はコマンドへの案内に置き換わっている
- [U3] テスト用の一時 Git リポジトリで、依存先が `main` 上で `done` のときだけ `ready` に現れる。`Approved: 未` のとき、`Next Actor` が `AI` でない（`todo` や `paused` で `human — …`）ときは現れない。`Next Actor: AI` の `todo` と `paused` だけが現れる。`main` 上に `in_progress` があるとエラーで止まる。`--ref` に存在しない参照を渡すとエラーで止まる（単体テスト）
- [U4] リポジトリのルートで `python3 .agents/scripts/plans.py lint` が終了コード 0 を返す。001・002 の本文の差分が状態行だけである（`git diff` で確かめる）
- [U5] PR で `harness` ワークフローが走り、成功する。わざと `lint` を失敗させるコミットを一時ブランチで push すると、`harness` が失敗する（確かめた後、その一時ブランチは消す。削除は人の確認を取る）
- [U5] テストを0件にした状態で `python3 -m unittest discover` を実行すると終了コード 5 になり、ワークフローが失敗扱いにする。対照として空の一時ディレクトリを `-s` に渡すと終了コード 5、CI と同じ `python3 -m unittest discover -s .agents/scripts/tests` は終了コード 0（リポジトリのルートで `-s` を付けないと `.agents/scripts/tests` を探索しないため、0件の検出は CI と同じ探索条件で確かめる）
- [U5] スキップされたテストがあると `harness` の Unit tests の手順が失敗する（`setUpModule` で `unittest.SkipTest` を送出するテストだけのディレクトリで、同じ手順のスクリプトが終了コード 1 を返し、今のテストでは 0 を返す）

## Idempotence and Recovery

`plans.py` は読み取りだけで、何度実行しても状態を変えない。U4 の状態行の追加は手作業の編集で、やり直しは `git checkout -- <file>` で戻せる（自分の未コミット変更に限る）。

中断後の再開: この ExecPlan の作業ブランチ（名前の例外は `.agents/PLANS.md`「導入期の規則」）とそのワークツリーで、`Progress` の未完了の最初の単位から再開する。再開前に `git status --short` で未コミットの変更を確かめ、自分の途中の変更なら単位の受け入れ条件を再実行してから続ける。

## Artifacts and Notes

（実装中に重要な出力を書く）

## Interfaces and Dependencies

python3（3.12 以上を CI で使う。ローカルは 3.10 以上で動くようにする）。標準ライブラリのみ。`git` コマンド。

`plans.py status --json` と `ready --json` は、少なくとも次の項目を持つオブジェクトの配列を返す。ExecPlan 004・005 はこの項目に依存するため、項目名を変えるときは両方の利用側も直す。

    {
      "id": "003",
      "path": ".agents/plans/plan-003-m0-execplan-lint-and-status.md",
      "title": "…",
      "status": "todo",
      "milestone": "M0",
      "depends_on": [],
      "deps_satisfied": true,
      "approved": null | "2026-12-16 yamamoto",
      "next_actor": "AI" | "human" | null,   // null は Next Actor: なし（done）
      "next_actor_reason": "…" | null,
      "review_strength": "標準" | "厳格" | null,   // null は書式導入前の 001・002（レビュー強度: -）
      "github_issue": null | 12,
      "units": [{"id": "U1", "done": false, "text": "…"}],
      "pr_split": [{"name": "PR1", "units": ["U1", "U2"]}]
    }

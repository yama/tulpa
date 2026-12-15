# ExecPlan から GitHub Issue・子 Issue・Projects へ一方向に同期する

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `.agents/scripts/github_sync.py` とそのテスト（新設）・`.agents/github-sync.json`（新設、秘密情報を含まない設定）・`.github/pull_request_template.md`（新設）・`scripts/verify.sh` のスイート登録・`.agents/PLANS.md` の `GitHub` 行の説明・`.agents/skills/execplan-run/SKILL.md` の同期手順の記述・`.agents/plans/plan-005-*.md` の `GitHub` 行（自分の Issue の書き戻し）・`AGENTS.md` の GitHub 操作節
Excluded: GitHub の設定（Projects の作成とフィールド定義、ラベル・マイルストーンの作成、Secrets、ブランチ保護）は人が行う。GitHub Actions からの自動同期、手書きの Issue（ExecPlan を持たない作業）の編集
レビュー強度: 厳格 — 外部サービス（GitHub）への送信を自動化するため
Milestone: M0
Depends On: 003, 004
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、ExecPlan の状態が GitHub に写る。メンテナは GitHub Projects のボードで、各 ExecPlan の状態、依存関係、そして次に誰が判断するか（AI か人か、人なら何の判断か）を一覧できる。同期は ExecPlan から GitHub への一方向で、GitHub 側を編集しても ExecPlan は変わらず、次の同期で上書きされる。何度実行しても Issue・子 Issue・Projects の項目は重複しない。AI が作った Issue・PR・コメントには、AI が作成したことが本文とラベルで分かる。

確認方法: `python3 .agents/scripts/github_sync.py` を引数なしで実行すると、何をどう作る・変えるかの予定だけが表示され、GitHub には何も送らない。`--apply` を付けると実際に反映される。続けてもう一度 `--apply` を実行すると「変更なし」になる。

## Source Documents

- `AGENTS.md`「GitHub 操作」: 進捗の正本は作業の大きさで決まり、ExecPlan がある作業では Issue・Projects は写し。AI が作った Issue・PR・コメントには明記する
- `.agents/PLANS.md`「冒頭の状態行」（`GitHub` 行）「PR の分け方」（`PR Split` と子 Issue）「ExecPlanを作成するタイミング」（ExecPlan が不要な作業は Issue が正本）
- `.agents/knowledge/agent-authority.md`: 了承済み ExecPlan の範囲での Issue・Projects の更新は確認なしで可。Projects の作成とフィールド定義、ラベル体系は人の判断
- ExecPlan 003: `plans.py status --json` の項目（この ExecPlan の入力）
- ExecPlan 004: `execplan-run` が状態の変わるたびに同期スクリプトを呼ぶ
- `docs/architecture/mvp-implementation-roadmap.md`: マイルストーン ID（`M0`〜`M3`）
- `docs/architecture/open-questions.md`: このタスクに影響する `未解決` は無い

## Scope Boundary

やること:

- `Status` が `done` 以外、または `main` 上でまだ Issue が閉じていない ExecPlan ごとに Issue を1つ作り、更新する
- `## PR Split` を持つ ExecPlan では、PR ごとに子 Issue を作り、ExecPlan の Issue を親にする
- `Depends On` を Issue どうしの依存関係（blocked by）として張る
- Projects の項目を追加し、フィールド（状態・次の判断者・マイルストーン・ExecPlan 連番）を更新する
- 予定の表示（既定）と反映（`--apply`）を分ける
- 初回の GitHub 設定（Projects・フィールド・ラベル・マイルストーン）について、人が実行するコマンドを表示する `--print-setup`
- PR テンプレートに AI 作成の明記・目的・受け入れ条件・検証結果・ExecPlan へのリンク・`Closes #` の欄を置く（ExecPlan も Issue も無い小さな PR では、目的と受け入れ条件の欄が正本になる）

やらないこと:

- GitHub から ExecPlan への逆方向の同期
- GitHub Actions での自動同期（トークンの管理が要る。必要になったら別の ExecPlan で扱う）
- ExecPlan を持たない手書きの Issue の作成・編集。同期スクリプトは、自分が作った印のある Issue だけを触る
- Issue のクローズ（PR のマージによる自動クローズに任せる）

## Open Questions Check

`docs/architecture/open-questions.md` の項目はアプリの設計の論点で、このタスクには影響しない。

## Terminology Check

Projects の「次の判断者」フィールドの値は `AI` / `人` とし、ExecPlan の `Next Actor` の理由文をそのまま写す。「承認」ではなく「了承」を使う（ExecPlan 004 と同じ理由）。

## Design Priority

`AGENTS.md -> .agents/knowledge/agent-authority.md -> .agents/PLANS.md -> この ExecPlan`。GitHub 側の都合で ExecPlan の書式を変えたくなったら、`.agents/PLANS.md` の変更として止めて人に渡す。

## Autonomy and Stop Conditions

AI が仮決めしてよいこと: Issue 本文の構成、マーカーの形式、GraphQL と REST の使い分け、`--json` 出力の形、テスト用の偽 `gh` の作り方、状態から Projects の列への対応（下の Decision Log の範囲）。

止めて人に渡す条件:

- Projects・フィールド・ラベル・マイルストーンを GitHub に作る必要が出たとき（`--print-setup` の出力を添えて人に渡す。作るのは人）
- `gh` の認証スコープの追加（`project` スコープなど）が要るとき
- 実在の GitHub に対して `--apply` を初めて実行するとき。この ExecPlan 自体の Issue だけを対象に1回実行し、結果を人に見せてから広げる
- GitHub の Issue 依存関係（blocked by）の API が使えず、代わりの表現を選ぶ必要が出たとき
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる。テストは本物の GitHub に接続せず、`PATH` の先頭に置いた偽の `gh` で、送られた呼び出しを記録して確かめる。

レビューの観点:

- 2回目の実行で作成系の呼び出しが1つも出ないか（重複防止）
- 手書きの Issue（マーカーの無いもの）を一切変更しないか
- 既定が予定の表示だけで、`--apply` が無ければ書き込み系の呼び出しが出ないか
- AI 作成の明記がすべての Issue・子 Issue・コメントに入るか
- GitHub の API エラーを握りつぶさず、どの ExecPlan のどの操作で失敗したかを出して非ゼロで終わるか
- トークンや個人情報をログ・Issue 本文に出さないか

## Progress

- [ ] U1: Issue の本文を ExecPlan から組み立てる部分と、マーカーによる既存 Issue の特定を作り、偽 `gh` を使ったテストの仕組みを用意する
- [ ] U2: 予定の表示と `--apply` による Issue の作成・更新、`GitHub` 行の書き戻しを作る。2回目の実行で作成が出ないことをテストする
- [ ] U3: `PR Split` からの子 Issue と、`Depends On` からの依存関係を作る
- [ ] U4: Projects の項目追加とフィールド更新、`--print-setup` を作る
- [ ] U5: PR テンプレート、`verify.sh` へのスイート登録、`execplan-run`・`.agents/PLANS.md`・`AGENTS.md` の記述を合わせる
- [ ] U6: 人が初回の GitHub 設定を済ませた後、この ExecPlan の Issue だけを対象に `--apply` を実行し、2回目が変更なしになることを確かめる。全件の同期は `main` に入った後に人が行う

## Surprises & Discoveries

（まだ無し）

## Decision Log

- Decision: 同期の対象は ExecPlan だけで、Issue 本文に `<!-- tulpa-execplan: <連番> -->` のマーカーを入れて自分の Issue を特定する。Issue 番号は ExecPlan の `GitHub` 行に書き戻してコミットする。作成前には `gh issue list --label execplan --state all` でマーカーを照合し、`GitHub` 行が未同期でもマーカー付きの Issue があればそれを使う。
  Rationale: GitHub の検索 API は反映が遅れることがあり、直後の再実行で重複を作りうる。一覧の取得は即時に反映される。書き戻しと照合の二重化で、どちらかが欠けても重複しない。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: Projects はメンテナ（`yama`）の配下に Tulpa 専用のものを新しく作る。作成とフィールド定義は人が行い、スクリプトは `--print-setup` で必要なコマンドを示すだけにする。
  Rationale: メンテナの決定（2026-12-16）。Projects の作成とフィールド定義は権限規定で人の判断。
  Date/Author: 2026-12-16 / メンテナ決定
- Decision: Projects の「状態」フィールドは、`todo`→`未着手`、`Approved: 未`→`了承待ち`、`in_progress`→`進行中`、`paused` かつ `Next Actor: human`→`判断待ち`、`done` で PR が未マージ→`レビュー待ち`、Issue がクローズ済み→`完了` に対応させる。
  Rationale: 「次に誰が動くか」をボードの列だけで読めるようにするため。値の正本は ExecPlan の状態行で、この対応は写し方の規則にすぎない。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: ラベルは `execplan` と `ai-generated` の2つ、マイルストーンは GitHub の Milestone（`M0`〜`M3`）を使う。
  Rationale: 新しい語彙を増やさず、GitHub の標準機能で絞り込めるようにするため。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）

## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

Tulpa はフリーランスエージェント業務の OSS で、開発の進捗は ExecPlan（`.agents/plans/` の Markdown）の冒頭の状態行が正本になる。状態行は `Status`（`todo` / `in_progress` / `paused` / `done`）、`Milestone`、`Depends On`（先に `main` へ入る必要がある ExecPlan の連番）、`Approved`（人の着手了承。`未` か日付と了承者）、`Next Actor`（`AI` か `human — <待っている判断>`）、`GitHub`（同期スクリプトが書く `Issue #<番号>`）などを持つ。仕様は `.agents/PLANS.md`。

ExecPlan 003 の `python3 .agents/scripts/plans.py status --json` が、全 ExecPlan の状態を次の形で返す（この ExecPlan の入力）。

    [{"id": "003", "path": "…", "title": "…", "status": "todo", "milestone": "M0",
      "depends_on": [], "deps_satisfied": true, "approved": null,
      "next_actor": "human", "next_actor_reason": "着手の了承",
      "review_strength": "厳格", "github_issue": null,
      "units": [{"id": "U1", "done": false, "text": "…"}],
      "pr_split": [{"name": "PR1", "units": ["U1", "U2"]}]}]

ExecPlan は必須ではない（`.agents/PLANS.md`「作業の大きさと正本」）。すぐ終わる作業は Issue を作らず PR だけで進め、今はやらない作業は手書きの Issue を正本にする。手書きの Issue には同期スクリプトのマーカーが無く、スクリプトは触らない。Projects には ExecPlan の Issue と手書きの Issue が並ぶ。PR テンプレートは、ExecPlan・Issue の無い PR でも目的・受け入れ条件・検証結果を書ける形にする。

GitHub の操作には GitHub CLI `gh` を使う（認証は人が済ませる。Projects の操作には `project` スコープが要る）。リポジトリは `yama/tulpa`（公開）。ラベルは既定のもの（`bug` など）だけがあり、`execplan`・`ai-generated` はまだ無い。Projects もまだ無い。

権限規定（`.agents/knowledge/agent-authority.md`）では、了承済みの ExecPlan を `execplan-run` で進めるときに限り、同期スクリプト経由の Issue・子 Issue・Projects の更新を確認なしで行える。Projects の作成・フィールド定義・ラベル体系の変更は人が行う。

## Plan of Work

U1: `.agents/scripts/github_sync.py` に、`plans.py status --json` の結果から Issue のタイトル（`[plan-003] <タイトル>`。ファイル名・ブランチ名と同じ印）と本文を作る関数を書く。本文の冒頭に「この Issue は AI（Claude Code）が ExecPlan から自動生成した写しで、正本は ExecPlan。ここを編集しても次の同期で上書きされる」と明記し、ExecPlan への GitHub 上のリンク、状態・次の判断者・依存（Issue へのリンク）・単位のチェックリストの写し・最終同期時刻、マーカーを置く。テストは `.agents/scripts/tests/` に置き、偽の `gh` を一時ディレクトリに作って `PATH` の先頭に入れ、呼び出しの引数を記録し、用意した JSON を返させる。

U2: 既定（`--apply` なし）では、行う予定の操作を一覧するだけで、書き込み系の `gh` 呼び出しを出さない。`--apply` では、マーカー照合 → 無ければ作成・あれば本文とラベルとマイルストーンの更新 → 新しく作ったら ExecPlan の `GitHub` 行を書き換える。書き換えたファイルはスクリプトではコミットしない（コミットは `execplan-run` か人が行う）。`--plan <連番>` で対象を絞れる。Issue の作成と `GitHub` 行の書き戻しは、その ExecPlan のブランチで `--plan <自分の連番>` を付けたときだけ行う（`execplan-run` の呼び方）。`--plan` を付けない全件の `--apply` は、`main` を取り出した作業ツリーでしか動かさない（現在のブランチが `main` でなければエラーで止める）。全件の実行は人が行い、書き戻しのコミットも人が `main` へ入れる（AI は `main` へ push できないため）。

親 Issue は ExecPlan の最後の PR の本文の `Closes #<親 Issue>` で、子 Issue は各 PR の `Closes #<子 Issue>` で閉じる（`.agents/PLANS.md`「PR の分け方」）。スクリプトは Issue を閉じない。

U3: `PR Split` のある ExecPlan では、PR ごとの子 Issue（`[plan-006 / PR1] …`）を作り、GitHub の sub-issue として親につなぐ。`Depends On` は、GitHub の Issue 依存関係（blocked by）として張る。この API が使えないと分かったら、止めて人に渡す（本文の記載だけで代用するかを人が決める）。

U4: Projects の番号は `.agents/github-sync.json` に置く（番号は秘密情報ではない）。フィールドの ID は実行時に名前から引く。Issue を Projects に追加し、「状態」「次の判断者」「ExecPlan」を更新する。`--print-setup` は、Projects・フィールド・ラベル・マイルストーンを作る `gh` コマンドを表示するだけで実行しない。

U5: `.github/pull_request_template.md` に、AI 作成の明記の欄、目的、受け入れ条件、検証結果、ExecPlan へのリンク（あれば）、`Closes #`（あれば）の欄を置く。`verify.sh` に同期スクリプトのテストをスイートとして登録する。`execplan-run` の同期手順・`.agents/PLANS.md` の `GitHub` 行・`AGENTS.md` の記述を実装に合わせる。

U6: 人に `--print-setup` の出力を渡して初回設定を依頼し（ここで `paused`・`Next Actor: human — GitHub の初回設定`）、終わったら `--plan 005 --apply` を2回実行して結果を見せる。全 ExecPlan の初回の同期は、この ExecPlan が `main` に入った後に、人が `main` の作業ツリーで `--apply` を実行する（手順を `Outcomes & Retrospective` に書いて渡す）。

## Concrete Steps

    python3 .agents/scripts/github_sync.py
    # → 予定の一覧（作成 N 件・更新 M 件・変更なし K 件）。GitHub へは何も送らない

    python3 .agents/scripts/github_sync.py --plan 005 --apply
    # → Issue を作成または更新し、ExecPlan 005 の GitHub 行を書き換える

    python3 .agents/scripts/github_sync.py --plan 005 --apply
    # → 「変更なし」

    python3 .agents/scripts/github_sync.py --print-setup
    # → 人が実行する初回設定のコマンド一覧（実行はしない）

## Validation and Acceptance

- [U1] 生成した Issue 本文に、AI 作成の明記・ExecPlan へのリンク・状態・次の判断者・依存・単位のチェックリスト・マーカーが含まれる（単体テスト）
- [U2] 偽 `gh` を使ったテストで、`--apply` なしの実行では書き込み系の呼び出しが0件になる
- [U2] 偽 `gh` を使ったテストで、1回目の `--apply` で作成が1件、`GitHub` 行が書き換わる。2回目の `--apply` では作成が0件になる。`GitHub` 行を `未同期` に戻しても、マーカー照合で既存 Issue を見つけて作成が0件になる
- [U2] マーカーの無い Issue が一覧にあっても、その Issue への書き込み系の呼び出しが出ない（単体テスト）
- [U2] 偽 `gh` がエラーを返すと、スクリプトは ExecPlan の連番と操作名を表示して非ゼロで終わる（単体テスト）
- [U3] `PR Split` を持つテスト用 ExecPlan で子 Issue が PR の数だけ作られ、親につながる。依存先の Issue へ blocked by が張られる。2回目の実行では作成が0件になる（単体テスト）
- [U4] テスト用の Projects 応答で、各状態の ExecPlan が Decision Log の対応どおりの「状態」の値になる（単体テスト）。`--print-setup` が書き込み系の呼び出しを出さない
- [U5] `verify.sh` が同期スクリプトのテストを含めて通る。PR 作成画面にテンプレートが出る
- [U6] 実在の GitHub で、ExecPlan 005 の Issue が1件だけあり、`ai-generated`・`execplan` ラベルと `M0` マイルストーンが付き、Projects に「状態」「次の判断者」が入っている。続けての `--apply` が「変更なし」を返す（画面とコマンド出力で確かめる）

## Idempotence and Recovery

スクリプトは何度実行しても、同じ ExecPlan の状態なら同じ GitHub の状態に収束する。途中で失敗したら、原因を直して同じコマンドを再実行すればよい（作成済みの Issue はマーカーで見つかる）。誤って作った Issue は、人の確認を取ってからクローズする（削除しない）。

中断後の再開: ブランチ `plan/005-github-sync` とそのワークツリーで、`Progress` の未完了の最初の単位から再開する。U6 は人の初回設定を待つため、`paused` のまま他の ExecPlan（M1）を進めてよい。

## Artifacts and Notes

（U6 の実行結果をここに残す）

## Interfaces and Dependencies

python3（標準ライブラリのみ）、GitHub CLI `gh`（`gh issue`・`gh api`・`gh api graphql`・`gh project`）。

    python3 .agents/scripts/github_sync.py [--apply] [--plan <連番>]... [--print-setup] [--json]
    終了コード: 0 = 成功（予定表示・反映とも） / 1 = GitHub 操作の失敗 / 2 = 使い方・設定の誤り

    .agents/github-sync.json
      { "owner": "yama", "repo": "tulpa", "project_number": <人が作成後に書く>,
        "labels": ["execplan", "ai-generated"] }

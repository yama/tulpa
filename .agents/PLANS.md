# Codex Execution Plans (ExecPlans)

このドキュメントはTulpaにおけるExecPlanの仕様書です。複雑な機能実装・大きなリファクタリングを行う際は、このドキュメントに従ってExecPlanを作成してから実装を開始してください。

---

## ExecPlanとは

ExecPlanは「自己完結した設計書」です。ExecPlanと、そこから識別子で指した正本だけを読めば、このリポジトリに関する前提知識がない人（またはAI）でも、実装を完遂できる状態を目指します。

ExecPlanは生きたドキュメントです。実装中に発見したことや設計変更は必ずExecPlanに記録します。「なぜその判断をしたか」が後から読んでわかることが重要です。

---

## ExecPlanを作成するタイミング

ExecPlan は必須ではない。作業の大きさで、何を正本にするかを決める。この表が唯一の判断基準（`AGENTS.md` からもここを参照する）。

### 作業の大きさと正本

| 作業 | 進め方 | 正本 |
|---|---|---|
| すぐ終わる（1つの PR に収まり、設計判断を含まない。バグ修正・小さな UI 調整・単一ファイルの軽微な変更など） | Claude Code の plan モードなどで計画し、そのまま PR を出す | PR（本文に目的・受け入れ条件・検証結果を書く） |
| 今はやらない・判断待ち・人に頼む | Issue を作り、着手したら 1 Issue = 1 PR で閉じる | Issue |
| 複数セッションにまたがる・設計判断を含む（複数ファイルにまたがる新機能、大きなリファクタリング、データモデルの変更、外部 API 連携など） | ExecPlan を作る | ExecPlan（Issue・Projects は写し） |

途中で規模や設計判断が出てきたら、その時点で重い段へ移す（PR や Issue から ExecPlan を作り、以後は ExecPlan を正本にする）。同じ内容を PR・Issue・ExecPlan の複数に書き分けない。

---

## ExecPlanの保存場所

```
.agents/
├── PLANS.md              # この仕様書
└── plans/
    ├── plan-003-m0-execplan-lint-and-status.md
    ├── plan-004-m0-execplan-run.md
    └── ...
```

ファイル名は `plan-{連番3桁}-{機能名}.md` の形式とします（機能名は英小文字・数字・ハイフン）。先頭の `plan-` は、ExecPlan の連番を Issue・PR の番号や他の番号付きファイルと見分けるための印です。本文や会話では「ExecPlan 003」と書きます。

作業ブランチはファイル名から導きます: `plan/` ＋ ファイル名から `plan-` と `.md` を除いたもの（例: `plan-007-m1-auth-and-roles.md` → `plan/007-m1-auth-and-roles`）。PR を分けるときは末尾に `-pr<番号>` を足します。ExecPlan の本文にブランチ名を書き写さず、「この ExecPlan の作業ブランチ」と書きます。ツールはブランチを連番の接頭辞 `plan/{連番3桁}-` で見分けます。

### ExecPlan のファイルを作る時期

ExecPlan のファイルは、**依存する ExecPlan が `main` に入った（または次に入る）ものだけ**作ります。それより先の作業は、ロードマップ（`docs/architecture/mvp-implementation-roadmap.md`）の「ExecPlan の分割案」に、目的・範囲・依存・未決事項・詳細化のときに満たす条件だけの概要で置きます。存在しないコードの上に何層も先の手順を書くと、書式や前提が変わるたびに古くなり、レビューでも実行前の誤りを見つけにくいためです。連番は分割案で予約し、ファイルを作るときに使います。

---

## ExecPlanの書き方

### 原則

- **自己完結**: 判断に要る要点（なぜその境界か、何を守るか）は ExecPlan に書く。ただし、書式・表・スキーマ・用語・権限の境界など**他に正本がある事実は書き写さず、正本を識別子（ファイルと見出し）で指す**。書き写すと、正本を直したときに写しが古いまま残る
- **初心者向け**: このリポジトリを初めて見る人が読んでも実装できる水準で書く
- **動作する成果物**: コードが書けた、ではなく「動作するものができた」を完了の定義とする
- **観察可能な受け入れ条件**: 「HealthCheckクラスを追加した」ではなく「`/health` にアクセスするとHTTP 200が返る」のように、人間が確認できる形で書く
- **根拠を記録する**: どの文書を読んで、どの境界を採用したかを ExecPlan に明記する

### 文体

- 散文（prose）を基本とする。箇条書き・チェックリストは乱用しない
- 専門用語を使う場合は直後に定義する
- 「前述の通り」「アーキテクチャドキュメントによれば」のような出典のぼかしは使わない。正本を指すときはファイルと見出しで指す

---

## ExecPlanのスケルトン

雛形は [.agents/skills/execplan-create/references/execplan-template.md](skills/execplan-create/references/execplan-template.md) にある。
新しく作るときは `execplan-create`、記録を更新するときは `execplan-update`、了承済みの ExecPlan を自律実行するときは `execplan-run` スキルを使う。下の「導入期の規則」は、道具の無いうちに着手した ExecPlan 003・004 だけのもの。

---

## 冒頭の状態行

タイトル（1行目の `# …`）の次に空行を1行置き、3〜12行目に次の10行を置く。**`Status` がこの ExecPlan の状態の正本**（どの ref のものが正本かは下の「状態の表」）。GitHub Issue・Projects は写しで、状態を独自に持たない。工数見積もり型の WBS は持たない。ロードマップ（`docs/architecture/mvp-implementation-roadmap.md`）は ExecPlan の分割案だけを持ち、状態を持たない。

```
Status: todo
Autonomy Level: B（実行＋報告）
Scope: <触ってよい範囲>
Excluded: <触らない範囲>
レビュー強度: 標準 — <理由>
Milestone: M1
Depends On: 006
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期
```

- `Status` は `todo` / `in_progress` / `paused` / `done` の4つ。着手したら `in_progress`、中断したら `paused`、全単位の受け入れ条件を確かめたら `done`。マージ済みかどうかは `main` 上の ExecPlan が `done` かで判断する（Status に `merged` は作らない）
- `Autonomy Level` / `Scope` / `Excluded` は [.agents/knowledge/agent-authority.md](knowledge/agent-authority.md) の書式に従う
- `レビュー強度` は下の「レビュー強度」で AI が決めて書く。空欄にしない
- `Milestone` は `docs/architecture/mvp-implementation-roadmap.md` のマイルストーン ID。どれにも属さない ExecPlan は `-`。マイルストーンの進捗は、この行で ExecPlan を集計して見る
- `Depends On` は先に `main` へ入っている必要がある ExecPlan の連番をカンマ区切りで書く。無ければ `なし`。依存は ExecPlan 単位で持ち、単位どうしの依存は `Progress` の順序で表す
- `Approved` は着手を了承した日付と了承者（例: `2026-12-16 yamamoto`、`2026-12-17 AI（独立レビュー合格）`）。了承前は `未`。**レビュー強度が重要か厳格なら人だけが日付を書く**（AI は人の指示があったときだけ転記する）。標準なら、独立レビューに合格したとき AI が書いてよい（下の「状態の表」の了承の遷移）。了承済みの内容を変える PR で `未` へ戻すのは AI がしてよく、戻さなければならない（下の「状態の表」の遷移）。了承済みの ExecPlan だけが自律実行と、了承に含まれるリモート操作の対象になる
- `Next Actor` は次に動く主体。`AI` か、`human — <何の判断・作業を待っているか>` か、`なし`（`done` のときだけ）。許される組み合わせは下の「状態の表」

- `GitHub` は同期スクリプトが書く Issue 番号（例: `Issue #12`）。手で書かない。未同期なら `未同期`

## 状態の表

状態は `Status`・`Approved`・`Next Actor` の組で表す。**この節の3つの表が状態の唯一の定義**で、ツール（`plans.py`・`execplan-run`・同期スクリプト）と他の文書はここを指し、書き写さない。表に無い組・遷移は使わない（許可リスト）。`plans.py lint` は組を、`plans.py ready` は `main` 上の作業途中の組を検査する。遷移は ref どうしの比較が要るので、ツールでは検査せず、`execplan-run` と人がこの表に従う。

### どの ref が何の正本か

| ref | 正本として持つもの |
|---|---|
| `main` | 了承（`Approved`。例外は作業中の再了承で、作業ブランチの PR の中で書く）、依存の完了（`done`）、着手前（`todo`）の状態、PR 分割の区切りでマージされた `paused` |
| 作業ブランチ（`plan/{連番3桁}-…`） | 着手後の `Status`・`Next Actor`・`Progress`・記録の節。マージで `main` に入る |
| GitHub の open PR | 作業中かどうか。同じリポジトリの作業ブランチを head とする open PR（draft を含む。fork からの PR は数えない）があれば作業中 |

`execplan-run` は着手の最初のコミット（`Status: in_progress`）をすぐ push して draft PR を作る（PR を分けるときは PR ごとに同じことをする）。だから作業中の ExecPlan は必ず open PR を持ち、`main` だけを見ても作業中を取り違えない。draft は「まだ完成していない」印で、全単位を終えたら（PR を分けるときは各 PR の最後の単位を終えたら）`execplan-run` が Ready for review にする（Codex の自動レビューが始まる）。

作業ブランチではない PR（ExecPlan を作る・了承する・やめる PR、設計書だけの PR など）は、`plan/` で始まるブランチを使わない。ExecPlan を作る PR は `execplan/{連番3桁}-{機能名}` のブランチで出す。

### 許される組

| Status | Approved | Next Actor | 意味 |
|---|---|---|---|
| `todo` | `未` | `human — 着手の了承` | 了承待ち |
| `todo` | 日付 | `AI` | 了承済み。依存が `done` なら着手できる |
| `todo` | 日付 | `human — <理由>` | 了承済みだが、着手前に人の作業が要る（初期設定など） |
| `in_progress` | 日付 | `AI` | 作業中（作業ブランチの上だけに現れる） |
| `paused` | 日付 | `AI` | AI が再開してよい中断（PR 分割の区切りなど） |
| `paused` | 日付 | `human — <理由>` | 人の判断・作業待ち |
| `done` | 日付 | `なし` | 全単位の受け入れ条件を確かめた |
| `done` | `-` | `なし` | 書式導入前に完了した ExecPlan 001・002 だけ（下の「書式導入前に完了した ExecPlan」） |

`Next Actor` の `human — <理由>` の理由は自由に書けるが、了承待ちは補足を付けずに `human — 着手の了承` と書く（ツールが了承待ちを見分けるため）。補足は `Decision Log` に書く。`human — 着手の了承` は `Approved: 未` とだけ組める。了承済みの人待ちの理由は `着手の了承` で始めない（了承待ちと見分けられなくなる）。

`paused`・`AI` は、`Progress` に未完了の単位が残っているときだけ使える。下の遷移（「人が判断した」「了承済みの内容を変える（作業中）」の再了承、「途中の PR を誤ってマージした」など）で `paused`・`AI` になるはずの時点で全単位が `[x]` なら、代わりに `done`・`なし` にする（全単位の完了と同じ）。

### 遷移

| 契機 | 誰が | どの ref で | 変化 |
|---|---|---|---|
| 作成 | AI（`execplan-create`。「ExecPlan のファイルを作る時期」を満たせば依頼なしでよい）か人 | `execplan/…` ブランチの PR | ファイルを足す。`todo`・`未`・`human — 着手の了承` |
| 了承 | 重要・厳格は人（AI は人の指示があるときだけ転記）。標準は AI（独立レビューが ExecPlan を読んで合格としたとき。指摘は直してから） | `main` へ入る PR（作成の PR の中でもよい） | `todo`・`未`・`human — 着手の了承` → `todo`・日付・`AI`。着手前に人の作業が要るなら `todo`・日付・`human — <理由>` |
| 着手前の人の作業が済んだ | 人（AI は人の指示で転記） | `main` へ入る PR | `todo`・日付・`human — <理由>` → `todo`・日付・`AI` |
| 了承済みの内容を変える（着手前。`todo` のときだけ。`main` 上の `paused`（PR 分割の区切り・途中の PR の誤マージ）は着手後なので、次の作業ブランチの最初のコミット（再開。`paused`・`human` なら「人が判断した」の後）で `in_progress` にしてから「作業中」の行に従う） | 変える PR を出す人か AI | `main` へ入る PR | 同じ PR で `Approved: 未`・`Next Actor: human — 着手の了承` に戻す。了承の遷移と同じ主体（重要・厳格は人、標準は独立レビューに合格した AI）がマージ前に新しい日付を書けば、そのまま了承になる（`Next Actor: AI` も同時に） |
| 了承済みの内容を変える（作業中） | 重要・厳格は `execplan-run` が止め、人が再了承する。標準は `execplan-run` が独立レビューで再了承する | 作業ブランチの PR | 重要・厳格: → `paused`・`human — 再了承: <何を変えたいか>`。変える内容を同じコミットで入れておき、人が PR の中で `Approved` を新しい日付に書き換えれば（AI は人の指示で転記し、指示のコメントを `Decision Log` に結ぶ）再了承で、`paused`・`AI` になる。標準: 変える内容と理由を `Decision Log` に書き、独立レビューが合格すれば `Approved` を新しい日付（`AI（独立レビュー合格）`）にして続ける。状態は `in_progress` のまま |
| 着手 | `execplan-run` | 作業ブランチの最初のコミット（push して draft PR） | `todo` → `in_progress`・`AI` |
| 単位の完了 | `execplan-run` | 作業ブランチ | `Progress` だけ変わる |
| 人の判断が要る（`execplan-run`「ループの上限と止める条件」に当たるとき（推奨案が決まらない・ループが収束しないなど）はすぐ。それ以外の「人が決めること」に当たる判断は、依存しない単位が尽きたとき（`execplan-run` の判断のまとめ）。それまでは `in_progress` のまま進める） | `execplan-run` | 作業ブランチ | → `paused`・`human — <理由>` |
| 人が判断した | 人（メンテナが PR のコメントで指示し、AI が転記してよい） | 作業ブランチ | `paused`・`human` → `paused`・`AI` |
| 再開 | `execplan-run` | 作業ブランチ | `paused`・`AI` → `in_progress`・`AI` |
| PR 分割の区切り（次の PR があるときだけ。最後の PR は「全単位の完了」） | `execplan-run` | PR<n> のブランチ | → `paused`・`AI`（PR<n> がマージされると `main` に現れ、次の PR を始めてよい合図になる） |
| 全単位の完了 | `execplan-run` | 作業ブランチ | → `done`・`なし`。`execplan-run` が PR を Ready for review にし、`agent-authority.md`「自律マージの条件」を満たせばマージする（厳格の ExecPlan は人の指示を待つ。重要の ExecPlan は条件 7 も満たせば AI がマージする） |
| レビュー指摘（`done` の後、または PR 分割の区切りの `paused`・`AI` の後） | AI（自律。指摘が `agent-authority.md`「人が決めること」に当たるときだけ人に渡す） | 同じ作業ブランチ | 状態は変えない。修正をコミットし、`Decision Log` か `Surprises & Discoveries` に記録する。既存の `Progress` の行は書き換えない。単位を足す規模なら末尾に単位を足して `in_progress` に戻し、PR を draft に戻す（`gh pr ready --undo`）。全単位を終えたら再び Ready にする |
| マージ | AI（`agent-authority.md`「自律マージの条件」）か人 | `main` | 作業ブランチの状態がそのまま `main` の状態になる。`in_progress` や `paused`・`human` の PR はマージしない |
| 途中の PR を誤ってマージした | 気づいた AI か人（直す PR を作る。マージは `agent-authority.md`「自律マージの条件」） | `main` へ入る PR | `in_progress` なら `paused`・`AI` に直し、残りの単位は新しい作業ブランチで続ける。`paused`・`human` ならそのまま残す（判断待ちを解かない。人の判断や再了承を記録した PR が `main` に入ってから `paused`・`AI` にする） |
| PR を閉じてやり直す | 人か AI（AI は自分の PR だけ） | — | `main` は元の状態のまま、また着手できる ExecPlan になる。残ったブランチは人が消す（マージされていないブランチの削除は `agent-authority.md`「人が決めること」6。消すまで `execplan-run` は同じ名前のブランチを作れないので止まる） |
| ExecPlan をやめる | 人（AI は人の依頼で PR を作る） | `main` へ入る PR | ExecPlan のファイルを消し、ロードマップの分割案にやめた理由を1行残す。連番は再利用しない。対応する Issue は同期スクリプトか人が閉じる。依存していた ExecPlan は `lint` が参照切れで知らせるので、`Depends On` を直すか同じ PR で消す |
| `main` と衝突した | `execplan-run` | 作業ブランチ | `origin/main` をマージして解決する（rebase や force push はしない）。状態は変わらない |
| マージ後に不具合が見つかった | — | — | 状態は戻さない。「作業の大きさと正本」の表に従い、小さな PR か新しい ExecPlan で直す |

### 着手できる ExecPlan と再開

- 着手できる ExecPlan は、`main` 上で `Approved` が日付・`Depends On` がすべて `done`・`Status` が `todo` か `paused`・`Next Actor: AI` で、**作業中でない**（open PR が無い）もの。`plans.py ready` は git だけで判定できる条件を返し、`--exclude-in-flight` を付けると `gh` で open PR を読み、open PR のあるものも除く（`execplan-run` は付けて呼ぶ。open PR を判定できなければ終了コード 2 で止まる）。`main` 上に `in_progress` があれば、途中の PR がマージされた誤りなので `ready` はエラーで止まる（`paused`・`human` は着手の対象から外れるだけ）
- 作業中の ExecPlan を再開するのは、人が連番を指定して `execplan-run` を呼んだときだけ（その open PR のブランチで続ける）。`paused`・`human` のまま呼ばれたら、人の判断を確かめて「人が判断した」と「再開」の2つの遷移を記録してから続ける。連番を指定しない呼び出しは作業中の ExecPlan を選ばない。どのセッションの作業かは記録しない（人が指定する）

### 了承の効力

了承は、了承した時点の `main` 上の内容に対するもの。了承の後に次を変えるには再了承が要る。再了承する主体は了承と同じ（重要・厳格は人、標準は独立レビューに合格した AI。`レビュー強度` を変えるときは変更前と変更後のどちらかが重要か厳格なら人。記録の仕方は上の遷移の「了承済みの内容を変える」）: 状態行の `Autonomy Level`・`Scope`・`Excluded`・`レビュー強度`・`Depends On`、`Autonomy and Stop Conditions` の節、受け入れ条件の削除と緩和。単位の追加、受け入れ条件の追加（厳しくする方向）、記録の節の更新は了承の範囲内。ただし重要の ExecPlan では、記録の節の更新のほかは AI の自律マージの対象外で、人がマージする（上の「レビュー強度」）。

## 書式導入前に完了した ExecPlan

- ExecPlan 001・002（`Status: done`）に限り、状態行の分からない値を `-` で埋めてよい（状態の表の最後の行）
- 必須節・`U<n>`・受け入れ条件の検査は 001・002 に適用しない。新しく作る ExecPlan には例外を使わない

## 導入期の規則

ExecPlan 003 は `plans.py` を、004 は `execplan-run` を作る ExecPlan で、着手の時点ではその道具が無い。この節は 003・004 だけに当てはまり、005 以降には使わない。

- **ExecPlan 003（完了）**: メンテナの指示で次の5点を例外として行い、メンテナが追認した。計画の PR（PR #4）のマージ前にそのブランチから切って着手した（積み重ねた PR）。作業ブランチの名前がファイル名からの規則と違う（`plan/003-execplan-lint-and-status`）。了承は PR #4 のブランチ上の記録で進めた。`execplan-run` 無しで push と draft PR の作成をした。`Progress` を単位ごとでなく最後にまとめて記録した
- **ExecPlan 004（完了）**: PR #4 と 003 が `main` に入ってから、`main` 上の了承で着手する。選択は連番の指定で行い（`ready` の `--exclude-in-flight` はこの ExecPlan で作る）、`execplan-run` が無いので、エージェントのセッションがこの文書の手順を手で行う（着手のコミットを push して draft PR、単位ごとにコミット → 検証 → 独立レビュー（サブエージェント）→ `Progress` の記録）。検証は `verify.sh` ができる単位までは `python3 .agents/scripts/plans.py lint` と `python3 -m unittest discover -s .agents/scripts/tests` で行う。例外は「`execplan-run` を使わない」ことだけ
- 他の文書で、まだ無い道具に触れるときは「（ExecPlan 00N で用意する。それまでは `.agents/PLANS.md`「導入期の規則」）」と書く

## 本文に必ず置く節

雛形の節に加え、自律実行のために次の3節を必ず埋める。

- `Autonomy and Stop Conditions`: AI が人に確認せず進めてよい範囲と、止めて人に判断を渡す条件。条件は [agent-authority.md](knowledge/agent-authority.md) のエスカレーション基準を、この ExecPlan に固有の形で具体化する
- `Quality Gates and Review`: 単位ごと・ExecPlan 完了時に通すべき検証コマンドと、レビューの観点。合否はコマンドの終了コードと記録で判断し、自己申告で判断しない
- `Idempotence and Recovery`: 中断後の再開方法（どのブランチ・ワークツリーで、何を確かめてから続けるか）を含める

## PR の分け方

原則は **1 ExecPlan = 1 Issue = 1 PR**。1つの PR でレビューしきれない規模なら、`## PR Split` 節を置き、どの単位をどの PR に入れるかを `- PR1: U1-U3（説明）` の箇条書きで書く（PR は PR1 から順に、全単位をちょうど1つの PR に入れる。説明の括弧は任意）。同期スクリプトは PR ごとに子 Issue を作り、ExecPlan の Issue を親にする。分けた PR も同じ ExecPlan を更新する。分けない ExecPlan には `## PR Split` 節を置かない。

PR を分けたときの進め方（`execplan-run` が従う）:

- ブランチは `plan/<連番>-<名前>-pr<番号>`。PR<n+1> のブランチは、PR<n> が `main` に入ってから `origin/main` から切る（積み重ねた PR は作らない）
- 次の PR がある PR<n> の最後の単位を終えたら `Status: paused`・`Next Actor: AI` にし、PR<n> の最後の単位の `Progress` の行に「PR<n+1> は PR<n> のマージ後」と書き添え、PR<n> を Ready for review にし、`agent-authority.md`「自律マージの条件」を満たせばマージして PR<n+1> へ進む（厳格なら人の指示を待つ。重要は条件 7 も満たせば AI がマージする）。PR<n+1> の最初のコミットも着手と同じく、すぐ push して draft PR を作る。PR<n> がマージされると `main` 上でこの状態になり、`ready` に現れる（マージ待ちは open PR で分かるので `human` にしない）。最後の PR の最後の単位を終えたら、区切りではなく「全単位の完了」で `done`・`なし` にする（`lint` は全単位が完了した `paused`・`AI` を拒否する）。後続の PR の単位をすべてやめるのは ExecPlan の残りをやめることなので、レビュー強度によらず人が決める（`agent-authority.md`「人が決めること」6）。人が決めたら「了承済みの内容を変える（作業中）」の重要・厳格の手順で再了承を記録し、`done`・`なし` にする（上の「許される組」の `paused`・`AI` の条件）
- 子 Issue は各 PR の本文の `Closes #<子 Issue>` で閉じ、親 Issue は最後の PR の本文に `Closes #<親 Issue>` を足して閉じる

## レビュー強度

強度は、了承とマージを誰がするかを決める。

| 強度 | 了承・再了承 | マージ |
|---|---|---|
| 標準 | AI（独立レビューの合格） | AI（`agent-authority.md`「自律マージの条件」1〜6） |
| 重要 | 人 | AI（同じ条件に、7「人が了承した範囲から出ていない」を足す）。満たさなければ人 |
| 厳格 | 人 | 人（メンテナの指示で `merge-pr.sh --human-instructed`） |

- **標準**: 新規ファイルの追加が中心で、下の重要・厳格の項目に触れないもの
- **重要**: 次のどれかに触れ、厳格の項目に触れないもの
  1. 個人情報・契約・金額
  2. 既存テーブルのマイグレーション・データの削除
  3. 外部サービスへの送信（メール・Slack・Claude API など）
  4. 削除が主題の変更
- **厳格**: 次のどれかに触れるもの
  1. 認証・認可・権限境界（ログイン・ロール・Policy と Gate・ルートの制限・データを見てよい範囲）
  2. フック・CI など、守りの仕組みそのもの

迷ったら強いほうにする（標準と重要で迷えば重要、重要と厳格で迷えば厳格）。強度は AI が決めて書き、理由を添える。人は覆せる（覆したら了承をやり直す）。重要・厳格の ExecPlan を AI が了承することはない（`plans.py lint` が、重要か厳格で了承者が `AI` で始まるものをエラーにする）。

重要を分けた理由（2026-12-21 メンテナの決定）: 人は了承で設計と `Scope` を見ている。その範囲の中の実装のマージまで人を待たせると、M1 以降のほぼすべての ExecPlan で人の番が了承とマージの2回になり、自走が止まる。認証・認可の境界と守りの仕組みは、誤りが外から見えにくく、AI が自分の判定を変えうるので、マージも人に残す。範囲から出ていないことは `merge-pr.sh` が `plans.py` の `approval_view` で確かめる（`agent-authority.md`「自律マージの条件」7）。作業中に ExecPlan で変えてよいのは、状態行の `Status`・`Next Actor`・`GitHub` の値と、記録の節（`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective`）の本文だけ。ほかが1文字でも変われば、下の「了承の効力」で了承の範囲内とされる変更（単位の追加・受け入れ条件の追加）でも、その PR は人がマージする。単位をやめた PR も人がマージする。

重要の ExecPlan の `Scope`・`Excluded` は、バッククォートで囲んだパスを `・` で並べた列だけにする（`Excluded` は `なし` も可。`plans.py lint` が拒む）。除く理由や例外は `## Scope Boundary` に書く。

---

## Progress の書式

**`Progress` がタスクの状態の正本**（時系列ログを兼ねる）。

- 1単位を1つのチェックボックスにし、行頭に単位番号 `U<n>:` を付ける。値は `- [ ]` と `- [x]` の2つだけ（「着手中」は無い）。単位番号は U1 から順に振る
- 書式の説明などの段落は、最初の単位の行より前にだけ置く。単位の行より後ろに単位以外の行を置かない
- 完了したらチェックを付け、**同じ行へ** `（YYYY-MM-DD HH:MM JST）` と、何を終えて何を確かめたかを句点で区切って書く。`execplan-run` で進めた単位は、検証を通したコミットと独立レビューの結果も書く。折り返して2行目を作らない
- 着手後は並べ替え・削除をしない。単位を足すときは末尾へ
- 単位を分けた・やめたときは、元の行を残し、その行に理由を書き添える。やめた単位は `- [x]` にし、日時の後に「やめた。理由: …」と書く（`Status: done` は全単位が `[x]` のときだけ）
- 工数の見積・実績は持たない

```
- [x] U1: （2026-01-10 14:20 JST）稼働記録のモデルを追加した。マイグレーションが通ることを確認。検証: `scripts/verify.sh` 通過（a1b2c3d）。レビュー: 指摘なし。
- [ ] U2: 一覧画面を追加する
```

## 受け入れ条件に単位を結ぶ

`Validation and Acceptance` の各行の先頭に `[U<n>]` を付け、`Progress` のどの単位の条件かを示す。
全単位に1つ以上付ける。

---

## 書き方の追加ルール

- **他ファイルは行番号でなく識別子で指す**（関数名・見出し・クラス名）。行番号は編集ですぐずれる
- **確かめたことと推測を書き分ける**。推測には「未確認」と書く
- **実データの件数・ID を焼き込まない**。条件で書く
- **秘密情報（`.env`・鍵・接続情報）の中身を書かない**。在りかだけ書く
- `Decision Log` の理由は技術的なものだけにする
- `Decision Log` の項目は `- Decision:`・`  Rationale:`・`  Alternatives:`（任意）・`  Date/Author:` の順に書く。`Alternatives:` には比べた他の案と、採らなかった理由を書く。**仮決めと、人が後で見直しうる判断（推奨案で決めて事後に報告するもの）では書く**（見直す人が、比べた範囲を判断の材料にできるようにするため）。他の案が無い・自明な判断では省いてよい。既存の項目に後から足す必要は無い
- **各単位の受け入れ条件は、その単位までに作った物だけで確かめられるように書く**。後の単位で作るルート・画面・部品を前提にしない。前提が要るなら単位の順序を変えるか、その単位で仮の物を作る
- **「一時的に壊して確かめ、元に戻す」型の受け入れ条件を書かない**。失敗の再現はフィクスチャを使う恒久テストにする（検査やフックなど守りの仕組みも同じ）。一時ブランチや一時コミットは、消すときに人の確認が要り、検証のコミットとも両立しないため
- **受け入れ条件はコマンドの終了コードか、観察できる結果で書く**。レビュー役の判断を受け入れ条件にしない（観点は `Quality Gates and Review` に書く）
- **検査を作る ExecPlan は、列挙した失敗例に加えて「書式に合わないものはすべて拒否する」を受け入れ条件にする**（許可リスト）。列挙した例だけを落とす検査は、列挙外を黙って通す
- **業務ルール（契約・金額・権限・状態遷移）は設計書で決め、ExecPlan は参照する**。ExecPlan の `Decision Log` で AI が決めてよいのは実装方法だけ。設計書に無い業務ルールが要るときは `docs/architecture/open-questions.md` に書き、`agent-authority.md`「人が決めること」に当たらなければ AI が推奨案で決めて設計書へ反映する（当たれば人の判断を待つ）
- **業務ルールを持つ ExecPlan は、正常系の通しシナリオを受け入れ条件に1本以上書く**（例: 1月開始の契約を4月1日から新しい条件に更新できる）。拒否する条件だけを並べない

---

## 更新のタイミング

- 単位を1つ終えるたびに `Progress` を更新する。まとめて後で書かない
- 想定外を見つけたら、その場で `Surprises & Discoveries` に書く
- 判断したら、その場で `Decision Log` に書く
- 設計書の決定を変えたら、その語で ExecPlan と設計書を検索し、写しや「仮決め」の残りを直す
- **中断するとき**は、先に `Progress`・`Status: paused`・`Next Actor` を更新してから離れる。リモート操作は [agent-authority.md](knowledge/agent-authority.md) の範囲にとどめる
- 書式は `python3 .agents/scripts/plans.py lint` で機械的に検査する。PR では `harness` ワークフローも同じ検査を回す
- `lint` は `todo` の ExecPlan の大きさと直しのコミットの数も止める（上限は `plans.py` の `TODO_MAX_*`）。落ちたら継ぎ足さず、作り直すか、範囲を絞るか、計画を分けるか、人に渡す。作り直したら `Decision Log` に `- Decision: 作り直し: <原因と変えたこと>` を足す（ここから数え直す）

---

## 追加ガイド

- `Source Documents` は文書名だけでなく、どの判断に使ったかまで残す

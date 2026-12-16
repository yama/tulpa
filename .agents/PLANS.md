# Codex Execution Plans (ExecPlans)

このドキュメントはTulpaにおけるExecPlanの仕様書です。複雑な機能実装・大きなリファクタリングを行う際は、このドキュメントに従ってExecPlanを作成してから実装を開始してください。

---

## ExecPlanとは

ExecPlanは「完全に自己完結した設計書」です。ExecPlanだけを読めば、このリポジトリに関する前提知識がない人（またはAI）でも、実装を完遂できる状態を目指します。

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
    ├── plan-007-m1-auth-and-roles.md
    └── ...
```

ファイル名は `plan-{連番3桁}-{機能名}.md` の形式とします（機能名は英小文字・数字・ハイフン）。先頭の `plan-` は、ExecPlan の連番を Issue・PR の番号や他の番号付きファイルと見分けるための印で、ブランチ名 `plan/{連番3桁}-{機能名}` と揃えています。本文や会話では「ExecPlan 003」と書きます。

---

## ExecPlanの書き方

### 原則

- **自己完結**: 外部ドキュメント・ブログ・他のExecPlanへの参照だけで済ませない。必要な知識はExecPlan内に埋め込む
- **初心者向け**: このリポジトリを初めて見る人が読んでも実装できる水準で書く
- **動作する成果物**: コードが書けた、ではなく「動作するものができた」を完了の定義とする
- **観察可能な受け入れ条件**: 「HealthCheckクラスを追加した」ではなく「`/health` にアクセスするとHTTP 200が返る」のように、人間が確認できる形で書く
- **根拠を記録する**: どの文書を読んで、どの境界を採用したかを ExecPlan に明記する

### 文体

- 散文（prose）を基本とする。箇条書き・チェックリストは乱用しない
- 専門用語を使う場合は直後に定義する
- 「前述の通り」「アーキテクチャドキュメントによれば」は使わない。必要な説明はここに書く

---

## ExecPlanのスケルトン

雛形は [.agents/skills/execplan-create/references/execplan-template.md](skills/execplan-create/references/execplan-template.md) にある。
新しく作るときは `execplan-create`、記録を更新するときは `execplan-update`、了承済みの ExecPlan を自律実行するときは `execplan-run` スキルを使う（`execplan-run` は ExecPlan 004 で用意する）。

---

## 冒頭の状態行

タイトル（1行目の `# …`）の次に空行を1行置き、3〜12行目に次の10行を置く。**`Status` がこの ExecPlan の状態の正本**。GitHub Issue・Projects は写しで、状態を独自に持たない。工数見積もり型の WBS は持たない。ロードマップ（`docs/architecture/mvp-implementation-roadmap.md`）は ExecPlan の分割案だけを持ち、状態を持たない。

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
- `レビュー強度` は下の「レビュー強度」で決め、人が確認してから書く。空欄にしない
- `Milestone` は `docs/architecture/mvp-implementation-roadmap.md` のマイルストーン ID。どれにも属さない ExecPlan は `-`。マイルストーンの進捗は、この行で ExecPlan を集計して見る
- `Depends On` は先に `main` へ入っている必要がある ExecPlan の連番をカンマ区切りで書く。無ければ `なし`。依存は ExecPlan 単位で持ち、単位どうしの依存は `Progress` の順序で表す
- `Approved` は人が着手を了承した日付と了承者（例: `2026-12-16 yamamoto`）。了承前は `未`。**AI は自分で書き換えない**（人の了承を受けた指示があったときだけ転記する）。了承済みの ExecPlan だけが自律実行と、了承に含まれるリモート操作の対象になる
- `Next Actor` は次に動く主体。`AI` か、`human — <何の判断・作業を待っているか>`。判断待ちで止めるときは `Status: paused` と組にする。`done` にするときは `なし` にする（マージ待ちは PR で分かる）

### 書式導入前に完了した ExecPlan

001・002 は状態行と必須節を定める前に完了した。過去の記録を後から作り直さないため、次の例外を置く（`plans.py lint` もこの例外だけを許す）。

- ExecPlan 001・002（`Status: done`）に限り、状態行の分からない値を `-` で埋めてよい
- 必須節・`U<n>`・受け入れ条件の検査は 001・002 に適用しない。新しく作る ExecPlan には例外を使わない

### 了承の記録と、着手できる ExecPlan

- 了承は **`main` 上の ExecPlan** に記録する。人が `Approved` に日付と了承者を書き、`main` へ入れる（ExecPlan を追加する PR のレビュー中にその PR へ書いても、了承だけの小さな PR にしてもよい）。AI のブランチの上の `Approved` は了承として扱わない
- 了承の時点で `Next Actor` を書き換える必要は無い。`execplan-run` が着手時に `AI` にする
- 着手できる ExecPlan（`plans.py ready`）は、`main` 上で次をすべて満たすもの: `Approved` が日付、`Depends On` の ExecPlan がすべて `done`、`Status` が `todo`（または `paused` で `Next Actor: AI`）
- `GitHub` は同期スクリプトが書く Issue 番号（例: `Issue #12`）。手で書かない。未同期なら `未同期`

## 本文に必ず置く節

雛形の節に加え、自律実行のために次の3節を必ず埋める。

- `Autonomy and Stop Conditions`: AI が人に確認せず進めてよい範囲と、止めて人に判断を渡す条件。条件は [agent-authority.md](knowledge/agent-authority.md) のエスカレーション基準を、この ExecPlan に固有の形で具体化する
- `Quality Gates and Review`: 単位ごと・ExecPlan 完了時に通すべき検証コマンドと、レビューの観点。合否はコマンドの終了コードと記録で判断し、自己申告で判断しない
- `Idempotence and Recovery`: 中断後の再開方法（どのブランチ・ワークツリーで、何を確かめてから続けるか）を含める

## PR の分け方

原則は **1 ExecPlan = 1 Issue = 1 PR**。1つの PR でレビューしきれない規模なら、`## PR Split` 節を置き、どの単位をどの PR に入れるかを `- PR1: U1-U3（説明）` の箇条書きで書く（PR は PR1 から順に、全単位をちょうど1つの PR に入れる。説明の括弧は任意）。同期スクリプトは PR ごとに子 Issue を作り、ExecPlan の Issue を親にする。分けた PR も同じ ExecPlan を更新する。分けない ExecPlan には `## PR Split` 節を置かない。

PR を分けたときの進め方（`execplan-run` が従う）:

- ブランチは `plan/<連番>-<名前>-pr<番号>`。PR<n+1> のブランチは、PR<n> が `main` に入ってから `origin/main` から切る（積み重ねた PR は作らない）
- PR<n> の最後の単位を終えたら `Status: paused`・`Next Actor: human — PR<n> のレビューとマージ` にして止める。マージ後に `execplan-run` を呼ぶと、次の PR の単位から再開する
- 子 Issue は各 PR の本文の `Closes #<子 Issue>` で閉じ、親 Issue は最後の PR の本文に `Closes #<親 Issue>` を足して閉じる

## レビュー強度

- **標準**: 新規ファイルの追加が中心で、下の高リスクに触れないもの
- **厳格**: 次のどれかに触れるもの
  1. 認証・認可・権限境界
  2. 個人情報・契約・金額
  3. 既存テーブルのマイグレーション・データの削除
  4. 外部サービスへの送信（メール・Slack・Claude API など）
  5. 削除が主題の変更
  6. フック・CI など、守りの仕組みそのもの

迷ったら厳格にする。強度は AI が推奨を出し、人が決める。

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
全単位に1つ以上付け、条件の無い単位を残さない。

---

## 書き方の追加ルール

- **他ファイルは行番号でなく識別子で指す**（関数名・見出し・クラス名）。行番号は編集ですぐずれる
- **確かめたことと推測を書き分ける**。推測には「未確認」と書く
- **実データの件数・ID を焼き込まない**。条件で書く
- **秘密情報（`.env`・鍵・接続情報）の中身を書かない**。在りかだけ書く
- `Decision Log` の理由は技術的なものだけにする

---

## 更新のタイミング

- 単位を1つ終えるたびに `Progress` を更新する。まとめて後で書かない
- 想定外を見つけたら、その場で `Surprises & Discoveries` に書く
- 判断したら、その場で `Decision Log` に書く
- **中断するとき**は、先に `Progress`・`Status: paused`・`Next Actor` を更新してから離れる。リモート操作は [agent-authority.md](knowledge/agent-authority.md) の範囲にとどめ、マージはしない
- 書式は `python3 .agents/scripts/plans.py lint` で機械的に検査する。PR では `harness` ワークフローも同じ検査を回す

---

## 追加ガイド

- `docs/context-loading-guide.md` に従って読書順を固定してから ExecPlan を書く
- `Source Documents` は文書名だけでなく、どの判断に使ったかまで残す
- `Open Questions Check` を飛ばさない。未確認のまま実装へ進めない
- `Scope Boundary` が弱い ExecPlan は、MVP と将来対応の混線を招くので差し戻す

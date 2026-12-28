# MVP 実装ロードマップ

この文書は、Tulpa の MVP を AI 自走で実装していくための段階計画です。設計書をそのまま実装へ落とすのではなく、マイルストーン単位で機能を束ね、各マイルストーンの完了条件で完了を判断できる形にします。

個別の作業に着手するときは、このロードマップの「ExecPlan の分割案」から1つ選び、`execplan-create` で ExecPlan（`.agents/plans/`）を作ります。ExecPlan のファイルを作るのは、依存する ExecPlan が `main` に入った（または次に入る）ものだけです（`.agents/PLANS.md`「ExecPlan のファイルを作る時期」）。ExecPlan の冒頭の `Milestone` がマイルストーンとの対応です。

この文書が持つのは「マイルストーンの目的・範囲・完了条件・順序と、ExecPlan の分割案」だけです。**進捗の状態は持ちません。** 状態・依存関係・次に誰が動くかの正本は各 ExecPlan の冒頭の状態行で、一覧は ExecPlan から集計して見ます（`python3 .agents/scripts/plans.py status`）。GitHub Issue・Projects は ExecPlan からの一方向の写しです。

工数を見積もってタスクに割る WBS は持ちません。計画の単位は「1つの動く成果と、それを確かめる受け入れ条件」を持つ ExecPlan です。

---

## 1. 使い方

進め方の原則は次の通りです。

1. まずマイルストーンを1つ選ぶ
2. マイルストーン配下の作業項目を、実装単位ごとの ExecPlan に分ける
3. 各 ExecPlan で、参照文書、MVP 境界、未決事項確認を残す
4. `Milestone` がそのマイルストーンの ExecPlan がすべて `main` 上で `done` になり、完了条件を満たしたらそのマイルストーンを完了とする

この文書は「全部を一度に実装する計画」ではなく、「どの順に実装すると手戻りが少ないか」を固定するための文書である。

---

## 2. 実装順の考え方

MVP の実装に先立ち、M0 で開発ハーネス（AI が ExecPlan を自律実行し、検証・レビュー・GitHub 同期を回す仕組み）を整える。M0 は Laravel に依存しない範囲に限り、Laravel に依存する品質ゲートは M1 の最初で整える。

MVP は次の 3 段階で進める。

1. `土台を作る`
   認証、ロール、主要エンティティ、基本ナビゲーションなど、後続の全機能が依存する基盤を作る。
2. `業務フローを通す`
   稼働記録から月次稼働報告まで、Tulpa の中核フローを end-to-end で成立させる。
3. `MVP の入口と運用性を整える`
   招待、PWA、年間カレンダーなど、MVP として公開できる完成度まで整える。

この順にする理由は、権限・データモデルが固まる前に業務フローを実装すると手戻りが大きく、逆に業務フローが通る前に周辺 UX を詰めても検証しにくいためである。

---

## 3. マイルストーン一覧

| マイルストーン | 目的 | 主な成果物 |
|------|------|------|
| M0. 開発ハーネスの整備 | 長時間の自律実装と複数セッションでの継続開発を可能にする | ExecPlan の書式検査と状態集計、`execplan-run`、検証の入口、GitHub への一方向同期、ハーネスの CI |
| M1. 基盤と主要データ | 実装の土台を固定する | Laravel 基盤と品質ゲート、認証、4 ロール、主要モデル、共通レイアウト、基本画面 |
| M2. 稼働記録と月次報告 | 中核フローを end-to-end で成立させる | 稼働記録入力、月次提出、差戻し、確認 |
| M3. MVP 公開準備 | 招待・閲覧・運用の入口を整える | 招待フロー、スキルシート、PWA 基本、年間カレンダー |

---

## 4. マイルストーン詳細

## 4.0 M0. 開発ハーネスの整備

目的:
ExecPlan を進捗の正本として、AI が「実装 → 検証 → 独立レビュー → 修正 → 再検証」を単位ごとに回し、中断・再開・並行実行・人への判断依頼を ExecPlan とリポジトリの情報だけで行える状態を作る。

参照文書:

- `AGENTS.md`
- `.agents/PLANS.md`
- `.agents/knowledge/agent-authority.md`
- `.agents/skills/execplan-create/`、`.agents/skills/execplan-update/`
- `.claude/rules/hooks.md`

作業項目:

- ExecPlan の書式を機械的に検査し、状態・依存関係・着手可能な ExecPlan を一覧できる
- ExecPlan の依存関係とマイルストーンを検査し、進捗の一覧を ExecPlan から集計できる
- 単一の検証入口があり、ローカルと CI で同じ検証を回せる。未実行の検証を成功扱いにしない
- `execplan-run` で、統括役・実装役・レビュー役を分けて単位ごとのループを回せる
- 中断・再開・引き継ぎと、ExecPlan ごとのワークツリーによる並行実行ができる
- ExecPlan から GitHub Issue・子 Issue・Projects へ一方向に、重複なく同期できる
- ハーネス自体のテストが CI で回る

このマイルストーンでやらないこと:

- Laravel に依存する検証（Pest、Larastan、Pint、Playwright）。M1 の最初の ExecPlan で検証入口に足す
- GitHub Actions からの自動同期（同期はローカルから実行する）
- ExecPlan 以外のタスク管理（Issue・Projects を正本にする運用）

完了条件:

- 了承済みの ExecPlan を `execplan-run` で1単位進め、検証とレビューの記録が残り、中断後に別セッションが再開できる
- 同期を2回続けて実行しても Issue・子 Issue・Projects の項目が重複しない
- ハーネスの CI が PR で回り、検証の未実行や失敗が CI の失敗になる

## 4.1 M1. 基盤と主要データ

目的:
後続のすべての実装が依存する土台を揃える。ここでは「Tulpa のデータと権限の骨格がある」状態を作り、最初から品質ゲートを CI に組み込む。

参照文書:

- [../requirements.md](../requirements.md)（技術スタックは 6 章）
- [access-control-and-roles.md](./access-control-and-roles.md)
- [data-model.md](./data-model.md)
- [ui-and-screen-design.md](./ui-and-screen-design.md)
- [hosting-and-operations-constraints.md](./hosting-and-operations-constraints.md)
- [workflows/project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md)
- [open-questions.md](./open-questions.md)

作業項目:

- Laravel 13 を Sail（MySQL 8.0）で導入し、Livewire 4・Tailwind CSS・daisyUI・品質ゲート（Pest、Pest Architecture Testing、Pest Browser Testing、Larastan、Pint、生成物の差分検査、MariaDB 10.6 互換）を CI に組み込む
- メールアドレス・パスワード認証と 4 ロール、ロール別のアクセス制御とログイン後の導線、開発・テスト用ユーザーの Seeder を実装する
- 本番品質の共通レイアウト、再利用できる UI コンポーネント、ロール別の基本ナビゲーションを用意する
- `EngineerLead`, `Engineer`, `SkillSheet` の MVP モデルを実装する
- `Client`, `ClientContact`, `Project`, `Contract` の MVP モデルを実装する
- MVP 対象の Enum と基本制約を実装する
- 主要エンティティの作成・一覧・詳細の最低限の画面を用意する
- オーナー、エージェント、エンジニア、クライアント担当者のアクセス境界を、ルート・画面・データ取得とブラウザで確認できる状態にする

このマイルストーンでやらないこと:

- 稼働記録の状態遷移
- 月次報告の確認フロー
- 招待・登録フロー（M3）
- 個別業務画面の作り込み（見た目の磨き込み、検索・絞り込み、一括操作）
- 支払通知、請求書、AI マッチング
- 将来フェーズ専用の属性・テーブル（CRM 属性、`OrderDocument`、面談・リマインダー関連は M3 で該当フローと一緒に入れる）

完了条件:

- 4 ロールでログインし、ロール別の基本導線へ入れる（ブラウザテストで確認）
- 主要エンティティの作成、一覧、詳細の最低限の土台がある
- 権限境界に反した画面閲覧や操作ができない（機能テストとブラウザテストで確認）
- 後続のワークフロー実装に必要なモデルと関連が揃っている
- CI の品質ゲートがすべて通り、未実行・スキップが失敗として扱われる

ExecPlan の分割案は下の 4.1.1。

### 4.1.1 M0・M1 の ExecPlan の分割案

依存関係の正本は ExecPlan の `Depends On`。ファイルがある ExecPlan は `python3 .agents/scripts/plans.py graph` で見る。ここに書くのは、まだファイルを作っていない ExecPlan の概要（目的・依存・決定済みのこと・詳細化のときに満たす条件・未決事項）だけ。

2026-12-16 に 005〜011 を一度細かく書いたが、書式と前提が固まる前に4層先まで手順を積んだため、レビューで構造的な問題が多く出た（`.agents/learnings/` と PR #4 の議論）。その版は PR #4（GitHub の PR 画面の Commits から `3d87af5` を開く）の `.agents/plans/` にあり、詳細化の材料に使ってよい。ただし今の `.agents/PLANS.md` と下の条件で見直してから使う。

003（ExecPlan の書式検査・状態集計・ハーネスの CI）、004（`execplan-run` と検証の入口）、006（Laravel 13 を Sail で導入し、品質ゲートを CI に組み込む。M1、依存は 004）、007（4ロールの認証とロール別のアクセス制御。M1、依存は 006）、008（共通レイアウト・UI 部品・ナビゲーション。M1、依存は 007）、009（エンジニア・見込みエンジニア・スキルシートのモデル。M1、依存は 007）、010（クライアント・担当者・案件・契約のモデル。M1、依存は 009）、011（主要エンティティの基本画面と権限境界の仕上げ。M1、依存は 008・010）はファイルがある。ファイルを作ったら、その ExecPlan の概要をこの節から消す（以後の正本は ExecPlan）。

| 連番 | Milestone | 題 | 依存（予定） |
|---|---|---|---|
| 005 | M0 | ExecPlan から GitHub Issue・子 Issue・Projects への一方向同期 | 003, 004 |

005 と 006 以降は並行できる。

#### 005 GitHub への一方向同期

目的: ExecPlan の状態・依存・次に動く主体を GitHub Projects のボードで一覧できる。同期は ExecPlan から GitHub への一方向で、何度実行しても重複しない。

決定済み: Projects はメンテナの配下に Tulpa 専用のものを新しく作り、作成とフィールド定義は人が行う（スクリプトは必要なコマンドを示すだけ）。Issue の題は `[plan-003] 題`。

詳細化のときに満たす条件:

- 状態の写し方は `.agents/PLANS.md`「状態の表」の全行から導き、表の全行に対応があることをテストにする（`paused`・`AI` を含む。表と食い違う独自の分岐を作らない）
- 作業中かどうかは open PR から読む。`main` 上の `todo` から写すと、進行中の Issue を巻き戻してしまう
- マーカー付きの既存 Issue を見つけたときも `GitHub` 行を書き戻す（作成後の書き戻しに失敗した後の再実行で回復する）。再実行のテストで `GitHub` 行まで確かめる
- 依存先の Issue がまだ無いときの扱い（リンクを保留して後の同期で補うか、先に作るか）を決めて受け入れ条件にする
- マージ後に誰が同期を走らせるかを決める
- ファイルを消してやめた ExecPlan の Issue を閉じる。書式導入前の 001・002 を同期の対象にするかを決める
- 同期スクリプトの権限を `agent-authority.md` で一意にする（「`.agents/scripts/` のスクリプトは自律実行してよい」と「了承済みに限る」が両方に読める）
- 最初の単位で、`execplan-run` の通し（1単位の実行、中断、別セッションでの再開）を確かめ、`Artifacts and Notes` に残す（ExecPlan 004 から引き継いだ確認）。そこで見つかったスキルの不具合を直せるよう、Scope に `.agents/skills/execplan-run/` を含める

## 4.2 M2. 稼働記録と月次報告

目的:
Tulpa の中核である「エンジニアが記録し、月次で提出し、クライアント担当者が確認する」流れを成立させる。

参照文書:

- [../requirements.md](../requirements.md)
- [data-model.md](./data-model.md)
- [workflows/work-record-and-report-design.md](./workflows/work-record-and-report-design.md)
- [workflows/project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md)
- [ui-and-screen-design.md](./ui-and-screen-design.md)
- [open-questions.md](./open-questions.md)

作業項目:

- `WorkRecord`, `WorkRecordRevision`, `WorkReport`, `WorkReportComment` の MVP モデルを実装する
- 区間ごとの稼働記録（1 区間 1 件、日の合計は区間の和）を守る入力・編集 UI を実装する
- 作業開始・作業終了の即時記録フローを実装する
- 記録漏れ時の手動入力と修正履歴保持を実装する
- 月次稼働報告の作成、提出、差戻し、確認フローを実装する
- エンジニア、エージェント、クライアント担当者ごとの画面表示差分を実装する
- 契約期間外の記録や確認対象外データを防ぐ検証を実装する

このマイルストーンでやらないこと:

- 精算幅に対する厳密な自動計算
- 支払通知や請求書との連動
- 日跨ぎ稼働、休憩の種別の管理、オフライン同期

完了条件:

- エンジニアがスマホ前提で稼働記録を入力できる
- エンジニアが対象月の稼働報告を提出できる
- クライアント担当者が確認または差戻しできる
- 差戻し後に必要範囲だけ修正して再提出できる
- 主要状態 `draft / submitted / returned / confirmed` が画面とデータで一致している

ExecPlan の分割案（M1 完了後に作る）:

1. 稼働記録モデルと開始・終了記録 — ExecPlan 013 に移した（以後の正本は ExecPlan）
2. 稼働記録の手動入力・編集・修正履歴 — ExecPlan 015 に移した（以後の正本は ExecPlan）
3. 月次稼働報告の作成・提出 — ExecPlan 016 に移した（以後の正本は ExecPlan）
4. クライアント担当者の確認・差戻し — ExecPlan 017 に移した（以後の正本は ExecPlan）
5. 契約期間と記録整合の検証 — ExecPlan 021 に移した（以後の正本は ExecPlan）
6. 現場指定フォーマットのアップロード — ExecPlan 022 に移した（以後の正本は ExecPlan）。クライアント担当者への表示は 7
7. 現場指定のファイルをクライアント担当者に見せる — 自社の提出された報告の、今のファイルだけを取り出せる（`open-questions.md` 2.7 のメンテナ決定）。6 に依存する

依存: M1 の `Contract`（010）、ロール別ナビゲーション（008）、権限の仕組み（007）。2〜6 は 013 にも、3〜6 は 015 にも、4〜6 は 016 にも、5・6 は 017 にも依存する。

7 の詳細化のときに満たす条件（022 から引き継ぎ）:

- 名前を `.xlsx` に変えたマクロ付きの Excel（`.xlsm`）の扱いを見直す。022 は見分けない
- 差し戻されている間の報告のファイルを、クライアント担当者に見せるかを決める
- 稼働記録の和で出し直して今のファイルが無くなった報告を、クライアント担当者にどう見せるかを決める
- 確認できない理由の文と画面を、ファイルの有無によらず同じにしている規則（`work-record-and-report-design.md` 7）を見直す

## 4.3 M3. MVP 公開準備

目的:
MVP として公開・試用しやすい入口と運用性を整える。ここでは中核フローを補強する周辺機能を追加する。

参照文書:

- [../requirements.md](../requirements.md)
- [access-control-and-roles.md](./access-control-and-roles.md)
- [ui-and-screen-design.md](./ui-and-screen-design.md)
- [workflows/project-contract-lifecycle.md](./workflows/project-contract-lifecycle.md)
- [open-questions.md](./open-questions.md)

作業項目:

- エンジニア招待とクライアント担当者招待の MVP フローを実装する
- パスワード再設定を、招待と同じメール送信の仕組みに載せて実装する
- エンジニア登録フォームと見込み登録から正式登録までの導線を実装する
- スキルシート編集の MVP 画面を実装する
- 年間カレンダービューを実装する
- PWA の基本対応を実装する
- MVP で必要な通知のみ実装する（障害時のオーナー宛てのメールを含む。`hosting-and-operations-constraints.md` の 4.2）
- 初回利用時に主要導線を辿れる最低限のダッシュボードを整える

このマイルストーンでやらないこと:

- 契約更新アラートの本格運用
- 記録漏れ通知の自動化
- AI マッチング、CRM、外部連携、公開プロフィール

完了条件:

- エージェントがエンジニアとクライアント担当者を招待できる
- エンジニアがスキルシートと契約・稼働導線を自力で辿れる
- クライアント担当者が確認に必要な最小画面へ辿れる
- スマホのホーム画面追加と MVP 必要範囲の通知が機能する
- 年間カレンダーで月次の稼働状況を俯瞰できる

ExecPlan の分割案（M2 完了後に作る）:

1. エンジニア招待と初回登録 — エージェントが招待し、本人が初回登録を完了できる
2. クライアント担当者招待と確認導線 — クライアント担当者が確認画面へ入れる
3. スキルシート編集画面 — ExecPlan 018 に移した（以後の正本は ExecPlan）
4. 年間カレンダービュー — ExecPlan 019 に移した（以後の正本は ExecPlan）
5. PWA 基本対応 — ホーム画面追加と MVP 範囲の通知が動く
6. MVP ダッシュボード最終整理 — 各ロールが主要導線へ迷わず入れる
7. エンジニア登録フォームと初回連絡・面談調整 — 登録フォームから見込み登録され、エージェントが初回連絡・面談予定・面談メモを記録できる

7 は、要件定義書 8.3 の MVP 定義（登録フォームからの仮登録、初回連絡・面談調整）に対応する分割が無かったため、2026-12-16 の計画作成時に足した。`EngineerLead` の登録フォーム固有の属性と `InterviewNote` はこの ExecPlan で入れる。

2 の詳細化のときに満たす条件（010 から引き継ぎ）:

- `ClientContact` の `is_active` と無効化の操作、無効になった担当者のログインと、ログイン中の操作の拒否を、招待と一緒に入れる（要件定義書 3.4。010 は無効化する画面が無いので列を作らない）

7 の詳細化のときに満たす条件（009 から引き継ぎ）:

- `EngineerLead` の `status`（要件定義書 4.4.4 の面談結果との関係を含む）・`assigned_agent_id`・初回連絡・面談・リマインダーの列を、そのフローと一緒に足す
- 本人が自分の登録内容を見る画面は、入力内容だけを見せる。`EngineerLead` の Policy は、009 の時点では本人を拒否している
- 正式登録のとき、見込みの `profile_text` をどこへ引き継ぐかを決める（`data-model.md` 3.1 は引き継ぐと書くが、`Engineer` と `SkillSheet` に受ける列が無い）

---

## 5. ExecPlan に分けるときの粒度

1 つの ExecPlan は、原則として「1〜4 ファイル」ではなく「1 つの動く単位」で切る。目安は次の通り。

- 1 つの主要画面とその背後のサービス
- 1 つの状態遷移
- 1 つの主要モデル群とその migration
- 1 つの招待または登録フロー

逆に、次の単位は大きすぎる。

- `稼働記録を全部作る`
- `契約管理を全部作る`
- `MVP を全部実装する`

---

## 6. マイルストーン完了の判定

マイルストーン完了は、単にコードが存在することではなく、次を満たしたときとする。

1. `Milestone` がそのマイルストーンの ExecPlan が、すべて `main` 上で `Status: done` になっている
2. 4章のそのマイルストーンの「完了条件」を満たしている（まだファイルを作っていない ExecPlan の分は、1 では数えられない）
3. 各 ExecPlan の `Validation and Acceptance` が確認済みである
4. 関連する `open-questions.md` の項目が、未解決のまま実装を阻害していない
5. MVP 対象外の機能が紛れ込んでいない

---

## 7. 次の着手候補

着手できる ExecPlan は `plans.py ready --exclude-in-flight` で確かめる（`--exclude-in-flight` を付けないと open PR のある ExecPlan も返す。条件は `.agents/PLANS.md`「着手できる ExecPlan と再開」）。次の ExecPlan のファイルは、依存先が `main` に入ったら 4.1.1 の概要と条件から `execplan-create` で作る。

M2 以降の ExecPlan は、M1 の完了後に M1 の成果（モデル・権限・UI 部品）を前提として作る。M2 の稼働記録は `Contract`（010）と、エンジニアのナビゲーション（008）に依存する。

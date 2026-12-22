# AGENTS.md

このファイルはAIエージェント（Claude等）がTulpaの開発を支援する際のコンテキスト情報です。
コードを書く前に必ずこのファイルを参照してください。

---

## プロジェクト概要

**Tulpa** はフリーランスエンジニアとエージェントの業務をAIで繋ぐOSSです。
案件・クライアントを中心にデータが繋がる設計が核心です。

詳細は [docs/requirements.md](docs/requirements.md) を参照してください。

---

## 実装前の読書順

AI エージェントは、コードを書く前に次の順で文書を確認すること。

1. この `AGENTS.md`
2. [docs/requirements.md](docs/requirements.md)
3. [docs/context-loading-guide.md](docs/context-loading-guide.md)
4. 対象領域の設計書
5. [docs/architecture/open-questions.md](docs/architecture/open-questions.md)
6. 複雑な変更なら対象タスクの ExecPlan

対象領域の設計書だけを先に読んで実装を始めない。MVP 境界、将来対応、未解決事項の確認を先に済ませる。

---

## 言語

- チャット応答・文書・コメント・テスト記述・コミットメッセージ: **日本語**
- コード（クラス・メソッド・変数・例外名）: **英語**
- 文書は日本語のみ。英訳版は作らない

---

## 技術スタック

版と構成の正本は [docs/requirements.md](docs/requirements.md) の「6. 技術スタック」。ここには重ねて書かない。
実装時に必ず守る制約だけを挙げる。

- 本番環境で Node.js・常駐ワーカー・Redis・WebSocket サーバを必須にしない（[ホスティング・運用制約](docs/architecture/hosting-and-operations-constraints.md)）
- 開発環境は Laravel Sail。PHP・Composer・Node.js をホストで回さない
- MySQL 8.0 で開発し、MariaDB 10.6 でも動くことを CI で確かめる

---

## 設計原則

### 基本原則

| 原則 | 意味 | このプロジェクトでの適用 |
|------|------|------------------------|
| **SOLID** | 単一責任・開放閉鎖・リスコフ置換・インターフェース分離・依存性逆転 | クラス設計・サービス層の分離 |
| **DRY** | Don't Repeat Yourself | ロジックの重複を排除。共通処理はサービスクラスに集約 |
| **YAGNI** | You Aren't Gonna Need It | 今必要でない機能は作らない。要件定義書の「将来の検討事項」は実装しない |
| **KISS** | Keep It Simple, Stupid | シンプルな実装を優先。複雑な抽象化は避ける |
| **SSOT** | Single Source of Truth | データの定義は一箇所に。定数・設定値の重複を排除 |
| **PIE** | Program Intentionally and Expressively | 意図が伝わるコードを書く。コメントより自己説明的な命名を優先 |

### 隠蔽の禁止（Fail Fast）

問題を握りつぶすフォールバックを書かない。既定値への置き換え・例外の捕捉・分岐での回避は、
**その経路を通ったことが外から分かる**場合（警告・ログ・通知）にだけ許す。分からないなら失敗させる。
一時しのぎで止めず、根本原因を直す。

### ボーイスカウトルール

> コードをみつけたときよりも、きれいな状態にして返す

- 機能追加と同時に既存コードの改善も行う
- コードを増やす一方にしない。不要になったコードは削除する
- リファクタリングは別PRにせず、関連する変更とまとめて行う

---

## コーディング規約

### PHP / Laravel

```php
// 型宣言を必ず使う
function calculateTotalHours(Carbon $from, Carbon $to): float

// Enumを積極的に使う
enum WorkReportStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Confirmed = 'confirmed';
}

// サービスクラスでビジネスロジックを分離する
// ControllerにはHTTPの責務だけを持たせる
class WorkReportService
{
    public function submit(WorkReport $report): void { ... }
}
```

- Eloquentのイベント・オブザーバーは使わない（暗黙の挙動を避ける）
- N+1問題を避けるため、Eager Loadingを徹底する
- マジックナンバーは使わない。Enumまたは定数で定義する

### 命名規則

| 対象 | 規則 | 例 |
|------|------|-----|
| クラス | PascalCase | `WorkReportService` |
| メソッド | camelCase | `calculateTotalHours` |
| テーブル | snake_case・複数形 | `work_reports` |
| カラム | snake_case | `started_at` |
| ルート | kebab-case | `/work-reports/{id}` |

### フロントエンド

- 画面はサーバーサイドレンダリング（Blade）を基本とし、部分更新が要る箇所だけ Livewire 4 を使う
- 通信が要らない UI 操作（開閉・タブ切替・入力補助）は Alpine.js で処理する。Alpine.js は Livewire 同梱版を使い、別途読み込まない
- Livewire の通信を増やさない。入力のたびに送信しない（`wire:model` は既定の遅延送信のまま。`.live` は理由があるときだけ）、`wire:poll` を使わない、一覧・集計は必要になってから読み込む
- Alpine.jsはインラインで書く（別ファイルに分離しない）
- 業務データの状態は JavaScript で持たない。状態はサーバーに持たせる
- 画面のビュー（`resources/views/` の `components/` と `layouts/` 以外）に `class` を書かない。見た目と余白は Blade コンポーネントが持ち、画面はそれを並べる。`style` はどのビューにも書かない（テストで検査する。検査は ExecPlan 008 で作る）
- Livewire は、クラス（`app/Livewire/`）とビュー（`resources/views/livewire/`）に分けて書く。単一ファイルの方式は使わない
- 色は daisyUI の意味の色（`bg-base-100`・`text-base-content`・`btn-primary` など）で指定し、`dark:` や固定の色を書かない。ダークモードはテーマの切り替えで実現する

---

## 用語定義

コード内の変数名・メソッド名・テーブル名は以下の用語に統一する。
「勤怠」「出勤」「退勤」は使わない。

| 使わない言葉 | 使う言葉 | 英語（コード用） |
|------------|---------|----------------|
| 勤怠 | 稼働記録 | work_record |
| 出勤・打刻開始 | 作業開始 | work_start |
| 退勤・打刻終了 | 作業終了 | work_end |
| 勤務時間 | 稼働時間 | working_hours |
| 勤怠承認 | 稼働確認 | work_confirmation |
| 作業報告書 | 稼働報告 | work_report |

---

## ディレクトリ構成の方針

```
app/
├── Http/Controllers/    # HTTPの責務のみ
├── Services/            # ビジネスロジック
├── Models/              # Eloquentモデル
├── Enums/               # Enum定義
└── Actions/             # 単一責務のアクションクラス（複雑な処理）
```

- Fat Controllerにしない
- Fat Modelにしない
- ServiceクラスはLaravelのサービスコンテナに登録する

---

## ExecPlans

複雑な機能の実装や大きなリファクタリングを行う場合は、ExecPlan（`.agents/PLANS.md` に定義）に従って設計から実装まで進める。

- ExecPlan を作るかどうかは `.agents/PLANS.md`「作業の大きさと正本」で決める（作るなら、目的・範囲・受け入れ条件を決めてから着手する。残りは仮決めで進み、実装で確かめる）
- ExecPlanは生きたドキュメント。実装中に発見したことや設計変更は必ず記録する
- ExecPlan と、そこから指した正本を読めば、何を・なぜ・どこまで作り、何で完了とするかが分かる状態を維持する。どう作るかは実装で決める

ExecPlanの書き方の仕様は [.agents/PLANS.md](.agents/PLANS.md) を参照。作るときは `execplan-create`、記録を更新するときは `execplan-update`、了承済みの ExecPlan を自律実行するときは `execplan-run` スキルを使う（`.agents/skills/`）。記録の書き方は `execplan-update`、ループ（実装・検証・レビュー・修正）と判断は `execplan-run` が持つ。検証の入口は `bash scripts/verify.sh`

- 完了は自己申告で判断しない。検証コマンドの終了コード（ローカルの検証と CI）と独立レビューの結果で判断する
- テストを消す・スキップにする・閾値を下げることで検証を通さない

## 開発フロー

1. タスクの大きさで進め方を決める（`.agents/PLANS.md`「作業の大きさと正本」）
2. 実装前にこのAGENTS.mdの設計原則・用語定義を確認する
3. 実装後にボーイスカウトルールを適用する
4. ExecPlan があれば Progress セクションを更新する

## コミット運用

- AI は「最後にまとめてコミット」を基本にしない。意味のある区切りごとにコミット可否を判断する
- 次の作業に進む前に、自分の変更が未コミットで残っていたら先にコミット可否を確認する
- 区切りの目安は次のいずれか
  - 1つの機能追加・修正・文書整理として説明できる
  - テスト、確認、レビューが一通り終わった
  - 次の変更が別 concern に移る
  - これ以上積むとコミットメッセージが曖昧になる
- AI 自走中は、区切りごとに `git status --short` を見て未コミット差分を確認する
- 未完成で壊れた状態は原則コミットしない。スナップショットが必要なときだけ、理由を明記して例外扱いにする
- ユーザーの既存変更や無関係な差分は、自分のコミットに巻き込まない

## GitHub 操作

- **人の判断が要るのは [agent-authority.md](.agents/knowledge/agent-authority.md)「人が決めること」の一覧だけ**。それ以外は AI が決めて実行し、事後に報告する。リモート操作の範囲とマージの条件も同じ文書（「自律実行可」「自律マージの条件」）。マージは `bash scripts/merge-pr.sh <番号>` で行い、`gh pr merge` を直接使わない
- **進捗の正本は作業の大きさで決まる**（`.agents/PLANS.md`「作業の大きさと正本」）。すぐ終わる作業は PR、今はやらない作業は Issue、複数セッション・設計判断を含む作業は ExecPlan が正本。ExecPlan がある作業では GitHub Issue・Projects はそこからの一方向の写しで、直接編集して状態を変えない
- **AI が作った Issue・PR・コメントには、AI が作成したことを本文に明記する**（Issue と PR には `ai-generated` ラベルも付ける。コメントにはラベルを付けられない）
- **`main` へ直接 push しない**。作業はトピックブランチで行う（Claude Code ではフックが止める）
- **PR をマージしたら、手元の `main` を最新化する**（`main` で `git pull --ff-only`）。古い `main` から次のブランチを切らないため。手元の `main` に未コミットの変更があるときは、捨てずに知らせる

---

## エージェント権限と自律度

AIエージェントに「どこまで委ねるか」は、能力の問題ではなく設計の問題である。

- 何を自律実行してよいか・確認が必要か・禁止かの判断基準は [`.agents/knowledge/agent-authority.md`](.agents/knowledge/agent-authority.md) を参照する
- ExecPlan の冒頭に `Autonomy Level`（A/B/C）と `Scope`・`Excluded` を記載することで、作業前に自走範囲を合意できる
- ゴールは手段ではなく **意図** で書く。「このファイルを修正せよ」より「この機能が正しく動くようにせよ」

---

## エージェント運用知見の扱い

- `AGENTS.md` は原則・判断基準・用語のSSOTとして保つ。事例集や細かな運用メモはここに蓄積しない
- チャット・実装・レビューで得た学びは、まず `.agents/learnings/` に記録する
- 学びのうち、再発防止や横断的な品質向上に効くものだけを `AGENTS.md`・スキル・参照資料へ昇格する
- 詳細な背景・失敗例・圧縮ルール・昇格基準は `.agents/agent-improvement.md` を参照する
- 複雑な実装では、関連する学びを ExecPlan の `Surprises & Discoveries` と `Decision Log` にも残す

---

## コミットメッセージ

- コミットメッセージは Conventional Commits に倣い、`type(scope): summary` を基本形とする
- 履歴は AI と人間の両方が読める運用ログとして扱い、必要に応じて `Why` `What` `Impact` `Learnings` `Follow-up` `Refs` を本文に残す
- 詳細な規約とスコープ例は `.agents/commit-conventions.md` を参照する
- コミットのタイミングと粒度判断も `.agents/commit-conventions.md` を参照する

---

## オプション機能の扱い

Claude API・Slack APIはオプション機能。未設定でもコア機能が動作する設計を維持する。

```php
// 良い例：オプション機能は条件付きで実行
if (config('services.claude.api_key')) {
    $summary = $this->aiService->generateSummary($engineer, $project);
}

// 悪い例：オプション機能が必須になっている
$summary = $this->aiService->generateSummary($engineer, $project); // API未設定で例外
```

# 主要エンティティの基本画面を作り、M1 の権限境界をブラウザまで含めて仕上げる

Status: todo
Autonomy Level: B（実行＋報告）
Scope: クライアント・案件・契約・エンジニア・見込みエンジニアの画面（ルート・Controller・FormRequest・ビュー）・エンジニア本人の契約の一覧と詳細・ルートとロールの対応表への追加・機能テストとブラウザテスト・`docs/architecture/access-control-and-roles.md`・`docs/architecture/open-questions.md`（拒否の応答の確認結果）・`docs/architecture/mvp-implementation-roadmap.md`（M1 の完了の記録は書かない。食い違いの修正だけ）
Excluded: 稼働記録・月次報告（M2）、招待・登録・スキルシート編集（M3）、検索・絞り込み・一括操作・CSV 出力、見た目の作り込み、ダッシュボードの中身、クライアント担当者向けの画面の追加
レビュー強度: 厳格 — 契約金額と個人情報を表示し、権限境界を画面とブラウザで確定させるため
Milestone: M1
Depends On: 008, 010
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

この ExecPlan を完了すると、エージェントとオーナーは、クライアントの登録から案件の登録、契約の登録までを画面で行える。クライアント・案件・契約は一覧と詳細で辿れ、`Client -> Project -> Contract` の文脈を行き来できる。エンジニアと見込みエンジニアは一覧と詳細で確認できる（作成は M3 の招待と登録フォームで行う）。エンジニア本人は「契約」タブで自分の契約だけを一覧・詳細で確認できる。

ロールの範囲外の画面、他人のデータ、クライアント担当者に見せない情報（契約条件・内部メモ）、エンジニアに見せない `agent_client` の契約には、機能テストでもブラウザテストでも到達できない。この ExecPlan の最後に M1 の完了条件をまとめて確かめる。

## Source Documents

- `docs/requirements.md`「4.2.2」（契約の登録: クライアント・案件・エンジニアを紐付け、契約期間・単価・精算幅・支払いサイト）、「4.2.3」（エンジニアは有効な契約の概要と過去の契約を確認できる）、「5.3.2」「5.3.3」（クライアント中心ビュー・エンジニア中心ビュー。MVP では基本一覧を優先、エンジニア一覧は稼働中・未稼働の区別を優先）
- `docs/architecture/ui-and-screen-design.md`: エージェントの主要画面（ダッシュボード・クライアント・エンジニア）、案件はクライアント詳細から辿る（案件のナビゲーション項目は Phase 2）、画面は共通部品で組む
- `docs/architecture/workflows/project-contract-lifecycle.md`「7」: クライアント詳細から案件・担当者・契約履歴、エンジニア詳細から現在の契約・過去の契約を辿れる
- `docs/architecture/access-control-and-roles.md`: ロール別の閲覧・操作の境界と、強いアクセス制御の対象（契約単価・精算幅・支払いサイト・内部メモ）
- `docs/architecture/hosting-and-operations-constraints.md`「2.2.1」: Livewire の通信を抑える
- `docs/architecture/mvp-implementation-roadmap.md`「4.1 M1」: 完了条件（4ロールでログインして導線に入れる、主要エンティティの作成・一覧・詳細の最低限の土台、権限境界に反した閲覧や操作ができない、後続に必要なモデルと関連、CI の品質ゲート）
- ExecPlan 007（ルートとロールの対応表、拒否の応答の仮決め）、ExecPlan 008（共通レイアウトと UI 部品）、ExecPlan 009・010（モデル・Policy・`ContractService`）
- `docs/architecture/open-questions.md`: 2.3「権限外アクセスの応答」の `未解決`（この ExecPlan のマージ前にメンテナの確認を得る）

## Scope Boundary

やること（エージェントとオーナー）:

- クライアント: 一覧、詳細（担当者・案件・契約の履歴）、作成、編集
- クライアント担当者: クライアント詳細の中での一覧表示と、追加・編集（招待のメール送信は M3）
- 案件: クライアント詳細からの作成、詳細（契約の一覧）、編集
- 契約: 案件詳細からの作成、詳細、更新（新しい条件レコードの追加）、開始前の契約の訂正（`ContractService` の規則どおり）
- エンジニア: 一覧（稼働中・未稼働の区別を契約から表示）、詳細（スキルシートの表示、現在の契約・過去の契約）
- 見込みエンジニア: 一覧、詳細

やること（エンジニア本人）:

- 「契約」タブで自分の契約（`agent_engineer`・`client_engineer_direct`。`agent_client` は出さない）の一覧と詳細（契約期間・単価・精算幅・支払いサイト・次の更新日）

やること（全体）:

- 新しいルートをすべてルートとロールの対応表に載せる
- 他人のデータへのアクセスの機能テスト（Policy が画面で効いていること）
- ブラウザテスト: エージェントがクライアント → 案件 → 契約を画面で作る流れ、エンジニアが自分の契約だけを見られること、クライアント担当者とエンジニアがエージェントの画面に入れないこと
- M1 の完了条件の確認

やらないこと（理由）:

- 削除（履歴を消さない原則）
- 検索・絞り込み・一括操作・並べ替えの作り込み（「個別業務画面の作り込みは後続」の方針）
- エンジニア・見込みエンジニアの作成と編集（招待と登録フォームの M3 で作る）
- 稼働状況・確認待ちなどのダッシュボードの中身（M2・M3）

## Open Questions Check

- `未解決` 2.3「権限外アクセスの応答」: 仮決め（ロールの範囲外は 403、他人のデータは 404）で実装し、この ExecPlan の PR で実際の振る舞いを示してメンテナの確認を得る。確認を得たら `access-control-and-roles.md` に反映して `解消済み` にする。確認が得られないうちは `Status: done` にしない
- `未解決` 2.2「パスワード再設定」・2.4「振込先口座」: この ExecPlan には影響しない
- `将来送り` 4.1（月途中の条件変更、`agent_client` の請求 UI、`client_engineer_direct` の専用 UI）: 作らない。契約の作成画面は3つの組み合わせを同じ画面で選べるだけにする

## Terminology Check

画面の表記は「クライアント」「クライアント担当者」「案件」「契約」「単価」「精算幅」「支払いサイト」「エンジニア」「見込みエンジニア」。ルートは kebab-case。契約の「更新」は「契約を更新する（新しい条件を追加する）」と表記し、書き換えと誤読されないようにする。

## Design Priority

`AGENTS.md -> docs/requirements.md -> docs/architecture/access-control-and-roles.md -> docs/architecture/ui-and-screen-design.md -> docs/architecture/workflows/project-contract-lifecycle.md -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が仮決めしてよいこと: URL の設計、画面の構成と項目の並び、一覧のページ分け、フォームの実装方式（下の Decision Log の方針内）、ブラウザテストの筋書き。

止めて人に渡す条件:

- クライアント担当者・エンジニアに見せる項目を `access-control-and-roles.md` より広げる必要が出たとき
- 拒否の応答についてメンテナの確認を得るとき（PR で振る舞いを示して `Next Actor: human — 権限外アクセスの応答の確認` にする）
- PR1 の最後の単位（U3）を終えたとき（PR1 のマージを待つ）
- M1 の完了条件のうち、この ExecPlan の範囲で満たせないものが見つかったとき（どの ExecPlan で足すかを人と決める）
- 検証・レビュー・修正のループが3回で収束しないとき

## Quality Gates and Review

単位ごとに `bash scripts/verify.sh` を実行し、終了コード 0 を確かめる。ビューや CSS を変えたら Sail 内で `npm run build` し、`public/build` もコミットする。

レビューの観点（厳格。レビュー役は Fable）:

- すべての画面と操作で Policy が呼ばれ、一覧の取得も「見えてよい範囲」に絞られているか（詳細だけ守って一覧から漏れていないか）
- クライアント担当者とエンジニアの画面に、契約条件・内部メモ・他人の情報が出ないか
- フォームの入力の検証が FormRequest と `ContractService` に集まり、Controller に業務ロジックが無いか
- 一覧で N+1 問題が起きていないか（Eager Loading）
- Livewire を使う箇所が、通信を増やさない理由のある箇所だけか
- 共通部品で画面が組まれているか

## PR Split

- PR1: U1-U3（クライアント・担当者・案件・契約の画面）
- PR2: U4-U7（エンジニア・見込みエンジニアの画面、エンジニア本人の契約、権限境界のテストとブラウザテスト、M1 の完了確認）

## Progress

- [ ] U1: クライアントの一覧・詳細・作成・編集と、クライアント詳細での担当者の一覧・追加・編集を作る
- [ ] U2: 案件の作成・詳細・編集を作る（クライアント詳細から辿る）
- [ ] U3: 契約の作成・詳細・更新・開始前の訂正を作る（案件詳細から辿る。`ContractService` を使う）
- [ ] U4: エンジニアと見込みエンジニアの一覧・詳細を作る（エンジニアの稼働中・未稼働は契約から表示する）
- [ ] U5: エンジニア本人の「契約」タブに、自分の契約の一覧と詳細を作る
- [ ] U6: 他人のデータ・強いアクセス制御の対象への到達を拒否する機能テストと、ブラウザテストを足す。拒否の応答についてメンテナの確認を得る
- [ ] U7: M1 の完了条件をすべて確かめ、`access-control-and-roles.md` と `open-questions.md` を更新する

## Surprises & Discoveries

（まだ無し）

## Decision Log

- Decision: 作成・編集のフォームは、Controller・FormRequest・Blade の通常のフォーム送信で作り、Livewire を使わない。入力中の即時検証が業務上必要な箇所が出たら、その箇所だけ Livewire を使い、理由を記録する。
  Rationale: `hosting-and-operations-constraints.md`「2.2.1」（通信を抑える）。登録・編集の画面は送信時の検証で足りる。
  Date/Author: 2026-12-16 / Claude（計画作成時の仮決め）
- Decision: M1 の画面の範囲は、エージェント・オーナー向けのクライアント・案件・契約の作成・編集・一覧・詳細、エンジニアと見込みエンジニアの一覧・詳細、エンジニア本人の契約の一覧・詳細とする。見た目の作り込みはしない。
  Rationale: メンテナの決定（2026-12-16）。ロードマップの M1 完了条件「主要エンティティの作成、一覧、詳細の最低限の土台」と、「個別業務画面の作り込みは後続」の方針の両立。
  Date/Author: 2026-12-16 / メンテナ決定

## Outcomes & Retrospective

（完了時に書く。M1 の完了条件の確認結果をここにまとめる）

## Context and Orientation

Tulpa の中心は `Client -> Project -> Contract` の文脈で、画面もクライアントと案件から契約へ掘り下げる形にする（`docs/requirements.md`「1.3」、`project-contract-lifecycle.md`「7」）。エージェントのナビゲーションはダッシュボード・クライアント・エンジニアの3項目で、案件はクライアント詳細から辿る（案件のナビゲーション項目は Phase 2）。

この ExecPlan の時点で入っているもの:

- ExecPlan 007: 4ロールのログイン、`App\Enums\UserRole`、ロールによるルートの制限、名前付きルートと開けるロールの対応表と、全ルートを照合するテスト（ルートを足したら表に行を足す）。拒否の応答の仮決め（ロールの範囲外は 403、他人のデータは 404）
- ExecPlan 008: 共通レイアウト、ロール別のナビゲーション（エンジニアは下部タブのホーム・稼働・契約・プロフィール、エージェントとオーナーは左ナビ）、UI 部品（ボタン・カード・ページ見出し・フォーム部品・一覧・空状態・通知表示・状態バッジ）。部品の一覧は `ui-and-screen-design.md`
- ExecPlan 009: `EngineerLead`・`Engineer`・`SkillSheet` と Policy
- ExecPlan 010: `Client`・`ClientContact`・`Project`・`Contract`・`ContractPartyType`・`ContractService`（作成・更新・開始前の訂正）と Policy。クライアント担当者の有効性の確認

閲覧の境界の要点（`access-control-and-roles.md`）: オーナーとエージェントは全件。エンジニアは自分が当事者の契約（`agent_engineer`・`client_engineer_direct`）と、その契約がある案件だけ（ExecPlan 010 の Policy とクエリのスコープ）。クライアント担当者は自社の基本情報だけで、契約・内部メモ・他社は見えない。契約単価・精算幅・支払いサイト・内部メモは強いアクセス制御の対象。

テストは Pest（機能テスト・Browser Testing）、検証の入口は `bash scripts/verify.sh`、開発用データは `./vendor/bin/sail artisan migrate:fresh --seed`。

## Plan of Work

U1〜U3: クライアント・案件・契約の画面を、共通部品で組む。一覧は Policy の範囲に絞ったクエリで取得し、関連は Eager Loading する。契約の作成・更新・訂正は `ContractService` を呼び、検証エラーはフォーム部品に表示する。ルートは対応表に足す。

U4: エンジニアの一覧に、現在有効な契約の有無から「稼働中・未稼働」を表示する（列は持たず、契約から導く）。詳細にスキルシートと現在・過去の契約を表示する。見込みエンジニアの一覧・詳細は、状態と担当エージェントを表示する。

U5: エンジニア本人の「契約」タブに、自分の契約だけの一覧と詳細を表示する。他人の契約の詳細を URL で開くと、仮決めどおり 404 になる。

U6: 機能テストで、エンジニアが他人の契約・他人のエンジニア詳細に、クライアント担当者がクライアント・案件・契約の画面に到達できないこと、一覧に他人のデータが出ないことを確かめる。ブラウザテストで、エージェントがクライアント → 案件 → 契約を画面で作って詳細に表示されるまで、エンジニアが自分の契約だけを見られること、クライアント担当者とエンジニアがエージェントの画面を開くと拒否されることを確かめる。PR で拒否の応答の実際の振る舞いを示し、`paused`・`Next Actor: human — 権限外アクセスの応答の確認` にして確認を待つ（待つ間は他の ExecPlan を進めてよい）。

U7: ロードマップ「4.1 M1」の完了条件を1つずつ確かめ、結果を `Outcomes & Retrospective` に書く。メンテナの確認結果を `access-control-and-roles.md` に反映し、`open-questions.md` の該当項目を `解消済み` にする。

## Concrete Steps

    ./vendor/bin/sail artisan migrate:fresh --seed
    ./vendor/bin/sail npm run build
    ./vendor/bin/sail pest
    bash scripts/verify.sh

## Validation and Acceptance

- [U1] エージェントでクライアントを作成・編集でき、詳細に担当者・案件・契約の履歴が表示される。クライアント担当者を追加・編集できる（機能テスト）
- [U2] クライアント詳細から案件を作成でき、案件詳細に契約の一覧が表示される（機能テスト）
- [U3] 案件詳細から `agent_client` と `agent_engineer` の契約をそれぞれ作成でき、更新すると新しい条件レコードが追加されて旧レコードが残る。開始済みの契約の訂正は拒否され、エラーが画面に表示される（機能テスト）
- [U4] エンジニア一覧で、有効な契約のあるエンジニアが「稼働中」、無いエンジニアが「未稼働」と表示される。一覧の表示で発行されるクエリの数が件数に比例して増えない（機能テスト）
- [U5] エンジニアでログインすると、「契約」タブに自分の `agent_engineer`・`client_engineer_direct` の契約だけが表示される。自分の `agent_client` の契約は一覧に出ず、その詳細の URL と他人の契約の詳細の URL を開くと 404 になる（機能テスト）
- [U6] クライアント担当者でクライアント・案件・契約・エンジニアの画面を開くとすべて拒否される。エンジニアでエージェントの画面を開くと 403 になる。ルート照合テストが新しいルートを含めて通る（機能テスト）
- [U6] ブラウザテストで、エージェントのクライアント → 案件 → 契約の作成、エンジニアの自分の契約の閲覧、クライアント担当者とエンジニアの拒否が通る（CI）
- [U7] ロードマップ「4.1 M1」の完了条件をすべて満たしたことが `Outcomes & Retrospective` に、確かめたコマンドと結果つきで書かれている。CI のすべてのジョブ（MySQL 8.0・MariaDB 10.6・Browser・Arch・Larastan・Pint・生成物差分）が通る
- [U7] `open-questions.md` の「権限外アクセスの応答」が、メンテナの確認を反映して `解消済み` になり、`access-control-and-roles.md` に反映先が書かれている

## Idempotence and Recovery

画面とテストの追加は何度でもやり直せる。開発用データは `migrate:fresh --seed` で作り直す。

中断後の再開: PR を2つに分けるため、ブランチは `plan/011-core-screens-and-access-boundary-pr1` と `-pr2` の2本を使う（`.agents/PLANS.md`「PR の分け方」）。PR1 の最後（U3）で `paused`・`Next Actor: human — PR1 のレビューとマージ` にして止め、PR2 は PR1 が `main` に入ってから `origin/main` から切る。`Progress` の未完了の最初の単位から再開する。メンテナの確認待ち（U6）の間は `paused` のままにし、他の ExecPlan を進めてよい。

## Artifacts and Notes

（M1 の完了確認の結果と、スマートフォン幅・PC 幅のスクリーンショットを PR に添付する）

## Interfaces and Dependencies

追加の依存パッケージは無い。Controller は HTTP の責務だけを持ち、契約の作成・更新・訂正は `App\Services\ContractService` を呼ぶ。認可は ExecPlan 009・010 の Policy を `authorize` か `can` ミドルウェアで使う。

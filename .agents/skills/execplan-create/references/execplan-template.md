# ExecPlan の雛形

`execplan-create` スキルがこのファイルをコピーして `.agents/plans/plan-{連番3桁}-{機能名}.md` を作る。
コピーするのは `<!-- ここから下をコピーする -->` より下だけ。書き方のルールは [.agents/PLANS.md](../../../PLANS.md)。

<!-- ここから下をコピーする -->

# {短く・行動指向の説明}

Status: todo
Autonomy Level: B（実行＋報告）
Scope: {触ってよい範囲}
Excluded: {触らない範囲}
レビュー強度: {標準 / 重要 / 厳格} — {理由}
Milestone: {M0 / M1 / … / -}
Depends On: {先に main へ入っている必要がある ExecPlan の連番 / なし}
Approved: 未
Next Actor: human — 着手の了承
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

このExecPlanを完了すると何ができるようになるか、どうすれば動作を確認できるかを数文で説明します。ユーザーが目にする変化を中心に書いてください。

## Source Documents

このタスクの判断根拠にした文書を列挙します。最低限、`AGENTS.md`、`docs/requirements.md`、対象領域の設計書、`docs/architecture/open-questions.md` の確認結果を残してください。必要なら、どの章やどの節を根拠にしたかも書きます。

## Scope Boundary

このタスクで MVP として実装する範囲、やらない範囲、Phase 2/3 へ送る範囲を明記します。対象外にした理由も短く残します。

## Open Questions Check

`docs/architecture/open-questions.md` を確認し、このタスクに影響する項目があるかを書きます。影響がある場合は、実装を止めるのか、運用確定として扱うのか、将来送りとして無視するのかをここで固定します。

## Terminology Check

`AGENTS.md` の用語定義と衝突しないことを確認します。特にモデル名、画面ラベル、URL、状態名で別名を持ち込む場合は、その理由を書きます。

## Design Priority

文書間で迷いが出た場合の優先順位を書きます。基本は `AGENTS.md -> docs/requirements.md -> architecture docs -> notes -> ExecPlan 内の補足判断` とします。今回のタスクで例外がある場合だけ明記します。

## Autonomy and Stop Conditions

AI が人に確認せず進めてよい範囲（実装方法の選択、仮決めしてよい事項）と、止めて人に判断を渡す条件を書きます。止める条件は `.agents/knowledge/agent-authority.md` のエスカレーション基準を、このタスク固有の形で具体化します。止めるときは `Status: paused` と `Next Actor: human — <待っている判断>` を書き、独立して進められる単位や ExecPlan があればそちらを続けます。

## Quality Gates and Review

単位ごとと完了時に通す検証コマンドと、合否の判断基準を書きます。合否はコマンドの終了コードと記録で判断し、自己申告で判断しません。レビュー役に見てほしい観点（誤りやすい箇所、権限・データ境界など）もここに書きます。

## Progress

書式は `.agents/PLANS.md`「Progress の書式」。1単位1チェックボックス。

- [ ] U1: 最初の単位
- [ ] U2: 次の単位

## Surprises & Discoveries

実装中に発見した予想外の挙動・バグ・最適化・知見を記録します。

- Observation: …
  Evidence: …

## Decision Log

実装中に行ったすべての判断を記録します。

- Decision: …
  Rationale: …
  Alternatives: …（任意。比べた他の案と採らなかった理由。仮決め・人が後で見直しうる判断では書く）
  Date/Author: …

## Outcomes & Retrospective

主要なマイルストーン完了時または全体完了時に、達成したこと・残課題・学びをまとめます。

## Context and Orientation

このタスクに関連する現状を、何も知らない読者向けに説明します。関連するファイルのフルパス・関数名・モジュール名を明示します。前のExecPlanへの参照だけで済ませず、必要な文脈はここに書いてください。

この節では、`Source Documents` に書いた文書のうち、実装に直接効く前提を要約して埋め込みます。単に文書名を並べるだけで終わらせません。

## Plan of Work

編集・追加する内容を散文で説明します。各編集について、ファイル名・場所（関数・クラス）・変更内容を明示します。

## Concrete Steps

実行するコマンドを作業ディレクトリとともに示します。コマンドの出力結果の期待値も記載します。実装が進んだらこのセクションを更新します。

    # 例
    cd /path/to/tulpa
    ./vendor/bin/sail artisan make:model WorkRecord -m
    # → app/Models/WorkRecord.php と database/migrations/xxx_create_work_records_table.php が生成される

## Validation and Acceptance

システムをどう起動・操作して何を確認するかを説明します。受け入れ条件は動作として書きます。各行の先頭に `[U<n>]` を付け、`Progress` の単位と結びます。

    # 例
    ./vendor/bin/sail up -d でサーバーを起動し、
    http://localhost/work-records にアクセスすると
    稼働記録一覧ページが表示される（ステータスコード200）

## Idempotence and Recovery

手順を複数回実行しても安全かどうか説明します。失敗した場合のリトライ・ロールバック方法を記載します。中断後の再開方法（この ExecPlan の作業ブランチ・ワークツリーで何を確かめてから続けるか）もここに書きます。ブランチ名は `.agents/PLANS.md`「ExecPlanの保存場所」の規則で決まるので書き写しません。

## Artifacts and Notes

重要なターミナル出力・差分・コードスニペットをインデントして記載します。

## Interfaces and Dependencies

使用するライブラリ・モジュール・サービスを明示します。作成・変更するクラス・インターフェース・関数シグネチャを具体的に示します。

    # 例
    app/Services/WorkRecordService.php に以下を定義する:

        public function start(Contract $contract, Carbon $startedAt): WorkRecord
        public function end(WorkRecord $record, Carbon $endedAt): WorkRecord

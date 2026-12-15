---
name: execplan-create
description: 複数ファイル・複数セッションにまたがる作業の前に、.agents/PLANS.md に従って新しい ExecPlan を .agents/plans/ に作る。「ExecPlan を作って」「計画を立てて」で使う。
---

# ExecPlan を作る

書き方の正本は [.agents/PLANS.md](../../PLANS.md)。このスキルは作る手順だけを持つ。
その場で終わる小さな作業には使わない。

## 手順

1. **重複を確かめる**: `.agents/plans/` に同じ目的の ExecPlan が無いか見る。あれば新しく作らず、そちらを `execplan-update` で進める
2. **ファイル名を決める**: 既存の最大の連番の次を振り、`.agents/plans/plan-{連番3桁}-{機能名}.md` にする
3. **雛形をコピーする**: [references/execplan-template.md](references/execplan-template.md) の `<!-- ここから下をコピーする -->` より下を写す
4. **読書順どおりに読んでから書く**: `AGENTS.md` → `docs/requirements.md` → `docs/context-loading-guide.md` → 対象設計書 → `docs/architecture/open-questions.md`。読んだものを `Source Documents` に残す
5. **冒頭の状態行を埋める**: `Status: todo`・`Approved: 未`・`Next Actor: human — 着手の了承`・`GitHub: 未同期`。`Autonomy Level` / `Scope` / `Excluded` は [agent-authority.md](../../knowledge/agent-authority.md) に従う。`Milestone` はロードマップのマイルストーン ID、`Depends On` は先に `main` へ入っている必要がある ExecPlan の連番
6. **レビュー強度を人に確かめる**: `.agents/PLANS.md`「レビュー強度」で推奨を出し、理由を添えて「標準 / 厳格」を人に選んでもらう。決まってから書く
7. **Progress を単位に分ける**: 1単位1チェックボックス。`Validation and Acceptance` の各行に `[U<n>]` を付け、条件の無い単位を残さない
8. **自己点検**（全部満たしてから渡す）
   - この ExecPlan だけ読めば、前提知識の無い人が着手できるか
   - 受け入れ条件が「何を実行すれば何が返るか」の形になっているか
   - `Scope Boundary` に「やらないこと」が書かれているか
   - `Open Questions Check` が埋まっているか
   - `Autonomy and Stop Conditions` と `Quality Gates and Review` が、このタスク固有の内容で埋まっているか
   - `Depends On` に循環が無いか（`python3 .agents/scripts/plans.py lint` があれば実行する）
   - 他ファイルを行番号で指していないか。秘密情報の中身を書いていないか
9. **人に見せて止まる**: 着手は人の了承を得てから。了承は人が `main` 上の ExecPlan の `Approved` に書く（[PLANS.md](../../PLANS.md)「了承の記録と、着手できる ExecPlan」）。了承前は push・PR 作成・GitHub 同期をしない

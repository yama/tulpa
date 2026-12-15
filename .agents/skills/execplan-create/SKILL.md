---
name: execplan-create
description: 複数ファイル・複数セッションにまたがる作業の前に、.agents/PLANS.md に従って新しい ExecPlan を .agents/plans/ に作る。「ExecPlan を作って」「計画を立てて」で使う。
---

# ExecPlan を作る

書き方の正本は [.agents/PLANS.md](../../PLANS.md)。このスキルは作る手順だけを持つ。
その場で終わる小さな作業には使わない。

## 手順

1. **重複を確かめる**: `.agents/plans/` に同じ目的の ExecPlan が無いか見る。あれば新しく作らず、そちらを `execplan-update` で進める
2. **ファイル名を決める**: 既存の最大の連番の次を振り、`.agents/plans/{連番3桁}-{機能名}.md` にする
3. **雛形をコピーする**: [references/execplan-template.md](references/execplan-template.md) の `<!-- ここから下をコピーする -->` より下を写す
4. **読書順どおりに読んでから書く**: `AGENTS.md` → `docs/requirements.md` → `docs/context-loading-guide.md` → 対象設計書 → `docs/architecture/open-questions.md`。読んだものを `Source Documents` に残す
5. **冒頭の状態行を埋める**: `Status: todo`。`Autonomy Level` / `Scope` / `Excluded` は [agent-authority.md](../../knowledge/agent-authority.md) に従う
6. **レビュー強度を人に確かめる**: `.agents/PLANS.md`「レビュー強度」で推奨を出し、理由を添えて「標準 / 厳格」を人に選んでもらう。決まってから書く
7. **Progress を単位に分ける**: 1単位1チェックボックス。`Validation and Acceptance` の各行に `[U<n>]` を付け、条件の無い単位を残さない
8. **自己点検**（全部満たしてから渡す）
   - この ExecPlan だけ読めば、前提知識の無い人が着手できるか
   - 受け入れ条件が「何を実行すれば何が返るか」の形になっているか
   - `Scope Boundary` に「やらないこと」が書かれているか
   - `Open Questions Check` が埋まっているか
   - 他ファイルを行番号で指していないか。秘密情報の中身を書いていないか
9. **人に見せて止まる**: 着手は人の了承を得てから。push・PR 作成はしない（依頼されたら行う）

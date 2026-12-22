---
name: execplan-update
description: 進行中の ExecPlan を作業に合わせて更新する（単位の完了・想定外の発見・判断・中断・完了）。「ExecPlan を更新して」「中断する」「ExecPlan を閉じて」で使う。
---

# ExecPlan を更新する

書き方の正本は [.agents/PLANS.md](../../PLANS.md)。このスキルは更新の手順だけを持つ。

## いつ何を書くか

| 起きたこと | 書く場所 | 書き方 |
|---|---|---|
| 着手した・中断した・再開した・完了した | 冒頭の `Status`・`Next Actor` | `.agents/PLANS.md`「状態の表」の遷移どおりに変える（ここに書き写さない） |
| 単位を1つ終えた | `Progress` | チェックを付け、同じ行へ `（YYYY-MM-DD HH:MM JST）` と、何を終えて何を確かめたかを句点で区切って書く |
| 単位を足す・分ける・やめる | `Progress` | 足すときは末尾へ。既存の行は消さず並べ替えず、理由を書き添える |
| 想定外を見つけた | `Surprises & Discoveries` | `Observation:` と `Evidence:`（確かめた事実） |
| 判断した | `Decision Log` | `Decision:` / `Rationale:`（技術的な理由だけ） / `Alternatives:`（任意。比べた他の案と採らなかった理由。仮決め・人が後で見直しうる判断では書く。`.agents/PLANS.md`「書き方の追加ルール」） / `Date/Author:` |
| 中断する・判断待ちになった | `Progress` と判断材料 | 先に `Progress` を最新にし、判断に要る材料（選択肢・推奨・影響）を残してから状態を変えて離れる |
| 完了した | `Outcomes & Retrospective` | 全単位の受け入れ条件を満たしたことを確かめてから、達成・残課題・学びをまとめる。学びは「次の計画や実装で何を変えるか」の形で1〜3件書く（`execplan-create` が次の計画で読む）。計画と実物が違った点と、仮決めの結果（合っていた・直した・人の確認待ち）を入れる |

## 守ること

- **その場で書く**。まとめて後から書かない。次のセッションが続きを拾える状態を保つ
- **完了は動作で判断する**。「書いた」ではなく、受け入れ条件のコマンドを実際に実行して確かめる
- **リモート操作は権限規定の範囲まで**。了承済みの ExecPlan ならトピックブランチの push・PR の作成と Ready 化・GitHub 同期・「自律マージの条件」を満たす PR のマージ（`bash scripts/merge-pr.sh <番号>`）まで（[agent-authority.md](../../knowledge/agent-authority.md)）
- 書き終えたら `python3 .agents/scripts/plans.py lint` を実行する（エラーが出たら直してからコミットする）
- 状態を変えるときは `.agents/PLANS.md`「状態の表」の遷移に従う。表に無い遷移が要るなら止めて人に渡す
- 業務ルールの仮決めは `docs/architecture/open-questions.md` に `仮決め` で残す（`agent-authority.md`「人が決めること」）
- 設計書の決定を変えたら、その語で ExecPlan と設計書を検索し、写しや「仮決め」の残りを直す
- 自律実行のループ（実装・検証・レビュー・修正）と判断（止めて人に渡すか・判断のまとめ・マージ）は `execplan-run` が持つ。このスキルは記録の書き方だけを持ち、`execplan-run` は記録のたびにここを見る
- 学びが他の作業にも効くなら、`.agents/learnings/` への記録も検討する（[agent-improvement.md](../../agent-improvement.md)）

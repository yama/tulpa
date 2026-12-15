---
name: execplan-update
description: 進行中の ExecPlan を作業に合わせて更新する（単位の完了・想定外の発見・判断・中断・完了）。「ExecPlan を更新して」「中断する」「ExecPlan を閉じて」で使う。
---

# ExecPlan を更新する

書き方の正本は [.agents/PLANS.md](../../PLANS.md)。このスキルは更新の手順だけを持つ。

## いつ何を書くか

| 起きたこと | 書く場所 | 書き方 |
|---|---|---|
| 着手した | 冒頭の `Status` | `in_progress` にする |
| 単位を1つ終えた | `Progress` | チェックを付け、同じ行へ `（YYYY-MM-DD HH:MM JST）` と、何を終えて何を確かめたかを句点で区切って書く |
| 単位を足す・分ける・やめる | `Progress` | 足すときは末尾へ。既存の行は消さず並べ替えず、理由を書き添える |
| 想定外を見つけた | `Surprises & Discoveries` | `Observation:` と `Evidence:`（確かめた事実） |
| 判断した | `Decision Log` | `Decision:` / `Rationale:`（技術的な理由だけ） / `Date/Author:` |
| 中断する | `Status` と `Progress` | 先に `Progress` を最新にし、`Status: paused` にしてから離れる |
| 完了した | `Status` と `Outcomes & Retrospective` | 全単位の受け入れ条件を満たしたことを確かめてから `done` にし、達成・残課題・学びをまとめる |

## 守ること

- **その場で書く**。まとめて後から書かない。次のセッションが続きを拾える状態を保つ
- **完了は動作で判断する**。「書いた」ではなく、受け入れ条件のコマンドを実際に実行して確かめる
- **中断時の push はブランチまで**。PR 作成・マージはしない（依頼されたら行う）
- 学びが他の作業にも効くなら、`.agents/learnings/` への記録も検討する（[agent-improvement.md](../../agent-improvement.md)）

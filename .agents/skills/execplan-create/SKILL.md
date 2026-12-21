---
name: execplan-create
description: 複数ファイル・複数セッションにまたがる作業の前に、.agents/PLANS.md に従って新しい ExecPlan を .agents/plans/ に作る。「ExecPlan を作って」「計画を立てて」で使う。
---

# ExecPlan を作る

書き方の正本は [.agents/PLANS.md](../../PLANS.md)。このスキルは作る手順だけを持つ。
その場で終わる小さな作業には使わない。

## 手順

1. **作る時期と重複を確かめる**: 依存する ExecPlan が `main` に入っている（または次に入る）ときだけ作る（`.agents/PLANS.md`「ExecPlan のファイルを作る時期」）。それより先ならロードマップの分割案に概要で置く。`.agents/plans/` に同じ目的の ExecPlan が無いか見る。ロードマップに概要と「詳細化のときに満たす条件」があれば、すべて反映する
2. **ファイル名を決める**: ロードマップで予約した連番を使う（無ければ、消した ExecPlan を含めてこれまで使った最大の連番の次。連番は再利用しない）。`.agents/plans/plan-{連番3桁}-{機能名}.md` にする
3. **雛形をコピーする**: [references/execplan-template.md](references/execplan-template.md) の `<!-- ここから下をコピーする -->` より下を写す
4. **読書順どおりに読んでから書く**: `AGENTS.md`「実装前の読書順」。読んだものを `Source Documents` に残す
5. **冒頭の状態行を埋める**: `Status: todo`・`Approved: 未`・`Next Actor: human — 着手の了承`・`GitHub: 未同期`。`Autonomy Level` / `Scope` / `Excluded` は [agent-authority.md](../../knowledge/agent-authority.md) に従う。`Milestone` はロードマップのマイルストーン ID、`Depends On` は先に `main` へ入っている必要がある ExecPlan の連番
6. **レビュー強度を決める**: `.agents/PLANS.md`「レビュー強度」で「標準 / 重要 / 厳格」を決める。迷ったら強いほう
7. **Progress を単位に分ける**: 1単位1チェックボックス
8. **自己点検**（全部満たしてから渡す）
   - この ExecPlan と、識別子で指した正本だけを読めば、前提知識の無い人が着手できるか。書式・表・権限・ブランチ名などを書き写していないか
   - 空の状態から U1 を順になぞり、各単位の受け入れ条件がその単位までの成果物だけで確かめられるか（後の単位の物を前提にしていないか）
   - 「一時的に壊して確かめ、戻す」型の条件や、レビュー役の判断を合否にする条件が無いか
   - 業務ルール（契約・金額・権限・状態遷移）を ExecPlan の中で決めていないか（設計書を指しているか）。正常系の通しシナリオがあるか
   - 受け入れ条件が「何を実行すれば何が返るか」の形になっているか
   - `Scope Boundary` に「やらないこと」が書かれているか
   - `Open Questions Check` が埋まっているか
   - `Autonomy and Stop Conditions` と `Quality Gates and Review` が、このタスク固有の内容で埋まっているか
   - `python3 .agents/scripts/plans.py lint` が通るか（コミットの後にも実行する。上限で落ちたら PLANS.md「更新のタイミング」）
   - 他ファイルを行番号で指していないか。秘密情報の中身を書いていないか
9. **PR を出す**: `execplan/{連番3桁}-{機能名}` のブランチで、ExecPlan の追加と、ロードマップの分割案からその概要を消す変更を1つの PR にする。ハーネスが状態によって動きを変えるなら（例: 巡回の項目の状態）、その定義を文章や表でなくコードと総当たりのテストで書き、同じ PR に入れる（守りのパスに触れれば人のマージ）（`plan/` のブランチは作業中の印なので使わない）
10. **了承を得る**（[PLANS.md](../../PLANS.md)「状態の表」の了承の遷移）:
    - **標準**: 先に同じ PR で `Approved: <日付> AI（独立レビュー合格）`・`Next Actor: AI` をコミットして push し、その head を別のエージェント（実装と独立したレビュー役。`reviewer` サブエージェント（`.claude/agents/reviewer.md`）。呼べなければ汎用のエージェントにその定義を読ませる。`execplan-run`「役割」）にレビューさせる。不合格なら `Approved: 未`・`Next Actor: human — 着手の了承` に戻して指摘を直し、また先に了承を書いてからレビューさせる。自動レビュー（CodeRabbit・Codex）の指摘対応を先に済ませ、レビュー役には ExecPlan と `.agents/PLANS.md` に加えて PR 全体の差分と閉じたスレッドの対応も渡す（このレビューが「自律マージの条件」6 を兼ねる）。合格したら結果を PR のコメントに残し（書式は同じ条件 6。合格の後にコミットを足さない）、[agent-authority.md](../../knowledge/agent-authority.md)「自律マージの条件」でマージする
    - **重要・厳格**: 人に見せて止まる。了承は人が `Approved` に書き、同時に `Next Actor: AI` にする。重要は了承した `Scope` の中なら AI がマージまで進めるので、`Scope`・`Excluded` はバッククォートで囲んだパスを `・` で並べた列だけにする（`plans.py lint` が拒む。除く理由や例外は `## Scope Boundary` に書く）。単位や受け入れ条件を後から足すと人のマージになるので、作るときに出し切る
    - どちらも、独立レビューは3回まで（合格しなければ了承前の状態に戻して人に渡す）。了承が `main` に入るまで作成の PR より先の操作（作業ブランチ・同期）をしない

---
name: execplan-run
description: 了承済みの ExecPlan を単位ごとに自律実行する（選択・準備・単位ループ・記録・同期・完了と自律マージ・中断・再開・並行・PR の分割・判断のまとめ）。「ExecPlan を進めて」「ExecPlan 005 を再開して」「次の ExecPlan をやって」で使う。
---

# 了承済みの ExecPlan を自律実行する

このスキルはループと判断だけを持つ。記録の書き方は `execplan-update` が持つ。ほかも正本を指す（書き写さない）。

| 何を | 正本 |
|---|---|
| 状態の組・遷移・どの ref が正本か | `.agents/PLANS.md`「状態の表」。状態を変えるたびにそこを見る。表に無い組・遷移が要るなら止めて人に渡す |
| 記録の書き方（`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective`） | `execplan-update` |
| 人が決めること・自律マージの条件・リモート操作の範囲 | `.agents/knowledge/agent-authority.md` |
| PR の分け方 | `.agents/PLANS.md`「PR の分け方」 |

## 役割

- **統括役**: このスキルを実行するメインのセッション。ExecPlan の更新・コミット・push・PR・同期・マージを1か所で行う
- **実装役**: `implementer`（`.claude/agents/implementer.md`）。1単位だけを実装する。ExecPlan を書き換えず、コミットしない
- **レビュー役**: `reviewer`（`.claude/agents/reviewer.md`）。読み取り専用。モデルは ExecPlan の `レビュー強度` で選ぶ（重要・厳格は Fable、標準は統括役と同じ）

呼び方: Agent ツールで `implementer`・`reviewer` を呼ぶ。`Agent type '…' not found` で呼べない（定義はセッションの開始時に読み込まれるので、セッションの途中で作った・変えた定義は呼べない）ときは、汎用のエージェントに「まず `.claude/agents/<名前>.md` を読み、その役割・禁止事項・返す形に従う」と書いて渡す。
サブエージェントを使えない環境（Codex など）では、実装は統括役が行い、レビューは別のセッションに `reviewer.md` を読ませて行う（渡すものは下の単位ループと同じ）。使える環境では、上と同じく汎用のサブエージェントに `reviewer.md` を読ませる（レビューは実装と別の文脈で行う）。

## ループの上限と止める条件

- 検証・レビュー・修正のループは1単位あたり3回まで。検証（`verify.sh` と受け入れ条件のコマンド）の失敗で直させた回も、レビューの修正必須で直させた回も数える。3回直しても検証が落ちるか修正必須が残れば手順 7 で `paused`・`human — <収束しない理由>`
- 完了時の独立レビュー（手順 6）も、合格の後にコミットを足してやり直すのは3回まで。超えたら人に渡す
- 次のときは推測で進めず、手順 7 で止める: 状態の表に無い組・遷移が要る、単位の開始コミットを求められない（`unit-start.sh` が非ゼロ）、作業中かを判定できない（`plans.py ready --exclude-in-flight` が終了コード 2）、`Scope`・`Excluded`・受け入れ条件を変えたい（再了承。`.agents/PLANS.md`「了承の効力」。PoC の自走の間は止めず、理由を残して AI が再了承し、独立レビューに見せる。`agent-authority.md`「PoC の自走」）、権限規定を変えたくなった
- フックに止められたら、理由を読んで別の安全な方法を取る。フックを外さない。`main` への push・force push・rebase をしない
- 人の判断が要る点は止める前に手順 7a で扱う（その場で聞かない）

## 手順

### 1. 選択

1. `git fetch origin`
2. 連番の指定があればその ExecPlan。無ければ `python3 .agents/scripts/plans.py ready --json --exclude-in-flight` の先頭。終了コード 2 なら止める（作業中を見落として重複着手しないため）。空なら「着手できる ExecPlan が無い」と報告して手順 7a のまとめを出す
3. 了承は `origin/main` 上の `Approved` だけで判断する（`git show refs/remotes/origin/main:<ExecPlan のパス>`）。`未` なら止める
4. 指定された ExecPlan に open PR（同じリポジトリで head が `plan/<連番>-` のもの。`gh pr list --state open --limit 1000 --json number,headRefName,isCrossRepository,isDraft`）があれば、新しく始めずに手順 8（再開）へ
5. open PR が無ければ、`python3 .agents/scripts/plans.py ready --json` にその連番が含まれることを確かめる。含まれなければ理由（依存・状態・了承）を示して止める。指定が無いときは作業中の ExecPlan を選ばない（`.agents/PLANS.md`「着手できる ExecPlan と再開」）

### 2. 準備

1. 作業ブランチの名前をファイル名から導く（`.agents/PLANS.md`「ExecPlanの保存場所」。PR を分けるなら末尾に `-pr<番号>`）
2. 同じ名前のブランチが open PR 無しでリモートに残っていれば（`git ls-remote --heads origin <ブランチ>`）、作らずに止めて人に渡す（マージされていないブランチを消すのは人。`.agents/PLANS.md`「状態の表」の「PR を閉じてやり直す」）
3. `git worktree add -b <ブランチ> .claude/worktrees/<ブランチ名から plan/ を除いたもの> refs/remotes/origin/main` で作り、そこへ `EnterWorktree`（`path`）で移って作業する（`cd` だけだと、巡回やほかのセッションから使用中に見えない。ツールが無い環境は `cd`）。Laravel のスイートが要る作業なら、`docs/setup/development.md`「ワークツリーの初期化」の手順で `vendor/` と `.env`（ほかと重ならないポート）を用意して Sail を起動する（ハーネスだけの作業なら要らない）
4. 状態を「着手」の遷移どおりに変え（書き方は `execplan-update`）、`python3 .agents/scripts/plans.py lint` を通してコミットする
5. 同期スクリプトがあれば Issue を作る（手順 5）
6. **すぐ push して draft PR を作る**: `git push -u origin <ブランチ>` → `gh pr create --draft --base main --head <ブランチ> --label ai-generated`。本文に AI が作成したこと、対象の ExecPlan、Issue があれば `Closes #<Issue>`、見出し `## 判断待ち`（初めは「なし」）を書く。draft PR が作業中の印になる

### 3. 単位ループ

`Progress` の未完了の単位のうち、判断待ち（PR 本文の「判断待ち」に止まる作業として挙がっているもの）に依存しない最初の単位 `U<n>` について、次を回す（判断待ちの単位を飛ばすのは手順 7a の 2）。

1. **開始コミットを git の履歴から求める**（セッションやファイルに控えない。中断・再開しても同じコミットになる）:

       S=$(bash .agents/skills/execplan-run/unit-start.sh <ExecPlan のパス> <n>) || { 止める（手順 7）; }
       bash .agents/skills/execplan-run/unit-start.sh --cc <ExecPlan のパス> <n>   # 境目のマージで衝突を解いた箇所

   定義はスクリプトの冒頭のコメント（このブランチの first-parent の履歴で、いずれかの単位の行を `[ ]`→`[x]` にした最も新しいコミット（直前の境目）と、その後の `origin/main` のマージのうち新しい方。どちらも無ければこのブランチの最初のコミット）。単位を飛ばして先へ進んだ場合も直前の境目になる。**飛ばした単位へ戻った場合は範囲が広くなる**: 開始コミットは飛ばす前の境目（後ろの単位が初めて `[x]` になる前の最後の境目。無ければブランチの最初のコミット）で、先に進めた単位の差分も含む（飛ばす前の途中の実装と見分けられないため、抜かさない広い方を返す）。レビュー役に、範囲に先に進めた単位（済んだ単位）の差分も入っていて、見るのは対象の単位の受け入れ条件であることを伝える。その範囲に `origin/main` のマージがあれば main の変更が混ざるので終了コード 1 で止まる（続け方は手順 7a の 2）。引数の単位番号は、その単位がまだ `[x]` でないことの確かめに使う（`[x]` なら終了コード 1）。中断前にコミットした実装もレビューの差分に入る。ExecPlan の状態行だけを変えるコミット（中断・再了承・再開）は境目にならない。
   `S=$(…)` はツール呼び出しをまたいで残らない。**レビューを依頼する直前（手順 6）に同じコマンドで求め直す**
2. **実装役に依頼する**: ExecPlan のパスと単位番号・`[U<n>]` の受け入れ条件・`Scope` と `Excluded`・作業ディレクトリ・単位の開始コミット `S`（1 で求めたもの。実装役は `required-groups.sh --worktree <S>` の出力で自分の検証のグループを決める）を渡す。依頼の直前の HEAD を見ておく
3. **実装役が返ったら、統括役が確かめる**（「コミットしない」はプロンプトでの禁止だけで、機械では止まらないため）:
   - `git rev-parse HEAD` が依頼の直前と同じか。動いていたら（実装役がコミットした）、まず `git diff --name-only <依頼の直前の HEAD>..HEAD` で、コミットされた変更が `Scope` の中だけで、`Excluded` と ExecPlan のファイルを含まないことを確かめる。そのうえで `git reset --soft <依頼の直前の HEAD>` で変更を作業ツリーへ戻し、統括役がコミットし直す。push されていたら戻さずに採る（force push をしない）が、範囲の外の変更があれば打ち消すコミット（`git revert` か、そのパスを戻すコミット）を足す。どちらも `Surprises & Discoveries` に書く
   - `git status --porcelain` の変更が `Scope` の中だけか。ExecPlan のファイルや `Scope` の外・`Excluded` の変更は採らず、実装役に直させる
   - 実装役の「検証」の申告は合否に使わない
4. **統括役が実装をローカルでコミットする**（`commit-writing` の書式）
5. **統括役がそのコミットで検証する**。まず要るグループを、変わったパスから求める（統括役の判断で選ばない）:

       G=$(bash .agents/skills/execplan-run/required-groups.sh <S>..HEAD) || { 止める（手順 7）; }   # S は 1 と同じコマンドで求め直す

   - `G` が `all`: `bash scripts/verify.sh`（全スイート。Laravel のスイートは Sail の起動が要る）を実行し、`.agents/state/verify/latest.json` の `sha` が `git rev-parse HEAD` と一致し、`dirty: false`・`ok: true`・`complete: true` のときだけ通過とする
   - `G` が `harness`: `bash scripts/verify.sh --group harness` を実行し、`.agents/state/verify/latest-groups.json` の `sha` が `git rev-parse HEAD` と一致し、`dirty: false`・`ok: true` で、`groups` に `harness` を含むときだけ通過とする（Sail は要らない）
   - 見る記録は `G` で決まる。`all` のときに `latest-groups.json` を、どちらのときにも `latest-partial.json`（`--suite` の一部の実行）を根拠にしない

   以下、この段落の判定を「**手順 3 の 5 の判定**」と呼ぶ（範囲だけを替えて使う）。単位の完了の判断には、統括役がコミットした後に自分で走らせた記録だけを使う（実装役が未コミットのまま走らせた記録は `dirty: true` で、根拠にならない）。あわせて、`[U<n>]` の受け入れ条件の行にあるコマンドのうち `verify.sh` のスイートに入っていないもの（`test -f`・`grep` など）を統括役が自分で実行し、結果を確かめる（`execplan-update`「完了は受け入れ条件のコマンドを実際に実行して確かめる」）。どちらかが落ちたら実装役に直させ、3 からやり直す（ループの上限に数える）
6. **レビュー役に依頼する**: 直前に `unit-start.sh` で `S` と `--cc` の出力を求め直す（1 のコマンド）。渡すのは `git diff <S>..HEAD`（または範囲そのもの）、`--cc` の出力（空でなければ）、`[U<n>]` の受け入れ条件、ExecPlan の `Scope`・`Excluded`・`Autonomy and Stop Conditions`・`Quality Gates and Review`。**実装役の説明（なぜそう書いたか）は渡さない**。モデルは `レビュー強度` で選ぶ。範囲を広く取った単位（飛ばした単位へ戻った）では、先に進めた単位の差分も入る。見るのは対象の単位の受け入れ条件であることを伝える
7. **レビュー役が返ったら、HEAD が動いていないことと `git status --porcelain` が空であることを確かめる**。変わっていたら変更を採らず、`Surprises & Discoveries` に書き、レビューをやり直す。戻し方（`git reset --hard`・`git clean -f` は使わない。フックも止める）:
   - まず push されたかを確かめる（`git fetch origin` の後、依頼の直前の HEAD より後のコミットについて `git branch -r --contains <コミット>` に `origin/<ブランチ>` が出れば push 済み）。**push 済みなら reset せず**、下の「push されていたら」へ進む
   - 未 push でコミットされていたら `git reset --soft <依頼の直前の HEAD>` で HEAD を戻す（変更は index と作業ツリーに残る）
   - 先に `git status --porcelain` で、HEAD にあるファイル（変えられた・消された）と新しく作られたファイル（`??` と、index に足された `A`）を分ける。リネーム・コピー（`R`・`C` の `元 -> 新`）は、矢印の右の新しいパスを新しく作られたファイルとして、左の元のパスを HEAD にあるファイルとして扱う
   - 新しく作られたファイルは `git restore` に渡さない（index だけにあるものは確認なしに消える）。index にあれば `git restore --staged -- <パス>` で index からだけ外し、中身を確かめてから、そのパスだけ `rm` で消す
   - HEAD にあるファイルは `git restore --source=HEAD --staged --worktree -- <パス>` で戻す
   - 戻した後（未 push の経路）、`git rev-parse HEAD` が依頼の直前と同じで `git status --porcelain` が空であることを確かめる
   - push されていたら reset も force push もせず、作業ツリーの未コミットの変更を上の手順で戻してから、打ち消すコミット（`git revert <コミット>`。新しいものから順に）を足す。`git diff <依頼の直前の HEAD> HEAD` が空（tree が依頼の直前と一致）で `git status --porcelain` が空であることを確かめて push する。HEAD の SHA は変わるので、**新しい HEAD で 5（`verify.sh`）と 6（レビュー）をやり直す**
8. 修正必須があれば、指摘（ファイル:行と直し方）を実装役に渡して直させ、3〜7 をやり直す（検証の失敗とあわせて3回まで。上の「ループの上限」）
9. 修正必須が0件なら、`execplan-update` の書式で `Progress` を記録する（検証を通したコミットの短縮 SHA と `dirty: false`、レビューの回ごとの修正必須・推奨の件数）。`python3 .agents/scripts/plans.py lint` を通し、**実装とは別のコミット**にして push する（このコミットが次の単位の開始コミットになる）
10. `origin/main` と衝突していれば（`gh pr view <番号> --json mergeable`）、**この境目でだけ**、直前に `git fetch origin` を実行して成功を確かめてから（失敗したらマージしない）`git merge refs/remotes/origin/main` で解決する（fetch しないと古い `origin/main` をマージし、衝突が残る。rebase・force push をしない。`.agents/PLANS.md`「状態の表」の「`main` と衝突した」）。解いたら手順 3 の 5 の判定（範囲は `refs/remotes/origin/main...HEAD`。マージで入った main の変更を除いた、この PR の差分）で `verify.sh` を通してから push する。単位の途中ではマージしない（`unit-start.sh` が開始コミットを求められずに止まる）

### 4. 記録

想定外は `Surprises & Discoveries`、仮決め（実装方法）は `Decision Log` に、その場で書く（書き方は `execplan-update`）。仮決めでは比べた他の案と採らなかった理由を `Alternatives:` に残す（他の案があるとき。目安は `.agents/PLANS.md`「書き方の追加ルール」）。業務ルール（契約・金額・権限・状態遷移）は `Decision Log` で決めない。`.agents/PLANS.md`「書き方の追加ルール」の業務ルールの項に従う。

### 5. 同期

`.agents/scripts/github_sync.py` があれば、状態が変わるたびに `python3 .agents/scripts/github_sync.py --plan <自分の連番> --apply` を実行する（ExecPlan 005 で用意する）。他の ExecPlan は同期しない（作業ブランチ上の他の ExecPlan は古い写しのため）。無ければ飛ばし、飛ばしたことを報告に書く。

### 6. 完了と自律マージ

1. PR 本文の「判断待ち」が残っていれば完了にせず、手順 7 で `paused`・`human — <理由>` にする
2. 全単位が `[x]` になったら、`git fetch origin` の後に手順 3 の 5 の判定（範囲は PR 全体の `refs/remotes/origin/main...HEAD`）で `verify.sh` を実行し、「全単位の完了」の遷移どおりに状態を変え、`Outcomes & Retrospective` を書き、lint を通してコミットして push する
3. `gh pr ready <番号>` で Ready for review にする（Codex と CodeRabbit の自動レビューが始まる）
4. 自動レビューの指摘は、Codex が終わってから（待つ上限は `agent-authority.md`「自律マージの条件」4。CodeRabbit は待たない）、その時点で届いているものを1回で仕分ける。直すのは `.claude/agents/reviewer.md`「修正必須にするもの」に当たるものと、同じ箇所を数行で直せるもの。まとめて1つのコミットにし（コミット → `verify.sh` → push は1回）、返信してスレッドを resolved にする。計画への細部の指摘は、計画を直さず「実装で確かめる」と返信して閉じる。直さないものは理由を返信してから閉じる。`agent-authority.md`「人が決めること」に当たる指摘だけ手順 7a で人に渡す
5. 最後の head で独立レビューを行う: レビュー役に PR 全体の差分（base..head）と、閉じたスレッドとその対応（直した／直さない理由）を渡す（不当な見送りは修正必須にさせる）。修正必須があれば直して 4 から。合格なら結果を PR のコメントに残す（書式は `agent-authority.md`「自律マージの条件」の 6。1行目の SHA は `git rev-parse HEAD` の40桁）。**合格の後にコミットを足さない**（足したらこの手順をやり直す。3回まで）
6. `bash scripts/merge-pr.sh <番号>` でマージする（`gh pr merge` を直接使わない。フックが止める）。`main` に `.agents/poc-self-run.md` がある間は、厳格でも指示を待たずにこの形で通る（`agent-authority.md`「PoC の自走」。再了承も AI が行う）。終了コード 1 なら欠けた条件を読む: 待てば満たすもの（チェックの実行中・Codex のレビュー待ち）は待って再実行する。push の後の再レビューの依頼は `merge-pr.sh` が要るときだけ書くので、自分で `@codex review` を書かない。厳格の ExecPlan・守りのパスを変える PR・条件 7 が欠けた PR（重要の PR と計画の PR）も、人に頼む前に同じように実行し、欠けが人の指示（`--human-instructed`）だけになったら、依存しない次の着手できる ExecPlan へ進み、進められる作業が尽きたら `agent-authority.md`「自律マージの条件」の「指示の受け方」で実行する（確認の画面で作業が止まるので最後にする。画面が出ない環境では手順 7a の「決めてほしいこと」に入れる）（`merge-pr.sh` や守りのパスを変える PR は `main` のワークツリーから）。終了コード 3 はマージ済みでラベルが付いていないので `gh pr edit <番号> --add-label ai-merged` で付ける
7. マージ後、手元の `main` を最新にし、マージ済みの自分の作業ブランチとワークツリーを消してよい。手順 1 に戻り、次の着手できる ExecPlan があれば続ける

3〜6 のあいだに `origin/main` と衝突したら（`gh pr view <番号> --json mergeable`）、`.agents/PLANS.md`「状態の表」の「`main` と衝突した」に従い、直前に `git fetch origin` を実行して成功を確かめてから（失敗したらマージしない）`git merge refs/remotes/origin/main` で解く（rebase・force push をしない）。手順 3 の 5 の判定（範囲は `refs/remotes/origin/main...HEAD`）で `verify.sh` を通して push し、この手順の 4〜5 をやり直す（マージで head が変わり、前の独立レビューの合格は使えない）。

#### 6a. `done` の後のレビュー指摘

自律で同じ作業ブランチで直す。状態の扱い（単位を足す規模なら `in_progress` に戻して `gh pr ready --undo`）は `.agents/PLANS.md`「状態の表」の「レビュー指摘」の行に従う。既存の `Progress` の行は書き換えず、`Decision Log` か `Surprises & Discoveries` に記録する。直したら手順 6 の 4〜6（独立レビューとマージ）をやり直す。

単位を足した場合、最後の `[x]` の後に ExecPlan 以外を変えたコミット（手順 6 の修正）があり、その後に `origin/main` のマージ（衝突の解決）があると、足した単位で `unit-start.sh` が「単位の途中のマージ」で終了コード 1 を返す。そのときは推測で開始コミットを決めず、手順 7 で止めて人に渡す。

### 7. 中断・判断待ち

1. `Progress` を最新にする。未コミットの変更を残さない（途中の実装は理由を `Decision Log` に書いてコミットしてよい。これは中断のときの規則で、判断待ちで単位を飛ばすときは手順 7a の 2 に従い、コミットせず捨てる）
2. 状態を `paused` と `Next Actor`（人の判断待ちは `human — <待っている判断>`）に変える（遷移は「状態の表」）
3. 判断に要る材料（選択肢・推奨・影響）を ExecPlan と PR 本文の「判断待ち」に残す
4. lint を通してコミットし、push し、同期する（手順 5）。`git status --porcelain` が空であることを確かめてから離れる
5. `python3 .agents/scripts/plans.py ready --json --exclude-in-flight` に次の ExecPlan があれば手順 1 から続ける

### 7a. 判断のまとめ

判断が要る点に気づいても、**その場で人に聞かない**。

1. `agent-authority.md`「人が決めること」に当たらないもの: AI が推奨案で決めて `Decision Log` に書き（比べた他の案は `Alternatives:` に残す。人が事後に覆すときの材料）、進める（業務ルールは手順 4 のとおり `Decision Log` で決めない）
2. 当たるもの（推奨案が決まらず、後から直せないものは手順 7 へ）: 選択肢・推奨案・影響・止まる作業を PR 本文の「判断待ち」に書き、**状態は `in_progress`・`AI` のまま、同じ ExecPlan の依存しない単位を先に進める**。依存しない単位が尽きたら手順 7 で `paused`・`human — <理由>` にし、依存しない別の ExecPlan へ進む。
   - **判断待ちで飛ばす単位の途中の変更は、コミットせず捨てる**（作業ツリーにも残さない。HEAD にあるファイルは `git restore`、新しいファイルは中身を確かめてから `rm`。手順 3 の 7 の戻し方）。手順 7 の 1 の「途中の実装をコミットしてよい」は中断のときの規則で、判断待ちで飛ばすときには使わない。**その単位の実装をすでにコミットしていたら（手順 3 の 4 の後に判断待ちが分かったなど）、自律では飛ばさない**。コミット済みの実装は捨てられず、戻ったときのレビュー範囲が決められないので、手順 7 で止めて人に渡す（範囲は人が決め、手順 8 の 3 で記録して 5 で使う）
   - 戻ったときの範囲は `unit-start.sh` が飛ばす前の境目から広く取る（手順 3 の 1）。**スクリプトで検出できない限界**: 前の単位を飛ばした後に後ろの単位も飛ばす形（U1 を飛ばす → U2 の途中をコミット → U2 も飛ばす → U1 を終える → U2 に戻る）は、通常の順の進み方と git の履歴で見分けられず、U2 の途中の実装が範囲から抜ける。これは上の「途中の変更はコミットせず捨てる」規則で守る
   - 戻ったときに `unit-start.sh` が「範囲に `origin/main` のマージがある」で止まったら、手順 7 で `paused`・`human — U<n> のレビューの開始コミット` にする。人が決めるのは、その単位のレビューの開始コミット（既定はメッセージの `<飛ばす前の境目>..HEAD`。取りこぼさない広い方へ寄せる）。続け方は手順 8 の 3〜5
3. 人への依頼は、そのセッションで進められる作業が尽きたとき（または人が状況を尋ねたとき）に1回にまとめて出す。「決めてほしいこと」は次から集める（セッションをまたいでも `gh` と `git` で求められる）:
   - open PR の本文の「判断待ち」
   - `plan/` ブランチの open PR 上の ExecPlan（`git show refs/remotes/origin/<ブランチ>:<パス>`）で `Next Actor` が `human` のもの
   - 人のマージ待ちの PR: `plan/`・`execplan/` ブランチの Ready の open PR のうち、`merge-pr.sh` の欠けが人の指示だけのもの（厳格の実装・守りのパス・条件 7 の欠け。ExecPlan の状態では絞らない。draft は作業中なので含めない。`Approved: 未` の計画の PR は、マージでなく了承を聞く。`execplan-create` 手順 10）

   「AI がマージした計画の PR」には、このセッションで `merge-pr.sh` が人の指示なしにマージした計画の PR をすべて挙げる。後から探すときは、`gh pr list --state merged --label ai-merged` のうち、差分が重要・厳格の `todo` の ExecPlan に `Approved` の日付を書いたもの（ブランチ名では見分けない。人の指示でマージした PR にも同じラベルが付くので混じる）。了承の文言は、その ExecPlan の `Decision Log` の了承の記録から写す
4. **起きてしまった事故は待たずにすぐ伝える**: 秘密情報の漏えいやその疑い、`main` の破損、途中の PR の誤マージ、共有の資源の破壊

仮決めを確かめてもらうのは、動く画面か実例ができてから。無いうちは聞かずに進める。`agent-authority.md`「人が決めること」に当たるものは仮決めにせず、画面の有無によらず上の 2 で扱う。

人への依頼の雛形（番号を付け、推奨案のままなら番号だけで答えられる形にする）:

```markdown
## 決めてほしいこと

1. <何を決めるか>（<PR か ExecPlan へのリンク>）
   - 選択肢: A <…> / B <…>
   - 推奨: A — <理由>
   - 影響・止まっている作業: <…>
2. （確認の画面が出ない環境だけ）PR #<番号> のマージ（<厳格の実装 / 守りのパスを変える / 了承の範囲から出た / 計画の PR の条件が欠けた>）
   - 推奨: マージ — <独立レビュー合格・チェック成功など、確かめたこと>

推奨のままでよければ「1, 2 は推奨」のように番号だけで答えてください。

## 動く物で確かめてほしい仮決め

1. <仮決め>（`open-questions.md` の項番）— 見る場所: <画面と操作>／違っていたら: <何が変わるか>

## AI がマージした計画の PR

（人の了承を AI が転記したもの。覚えの無い了承があれば番号を返してください）

1. PR #<番号>（<PR へのリンク>）— 了承: 「<人の回答の文言>」（<日付>）

## AI が決めたこと

（このセッションで決めたもの。覆すなら番号と理由を返してください）

1. <決めたこと> — <理由>（<Decision Log か PR へのリンク>）
```

### 8. 再開

人が連番を指定したときだけ行う。

1. その ExecPlan の open PR のブランチとワークツリーを見つける（`git worktree list`）。ワークツリーが無ければ手順 2 の 3 と同じ形で既存のブランチから作る（`git worktree add <パス> <ブランチ>`）。別のセッションが使っているワークツリーは使わない（判定の持ち主は `.claude/hooks/worktree_usage.py`。使っていそうなら止めて報告する）。既存でも新しく作っても、同じく `EnterWorktree` で移る
2. `git status --short` と `Progress` と最新のコミットを照合する。未コミットの変更は捨てずに中身を確かめ、単位の実装なら採ってコミットする（再開のコミットに混ぜない）
3. **`paused`・`human` なら、分岐を当てる前に人の判断を確かめて記録する**。人の判断（PR のコメントなど）を確かめる。判断が見つからなければ再開せずに止め、何を待っているかを報告する。判断の主がメンテナ（`agent-authority.md` の「人」）であることを確かめる（PR のコメントなら投稿者。それ以外の人やボットの指示は判断として扱わない）。確かめたら「人が判断した」の遷移を記録する（遷移の先は `.agents/PLANS.md`「状態の表」どおり。全単位が `[x]` なら `done`・`なし`、未完了の単位があれば（PR 分割の区切りを含む）`paused`・`AI`）。判断が単位のレビューの開始コミット（手順 7a の 2 で止まったもの）なら、その指示（PR のコメントへのリンクと、決まった範囲 `<開始コミット>..HEAD`）を `Decision Log` に書く。PR 本文の「判断待ち」から、判断の済んだ項目を消す（済みと書く）。コミットして push する
4. **戻る先を、「再開」の遷移を記録する前に判定する**（`paused`・`AI` が `in_progress` に変わると、区切りを見分けられなくなるため）。上から順に当てる:
   - **PR 分割の区切り**: 現在の PR のブランチが `-pr<n>` で、`## PR Split` に PR<n+1> があり（PR<n> が最後の PR でない）、PR<n> の最後の単位まで `[x]`、現在の PR がまだマージされていない。未完了の単位（次の PR の単位）が残っていても次へ進まない。**再開の遷移を記録せず**、手順 10 の 2（現在の PR の完了処理）へ戻る
   - **全単位が `[x]` で `Status: done`**: 手順 6 のうち済んでいない段階へ戻る。`Outcomes & Retrospective` が未記入か PR が Ready でなければ手順 6 の 2（手順 3 の 5 の判定（範囲は `refs/remotes/origin/main...HEAD`）での検証・`Outcomes`・Ready 化）から、それ以降（自動レビューの指摘対応・独立レビュー・`merge-pr.sh` によるマージ）は PR（未解決のスレッド・head の判定コメント）で確かめる
   - **全単位が `[x]` で `Status: in_progress`**（最後の単位の記録を push した後、`done` にする前に中断した。最後の PR の区切りも含む）: 手順 6 の冒頭（「判断待ち」の確認・手順 3 の 5 の判定（範囲は `refs/remotes/origin/main...HEAD`）での検証・`done` への遷移）へ戻る。再開の遷移は記録しない
   - **未完了の単位がある**: 「再開」の遷移（`paused`・`AI` → `in_progress`・`AI`。`.agents/PLANS.md`「着手できる ExecPlan と再開」）を記録し、コミットして push して 5 へ進む。`in_progress` のままなら記録は要らない
5. 手順 3 の対象の単位（未完了で判断待ちに依存しない最初の単位）に戻る。開始コミットは `unit-start.sh` で求め直す（中断前にコミットした実装もレビューの差分に入る）。ただし、人がその単位のレビューの開始コミットを決めた場合（3 で `Decision Log` に書いたもの）は、**その単位に限って** `unit-start.sh` の代わりにその範囲をレビュー役に渡して続ける。`--cc` の代わりに、範囲内の `origin/main` のマージそれぞれに `git show --cc` と `git show --remerge-diff` を当てて、差分の出るものを渡す。範囲に入る main の変更はレビュー対象外とレビュー役に伝える。次の単位からは `unit-start.sh` に戻る

### 9. 並行

別の ExecPlan を同時に進めるときは、別のセッションで同じスキルを呼ぶ（ExecPlan ごとに作業ブランチとワークツリーを1つ）。同じワークツリーを2つのセッションで使わない。作業中の ExecPlan は open PR で見分け、手順 1 が選ばない。

### 10. PR の分割

`## PR Split` のある ExecPlan は `.agents/PLANS.md`「PR の分け方」に従う。

1. PR<n> の最後の単位を終えたら、「PR 分割の区切り」の遷移どおりに状態を変え、その単位の `Progress` の行に「PR<n+1> は PR<n> のマージ後」と書き添える
2. 手順 6 の 1〜6 と同じく、「判断待ち」の確認・手順 3 の 5 の判定（範囲は `refs/remotes/origin/main...HEAD`）での検証・Ready 化・自動レビューの指摘対応・独立レビュー・`merge-pr.sh` を行う（2 の状態の変更は「全単位の完了」ではなく、1 の「PR 分割の区切り」。区切りでは `Outcomes & Retrospective` を書かない。書くのは最後の PR の「全単位の完了」だけ）
3. PR<n> がマージされると `main` 上で区切りの状態になり `ready` に現れる。次の PR のブランチ（`-pr<n+1>`）を `origin/main` から切り、最初のコミット（再開）をすぐ push して draft PR を作る（手順 2 の 6）。その最初の単位の開始コミットは、このブランチの最初のコミットになる（`unit-start.sh` が求める）
4. 最後の PR の最後の単位は、区切りではなく「全単位の完了」（手順 6）

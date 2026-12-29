# 人が了承した範囲の PR は、制限を緩めるものも計画の PR も AI がマージする

Status: done
Autonomy Level: B（実行＋報告）
Scope: `scripts/merge-pr.sh`・`scripts/tests/test-merge-pr.sh`・`.agents/knowledge/agent-authority.md`・`.agents/PLANS.md`・`.agents/skills/execplan-create/SKILL.md`・`.agents/skills/execplan-run/SKILL.md`・`.claude/agents/reviewer.md`・`.agents/plans/plan-017-m2-work-report-confirmation.md`・`.agents/plans/plan-018-m3-skill-sheet-editing.md`・`tests/Feature/UserRoleTest.php`
Excluded: `.agents/scripts/`・`.claude/hooks/`・`.claude/settings.json`・`.claude/rules/`・`.claude/scripts/`・`.github/`・`scripts/verify.sh`・`AGENTS.md`・`CLAUDE.md`・`CODEX.md`・`docs/`・`app/`・`bootstrap/`・`config/`・`routes/`・`database/`・`tests/Support/`
レビュー強度: 厳格 — 自律マージの条件と守りのパスの一覧という、守りの仕組みそのものを変えるため（`.agents/PLANS.md`「レビュー強度」の厳格の2）
Milestone: -
Depends On: 004
Approved: 2026-12-28 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

メンテナが計画を1回了承すれば、その範囲の PR は、マージの確認なしに `main` へ入る。今は、既存の Policy の制限を緩める計画（ExecPlan 017・018）の実装と、重要・厳格の計画の PR に、了承とは別にマージの確認が出る。その画面が開いている間は、並行の作業も止まる。

- **残る確認**: 認証・ロール・認可の仕組みそのもの、守りのパス、了承の範囲から出た PR、ExecPlan に結び付かない重要・厳格の PR。認証の中心のファイルは、ExecPlan に何と書いてあっても止まる（`app/Models/User.php` だけは、パスでなくテストで守る）
- **増える確認**: 了承済みで着手前の重要の計画を、了承を取り直さずに変える PR（誤字の直し、`Next Actor` だけの変更、同じ日に了承し直して日付が変わらないもの）。`app/Providers/`・`bootstrap/`・`app/Http/Middleware/` を変える PR（ディレクトリ単位なので、認証と関係の無い変更も止まる）
- **失うもの**: 計画の PR の人のマージは、了承が本物であることの裏付けだった。無くなった後は、AI が書いた了承の転記が偽りか取り違えなら、計画と実装の両方が人を通らずに `main` へ入る
- **この計画の了承に含まれること**: 017・018 が未完了なら、強度を厳格から重要へ下げる再了承。その ExecPlan を、作業ブランチの外から変える、1回だけの例外になる

## Source Documents

- メンテナの決定（2026-12-28。選択肢への回答「了承した範囲なら AI」）: 厳格でも、計画を人が了承し、変更がその範囲に収まり、独立レビューと CI に合格すれば AI がマージする。計画の PR も了承だけで済む。ログイン・ロールなど認証の仕組みそのものと、守りのパス（規定・フック・CI）は人のマージのまま。この計画の範囲の根拠
- `.agents/knowledge/agent-authority.md`「人が決めること」1・2、「自律マージの条件」6・7・方式・限界: 変える規定。「人が決めること」4 は参照だけで、変えない
- `.agents/PLANS.md`「レビュー強度」「状態の表」「了承の効力」: 強度の項目、計画の PR に当たる遷移、再了承が要る変更
- `scripts/merge-pr.sh`（`PROTECTED_PATHS`・`check_important`・`check_human_needed`）と `scripts/tests/test-merge-pr.sh`: 今の判定と、固定されている拒否の場合
- `.agents/scripts/plans.py`（`plan_view`・`check_header`）: 強度・了承・状態の読み方。重要・厳格の AI の了承は lint の問題になる
- `.claude/hooks/block-destructive.py`: 確認の画面は `--human-instructed` にだけ出るので、変えなくてよい
- コミット f3395ec（重要を分けた変更）: 前の案は、本文の一致や認可のパスまで機械で見て独立レビューと二重になり、収束しなかった。機械で見るものを少なく保つ根拠
- `.agents/learnings/` の「検証を通すために検査を緩めない」「守りの仕組みは変異と崩れた入力でレビューする」: テストとレビューの観点
- ExecPlan 012 の `Outcomes & Retrospective`: 判定を書き写さず同じコードを呼ぶ、注意書きより仕組みで止める
- `docs/requirements.md`・`docs/architecture/open-questions.md`: 要件と業務ルールに触れないことの確認

## Scope Boundary

やること:

- 認証の中心のファイルを、守りのパスの一覧に足す。`User` のロールとパスワードの性質は、守りのパスに置いたテストで固定する
- 計画の PR を、人の了承が書かれていれば AI がマージできるようにする
- レビュー強度の項目を並べ替え、設計書の範囲で既存の制限を緩めることを、厳格から重要へ移す
- ExecPlan 017・018 の強度を、新しい項目に合わせる

やらないこと:

- 新しい強度や、状態行の項目を足すこと。`plans.py` の変更
- 認証・ロールの仕組みと守りのパスの、人のマージの廃止
- ExecPlan に結び付かない重要・厳格の PR の扱い（了承した人が居ないので、人のマージのまま）
- 確認の画面を出すフックの変更
- AI 用の別アカウントや、GitHub の承認を使った了承の証明（`Decision Log`）

## Open Questions Check

影響する項目は無い。業務ルールと画面を変えない。

## Terminology Check

`AGENTS.md` の用語と衝突しない。この計画で使う語は2つ。

- **計画の PR**: 重要か厳格の ExecPlan を作る・了承する・着手前に変える PR。`.agents/PLANS.md`「遷移」の「作成」「了承」「了承済みの内容を変える（着手前）」に当たるもののうち、その PR で了承が新しく書かれたもの
- **認証の中心のパス**: 守りのパスの一覧に足す、認証・ロールの仕組みを持つファイル

## Design Priority

メンテナの決定 → `AGENTS.md` → `.agents/knowledge/agent-authority.md` → `.agents/PLANS.md` → この ExecPlan。人のマージを減らすのはメンテナの決定に当たる場合だけで、迷う入力は人のマージへ倒す。

## Autonomy and Stop Conditions

AI が決めてよいこと: `merge-pr.sh` の関数の分け方、止まる理由の文、テストの場合の作り方、文書の言い回し。

止めて人に渡す条件:

- 決定に無い PR まで AI のマージに変える必要が出た
- 今のテストが拒否している場合を、許可に変えないと進めない
- 認証の中心のパスを、下の `Decision Log` の一覧から変えたくなった（足すと、決定が減らすと決めた確認が残ることがある）
- `User` のロールとパスワードの性質を、`tests/Feature/UserRoleTest.php` の中だけでは確かめられない
- 巡回（`github_patrol.py`）・`AGENTS.md`・`CLAUDE.md` に、厳格や計画の PR は人がマージするという前提が見つかった（2026-12-28 に検索した時点では無い）
- `plans.py`・フック・CI を変える必要が出た
- 検証とレビューのループが3回で収束しない

この計画の PR も実装の PR も、今の規定で人がマージする。実装の途中で、変えた後の規定を先取りして使わない。

## Quality Gates and Review

合否の見方は `execplan-run`。要る検証のグループは `required-groups.sh` が決める。

レビューで見てほしい点:

- 判定を1つずつ壊した変異と、崩れた入力を実際に作り、テストが落ちるか。とくに計画の PR の条件は、1つ外すごとに落ちるテストがあるか。計画の PR と認めたときに外す理由を1つ余分に外す変異（守りのパス・読めない ExecPlan・強度の変更・合格コメントの強度）でも落ちるか
- 計画の PR の判定で、実装のファイルや、古い了承のまま中身を変えた計画を通せないか
- 今のテストの期待を変えたり消したりしていないか
- 規定・仕様・スキル・レビュー役の定義・スクリプトのコメントが、同じ場合に同じ答えを返すか。「`origin/main` の値は人のマージで入った」という、成り立たなくなる説明が残っていないか
- 限界の節が、AI が自分で了承を書ける穴を隠さず書いているか

## Progress

- [x] U1: （2026-12-29 01:23 JST）認証の中心のパスを変える PR が、ExecPlan の書き方によらず人のマージで止まる。検証: `scripts/verify.sh` 全スイート通過（1a223d5、dirty: false）。レビュー: 1回目で合格（1a223d5。修正必須0件・推奨2件。`phpunit.xml` の限界は U2 で規定に書く。`User.php` を壊して `UserRoleTest` が落ちることの確認は U2 の担当に確かめてもらう）
- [x] U2: （2026-12-29 02:54 JST）人の了承が書かれた計画の PR を AI がマージでき、了承の無いもの・計画以外を含むものは止まる。検証: `scripts/verify.sh` 全スイート通過（7203f2a、dirty: false）。レビュー: 2回目で合格（1回目は 0ebd159 で修正必須1件、7203f2a で直した。残った推奨1件は U3 の `reviewer.md` で扱う）
- [x] U3: （2026-12-29 03:11 JST）設計書の範囲で既存の制限を緩める作業が重要になり、作る・進める・レビューする手順が新しい条件で揃う。検証: `scripts/verify.sh` 全スイート通過（a91280d、dirty: false）。レビュー: 2回目で合格（1回目は d953e62 で修正必須1件・推奨1件、a91280d で直した）
- [x] U4: （2026-12-29 03:11 JST）ExecPlan 017・018 に新しい規定が効く。検証: 017・018 はどちらも `done` で、`Plan of Work` のとおり変更なし（`plans.py status --json` と `plans.py lint`）。全スイートは U3 と同じ a91280d。レビュー: U3 のレビューで、変更不要の判断を確かめた

## Surprises & Discoveries

- Observation: ブランチ名だけで結び付き、PR が変えていない計画が、分岐の後に `origin/main` で了承し直されると、その PR の了承と読み違えて、設計書だけの PR が指示なしでマージされた。`Decision Log` の (3)「この PR で新しく書かれている」を、PR がその ExecPlan のファイルを変えていることまで含めて判定する形に狭めた。止める向きだけの変更。
  Evidence: U2 の1回目の独立レビューが写しで再現した（0ebd159）。直しを外すと、足したテストが重要・厳格とも落ちる（7203f2a）。
- Observation: 了承の値を前の日付へ戻す計画の PR は、`Decision Log` (3) のとおり指示なしで通る。機械の条件は足さず、U3 の `reviewer.md` で、`Approved` が前の値に戻る PR を `強度: 厳格` とする観点を入れる。
  Evidence: U2 の2回目の独立レビューが写しで確かめた（7203f2a）。

## Decision Log

- Decision: 「人のマージが残る厳格」と「了承の範囲なら AI がマージする厳格」は、強度の項目の並べ替えで見分ける。設計書に書いてある範囲で既存の Policy・ルートの制限を緩めることだけを、厳格の1から重要の5へ移す。厳格の1の「認証・ロール・認可の仕組みそのもの」は、認可の語も含めて残し、Gate の登録と、複数の Policy が継承する共通の判定（`EngineerDataPolicy` など）を変えることを挙げる。厳格は「人がマージする」の意味のまま残す。
  Rationale: 重要は既に「人が了承し、範囲の中なら AI がマージする」で、決定の求める動きと同じ。`merge-pr.sh` の条件 7、lint の `Scope` の書式、合格コメントの強度がそのまま使え、実装の PR の判定に新しいコードが要らない。移した後の厳格には、認証・ロール・認可の仕組みそのもの・守りの仕組み・設計書に無い見てよい範囲の変更だけが残る。最後のものは、計画で設計書ごと了承されていれば実装の時点では「設計書の範囲」なので、決定と食い違わない。
  Alternatives: 4つ目の強度を足す（重要との違いが無い）。厳格にも条件 7 を当てる（重要との差が消え、新しいファイルに作る認証の仕組みを「人がマージ」と宣言できない）。状態行に「マージする人」を足す（強度と二重になる）。
  Date/Author: 2026-12-28 AI（計画作成時。人の了承で確定）
- Decision: 認証の中心のパスは、別の一覧を作らず、今の守りのパスの一覧に足す。足すのは `app/Http/Middleware/`・`app/Http/Controllers/Auth/`・`app/Http/Requests/LoginRequest.php`・`app/Providers/`・`bootstrap/`・`config/auth.php`・`config/session.php`・`app/Enums/UserRole.php`・`app/Actions/CreateFirstOwner.php`・`app/Console/Commands/CreateOwnerCommand.php`・`tests/Feature/UserRoleTest.php`。`app/Models/User.php` は足さず、守りたい性質（`role` が一括代入の対象に無い、`role` が `UserRole` に変換される、`password` が代入でハッシュになる）を `UserRoleTest` で固定する。
  Rationale: 守りのパスの判定は強度も `Scope` も見ずに人のマージへ倒すので、求める動きと同じ。リネーム元の判定と、規定の一覧との一致のテストも付いてくる。根拠は実際のコード: `bootstrap/app.php` は未ログインの行き先とロールの制限の順序、`AppServiceProvider` は Livewire にかけ直すロールの制限とパスワードの条件、残りはログイン・セッション・ロールの定義と付与を持つ。`User` には業務の関連も足すので、一覧に入れると、`clientContact()` を足す ExecPlan 017 が人のマージに残り、決定に反する。`UserRoleTest` は今あるロール専用のテストで、一括代入と変換は既に見ている。足りないのは、平文を代入したパスワードがハッシュになることだけ（最初のオーナーのテストは、操作が先にハッシュするのでこの変換を見ていない）。守りのパスに置けば、`User` を変える PR がこのファイルのテストを緩めることは止まる。補助のファイルを通じて緩める道は残るので、3つの性質はどれも、`UserFactory` と `ProductionBoot` を使わない確かめ方を持たせる。
  Alternatives: 別の一覧にする（判定・表示・一致のテストが二重になる）。`app/Models/User.php` も一覧に残す（いちばん強いが、関連を1つ足すだけで確認が残る）。テストのファイルを新しく作る（同じ性質のテストが2か所になる）。`EloquentStrictnessTest` を守る（ロールの一括代入も見るが、モデルを足すたびに変わる）。`app/Policies/`・`routes/web.php`・`tests/Support/RouteAccess.php` も足す（画面を足すほぼすべての PR が変えるので、決定が減らしたい確認が全部残る）。`docs/architecture/access-control-and-roles.md` も足す（017 の計画の PR が変えたファイルで、「計画の PR も了承だけで済む」に反する）。
  Date/Author: 2026-12-28 AI（計画作成時。人の了承で確定）
- Decision: 計画の PR は、機械が次をすべて確かめたときだけ AI がマージする。値は PR の head から読む。(1) 変えたファイル（リネーム元を含む）が、ExecPlan のファイルと `docs/architecture/` の中だけ。(2) 結び付く重要・厳格の ExecPlan が、head で lint の問題が無く、`todo` で、`Approved` が日付。(3) その ExecPlan の了承が、この PR で新しく書かれている。`origin/main` に無いか、`origin/main` で `todo`・強度が同じで `Approved` の値が違う（`未` を含む）。(4) PR が触れる ExecPlan のファイルが、どれも head にある。(5) 触れる ExecPlan のファイルが、merge-base から `origin/main` までに変わっていない。(6) 合格コメントの強度が `重要`。(2)・(3) は、結び付く重要・厳格の ExecPlan の全部が満たすこと。`Next Actor` は `AI` でも `human — <理由>`（着手前の人の作業待ち）でもよい。
  Rationale: `origin/main` に了承が無い時点の PR なので、条件 7 は使えない。厳格の計画も同じ扱いにできる。計画の PR は文書しか変えず、その実装の PR は厳格のまま人がマージするため。強度の行は「厳格なら人のマージ」の意味を保ち、計画の PR で了承の記録を確かめられれば `重要`、確かめられなければ `厳格` と書かせる。(5) は、head で了承した計画と、`main` で別に変わった計画が、マージで誰も了承していない1つに混ざるのを防ぐ（`Scope` と `Approved` は離れた行なので衝突しない）。人の作業待ちを許すのは、「状態の表」にある了承の形で、実装は始まらないため。
  Alternatives: `origin/main` で了承済みなら `Approved` が同じでも許す（計画や設計書を書き換えた PR が、古い了承のまま入る）。計画の PR は人のマージのまま（了承の偽りを人が最後に見られるが、決定に反する）。`docs/` 全体を許す（計画に要るのは設計書とロードマップで、広げる理由が無い）。
  Date/Author: 2026-12-28 AI（計画作成時。人の了承で確定）
- Decision: head が `todo` の重要・厳格の ExecPlan に結び付く PR は、上の計画の PR の条件だけで決め、条件 7 を使わない。1つでも欠ければ人のマージにする。`origin/main` にある重要・厳格の ExecPlan が head に無い PR も、人のマージにする（その PR に結び付く ExecPlan に限る。`main` より古いだけのブランチは止めない）。
  Rationale: 今の条件 7 は、変えたファイルが重要の ExecPlan だけなら `Scope` の外と数えない。計画の PR の条件に落ちた PR が条件 7 で拾われると、古い了承のまま `Scope` や受け入れ条件を書き換えた PR が通る。`todo` は着手前なので、実装の PR には当たらない。1つの規則で、`Approved` を戻し忘れた PR、`Next Actor` だけの変更、`main` で `paused` などの計画を `todo` に戻す PR（「状態の表」に無い遷移）が全部止まる。head から消える PR を止めるのは、ExecPlan をやめるのは人が決めることであり、了承済みの計画を別名にして「まだ無い」に見せる形も塞ぐため。
  Alternatives: 条件 7 を残して独立レビューに任せる（重要の戻し忘れが機械で止まらない）。中身の変化を機械で比べる（前に収束しなかった形で、`plans.py` の変更も要る）。増える確認は Purpose のとおりで、受け入れる。
  Date/Author: 2026-12-28 AI（独立レビューの指摘を受けて。人の了承で確定）
- Decision: AI が自分で了承を書いて計画の PR をマージできる穴は、機械では塞がず、限界として規定に書く。代わりに、了承を転記するときは、人の回答の文言・日付・人に見せた内容のコミットを `Decision Log` に残す。了承を聞くときは、要約だけでなく、`レビュー強度`・`Scope`・`Excluded`、新しく見てよくなる範囲、設計書で変える業務ルールを、見せるコミットのファイルから示す。記録は ExecPlan ごとに書き、了承に条件が付いていれば条件も写す。独立レビューは記録を照合する。記録が無いか、見せたコミットが head の祖先でなければ `強度: 厳格` と書く。見せたコミットから head までに、「了承の効力」で再了承が要る変更、`Scope Boundary` の変更、`Decision Log` の業務の決定（「人の了承で確定」と書いたものを含む）の変更、`docs/architecture/` の変更のどれかがあれば `強度: 厳格` と書く。例外は、決定では中身を変えない言い回しと誤字の直しだけ、`Scope Boundary` と設計書では業務ルールも見てよい範囲も変えていないと確かめられた直しだけ。`origin/main` の取り込みで入った変更は数えないが、衝突を解いた箇所は数える。AI がマージした計画の PR は、作業の終わりの報告に了承の文言と一緒に挙げる。
  Rationale: AI は人と同じ GitHub アカウントで書くので、了承のコメントを照合しても、同じ AI がそのコメントを書ける。合格コメントの偽造と同じ限界で、照合を足しても守りは増えない。記録で防げるのは、了承の後に中身が変わる・別の話への返事を了承と取り違えるといった取りこぼし。失うものは Purpose のとおり。認証の中心のパスと守りのパスは、転記が偽りでも人のマージで止まる。
  Alternatives: 了承のコメントを `merge-pr.sh` が照合する（偽れる）。フックの画面で了承を受ける（並行の作業が止まる）。AI 用の別アカウントで PR を作り、人の GitHub の承認を `merge-pr.sh` が読む（穴を本当に閉じられる唯一の案。GitHub の設定と秘密情報が要るので、別の計画にする）。
  Date/Author: 2026-12-28 AI（計画作成時。人の了承で確定）
- Decision: 新しい規定は、この計画の実装の PR が `main` に入った時から、その時点で open な PR も含めて効く。open の計画の PR は、了承の記録を足して独立レビューをやり直す（前の規則の `強度: 重要` の合格コメントは、照合を経ていないのに通るため）。ExecPlan 017・018 は、その時点で完了していなければ、同じ PR で強度を重要に書き換える。この計画の了承が、2つの強度の変更の再了承を兼ねる。
  Rationale: 判定は `origin/main` の `merge-pr.sh` と `origin/main` の強度で行うので、規則だけを変えても、厳格と書かれた2つは人のマージのまま残る。強度を変える PR は人のマージなので、それぞれの作業ブランチで下げると確認が減らない。どちらも設計書の範囲の緩和で、`Scope`・`Excluded` は既に重要の書式を満たす。作業中の ExecPlan をその作業ブランチの外から変えるのは「状態の表」に無い例外で、人の了承の下で、この1回だけ行う。
  Alternatives: 2つは厳格のまま終える（決定が名指しした2つに効かない）。規定に「日付より前の厳格は重要と読む」と書く（読み替えの規則が残り続ける）。
  Date/Author: 2026-12-28 AI（計画作成時。人の了承で確定）
- Decision: 了承した内容とマージされる内容がずれる経路を洗い出し、機械で止めるもの・独立レビューが止めるもの・限界に分けた。機械が止めるものは [U2]、独立レビューが止めるものは [U3]、残りは限界に書いた。
  Rationale: 同じ種類の穴がレビューのたびに1つずつ見つかったので、了承・転記・自動レビューの直し・`main` の取り込み・マージ・着手・実装の PR の順になぞって確かめた。
  Date/Author: 2026-12-28 AI（独立レビューの2回目を受けて）
- Decision: 1つの PR にし、止める側（U1）を先に入れる。
  Rationale: 緩める変更だけが先に `main` へ入る時間を作らない。規定・スクリプト・手順が食い違ったまま `main` に入ることも避けられる。
  Date/Author: 2026-12-28 AI（計画作成時）
- Decision: 着手の了承を転記する。
  Rationale: 2026-12-28 に選択肢で「ExecPlan 020（PR #60。厳格の PR のマージ条件の見直し）を了承する？」と聞き、メンテナが「了承する（推奨）」を選んだ。示した内容: 了承の範囲・独立レビュー・CI を満たせば AI がマージし、設計書の範囲で権限を広げる変更は重要へ移す。認証・ロールの中心と守りのパスは人のマージのまま。失うもの（了承の記録の誤り、`User.php`）。017・018 が未完了なら再了承を兼ねる。直した後にマージの確認を出す。`Scope`・`Excluded` の一覧は示していない。対象は cfc208c と、このコミットに入れたレビューの推奨3件・CodeRabbit の指摘2件の直し。ほかに、017 の完了に合わせて文を3か所直した。
  Date/Author: 2026-12-28 AI（統括役から伝えられた回答を転記）

## Outcomes & Retrospective

人が了承した計画の PR と、設計書の範囲で制限を緩める実装の PR を、AI が人の確認画面なしでマージできる。未了承の計画、認証・ロールの中心のファイル、守りのパスは、人のマージのまま。受け入れ条件は満たした。PR の CI は、この記録の時点では未確認で、マージの前に確かめる。

残ること:

- `main` に入った後の最初の計画の PR が、確認の画面なしで通ったかを、次の作業で確かめて書き足す（U4 で強度を下げた計画は無い）
- 了承の記録が正しいかを機械は確かめられない。AI が了承を取り違えて書けば、計画と、重要の実装の PR の両方が人を通らない。気づく手段は、独立レビューの照合と、終わりの報告の「AI がマージした計画の PR」だけ
- `app/Models/User.php` などパスで守れないものは、`agent-authority.md` の「限界」に書いた
- この規定が入る前の合格コメントは、計画の PR に使わない。open の計画の PR は独立レビューをやり直す。ExecPlan 022 の計画の PR は、了承の記録が PR のコメントにあって計画に無いので、人のマージが要る見込み

学び: 判定をわざと壊してテストが落ちるかを確かめても、確かめる側が思い付かない筋は残った。U2 の抜け道は、別の担当が規定の文と判定を突き合わせて見つけた。

## Context and Orientation

- 新しい重要・厳格の ExecPlan を足す PR が止まることは、テストの `imp-new`（head が `in_progress`）と `strict-new`（未了承）が固定している。どちらも計画の PR の条件を満たさないので、期待は変わらない
- ExecPlan 018 は `EngineerDataPolicy` を `Scope` に挙げるが、変えるのは説明だけで判定は変えない（018 の `Scope Boundary`）。共通の判定を厳格に残しても、018 は重要になる
- 守りのパスの一覧は `agent-authority.md`「人が決めること」2 と `merge-pr.sh` の2か所にあり、一致をテストが見る。`--show-config` を読む巡回は、守りのパスの行を使わない
- `merge-pr.sh` は、作業ツリーの自分が `origin/main` と違うと止まる。この計画が `main` に入ると、それより前に切ったブランチからは実行できない。`origin/main` まで最新にした `main` のワークツリーから実行する
- 017・018 の作業ブランチは、未完了なら、単位の境目で `origin/main` を取り込むまで head が厳格なので、人のマージのまま

変える文書の写し（同じ規則が書かれている場所。ここに無い場所で見つけたら足す）:

| ファイル | 場所 |
|---|---|
| `agent-authority.md` | 「人が決めること」1・2、「自律マージの条件」6・7、方式、限界、「確認後に実行」、「エスカレーション基準」の末尾 |
| `PLANS.md` | 「レビュー強度」の表・項目・理由の段落、「遷移」の了承とマージに触れる行 |
| `execplan-create` | 手順 9・10（計画の PR の出し方と了承） |
| `execplan-run` | 手順 6 の `merge-pr.sh` の段落、手順 7a の人のマージ待ちの PR と報告の雛形 |
| `reviewer.md` | 「見るところ」の重要の項（了承の記録の照合を足す）、「返す形」の強度 |
| `merge-pr.sh` | 冒頭のコメント、守りのパスの一覧、`check_important` と `check_human_needed` の説明 |

## Plan of Work

**U1**: 守りのパスの一覧に認証の中心のパスを足し、規定の「人が決めること」2 に、足した理由（誤りが外から見えにくい）を書く。移動や改名で黙って守りが外れないよう、一覧の全項目が実在することもテストで見張る。`UserRoleTest` には足りない性質を足す。補助の `tests/Support/` は守りのパスに無いので、3つの性質のどれも、補助に頼らない確かめ方を持たせる。

**U2**: `merge-pr.sh` に計画の PR の判定を足す。条件は `Decision Log`。head が `todo` か、head から消えた計画は、計画の PR の条件だけで決める。計画の PR と言い切れるときだけ、厳格・重要に結び付くことによる理由を外す。守りのパス・読めない ExecPlan・強度の変更・合格コメントの強度の理由は外さない。規定の条件 7・方式・限界を同じ単位で直す。

**U3**: `PLANS.md` の強度の項目を並べ替え、`execplan-create`・`execplan-run`・`reviewer.md` を合わせる。了承は、内容と自動レビューの指摘の対応が固まった後に1回だけ聞く。了承を転記してから最後の head で独立レビューを受け、`merge-pr.sh` でマージする。独立レビューは了承の記録を照合し、AI がマージした計画の PR は終わりの報告に挙げる。`PLANS.md`「了承の効力」の「了承した時点の `main` 上の内容」は、計画の PR では「了承の記録にある、見せたコミットの内容」に合わせる。

**U4**: この単位を始める時点の `origin/main` を見る。017・018 のうち完了していないものの強度を重要にし、理由の文を新しい項目に合わせ、再了承の記録を足す。記録は、この計画の了承と、作業ブランチの外から変えた例外の決定を指す。完了していれば触らない。作業ブランチの側の取り込みは、それぞれの `execplan-run` が単位の境目で行う。

## Concrete Steps

なし。

## Validation and Acceptance

`merge-pr.sh` の場合は、すべて `scripts/tests/test-merge-pr.sh` の恒久の場合にする（`gh` は偽物、git は一時リポジトリ）。「止まる」は、指示なしで終了コード 1・マージを呼ばない・理由に下の語を含むこと。人の指示で解除できる判定（人のマージに倒す理由）で止まる場合は、`--human-instructed` なら進むことも確かめる。

- [U1] 認証の中心のパスの各項目について、了承済みの重要の ExecPlan の `Scope` に入れ、合格コメントを `強度: 重要` にした PR が「守りのパスを変える」で止まる
- [U1] ExecPlan に結び付かず、合格コメントが `強度: 標準` の PR でも、`app/Http/Middleware/` に新しいファイルを足すもの、`app/Providers/` のファイルをほかへ移すもの（リネーム元だけが一覧の中）が止まる
- [U1] 了承済みの重要の ExecPlan の `Scope` の中で、`app/Models/` のほかのモデルと `app/Policies/` を変える PR は、今までどおり指示なしでマージされる
- [U1] 了承済みの重要の ExecPlan の `Scope` の中で `app/Models/User.php` を変える PR は、指示なしでマージされる。同じ PR で `tests/Feature/UserRoleTest.php` も変えると止まる
- [U1] `./vendor/bin/sail artisan test tests/Feature/UserRoleTest.php` が通り、`role` が一括代入の対象に無いこと、読み直した `role` が `UserRole` であること、平文を代入した `password` が平文と違う値になり `Hash::check` が通ることを確かめている。3つとも、`UserFactory` と `tests/Support/` を使わないテストがある。今あるテストは消さない
- [U1] 一覧の全項目がリポジトリに実在することをテストが確かめる。実在しない項目を混ぜた一覧を渡すと、その検査は失敗する
- [U2] 正常系: 新しい重要の ExecPlan（`todo`・人の名前の日付・`AI`）と `docs/architecture/` の設計書を足す PR が、合格コメント `強度: 重要` で、指示なしでマージされる。新しい厳格の ExecPlan でも、`origin/main` で未了承の ExecPlan に了承だけを書く PR でも、`Next Actor` が `human — <理由>` の計画でも、同じくマージされる
- [U2] 次の計画の PR は、それぞれ止まる: 未了承／了承者が `AI` で始まる／lint の問題がある／`origin/main` に無い計画で、head が `in_progress`・`paused`・`done`／`origin/main` で `in_progress`・`paused`・`done` の計画を、head で `todo`・新しい日付にした（重要と厳格のそれぞれ）／ExecPlan のファイルが merge-base の後に `origin/main` でも変わっていて、衝突はしない／強度を変えている／了承済みの計画の `Scope`・`Excluded`・止める条件・受け入れ条件のどれかを書き換え、`Approved` が元のまま（重要と厳格のそれぞれ）／了承済みの計画を1文字直し、`docs/architecture/` の設計書も変え、`Approved` が元のまま／`Next Actor` だけを変えた／合格コメントが `強度: 標準`・`強度: 厳格`・強度の行なし
- [U2] 次のファイルを混ぜた計画の PR は、それぞれ止まる: `app/` のファイル（その ExecPlan の `Scope` の中でも）／`docs/requirements.md`／`docs/setup/` のファイル／`app/` から `docs/architecture/` へのリネーム／`docs/architecture` で始まる別の名前のディレクトリ
- [U2] 了承済みの計画と未了承の計画を1つの PR で足すと止まる
- [U2] 合格コメントが `強度: 重要` でも、ExecPlan に結び付かず `docs/architecture/` だけを変える PR と、標準の ExecPlan と `docs/architecture/` を変える PR は、それぞれ止まる
- [U2] `origin/main` で了承済みの重要の ExecPlan を消す PR、別の連番の名前へリネームする PR（新しい名前の側は `todo`・日付で条件を満たす）、消して別名で足す PR は、それぞれ止まる
- [U2] 了承済みで `todo` の ExecPlan の中身を変え、`Approved` を別の日付に書き直した計画の PR は、合格コメント `強度: 重要` で、指示なしでマージされる
- [U2] 厳格の ExecPlan の実装の PR（`origin/main` で了承済み、head が `done`）は、文書だけを変えるものでも止まる
- [U2] 計画の PR でも、チェックの失敗・未解決のスレッド・古い head の合格のどれか1つがあれば、指示の有無によらずマージしない
- [U2] 着手前の `test-merge-pr.sh` にある `human_case`・`expect_stop`・`expect_merge` の行が、1行も消えず、期待も変わっていない（`git diff origin/main...HEAD -- scripts/tests/test-merge-pr.sh` に、それらを消す行が無い）
- [U2] `agent-authority.md` の限界の段落に、了承の転記は機械で確かめられず、偽れば計画と実装の両方が人を通らないことが書いてある
- [U3] `.agents/PLANS.md`「レビュー強度」の重要の項目に既存の Policy・ルートの制限を緩めることがあり、厳格の項目に無い。厳格には、認証・ロール・認可の仕組みそのもの（ログイン、ロールの定義と付け方、Middleware と Gate の登録、複数の Policy が継承する共通の判定）、設計書に無い見てよい範囲の変更、守りの仕組みが残る
- [U3] `grep -rn "人のマージで入った版" .agents/knowledge .agents/PLANS.md .agents/skills .claude/agents scripts/merge-pr.sh` が0件
- [U3] `execplan-create` の重要・厳格の手順に、了承を聞く・了承の記録（文言・日付・見せたコミット）を書く・最後の head の独立レビュー・`merge-pr.sh` がこの順にあり、`grep -c -- --human-instructed .agents/skills/execplan-create/SKILL.md` が0
- [U3] `reviewer.md` の「見るところ」に、計画の PR では、ExecPlan ごとの了承の記録（文言・日付・見せたコミット）が無いか、見せたコミットが head の祖先でなければ `強度: 厳格` と書くこと、`origin/main` の取り込みと衝突の解決の数え方がある。記録を確かめられれば、厳格の計画でも `強度: 重要` と書くことが、「返す形」にもある。次の文: 見せたコミットから head までに、「了承の効力」で再了承が要る変更、`Scope Boundary` の変更、`Decision Log` の業務の決定（「人の了承で確定」と書いたものを含む）の変更、`docs/architecture/` の変更のどれかがあれば `強度: 厳格` と書く。例外は、決定では中身を変えない言い回しと誤字の直しだけ、`Scope Boundary` と設計書では業務ルールも見てよい範囲も変えていないと確かめられた直しだけ
- [U3] `reviewer.md` の重要の項は、Policy・ルートの追加だけでなく、既存の制限の緩和も `origin/main` の設計書どおりかを見る
- [U3] `.agents/PLANS.md`「了承の効力」が、計画の PR では、了承は見せたコミットの内容に対するもので、設計書の変更にも及ぶと書いている
- [U3] `execplan-create` に、了承を聞くときに示すもの（`レビュー強度`・`Scope`・`Excluded`・新しく見てよくなる範囲・設計書で変える業務ルール）が書いてある
- [U3] `agent-authority.md` に、この規定が入る前の合格コメントを計画の PR に使わず、独立レビューをやり直すと書いてある
- [U3] `execplan-run` の報告の雛形に、AI がマージした計画の PR を、PR へのリンクと了承の文言と一緒に並べる欄がある
- [U4] `python3 .agents/scripts/plans.py status --json` で、017・018 の `status` が `done` か、`review_strength` が `重要` になっている。`python3 .agents/scripts/plans.py lint` が通る
- [U4] 017・018 の差分が、強度の行・了承の日付・再了承の記録だけで、`Scope`・`Excluded`・受け入れ条件・止める条件を変えていない。変えたほうの再了承の記録が、ExecPlan 020 の了承と、作業ブランチの外から変えた例外の決定を指している
- [U4] `bash scripts/verify.sh` が全スイートで通る

## Idempotence and Recovery

何度実行してもよい。外部への書き込みは無い。

中断したら、この ExecPlan の作業ブランチで `Progress` と `git log` を照合して続ける。`main` に入る前は今の規定がそのまま効くので、途中で止まっても守りは弱くならない。

`main` に入った後で誤ったマージが見つかったら、U2 と U3 の変更を戻す PR を作る（人のマージ）。同じ PR で、U4 で重要にした 017・018 のうち `origin/main` で `done` でないものを厳格に戻す。残すと、前の `merge-pr.sh` でも条件 7 で AI がマージできる。U1 は止める側なので残してよい。誤ってマージされた PR は `ai-merged` ラベルで探す。

## Artifacts and Notes

残る限界（規定の「限界」に書くもの）:

- 了承の転記の偽り。上の `Decision Log`
- 人に見せた説明とファイルの中身が違う、記録の文言や条件が本物と違う、見せたコミットが偽り、は独立レビューにも分からない
- 規定が入る時点で open の計画の PR に、前の規則の `強度: 重要` の合格が今の head に残っていると、`merge-pr.sh` は照合を経た合格と見分けられない。独立レビューのやり直しは手順で守る
- `docs/architecture/access-control-and-roles.md` は「設計書の範囲」の物差しで、広げると、その後に AI がマージできる範囲も広がる。ExecPlan に結び付かない PR や標準の計画の PR で変えるのを止めるのは、独立レビューの強度の判定だけ。2つの PR が同じ設計書の別の箇所を変えて合わさった結果も、機械は見ない
- 複数の Policy が継承する共通の判定（`app/Policies/EngineerDataPolicy.php` など）は、厳格の項目に残るが、パスでは守られない（018 は `Scope` に持つ）。止めるのは独立レビューだけ
- 着手した後の作業ブランチで ExecPlan の中身を緩める PR は、今と同じく独立レビューが止める。機械は `origin/main` の `Scope` だけを見る
- `app/Models/User.php` の変更を人は見ない。守るのは `UserRoleTest` が固定した性質と、独立レビューだけ。テストに無い性質（隠す属性やメールアドレスの検査など）を弱めても、機械では止まらない。テストの土台の `tests/Pest.php`・`tests/TestCase.php` と、テストの対象を決める `phpunit.xml` にも頼り、どれも守りのパスに無い
- 一覧に無いファイルに作る認証の仕組み（招待の操作など）、`users` テーブルのマイグレーション、`routes/web.php` での認証やロールの制限の外し方は、パスでは見分けられない。独立レビューの強度の判定に頼る。`RouteAccessTest` が効くのは、制限を外したことが、誰が開けるかの表の差分に出るところまで。その変更が妥当かは独立レビューだけが見る

## Interfaces and Dependencies

- 足す依存パッケージは無い
- 合格コメントの書式と、`merge-pr.sh --show-config` の出力の形は変えない

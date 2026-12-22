# Enum の列に DB の CHECK 制約を張り、Enum と制約の食い違いを品質ゲートで止める

Status: done
Autonomy Level: B（実行＋報告）
Scope: `database/migrations/`（新しいファイルの追加だけ）・`tests/Feature/`・`tests/Arch/`・`tests/Support/`・`tests/Fixtures/`・`docs/architecture/data-model.md`（「7.1 Enum を優先する」だけ）
Excluded: `Scope Boundary` の「やらないこと」、既存の migration の書き換え、`app/`（Enum・モデルを含む）、`.claude/`、`.github/`、`scripts/`、`AGENTS.md`、`.agents/`（この ExecPlan の記録を除く）、`config/`、`composer.json`・`package.json` とロックファイル
レビュー強度: 厳格 — 既存の表へ migration で制約を足し、既存のデータが制約に反すると移行が止まるため
Milestone: -
Depends On: 007, 010
Approved: 2026-12-22 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

Enum（PHP の BackedEnum）の値を持つ DB の列に CHECK 制約を張る。アプリを通らない書き込み（`DB::table()`・SQL の直打ち）でも、Enum に無い値を DB が拒否する。Enum と制約が食い違えば Pest の品質ゲートが落ちる。新しい Enum の列は、モデルの `casts()` に Enum を書いた時点でゲートの対象になり、制約を張り忘れると落ちる。

確かめ方は Pest。直接の書き込みが拒否されることと、ゲートが今の状態で通り食い違いで落ちることを、MySQL 8.0 と MariaDB 10.6 の両方（CI の行列）で恒久のテストが確かめる（`Validation and Acceptance`）。

## Source Documents

- `AGENTS.md`「設計原則」（SSOT・DRY・KISS・YAGNI）、「技術スタック」（MySQL 8.0 で開発し MariaDB 10.6 でも CI で確かめる）、「コーディング規約」（Enum を使う）— 設計の優先順と、両方の DB で動かす前提
- `docs/requirements.md`「6. 技術スタック」— DB の版の正本
- `docs/context-loading-guide.md`「3.2 データモデル・マイグレーション」「3.6 開発基盤・品質ゲート」— 読む順
- `docs/architecture/data-model.md`「7.1 Enum を優先する」— 規則を書く場所
- `docs/architecture/hosting-and-operations-constraints.md` — 共用サーバの MySQL・MariaDB で動く機能に限る（トリガーを採らない理由）
- `docs/architecture/open-questions.md` — 影響の確認（`Open Questions Check`）
- `.agents/PLANS.md`「レビュー強度」「書き方の追加ルール」— 厳格の判定、検査は許可リスト、失敗は恒久テストで確かめる
- `.agents/knowledge/agent-authority.md`「人が決めること」— 守りのパスに触れないことの確認
- `tests/Pest.php`・`phpunit.xml`・`.github/workflows/ci.yml` の `pest` ジョブ・`tests/Feature/MigrationRollbackTest.php`・`config/database.php` — テストの置き場所と、両方の DB での確かめ方（`Context and Orientation`）
- 参考実装: メンテナの別の非公開リポジトリの、Enum から CHECK を組み立てる仕組み。採ったのは「Enum の列ごとに名前付きの CHECK」「許容値を Enum と突き合わせる」。採らなかった点は `Decision Log`

## Scope Boundary

やること: `Plan of Work` の U1・U2。

やらないこと:

- 既存の migration の書き換え（適用済みの環境と結果が食い違う）
- Enum の追加と、既存の Enum・モデル・画面の変更（下の点検で、要るものは無かった）
- Enum 以外の CHECK（期間の前後・金額の範囲・MariaDB が json の列に付ける検査など）。要る ExecPlan が、ゲートの許す形を足す
- int の BackedEnum と Enum のコレクションの cast への対応（今は無い。現れたらゲートが落ちて知らせる）
- MySQL の `ENUM` 型・トリガー・SQLite への対応
- `.claude/rules/`・`AGENTS.md` への規則の追加

既存コードの点検の結果（`app/`・`resources/views/`・`routes/`・`database/` を、Enum の値の文字列と `in_array`・`match`・`whereIn` で検索した。2026-12-22）:

- Enum の値の文字列を Enum の外に区分値として書いた箇所は無い。画面の選択肢は `Rule::enum()` と `cases()` から作っている
- Enum 化すべき文字列の列は無い（Enum の3列のほかは自由入力）
- 当事者の組み合わせの絞り込みは `ContractPartyType::engineerParties()` の1か所に集まっている
- 「オーナーとエージェント」の並びは `EngineerDataPolicy`・`routes/web.php`・`App\View\Navigation`・`UserRole::homeRouteName()` にあるが、`access-control-and-roles.md` の別々の規則で別々に変わりうるので、まとめない
- `App\View\ProjectDisplay::stateOptions()` と `App\View\ContractDisplay::partyTypeOptions()` は同じ形だが2か所。3か所目が要る ExecPlan でまとめる

## Open Questions Check

`docs/architecture/open-questions.md` に、Enum の値・DB 制約・区分値に関わる未決事項は無い。どの値を許すかは既存の Enum が決めていて、この ExecPlan は値を変えない。

## Terminology Check

`AGENTS.md`「用語定義」と衝突する語を持ち込まない。新しく使う語は「CHECK 制約」（DB が列の値を検査する制約）と「許容値」（制約が許す値の集合）。

## Design Priority

基本の順（`AGENTS.md` → `docs/requirements.md` → 設計書 → notes → ExecPlan の補足）に従う。例外は無い。

## Autonomy and Stop Conditions

人に確かめずに決めてよいこと: この ExecPlan が名前を挙げていない実装のすべて。ファイル・クラス・関数・テストの名前と置き場所（`Scope` の中で）、CHECK と migration の SQL の書き方、ゲートが制約を読む SQL と比べ方、フィクスチャの作り、`data-model.md`「7.1」の文面。DB ごとの書式や挙動は推測で書かず、U1・U2 で実物を見て合わせ、見たものを `Artifacts and Notes` に残す。着手の時点で `main` に Enum の cast の列が増えていれば、その列も U1 の対象に加える。

止めて人に渡す条件:

- 既存の migration を書き換えないと実現できない
- MySQL 8.0 か MariaDB 10.6 のどちらかで、`Plan of Work`「制約の形」を満たす CHECK を張れない・ゲートが制約を読めない
- 1つの文での制約の張り替え（U1 の (3)）が、どちらかの DB で成り立たない（規則と受け入れ条件が変わる）
- Enum の値を変える・Enum を足す必要が出た（業務ルールに触れる）
- `Scope` の外（`app/`・`scripts/`・`.github/` など）を変える必要が出た
- CI の `pest` の片方の行だけが落ち、3回の修正で収まらない

止めるときは `Status: paused` と `Next Actor: human — <待っている判断>` を書く。

## Quality Gates and Review

単位ごとに `bash .agents/skills/execplan-run/required-groups.sh <開始コミット>..HEAD` が返すグループで `bash scripts/verify.sh` を通す（Laravel のファイルを変えるので `all`。Sail の起動が要る）。ローカルの DB は MySQL 8.0 だけなので、MariaDB 10.6 の合否は PR の CI で見る。完了時に `python3 .agents/scripts/plans.py lint` を通す。

レビュー役に見てほしい観点:

- 直接の書き込みのテストが、別の理由（一意制約・外部キー・NOT NULL）の例外で通っていないか
- ゲートが許可リストか。`Plan of Work` U2 の「食い違いの種類」の外に、黙って通る CHECK や cast が無いか
- ゲートのテストが空振りしないか（モデルを読めない・列が0件で通らないか）
- 新しい migration が `Plan of Work`「制約の形」を守っているか
- `data-model.md`「7.1」の規則が、テストで確かめた挙動と食い違っていないか

## Progress

- [x] U1: （2026-12-22 18:22 JST）今ある Enum の列に CHECK 制約を足す migration と、直接の書き込みが拒否されるテスト。3列に `CAST(<列> AS BINARY) IN (...)` の CHECK を1 migration 1制約で足し、(1)〜(3) のテストを足した。検証: `scripts/verify.sh` 全スイート通過（e41dd7e、dirty: false）、受け入れ条件のテスト 7 passed、PR #45 の CI で `pest (mysql-8.0)`・`pest (mariadb-10.6)` pass。レビュー: 1回目 合格（修正必須0・推奨2。`Artifacts and Notes` への記録をこの記録で入れた、MariaDB の違反の文は未見と明記した）。
- [x] U2: （2026-12-22 19:43 JST）Enum と CHECK 制約の一致を確かめる品質ゲート、migration が `App\` を参照しない検査、`data-model.md`「7.1」の規則。ゲートは期待の制約を同じ接続で使い捨ての表に張らせ、DB が保存した文どうしを、文字列リテラルを外した骨組みの一致と値の多重集合で比べる。検証: `scripts/verify.sh` 全スイート通過（b0aa889、dirty: false）、ゲートと Arch のテスト 48 passed、PR #45 の CI で `pest (mysql-8.0)`・`pest (mariadb-10.6)` pass（b0aa889）。レビュー: 1回目 不合格（修正必須1・推奨2。MariaDB で値の中の引用符を区切りと読み、中身の違う制約が通る。NOT ENFORCED の MariaDB の分岐の空振り）、2回目 合格（修正必須0・推奨0）。

## Surprises & Discoveries

- Observation: 既存の migration の2つ（`users.role` と `projects` の表を作るもの）が、コメントの中で `App\Enums\…` に触れている。既存の migration は書き換えないので、U2 の検査はコメントを対象から外す。
  Evidence: `grep -rn 'App\\' database/migrations`（2026-12-22）。

- Observation: `COLLATE utf8mb4_bin` で比べる形は、MySQL 8.0 と MariaDB 10.6 の両方で末尾に空白の付いた値を通す（PAD SPACE）。バイト単位の規則を満たすのは `CAST(<列> AS BINARY)` の形。
  Evidence: U1 の実装役が両方の DB（MariaDB は一時コンテナの 10.6.28）で挿入を試した（2026-12-22）。

- Observation: MySQL は CHECK の文に接続の文字コードの接頭辞（`_utf8mb4'…'`）と外側の括弧を付けて保存し、MariaDB は付けない。mysql の CLI（接続は latin1）から張ると `_latin1'…'` で保存される。MySQL の `information_schema.CHECK_CONSTRAINTS` には `TABLE_NAME` が無い（MariaDB にはある）。U2 で DB に正規化させて比べるなら、期待の制約もアプリと同じ接続で張る。
  Evidence: U1 の実装役とレビュー役が両方の DB の `SHOW CREATE TABLE` と `CHECK_CONSTRAINTS` を見た（2026-12-22）。

- Observation: `information_schema.CHECK_CONSTRAINTS.CHECK_CLAUSE` の書式は `SHOW CREATE TABLE` と違う。MySQL は引用符の前にバックスラッシュを付ける（`_utf8mb4\'owner\'`）。MariaDB は値の中の引用符を `\'`、バックスラッシュを `\\` で出す。区切りを `\\?'` のように両方受ける形で読むと、MariaDB の `'second\',\'third'` を3つの値と読み違え、中身の違う制約がゲートを通った（U2 のレビュー1回目）。区切りは期待の文から1つに決める。
  Evidence: U2 の実装役とレビュー役が両方の DB（MariaDB は一時コンテナの 10.6.28）の実物を読み、壊れた実装に戻すとテストが落ちることを確かめた（2026-12-22）。

- Observation: MariaDB 10.6 は CHECK 制約名が表ごとに一意（MySQL はスキーマで一意）。`NOT ENFORCED` を構文として受け付けない。`TABLE_CONSTRAINTS` に ENFORCED の列が無い。列に直書きした CHECK と、json の列に自動で付く `json_valid(...)` も CHECK として出る。`migrate:fresh` は `migrations` の表が無いと表を消さないので、ゲートの本体のテストは `db:wipe` の後に `migrate` する。
  Evidence: 同上。

- Observation: U1 の記録の「MariaDB の違反の文は未見」は、CI のログに出ないという意味。実物は U1 の実装役が一時コンテナ（10.6.28）で見た（`Artifacts and Notes` の U1）。
  Evidence: 完了時の独立レビューの推奨（2026-12-22）。

## Decision Log

- Decision: migration には許容値を、その時点の写しとして文字列で直に書く。migration から `App\` を参照しない。
  Rationale: Enum から値を作ると、後で Enum を変えたとき、古い migration を流し直した結果（`migrate:fresh`・新しい環境）が当時と変わる。写しは「その時点の歴史」として許し、今の Enum との食い違いは U2 のゲートで止める。SQL を組み立てる共通の関数も同じ理由で migration から呼ばない。
  Alternatives: (1) migration の中で `cases()` から CHECK を作る（参考実装の方式）。再現性を損なう。(2) MySQL の `ENUM` 型。値の変更が列の型の変更になり、Enum との突き合わせは結局要る。(3) トリガー。共用サーバで作成権限が無いことがある。(4) アプリの検証だけ。直接の書き込みを拒否できない。
  Date/Author: 2026-12-22 AI

- Decision: CHECK は照合順序に頼らずバイト単位で比べる。1つの migration は1つの制約を1つの `ALTER TABLE` 文で変える。
  Rationale: 列の照合順序（`config/database.php` の `utf8mb4_unicode_ci`）で比べると、大文字の表記や末尾に空白の付いた値が通り、Enum の cast で読めない行が入る。DDL は暗黙にコミットされるので、1つの migration に複数の DDL があると途中の失敗で先の分だけが残り、流し直せない。1つの文なら失敗しても何も残らず、直して流し直せる。
  Alternatives: 照合順序のまま比べる（上の理由で採らない）。複数の DDL をまとめて復旧の手順を書く（分ければ手順が要らない）。
  Date/Author: 2026-12-22 AI（PR #43 の Codex の指摘2件）

- Decision: ゲートの対象の列は、モデルの `casts()` にある BackedEnum から求める。列を並べた登録表は持たない。
  Rationale: Enum の列を足す人は必ず cast を書くので、新しい Enum も自動で対象になる。逆向き（cast の無い列の制約）もゲートが落とすので、片方だけ足した状態を通さない。
  Alternatives: Enum ごとに表と列を登録する一覧（参考実装の方式）。cast との二重管理になり、書き忘れを見つけられない。
  Date/Author: 2026-12-22 AI

- Decision: ゲートは「今の Enum から作った期待の制約」と実 DB の CHECK を両方向に突き合わせ、期待に無い CHECK はすべて落とす（許可リスト）。比べ方は、期待の制約を DB に張らせて DB 自身が正規化した文どうしを比べる方式を第一にし、成り立たなければ実物の文の解析にしてよい。
  Rationale: DB が保存する CHECK の文は MySQL と MariaDB で書式が違い、どちらもこの計画の時点で実物を見ていない。DB に正規化させれば、書式を知らずに「値の過不足」と「バイト単位で比べない形」を同じ比較で落とせ、DB の版で書式が変わっても壊れない。同じ式が同じ文になるかは未確認なので、U2 で両方の DB で確かめる。どちらの方式でも受け入れ条件は同じ。
  Alternatives: 2つの DB の書式を解析する処理を先に設計する（前の版）。実物を見ずに書式を書くことになり、計画の誤りの元になった。
  Date/Author: 2026-12-22 AI

- Decision: Enum の値を変えるときの手順を `data-model.md`「7.1」に置く（新旧両方を許す制約に張り替える → 行を移す → 新しい値だけに絞る。段ごとに migration）。張り替えは外すと張るを1つの文に書き、それが両方の DB で通ることを U1 の恒久テストで確かめる。
  Rationale: 先に行を移すと、古い制約が新しい値を拒否する。段ごとに分ければ、済んだ段は記録され、直して流し直せる。張り替えを2つの文に分けると、外した後の失敗で制約の無い状態が残る。1つの文で済むかは未確認なので、文書に書く前にテストで確かめる。成り立たない DB があれば止めて人に渡す。
  Alternatives: 外す → 移す → 張る（どの migration も1つの DDL で済むが、移す間に制約が無い）。1つの文での張り替えが成り立たないときの代わりの候補。
  Date/Author: 2026-12-22 AI（PR #43 の Codex・CodeRabbit の指摘）

- Decision: 規則の文書は `data-model.md`「7.1」だけに置く。`Milestone: -` にし、ロードマップは変えない。
  Rationale: 規則を守らせるのはゲート（失敗の文が「7.1」を指す）で、文書は判断の記録。`.claude/rules/` と `AGENTS.md` は守りのパスで、同じ内容の写しになる。この作業は M1（完了済み）と M2 のどちらの完了条件にも入らない（前例は ExecPlan 012）。
  Date/Author: 2026-12-22 AI

- Decision: 014 を 013（稼働記録）より先に入れる。013 の `Depends On` に 014 を足す（PR #42 の側で）。
  Rationale: 013 が足す Enum の列が、最初から CHECK 付きになる。
  Date/Author: 2026-12-22 yamamoto（AI が転記）

- Decision: 作り直し: 指摘ごとに節を継ぎ足し、ゲートが許す形・migration の規則・Arch の範囲が節ごとに食い違ったので、1か所に定めてそろえた（1回目）。
  Rationale: 独立レビュー1・2回目の指摘への対応。この版でも不合格が続いたので、下の2回目で白紙から書き直した。
  Date/Author: 2026-12-22 AI

- Decision: 作り直し: 独立レビューに4回続けて不合格だったので、白紙から書き直した（2回目）。原因は3つ。(1) 見ていない細部（DB が保存する CHECK の文の書式・関数の形・ファイル名・手打ちのコマンド）を計画に書き、それを節をまたいで写した。(2) 指摘の行だけを直し、全体を読み直さなかった。(3) 設計が DB ごとの書式の解析に頼っていて、細部を書かずに済ませられなかった。変えたこと: 細部は「実物を見て実装が決める」と `Autonomy and Stop Conditions` に1回だけ書く。制約の形と食い違いの種類は `Plan of Work` の1か所に定め、ほかの節はそこを指す。受け入れ条件は `verify.sh` と CI の合否だけにし、手打ちのコマンドとソースの文字列の数え上げをやめた。ゲートの比べ方を DB の正規化に任せる方式にした。単位を3つから2つにした（文書はゲートと同じ単位）。
  Rationale: 4回の指摘（決定が別の節に行き渡らない、`ALTER TABLE` の数え上げが `down` と両立しない、json の例外が許可リストを緩める、`tinker --execute` が出力しない、テストの置き場所が `Scope` の外）は、どれも (1)〜(3) から出ている。設計の判断で前の版から変えたのは、ゲートの比べ方、張り替えを1つの文にしてテストで確かめること、Arch の検査がコメントだけを対象から外すこと（文字列の中の `App\` も落とす）。前の版への了承（2026-12-22 yamamoto）は中身が変わったので引き継がない。
  Date/Author: 2026-12-22 AI

- Decision: 了承の記録。メンテナが 2026-12-22 に会話で、白紙から書き直した版（170d75e）を了承し、AI が 98832b8 で転記した。その版の独立レビュー（Fable）は合格（修正必須 0・推奨 5）。
  Date/Author: 2026-12-22 yamamoto（了承）・AI（記録）

- Decision: 170d75e の独立レビューの推奨5件を、着手のときに取り込む。厳しくする方向だけなので再了承は要らない（`.agents/PLANS.md`「了承の効力」）。(1) 値は集合で比べる: `Plan of Work` U2 と受け入れ条件に既にある。(2) `NOT ENFORCED` の制約を種類 2 に足した。(3) 種類 1〜3 は実 DB の使い捨ての表でも落とすことを U2 の受け入れ条件に足した。(4) 食い違いの文に読んだ制約の文を入れる（MariaDB はローカルに無く、実物は CI のログで見る）。(5) 新しい表でも制約は表を作る migration と別にする（1つの migration は1つの `ALTER TABLE` 文、の規則を新しい表にも当てる。途中の失敗で流し直せなくなるのを防ぐ）。
  Alternatives: (5) で `CREATE TABLE` の中に CHECK を書くのを許す（1つの文で済むが、「制約の形」の規則が表の新旧で分かれる）。
  Date/Author: 2026-12-22 AI

- Decision: 完了の後の自動レビュー（CodeRabbit）の指摘2件を直した。(1) ゲートの値の並べ替えに `SORT_STRING` を指定した（既定の `sort()` は `'1'` と `'01'` を数として同じ順位にし、並びだけが違う正しい制約を種類 2 と誤報する）。(2) `App\` の検査でコメントを空文字でなく空白（改行は元のまま）に置き換えた（`use/**/App\…` が `useApp\…` になって見逃す）。どちらも直す前に落ちるテストを先に足した。あわせて、完了時の独立レビューの推奨で、`Observation` の2項目をこの節から `Surprises & Discoveries` へ移した。
  Date/Author: 2026-12-22 AI

## Outcomes & Retrospective

- 成果: Enum の3列（`users.role`・`projects.status`・`contracts.contract_party_type`）に、バイト単位で比べる CHECK 制約を張った。DB へ直接書いても、Enum に無い値・大文字の表記・末尾に空白の付いた値は拒否される。Enum と制約の食い違いは Pest の品質ゲートが両方向・許可リストで止め、今後 Enum の cast を足した列にも登録なしで効く。migration は値を写しで持ち、`App\` を参照しないことを Arch の検査が守る。規則は `data-model.md`「7.1」。PR は1つ（#45）
- レビュー: 計画の作成で独立レビューに4回不合格になり、白紙から書き直した（`Decision Log` の作り直し2回目）。実装は U1 が1回目、U2 が2回目で合格。修正必須は1件（MariaDB で値の中の引用符を区切りと読み違え、中身の違う制約が通る）
- 学び:
  - 計画に見ていない細部（DB の書式・関数の形・ファイル名・コマンド）を書くと、節をまたいで写した細部が直しのたびに食い違う。細部は「実物を見て実装が決める」と1か所に書き、受け入れ条件は検証の合否にした版は1回で合格した
  - `COLLATE utf8mb4_bin` は PAD SPACE で末尾の空白を通す。バイト単位は `CAST(… AS BINARY)`
  - DB の書式を解析せず、期待の制約を同じ接続で DB に張らせて保存された文どうしを比べると、MySQL と MariaDB の書式の違いを知らずに比べられる。ただしリテラルの区切りは期待の文から1つに決める（両方を受ける形は MariaDB で読み違える）
  - MariaDB はローカルに無いが、`mariadb:10.6` の一時コンテナを Sail のネットワークにつなぐと、push 前に両方の DB で確かめられた（`-u sail` で実行し、root のファイルを作らない）
- 残したこと: MariaDB は json の列に `json_valid(...)` の CHECK を自動で付けるので、json の列を足す変更はゲートの許す形も足す（「7.1」に書いた）。`app/Models/` に抽象クラス・トレイト・下位ディレクトリを置くと、ゲートのテストの件数の突き合わせが落ちる（厳しい側。そのとき直す）。`App\` の検査は文字列の連結で組み立てた参照を見逃す

## Context and Orientation

Tulpa は Laravel 13 のアプリ。開発は Laravel Sail の MySQL 8.0、CI は `pest` ジョブが MySQL 8.0 と MariaDB 10.6 の行列で Feature のテストを回す。SQLite は使わない。

今の Enum は `app/Enums/` の3つで、どれも文字列の BackedEnum。モデルの `casts()` が列に結ぶ。

- `App\Enums\UserRole` → `users.role`（`App\Models\User`）
- `App\Enums\ProjectStatus` → `projects.status`（`App\Models\Project`）
- `App\Enums\ContractPartyType` → `contracts.contract_party_type`（`App\Models\Contract`）

どの列も `string` で、CHECK 制約は無い。アプリの経路は `Rule::enum()` と cast が守るが、`DB::table('users')->update(['role' => 'admin'])` は今は通る。

テストの置き場所（`tests/Pest.php`）: DB に触れるテストは `tests/Feature/`（Laravel を起動する）。`tests/Arch/` は Laravel を起動せず、そこから使う `tests/Support/` の補助も Laravel のファサードを使えない。リポジトリのファイルは `Tests\Support\RepositoryFiles` で読める。違反のフィクスチャは `tests/Fixtures/` に置き、既定の実行には入らない（前例は `tests/Arch/ArchRulesFixtureTest.php`）。

`tests/Feature/MigrationRollbackTest.php` は全 migration を戻して流し直すので、新しい migration の `down` もここで両方の DB で通る。このテストの冒頭のコメントのとおり、DDL を実行するテストは `RefreshDatabase` のトランザクションに頼れない。

CHECK 制約は MySQL 8.0.16 以上と MariaDB 10.2 以上で効き、両方とも `information_schema.CHECK_CONSTRAINTS` に制約を持つ（文書の知識。このリポジトリでは未確認で、U1・U2 のテストが両方の DB で確かめる）。表の列の構成と保存される文の書式は DB で違うので、この計画には書かず、実装で実物を見る。`ADD CONSTRAINT … CHECK` は既存の行も検査し、反する行があれば失敗する。

## Plan of Work

制約の形（U1・U2・「7.1」が共有する唯一の定義）:

- 名前は `<表>_<列>_check`
- 列の値が許容値のどれかとバイト単位で等しいときだけ通す（大文字の表記・末尾に空白の付いた値を拒否する）。NULL は CHECK を通る
- 1つの migration は1つの制約を、1つの `ALTER TABLE` 文で変える（足す・外す・張り替える）。`down` はその逆
- migration は許容値を文字列で直に書き、コメントのほかに `App\` を含まない

U1: `Context and Orientation` の Enum の列ごとに、制約を足す migration を1つずつ足す。SQL の形は、両方の DB で下のテストが通るものを1つ決める。Feature のテストを足す。(1) 列ごとに、`DB::table()` の更新と挿入で、Enum に無い値・Enum の値の大文字の表記・末尾に空白を付けた値が、制約名を文に含む `QueryException` になる。(2) 列ごとに、Enum のすべての値の書き込みが通る。(3) 使い捨ての表で、制約の張り替え（外すと張るを1つの文で）が通り、新しい制約に反する行があって失敗したときは元の制約が残る。

U2: Feature のテストに品質ゲートを足す。`app/Models/` の下のすべてのモデルの `casts()` から文字列の BackedEnum の列を求め、列ごとに今の Enum の値から期待の制約を作り、実 DB の CHECK 制約のすべてと突き合わせる。値は集合として比べる（case の並べ替えだけでは落ちない）。食い違いの種類はここだけに定める。

1. Enum の列に、規約どおりの名前の制約が無い
2. 制約の中身が期待と違う（値が少ない・多い、バイト単位で比べない形、強制されていない制約（MySQL の `NOT ENFORCED`））
3. 期待に無い CHECK 制約がある（Enum の cast の無い列の制約、規約に合わない名前、Enum 以外の CHECK）
4. 対象を決められない cast と Enum（int の BackedEnum、Enum のコレクション、値が英小文字・数字・下線だけでない Enum。値は SQL の文字列にそのまま書ける形に限る）
5. 空振り（モデルを1つも読めない、Enum の列が0件）

食い違いの文には、分かる範囲の表・列・制約名、読んだ制約の文（MariaDB の実物を CI のログで見るため）と「`docs/architecture/data-model.md`「7.1」」を入れる。種類ごとに、食い違いを仕込んだ入力（使い捨ての表かフィクスチャ）でゲートの判定が落とすことを、恒久のテストで確かめる。`tests/Arch/` に、`database/migrations/` のすべてのファイルが、コメントを除いて `App\` を含まないことの検査を足す。違反のフィクスチャ（`use`・完全修飾の名前・文字列の中）で落ち、コメントだけで触れるフィクスチャで通ることを確かめる。

`data-model.md`「7.1」に次の規則を数文で書く: Enum の列は CHECK 制約を持つ。「制約の形」の4点とその理由。Enum の列を足すときは CHECK も足す（新しい表でも、制約は表を作る migration と別の migration で足す）。Enum の値を変えるときは、新旧両方を許す制約に張り替える → 行を移す → 新しい値だけに絞る、の順で、段ごとに migration を分ける。nullable の Enum の列は NULL を許すと意図して選ぶ。食い違いは品質ゲートが止める。

## Concrete Steps

作業ディレクトリは、この ExecPlan の作業ブランチのワークツリーの最上位。

    bash scripts/sail-worktree-init.sh
    ./vendor/bin/sail up -d --wait
    ./vendor/bin/sail artisan migrate:fresh --seed
    # → 新しい migration を含めて終了コード 0
    bash scripts/verify.sh --suite laravel-pest --suite laravel-arch
    # → 2つのスイートが成功
    bash scripts/verify.sh
    # → 全スイートが成功（終了コード 0）
    gh pr checks <この ExecPlan の作業ブランチの PR の番号>
    # → pest (mysql-8.0) と pest (mariadb-10.6) が pass

## Validation and Acceptance

テストの中身は `Plan of Work` の番号で指す。

- [U1] `bash scripts/verify.sh --suite laravel-pest` が終了コード 0 で終わる。U1 で足したテストのファイルを `bash scripts/laravel-run.sh vendor/bin/pest <そのファイル>` で実行すると、U1 の (1)・(2) のテストが U1 の対象の Enum の列のすべてについて、(3) のテストが使い捨ての表について、passed と出る
- [U1] U1 のコミットを push した PR で、`gh pr checks` が `pest (mysql-8.0)` と `pest (mariadb-10.6)` を pass と出す（`MigrationRollbackTest` が新しい migration の `down` を両方の DB で通す）
- [U2] `bash scripts/verify.sh` が終了コード 0 で終わる。ゲートのテストが今の migration と Enum で通る（食い違い0件）
- [U2] 食い違いの種類 1〜5 のそれぞれについて、仕込んだ入力でゲートの判定が食い違いを返し、その文が「7.1」を含むことと、値の並びだけが違う入力では食い違いを返さないことを確かめるテストが passed と出る。種類 1〜3 は、少なくとも1つずつ実 DB の使い捨ての表に張った制約を読ませて落とす（フィクスチャの文字列だけにしない）
- [U2] `bash scripts/verify.sh --suite laravel-arch` が終了コード 0 で終わる。`App\` の検査が今の `database/migrations/` で通り、違反のフィクスチャ3種で落ち、コメントだけのフィクスチャで通ることを確かめるテストが passed と出る
- [U2] `docs/architecture/data-model.md` の「7.1」を読むと、`Plan of Work` U2 の規則がすべて書かれている
- [U2] U2 のコミットを push した PR で、`gh pr checks` が `pest (mysql-8.0)` と `pest (mariadb-10.6)` を pass と出す

## Idempotence and Recovery

migration は制約を足すだけで、`migrate:rollback` で外せ、`migrate:fresh` で何度でも作り直せる。開発用の DB に Enum に無い値の行があると `up` が失敗する。1つの migration は1つの文なので何も残らず、行を直して流し直す。中断したら、この ExecPlan の作業ブランチのワークツリーで `git status` が空なことを確かめ、`Progress` と `git log` を照合し、`execplan-run` の手順で再開する。

## Artifacts and Notes

（U1 で決めた CHECK の SQL の形と、両方の DB の違反の例外の文。U2 で見た、DB が保存する CHECK の文の実物と、採った比べ方）

U1（2026-12-22）:

- 採った形: `ALTER TABLE users ADD CONSTRAINT users_role_check CHECK (CAST(role AS BINARY) IN ('owner', 'agent', 'engineer', 'client_contact'))`。`down` は `ALTER TABLE users DROP CONSTRAINT users_role_check`。張り替えは `ALTER TABLE t DROP CONSTRAINT x, ADD CONSTRAINT x CHECK (...)` の1文で、両方の DB で通り、新しい制約に反する行があると失敗して元の制約が残る
- MySQL 8.0 が保存する文: ``(cast(`role` as char charset binary) in (_utf8mb4'owner',_utf8mb4'agent',_utf8mb4'engineer',_utf8mb4'client_contact'))``（`TABLE_CONSTRAINTS.ENFORCED` は YES）
- MariaDB 10.6.28 が保存する文: ``cast(`role` as char charset binary) in ('owner','agent','engineer','client_contact')``
- 違反の文: MySQL は `SQLSTATE[HY000]: … 3819 Check constraint '<名前>' is violated.`。MariaDB は ``4025 CONSTRAINT `<名前>` failed for `<DB>`.`<表>` ``（実装役が一時コンテナで見た。CI のログには出ない）

U2（2026-12-22）:

- 採った比べ方: 今の Enum の値から期待の式 `CAST(<列> AS BINARY) IN ('v', …)` を作り、アプリと同じ接続で使い捨ての表（制約名 `enum_check_gate_probes_expected_check`）に張らせ、DB が保存した文を読む。実物の文と、文字列リテラルを外した残り（骨組み）の完全一致と、値の多重集合の一致で比べる。リテラルの区切り（`'` か `\'`）は期待の文から決め、外した後の骨組みに引用符・バックスラッシュが残れば不一致
- 制約を読む SQL: `TABLE_CONSTRAINTS`（`CONSTRAINT_TYPE = 'CHECK'`、`TABLE_SCHEMA = database()`）に `CHECK_CONSTRAINTS` を LEFT JOIN。MariaDB は `TABLE_NAME` でも結ぶ。文が取れない行は空の文として不一致
- MySQL 8.0 の `CHECK_CLAUSE`: ``(cast(`role` as char charset binary) in (_utf8mb4\'owner\',_utf8mb4\'agent\',…))``
- MariaDB 10.6.28 の `CHECK_CLAUSE`: ``cast(`role` as char charset binary) in ('owner','agent',…)``

## Interfaces and Dependencies

新しい依存パッケージは足さない。使うのは Laravel の DB の機能と Pest。新しく作るファイル・クラス・関数の名前と形は決めない（`Autonomy and Stop Conditions`）。外から見える約束は、`Plan of Work`「制約の形」の制約名と、ゲートの失敗の文が指す `data-model.md`「7.1」だけ。

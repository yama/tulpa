# Enum の列に DB の CHECK 制約を張り、Enum と制約の食い違いを品質ゲートで止める

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `database/migrations/`（新しいファイルの追加だけ）・`tests/Feature/`・`tests/Arch/`・`tests/Support/`・`tests/Fixtures/`・`docs/architecture/data-model.md`（「7.1 Enum を優先する」だけ）
Excluded: `Scope Boundary` の「やらないこと」、既存の migration の書き換え、`app/`（Enum・モデルを含む）、`.claude/`、`.github/`、`scripts/`、`AGENTS.md`、`.agents/`（この ExecPlan の記録を除く）、`config/`、`composer.json`・`package.json` とロックファイル
レビュー強度: 厳格 — 既存の3つの表（users・projects・contracts）へマイグレーションで制約を足し、既存のデータが制約に反すると移行が止まるため
Milestone: -
Depends On: 007, 010
Approved: 2026-12-22 yamamoto
Next Actor: AI
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

Enum（PHP の BackedEnum）の値を持つ DB の列に CHECK 制約を張り、アプリを通らない書き込み（`DB::table()`・SQL の直打ち）でも、Enum に無い値を DB が拒否する。Enum の値と制約の許容値が食い違えば、Pest の品質ゲートが落ちる。新しい Enum の列も、モデルの `casts()` に Enum を書いた時点でゲートの対象になり、制約を張り忘れると落ちる。

確かめ方: `./vendor/bin/sail artisan migrate:fresh --seed` の後（開発用の4ユーザーができる）、`./vendor/bin/sail artisan tinker` で `DB::table('users')->where('email', 'owner@tulpa.test')->update(['role' => 'admin'])` を実行すると、制約名 `users_role_check` を含む `QueryException` が出る。Enum と制約が食い違ったときにゲートが落ちることは、食い違いのフィクスチャを渡すテストが恒久に確かめる。

## Source Documents

- `AGENTS.md`「設計原則」（SSOT・DRY・KISS・YAGNI、隠蔽の禁止）、「技術スタック」（MySQL 8.0 で開発し MariaDB 10.6 でも CI で確かめる）、「コーディング規約」（Enum を積極的に使う）
- `docs/requirements.md`「6. 技術スタック」（PHP 8.3+・Laravel 13・Pest。DB の版の正本）
- `docs/context-loading-guide.md`「3.2 データモデル・マイグレーション」「3.6 開発基盤・品質ゲート」（読む順）
- `docs/architecture/data-model.md`「7.1 Enum を優先する」（閉じた選択肢は Enum で固定する。規則の置き場所にする）
- `docs/architecture/hosting-and-operations-constraints.md`（共用サーバの MySQL・MariaDB で動くこと。DB 固有の機能はこの2つで動くものに限る）
- `docs/architecture/open-questions.md`（影響の確認。下の `Open Questions Check`）
- `.agents/PLANS.md`「レビュー強度」（既存テーブルのマイグレーションで厳格）、「書き方の追加ルール」（検査は許可リストで、失敗はフィクスチャで恒久に確かめる）
- `.agents/knowledge/agent-authority.md`「人が決めること」（守りのパスに触れないことの確認）
- `tests/Feature/MigrationRollbackTest.php`（全 migration の戻しと再実行。新しい migration の `down` もここで通る）、`tests/Feature/DatabaseServerTest.php`（CI の行列が本当に MySQL 8.0 と MariaDB 10.6 に繋がっていること）、`.github/workflows/ci.yml` の `pest` ジョブ（`db: [mysql-8.0, mariadb-10.6]` の行列。Feature のテストは両方で回る）、`phpunit.xml`（テストの DB は `testing`。SQLite は使っていない）
- 参考にした実装: メンテナの別の非公開リポジトリにある、Enum から CHECK の SQL を組み立てる仕組み。参考にした点は「Enum の列ごとに名前付きの CHECK を張る」「許容値を Enum と突き合わせる」。採らなかった点は下の `Decision Log`（migration が Enum を参照する方式と、列を手で並べる登録表）

## Scope Boundary

この ExecPlan でやること:

- 今ある3つの Enum の列（`users.role`・`projects.status`・`contracts.contract_party_type`）に、新しい migration で CHECK 制約を足す（`down` で外す）
- 直接の書き込み（挿入・更新）で不正な値が拒否されることのテスト
- モデルの `casts()` の Enum と、DB の CHECK 制約の許容値の一致を確かめる品質ゲートのテスト（両方向。許可リスト）
- migration が `App\` の名前空間を参照しないことの検査（Enum やモデルを後で変えても、古い migration の結果が変わらないため）
- Enum の列を足す・Enum の値を変えるときの規則を `docs/architecture/data-model.md`「7.1」に短く書く

やらないこと:

- 既存の migration の書き換え（適用済みの環境と結果が食い違うため）
- 新しい Enum の追加と、既存の Enum・モデル・画面の変更（下の「既存コードの点検の結果」で、要るものは無かった）
- Enum 以外の CHECK（期間の前後・金額の範囲など）。要るときに、その ExecPlan でゲートの許す形を足す
- int の BackedEnum の対応（今は無い。現れたらゲートが落ちて知らせる）
- MySQL の `ENUM` 型への変更、トリガー、SQLite への対応
- `.claude/rules/`・`AGENTS.md` への規則の追加（下の `Decision Log`）

既存コードの点検の結果（この計画を作るときに `app/`・`resources/views/`・`routes/`・`database/` を Enum の値の文字列と `in_array`・`match`・`whereIn` で検索した）:

- Enum の値の文字列（`'owner'`・`'active'`・`'agent_engineer'` など）を Enum の外に書いた箇所は無い（見つかった `'owner'` などは検査のキーやリレーション名で、区分値ではない）。画面の選択肢は `Rule::enum()` と `cases()` から作っている
- Enum 化すべき文字列の区分値の列は無い（文字列の列は名前・メール・住所・所在地などの自由入力だけ）
- 当事者の組み合わせの絞り込みは `ContractPartyType::engineerParties()` の1か所に集まっている（`Contract::visibleToEngineer`・`Engineer::withActive` が使う）
- 「オーナーとエージェント」の並びが `EngineerDataPolicy`（閲覧と編集の2か所）・`routes/web.php`・`App\View\Navigation`・`UserRole::homeRouteName()` にある。どれも `access-control-and-roles.md` の別々の規則（一覧の閲覧・作成と編集・入口・ナビゲーション）で、別々に変わりうるので1つにまとめない。`match` は PHPStan（max）が網羅を検査するので、ロールが増えれば落ちる
- `App\View\ProjectDisplay::stateOptions()` と `App\View\ContractDisplay::partyTypeOptions()` が同じ形（`cases()` から値と表記の配列を作る）。2か所なので今はまとめない。M2 の稼働報告の状態で3か所目が要るとき、その ExecPlan でまとめる

## Open Questions Check

`docs/architecture/open-questions.md` を確認した。Enum の値・DB 制約・区分値に関わる未決事項は無い。業務ルール（どの値を許すか）は既存の Enum と設計書（`access-control-and-roles.md`「2」、`project-contract-lifecycle.md`「3」、`notes/contract-work-record-design.md`「2.3」）で決まっていて、この ExecPlan は値を変えない。

## Terminology Check

`AGENTS.md`「用語定義」と衝突する語を持ち込まない。新しく使う語は「CHECK 制約」（DB が列の値を検査する制約）と「許容値」（制約が許す値の集合）だけで、コードの名前は英語（`check`・`allowed values`）。

## Design Priority

基本の順（`AGENTS.md` → `docs/requirements.md` → 設計書 → notes → ExecPlan の補足）に従う。例外は無い。

## Autonomy and Stop Conditions

人に確かめずに決めてよいこと: ゲートのテストとその補助のクラスの名前・置き場所・作り、CHECK_CLAUSE の解析の書き方、制約名の規約の細部、migration のファイル名の日付、`data-model.md`「7.1」の文面。着手の時点で `main` に Enum の cast の列が増えていれば（ExecPlan 013 など）、その列も U1 の migration と直接の書き込みのテストに加える（受け入れ条件の「3つ」を「Enum の cast のある列すべて」と読む）。

止めて人に渡す条件:

- 既存の migration を書き換えないと実現できない、と分かったとき
- MySQL 8.0 か MariaDB 10.6 のどちらかで CHECK が効かない・`information_schema` から許容値を読めないと分かったとき（方式の作り直しになるため）
- Enum の値を変える・Enum を足す必要が出たとき（業務ルールに触れる）
- `app/`・`.claude/`・`.github/`・`scripts/` を変える必要が出たとき（Scope の外）
- CI の行列（MySQL 8.0・MariaDB 10.6）の片方だけが落ち、3回の修正で収まらないとき

止めるときは `Status: paused` と `Next Actor: human — <待っている判断>` を書く。

## Quality Gates and Review

単位ごとに `bash .agents/skills/execplan-run/required-groups.sh <開始コミット>..HEAD` が返すグループで `bash scripts/verify.sh` を通す（この ExecPlan は Laravel のファイルを変えるので `all`。Sail の起動が要る）。ローカルの DB は MySQL 8.0 だけなので、MariaDB 10.6 の合否は PR の CI の `pest (mariadb-10.6)` で確かめ、単位の完了の前に通っていることを見る。完了時に `python3 .agents/scripts/plans.py lint` を通す。

レビュー役に見てほしい観点:

- migration の SQL が両方の DB で通り、`down` が両方で制約を外すか（`MigrationRollbackTest` が両方の行で通るか）
- ゲートが許可リストになっているか。`Plan of Work` の U2 の「食い違いの種類」をすべて落とし、許す形の外の CHECK を黙って通さないか
- 直接の書き込みのテストが、別の理由（一意制約・外部キー・NOT NULL）の例外で通っていないか（例外の文に制約名が入ることまで見ているか）
- migration が `App\` の名前空間を参照していないか（コメントの言及は許す）
- テストの補助のクラスが Laravel を起動せずに使える形か（Arch のテストから使う部分）

## Progress

- [ ] U1: 3つの Enum の列に CHECK 制約を足す migration と、直接の書き込みが拒否されるテスト
- [ ] U2: Enum と CHECK 制約の一致を確かめる品質ゲートと、migration が Enum を参照しない検査
- [ ] U3: Enum の列の規則を `data-model.md`「7.1」に書き、ゲートの失敗の文からそこを指す

## Surprises & Discoveries

- Observation: 連番 013 は M2 の稼働記録の ExecPlan（PR #42）が使い、012 は GitHub の巡回で `main` に入っている。この ExecPlan は 014 を使う。013 と 014 のどちらを先に入れるかは了承のときに人が決める（決着: 014 が先。`Decision Log`。先に 014 なら、013 が Enum の列を足すときゲートが CHECK を求める。先に 013 なら、014 の U1 の migration に 013 の Enum の列も入れる）。
  Evidence: `git branch -a` と `git worktree list`（2026-12-22）。

## Decision Log

- Decision: migration には許容値の並びを、その時点の写しとして直に書く。migration から `App\Enums` を参照しない。
  Rationale: Enum から値を作ると、後で Enum を変えたとき、古い migration を流し直した結果（`migrate:fresh`・新しい環境の構築）が当時と変わり、途中の migration（値の移し替えなど）が想定と違う制約の上で走る。写しの重複は「その時点の歴史」として許し、今の Enum との食い違いは U2 のゲートで止める。
  Alternatives: (1) migration の中で Enum の `cases()` から CHECK の SQL を作る（参考実装の方式）。再現性を損なうので採らない。(2) MySQL の `ENUM` 型。値の追加・並べ替えが列の型の変更になり、許容値を Enum と突き合わせる手段が CHECK と同じく要るうえ、並び順の意味が付くので採らない。(3) トリガー。共用サーバで作成権限が無いことがあり、検査が見えにくいので採らない。(4) CHECK を張らずアプリの検証（`Rule::enum`・cast）だけにする。依頼の「直接書き込みでも拒否」を満たさないので採らない。
  Date/Author: 2026-12-22 AI

- Decision: CHECK の SQL は migration に `DB::statement()` で直に書き、組み立ての関数を作らない。制約名は `<表>_<列>_check`、削除は `ALTER TABLE <表> DROP CONSTRAINT <制約名>` とする。
  Rationale: Laravel 13 の `Blueprint` は CHECK 制約を持たない（`vendor/laravel/framework/src/Illuminate/Database/Schema/` に該当のメソッドが無いことを確かめた）。値は英小文字・数字・下線だけ（U2 のゲートが Enum の値の形も検査する）なので引用の誤りは起きにくく、誤れば U2 のゲートが落ちる。組み立ての関数を migration から呼ぶと、その関数の変更が古い migration の結果を変え、Enum を参照しない理由と同じ問題が起きる。`DROP CONSTRAINT` は MySQL 8.0.19 以上と MariaDB 10.2 以上で CHECK を外せる（未確認。U1 で CI の両方の行で確かめる）ので、DB ごとに分けない。
  Alternatives: 識別子と値の形を確かめて SQL を返す小さな関数を `app/` か `database/` に置く。列が3つで、ゲートが食い違いを止めるので、今は作らない（KISS）。migration が増えて写し間違いが続けば、その時に作る。
  Date/Author: 2026-12-22 AI

- Decision: ゲートの対象の列は、`app/Models/` の各モデルの `casts()` にある BackedEnum から求める。列を並べた登録表は持たない。
  Rationale: Enum の列を足す人は必ず cast を書くので、cast を正本にすれば新しい Enum も自動で対象になり、登録の書き忘れが起きない。逆方向（Enum の cast の無い列の制約）もゲートが落とすので、片方だけ足した状態を通さない。
  Alternatives: Enum ごとに表と列を登録する一覧（参考実装の方式）。cast と一覧の二重管理になり、一覧の書き忘れはゲートで見つけられないので採らない。
  Date/Author: 2026-12-22 AI

- Decision: 規則の文書は `docs/architecture/data-model.md`「7.1」に置き、`.claude/rules/` と `AGENTS.md` には足さない。
  Rationale: 規則を守らせるのは U2 のゲート（落ちたときの文が手順と文書を指す）で、文書は設計の判断の記録。`.claude/rules/` は Claude 専用で、Codex は読まない。`AGENTS.md` は毎回読まれるので、特定の作業の手順は置かない（`CLAUDE.md`「このファイルに書くもの」）。どちらも守りのパスで、写しを増やす。
  Alternatives: `.claude/rules/database.md`（`paths: database/migrations/**`）。migration を開いたときに読まれる利点はあるが、ゲートの失敗の文で同じ情報が届くので、写しを増やさない。
  Date/Author: 2026-12-22 AI

- Decision: `Milestone: -` にし、ロードマップは変えない。
  Rationale: M1 の完了条件・M2 の作業項目のどちらにも無い品質ゲートの作業で（M1 の作業項目の「MVP 対象の Enum と基本制約を実装する」に近いが、M1 は完了済みなので集計を戻さない）、M2 の Enum（稼働報告の状態など）が使う前提だが、M2 の完了条件には入らない。どのマイルストーンにも属さない ExecPlan は `-`（`.agents/PLANS.md`「冒頭の状態行」。前例は ExecPlan 012）。ロードマップの分割案に概要が無いので、消す行も無い。
  Alternatives: `M2`（M2 の前提として最初に置く）。M2 の進捗の集計に品質ゲートの作業が混ざるので採らない。
  Date/Author: 2026-12-22 AI
- Decision: 014 を 013（稼働記録の作業開始・作業終了）より先に入れる。013 の `Depends On` に 014 を足す（PR #42 の側で足す）
  Rationale: 013 が足す Enum の列が、最初から CHECK 付きになる（2026-12-22 メンテナ決定。了承と同時）
  Date/Author: 2026-12-22 / yamamoto（AI が転記）
- Decision: CHECK は照合順序に頼らずバイト単位で比べる形にし、migration は列ごとに1つ（1つの `ALTER TABLE`）に分ける（PR #43 の Codex の指摘2件）
  Rationale: 列の照合順序（`utf8mb4_unicode_ci`）で比べると、大文字の表記や末尾の空白の付いた値も通り、Enum の cast で読めない行が入る。値の集合だけを突き合わせると気づけないので、今の3列は受け入れ条件で直接の書き込みを確かめ、今後の列は U2 のゲートが「バイト単位で比べない形の CHECK」を食い違いとして止める。DDL は暗黙にコミットされるので、1つの migration で3つの表を変えると途中の失敗で先の制約だけが残り、流し直しが名前の重複で失敗する。1つの `ALTER TABLE` は失敗すれば何も変えないので、列ごとに分ければ直して流し直すだけで済む
  Alternatives: 照合順序のまま比べる（上の理由で採らない）。1つの migration のまま、途中まで足した制約を外す復旧の手順を書く（手順が増え、分けるだけで要らなくなる）
  Date/Author: 2026-12-22 / AI（了承の後の指摘で変えたので `Approved` を `未` に戻し、同じ日に yamamoto が直した内容で了承し直した）
- Decision: 作り直し: 指摘ごとに節を継ぎ足した結果、ゲートが許す CHECK の形・列ごとの migration の規則・Arch の範囲が節ごとに食い違った（受け入れ条件の `ALTER TABLE` の数が `down` と両立しない、json の CHECK を黙って通す例外が許可リストを緩める、`App\Enums` と `App\` が混在）。食い違いの種類を U2 の1か所に定めて受け入れ条件からそこを指し、migration は「1ファイル1制約（`up` で足し `down` で外す）」と数え方を `ADD CONSTRAINT`・`DROP CONSTRAINT` に分け、Arch の範囲は `App\` にそろえた。json の例外は消し、了承済みの許可リスト（Enum 以外の CHECK は要るときにその ExecPlan で許す形を足す）に戻した
  Rationale: 独立レビュー1回目の修正必須（今後の Enum の列でもバイト単位で比べない CHECK をゲートが止める、列ごとの migration の記述をそろえる）と推奨（空振りの防止、Arch の範囲、Milestone の理由、013 の順序）、2回目の修正必須（lint の直しの数、`ALTER TABLE` の数え方、json の例外）を原因で分けて一度に直した。どれも受け入れ条件を了承済みより厳しくするか同じにする直しで、緩めるものは無い
  Date/Author: 2026-12-22 / AI（了承し直しは求めない）

## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

Tulpa は Laravel 13 のアプリで、開発は Laravel Sail（Docker）の MySQL 8.0、CI は MySQL 8.0 と MariaDB 10.6 の行列で Pest を回す（`.github/workflows/ci.yml` の `pest`）。テストの DB は `testing`（`phpunit.xml`）。SQLite は使っていない。

今の Enum は `app/Enums/` の3つで、どれも文字列の BackedEnum。

- `App\Enums\UserRole`（`owner`・`agent`・`engineer`・`client_contact`）→ `users.role`。`App\Models\User::casts()` が cast する。列は `database/migrations/2026_12_19_000000_add_role_to_users_table.php` が足した `string`
- `App\Enums\ProjectStatus`（`before_start`・`active`・`ended`）→ `projects.status`。`App\Models\Project::casts()`。列は `2026_12_21_000005_create_projects_table.php`
- `App\Enums\ContractPartyType`（`agent_client`・`agent_engineer`・`client_engineer_direct`）→ `contracts.contract_party_type`。`App\Models\Contract::casts()`。列は `2026_12_21_000006_create_contracts_table.php`

どの列にも CHECK 制約は無く、`DB::table('users')->update(['role' => 'admin'])` は今は通る。アプリの経路は `Rule::enum()` と cast が守っている。

CHECK 制約の前提（MySQL 8.0.16 以上と MariaDB 10.2 以上で効く。CI の MySQL は `mysql:8.0` の最新、MariaDB は `mariadb:10.6`）:

- MariaDB 10.6 は `json` の列に `json_valid` の CHECK を自動で付け、`CHECK_CONSTRAINTS` に出るはず（記憶による。未確認）。今の `main` に `json()` の列は無いので、この ExecPlan では扱わない。json の列を足す ExecPlan で、Enum 以外の CHECK と同じく、ゲートが許す形として足す（`Scope Boundary`）
- 制約は `information_schema.CHECK_CONSTRAINTS`（列 `CONSTRAINT_SCHEMA`・`CONSTRAINT_NAME`・`CHECK_CLAUSE`）にある。MariaDB はこの表に `TABLE_NAME` を持ち、MySQL は持たない（MySQL は `information_schema.TABLE_CONSTRAINTS` の `CONSTRAINT_TYPE = 'CHECK'` と結んで表を知る）。MySQL の制約名はスキーマで一意、MariaDB は表ごと（未確認。U2 で両方の行で確かめて結合の条件を決める）
- `CHECK_CLAUSE` の書式が2つで違う。MySQL は文字集合の接頭辞が付いた形（例: ``(`role` in (_utf8mb4'owner',_utf8mb4'agent'))``）、MariaDB は付かない形（例: ``(`role` in ('owner','agent'))``）。どちらも見た例からの推測で未確認で、しかも列をそのまま比べる直す前の形。バイト単位で比べる形では別の書式になる（例: MySQL は `cast(... as char charset binary)` に正規化しうる）。U1 で両方の実物を `Artifacts and Notes` に残し、U2 の解析はその実物をフィクスチャにする
- 違反の例外は、MySQL がエラー 3819（`Check constraint '<名前>' is violated.`）、MariaDB がエラー 4025（``CONSTRAINT `<名前>` failed for ...``）（未確認）。どちらも文に制約名が入るので、テストは制約名で見分ける
- `ALTER TABLE ... ADD CONSTRAINT ... CHECK` は既存の行も検査し、反する行があれば migration が失敗する（開発用の DB に不正な値があれば、直してから流す。今のアプリの経路では入らない）

関連するテスト: `tests/Feature/MigrationRollbackTest.php` は全 migration を `migrate:reset` で戻して流し直すので、新しい migration の `down` もここで両方の DB で通る。`tests/Support/RepositoryFiles.php` は Laravel を起動せずにリポジトリのファイルを読む補助（Arch のテストから使える）。Arch のテスト（`tests/Arch/`）は Laravel を起動しない（`tests/Pest.php`）。DB に触れるテストは `tests/Feature/` に置く。

## Plan of Work

U1: `database/migrations/` に、今日の日付で、列ごとに1つずつ migration を足す（3つ。1つの migration は1つの制約だけを扱う。`up` はその制約を足す `ALTER TABLE` を1つ、`down` はその制約を外す `ALTER TABLE` を1つ持つ）。`up` は `ALTER TABLE <表> ADD CONSTRAINT <表>_<列>_check CHECK (<バイト単位で比べる形の列> IN (<値の並び>))` を `DB::statement()` で実行する。比べ方は照合順序に頼らない（列の照合順序 `utf8mb4_unicode_ci` のままだと `'OWNER'` や末尾に空白の付いた値も通る）。例: `CAST(<列> AS BINARY)`。両方の DB で効く形を U1 で確かめて決める。値の並びは今の Enum の `cases()` の順に、文字列で直に書く（`App\Enums` を参照しない）。`down` は `ALTER TABLE <表> DROP CONSTRAINT <名前>` でその制約を外す。テストは `tests/Feature/EnumCheckConstraintTest.php`（名前は実装で決めてよい）に、3つの列それぞれについて、ファクトリで作った正しい行を `DB::table()` で不正な値（例: `invalid`）に更新すると制約名を含む `QueryException` になること、不正な値で `DB::table()->insert()` すると同じく制約名を含む例外になること（挿入する行は不正な列のほかは正しく、一意・外部キーに反しないこと）、正しい値の挿入は通ることを書く。両方の DB の `CHECK_CLAUSE` の実物を取り、`Artifacts and Notes` に残す（MariaDB の分は `mariadb:10.6` のコンテナをローカルで一時に起動し、この migration を流して取る。取ったらコンテナを消す）。

U2: `tests/Support/` に、Laravel を起動しない補助のクラス（例: `EnumCheckConstraints`）を置き、次の純粋な関数を持たせる。(1) `CHECK_CLAUSE` の文字列を解析し、「バイト単位で比べる形の `IN`（U1 で取った MySQL と MariaDB の2つの実物の書式）で、列名と値の集合が取れた」「列をそのまま比べる形の `IN`（バイト単位で比べない）」「どちらでもない（解析できない）」を区別して返す。(2) 期待（モデルの cast から求めた、表・列ごとの Enum の値の集合）と実際（DB の制約）を突き合わせ、食い違いの一覧を文で返す。食い違いの種類はここだけに定める: 制約の無い Enum の列、制約の値が Enum より少ない・多い、バイト単位で比べない形、解析できない CHECK（Enum の列のものに限らず、すべての CHECK）、命名の規約（`<表>_<列>_check`）に合わない制約、Enum の cast の無い列の制約、値が `^[a-z][a-z0-9_]*$` に合わない Enum、int の BackedEnum の cast、解釈できない Enum の cast の形（`AsEnumCollection` など）。Feature のテストで、実 DB の `information_schema` から制約を読み、`app/Models/` の下（下位のディレクトリを含む）の全モデルの `casts()` から BackedEnum の列を求めて突き合わせ、食い違いが0件であることを確かめる。空振りを防ぐため、`app/Models/` の下の全モデルを読めたことと、見つけた Enum の列が1件以上であることも確かめる。食い違いの各種類は、補助のクラスへフィクスチャ（U1 で取った2つの書式の実物と、その変形）を渡すテストで恒久に確かめる。Arch のテスト（`tests/Arch/`）に、`database/migrations/` の各ファイルのコード（コメントと文字列を除く。PHP のトークンで見る）が `App\` の名前空間を参照しないことの検査を足し（`App\Enums` だけを止めると、モデルなどを経た間接の参照が通る）、違反のフィクスチャ（`tests/Fixtures/` に置く）で落ちることも確かめる。

U3: `docs/architecture/data-model.md`「7.1 Enum を優先する」に、Enum の列は CHECK 制約を持つこと、制約名の規約、Enum の列を足すときは同じ migration で CHECK を張ること、Enum の値を変えるときは新しい migration で DROP と ADD をすること。CHECK はバイト単位で比べる形にすること（照合順序のままだと大文字や末尾の空白が通る）。NULL は CHECK を通るので、nullable の Enum の列は NULL を許すことを意図して選ぶこと。既存の値を移し替えるときは、(1) 新旧両方の値を許す制約に張り替える、(2) 行を移す、(3) 新しい値だけの制約に絞る、の順にし、段ごとに migration を分ける（途中で失敗しても、済んだ段は記録され、直して流し直せる）、migration は Enum を参照せず値を写すこととその理由を、数文で書く。U2 のゲートの食い違いの文の末尾に「`docs/architecture/data-model.md`「7.1」」を付け、テストで確かめる。

## Concrete Steps

作業ディレクトリはこの ExecPlan の作業ブランチのワークツリーの最上位。

    bash scripts/sail-worktree-init.sh
    ./vendor/bin/sail up -d --wait
    ./vendor/bin/sail artisan migrate:fresh
    # → 新しい migration が DONE で終わる
    ./vendor/bin/sail artisan tinker --execute="echo json_encode(DB::select(\"select CONSTRAINT_NAME, CHECK_CLAUSE from information_schema.CHECK_CONSTRAINTS where CONSTRAINT_SCHEMA = database() order by CONSTRAINT_NAME\"));"
    # → 制約名が contracts_contract_party_type_check・projects_status_check・users_role_check の3件の JSON（--execute は戻り値を出さないので echo する）
    bash scripts/verify.sh

## Validation and Acceptance

- [U1] ./vendor/bin/sail artisan migrate:fresh が終了コード 0 で終わり、`Concrete Steps` の tinker のコマンドが、制約名が users_role_check・projects_status_check・contracts_contract_party_type_check の3件の JSON を出力する
- [U1] ./vendor/bin/sail pest --filter=EnumCheckConstraint（U1 で足したテスト）が通る。3つの列それぞれで、DB::table() による不正な値（Enum に無い値、Enum の値の大文字の表記、末尾に空白の付いた値）の更新と挿入が、制約名を文に含む QueryException になり、正しい値の挿入は通る
- [U1] CHECK を足す migration が3ファイルあり、`grep -c 'ADD CONSTRAINT' database/migrations/*_check.php` と `grep -c 'DROP CONSTRAINT' database/migrations/*_check.php` がどのファイルも 1 を出す（`grep -c` は行を数えるので、コメントにこの語を書かない）
- [U1] tests/Feature/MigrationRollbackTest.php が通る（新しい migration の down が制約を外し、migrate:reset と migrate が通る）
- [U1] PR の CI の pest (mysql-8.0) と pest (mariadb-10.6) が両方とも成功する
- [U2] ./vendor/bin/sail pest tests/Feature/EnumCheckConstraintGateTest.php（名前は実装で決めてよい）が、今の main の3つの Enum と3つの制約で通る（食い違い0件。見つけた Enum の列は、今の `main` では3件）
- [U2] 補助のクラスのテストが通る。MySQL と MariaDB の CHECK_CLAUSE の実物から同じ列名と値の集合を得ることと、`Plan of Work` の U2 の「食い違いの種類」のそれぞれを、フィクスチャで食い違いとして返すことを確かめる（どの種類にもフィクスチャが1つ以上ある）
- [U2] Arch のテストが、今の database/migrations/ で通り、App\Enums を use する migration、App\Enums\UserRole::Owner を書いた migration、App\Models の何かを参照する migration のフィクスチャで落ちる（コメントだけで言及するフィクスチャは通る）
- [U2] bash scripts/verify.sh が終了コード 0 で終わり、PR の CI の pest の両方の行が成功する
- [U3] docs/architecture/data-model.md の「7.1」に、制約名の規約・バイト単位で比べる形・列を足すとき・値を変えるとき（新旧両方を許す → 移す → 絞る）・migration が Enum を参照しない理由が書かれている
- [U3] ゲートの食い違いの文が「data-model.md」と「7.1」を含むことを、補助のクラスのテストが確かめて通る

## Idempotence and Recovery

migration は制約を足すだけで、`migrate:rollback` で外せる。`migrate:fresh` で何度でも作り直せる。開発用の DB に Enum に無い値の行があると `up` が失敗するので、その行を直してから流し直す（失敗した `ALTER TABLE` は何も変えない）。中断したら、この ExecPlan の作業ブランチのワークツリーで `git status` が空なことと、`Progress` と `git log` を照合し、`execplan-run` の手順で再開する。

## Artifacts and Notes

（U1 で、MySQL 8.0 と MariaDB 10.6 の `CHECK_CLAUSE` の実物と、違反の例外の文を残す）

## Interfaces and Dependencies

新しい依存パッケージは足さない。使うのは Laravel の `DB` ファサード・`Illuminate\Database\QueryException`・Pest。

    database/migrations/<日付>_add_users_role_check.php  … 無名クラスの migration（up で制約を1つ足し、down でそれを外す）
    database/migrations/<日付>_add_projects_status_check.php  … 同上
    database/migrations/<日付>_add_contracts_contract_party_type_check.php  … 同上
    tests/Support/EnumCheckConstraints.php（名前は実装で決めてよい）  … Laravel を起動しない純粋な関数
        parse(string $checkClause)  … 取れた（列名・値の集合）／バイト単位で比べない形／解析できない、を区別して返す（形は実装で決めてよい）
        problems(期待, 実際): list<string>  … U2 の「食い違いの種類」の文の一覧
    tests/Feature/EnumCheckConstraintTest.php  … 直接の書き込み（U1）
    tests/Feature/EnumCheckConstraintGateTest.php  … 実 DB でのゲート（U2）
    tests/Unit/EnumCheckConstraintsTest.php（置き場所は tests/Pest.php の約束に合わせてよい）  … 補助のクラスのフィクスチャのテスト（U2・U3）
    tests/Arch/ の検査  … migration が App\ の名前空間を参照しない

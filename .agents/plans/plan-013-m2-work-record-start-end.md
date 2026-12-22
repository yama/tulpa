# エンジニアがホームから作業開始・作業終了を記録できるようにする（稼働記録の土台）

Status: todo
Autonomy Level: B（実行＋報告）
Scope: `app/Actions/`・`app/Exceptions/`・`app/Http/`・`app/Models/`（`WorkRecord` の新設と、`Contract`・`Engineer` への関連・問い合わせのメソッドの追加だけ）・`app/Policies/`・`app/View/`・`resources/views/`・`public/build`・`routes/web.php`・`database/migrations/`（`work_records` の新設だけ）・`database/factories/`・`lang/`・`tests/`
Excluded: `Scope Boundary` の「やらないこと」、既存のテーブルを変えるマイグレーション、`docs/` と `AGENTS.md`、`.agents/`（この ExecPlan の記録を除く）、`.claude/`、`.github/`、`scripts/`、`config/`、`bootstrap/`、`database/seeders/`、`composer.json`・`package.json` とロックファイル
レビュー強度: 厳格 — ロールと持ち主（本人の契約）で制限するルートを足し、精算と支払いの基礎になる稼働時間を記録するため
Milestone: M2
Depends On: 010, 011, 014
Approved: 2026-12-22 yamamoto
Next Actor: AI
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

エンジニアがスマホでホームを開き、「作業開始」「作業終了」を押すと、作業開始から作業終了までの1区間が今日（日本時間）の稼働記録として契約に紐付いて保存される。同じ日に何度でも区間を足せ、日の合計は区間の和。稼働中の契約が1件なら選ばずに記録し、2件以上なら契約を選ぶ画面を出す。今日の区間と合計は、契約の件数によらずホームに契約ごとに出る。時刻は精算の明細であって作業する時間帯の指定ではない、と画面に書く。M2 の後続（手動入力・月次報告・確認）は、この記録の上に作る。

確かめ方: `./vendor/bin/sail artisan migrate:fresh --seed` の後、開発用のエンジニアでログインし、ホームで「作業開始」→「作業終了」を押すと、両方の時刻がホームに出る。ブラウザテスト（U5）が同じ流れを狭い画面で通す。

## Source Documents

- `AGENTS.md`（設計原則、隠蔽の禁止、用語）、`docs/context-loading-guide.md`「3.1」「3.2」「3.3」
- `docs/requirements.md`「4.1.1」「4.1.2」（スマホからの即時記録、案件が1つなら選択を省く、オンライン前提）、「4.8.1」（契約期間外は記録できない）、「5.2.1」（ホームの作業開始・終了ボタン）
- `docs/architecture/workflows/work-record-and-report-design.md`「2」「3.1」〜「3.5」（区間ごとの記録・分の切り捨て・同時の作業中の拒否、選択の省略、通信失敗の明示、日跨ぎは対象外、画面の文言）、「4」（新規作成は `WorkRecord` だけ。ボタンでの区間の追加は修正に当たらない）、「8.1」「8.2」（用語、削除しない）
- `docs/notes/contract-work-record-design.md`「2.5」（稼働記録はエンジニアが当事者の契約を参照）、「3.2」「3.3」（新規作成では履歴を作らない）、「4.2」（Observer を使わない）
- `docs/architecture/data-model.md`「3.3」「4.1」（`WorkRecord` は1区間1件で `Contract` に紐付く）
- `docs/architecture/access-control-and-roles.md`「3.3」「4」（`WorkRecord` はエンジニア本人だけが作る）、「6.4」（403 と 404）、「3」冒頭（本人用の画面はエンジニアだけ）
- `docs/architecture/workflows/project-contract-lifecycle.md`「4.3」（稼働中と今日の定義）、「6.1」〜「6.3」（契約期間の外は記録しない）
- `docs/architecture/ui-and-screen-design.md`「2」「3.1」「4.1」「5.1」、`docs/architecture/hosting-and-operations-constraints.md`「2.2.1」（通信を増やさない）
- `docs/notes/legal-guardrails-for-outsourcing.md`「3.2」「4.2」（雇用管理の警告に寄せない、督促しない）
- `docs/architecture/open-questions.md`「7.15」（この計画で要る4点の決定）、「4.4」（時刻をどこまで記録するかの見直し。将来送り）
- `docs/architecture/mvp-implementation-roadmap.md`「4.2」（M2 の範囲と分割案。013 の概要は、この計画に移して消した）
- ExecPlan 010・011 の `Decision Log` と `Outcomes & Retrospective`（操作とロックの約束、Policy の形、画面の部品と検査、時間帯）

## Scope Boundary

やることは `Plan of Work` のとおり。分割案 2（手動入力・編集・修正履歴）との境界: この計画は「ボタンで今日の区間を足し、作業中の区間に終了時刻を入れる」までで、記録済みの時刻・日付・契約を人が書き換える操作は作らない。だから `WorkRecordRevision` も作らない（新規作成は履歴を作らない。`contract-work-record-design.md` 3.3）。

やらないこと:

- 手動入力（過去の日・記録漏れ）、記録の編集、修正履歴（`work_record_revisions`）、稼働の画面（`engineer.work-records.index` は `placeholder` のまま）（分割案 2）
- 前日の作業終了の押し忘れの補完（日跨ぎは対象外。日付が変わった後の前日の作業中の区間はボタンで閉じない。`open-questions.md` 7.15。分割案 2 へ引き継ぐ）
- 未記録・押し忘れの催促や、遅刻・残業を思わせる警告（`work-record-and-report-design.md` 3.5）
- ホームの稼働状況カード（今月の累計・月末見込み）、差戻しの表示、月次稼働報告（分割案 3・4。ロードマップに引き継ぎを書いた）
- エージェント・オーナー・クライアント担当者に稼働記録を見せる画面（分割案 3〜4）
- 契約の操作（途中終了など）を、稼働記録がある月で止める検査（未確定の月は止めない。`project-contract-lifecycle.md` 4.3。確定時の検査は分割案 4・5）
- 手動入力で作る時間の重なりの検査（分割案 5）。ボタンでは、今日の作業中の重なりだけを拒否する
- 記録の削除（`work-record-and-report-design.md` 8.2）、休憩の種別・オフライン保持（同 3.3・3.4）、PWA とホーム画面の追加（M3）
- 開発用の Seeder に稼働記録を足すこと（開発用のエンジニアは今日を含む契約を既に持つ）

## Open Questions Check

この計画に効く `未解決` は無い。計画の作成の PR で足した 2.1〜2.3 は、メンテナが 2026-12-22 に選択肢から決め、`open-questions.md` 7.15（`解消済み`）と設計書（`work-record-and-report-design.md` 3.1・3.4・3.5・4）に書いた。

- 記録の持ち方: 開始と終了の時刻を持つ。時刻は精算の明細であって作業する時間帯の指定ではないと画面に書く。後からまとめて入れてもよい。催促・警告は出さない（U3）
- 同じ日の複数回: 区間ごとに1件。日の合計は区間の和（U1〜U3）
- 複数の契約の重なり: 今日の作業中の区間が別の契約にあれば作業開始を拒否。前日の作業中の区間は止めない（U2・U4）
- 時刻の精度: 分。秒は区間ごとに切り捨て（U2）

ほかの関わる項目: 3.1（運用確定。日跨ぎ・休憩の厳密管理は扱わない）に従う。4.4（将来送り。時刻をどこまで記録するか）はこの計画では変えない。7.6・7.14（解消済み）の「稼働中」と「今日は日本時間」に従う。7.9（解消済み）の、本人用の画面はオーナーとエージェントに 403 に従う。

## Terminology Check

`AGENTS.md`「用語定義」と `work-record-and-report-design.md` 8.1 に従う。画面とコードは「稼働記録」「作業開始」「作業終了」「作業中」。`打刻`・`出勤`・`退勤`・`勤怠` を使わない（`tests/Support/Terminology.php` が検査する）。モデルは `WorkRecord`、テーブルは `work_records`。

## Design Priority

`AGENTS.md -> docs/requirements.md -> work-record-and-report-design.md・project-contract-lifecycle.md・access-control-and-roles.md -> notes/ -> ui-and-screen-design.md -> この ExecPlan`。例外なし。

## Autonomy and Stop Conditions

AI が決めてよいこと: 操作・コントローラー・部品の分け方と名前、URI とルート名、画面の文言と並び（`work-record-and-report-design.md` 3.5 の方針の中で）、索引の形、ロックの取り方、テストの分け方。

止めて人に渡す条件:

- `open-questions.md` 7.15 の決定（区間ごと・今日の作業中の重なりの拒否・分の切り捨て・画面の文言）と違う形にしないと進めないとき
- 記録してよい契約・日・時刻の規則が、設計書と 7.15 の決定から決まらない場合分けに当たったとき（例: 今日が契約の終了日で、作業中のまま日付が変わる）
- エンジニア以外のロールに記録させる、またはエンジニアに見せる契約の範囲を `access-control-and-roles.md`「4」と違う形にしないと進めないとき
- 既存のテーブルの変更、`config/`・`bootstrap/` の変更、パッケージの追加が要るとき
- 既存のテストの見る点を減らすか、守りの検査（`tests/Arch/`・`phpstan.neon`・`ViewStyle`・`RouteAccess`・`Terminology`・`TailwindSources`・`NarrowSelect`）を緩めないと通らないとき
- `execplan-run`「ループの上限と止める条件」に当たるとき

## Quality Gates and Review

単位ごとと完了時に `bash scripts/verify.sh` を全スイートで通す（合否の見方は `execplan-run` の手順 3 の 5）。ビューか部品を変えた単位は `./vendor/bin/sail npm run build` の結果を同じコミットに入れる。最後の単位は PR の CI の全チェックの成功も条件にする。

レビューで見てほしい点:

- 記録できる契約: 本人の、エンジニアが当事者の組み合わせ（`agent_engineer`・`client_engineer_direct`）で、今日を含む期間の契約だけか。`agent_client`・ほかの人・期間外の契約の id を送ったとき、記録が増えないか。404 と 403 の使い分けが「6.4」どおりか
- 今日と今の時刻を、操作を受け付けた時点で1回だけ求め、日本時間で扱っているか。日付の境（23時59分と0時0分）で別の日の記録になるか
- 2回押し（同時の2つの要求）で、今日の作業中の区間がエンジニアに2件できないか。ロックの順が契約の操作（`ContractRules`）と同じ「エンジニアの行 → 契約・記録」か。操作を外側のトランザクションで包んでいないか
- 終了時刻が開始時刻より前にならないか。ボタンが記録済みの区間の値を変えていないか（7.15。変えれば修正に当たり履歴が要る）
- 一覧と画面の問い合わせで N+1 と全列の読み取り（`NarrowSelect`）が無いか。ホームに単価などの契約の条件を出していないか
- 失敗したとき、記録できていないことが画面で分かるか（`work-record-and-report-design.md` 3.3）。成功の通知を失敗の経路で出していないか
- ホームに雇用管理の警告（遅刻・残業・未入力の催促など）を足していないか。時刻を作業する時間帯の指定に読ませる文言が無いか（`work-record-and-report-design.md` 3.5、法務ガードレール 3.2・4.2）

## Progress

書式は `.agents/PLANS.md`「Progress の書式」。

- [ ] U1: 区間を持つ `work_records` のテーブルと `WorkRecord` のモデル・ファクトリーを足し、エンジニアの今日の稼働中の契約と今日の区間を返す問い合わせを足す
- [ ] U2: 作業開始と作業終了の操作（区間の追加・重なりの拒否・分の切り捨て・ロック・2回押し）を足す
- [ ] U3: 稼働中の契約が0件・1件のエンジニアのホームに、作業開始・作業終了のボタンと今日の区間・合計、記録の文言の方針を出す
- [ ] U4: 稼働中の契約が2件以上のとき、ホームに契約ごとの今日の区間と合計を出し、契約を選んで記録する画面を足す
- [ ] U5: 開発用のエンジニアで、作業開始から作業終了までをブラウザで通す

## Surprises & Discoveries

（なし）

## Decision Log

- Decision: 画面は Blade とコントローラーとフォームの送信（POST の後に移り先へ送る）で作り、Livewire を使わない。成功したら移り先に通知表示（`App\View\Notice`）で記録した時刻を出し、失敗したら誤りの文を出して通知を出さない。
  Rationale: 押して次の画面へ移るだけで、部分更新が要らない（`ui-and-screen-design.md` 2、`hosting-and-operations-constraints.md` 2.2.1）。保存に失敗したら誤りの文を出し通知は出さない。通信が途中で切れたときは保存されたか画面から分からないので、ホームを開き直し今日の記録の時刻で確かめる（ホームは契約の件数によらず契約ごとの今日の記録を必ず出す（U3・U4）。`work-record-and-report-design.md` 3.3）。
  Alternatives: Livewire のボタン（その場で表示を変えられるが、通信の失敗の見せ方を別に作る必要があり、通信も増える）。
  Date/Author: 2026-12-22 / AI（計画作成時）
- Decision: 記録の持ち方・同じ日の複数回・複数の契約の重なり・時刻の精度の4点は、メンテナが 2026-12-22 に選択肢から決めた（`open-questions.md` 7.15）。この計画はその決定で書き直した。
  Rationale: 稼働時間の記録の規則は精算の基礎で、人が決めること。背景にメンテナの論点「雇用契約ではないので、エンジニアがいつ作業するかを縛ることは本来はできない。機会を改めて考える」があり、見直しは `open-questions.md` 4.4（将来送り）に置いた。
  Alternatives: 計画の作成時の推奨（1日1件で終了を上書き）。ほかの採らなかった案は 7.15。
  Date/Author: 2026-12-22 / メンテナ（決定）・AI（計画への反映）
- Decision: `work_records` は1区間1件で、`contract_id`・`work_date`（日付）・`start_time`・`end_time`（時刻。分で持つ。`end_time` は作業終了まで空＝作業中）を持つ。一意の制約は置かず、`contract_id` と `work_date` の組に索引を置く。エンジニアは契約から辿り、列に持たない。「今日の作業中の区間はエンジニアごとに1件だけ」は、操作がエンジニアの行をロックしてから今日の作業中の区間を読むことで守る。
  Rationale: 区間は足すだけで記録済みの値を変えないので、作業中は `end_time` の空で足りる（別の列は要らない）。同じ契約・同じ日に複数件ありうるので、`contract_id`＋`work_date` の一意の制約は置けない。作業中の区間の一意を DB で守るには生成列か部分索引が要り、MySQL と MariaDB の両方で同じ形にしにくい。ロックは契約の操作と同じ行で取れる。日跨ぎを扱わないので、時刻は日付と分けて持てる。列名は修正履歴の列（`contract-work-record-design.md` 3.2 の `previous_start_time` など）に揃える。
  Alternatives: `contract_id` と `work_date` の一意の制約と作業中の列（計画の作成時の案。1日1件で終了を上書きする前提で、7.15 で採らなかった）。日時の列（`started_at` など）で持つ（日付の列が別に要り、二重に持つ）。作業中の区間の一意を生成列の一意の索引で守る（DB ごとの差が出る）。
  Date/Author: 2026-12-22 / AI（7.15 の決定の反映）
- Decision: 作業開始と作業終了は `app/Actions/` の操作にし、規則に反したら専用の例外（文は画面にそのまま出せる日本語）を投げる。操作はエンジニアの行を `lockForUpdate()` してから、契約と今日の記録を読む。外側のトランザクションで包まない。
  Rationale: 契約の操作（`ContractRules`）と同じロックの順にして、2つの操作が逆の順でロックし合うのを防ぐ。同じエンジニアの2回押しと、7.15 の「別の契約で作業中」の判定が、同じロックで並ぶ。一意の制約が無いので、2回押しで作業中の区間が2件にならないことは、このロックだけで守る。
  Date/Author: 2026-12-22 / AI（計画作成時）
- Decision: 作業終了は今日の作業中の区間にだけ効く。前日以前の作業中の区間は、日付が変わった後は作業終了で閉じず、今日の作業開始も止めず（同じ契約でも新しい区間ができる）、ホームにも出さない（分割案 2 の手動入力で埋める）。同じ日なら、作業終了の後に作業開始で新しい区間を始められる。
  Rationale: 7.15 の決定（重なりの判定は今日の作業中だけ）。日跨ぎは MVP の対象外で、翌日にまたがる作業は手動補完で分けて入れる（`work-record-and-report-design.md` 3.4、`open-questions.md` 3.1）。押し忘れの催促は雇用管理の警告に近い（`work-record-and-report-design.md` 3.5、法務ガードレール 4.2）。
  Alternatives: 前日の記録を今日の作業終了で閉じる（日跨ぎの記録になる）。ホームに「終了の記録が無い日」を出す（催促になる。出すなら分割案 2・3 で決める）。
  Date/Author: 2026-12-22 / AI（計画作成時）
- Decision: ExecPlan 014（Enum の列の CHECK 制約。PR #43）をこの計画より先に入れる（メンテナが 2026-12-22 に決めた）。014 のマージ後に `Depends On` へ 014 を足す。
  Rationale: 014 は未マージで `main` に無く、今足すと `plans.py lint` が「依存先が無い」で落ちる。
  Date/Author: 2026-12-22 / メンテナ（順の決定）・AI（記録）
- Decision: 014 が `main` に入った（PR #43）ので `Depends On` へ 014 を足した。メンテナが 2026-12-22 に会話で、7.15 の4点で書き直した版（30624f6）を了承し、AI が転記した。
  Rationale: 上の順の決定を `Depends On` で守る。依存の追加は着手を遅らせる方向で、了承の範囲を緩めない。
  Date/Author: 2026-12-22 / メンテナ（了承）・AI（記録）
- Decision: 記録のルートはエンジニアのグループに置き、記録する契約はルートの `{contract}` で受ける。本人の、エンジニアが当事者の組み合わせの契約でなければ 404（`ContractPolicy::view` と同じ判定）、期間外は操作の例外の文。オーナーとエージェントは 403（`access-control-and-roles.md` 3 冒頭）。
  Rationale: 持ち主の判定を本文の値に頼らず、既存の判定を使い回せる。期間外は存在を隠す必要が無い（本人の契約）ので、理由を出す。
  Date/Author: 2026-12-22 / AI（計画作成時）
- Decision: 開始と同じ分の作業終了を許し、0分の区間として残す。作業中の区間がある日の合計は、終わった区間の和（作業中の区間は数えない）。分割案 2 の手動入力も同じ規則を使う。
  Rationale: 7.15 の決定（分の精度・区間ごとの切り捨て・日の合計は区間の和）から導いた。0分を拒否すると、秒を切り捨てた結果で押した操作が失敗に見える。作業中の区間は終了時刻が無く長さが決まらない。
  Date/Author: 2026-12-22 / AI（7.15 の決定から導いた判断）
- Decision: `work_records` には Enum の列も CHECK 制約も足さない。足すなら ExecPlan 014 の規則（`data-model.md`「7.1」と品質ゲート）に従う。
  Date/Author: 2026-12-22 / AI（計画作成時）
- Decision: 独立レビューの指摘で直した。稼働中の契約が2件以上のときもホームに契約ごとの今日の区間と合計を出す（U4。作業開始・作業終了は選ぶ画面へのリンク）とし、Purpose・Decision Log・Plan of Work・受け入れ条件の食い違いをそろえた。あわせて、ロックの順を問い合わせの順で確かめる条件（[U2]）、催促・警告の語の列挙（[U3]）、2回押しの文言の考慮（U3）、0分の区間と合計の規則・Enum の扱いの記録を足した。
  Rationale: どれも受け入れ条件を厳しくするか、7.15 の決定から導ける記録で、了承の範囲を緩めない（`.agents/PLANS.md`「了承の効力」）ので再了承は要らない。
  Date/Author: 2026-12-22 / AI（レビュー対応）

## Outcomes & Retrospective

（完了時に書く）

## Context and Orientation

今あるもの（ExecPlan 007〜011。すべて `main`）:

- アプリと DB 接続の時間帯は日本時間（011 U1。`config/app.php` の `timezone`、`config/database.php` の MySQL・MariaDB の `timezone`）。今日は `CarbonImmutable::today()`、テストの時刻の固定は `travelTo()`（`tests/Browser/ContractJourneyTest.php` も使う）
- `routes/web.php`: エンジニアのグループ（`EnsureUserHasRole::any(UserRole::Engineer)`）に `/engineer`（`engineer.dashboard`。今は「準備中」の画面）・`/engineer/work-records`（`placeholder`）・`/engineer/contracts…`。全ルートは `tests/Support/RouteAccess.php` の表と照合され、表に無いルートはテストが落ちる。ロールの制限はルートのモデルの結び付けより先にかかる（011 の `bootstrap/app.php`）
- `tests/Feature/ScreenTest.php` の「入口と行き先の画面は、見出しと『準備中』を出す」に `/engineer` の行がある。U3 でこの行をホームの新しいテストへ移す（見る点は減らさない）
- `App\Models\Contract`: `engineer()`・`project()`、`visibleToEngineer` の問い合わせ（本人の、エンジニアが当事者の組み合わせ）。`App\Enums\ContractPartyType::engineerParties()`・`hasEngineerAsParty()`。`App\Models\Engineer::withActive()` は「今日を含む期間のエンジニアが当事者の契約がある」を数える（`project-contract-lifecycle.md` 4.3 の稼働中）
- `App\Models\User::engineer()`。エンジニアのロールでも `Engineer` が無いユーザーがありうる（011 U8 は空状態を出す）
- `App\Policies\ContractPolicy::view`（本人の、エンジニアが当事者の契約だけを許し、ほかは 404）。土台は `EngineerDataPolicy`
- `App\Actions\ContractRules`: 契約の操作のロックの順（エンジニアの行 → 契約の行）と、外側のトランザクションで包まない約束
- 部品（`resources/views/components/`）: ボタン・カード・縦の並び・項目の並び・表・空状態・通知表示・ページ・リンク。画面のビューは `class` を書けない（`ViewStyle`）。ARIA のロールの名前はビューに直に書かず `App\View\Notice::ROLE` などの PHP の定数から出す（daisyUI の同じ名前の部品を生成物に入れないため）
- 厳格な Eloquent（`AppServiceProvider`）: N+1・取り出していない列は本番以外で例外。`tests/Support/NarrowSelect.php` は全列の読み取りを見つける（`WATCHED_TABLES` に `contracts` がある）
- ブラウザの検査: `PageSmoke::assertClean()`（コンソールの誤りなど）と `Readability::assertClean()`（読みやすさ）。画面を移る前に `forgetMemory()`（`tests/Support/BrowserMemory.php`）
- 開発用のデータ: `DevelopmentClientSeeder` が、開発用のエンジニアに今月の3か月前の1日から1年の `agent_engineer` の契約（途中で条件の変更あり）を作る。今日を含む契約が1件ある

## Plan of Work

**U1**: `database/migrations/` に `work_records` を作るマイグレーションを足す（`Decision Log` の列と索引。`contract_id` は `restrictOnDelete`。時刻の列は分の精度）。`App\Models\WorkRecord`（一括代入できる列を持たない。`work_date` は日付、`contract()` の関連）、ファクトリー、`Contract::workRecords()` を足す。エンジニアの今日の稼働中の契約（本人・エンジニアが当事者・今日を含む期間）を返す問い合わせを `Contract` に足し、ホームと選ぶ画面で出す列（案件名・クライアント名のための関連）だけを読む。今日の区間（開始の順。複数の契約の分を1回の問い合わせで読める形）と、エンジニアの今日の作業中の区間を返す問い合わせも足す。

**U2**: 作業開始と作業終了の操作と、規則の例外を足す（`Interfaces and Dependencies`）。どちらもエンジニアの行をロックしてから読む。作業開始: 契約が本人の・エンジニアが当事者の組み合わせでなければ拒否、今日が契約の期間外なら拒否、その契約の今日の区間が作業中なら何も変えずに「作業中です」の文、別の契約の今日の区間が作業中なら「先に作業終了を記録してください」の文で拒否、それ以外は開始時刻で新しい区間を作る（作業終了の後の再開も、前日の作業中の区間があるときも同じ）。作業終了: その契約の今日の作業中の区間に終了時刻を入れ、無ければ拒否。記録済みの区間の値は変えない。時刻は分に切り捨てる（秒を捨てる）。

**U3**: `engineer.dashboard` を `Route::view` からコントローラーへ替え、ホームに「今日の稼働記録」のカードを出す。稼働中の契約が1件なら、案件名とクライアント名、今日の区間（開始・終了の時刻。作業中の区間は終了の代わりに「作業中」）と日の合計（終わった区間の和）か「まだ記録がありません」、状態に合うボタン（作業開始 / 作業終了）を出す。カードには、時刻は精算の明細で作業する時間帯の指定ではないこと、記録は後からまとめて入れてもよいことを書く（`work-record-and-report-design.md` 3.5。文言は AI が決める）。未記録の催促や遅刻・残業を思わせる文は出さない。2回押しでは2つ目の応答が「作業中です」「作業開始の記録がありません」の文になり、1つ目は保存済みでも失敗に見えるので、文言を決めるときにこの場合を考える（今日の記録で確かめられる文にするなど）。0件なら「稼働中の契約がありません」の空状態（`Engineer` の無いユーザーも同じ）。作業開始・作業終了の POST のルート（`{contract}` を受ける）と `RouteAccess` の行を足し、成功したらホームへ戻して通知を出し、操作の例外なら誤りの文を出す。U3 の時点（U4 の前）では、稼働中の契約が2件以上のエンジニアのホームは契約ごとの今日の区間と合計だけを出し、ボタンもリンクも出さない（U4 で足す）。

**U4**: 稼働中の契約が2件以上でも、ホームには契約ごとに案件名・クライアント名・今日の区間と合計を出す（U3 と同じ形）。作業開始・作業終了はボタンの代わりに選ぶ画面（GET）へのリンクにする。選ぶ画面は契約ごとに案件名・クライアント名・今日の区間と合計と、その契約に押せるボタンを出す（作業開始の画面は作業開始のボタン、作業終了の画面は作業中の契約の作業終了のボタン）。押した後はホームへ戻る。契約が1件以下のときに選ぶ画面を開いたら、ホームへ戻す。

**U5**: `tests/Browser/` に、開発用のエンジニアで狭い画面の通しを足す（`Validation and Acceptance`）。

## Concrete Steps

作業ディレクトリは、この ExecPlan のワークツリー。準備は `docs/setup/development.md`「ワークツリーの初期化」。

    ./vendor/bin/sail artisan make:migration create_work_records_table
    ./vendor/bin/sail artisan make:model WorkRecord -f
    ./vendor/bin/sail artisan make:controller Engineer/HomeController   # ほかのコントローラーも同じ
    ./vendor/bin/sail npm run build                     # ビューか部品を変えたら。public/build もコミットする
    bash scripts/verify.sh --suite laravel-pest         # U1〜U4
    bash scripts/verify.sh --suite laravel-browser      # U5
    bash scripts/verify.sh                              # 単位の完了

## Validation and Acceptance

`[U1]`〜`[U4]` は Feature テスト、`[U5]` はブラウザテストで確かめ、`bash scripts/verify.sh` が通る。日付の例の「1月15日」はどの年でもよく、時刻は `travelTo()` で日本時間に固定する。契約の例は、特に断らなければ本人の `agent_engineer` の1月1日〜3月31日の契約。「403 の組み合わせ」は、足したルートのすべてで、オーナー・エージェント・クライアント担当者が 403、未ログインが `/login` へ送られること。

- [U1] `artisan migrate` と `migrate:rollback` が MySQL 8.0 と MariaDB 10.6 の両方で通る（`MigrationRollbackTest`）。同じ契約・同じ `work_date` の区間を2件入れられる（一意の制約が無い）
- [U1] 稼働中の契約の問い合わせは、1月15日に、本人の `agent_engineer` と `client_engineer_direct` の期間内の契約を返し、本人の `agent_client`・ほかのエンジニアの契約・1月16日開始の契約・1月14日終了の契約を返さない。開始日の当日と終了日の当日は返す。今日の区間の問い合わせは、その契約の今日の区間だけを開始の順に返し、前日の区間を返さない
- [U2] 正常系: 1月15日 9時0分に作業開始すると、その契約の `work_date` 1月15日・開始 9:00・終了なし（作業中）の区間が1件でき、12時0分に作業終了すると終了 12:00 が入る。`work_record_revisions` は作らない（テーブルも無い）
- [U2] 9時0分59秒の作業開始は 9:00、12時0分59秒の作業終了は 12:00 で保存される（区間ごとに秒を切り捨て）。開始と同じ分の作業終了は通り（0分の区間）、開始より前の時刻にはならない
- [U2] 作業終了の後、13時0分にもう一度作業開始すると、9:00〜12:00 の区間を変えずに 13:00 の新しい区間ができ、18時0分の作業終了で 13:00〜18:00 になる。その日の区間は2件
- [U2] 作業中にもう一度作業開始すると、区間は変わらず「作業中です」の文の例外になる。同じ契約の作業開始を2つ続けて送っても（2回押し）、作業中の区間は1件。作業中でないときに作業終了を2つ続けて送ると、2つ目は「作業開始の記録がありません」の文の例外になり、終了時刻は1つ目のまま
- [U2] 稼働中の契約 A・B があり、A の今日の区間が作業中のとき、B の作業開始は「先に作業終了を記録してください」の文で拒否され、区間は増えない。A の作業終了の後なら B の作業開始ができる
- [U2] 日本時間の1月15日 23時59分の作業開始は `work_date` 1月15日、1月16日 0時0分は 1月16日。1月15日に A で作業中のまま 1月16日になると、1月15日の区間は作業終了で閉じず（作業終了は「作業開始の記録がありません」の文で拒否）、1月16日に A でも B でも作業開始でき、1月15日の区間は終了なしのまま残る
- [U2] 期間外（1月1日開始の契約に 12月31日、3月31日終了の契約に 4月1日）、`agent_client`、ほかのエンジニアの契約の作業開始は、例外になり区間は増えない。どの操作も、外側のトランザクションの中で呼ばれていない（`TransactionBeginning` の数で確かめる）。作業開始・作業終了のどちらも、エンジニアの行の `for update` の問い合わせが、`contracts` と `work_records` の読み取りより先に出る（`DB::listen` で問い合わせの順を確かめる）
- [U3] 稼働中の契約が1件のエンジニアがホームを開くと、案件名・クライアント名・「まだ記録がありません」と「作業開始」のボタンが出る。押すとホームへ戻り、通知表示に「作業開始を記録しました（9:00）」の形の文が出て、カードに開始時刻・「作業中」と「作業終了」のボタンが出る。作業終了を押すと、区間の開始と終了の時刻と合計が出る。もう一度作業開始と作業終了を押すと、2つの区間と、その和の合計（例: 9:00〜12:00 と 13:00〜18:00 で 8時間0分）が出る
- [U3] カードに、時刻は精算の明細で作業する時間帯の指定ではないことと、記録は後からまとめて入れてもよいことの文が出る。前日の作業中の区間があっても、ホームにその区間も催促の文も出ない。催促・警告の語（`遅刻`・`早退`・`残業`・`未記録`・`未入力`・`押し忘れ`）が出ない
- [U3] 操作の例外（作業中の作業開始など）は、ホームへ戻って誤りの文が出て、通知表示は出ない。`agent_client`・ほかのエンジニアの契約・存在しない id を作業開始・作業終了のルートへ送ると 404、本人の期間外の契約は誤りの文が出て、どちらも記録は増えない
- [U3] 稼働中の契約が0件のとき、`Engineer` の無いエンジニアのロールのユーザーのときは、空状態の文が出てボタンが無い（例外にならない）。ホームに単価・精算幅・支払いサイトの値が出ない
- [U3] 作業開始・作業終了のルートとホームは 403 の組み合わせを満たす。ホームを開いても N+1・取り出していない列の例外にならず、`NarrowSelect` が `contracts`・`projects`・`clients` の全列の読み取りを見つけない。`ScreenTest` から移した `/engineer` の見出しと `<title>` の検査が通る
- [U4] 稼働中の契約が2件のエンジニアのホームに、2件それぞれの案件名・クライアント名・今日の区間と合計が出て、「作業開始」のリンクが出て、ボタンは無い。このホームも N+1 と全列の読み取りが無い。作業開始の選ぶ画面に2件の案件名・クライアント名・今日の区間と合計と、それぞれの作業開始のボタンが出て、片方を押すとホームへ戻り、その契約の区間だけができる
- [U4] 片方が作業中のとき、ホームに「作業終了」のリンクが出る。作業終了の選ぶ画面には作業中の契約だけのボタンが出る。押すと、その契約の作業中の区間に終了時刻が入る。作業中のときに作業開始の選ぶ画面からもう片方を押すと、ホームへ戻り「先に作業終了を記録してください」の文が出る
- [U4] 稼働中の契約が1件以下のエンジニアが選ぶ画面を開くと、ホームへ送られる。選ぶ画面のルートは 403 の組み合わせを満たし、N+1 と全列の読み取りが無い
- [U5] `bash scripts/verify.sh --suite laravel-browser` が終了コード 0。時刻を固定してから開発用のデータを入れ、開発用のエンジニアが狭い画面でログインして「ホーム → 作業開始 → 通知と開始時刻が出る → 時刻を進めて作業終了 → 区間の開始と終了の時刻と合計が出る」を通す。通った各画面で `PageSmoke::assertClean()` と `Readability::assertClean()` が通る
- [U5] `bash scripts/verify.sh` が全スイート通過で終了コード 0。PR の CI の全チェックが成功する

## Idempotence and Recovery

マイグレーションは新しいテーブルを足すだけで、`migrate:rollback` で消せる。開発用の DB は `migrate:fresh --seed` で何度でも作り直せる。記録の操作は2回押しても作業中の区間を1件に保つ。生成物の差分が合わなければ `./vendor/bin/sail npm run build` をやり直してコミットする。中断したら、この ExecPlan の作業ブランチのワークツリーで、`git status` が空なことと `Progress` と `git log` を照合し、`execplan-run` の手順 8 で再開する。

## Artifacts and Notes

（実装中に重要な出力を書く）

## Interfaces and Dependencies

依存パッケージは足さない。ルート（すべて `auth` とエンジニアのロールの中）:

    engineer.dashboard                          GET  /engineer（Route::view からコントローラーへ）
    engineer.work-records.start.store           POST /engineer/contracts/{contract}/work-start
    engineer.work-records.end.store             POST /engineer/contracts/{contract}/work-end
    engineer.work-records.start.create          GET  /engineer/work-start（U4。契約を選ぶ画面）
    engineer.work-records.end.create            GET  /engineer/work-end（U4。作業中の契約を選ぶ画面）

操作とメソッド（名前は目安。変えたら `Decision Log` に書く）:

    App\Actions\StartWork::handle(Engineer $engineer, Contract $contract, CarbonImmutable $now): WorkRecord   # 新しい区間
    App\Actions\EndWork::handle(Engineer $engineer, Contract $contract, CarbonImmutable $now): WorkRecord     # 今日の作業中の区間
    App\Exceptions\WorkRecordRuleViolationException（文は画面にそのまま出せる日本語）
    App\Models\WorkRecord::contract(): BelongsTo、Contract::workRecords(): HasMany
    Contract の問い合わせ: エンジニアの、今日を含む期間の、エンジニアが当事者の組み合わせの契約
    WorkRecord の問い合わせ: 契約の今日の区間（開始の順）、エンジニアの今日の作業中の区間

`$now` は呼ぶ側（コントローラー）が受け付けた時点で1回だけ求めて渡す。

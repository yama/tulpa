# クライアント → 案件 → 契約を画面で登録・閲覧でき、エンジニアが自分の契約を見られるようにする

Status: done
Autonomy Level: B（実行＋報告）
Scope: `app/Http/`・`app/Actions/`・`app/Policies/`・`app/Enums/`・`app/Models/`（メソッドの追加だけ）・`app/View/`・`resources/views/`・`public/build`・`routes/web.php`・`bootstrap/app.php`（ミドルウェアの優先順だけ）・`config/app.php`・`config/database.php`（どちらも時間帯だけ）・`database/seeders/`・`database/factories/`・`lang/`・`tests/`・`docs/setup/development.md`（開発用のデータの説明だけ）
Excluded: `Scope Boundary` の「やらないこと」、`docs/`（上の1つを除く）と `AGENTS.md`、`.agents/`（この ExecPlan の記録を除く）、`.claude/`、`.github/`、`scripts/`、`config/`（2つのファイルの時間帯を除く）、`database/migrations/`、`composer.json`・`package.json` とロックファイル
レビュー強度: 厳格 — 画面で契約の業務ルールを扱い、ロールと持ち主で閲覧と操作を制限するルートと Policy を足すため
Milestone: M1
Depends On: 008, 010
Approved: 2026-12-21 yamamoto
Next Actor: なし
GitHub: 未同期

このExecPlanは生きたドキュメントです。`Progress`・`Surprises & Discoveries`・`Decision Log`・`Outcomes & Retrospective` の各セクションは実装の進行に合わせて随時更新してください。

このドキュメントは [.agents/PLANS.md](../PLANS.md) の仕様に従っています。

## Purpose / Big Picture

エージェントとオーナーが、クライアント → 案件 → 契約を画面で登録・編集・閲覧できる。契約は登録・条件の変更・途中終了・開始前の修正の4つの操作で作り変え、規則に反すると理由の文が画面に出る。エンジニアと見込みエンジニアの一覧と詳細を見られる。エンジニア本人は、自分の契約の条件・次回更新日・続きを始められる日と、その案件の説明を見られる。`agent_client` の契約と、ほかの人の契約は見えない。

確かめ方: `./vendor/bin/sail artisan migrate:fresh --seed` の後、エージェントでログインしてクライアントを足し、案件と契約を登録する。エンジニアでログインし直すと、「契約」にその契約が出る。ブラウザテスト（U9）が同じ流れを通す。

## Source Documents

- `AGENTS.md`（設計原則、フロントエンドの規約、用語）、`docs/context-loading-guide.md`「3.1」「3.4」「3.5」
- `docs/requirements.md`「3.3」（エージェントのクライアント・案件の登録・編集）、「4.2.2」「4.2.3」（契約の登録と、エンジニアの確認）、「4.5.2」（案件の項目）、「5.2.3」（エンジニアの契約詳細）、「5.3.2」「5.3.3」（クライアント中心・エンジニア中心のビュー）
- `docs/architecture/ui-and-screen-design.md`「2」（Blade と部品）、「3」「5」（ロール別の画面とナビゲーション）
- `docs/architecture/access-control-and-roles.md`「3」「4」（補足。エンジニアに見せる案件の項目は、この計画の PR で足した）「5」「6.4」「6.5」
- `docs/architecture/workflows/project-contract-lifecycle.md`「3」（案件の値の規則）、「4.1」〜「4.4」（条件の変更の終了日、開始前の修正、続きを始められる日、今日の時間帯は、この計画の PR で 3・4.3 に足した）、「7」（クライアント詳細とエンジニア詳細から契約を辿る）、「8.2」（契約を消さない）
- `docs/notes/contract-work-record-design.md`「2.3」（当事者の組み合わせの表記）
- `docs/architecture/data-model.md`「3.1」〜「3.3」、`docs/architecture/hosting-and-operations-constraints.md`「2.2」「2.2.1」（Livewire の通信を増やさない）
- `docs/architecture/open-questions.md`（下の `Open Questions Check`。この計画の決定は 7.14）
- `docs/architecture/mvp-implementation-roadmap.md`「4.1」（M1 の範囲と完了条件。011 の概要と「詳細化のときに満たす条件」は、この計画に移して消した）
- ExecPlan 008・009・010 の `Decision Log` と `Outcomes & Retrospective`（部品と検査、Policy の形、契約の操作の約束、引き継ぎ）

## Scope Boundary

やることは `Plan of Work` のとおり。やらないこと:

- 削除の画面と操作（クライアント・案件。契約は消さない。`project-contract-lifecycle.md` 8.2）
- クライアント担当者の作成・編集・招待（M3 の 2）。クライアント詳細に担当者を一覧で出すだけ
- エンジニア・見込みエンジニア・スキルシートの作成・編集（M3。`access-control-and-roles.md`「4」の補足）
- 検索・絞り込み・並べ替え・一括操作・ページ送り、見た目の作り込み（ロードマップ「4.1」。008 の残課題の区切り線もここに入る）
- ダッシュボードの中身、契約の月次稼働報告への導線（M2・M3）
- 確定済みの月に掛かる契約の変更の拒否（M2）
- `agent_client` の請求の画面、`client_engineer_direct` の専用の画面（`open-questions.md` 4.1）、注文書 PDF（同 3.2）
- 案件の「募集・公開」と、ナビゲーションの「案件」（Phase 2。`ui-and-screen-design.md` 5.2）
- `open-questions.md` と設計書の変更（決定は設計書の側で行う。この計画の作成の PR で済ませた）

## Open Questions Check

`open-questions.md` に `未解決` は無い。関わる項目と扱い:

- 7.2（403 と 404）: ロールの範囲外のルートは 403、他人のデータは 404。009 の引き継ぎ「編集・削除の拒否は他人のデータでも 403、M3 で 404 に」は、本人が編集できるデータ（スキルシート）の話で、この計画の編集はエージェントとオーナーだけのロール単位の権限なので、ほかのロールへの 403 が「6.4」どおり
- 7.6（稼働中・次回更新日）と 7.13（条件の値と条件を変える日）: 4.3・4.4 に従う
- 4.1（将来送り）: 月途中の条件変更は 4.3 の規則で拒否する。`client_engineer_direct` は `agent_engineer` と同じ画面で登録する（`project-contract-lifecycle.md` 4.1）
- 3.2（運用確定）: 注文書の添付は作らない

7.14（解消済み）: この計画の作成で人が決めた点。「今日」（稼働中・開始前の修正の判定）は日本時間の日付（`project-contract-lifecycle.md` 4.3）。U1 でアプリと DB 接続の時間帯を日本時間にし、コードは `CarbonImmutable::today()` を使う。

## Terminology Check

`AGENTS.md`「用語定義」と衝突しない。画面の表記: 「クライアント」「クライアント担当者」「案件」「契約」「エンジニア」「見込みエンジニア」「単価（月額・税抜）」「精算幅」「支払いサイト」「次回更新日」「続きを始められる日」「稼働中」「条件の変更」「途中終了」「登録内容の修正」（開始前の修正の画面）。当事者の組み合わせは `docs/notes/contract-work-record-design.md`「2.3」の意味の列、案件の状態は `project-contract-lifecycle.md` 3 の3つ。

## Design Priority

`AGENTS.md -> docs/requirements.md -> project-contract-lifecycle.md・access-control-and-roles.md -> ui-and-screen-design.md -> ほかの設計書 -> この ExecPlan`。

## Autonomy and Stop Conditions

AI が決めてよいこと: コントローラー・フォームのリクエスト・部品の分け方と名前、URI、画面の文言と並び、入力の検査のうち型と列の上限、テストの分け方、Seeder の中身。

止めて人に渡す条件:

- 契約の規則（`project-contract-lifecycle.md` 4.3・4.4）に書かれていない場合分けに当たり、拒否するか許すかが文書から決まらないとき（例: 開始前の修正と条件の変更の組み合わせで規則どうしが食い違う）
- エンジニアに見せる項目、または作成・編集を許すロールを、`access-control-and-roles.md`「3」「4」（補足を含む）と違う形にしないと進めないとき
- マイグレーション（列・索引の追加や変更）が要るとき
- 時間帯を揃えるのに、2つの設定のほかを変える必要が出たとき
- Composer・npm のパッケージを足さないと進めないとき
- 既存のテストの見る点を減らすか、守りの検査（`tests/Arch/`・`phpstan.neon`・`ViewStyle`・`RouteAccess`・`Terminology`・`TailwindSources`）を緩めないと通らないとき
- `execplan-run`「ループの上限と止める条件」に当たるとき

## Quality Gates and Review

単位ごとと完了時に `bash scripts/verify.sh` を全スイートで通す（合否の見方は `execplan-run` の手順 3 の 5）。ビューか部品を変えた単位は `./vendor/bin/sail npm run build` の結果を同じコミットに入れる。各 PR の最後の単位は、PR の CI の全チェックの成功も条件にする。

レビューで見てほしい点:

- エンジニアに見せる範囲。一覧は DB の問い合わせで本人の `agent_engineer`・`client_engineer_direct` に絞っているか（表示で隠すだけになっていないか）。詳細に単価レンジ・案件の状態・クライアントの住所と社内用メモが出ないか。`agent_client` の契約が、一覧・詳細・リンクのどこにも出ないか
- 足したルートすべてに `auth` とロールの制限と `RouteAccess` の行があり、コントローラーでも Policy を通しているか。403 と 404 の使い分けが「6.4」どおりか
- 持ち主と参照の値（`client_id`・`project_id`）をリクエストの本文から取っていないか。`Contract` を操作のクラスを通さずに書き換えていないか
- 操作を外側のトランザクションで包んでいないか。操作の後に契約を読み直しているか（010 の約束）
- 開始前の修正: 今日の判定をロックの中で行うか。エンジニアを替えるとき、2人のロックを決まった順で取るか。ロックの後に読み直した `engineer_id` がロックしたエンジニアと違えば、何も変えずに拒否するか（`lockAndReload` を使う既存の操作も）。今日を受け付けた時点に1回だけ求めているか。直す契約自身を重なりの相手から除くか
- N+1 と、取り出していない列の読み取り（厳格な Eloquent の設定で本番以外は例外）。Policy に渡す `Contract` に `engineer_id`・`contract_party_type` があるか
- 画面のビューに `class` が無いか。`{!! !!}` で値をエスケープせずに出していないか
- 後の ExecPlan の機能（削除・検索・ダッシュボード）を先に足していないか

## PR Split

- PR1: U1-U3（時間帯、クライアントと案件の画面）
- PR2: U4-U6（契約の画面と操作、Seeder の再実行）
- PR3: U7-U9（エンジニアの画面、本人の契約、ブラウザの通し）

## Progress

書式は `.agents/PLANS.md`「Progress の書式」。

- [x] U1: （2026-12-21 21:55 JST）アプリの時間帯を Asia/Tokyo、MySQL・MariaDB の接続の時間帯を +09:00 にした。検証: `scripts/verify.sh` 全スイート通過（9ac7cbc、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。時間帯の影響は `Surprises & Discoveries` に書いた。CURRENT_TIMESTAMP の差の許容は害が無いのでそのまま）。
- [x] U2: （2026-12-21 23:52 JST）表・複数行の入力欄・通知表示・項目の並び・見出しのまとまりの部品と、クライアントの一覧・登録・詳細・編集の画面、ClientPolicy の create・update を作った。ロールの制限をルートのモデルの結び付けより先にかけた（`bootstrap/app.php`。メンテナの再了承で Scope に足した）。検証: `scripts/verify.sh` 全スイート通過（99e946c、dirty: false）。レビュー: 1回目 不合格（修正必須2・推奨4。範囲外のロールが存在しない id で 404 を受け取り id の有無が漏れる、ScreenTest から移した見出しの検査で `<main` が1つを見なくなった）、2回目 合格（修正必須0・推奨3。編集の誤りの `aria-invalid` は U3 で足す、通知の値の型の例外は書くのがコントローラーだけなので見送る、再了承は PR の本文に書く）。
- [x] U3: （2026-12-22 00:30 JST）選択欄の部品と、案件の登録（クライアントの詳細から）・詳細・編集の画面、クライアントの詳細の案件の一覧、ProjectPolicy の create・update、ProjectStatus::label() を作った。検証: `scripts/verify.sh` 全スイート通過（3a6820f、dirty: false）。レビュー: 1回目 不合格（修正必須1・推奨4。編集で単価の片方のキーを省くと下限 ≤ 上限の比べをすり抜けて保存できた）、2回目 合格（修正必須0・推奨3。lang の行の並びは直した、任意の欄にキーを求める判断は `Decision Log` に書いた、ビューの上限の数を Request の定数から渡すのは受け入れ条件の外なので見送る）。PR2 は PR1 のマージ後。
- [x] U4: （2026-12-22 01:27 JST）案件の詳細からの契約の登録と契約の詳細の画面、ContractPolicy の create、ContractPartyType::label()、Contract の次回更新日・続きを始められる日・続きの契約のメソッド、案件とクライアントの詳細の契約の一覧を作った。U3 で見送った「入力欄の上限の数を Request の定数から渡す」を、PR1 の全体レビューの推奨に従ってクライアント・案件・契約の画面に入れた（値は変わらない）。検証: `scripts/verify.sh` 全スイート通過（8062ec5、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。一覧を2件以上で開くテストは U5 で足す、見送りの取り下げはこの行に書いた）。
- [x] U5: （2026-12-22 02:02 JST）契約の条件の変更と途中終了の画面、ContractPolicy の update を作った。操作は外側のトランザクションで包まず、返り値から移り先と通知を作る。検証: `scripts/verify.sh` 全スイート通過（9c190b7、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。詳細の画面のコメントの直しと、拒否の経路のトランザクションの回数のテストは U6 で直す）。
- [x] U6: （2026-12-22 02:33 JST）開始前の契約の修正（CorrectContract と画面）、`ContractRules::lockAndReload` の engineer_id の照合、DevelopmentClientSeeder の再実行の判定、development.md の1文を作った。U5 のレビューの推奨（詳細の画面のコメント、拒否の経路のトランザクションの回数のテスト。毎月1日の規則はトランザクションの前に拒否されるので回数は 0）も直した。検証: `scripts/verify.sh` 全スイート通過（f461743、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。本文の project_id の判断は `Decision Log` に書いた、コマンドなしで Seeder を呼ぶと警告が黙る件は `artisan db:seed` の経路で出るので見送る）。PR3 は PR2 のマージ後。
- [x] U7: （2026-12-22 09:37 JST）エンジニアと見込みエンジニアの一覧（稼働中・未稼働）と詳細の画面、Engineer の withActive・isActive を作った。PR2 の全体レビューの推奨（開始日以後の修正の拒否の文が2回出る件、コメントの文言）も直した。検証: `scripts/verify.sh` 全スイート通過（6ea77eb、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨2。元の見込みエンジニアへのリンクは `Decision Log` に書いた、列の絞り込みのテストは U8 で足す）。
- [x] U8: （2026-12-22 10:00 JST）エンジニア本人の契約の一覧と詳細の画面を作った。エンジニアが当事者の組み合わせを `ContractPartyType::engineerParties()` の1か所にまとめ、Policy・稼働中の判定・一覧の絞り込みが使う。画面が表を全列で読まないことを見るテストの仕組み（`tests/Support/NarrowSelect.php`）を足し、U7 のエンジニアの詳細にも使った。検証: `scripts/verify.sh` 全スイート通過（dfe4cfb、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨3。一覧と詳細の判断は `Decision Log` に書いた、NarrowSelect の空振りの防ぎと限界の注記は U9 で直す）。
- [x] U9: （2026-12-22 10:41 JST）エージェントがクライアント → 案件 → agent_engineer と agent_client の契約を登録し、エンジニアが自分の一覧で agent_engineer だけを見て、agent_client の契約の URL は 404 になる通しのブラウザテストを足した。読みやすさの検査に、axe が判定できなかった部品の下ごしらえを足した（`Surprises & Discoveries`・`Decision Log`）。3回続けて通した。検証: `scripts/verify.sh` 全スイート通過（0ad4a6d、dirty: false）。レビュー: 1回目 合格（修正必須0・推奨4。下ごしらえの記録はここに書いた、選択欄の矢印の条件・横送りの限界の注記・入力の前の待ちの守りは完了の前に直す）。

## Surprises & Discoveries

- axe（4.10.3、pest-plugin-browser に同梱）は、U2〜U4 の部品の3つで文字のコントラストを判定できない（U9）。複数行の入力欄は overflow が auto なので箱を枠線を含まない大きさで測って一部が隠れていると見なす、選択欄は daisyUI が矢印を地のグラデーションで描くので判定しない、狭い画面で横に送る表は送りの外の文字が body からはみ出して見える。`Readability` は「判定できない文字が残ったら失敗」なので、画面に問題が無くても通しが落ちた。
  Evidence: U9 の通しが3つの部品で「判定できない」で落ちた。独立レビューが axe のソース（`Ch`・`oc`・`color-contrast-matches`）と照らして理由を確かめた。
- 操作を外側のトランザクションで包んでも、Feature テストでは気づけない（U5）。`RefreshDatabase` がテストをトランザクションの中で動かすため。U5 では `TransactionBeginning` の回数を数えるテストで確かめた（入れ子のセーブポイントでも数に入る）。
  Evidence: U5 の実装で、外側の `DB::transaction` を足しても既存のテストが通り、回数のテストを足すと落ちた。
- ビューに daisyUI の部品の名前と同じ語（`status` など）を書くと、Tailwind が拾って生成物にその部品が入る（U2）。`.status` は `--color-black` を使うので FrontendBuildTest の色の検査で気づいた。通知のロールの名前とセッションのキーを PHP の側（`App\View\Notice`）へ置いて避けた。U3 以降でビューに `status` を書くと再び入りうる。
  Evidence: U2 の実装でビルドの後に FrontendBuildTest が落ち、語をビューから除くと通った。
- 時間帯の変更の影響（U1）: 時刻の列はすべて `TIMESTAMP` で、DB の中では UTC で持つ。UTC の接続で書いた既存の行も、+09:00 の接続で読めば同じ時点を指し、表示が日本時間になるだけ（実機の既存の行では未確認。開発用の DB は `migrate:fresh --seed` で作り直せる）。日付の列（契約の `start_date`・`end_date`）は時間帯の影響を受けない。変わるのは「今日」を使う箇所で、開発用の Seeder の起点の月が日本時間の 0〜9時に切り替わる（意図どおり）。ログイン制限は秒数で持つので変わらない。
  Evidence: U1 の独立レビュー（コードとマイグレーションの読み）。DB 接続の時間帯を消すと `@@session.time_zone` が `SYSTEM` になり、`unix_timestamp(created_at)` と CURRENT_TIMESTAMP が 32400 秒ずれることを、実装のときに確かめた。`created_at` の文字列の往復は、DB 接続の時間帯が無くても一致する（Laravel がアプリの時間帯の文字列で書いて読むため）ので、DB の設定は `@@session.time_zone` などのテストでしか検出できない。

## Decision Log

- Decision: 画面は Blade とコントローラー・フォームのリクエストで作り、Livewire を使わない。
  Rationale: どの画面も送信して次の画面へ移るだけで、部分更新が要らない（`ui-and-screen-design.md` 2、`hosting-and-operations-constraints.md` 2.2.1）。Livewire の更新の通信のルートの制限（`RouteAccess`）も増えない。
  Alternatives: Livewire のフォーム（入力の検査をその場で出せるが、通信が増え、使う理由が無い）。
  Date/Author: 2026-12-21 / AI（計画作成時）
- Decision: 案件と契約の画面のルート名は `agent.clients.` で始め、URI は `/agent/projects/{project}`・`/agent/contracts/{contract}` のように浅くする。
  Rationale: ナビゲーションの今の項目の判定（`App\View\Navigation::isCurrent`）を変えずに「クライアント」に付く。ナビゲーションの「案件」は Phase 2。
  Date/Author: 2026-12-21 / AI（計画作成時）
- Decision: フォームのリクエストは型と列の上限だけを確かめ、契約の値の規則（単価1円以上など）は操作の例外の文をそのまま出す。上限は列の型の最大値（単価・案件の単価レンジは 4294967295、精算幅・支払いサイトは 65535、稼働率は 255）、文字列の列は255文字、`text` の列は16000文字。超えたら日本語の文で拒否する。
  Rationale: 規則を2か所に書くと食い違う。上限は規則ではなく保存できる範囲で、超えると DB の例外になる（010 の引き継ぎ）。16000文字は、4バイトの文字だけでも `text`（65535バイト）に収まる長さ。
  Alternatives: 業務で使いうる上限（例: 単価1億円）を置く（数字の根拠が設計書に無い）。
  Date/Author: 2026-12-21 / AI（計画作成時）
- Decision: 案件の入力の規則（稼働率は1以上、単価レンジは下限 ≤ 上限）は `project-contract-lifecycle.md` 3 に従い、フォームのリクエストで確かめる。稼働率の上限は列の上限（255）だけ。255 を超える稼働率を保存するには列の変更が要り、この計画では扱わない（2026-12-21 の了承で確認済み）。
  Rationale: 案件には契約のような操作のクラスが無く、規則を確かめる場所がフォームのリクエストだけ。
  Date/Author: 2026-12-21 / AI（メンテナの決定を設計書に書いた後）
- Decision: エンジニアに見せる案件の項目は、エンジニアの契約の詳細の画面に出す。エンジニア向けの案件の画面は作らず、`ProjectPolicy::view` はエンジニアに 404 のまま。
  Rationale: 案件の行には見せない単価レンジと状態がある。見せてよい項目は契約の閲覧（`ContractPolicy::view`）の中で選んで出せば、案件の画面の判定と見せる項目を分けて保たなくてよい。
  Alternatives: 本人の契約がある案件の `view` を許し、案件の画面で項目を分ける（同じ画面でロールごとに項目を出し分ける）。
  Date/Author: 2026-12-21 / AI（計画作成時）
- Decision: 作成と編集の権限は Policy の `create`・`update` で、クライアント・案件・契約にオーナーとエージェントだけ許す。`delete` は書かない。土台の名前 `EngineerDataPolicy` は変えない。
  Rationale: 範囲は `docs/requirements.md`「3.3」（エージェントのクライアント・案件の登録・編集）、`access-control-and-roles.md`「3.1」「3.2」「4」（この計画の PR で 3.1・3.2 を揃えた）。名前を変えると 009 の Policy とテストも替わり、振る舞いは変わらない。
  Alternatives: 土台の名前を変える（差分が広がる。変えるなら別の PR）。
  Date/Author: 2026-12-21 / AI（計画作成時）
- Decision: 開始前の修正は新しい操作 `App\Actions\CorrectContract` にする。今日（日本時間の日付）は、受け付けた時点（ロックを取る前）に1回だけ求めて持ち、ロックの中で読み直した契約の開始日と比べる。エンジニアを替えるときは、2人の行を id の小さい順にロックする。ロックの後に読み直した契約の `engineer_id` がロックしたエンジニアと違えば（別の修正が先に替えた）、何も変えずに拒否し、画面を開き直すよう文を出す。
  Rationale: 4.3 の「受け付けた時点の今日」に合わせる。ほかの操作と同じロックの約束を守り、2つの修正が逆の順でロックしてデッドロックになるのを防ぐ。ロックし直す方式は、繰り返しの上限が要り、まれな競合のために複雑になる。
  Date/Author: 2026-12-21 / AI（計画作成時）
- Decision: 開発用の Seeder は、開発用のエンジニアと案件の契約が無いか、Seeder が作る並び（`agent_client` 1件、`agent_engineer` 2件）の途中までと組み合わせ・件数・期間まで一致するときだけ契約を作る。ほかの形なら契約に触らず、その旨を1行出力する。
  Rationale: 画面で契約を作り変えた後の `db:seed` が、規則の例外で止まらないようにする（010 の引き継ぎ）。起点も、Seeder の並びと一致するときだけ既存の契約から取るので、手で足した契約でずれない。出力で、触らなかったことが分かる（`AGENTS.md`「隠蔽の禁止」）。
  Alternatives: 説明だけ足す（開発者が止まる）。契約を作り直す（開発者の作ったデータを消す）。
  Date/Author: 2026-12-21 / AI（計画作成時）
- Decision: 契約の詳細は2つの日を常に出し、同じ組み合わせの続きの契約（終了日より後に始まる最初の契約）があれば、その開始日とリンクも出す。
  Rationale: 続きの契約があっても、その開始月より前の月に終わる契約は登録できる（4.3 の帰結）。
  Alternatives: 続きの契約があるときに続きを始められる日を隠す（間の月に登録できる日を隠してしまう）。
  Date/Author: 2026-12-21 / AI（統括役の判断）
- Decision: `ContractRules::lockAndReload` は、ロックした後に読み直した契約の `engineer_id` がロックしたエンジニアと違えば、何も変えずに拒否する（`CorrectContract` と同じ「画面を開き直す」文）。`ChangeContractTerms`・`EndContractEarly` は読み直した結果だけを使う。
  Rationale: `CorrectContract` がエンジニアを替えると、古いエンジニアのロックだけで新しいエンジニアの組み合わせを検査しうる。重なりを止める DB の制約は無いので、新しいエンジニアをロックした `RegisterContract` と並行すると両方が通りうる。
  Alternatives: 読み直した `engineer_id` でロックを取り直す（繰り返しの上限が要る）。
  Date/Author: 2026-12-21 / AI
- Decision: 時間帯の変更は独立した最初の単位（U1）にし、アプリ（Asia/Tokyo）と DB 接続（`+09:00`）の両方を揃える。
  Rationale: 時間帯は全テストと保存する時刻すべてに効くので、画面の変更と切り分けてレビューする。Laravel はアプリの時間帯の文字列で書いて読むので、DB の接続が UTC のままでも `created_at` の往復は合うが、`TIMESTAMP` の列の格納値と DB の `CURRENT_TIMESTAMP`（`useCurrent()`）が9時間ずれる。
  Alternatives: DB 接続は UTC のまま（上のずれが残り、DB の側の時刻と比べる処理を後で足すと誤る）。
  Date/Author: 2026-12-21 / AI
- Decision: エンジニアの一覧の画面に、見込みエンジニアの一覧を並べる。出すのは、まだエンジニアに結ばれていない見込みエンジニアだけ。一覧はページを送らない。
  Rationale: ナビゲーションの項目は「エンジニア」だけ（`ui-and-screen-design.md` 5.2）。正式登録した人はエンジニアとして出る。M1 の件数は Seeder の分だけ。件数が増えたらページ送りを足す。
  Date/Author: 2026-12-21 / AI（計画作成時）
- Decision: 了承のときにメンテナが確かめた AI の判断は3つ。開始前の修正で開始日を今日より前へ直せる（登録と同じ規則の帰結。`project-contract-lifecycle.md` 4.3）、稼働率の保存の上限は列の型の 255、後ろの契約が月の途中に始まる場合も2つの日と続きの契約を並べて出す。
  Rationale: 設計書の決定（7.14）に無く、計画を作るときに AI が置いた判断だったため。
  Date/Author: 2026-12-21 / yamamoto（了承）
- Decision: `Scope` に `bootstrap/app.php`（ミドルウェアの優先順だけ）を足す。ロールの制限のミドルウェアを、ルートのモデルの結び付け（`SubstituteBindings`）より前に走らせ、範囲外のロールには存在しない id でも 403 を返す（`access-control-and-roles.md` 6.4。存在を漏らさない）。
  Rationale: U2 の独立レビューの修正必須。結び付けが先に走ると、範囲外のロールが存在しない id で 404、存在する id で 403 を受け取り、id の有無を見分けられる。優先順の1か所で直すと、U3 以降の案件・契約のルートも同じに守られる。
  Alternatives: 各コントローラーでモデルを自分で探す（Scope は変えないが、ルートごとに書く必要があり、書き忘れると同じ漏れが起きる）。
  Date/Author: 2026-12-21 / yamamoto（作業中の再了承。Claude Code の会話で「bootstrap に1行足す」を選んだ指示を AI が転記）
  確認: 2026-12-22 に PR #38 のマージの指示（再了承を含む）でメンテナが確認した（PR #38 の AI のコメント https://github.com/yama/tulpa/pull/38#issuecomment-7917897846）。
- Decision: 入力の検査で、任意の欄（案件の概要・必要スキル・単価の下限と上限・勤務地・稼働率、クライアントの住所・社内用メモ）にもキーがあることを求める（`present`）。空の値は今までどおり空として保存する。
  Rationale: キーを省いた編集の本文では、省いた列が今の値のまま残る。単価の片方を省くと、下限 ≤ 上限の比べが行われず、保存済みの片方と逆転した値が保存できた（U3 の独立レビュー）。画面のフォームは全欄を必ず送るので、画面の操作には影響しない。業務の規則でなく入力の形の規則で、U2 の完了済みのクライアントの入力でも、キーを省いた要求が通らなくなる。
  Alternatives: 省いたキーを空として補う（黙って値を消すことになり、Fail Fast に反する）。比べのときだけ保存済みの値を読む（キーを省いた列が黙って残る形は変わらない）。
  Date/Author: 2026-12-22 / AI（U3）
- Decision: 開始前の修正では、案件を本文の `project_id`（`exists`）から取る。選択肢は全クライアントの全案件で、「件名（クライアント名）」と出す。
  Rationale: `project-contract-lifecycle.md` 4.3 で開始前は全項目（案件を含む）を直せると決まっており、本文から受け取るほかに無い。`Quality Gates and Review` の「持ち主と参照の値を本文から取っていないか」の例外にあたる。`ContractPolicy` の create・update はロールだけの判定で全案件に登録できるので、付け替えで権限は広がらない。同じクライアントの案件に絞るのは設計書に無い制限なので入れない。
  Alternatives: 同じクライアントの案件だけを選択肢にする（設計書に無い業務の制限を足すことになる）。
  Date/Author: 2026-12-22 / AI（U6）
- Decision: エンジニアの一覧の見込みエンジニアの表には、エンジニアに結ばれていない見込みだけを出す。結ばれた見込みの詳細は、エンジニアの詳細の「見込みエンジニアの登録」のリンクから辿る。
  Rationale: `docs/requirements.md` 5.3.3 の「初回登録情報」を辿れるようにするため。`EngineerLeadPolicy` はオーナーとエージェントに全件を許すので、正本より広くない。
  Date/Author: 2026-12-22 / AI（U7）
- Decision: エンジニア本人の契約の一覧は Gate を通さず、DB の問い合わせ（`Contract::visibleToEngineer`）で本人の、エンジニアが当事者の組み合わせの契約に絞る。詳細はルートのモデルの結び付けを使わず、出す列だけを読んでから `ContractPolicy::view` を通す。
  Rationale: `ContractPolicy::viewAny` はエンジニアに false で一覧には使えない。絞り込みと view は同じ `engineerParties()` を使うので食い違わない。詳細は、結び付けが contracts を全列で読むのを避けるため。U2 では「各コントローラーでモデルを自分で探す」を書き忘れの恐れから退けたが、ここでは結び付けと同じくロールの制限が先に走るので、範囲外のロールに id の有無は漏れない（テストで確かめた）。エンジニアには、存在しない id も Policy の拒否も同じ 404。
  Date/Author: 2026-12-22 / AI（U8）
- Decision: `tests/Support/Readability.php` の検査の前の下ごしらえに、複数行の入力欄の送りを止める、選択欄の矢印を外す、横に送る要素の送りを止めて html と body を中身の右端まで広げる、の3つを足す。「判定できない文字が残ったら失敗」の規則は残す。
  Rationale: 変えるのは配置だけで、文字と地の色は変えない。下ごしらえの前はこの3つの部品は必ず「判定できない」で落ちていたので、既存の合否を甘くしない。読みにくい色にすると落ちることを `ReadabilityTest` で確かめた。`Autonomy and Stop Conditions` の「守りの検査を緩めないと通らない」に当たらないと判断した（`Readability` は列挙された守りの検査に入らず、見る点も減らない）。独立レビューも同じ判断。
  Alternatives: 部品の見た目を変えて axe が判定できる形にする（画面の変更になり、U9 はテストの単位）。判定できない文字を許す（規則を緩めることになる）。
  Date/Author: 2026-12-22 / AI（U9）

## Outcomes & Retrospective

- 成果: M1 の基本画面がそろった。エージェントとオーナーがクライアント → 案件 → 契約を画面で登録・閲覧・編集でき、契約の条件の変更・途中終了・開始前の修正ができる。エンジニアと見込みエンジニアの一覧・詳細を作り、エンジニアの一覧で稼働中かを出し、エンジニアは自分の契約（エンジニアが当事者の組み合わせ）だけを見られる。アプリと DB の時間帯は日本時間。PR は3つ（#38・#39・#41）
- 作業中の再了承: 1回。`Scope` に `bootstrap/app.php`（ミドルウェアの優先順だけ）を足し、ロールの制限をルートのモデルの結び付けより先にかけた（範囲外のロールに id の有無を漏らさない）。U2 の独立レビューの指摘で、メンテナが選んだ
- レビュー: 単位の独立レビューは U2・U3 が2回目で合格、ほかは1回目で合格。PR1・PR2 の全体レビューは1回目で合格。修正必須は3件（id の有無の漏れ、移したテストの `<main` の検査、キーを省いた編集で単価レンジの比べをすり抜ける）
- 学び:
  - ビューに daisyUI の部品の名前と同じ語（`status`）を書くと、生成物にその部品が入る。今は PHP の側に名前を置いて避けている。Tailwind の走査の側で除く設定は `resources/css/app.css` の変更になり、この計画の外
  - 操作を外側のトランザクションで包んでも、`RefreshDatabase` の下の Feature テストでは気づけない。`TransactionBeginning` の回数で確かめる
  - 任意の欄のキーを省いた編集の本文は、省いた列を今の値のまま残し、欄をまたぐ規則をすり抜ける。`present` で塞いだ
  - axe は overflow が auto の入力欄・グラデーションの地・横に送る表で文字のコントラストを判定できない。配置だけを整える下ごしらえで判定させた
- 残したこと（メンテナの判断が要る業務ルール）: 条件の変更の画面で何も変えずに送ると、同じ条件の契約がもう1つできる（操作は拒否しない。`project-contract-lifecycle.md` 4.3 に規則が無い）。PR #39 の本文に書いた（2026-12-22 メンテナが「拒否する」と決め、`project-contract-lifecycle.md` 4.3 に書いて実装した）
- 残したこと（実装）: エージェント向けの契約の画面はルートの結び付けで contracts を全列で読む（本人の契約の画面だけ列を絞った）。Pest の `click`・`press` は要素が無いと待ち続けるので、`RoleJourneyTest` のナビゲーションの click は CI の時間切れまで止まりうる
- 残したこと（テストの仕組みの限界）: `Readability` は横送りを外して画面より広げた配置で判定する（幅を固定した地の色のある祖先の中の表では、実際と違う地で判定されうる）。`NarrowSelect` は `select *` と `表.*` だけを見つけ、出さない列を名指しした select、選ぶ列の並びに括弧（関数・サブクエリ）がある `*`、join した表への修飾なしの `*`、別名付きの `別名.*` は通す（コメントに書いた）

## Context and Orientation

今あるもの（ExecPlan 007〜010。詳しくは各 ExecPlan の `Outcomes & Retrospective`）:

- `routes/web.php`: 行き先の多くは `placeholder` の画面。全ルートは `tests/Support/RouteAccess.php` の表と照合される。`App\View\Navigation::isCurrent` は `.index` の項目を、同じ接頭辞のルートでも今の項目にする。`tests/Feature/NavigationTest.php` はテスト用の仮の `agent.clients.show` を作っている
- 部品（`resources/views/components/`）: 入力欄は直前の入力（文字列だけ）を戻すが、今の値を受け取れない。画面のビューは `class` を書けない（`tests/Support/ViewStyle.php`）
- 契約の操作（`app/Actions/`）と `ContractRules`: 規則に反すると `ContractRuleViolationException`（画面にそのまま出せる日本語の文）。外側のトランザクションで包まず、呼んだ後は読み直す
- Policy: 土台 `EngineerDataPolicy`（一覧は 403、1件は 404）。作成・編集・削除は無い。応答の番号は `tests/Support/PolicyProbe.php` で見る
- 厳格な Eloquent の設定（`AppServiceProvider`）と、訳の無いキーの例外（`lang/ja/validation.php` は使う規則の文だけ）は、本番以外で例外になる
- `DevelopmentClientSeeder` と `tests/Browser/RoleJourneyTest.php`（通しの書き方: `forgetMemory()`・`PageSmoke`・`Readability`）

## Plan of Work

**U1**: `config/app.php` の `timezone` を `Asia/Tokyo`、`config/database.php` の MySQL と MariaDB の接続の `timezone` を `+09:00` にする（`Decision Log`）。`MariaDbConnector` は `MySqlConnector` を継ぎ、`timezone` の設定は `MySqlConnector` 側にある（確認済み）。既存の行の時刻への影響（開発用の DB は `migrate:fresh --seed` で作り直す）を `Surprises & Discoveries` に書く。

**U2**: 部品を4つ足す: 表（行が無いと空状態の文）、複数行の入力欄、通知表示（`role="status"`）、項目の並び（`dl`）。入力欄と複数行の入力欄に、直前の入力が無いときの今の値（`value`）を足す。クライアントの一覧（`placeholder` を置き換える）・作成・詳細（担当者の一覧は読むだけ）・編集の画面を作り、保存の後は詳細へ移って通知表示を出す。`NavigationTest` の仮の `agent.clients.show` は本物のルートに置き換え、見る点を減らさない。`ClientPolicy` に `create`・`update` を足す。

**U3**: 選択欄の部品と `ProjectStatus::label()` を足す。クライアントの詳細から案件を作り（`client_id` はルートから）、案件の詳細・編集の画面を作る。`ProjectPolicy` に `create`・`update` を足す。

**U4**: `ContractPartyType::label()` を足す。案件の詳細から契約を登録する画面と、契約の詳細の画面（案件名・クライアント名・エンジニア・組み合わせ・期間・条件・2つの日）を作る。登録は `RegisterContract`。この計画のどの操作も外側のトランザクションで包まず、呼んだ後は返り値か読み直した契約を使う。例外の文は誤りの表示に出し、入力を残す。次回更新日と続きを始められる日は `Contract` のメソッドで返す（4.3）。案件とクライアントの詳細に契約の一覧を出す。`ContractPolicy` に `create` を足す。

**U5**: 契約の詳細から、条件の変更（`ChangeContractTerms`）と途中終了（`EndContractEarly`）の画面を作る。`ContractPolicy` に `update` を足し、3つの変更の画面で使う。

**U6**: `App\Actions\CorrectContract` を作る（4.3 の開始前の修正。今日は受け付けた時点に1回だけ求め、ロックは `Decision Log`）。`ContractRules::lockAndReload` に、読み直した `engineer_id` の照合を足す（`Decision Log`）。修正へのリンクは今日が開始日より前のときだけ出し、開始日以後に修正の画面を開くと、理由と条件の変更・途中終了へのリンクだけを出す。`DevelopmentClientSeeder` を `Decision Log` のとおりに直し、`docs/setup/development.md`「開発用のユーザー」の契約の行に1文足す。

**U7**: エンジニアの一覧（`placeholder` を置き換える）にエンジニア（稼働中か。4.3）と見込みエンジニアの表を出し、エンジニアと見込みエンジニアの詳細を作る。

**U8**: エンジニアの「契約」（`placeholder` を置き換える）に本人の契約の一覧と詳細を作る。一覧は DB の問い合わせで本人の `agent_engineer`・`client_engineer_direct` に絞り、1件は `ContractPolicy::view` で判定する。続きの契約のリンクは `engineer.contracts.show` へ向ける。詳細に出す案件の項目は `access-control-and-roles.md`「4」の補足だけ。

**U9**: `tests/Browser/` に、エージェントの登録からエンジニアの閲覧までの通しを足す。

## Concrete Steps

作業ディレクトリは、この ExecPlan のワークツリー。準備は `docs/setup/development.md`「ワークツリーの初期化」。

    ./vendor/bin/sail artisan make:controller Agent/ClientController   # ほかのコントローラーも同じ
    ./vendor/bin/sail artisan make:request ClientRequest
    ./vendor/bin/sail npm run build                     # ビューか部品を変えたら。public/build もコミットする
    bash scripts/verify.sh --suite laravel-pest         # U1〜U8
    bash scripts/verify.sh --suite laravel-browser      # U9
    bash scripts/verify.sh                              # 単位の完了

## Validation and Acceptance

`[U1]`〜`[U8]` は Feature テスト、`[U9]` はブラウザテストで確かめ、`bash scripts/verify.sh` が通る。日付の例の「1月」などはどの年でもよく、今日はテストで固定する。「403 の組み合わせ」は、足したルートのすべてで、範囲外のロールすべてが 403、未ログインが `/login` へ送られること（期待するロールはテストに直に書く）。

- [U1] `config('app.timezone')` が `Asia/Tokyo`。既定の接続で `select @@session.time_zone` が `+09:00` を返す（Feature テスト。mysql-8.0 と mariadb-10.6 の両方は PR の CI のマトリクスで確かめる）
- [U1] 時刻を日本時間の1月1日 0時30分（協定世界時では前の日の 15時30分）に固定すると、`CarbonImmutable::today()` が1月1日になる。その時刻にユーザーを保存して読み直すと、`created_at` が固定した日本時間の時刻と同じ。既存のテストが見る点を減らさずに通る
- [U2] 表・複数行の入力欄・通知表示・項目の並びの部品を描画すると、渡した文字がエスケープされて出る。表は行が無いと空状態の文を出す。複数行の入力欄は、誤りがあるときだけ `aria-invalid="true"` と誤りの文が付く。入力欄と複数行の入力欄は、直前の入力があればそれを、無ければ `value` を出す
- [U2] オーナーとエージェントは、クライアントを作ると詳細へ移り、通知表示と保存した値（日本語を含む）が出る。一覧の表に名前が出る。編集すると値が変わる。名前が空・256文字、社内用メモが16001文字なら、誤りの文が出て行は増えず変わらない
- [U2] クライアントの詳細に、そのクライアントの担当者の氏名とメールアドレスが出て、ほかのクライアントの担当者は出ない。存在しないクライアントの詳細・編集は 404
- [U2] クライアントの画面のルートは、403 の組み合わせを満たす。クライアントの詳細・作成・編集の画面で、ナビゲーションの「クライアント」に `aria-current="page"` が付く
- [U2] `ClientPolicy` の `create`・`update` はオーナーとエージェントに許し、エンジニアとクライアント担当者には 403。`delete` と `ClientContactPolicy` の `create`・`update` は4ロールとも拒否する
- [U3] 選択欄の部品は、選んだ値（直前の入力、無ければ `value`）に `selected` が付き、誤りがあるときだけ `aria-invalid="true"` と誤りの文が付く
- [U3] クライアントの詳細から作った案件は、そのクライアントに結ばれる（本文に別の `client_id` を送っても変わらない）。詳細に状態の表記（稼働前・稼働中・終了）と全項目が出て、クライアントの詳細の案件の一覧に出る。編集すると値が変わる
- [U3] 単価レンジの下限が上限より大きい、どちらかが 4294967296、稼働率が0か256、状態が3つ以外なら、誤りの文が出て保存されない。稼働率1・101・255、下限と上限が同じ単価レンジ、単価レンジ 4294967295 は保存できる
- [U3] 案件の画面のルートは 403 の組み合わせを満たす。`ProjectPolicy` の `create`・`update` は U2 の `ClientPolicy` と同じ。エンジニアの `view` は、自分の契約の案件でも 404 のまま
- [U4] 正常系: 案件の詳細から、1月1日〜3月31日・単価600000円・精算幅140〜180時間・支払いサイト30日の `agent_engineer` の契約を登録すると、詳細へ移り、案件名・クライアント名・エンジニアの氏名・組み合わせの表記・期間・「単価（月額・税抜）」・条件、次回更新日と続きを始められる日（どちらも4月1日）が出る。案件の詳細とクライアントの詳細の契約の一覧に出る
- [U4] 1月1日〜3月15日の契約の詳細は、次回更新日が3月16日、続きを始められる日が4月1日。同じ組み合わせの5月1日開始の契約があると、2つの日に加えて、5月1日の契約の開始日とリンクが出る。精算幅の無い契約は「なし（固定の月額）」と出る
- [U4] 規則に反した登録（同じ組み合わせの3月20日開始など）は、操作の例外の文が出て、入力が残り、契約の行の数が変わらない。単価0円は操作の文で拒否される
- [U4] 単価 4294967296、精算幅・支払いサイト 65536、数でない値は、日本語の誤りの文が出て操作を呼ばない。単価 4294967295・支払いサイト 65535 は登録できる
- [U4] エンジニアが1人もいないと、登録の画面に「契約を登録できるエンジニアがいません。」が出て `form` が無い。そのとき送っても誤りの文が出て、契約は増えない
- [U4] 契約の画面のルートは 403 の組み合わせを満たす。`ContractPolicy` の `create` は U2 の `ClientPolicy` と同じ。`delete` は4ロールとも拒否する
- [U5] 正常系: 1月1日〜12月31日の契約を、4月1日から新しい条件・終了日12月31日に変えると、新しい契約の詳細へ移り、旧契約の詳細は3月31日終了で前の条件のまま。新しい終了日を翌年3月31日（延長）や9月30日（短縮）にしても変えられる
- [U5] 4月15日からの条件の変更は、操作の例外の文が出て、どの契約も変わらない
- [U5] 途中終了を9月15日にすると終了日だけが変わり、次回更新日9月16日・続きを始められる日10月1日が出る。今の終了日以降の日は、操作の例外の文が出て変わらない
- [U5] 2つの画面のルートは 403 の組み合わせを満たす。`ContractPolicy` の `update` は U2 の `ClientPolicy` と同じ
- [U6] 正常系: 今日が開始日の前日の契約は、案件・エンジニア・組み合わせ・期間・条件のすべてを直せ、行の数は変わらない。期間を変えずに単価だけ直せる（自分とは重ならない）
- [U6] 契約を読み込んだ後に DB の `engineer_id` を別のエンジニアへ書き換えてから、読み込んだ契約で途中終了・条件の変更・修正を呼ぶと、どれも拒否され、`contracts` の行は数も値も変わらない
- [U6] 今日が開始日の当日か後の契約の修正は、操作の例外の文が出て、何も変わらない。その契約の詳細に「登録内容の修正」のリンクが無く、修正の画面を開くと `form` が無い
- [U6] 直した値が登録の規則に反する（直した先の組み合わせの契約と同じ暦月に掛かる、終了日が開始日より前など）と、操作の例外の文が出て、何も変わらない
- [U6] 開発用のエンジニアの `agent_engineer` の最初の契約を途中終了した後と、`agent_client` の契約を開始前に直した後（今日を起点より前に固定する）に、`artisan db:seed` が終了コード 0 で終わり、契約の行は数も値も変わらず、契約に触らなかったことを示す行が出力される。010 の Seeder のテスト（2回の実行・月が変わった後・途中で止まった後）が、見る点を減らさずに通る
- [U7] エンジニアの一覧に、今日を含む `agent_engineer` か `client_engineer_direct` の契約（どちらか一方だけでも）のあるエンジニアは「稼働中」、今日を含む `agent_client` の契約だけ・期間外の契約だけ・契約が無いエンジニアは「未稼働」と出る。見込みエンジニアの表には、エンジニアに結ばれていない見込みエンジニアだけが出る。どちらも0件なら空状態の文が出る
- [U7] エンジニアの詳細に、スキルシート（無ければ空状態）と、`agent_client` を含む全組み合わせの契約が出て、契約の詳細へのリンクがある。見込みエンジニアの詳細に、氏名・メールアドレス・スキル・プロフィールが出る
- [U7] 2つの詳細のルートは 403 の組み合わせを満たす。エンジニアが3人で契約がそれぞれある一覧を開いても、N+1 の例外にならない
- [U8] エンジニアの「契約」の一覧に、本人の `agent_engineer` と `client_engineer_direct` の契約だけが出て、本人の `agent_client` の契約とほかのエンジニアの契約は出ない。契約が無いとき、`Engineer` の無いエンジニアのロールのユーザーのときは、空状態の文が出る（例外にならない）
- [U8] 本人の契約の詳細に、条件・次回更新日・続きを始められる日・案件名・クライアント名・案件の説明・必要スキル・勤務地・稼働率が出る。テストの案件とクライアントに目印の値を入れた単価レンジ・状態・住所・社内用メモは、どれも出ない。続きの契約のリンクは `engineer.contracts.show` を指す。一覧と詳細を開いても、取り出していない列と N+1 の例外にならない
- [U8] 本人の `agent_client` の契約と、ほかのエンジニアの契約の詳細は 404。2つのルートは、オーナー・エージェント・クライアント担当者に 403、未ログインは `/login` へ
- [U9] `bash scripts/verify.sh --suite laravel-browser` が終了コード 0。開発用の4ユーザーとエンジニアのデータを入れ、エージェントが広い画面で「クライアントを作る → 案件を作る → 開発用のエンジニアの `agent_engineer` と `agent_client` の契約を登録する」を通し、エンジニアが狭い画面で「契約 → 一覧に `agent_engineer` の契約だけが出る → 詳細に単価と次回更新日が出る → `agent_client` の契約の詳細の URL を直に開くと 404」を通す。通った各画面で `PageSmoke::assertClean()` と `Readability::assertClean()` が通る
- [U9] `bash scripts/verify.sh` が全スイート通過で終了コード 0。各 PR の CI の全チェックが成功する

## Idempotence and Recovery

マイグレーションを足さない。開発用の DB は `migrate:fresh --seed` で何度でも作り直せる。生成物の差分が合わなければ `./vendor/bin/sail npm run build` をやり直してコミットする。中断したら、この ExecPlan の作業ブランチ（PR を分けたときはその PR のブランチ）のワークツリーで、`git status` が空なことと `Progress` と `git log` を照合し、`execplan-run` の手順 8 で再開する。

## Artifacts and Notes

（実装中に重要な出力を書く）

## Interfaces and Dependencies

依存パッケージは足さない。ルート（すべて `auth` の中。エージェントとオーナーは `/agent/…`、エンジニアは `/engineer/…`）:

    agent.clients.{index,create,store,show,edit,update}          /agent/clients…
    agent.clients.projects.{create,store}                         /agent/clients/{client}/projects…
    agent.clients.projects.{show,edit,update}                     /agent/projects/{project}…
    agent.clients.contracts.{create,store}                        /agent/projects/{project}/contracts…
    agent.clients.contracts.{show,edit,update}                    /agent/contracts/{contract}…（edit・update は開始前の修正）
    agent.clients.contracts.terms.{edit,update}                   /agent/contracts/{contract}/terms（条件の変更）
    agent.clients.contracts.early-end.{edit,update}               /agent/contracts/{contract}/early-end（途中終了）
    agent.engineers.{index,show}、agent.engineers.leads.show      /agent/engineers…、/agent/engineer-leads/{engineerLead}
    engineer.contracts.{index,show}                               /engineer/contracts…

操作とメソッド:

    App\Actions\CorrectContract::handle(Contract $contract, Project $project, Engineer $engineer, ContractPartyType $partyType,
        CarbonInterface $startDate, CarbonInterface $endDate, ContractTerms $terms): Contract   // 読み直した契約
    Contract::nextRenewalDate(): CarbonImmutable          // 終了日の翌日（4.3）
    Contract::earliestFollowingStartDate(): CarbonImmutable  // 続きを始められる日（4.3）
    ProjectStatus::label(): string、ContractPartyType::label(): string

Policy: `ClientPolicy`・`ProjectPolicy`・`ContractPolicy` に `create(User $user): bool` と `update(User $user, <モデル> $model): bool`。部品は `resources/views/components/` に、表・選択欄・複数行の入力欄・通知表示・項目の並びを足す。

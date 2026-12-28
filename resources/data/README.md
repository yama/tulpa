# 同梱のデータ

## japanese-holidays.csv（国民の祝日・休日の一覧）

年間カレンダーが読む祝日の一覧（読むのは `App\Services\JapaneseHolidays`）。本番で外部へ取りに行かず、このファイルを年に1回更新する。

- 出典: 「国民の祝日について」（内閣府）<https://www8.cao.go.jp/chosei/shukujitsu/gaiyou.html>、[PDL1.0](https://www.digital.go.jp/resources/open_data/public_data_license_v1.0)
- 取得元: <https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv>
- 取得日: 2026-12-28（取得元の更新日時は 2026-02-02）
- 収録: 1955年から2027年（見出し1行と、祝日・休日の1,067行）
- 加工したこと: Tulpa が、文字コードを CP932 から UTF-8 へ、改行を CRLF から LF へ変えた。行・列・並びは変えていない

### 利用条件

このファイルは、リポジトリの `LICENSE` の対象ではない。公共データ利用規約（第1.0版。PDL1.0）が適用されると解釈して使う。PDL1.0 は、出典と、加工したことと加工した主体を書けば、複製・再配布・商用利用を許す。画面にも出典を出す。

解釈の根拠（2026-12-28 に確認）:

- 内閣府の[利用規約](https://www.cao.go.jp/notice/rule.html)は、別の表記が無い限り PDL1.0 を適用する。別の利用ルールが適用されるコンテンツの一覧に、祝日のページは無い。公開元のページにも、別の表記は無い
- 規約の対象の「内閣府ホームページ」は、[このホームページについて](https://www.cao.go.jp/notice.html)に「内閣府が運営するウェブサイトを指していますが、説明にドメインの明記がある場合は、その範囲に限ります」とある。利用規約の説明にドメインの明記は無いので、`www8.cao.go.jp` も含まれると読んだ。`www8` を含むと名指しした文は無い

### 更新の手順

翌年分は、毎年2月に公開元へ載る。載ったら次を行う。

1. 新しい空のディレクトリへ取得し、文字コードと改行だけを変えて置き換える（リポジトリのルートで実行する）

   ```bash
   work=$(mktemp -d)
   curl -fsSL -o "$work/syukujitsu.csv" https://www8.cao.go.jp/chosei/shukujitsu/syukujitsu.csv
   iconv -f CP932 -t UTF-8 "$work/syukujitsu.csv" | sed 's/\r$//' > "$work/japanese-holidays.csv"
   mv "$work/japanese-holidays.csv" resources/data/japanese-holidays.csv
   ```

2. `git diff` で、差分が新しい年の行の追加だけかを見る。過去の行が変わっていたら、公開元の説明を確かめてから取り込む
3. 公開元の利用条件が変わっていないかを確かめ、上の取得日・更新日時・収録・行数を直す
4. `./vendor/bin/sail test tests/Unit/JapaneseHolidaysTest.php` で、一覧を読めることを確かめる。書式が変わっていれば例外になる

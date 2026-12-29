{{--
    送信の本文が PHP の post_max_size を超えたとき（ExecPlan 022 U2。hosting-and-operations-constraints.md「3.3」）。PHP が本文を捨て、どの画面から
    送られたかの処理にも入らない。ファイルを送る画面は稼働報告の提出だけなので、その上限を出す。ホーム画面から開くと、ブラウザの「戻る」は無い
    （ui-and-screen-design.md「5.4」）
--}}
@use('App\Actions\WorkReportFileLimit')
<x-layouts::error :heading="__('Payload Too Large')">
    <p>ファイルが大きすぎて、受け取れませんでした。何も保存していません。</p>
    <p>最初の画面から、もう一度開いてください。1つ {{ app(WorkReportFileLimit::class)->label() }} までのファイルを選び直し、稼働報告の合計など、ほかの欄も入れ直してください。</p>
</x-layouts::error>

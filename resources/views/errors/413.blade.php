{{--
    送信の本文が PHP の post_max_size を超えたとき（ExecPlan 022 U2。hosting-and-operations-constraints.md「3.3」）。PHP が本文を捨て、どの画面から
    送られたかの処理にも入らない。ログインして
    ファイルを送る画面は稼働報告の提出だけなので、その上限を出す。ホーム画面から開くと、ブラウザの「戻る」は無い
    （ui-and-screen-design.md「5.4」）。
    登録フォームへの送信だけは、送り先の URL で見分け、フォームへ戻る案内にする（ExecPlan 031 U4。ログインしない人が送るので、最初の画面へは
    案内しない）。フォームが閉じていれば、フォームがあることを出さない。ルートが決まる前に出る画面なので、名前でなくパスで比べる
--}}
@use('App\Actions\EngineerLeadFileLimit')
@use('App\Actions\WorkReportFileLimit')
@use('App\Http\Requests\EngineerRegistrationRequest')
@use('App\Services\EngineerRegistrationSettings')
@php
    $registration = app(EngineerRegistrationSettings::class);
    $isRegistration = request()->isMethod('POST') && request()->is(Route::getRoutes()->getByName('engineer-registration.store')->uri()) && $registration->isOpen();
@endphp
@if ($isRegistration)
<x-layouts::error :heading="__('Payload Too Large')" :home="false">
    @php($fileLimit = app(EngineerLeadFileLimit::class))
    <p>送られた内容が大きすぎて、受け取れませんでした。登録していません。</p>
    <p>{{ $fileLimit->kilobytes === 0 ? EngineerRegistrationRequest::FILE_UNAVAILABLE : '付けられるファイルは、1つ '.$fileLimit->label().' までです。小さいファイルに替えるか、ファイルを付けずに登録してください。' }}</p>
    <p>入力した内容は残っていません。登録フォームを開いて、入力し直してください。</p>
    <p><x-link :href="$registration->url('engineer-registration.create')">登録フォームを開く</x-link></p>
</x-layouts::error>
@else
<x-layouts::error :heading="__('Payload Too Large')">
    <p>ファイルが大きすぎて、受け取れませんでした。何も保存していません。</p>
    <p>最初の画面から、もう一度開いてください。1つ {{ app(WorkReportFileLimit::class)->label() }} までのファイルを選び直し、稼働報告の合計など、ほかの欄も入れ直してください。</p>
</x-layouts::error>
@endif

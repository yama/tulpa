{{--
    記録済みの日付・契約・作業開始・作業終了を、理由を付けて直す画面（ExecPlan 015 U3。work-record-and-report-design.md「3.6」「4」）。
    開いた時点の値も隠し欄で送り、別の画面で先に直されていれば操作が拒否する。誤りで開き直したときも、最初に開いた時点の値のまま送る
    （今の値に替えると、間に入った修正を気づかずに上書きできてしまう）。
    autocomplete="off" は、読み込み直したときにブラウザが直前の値を入力欄に戻さないようにする（戻すと、開いた時点の値だけが新しくなり、
    間に入った修正を見せないまま上書きできてしまう。ExecPlan 021 U3）
--}}
@use('App\Http\Requests\ClientRequest')
@use('App\Http\Requests\CorrectWorkRecordRequest')
@use('App\View\WorkRecordDisplay')
<x-layouts::app title="記録を直す">
    <x-page heading="記録を直す">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <form method="POST" action="{{ route('engineer.work-records.update', $record) }}" autocomplete="off" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ CorrectWorkRecordRequest::OPENED_KEY }}" value="{{ \App\View\FieldValue::for(CorrectWorkRecordRequest::OPENED_KEY, $openedKey) }}">
            <x-stack>
                <x-select name="contract_id" label="契約" :options="WorkRecordDisplay::contractOptions($contracts)" :value="$record->contract_id" required />
                <x-input name="work_date" label="日付" type="date" :value="$record->work_date->toDateString()" required />
                <x-input name="start_time" label="作業開始" type="time" :value="WorkRecordDisplay::timeValue($record->start_time)" required />
                <x-input name="end_time" label="作業終了" type="time" :value="WorkRecordDisplay::timeValue($record->end_time)" required />
                <x-textarea name="reason" label="修正理由" :maxlength="ClientRequest::TEXT_MAX" required />
                <x-button>修正を記録する</x-button>
            </x-stack>
        </form>
        <p>直す前と後の値と修正理由は、修正履歴に残ります。</p>
        <p>誤って足した区間は、作業開始と作業終了を同じ時刻にすると、0分になります。</p>
        <x-work-record-notes />
        <p><x-link :href="route('engineer.work-records.show', $record)">稼働記録へ戻る</x-link></p>
    </x-page>
</x-layouts::app>

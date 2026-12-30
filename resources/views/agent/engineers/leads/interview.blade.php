{{--
    見込みエンジニアの初回面談の、候補日時と確定日時を記録する画面（ExecPlan 029 U2。access-control-and-roles.md「6.11」）。1人につき1件。
    画面を開いた時点の記録を隠し欄で送り、間に入ったほかの人の変更を上書きしない
--}}
@use('App\Http\Requests\SaveInterviewScheduleRequest')
<x-layouts::app title="初回面談の日時">
    <x-page heading="初回面談の日時">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p>日程が変わったら、書き換えてください。空にして保存すると、記録が消えます。前の値は残りません。</p>
        <form method="POST" action="{{ route('agent.engineers.leads.interview.update', $lead) }}" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ SaveInterviewScheduleRequest::OPENED_KEY }}" value="{{ $openedKey }}">
            <x-stack>
                <x-textarea name="interview_candidates" label="面談の候補日時（任意）" :value="$lead->interview_candidates" :hint="'例: 1/12 午後、1/14 10時から。'.SaveInterviewScheduleRequest::CANDIDATES_MAX.'文字まで。健康状態、信条、家族のことなど、紹介の判断に要らない情報は書かないでください。'" />
                <x-input name="interview_scheduled_at" label="面談の確定日時（任意）" type="datetime-local" :value="$lead->interview_scheduled_at?->format(SaveInterviewScheduleRequest::FORMAT)" />
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">見込みエンジニアの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>

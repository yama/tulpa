{{--
    面談のリマインダーの送り方を変える画面（ExecPlan 038 U3。access-control-and-roles.md「6.20」）。選ぶ前に、それぞれの宛先と、送る文の見本を見せる。
    画面を開いた時点の送り方を隠し欄で送り、間に入ったほかの人の変更を上書きしない
--}}
@use('App\Enums\InterviewReminderMode')
@use('App\Http\Requests\SaveInterviewReminderModeRequest')
@use('App\View\AgentDisplay')
@use('App\View\EngineerLeadDisplay')
<x-layouts::app title="リマインダーの送り方の変更">
    <x-page heading="リマインダーの送り方の変更">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="面談の確定日時">{{ EngineerLeadDisplay::dateTime($lead->interview_scheduled_at) }}</x-description-list.item>
                <x-description-list.item term="今の送り方">{{ $lead->reminder_mode->label() }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p>保存しても、その場ではメールを送りません。この後に送るリマインダーが、選んだ送り方になります。もう自動で送った面談には、送り方を変えても、自動では送り直しません。面談の前日と当日は、面談の時刻の前まで、詳細から手で送れます。</p>
        @foreach ($choices as ['recipient' => $recipient, 'sample' => $sample])
            <x-section :heading="$recipient->mode->label()">
                @if ($recipient->mode === InterviewReminderMode::Lead)
                    <p>登録フォームに入力されたメールアドレスへ送ります。アドレスが打ち間違いだと、会社名と面談の日時が他人に届きます。</p>
                @endif
                @if ($sample === null)
                    <p>{{ $recipient->refusal?->message() }}</p>
                    <p>設定（.env）に、次の足りない所か違う所があります。</p>
                    <x-message-list :items="$recipient->problems" />
                @else
                    <x-card>
                        <x-description-list>
                            {{-- 担当者のメールアドレスは、ほかのエージェントに見せない（出すと決めてあるのは、オーナーの画面だけ。access-control-and-roles.md「6.12」） --}}
                            <x-description-list.item term="宛先">
                                @if ($recipient->mode === InterviewReminderMode::Lead)
                                    {{ $recipient->address }}（本人）
                                @elseif ($recipient->agent !== null)
                                    担当者の{{ AgentDisplay::name($recipient->agent) }}
                                @else
                                    {{ $recipient->address }}（{{ $recipient->fallback?->because() }}、共有アドレス）
                                @endif
                            </x-description-list.item>
                            <x-description-list.item term="件名の見本">{{ $sample['subject'] }}</x-description-list.item>
                            <x-description-list.item term="文の見本" multiline>{{ $sample['body'] }}</x-description-list.item>
                        </x-description-list>
                    </x-card>
                @endif
            </x-section>
        @endforeach
        <p>見本は、面談の当日に届く文です。前日に手で送ると「本日」が「明日」になります。@if ($lead->interview_scheduled_at === null)面談の確定日時が無いので、明日の 10:00 の面談を例にしています。@endif</p>
        <form method="POST" action="{{ route('agent.engineers.leads.interview-reminder.mode.update', $lead) }}" novalidate>
            @csrf
            @method('PUT')
            <input type="hidden" name="{{ SaveInterviewReminderModeRequest::OPENED_KEY }}" value="{{ $openedKey }}">
            <x-stack>
                <x-select :name="EngineerLeadDisplay::REMINDER_MODE_FIELD" label="リマインダーの送り方" :options="EngineerLeadDisplay::reminderModeOptions()" :value="$lead->reminder_mode->value" required />
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">見込みエンジニアの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>

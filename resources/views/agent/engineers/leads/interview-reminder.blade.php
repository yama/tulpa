{{--
    面談のリマインダー（ExecPlan 038 U1〜U3。access-control-and-roles.md「6.20」）。送るボタンと、押す前に分かる宛先か、送れない理由と、送った記録を
    新しい順に出す。画面を開いたときの内容を表す文字列を一緒に送り、変わっていたら断る（SendInterviewReminder）
--}}
@use('App\Enums\InterviewReminderMode')
@use('App\Enums\InterviewReminderRefusal')
@use('App\Http\Controllers\Agent\EngineerLeadInterviewReminderController')
@use('App\Services\DemoMode')
@use('App\View\AgentDisplay')
@use('App\View\EngineerLeadDisplay')
<x-section :heading="EngineerLeadDisplay::INTERVIEW_REMINDER">
    <p>今の送り方は「{{ $lead->reminder_mode->label() }}」です。</p>
    @if ($reminder->refusal !== null)
        <p>{{ $reminder->refusal->message() }}</p>
        @if ($reminder->problems !== [])
            @unless (in_array(DemoMode::SENDING_REFUSAL, $reminder->problems, true))
                <p>設定（.env）に、次の足りない所か違う所があります。</p>
            @endunless
            <x-message-list :items="$reminder->problems" />
        @endif
    @else
        <form method="POST" action="{{ route('agent.engineers.leads.interview-reminder.store', $lead) }}">
            @csrf
            <input type="hidden" name="{{ EngineerLeadInterviewReminderController::OPENED_FIELD }}" value="{{ $reminder->openedKey }}">
            <x-stack>
                @if ($reminder->recipient->mode === InterviewReminderMode::Lead)
                    <p>本人（{{ $reminder->recipient->address }}）へ、{{ EngineerLeadDisplay::dateTime($lead->interview_scheduled_at) }} の面談の予定があることを、メールで知らせます。</p>
                @elseif ($reminder->recipient->agent !== null)
                    <p>担当者の{{ AgentDisplay::name($reminder->recipient->agent) }}へ、{{ EngineerLeadDisplay::dateTime($lead->interview_scheduled_at) }} の面談の予定があることを、メールで知らせます。</p>
                @else
                    <p>{{ $reminder->recipient->fallback?->because() }}、共有アドレスへ、{{ EngineerLeadDisplay::dateTime($lead->interview_scheduled_at) }} の面談の予定があることを、メールで知らせます。</p>
                @endif
                <x-button variant="secondary">リマインダーを送る</x-button>
            </x-stack>
        </form>
    @endif
    @if ($reminder->refusal !== InterviewReminderRefusal::Registered)
        <p><x-link :href="route('agent.engineers.leads.interview-reminder.mode.edit', $lead)">リマインダーの送り方を変える</x-link></p>
    @endif
    @forelse ($reminderMails as $mail)
        <x-card>
            <x-description-list>
                <x-description-list.item term="送り先">{{ $mail->type->label() }}</x-description-list.item>
                <x-description-list.item term="どの面談か">{{ EngineerLeadDisplay::dateTime($mail->interview_scheduled_at) }} の面談</x-description-list.item>
                <x-description-list.item term="日時">{{ EngineerLeadDisplay::dateTime($mail->recorded_at) }}</x-description-list.item>
                <x-description-list.item term="結果">{{ EngineerLeadDisplay::mailResult($mail) }}</x-description-list.item>
                <x-description-list.item term="送った人">{{ $mail->sentBy === null ? '自動' : AgentDisplay::name($mail->sentBy) }}</x-description-list.item>
            </x-description-list>
        </x-card>
    @empty
        <p>{{ EngineerLeadDisplay::NOT_RECORDED }}</p>
    @endforelse
</x-section>

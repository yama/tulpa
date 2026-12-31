{{--
    面談のリマインダー（ExecPlan 038 U1。access-control-and-roles.md「6.20」）。送るボタンと、押す前に分かる宛先か、送れない理由と、送った記録を
    新しい順に出す。画面を開いたときの内容を表す文字列を一緒に送り、変わっていたら断る（SendInterviewReminder）
--}}
@use('App\Http\Controllers\Agent\EngineerLeadInterviewReminderController')
@use('App\View\AgentDisplay')
@use('App\View\EngineerLeadDisplay')
<x-section :heading="EngineerLeadDisplay::INTERVIEW_REMINDER">
    @if ($reminder->refusal !== null)
        <p>{{ $reminder->refusal->message() }}</p>
        @if ($reminder->problems !== [])
            <p>設定（.env）に、次の足りない所か違う所があります。</p>
            <x-message-list :items="$reminder->problems" />
        @endif
    @else
        <form method="POST" action="{{ route('agent.engineers.leads.interview-reminder.store', $lead) }}">
            @csrf
            <input type="hidden" name="{{ EngineerLeadInterviewReminderController::OPENED_FIELD }}" value="{{ $reminder->openedKey }}">
            <x-stack>
                @if ($reminder->agent !== null)
                    <p>担当者の{{ AgentDisplay::name($reminder->agent) }}へ、{{ EngineerLeadDisplay::dateTime($lead->interview_scheduled_at) }} の面談の予定があることを、メールで知らせます。</p>
                @else
                    <p>{{ $reminder->fallback?->because() }}、共有アドレスへ、{{ EngineerLeadDisplay::dateTime($lead->interview_scheduled_at) }} の面談の予定があることを、メールで知らせます。</p>
                @endif
                <x-button variant="secondary">リマインダーを送る</x-button>
            </x-stack>
        </form>
    @endif
    @forelse ($reminderMails as $mail)
        <x-card>
            <x-description-list>
                <x-description-list.item term="送り先">{{ $mail->type->label() }}</x-description-list.item>
                <x-description-list.item term="どの面談か">{{ EngineerLeadDisplay::dateTime($mail->interview_scheduled_at) }} の面談</x-description-list.item>
                <x-description-list.item term="日時">{{ EngineerLeadDisplay::dateTime($mail->recorded_at) }}</x-description-list.item>
                <x-description-list.item term="結果">{{ EngineerLeadDisplay::mailResult($mail) }}</x-description-list.item>
                @if ($mail->sentBy !== null)
                    <x-description-list.item term="送った人">{{ AgentDisplay::name($mail->sentBy) }}</x-description-list.item>
                @endif
            </x-description-list>
        </x-card>
    @empty
        <p>{{ EngineerLeadDisplay::NOT_RECORDED }}</p>
    @endforelse
</x-section>

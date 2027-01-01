{{--
    受付完了メールを送り直すボタンか、送り直せない理由（ExecPlan 033 U3。access-control-and-roles.md「6.15」）。正式登録済みの人と、受付完了メールの
    記録が無い人には、どちらも出さない。画面を開いたときの記録の id を一緒に送り、先に送り直されていたら断る（ResendRegistrationAcknowledgement）
--}}
@use('App\Actions\ResendRegistrationAcknowledgement')
@use('App\Services\DemoMode')
@use('App\Enums\EngineerLeadMailType')
@use('App\Http\Controllers\Agent\EngineerLeadAcknowledgementController')
@php($latestAcknowledgement = $mails->firstWhere('type', EngineerLeadMailType::RegistrationAcknowledgement))
@if ($engineer === null && $latestAcknowledgement !== null)
    @if ($resendProblems !== [])
        <p>{{ ResendRegistrationAcknowledgement::UNSENDABLE }}{{ in_array(DemoMode::SENDING_REFUSAL, $resendProblems, true) ? '' : '設定（.env）に、次の足りない所か違う所があります。' }}</p>
        <x-message-list :items="$resendProblems" />
    @elseif ($latestAcknowledgement->isSending())
        <p>{{ ResendRegistrationAcknowledgement::SENDING }}</p>
    @else
        <form method="POST" action="{{ route('agent.engineers.leads.acknowledgement.store', $lead) }}">
            @csrf
            <input type="hidden" name="{{ EngineerLeadAcknowledgementController::SEEN_FIELD }}" value="{{ $latestAcknowledgement->id }}">
            <x-stack>
                <p>登録フォームに入力されたメールアドレスへ、登録したときと同じ文を送ります。</p>
                <x-button variant="secondary">受付完了メールを送り直す</x-button>
            </x-stack>
        </form>
    @endif
@endif

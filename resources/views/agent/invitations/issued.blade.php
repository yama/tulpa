{{--
    発行か再発行した登録リンク（ExecPlan 023 U1・U2、024 U1、030 U1。access-control-and-roles.md「6.7」「6.8」「6.12」）。どの種類の招待も使う。送信への応答として、1回だけ出す。
    メールを送った結果（$mail。App\Enums\InvitationMailOutcome）は、リンクの下に出す（ExecPlan 035 U1。同「6.17」）。再発行は、まだメールを送らないので渡さない（U2）。
    リンクを写す操作を狭い画面で送らずに押せるよう、上に置く。リンクの URL は、本番では APP_URL から作る（App\Services\LinkIssuance）
--}}
@inject('links', 'App\Services\LinkIssuance')
<x-layouts::app title="登録リンク">
    <x-page heading="登録リンクを作りました">
        <x-card>
            <x-stack>
                <x-copyable label="登録リンク" button="リンクを写す">{{ $links->url('invitations.show', ['token' => $issued->token]) }}</x-copyable>
                @isset($mail)
                    <p><strong>{{ $mail->summary() }}</strong>{{ $mail->reason() }}</p>
                @endisset
                @if (($mail ?? null) === \App\Enums\InvitationMailOutcome::Sent)
                    <p>メールが届くことを、本人に伝えてください。届かないときは、上のリンクを写して、普段の連絡手段で本人に送ってください。</p>
                @else
                    <p>画面を閉じる前に上のリンクを写して、普段の連絡手段で本人に送ってください。</p>
                @endif
                <p>このリンクは、この画面でしか見られません。{{ \App\View\InvitationDisplay::lostLinkGuide($issued->invitation) }}</p>
                @if ($issued->invitation->version > 1)
                    <p>前に渡したリンクは、もう使えません。</p>
                @endif
                @if (($scope = \App\View\InvitationDisplay::scopeNotice($issued->invitation)) !== null)
                    <p>{{ $scope }}</p>
                @endif
                <p>登録に1回だけ使えます。開いた人が登録できるので、本人のほかには送らないでください。</p>
            </x-stack>
        </x-card>
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $issued->invitation->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $issued->invitation->email }}</x-description-list.item>
                <x-description-list.item term="リンクの期限">{{ $issued->invitation->expires_at->format('Y-m-d H:i') }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p><x-link :href="\App\View\InvitationDisplay::backUrl($issued->invitation)">{{ \App\View\InvitationDisplay::backLabel($issued->invitation) }}</x-link></p>
    </x-page>
</x-layouts::app>

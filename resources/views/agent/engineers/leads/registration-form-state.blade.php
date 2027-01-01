{{--
    登録フォームの設定の状態（ExecPlan 028）。閉じている・設定の値が違う・どれが足りないかと、公開中ならその URL を出す。公開中で、添えるファイルを
    受け取れないとき（PHP の設定か、合計の上限）は、そのことも出す（ExecPlan 031 U4）。
    公開中なら、新規登録の通知の宛先か、送らないことと理由も出す（ExecPlan 033 U1）。
    デモの間は、設定によらず閉じているので、そのことだけを出す（ExecPlan 040 U2）
--}}
@if (app(\App\Services\DemoMode::class)->isActive())
    <p>登録フォームは、デモの間は閉じています。デモをリセットすると、設定のとおりに戻ります。</p>
@elseif ($registrationSettings->isSwitchedOff())
    <p>登録フォームは閉じています。</p>
@elseif (($problems = $registrationSettings->problems()) !== [])
    <p>登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。</p>
    <x-message-list :items="$problems" />
@else
    <p>登録フォームを公開しています: <x-link :href="$registrationSettings->url('engineer-registration.create')">{{ $registrationSettings->url('engineer-registration.create') }}</x-link></p>
    @if (! $canReceiveFile)
        <p>登録フォームで、ファイルを受け取れません。Tulpa を設置した人に、PHP の設定（file_uploads・max_file_uploads・upload_max_filesize・post_max_size）を確かめてもらってください。ファイルを付けない登録には影響しません。</p>
    @endif
    @if ($isRegistrationFileFull)
        @include('agent.engineers.leads.registration-file-full')
    @endif
    @php($noticeProblems = $noticeSettings->problems())
    <x-card>
        <x-description-list>
            <x-description-list.item term="新規登録の通知">
                @if ($noticeProblems === [])
                    {{ $noticeSettings->address() }} へメールで送ります。
                @else
                    <p>新しい登録があっても、通知のメールを送りません。設定（.env）に、次の足りない所か違う所があります。</p>
                    <x-message-list :items="$noticeProblems" />
                @endif
            </x-description-list.item>
        </x-description-list>
    </x-card>
@endif

{{--
    全員のパスワードの再設定の記録と、代わりに再設定リンクを出すボタン（ExecPlan 026 U4。access-control-and-roles.md「6.9」）。オーナーだけが開ける。
    オーナーの分は記録だけを出す（リンクはサーバーの端末から出す）。リンクを出せない設定では、ボタンの代わりに理由を出す。
    送信には、この画面が見せた版（代わりに出した最後の記録。無ければ空）を付ける
--}}
<x-layouts::app title="パスワードの再設定">
    <x-page heading="パスワードの再設定">
        <x-form-error :name="\App\Http\Controllers\Owner\PasswordResetLinkController::ACTION_ERROR" />
        @if ($linkRefusal !== null)
            <x-form-error name="link" :text="$linkRefusal" />
            <p>それまでは、この画面から再設定リンクを出せません。前に出したリンクは、期限まで使えます。</p>
        @else
            <p>パスワードを忘れて、再設定のメールも受け取れない人に、代わりに再設定リンクを出せます。新しく出すと、その人の前のリンクは使えなくなります。</p>
        @endif
        <p>オーナーの再設定リンクは、サーバーの端末から出します。</p>

        @foreach ($users as $user)
            @php
                $records = $events->get($user->id, collect());
                $rows = \App\View\PasswordResetDisplay::rows($records);
            @endphp
            <x-card>
                <x-stack>
                    <x-description-list>
                        <x-description-list.item term="氏名">{{ \App\View\PasswordResetDisplay::name($user) }}</x-description-list.item>
                        <x-description-list.item term="メールアドレス">{{ $user->email }}</x-description-list.item>
                        <x-description-list.item term="ロール">{{ $user->role->label() }}</x-description-list.item>
                        @foreach ($rows as $term => $value)
                            <x-description-list.item :term="$term">{{ $value }}</x-description-list.item>
                        @endforeach
                    </x-description-list>
                    @if ($rows === [])
                        <p>再設定の記録はありません。</p>
                    @endif
                    @can('issuePasswordResetLink', $user)
                        @if ($linkRefusal === null)
                            <form method="POST" action="{{ route('owner.password-resets.store', $user) }}">
                                @csrf
                                <input type="hidden" name="version" value="{{ \App\View\PasswordResetDisplay::version($records) }}">
                                <x-button variant="secondary" :aria-label="'再設定リンクを出す（'.$user->name.'）'">再設定リンクを出す</x-button>
                            </form>
                        @endif
                    @endcan
                </x-stack>
            </x-card>
        @endforeach
        <p><x-link :href="route('owner.agents.index')">エージェントの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>

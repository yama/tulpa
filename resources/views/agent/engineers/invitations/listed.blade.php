{{--
    招待中の1人と、再発行・取り消しのボタン（ExecPlan 023 U2）。再発行には、この画面が見せた版を付ける。リンクを出せない設定では、
    再発行のボタンを出さない（理由は一覧の画面が出す）。
    ボタンの読み上げの名前には、誰の招待かを入れる（同じ文字のボタンが並ぶため）
--}}
<x-card>
    <x-stack>
        <x-description-list>
            <x-description-list.item term="氏名">{{ $invitation->name }}</x-description-list.item>
            <x-description-list.item term="メールアドレス">{{ $invitation->email }}</x-description-list.item>
            <x-description-list.item term="リンクの期限">{{ $invitation->expires_at->format('Y-m-d H:i') }}{{ $invitation->isExpired() ? '（期限切れ）' : '' }}</x-description-list.item>
        </x-description-list>
        @if ($linkRefusal === null)
            <form method="POST" action="{{ route('agent.engineers.invitations.reissue.store', $invitation->uuid) }}">
                @csrf
                <input type="hidden" name="version" value="{{ $invitation->version }}">
                <x-button variant="secondary" :aria-label="'再発行する（'.$invitation->name.'）'">再発行する</x-button>
            </form>
        @endif
        <form method="POST" action="{{ route('agent.engineers.invitations.destroy', $invitation->uuid) }}">
            @csrf
            @method('DELETE')
            <x-button variant="secondary" :aria-label="'取り消す（'.$invitation->name.'）'">取り消す</x-button>
        </form>
    </x-stack>
</x-card>

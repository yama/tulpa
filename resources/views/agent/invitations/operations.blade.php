{{--
    招待中の1人の、再発行と取り消しのボタン（ExecPlan 023 U2、024 U2、030 U2）。エンジニア・クライアント担当者・エージェントのどの招待でも使う。再発行には、この画面が見せた版を付ける。リンクを出せない設定では、
    再発行のボタンを出さない（理由は一覧の画面が出す）。
    ボタンの読み上げの名前には、誰の招待かを入れる（同じ文字のボタンが並ぶため）
--}}
@if ($linkRefusal === null)
    <x-sending-form :action="$reissueUrl">
        <input type="hidden" name="version" value="{{ $invitation->version }}">
        <x-button variant="secondary" x-bind:disabled="sending" :aria-label="'再発行する（'.$invitation->name.'）'">再発行する</x-button>
    </x-sending-form>
@endif
<form method="POST" action="{{ $cancelUrl }}">
    @csrf
    @method('DELETE')
    <x-button variant="secondary" :aria-label="'取り消す（'.$invitation->name.'）'">取り消す</x-button>
</form>

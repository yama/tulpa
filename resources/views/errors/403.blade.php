{{--
    ロールの範囲外の画面を開いたときの画面（access-control-and-roles.md「6.4」）。
    例外の文言は出さない。/ は自分のロールの入口へ送る。別のロールでログインし直せるよう、ログアウトのボタンを置く
--}}
<x-layouts::guest title="このページは開けません" heading="このページは開けません" :demo-banner="false">
    <p>このページを開く権限がありません。</p>
    <p><x-link :href="url('/')">最初の画面へ戻る</x-link></p>
    <x-logout-button />
</x-layouts::guest>

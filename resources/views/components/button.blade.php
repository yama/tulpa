{{-- フォームを送るボタン。variant は primary（その画面の主な操作）か secondary（ログアウトなどの控えめな操作） --}}
@props(['variant' => 'primary'])
<button {{ $attributes->merge(['type' => 'submit'])->class(match ($variant) {
    'primary' => 'btn btn-primary',
    'secondary' => 'btn btn-outline btn-sm',
}) }}>{{ $slot }}</button>

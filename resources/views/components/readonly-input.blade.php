{{-- 値を見せるだけで直せない入力欄。name を持たないので送られない。パスワードの管理の機能に、何の値かを autocomplete で伝えるときに使う --}}
@props(['label', 'type', 'value'])
<label class="flex flex-col gap-1">
    <span>{{ $label }}</span>
    <input type="{{ $type }}" value="{{ $value }}" readonly {{ $attributes->class(['input w-full']) }}>
</label>

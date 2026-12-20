{{--
    ログイン後の画面のレイアウト。中身は <x-page> に入れる。
    Livewire 4 の既定のレイアウト（layouts::app）でもあり、そのときは title が無いことがある
--}}
<x-layouts::base :title="$title ?? null">
    {{ $slot }}
</x-layouts::base>

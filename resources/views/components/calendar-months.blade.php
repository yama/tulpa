{{-- 年間カレンダーの月の並び。中身は <x-calendar-month>。狭い画面では縦に1列、広い画面では2列に並べる --}}
<div class="grid grid-cols-1 gap-4 md:grid-cols-2">{{ $slot }}</div>

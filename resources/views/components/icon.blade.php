{{-- 項目の文字に添える飾りのアイコン（自作の図形）。意味は文字が伝えるので、読み上げから外す --}}
@props(['name'])
<svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" class="size-5">
    <path d="{{ match ($name) {
        'home' => 'M4 11l8-7 8 7v9h-5v-6H9v6H4z',
        'building' => 'M3 20h18M5 20V4h9v16M14 9h5v11M8 8h3M8 12h3M8 16h3',
        'users' => 'M9 11a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM3 20c0-3.5 2.5-6 6-6s6 2.5 6 6M16 4.2a3.5 3.5 0 0 1 0 6.6M18 14.5c2 .8 3 2.8 3 5.5',
        'user' => 'M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21c0-4 3-7 8-7s8 3 8 7',
        'clock' => 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2',
        'document' => 'M6 3h8l4 4v14H6zM14 3v4h4M9 12h6M9 16h6',
    } }}" />
</svg>

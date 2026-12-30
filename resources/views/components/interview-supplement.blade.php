{{-- 本人の補足1件（ExecPlan 034 U3）。本人のプロフィールと、見込みエンジニアの詳細で共通 --}}
@props(['supplement'])
<x-card>
    <x-description-list>
        <x-description-list.item term="書いた日時">{{ \App\View\EngineerLeadDisplay::dateTime($supplement->logged_at) }}</x-description-list.item>
        <x-description-list.item term="本文" multiline>{{ $supplement->content }}</x-description-list.item>
    </x-description-list>
</x-card>

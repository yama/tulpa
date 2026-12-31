{{--
    本人の補足1件（ExecPlan 034 U3・U4）。本人の画面（own）と、見込みエンジニアの詳細で共通。本文を消したものは、本人には書いた日時と消した日時を、
    エージェントとオーナーには、本人が消したことと日時だけを出す。中身（消す画面へのリンク）は、消せる補足にだけ、呼ぶ側が渡す。
    リンクから届いた文には、本人が書いたかを確かめていない印を付け、消した跡には、消したエージェントかオーナーの氏名を出す（ExecPlan 036 U1・U4。本人の画面には渡さない）
--}}
@props(['supplement', 'own' => false])
@use('App\View\EngineerLeadDisplay')
<x-card>
    @if ($supplement->isFromLink())
        <p>{{ EngineerLeadDisplay::SUPPLEMENT_FROM_LINK }}</p>
    @endif
    @if ($supplement->isErased() && ! $own)
        <p>{{ $supplement->isFromLink() ? $supplement->erasedBy?->name : '本人' }}が {{ EngineerLeadDisplay::dateTime($supplement->erased_at) }} に消した</p>
    @else
        <x-description-list>
            <x-description-list.item :term="$supplement->isFromLink() ? '届いた日時' : '書いた日時'">{{ EngineerLeadDisplay::dateTime($supplement->logged_at) }}</x-description-list.item>
            @if ($supplement->isErased())
                <x-description-list.item term="本文を消した日時">{{ EngineerLeadDisplay::dateTime($supplement->erased_at) }}</x-description-list.item>
            @else
                <x-description-list.item term="本文" multiline>{{ $supplement->content }}</x-description-list.item>
            @endif
        </x-description-list>
    @endif
    {{ $slot }}
</x-card>

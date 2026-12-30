{{--
    見込みエンジニアの詳細の、本人の補足（ExecPlan 034 U3。access-control-and-roles.md「6.16」）。面談メモ（内部メモ）とは見出しを分け、読むだけ（消すのは本人だけ）。
    本人が書けないときは「まだありません」と出さず、その理由を出す（書けるのに書いていない人と見分けるため）。
    正式登録の前は、書かれることが無いので見出しごと出さない。登録の後に書けることは「正式登録」に出す
--}}
@use('App\View\EngineerLeadDisplay')
@if ($engineer !== null)
    <x-section :heading="EngineerLeadDisplay::SUPPLEMENTS">
        @if (! $isShownToEngineer)
            <p>{{ EngineerLeadDisplay::SUPPLEMENTS_NOT_WRITABLE }}</p>
        @elseif ($supplements->isEmpty())
            <x-empty-state>本人の補足はまだありません。</x-empty-state>
        @endif
        @foreach ($supplements as $supplement)
            <x-interview-supplement :$supplement />
        @endforeach
    </x-section>
@endif

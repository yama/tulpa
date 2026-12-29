{{--
    見込みエンジニアの詳細の、面談メモの並び（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。新しい順。
    本文を消したものは、誰がいつ消したかだけを出す。消す入口は、消せる人（書いた人とオーナー）にだけ出す
--}}
@use('App\View\EngineerLeadDisplay')
<x-section heading="面談メモ">
    <p><x-link :href="route('agent.engineers.leads.interview-notes.create', $lead)">面談メモを書く</x-link></p>
    @if ($interviewNotes->isEmpty())
        <x-empty-state>面談メモはまだありません。</x-empty-state>
    @endif
    @foreach ($interviewNotes as $note)
        <x-card>
            @if ($note->isErased())
                <p>{{ $note->erasedBy?->name }}が {{ EngineerLeadDisplay::dateTime($note->erased_at) }} に消した</p>
            @else
                <x-description-list>
                    @include('agent.engineers.leads.interview-notes.items')
                </x-description-list>
                @can('erase', $note)
                    <p><x-link :href="route('agent.engineers.leads.interview-notes.erasure.show', [$lead, $note])">本文を消す画面へ進む</x-link></p>
                @endcan
            @endif
        </x-card>
    @endforeach
</x-section>

{{--
    今日の稼働記録（ExecPlan 013 U3・U4。work-record-and-report-design.md「3.1」「3.5」）。ホームと、契約を選ぶ画面で使う。
    契約（Contract::shownOnEngineerHome と withWorkRecordsOn で読んだもの）ごとに、案件名・クライアント名・今日の区間と合計を出す。
    buttons を付けると、契約ごとに状態に合うボタン（作業中なら作業終了、ほかは作業開始）も出す。
    時刻は精算の明細で作業する時間帯の指定ではないと書き、記録の催促や警告と、契約の条件（単価など）は出さない
--}}
@props(['contracts', 'buttons' => false])
<x-section heading="今日の稼働記録">
    <x-card>
        <x-stack>
            @foreach ($contracts as $contract)
                @if (! $loop->first)
                    <hr>
                @endif
                <x-description-list>
                    <x-description-list.item term="案件">{{ $contract->project->title }}</x-description-list.item>
                    <x-description-list.item term="クライアント">{{ $contract->project->client->name }}</x-description-list.item>
                    <x-description-list.item term="作業開始〜作業終了">
                        @forelse ($contract->workRecords as $record)
                            <p>{{ \App\View\WorkRecordDisplay::segment($record) }}</p>
                        @empty
                            まだ記録がありません
                        @endforelse
                    </x-description-list.item>
                    @if ($contract->workRecords->isNotEmpty())
                        <x-description-list.item term="合計">{{ \App\View\WorkRecordDisplay::total($contract) }}</x-description-list.item>
                    @endif
                </x-description-list>
                @if ($buttons)
                    @if (\App\View\WorkRecordDisplay::isInProgress($contract))
                        <form method="POST" action="{{ route('engineer.work-records.end.store', $contract) }}">
                            @csrf
                            <x-button>作業終了</x-button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('engineer.work-records.start.store', $contract) }}">
                            @csrf
                            <x-button>作業開始</x-button>
                        </form>
                    @endif
                @endif
            @endforeach
            <p>時刻は精算の明細です。作業する時間帯を指定するものではありません。</p>
            <p>記録は後からまとめて入れてもかまいません。今の版では、過去の時刻はまだ入れられません。</p>
        </x-stack>
    </x-card>
</x-section>

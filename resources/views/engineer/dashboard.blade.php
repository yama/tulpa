{{--
    エンジニアのホーム（ExecPlan 013 U3。requirements.md「5.2.1」、work-record-and-report-design.md「3.1」「3.2」「3.5」）。
    契約ごとに今日の区間と合計を出し、契約が1件のときだけ、状態に合うボタン（作業開始か作業終了）を出す。
    時刻は精算の明細で作業する時間帯の指定ではないと書き、記録の催促や警告は出さない。契約の条件（単価など）は出さない
--}}
<x-layouts::app title="ホーム">
    <x-page heading="ホーム">
        <x-form-error :name="\App\View\WorkRecordDisplay::RULE_ERROR" />
        @if ($contracts->isEmpty())
            <x-empty-state>稼働中の契約がありません。</x-empty-state>
        @else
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
                            @if ($contracts->count() === 1)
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
        @endif
    </x-page>
</x-layouts::app>

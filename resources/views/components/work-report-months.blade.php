{{--
    契約の詳細に並べる、稼働記録か稼働報告のある月の一覧（ExecPlan 016 U1、017 U3）。months は WorkReportDisplay::months()、
    route は月の画面のルートの名前（契約と年月を渡す）。エンジニア本人とエージェント用の契約の詳細で使う
--}}
@props(['contract', 'months', 'route'])
@use('App\View\WorkRecordDisplay')
<x-section heading="稼働報告">
    <x-table :headings="['対象月', '状態', '合計']" empty="稼働記録のある月はまだありません。">
        @foreach ($months as $row)
            <tr>
                <td><x-link :href="route($route, [$contract, WorkRecordDisplay::monthValue($row['month'])])">{{ WorkRecordDisplay::month($row['month']) }}</x-link></td>
                <td>{{ $row['statusLabel'] }}</td>
                <td>{{ $row['total'] }}</td>
            </tr>
        @endforeach
    </x-table>
</x-section>

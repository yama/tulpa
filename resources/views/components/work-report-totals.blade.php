{{--
    稼働報告の月の合計の項目（ExecPlan 022 U3。work-record-and-report-design.md「7」）。項目の並び（x-description-list）の中で使う。
    稼働記録の和で出した月と提出前の月は、合計を1つだけ出す。現場指定のファイルで出した月は、手で入れた報告の合計・ファイル（取り出すリンク）・
    稼働記録の合計（記録があれば）を並べる。2つの合計の違いには触れない（様式ごとに数え方が違うのが普通なので）。
    report は file を読んだもの、file-url はファイルを取り出す URL（ファイルの無い月には使わない）。
    エンジニア本人とエージェント用の画面で使う。クライアント担当者には、稼働記録の合計を見せず、ファイルを見せる条件も違うので使わない（ExecPlan 025 U1）
--}}
@props(['report', 'records', 'fileUrl' => null])
@use('App\View\WorkRecordDisplay')
@use('App\View\WorkReportDisplay')
@if ($report?->file === null)
    <x-description-list.item term="月の合計">{{ WorkReportDisplay::total($report, $records) }}</x-description-list.item>
@else
    <x-description-list.item term="報告の合計">{{ WorkRecordDisplay::duration($report->total_minutes) }}</x-description-list.item>
    <x-description-list.item term="現場指定のファイル"><x-link :href="$fileUrl">{{ $report->file->name }}</x-link></x-description-list.item>
    @if ($records->isNotEmpty())
        <x-description-list.item term="稼働記録の合計">{{ WorkRecordDisplay::total($records, WorkRecordDisplay::NOT_ENDED) }}</x-description-list.item>
    @endif
@endif

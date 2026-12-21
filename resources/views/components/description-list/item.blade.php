{{--
    項目の並びの1項目。term は項目の名前、中身（slot）は値。multiline を付けると、値の改行をそのまま出す（社内用メモなど）。
    長い値は折り返す（狭い画面を横に広げない）
--}}
@props(['term', 'multiline' => false])
<div class="flex flex-col gap-1 sm:contents">
    <dt class="font-semibold">{{ $term }}</dt>
    <dd @class(['break-words sm:col-span-2', 'whitespace-pre-line' => $multiline])>{{ $slot }}</dd>
</div>

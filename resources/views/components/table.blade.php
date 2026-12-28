{{--
    表。headings は列の見出し、中身（slot）は行（<tr><td>…</td></tr>）。行が1つも無ければ、表の代わりに empty の文を空状態で出す。
    狭い画面では表だけを横に送る（画面全体を横に広げない）。
    列が多く、もともと横に送る表には wide を付ける。値を語の途中で折らず（案件名や時間が1、2文字ずつの縦長にならない）、長い値だけを、列の幅の上限で折る
--}}
@props(['headings', 'empty', 'wide' => false])
@if ($slot->hasActualContent())
    <div class="overflow-x-auto">
        <table @class(['table', '[&_td]:max-w-60 [&_td]:break-keep [&_td]:break-words' => $wide])>
            <thead>
                <tr>
                    @foreach ($headings as $heading)
                        <th scope="col">{{ $heading }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>{{ $slot }}</tbody>
        </table>
    </div>
@else
    <x-empty-state>{{ $empty }}</x-empty-state>
@endif

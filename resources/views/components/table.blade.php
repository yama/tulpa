{{--
    表。headings は列の見出し、中身（slot）は行（<tr><td>…</td></tr>）。行が1つも無ければ、表の代わりに empty の文を空状態で出す。
    狭い画面では表だけを横に送る（画面全体を横に広げない）
--}}
@props(['headings', 'empty'])
@if ($slot->hasActualContent())
    <div class="overflow-x-auto">
        <table class="table">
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

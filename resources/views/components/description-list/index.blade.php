{{-- 項目の名前と値の並び（詳細の画面）。中身は <x-description-list.item>。広い画面では名前と値を横に並べる。
    狭い画面でも列を指定する（指定しないと、空白の無い長い値の幅まで列が広がり、画面からはみ出す） --}}
<dl class="grid grid-cols-1 gap-4 sm:grid-cols-3">{{ $slot }}</dl>

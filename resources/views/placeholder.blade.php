{{-- 中身をまだ作っていない、ナビゲーションの行き先の画面。見出しはルート（routes/web.php）が渡す --}}
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-empty-state>準備中</x-empty-state>
    </x-page>
</x-layouts::app>

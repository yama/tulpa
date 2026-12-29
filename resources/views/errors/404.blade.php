{{-- ページが無いとき。データの有無と権限の有無を漏らさないよう、理由は分けずに書く（access-control-and-roles.md「6.4」） --}}
<x-layouts::error :heading="__('Not Found')">
    <p>ページが無いか、開けないページです。</p>
</x-layouts::error>

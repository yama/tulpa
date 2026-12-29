{{-- 決めた回数を超えて要求が届いたとき --}}
<x-layouts::error :heading="__('Too Many Requests')">
    <p>短い時間に操作が続いたため、受け付けを止めています。しばらく待ってから、もう一度お試しください。</p>
</x-layouts::error>

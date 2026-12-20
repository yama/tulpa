{{-- 文中や単独で使うリンク --}}
@props(['href'])
<a href="{{ $href }}" class="link">{{ $slot }}</a>

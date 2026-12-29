{{-- 文中や単独で使うリンク --}}
@props(['href'])
<a href="{{ $href }}" {{ $attributes->class('link') }}>{{ $slot }}</a>

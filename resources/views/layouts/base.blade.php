{{--
    HTML の枠。画面は直に使わず、guest か app を使う。
    - CSS だけを Vite でビルドする。Livewire と同梱の Alpine.js はサーバから配信する（@livewireScripts。バンドルしない）
    - 色は daisyUI の意味の色だけを使う。ダークモードは端末の設定に追従するテーマ（resources/css/app.css）
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>{{ $title ?? config('app.name') }}</title>

        @vite('resources/css/app.css')

        @livewireStyles
    </head>
    <body class="min-h-screen bg-base-100 text-base-content">
        {{ $slot }}

        @livewireScripts
    </body>
</html>

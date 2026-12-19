{{--
    最小の共通レイアウト（ExecPlan 006 U6）。生成物（public/build）の検査と Livewire の配信を確かめるためのもの。
    本番品質のレイアウトと UI 部品は ExecPlan 008 で作る。
    - CSS だけを Vite でビルドする。Livewire と同梱の Alpine.js はサーバから配信する（@livewireScripts。バンドルしない）
    - 色は daisyUI の意味の色だけを使う。ダークモードは端末の設定に追従するテーマ（resources/css/app.css）
    - Livewire 4 の既定のレイアウト（layouts::app）の置き場。Blade からは <x-layouts::app> で使う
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

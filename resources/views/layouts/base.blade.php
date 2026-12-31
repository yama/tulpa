{{--
    HTML の枠。画面は直に使わず、guest か app を使う。
    - CSS だけを Vite でビルドする。Livewire と同梱の Alpine.js はサーバから配信する（@livewireScripts。バンドルしない）
    - 色は daisyUI の意味の色だけを使う。ダークモードは端末の設定に追従するテーマ（resources/css/app.css）
    - ホーム画面に追加するためのリンク（ExecPlan 027 U1）は、サブディレクトリの分を付けたパスで書く。asset() や route() の URL は、
      HTTPS をプロキシが終端する環境で http:// になりうるので使わない
    - 下の余白（scroll-pb-28）は、キーボードで移ったボタンが、下部のタブ（端末の安全領域の分を含む）に隠れない所まで画面を送らせるため（ExecPlan 037 U5）
--}}
@php($basePath = request()->getBasePath())
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-pb-28">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">

        <title>{{ $title ?? config('app.name') }}</title>

        <link rel="manifest" href="{{ $basePath }}{{ route('manifest', [], false) }}">
        <link rel="apple-touch-icon" href="{{ $basePath }}/app-icons/apple-touch-icon.png">
        <link rel="icon" href="{{ $basePath }}/favicon.ico" sizes="16x16 32x32 48x48">

        @vite('resources/css/app.css')

        @livewireStyles
    </head>
    <body class="min-h-screen bg-base-100 text-base-content">
        {{ $slot }}

        @livewireScripts
    </body>
</html>

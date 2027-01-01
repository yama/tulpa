{{--
    ログイン後の画面のレイアウト。ヘッダーとナビゲーションを持つ。中身は <x-page> に入れる。
    Livewire 4 の既定のレイアウト（layouts::app）でもあり、そのときは title が無いことがある。
    - ナビゲーションは、広い画面（lg 以上）では左の列、狭い画面では下部のタブ。見えない側は display: none なので、読み上げも片方だけ
    - オーナーだけの画面への入口は、ナビゲーションの項目にせず、ヘッダーに出す（項目はオーナーとエージェントで同じ。ExecPlan 030）
    - タブは fixed でなく sticky にする。画面の下に付いたまま、本文の後ろに自分の高さ（端末の安全領域の分を含む）の
      場所を取るので、本文の最後が隠れない
    - いちばん上に、デモ中の帯を出す（ExecPlan 040）
--}}
@php
    $user = auth()->user();
    $items = \App\View\Navigation::itemsFor($user->role);
    $currentRoute = request()->route()?->getName();
@endphp
<x-layouts::base :title="$title ?? null">
    <div class="flex min-h-screen flex-col">
        <x-demo-banner />
        <header class="flex items-center gap-4 border-b border-base-300 px-6 py-3">
            <p class="font-semibold">{{ config('app.name') }}</p>
            <p class="min-w-0 flex-1 truncate text-right text-sm">{{ $user->name }}</p>
            @can('viewAgents', \App\Models\Invitation::class)
                <x-link :href="route('owner.agents.index')">エージェント</x-link>
            @endcan
            <x-logout-button />
        </header>

        <div class="flex flex-1">
            @if ($items !== [])
                <nav aria-label="メインナビゲーション" class="hidden w-56 shrink-0 border-r border-base-300 lg:block">
                    <ul class="menu sticky top-0 w-full gap-1 p-4">
                        @foreach ($items as $item)
                            <li>
                                <a href="{{ route($item['route']) }}" @if (\App\View\Navigation::isCurrent($item['route'], $currentRoute)) aria-current="page" @endif>
                                    <x-icon :name="$item['icon']" />
                                    {{ $item['label'] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </nav>
            @endif

            <div class="min-w-0 flex-1">{{ $slot }}</div>
        </div>

        @if ($items !== [])
            <nav aria-label="メインナビゲーション" class="dock sticky lg:hidden">
                @foreach ($items as $item)
                    <a href="{{ route($item['route']) }}" @if (\App\View\Navigation::isCurrent($item['route'], $currentRoute)) aria-current="page" @endif>
                        <x-icon :name="$item['icon']" />
                        <span class="dock-label">{{ $item['label'] }}</span>
                    </a>
                @endforeach
            </nav>
        @endif
    </div>
</x-layouts::base>

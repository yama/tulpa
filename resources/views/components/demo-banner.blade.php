{{--
    デモ中の帯（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。共通の枠（layouts/app・layouts/guest）のいちばん上に置く。デモ中でなければ何も出さない。
    DB を読む。読めないときは例外をそのまま通し、帯の無い画面でなく、エラーの画面にする。だから、DB を読まない画面（エラーと再設定リンク）には置かない
--}}
@if (app(\App\Services\DemoMode::class)->isActive())
    <aside aria-label="デモ中のお知らせ" class="bg-warning px-6 py-2 text-sm text-warning-content">
        <p><strong>デモ中</strong> ここに入れたものは、リセットですべて消えます。
            @can('viewAny', \App\Models\DemoRun::class)
                <x-link :href="route('owner.demo.show')">デモの画面を開く</x-link>
            @endcan
        </p>
    </aside>
@endif

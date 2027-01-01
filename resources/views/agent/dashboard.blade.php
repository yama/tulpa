{{--
    エージェントとオーナーの入口（requirements.md「5.3.1」、ui-and-screen-design.md「3.2」）。対応の種類（tasks。App\View\DashboardTasks が、
    出す順に、対応のあるものだけを渡す）ごとに、見出しと中身（agent/dashboard/ の下）を出す。2つ以上あれば、いちばん上に、名前と件数のまとめを
    並べる。1つも無ければ「今日は対応不要です」だけを出し（ExecPlan 039 U1）、
    導入した直後だけ、その下に「はじめに」のリンク（firstSteps。App\View\FirstSteps）を添える（同 U2）。オーナーには、
    デモを始めるボタンも出す（ExecPlan 040 U1）。始められなかった理由は、「はじめに」が無くても、いちばん上に出す
--}}
<x-layouts::app title="ダッシュボード">
    <x-page heading="ダッシュボード">
        <x-form-error :name="\App\Http\Controllers\Owner\DemoController::ERROR" />
        @if ($tasks === [])
            <x-empty-state>今日は対応不要です</x-empty-state>
            @if ($firstSteps !== [])
                <x-section heading="はじめに">
                    <x-link-list :links="$firstSteps" />
                    @can('create', \App\Models\DemoRun::class)
                        <p>架空のサンプルのデータで、先に試すこともできます。リセットすると、今の状態に戻ります。何か1つでも登録した後は、始められません。</p>
                        <form method="POST" action="{{ route('owner.demo.store') }}">
                            @csrf
                            <x-button>デモを始める</x-button>
                        </form>
                    @endcan
                </x-section>
            @endif
        @elseif (count($tasks) > 1)
            <x-section-links label="今日の対応" :links="collect($tasks)->mapWithKeys(fn ($task) => ['#'.$task->key => $task->summary()])" />
        @endif
        @foreach ($tasks as $task)
            <x-section :heading="$task->heading" :id="$task->key">
                @include("agent.dashboard.{$task->key}", $task->data)
            </x-section>
        @endforeach
    </x-page>
</x-layouts::app>

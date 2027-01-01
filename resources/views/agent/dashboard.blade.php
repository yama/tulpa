{{--
    エージェントとオーナーの入口（requirements.md「5.3.1」、ui-and-screen-design.md「3.2」）。対応の種類（tasks。App\View\DashboardTasks が、
    出す順に、対応のあるものだけを渡す）ごとに、見出しと中身（agent/dashboard/ の下）を出す。2つ以上あれば、いちばん上に、名前と件数のまとめを
    並べる。1つも無ければ「今日は対応不要です」だけを出し（ExecPlan 039 U1）、
    導入した直後だけ、その下に「はじめに」のリンク（firstSteps。App\View\FirstSteps）を添える（同 U2）
--}}
<x-layouts::app title="ダッシュボード">
    <x-page heading="ダッシュボード">
        @if ($tasks === [])
            <x-empty-state>今日は対応不要です</x-empty-state>
            @if ($firstSteps !== [])
                <x-section heading="はじめに">
                    <x-link-list :links="$firstSteps" />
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

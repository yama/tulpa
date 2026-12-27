{{--
    エンジニア本人の「プロフィール」（ExecPlan 018 U1。ui-and-screen-design.md「3.1」）。自分のスキルシートを見る。
    まだ無ければ登録への入口を出す。Engineer の無いユーザーは登録できないので、入口の代わりに理由を出す
--}}
<x-layouts::app title="プロフィール">
    <x-page heading="プロフィール">
        <x-section heading="スキルシート">
            @if ($skillSheet !== null)
                @include('engineer.profile.content')
            @else
                <x-empty-state>スキルシートはまだ登録されていません。</x-empty-state>
                @can('create', \App\Models\SkillSheet::class)
                    <p><x-button-link :href="route('engineer.profile.create')">スキルシートを登録する</x-button-link></p>
                @else
                    <p>エンジニアとしての登録がまだ無いので、スキルシートは登録できません。</p>
                @endcan
            @endif
        </x-section>
    </x-page>
</x-layouts::app>

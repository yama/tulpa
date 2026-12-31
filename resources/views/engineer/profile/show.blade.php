{{--
    エンジニア本人の「プロフィール」（ExecPlan 018 U1・U2。ui-and-screen-design.md「3.1」）。自分のスキルシートを見る。あれば編集、
    まだ無ければ登録への入口を出す。Engineer の無いユーザーは登録できないので、入口の代わりに理由を出す。
    自分の登録があれば、登録フォームで送った内容と、面談の補足も出す（ExecPlan 034 U1・U3）。無ければ見出しも出さない。
    スマホのホーム画面に追加する手順もここに置く（ExecPlan 027 U3）。差戻しの通知の設定は、通知を使える設定のときだけ出す（ExecPlan 037 U2）
--}}
<x-layouts::app title="プロフィール">
    <x-page heading="プロフィール">
        <x-form-error :name="\App\Http\Controllers\Engineer\InterviewSupplementErasureController::ERROR" />
        <x-section heading="スキルシート">
            @if ($skillSheet !== null)
                @can('update', $skillSheet)
                    <p><x-button-link :href="route('engineer.profile.edit')">スキルシートを編集する</x-button-link></p>
                @endcan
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

        @if ($submitted !== null)
            @include('engineer.profile.submitted')
            @include('engineer.profile.interview-supplements.listed')
        @endif

        @includeWhen($pushSetting !== null, 'engineer.profile.push')

        <x-section heading="ホーム画面に追加">
            @include('engineer.profile.home-screen')
        </x-section>
    </x-page>
</x-layouts::app>

{{--
    「登録フォームで送った内容」の節（ExecPlan 034 U1）。中身は submitted-items。「プロフィール」では開いたまま出す。スキルシートの登録の画面は
    isCollapsed を渡し、閉じておく（長く書いた人も、すぐ「スキル」の欄に着けるように。ExecPlan 039 U5）
--}}
<x-section heading="登録フォームで送った内容">
    @if ($isCollapsed ?? false)
        <x-disclosure summary="送った内容を読む">
            @include('engineer.profile.submitted-items')
        </x-disclosure>
    @else
        @include('engineer.profile.submitted-items')
    @endif
</x-section>

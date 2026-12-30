{{-- 本人が面談の補足を書く画面（ExecPlan 034 U3。access-control-and-roles.md「6.16」）。何件でも書け、直す操作は無い（本文は消せる）。面談の記録や見込みの状態で、文を変えない --}}
@use('App\Http\Requests\WriteInterviewSupplementRequest')
@use('App\Services\EngineerRegistrationSettings')
<x-layouts::app title="面談の補足を書く">
    <x-page heading="面談の補足を書く">
        <p>面談について、後から伝え足したいことを書けます。書かなくてもかまいません。書くときの目安は、次の3つです。</p>
        <x-message-list :items="['うまく話せなかった点', '補足したい経験', '追加で伝えたい希望条件']" />
        <p>読むのは、エージェントとオーナーです。登録フォームで示した利用目的（{{ EngineerRegistrationSettings::USES }}）の範囲で使います。</p>
        <p>書いても、担当者へ知らせは届きません。書いた後は直せませんが、本文は自分で消せます。足りないことは、もう1件書けます。</p>
        <form method="POST" action="{{ route('engineer.profile.interview-supplements.store') }}" novalidate>
            @csrf
            <x-stack>
                <x-textarea name="content" label="面談の補足" :hint="WriteInterviewSupplementRequest::CONTENT_MAX.'文字まで。健康状態、信条、家族のことなど、紹介の判断に要らない情報は書かないでください。'" required />
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('engineer.profile.index')">プロフィールへ戻る</x-link></p>
    </x-page>
</x-layouts::app>

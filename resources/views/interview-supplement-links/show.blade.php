{{--
    リンクを受け取った人が、面談の補足を書く画面（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。どの見込みのリンクでも同じ文にする。
    氏名・登録内容・前の補足・担当者・状態・面談の記録・送れる残りの通数・期限は出さず、このビューへも渡さない。書くよう急がせる文も書かない。
    autocomplete="off" は、送った後に「戻る」で開いたときに、ブラウザが書いた文を欄に戻さないようにする（同じ端末を使う別の人に見せない）
--}}
@use('App\Actions\InterviewSupplementLinkRules')
@use('App\Http\Requests\WriteInterviewSupplementRequest')
@use('App\Services\EngineerRegistrationSettings')
<x-layouts::guest :title="'面談の補足 - '.$settings->companyName()" heading="面談の補足" wide>
    <p>面談について、後から伝え足したいことを、{{ $settings->companyName() }}へ送れます。書かなくてもかまいません。書くときの目安は、次の3つです。</p>
    <x-message-list :items="['うまく話せなかった点', '補足したい経験', '追加で伝えたい希望条件']" />
    <p>読むのは、{{ $settings->companyName() }}のエージェントとオーナーです。{{ EngineerRegistrationSettings::USES }}のために使います。</p>
    <p><x-link :href="$settings->privacyPolicyUrl()" target="_blank" rel="noopener">プライバシーポリシーを開く（新しいタブ）</x-link></p>
    <p>問い合わせ先: {{ $settings->contact() }}</p>
    <p>このリンクを持つ人は誰でも書けるので、本人が書いたかは確かめていません。</p>
    <p>1つのリンクで送れるのは、{{ InterviewSupplementLinkRules::MAX_SUPPLEMENTS }}通までです。送った文は、この画面では読み直す・直す・消すことができません。</p>
    <form method="POST" action="{{ $action }}" autocomplete="off" novalidate>
        @csrf
        <x-stack>
            <x-textarea name="content" label="面談の補足" :hint="WriteInterviewSupplementRequest::CONTENT_MAX.'文字まで。健康状態、信条、家族のことなど、紹介の判断に要らない情報は書かないでください。'" required />
            <x-button>送る</x-button>
        </x-stack>
    </form>
</x-layouts::guest>

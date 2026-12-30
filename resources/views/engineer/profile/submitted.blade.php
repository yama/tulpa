{{--
    本人が登録フォームで送った内容（ExecPlan 034 U1。access-control-and-roles.md「6.16」）。出してよいのは、この7つだけ。担当者の画面の
    「登録内容」（同意の記録なども並ぶ）とは分ける。入力された URL はリンクにしない。
    スキルは、同じ画面のスキルシートの「スキル」と取り違えないよう、名前を変える
--}}
@use('App\View\EngineerLeadDisplay')
<x-section heading="登録フォームで送った内容">
    <p>読むだけで、ここでは直せません。覚えの無い内容があれば、担当者に伝えてください。</p>
    <x-card>
        <x-description-list>
            <x-description-list.item term="氏名">{{ $submitted->name }}</x-description-list.item>
            <x-description-list.item term="メールアドレス">{{ $submitted->email }}</x-description-list.item>
            <x-description-list.item term="居住地">{{ $submitted->residence ?? '未登録' }}</x-description-list.item>
            <x-description-list.item term="経験年数">{{ EngineerLeadDisplay::yearsOfExperience($submitted->years_of_experience) }}</x-description-list.item>
            <x-description-list.item term="登録時のスキル" multiline>{{ $submitted->skills ?? '未登録' }}</x-description-list.item>
            <x-description-list.item term="希望する働き方" multiline>{{ $submitted->desired_work_style ?? '未登録' }}</x-description-list.item>
            <x-description-list.item term="自由記述メモ" multiline>{{ $submitted->profile_text ?? '未登録' }}</x-description-list.item>
        </x-description-list>
    </x-card>
</x-section>

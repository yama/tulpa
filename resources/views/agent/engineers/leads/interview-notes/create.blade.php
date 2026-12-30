{{-- 見込みエンジニアの面談メモを書く画面（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。何件でも書け、直す操作は無い --}}
@use('App\Http\Requests\WriteInterviewNoteRequest')
<x-layouts::app title="面談メモを書く">
    <x-page heading="面談メモを書く">
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <p>エージェントとオーナーの全員が読めます。エンジニア本人には見せません。書いた後は直せません。本文は、書いた人とオーナーが消せます。</p>
        <form method="POST" action="{{ route('agent.engineers.leads.interview-notes.store', $lead) }}" novalidate>
            @csrf
            <x-stack>
                <x-textarea name="content" label="面談メモ" :hint="WriteInterviewNoteRequest::CONTENT_MAX.'文字まで。健康状態、信条、家族のことなど、紹介の判断に要らない情報は書かないでください。'" required />
                <x-button>保存する</x-button>
            </x-stack>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">見込みエンジニアの詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>

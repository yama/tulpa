{{-- 見込みエンジニアを消す前の確認（ExecPlan 028 U4。access-control-and-roles.md「6.10」）。消せない見込みでは開かない（詳細へ戻す）。
    一緒に消える面談メモの件数も出す（ExecPlan 029 U3）。補足の件数も出す（ExecPlan 036 U1）。
    添えられたファイルも消えることを出す（ExecPlan 031 U1）。登録のメールの記録（ExecPlan 033 U1）と、面談のリマインダーの記録（ExecPlan 038 U1）も一緒に消える --}}
@use('App\View\EngineerLeadDisplay')
<x-layouts::app title="見込みエンジニアの削除">
    <x-page heading="見込みエンジニアの削除">
        <p>次の人の登録内容と、担当者・初回連絡・状態・初回面談・次のアクション期日・登録のメールと面談のリマインダーの記録を消します。消すと、元に戻せません。</p>
        @if ($interviewNoteCount > 0)
            <p>面談メモ{{ $interviewNoteCount }}件も消えます。本文を消したものと、ほかの人が書いたものも含みます。</p>
        @endif
        @if ($supplementCount > 0)
            <p>{{ EngineerLeadDisplay::SUPPLEMENTS }}{{ $supplementCount }}件も消えます。本文を消したものも含みます。</p>
        @endif
        @if ($hasFile)
            <p>添えられた{{ EngineerLeadDisplay::FILE }}のファイルも消えます。</p>
        @endif
        <x-card>
            <x-description-list>
                <x-description-list.item term="氏名">{{ $lead->name }}</x-description-list.item>
                <x-description-list.item term="メールアドレス">{{ $lead->email }}</x-description-list.item>
                <x-description-list.item term="登録日時">{{ EngineerLeadDisplay::dateTime($lead->created_at) }}</x-description-list.item>
            </x-description-list>
        </x-card>
        <form method="POST" action="{{ route('agent.engineers.leads.deletion.destroy', $lead) }}">
            @csrf
            @method('DELETE')
            <x-button>この登録を消す</x-button>
        </form>
        <p><x-link :href="route('agent.engineers.leads.show', $lead)">消さずに詳細へ戻る</x-link></p>
    </x-page>
</x-layouts::app>

{{-- 見込みエンジニアの重複の候補（ExecPlan 028 U4。open-questions.md「2.14」）。1件も無ければ何も出さない。まとめる操作は作らない。前に見送りか保留にした人と分かるよう、
    状態も出す（ExecPlan 029 U1） --}}
@use('App\Services\EngineerLeadDuplicates')
@use('App\View\EngineerLeadDisplay')
@if ($duplicateLeads->isNotEmpty() || $duplicateAccount !== null)
    <x-section heading="重複の候補">
        <p>メールアドレスが同じ登録があります。同じ人かどうかは、内容を見て確かめてください。</p>
        @if ($duplicateLeads->isNotEmpty())
            <x-table wide :headings="['氏名', '登録日時', '状態']">
                @foreach ($duplicateLeads as $duplicate)
                    <tr>
                        <td><x-link :href="route('agent.engineers.leads.show', $duplicate)">{{ $duplicate->name }}</x-link></td>
                        <td>{{ EngineerLeadDisplay::dateTime($duplicate->created_at) }}</td>
                        <td>{{ EngineerLeadDisplay::stateLabel($duplicate) }}</td>
                    </tr>
                @endforeach
            </x-table>
        @endif
        @if ($duplicateAccount !== null)
            @if (($duplicateEngineer = EngineerLeadDuplicates::engineerOf($duplicateAccount)) !== null)
                <p>正式登録済みのエンジニアと同じメールアドレスです。<x-link :href="route('agent.engineers.show', $duplicateEngineer)">そのエンジニアの詳細を見る</x-link></p>
            @else
                <p>登録済みのアカウントと同じメールアドレスです。</p>
            @endif
        @endif
    </x-section>
@endif

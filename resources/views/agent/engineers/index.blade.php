{{--
    エンジニアの一覧（ExecPlan 011 U7。requirements.md「5.3.3」）。エンジニアは稼働中か未稼働かを出す（稼働中は、日本時間の今日を期間に含む
    agent_engineer か client_engineer_direct の契約があること。project-contract-lifecycle.md「4.3」）。
    見込みエンジニアは、まだエンジニアに結ばれていない人だけを出す（ExecPlan 011 の Decision Log）。並べ替え・検索・ページ送りは作らない
    登録フォームの設定の状態は、どの状態でも見込みエンジニアの表と一緒に出す（ExecPlan 028 U1）
--}}
@use('App\View\EngineerLeadDisplay')
<x-layouts::app title="エンジニア">
    <x-page heading="エンジニア">
        <x-section heading="エンジニア">
            <x-table :headings="['氏名', 'メールアドレス', '稼働']" empty="エンジニアはまだ登録されていません。">
                @foreach ($engineers as $engineer)
                    <tr>
                        <td><x-link :href="route('agent.engineers.show', $engineer)">{{ $engineer->user->name }}</x-link></td>
                        <td>{{ $engineer->user->email }}</td>
                        <td>{{ $engineer->isActive() ? '稼働中' : '未稼働' }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <x-section heading="見込みエンジニア">
            <p>登録フォームから入った、正式登録の前の人です。</p>
            @include('agent.engineers.leads.registration-form-state')
            <x-table :headings="['氏名', 'メールアドレス', '登録日時']" empty="正式登録の前の見込みエンジニアはいません。" wide>
                @foreach ($leads as $lead)
                    <tr>
                        <td><x-link :href="route('agent.engineers.leads.show', $lead)">{{ $lead->name }}</x-link></td>
                        <td>{{ $lead->email }}</td>
                        <td>{{ EngineerLeadDisplay::dateTime($lead->created_at) }}</td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>
    </x-page>
</x-layouts::app>

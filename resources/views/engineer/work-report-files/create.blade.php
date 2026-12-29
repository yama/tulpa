{{--
    現場指定のファイルと、手で入れた合計で、稼働報告を提出する画面（ExecPlan 022 U1。work-record-and-report-design.md「7」）。
    稼働記録の合計は、記録があるときだけ、見比べられるように出す（違っていても提出でき、違いには触れない）。
    差し戻された月で、前の提出がファイルなら（previous）、前の合計を入れておき、前のファイルの名前を出す。選ばなければ前のファイルを使う（同 U4）。
    誤りで戻ったときは、合計は欄に残り、ファイルは残らないので、選び直すことを欄の説明で伝える。
    ファイルはクライアント担当者にそのまま渡り、取り出された後は戻せないので、何が渡るかと確かめることを、ファイルを選ぶ欄の前に出す。前のファイルを
    そのまま使うときも、誤りで戻ったときも同じ（ExecPlan 025 U2。同「7」の「提出の前に伝えること」）。
    提出できない月には、入力欄の代わりに理由を出す。どの記録を直すかは、月の稼働報告の画面が示す。
    autocomplete を切るのは、読み込み直したブラウザが、前に入れた合計や、画面を開いた時点の値を残さないようにするため
--}}
@use('App\Http\Requests\WorkReportFileRequest')
@use('App\View\WorkRecordDisplay')
@php($heading = WorkRecordDisplay::month($month).'の稼働報告をファイルで提出')
<x-layouts::app :title="$heading">
    <x-page :heading="$heading">
        <x-form-error :name="WorkRecordDisplay::RULE_ERROR" />
        <x-card>
            <x-description-list>
                <x-description-list.item term="案件">{{ $contract->project->title }}（{{ $contract->project->client->name }}）</x-description-list.item>
                @if ($records->isNotEmpty())
                    <x-description-list.item term="稼働記録の合計">{{ WorkRecordDisplay::total($records, WorkRecordDisplay::NOT_ENDED) }}</x-description-list.item>
                @endif
                @if ($previous !== null)
                    <x-description-list.item term="前の提出のファイル"><x-link :href="route('engineer.contracts.work-reports.file', [$contract, WorkRecordDisplay::monthValue($month)])">{{ $previous->file->name }}</x-link></x-description-list.item>
                @endif
            </x-description-list>
        </x-card>
        @if ($rejection === null)
            <form method="POST" action="{{ route('engineer.contracts.work-report-files.store', [$contract, WorkRecordDisplay::monthValue($month)]) }}" enctype="multipart/form-data" autocomplete="off" novalidate>
                @csrf
                @php($reselect = match (true) {
                    $previous === null => $errors->any() ? '選んだファイルは残っていません。もう一度選んでください。' : '',
                    $errors->any() => '選んだファイルは残っていません。差し替えるときは、もう一度選んでください。選ばなければ、前の提出のファイルをそのまま使います。',
                    default => '選ばなければ、前の提出のファイルをそのまま使います。',
                })
                <input type="hidden" name="{{ WorkReportFileRequest::OPENED_KEY }}" value="{{ $openedKey }}">
                <x-stack>
                    <p>提出すると、クライアント担当者が、現場指定のファイルを取り出せるようになります。ファイルの中身と名前が、そのまま渡ります。</p>
                    <p>日ごとの時間や、作業開始・作業終了の時刻が書かれていれば、それもクライアント担当者に見えます。</p>
                    <p>単価・ほかの案件・報告に要らない個人情報が、ファイルの中身と名前に無いかを、提出の前に確かめてください。</p>
                    <p>ファイルを間違えたときは、エージェントに差戻しを頼むと、クライアント担当者は取り出せなくなります。取り出された後のものは戻せません。</p>
                    <x-file-input name="file" label="現場指定のファイル" hint="PDF（.pdf）か Excel（.xlsx）を1つ。{{ $limit }} まで。{{ $reselect }}" accept=".pdf,.xlsx" :required="$previous === null" />
                    <x-input name="hours" label="報告の合計（時間）" type="number" :value="$previous === null ? null : intdiv($previous->total_minutes, 60)" min="0" required />
                    <x-input name="minutes" label="報告の合計（分）" type="number" :value="$previous === null ? null : $previous->total_minutes % 60" min="0" max="59" required />
                    <p>提出すると、差し戻されるまで、この契約の{{ WorkRecordDisplay::month($month) }}の記録を足すことも変えることもできません。</p>
                    <x-button>提出する</x-button>
                </x-stack>
            </form>
        @elseif ($errors->first(WorkRecordDisplay::RULE_ERROR) !== $rejection)
            <p>{{ $rejection }}</p>
        @endif
        <p><x-link :href="route('engineer.contracts.work-reports.show', [$contract, WorkRecordDisplay::monthValue($month)])">この月の稼働報告を見る</x-link></p>
        <p><x-link :href="route('engineer.contracts.work-report-files.index', $contract)">ほかの月を選ぶ</x-link></p>
    </x-page>
</x-layouts::app>

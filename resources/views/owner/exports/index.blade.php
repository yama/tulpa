{{--
    データの書き出し（ExecPlan 042。access-control-and-roles.md「6.23」）。オーナーだけが開ける。種類ごとに、今の件数とボタンを並べる。
    送っている間にボタンを押せなくする部品（x-sending-form）は使わない。ファイルの保存では画面が移らず、押せないまま残る
--}}
<x-layouts::app title="データの書き出し">
    <x-page heading="データの書き出し">
        <p>データを、種類ごとの CSV ファイルで取り出せます。表計算ソフトで開けます。</p>

        <x-section heading="取り出す前に">
            <x-card>
                <x-stack>
                    <p>ファイルには、氏名やメールアドレスなどの個人情報と、契約の単価が入ります。取り出した後は Tulpa の外にあるので、自分で守り、要らなくなったら消してください。</p>
                    <p>見込みエンジニアと面談の情報は入りません。現場指定のファイルは、名前だけが入ります。</p>
                    <p>バックアップの代わりにはなりません。取り出したファイルから Tulpa へ戻すことはできません。</p>
                    <p>「=」や「+」などで始まる値には、頭に「'」が付くことがあります。表計算ソフトが計算の式として動かすのを防ぐためです。</p>
                </x-stack>
            </x-card>
        </x-section>

        <x-section heading="種類">
            <p>件数が多いと、保存が始まるまで少し待ちます。</p>
            {{-- 狭い画面でも、ボタンが横に隠れず、語の途中で折れないよう、件数は種類の下に出す --}}
            <x-table wide :headings="['種類と件数', '取り出す']" empty="書き出せる種類がありません。">
                @foreach ($sheets as $sheet)
                    <tr>
                        <td>
                            <p>{{ $sheet->label }}</p>
                            <p>{{ number_format($sheet->count()) }}件</p>
                        </td>
                        <td>
                            <form method="POST" action="{{ route('owner.exports.store', $sheet->type) }}">
                                @csrf
                                <x-button variant="secondary" :aria-label="'書き出す（'.$sheet->label.'）'">書き出す</x-button>
                            </form>
                        </td>
                    </tr>
                @endforeach
            </x-table>
        </x-section>

        <p><x-link :href="route('owner.agents.index')">エージェントの一覧へ戻る</x-link></p>
    </x-page>
</x-layouts::app>

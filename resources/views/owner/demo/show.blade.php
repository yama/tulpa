{{--
    デモの画面（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。オーナーだけが、デモ中だけ開ける（デモ中でなければダッシュボードへ移る）。
    メールと通知を送らないことと、ほかの立場で見るときの3人と手順を出す（同 U2）。ログインの手段は足さず、再設定リンクの一覧（ExecPlan 026 U4）へ送る。
    リセットで消える件数を見せ、消えることを確かめた印を付けて送ってもらう。送信には、見せた件数の目印（seen）を付ける。
    印は、誤りで戻ったときも付け直してもらう
--}}
@use('App\Http\Controllers\Owner\DemoController')
@use('App\Http\Requests\ResetDemoRequest')
<x-layouts::app title="デモ">
    <x-page heading="デモ">
        <x-form-error :name="DemoController::ERROR" />
        <p>架空の会社のサンプルのデータで、Tulpa を試せます。分かったらリセットすると、始める前の状態に戻ります。</p>
        <p>始めた日時: {{ $run->started_at->format('Y-m-d H:i') }}</p>

        <p>デモの間は、メールも通知も送っていません。登録フォームも閉じています。</p>

        <x-section heading="ほかの立場で見る">
            <p>サンプルの3人としてログインすると、それぞれの立場の画面を見られます。</p>
            @foreach ($guides as $guide)
                <x-card>
                    <x-description-list>
                        <x-description-list.item term="ロール">{{ $guide->role->label() }}</x-description-list.item>
                        @if ($guide->user === null)
                            <x-description-list.item term="氏名">サンプルの人が見つかりません。</x-description-list.item>
                        @else
                            <x-description-list.item term="氏名">{{ $guide->user->name }}</x-description-list.item>
                            <x-description-list.item term="メールアドレス">{{ $guide->user->email }}</x-description-list.item>
                            <x-description-list.item term="見どころ">{{ $guide->highlight }}</x-description-list.item>
                        @endif
                    </x-description-list>
                </x-card>
            @endforeach
            @if ($linkRefusal === null)
                <p>パスワードは、誰も知りません。次の一覧で、その人の再設定リンクを出してください。リンクを別のブラウザかプライベートウィンドウで開き、パスワードを決めてログインします。同じブラウザでログインすると、あなたのログインが切れます。</p>
            @else
                <x-form-error name="link" :text="$linkRefusal" />
                <p>それまでは、ほかの立場でログインするための再設定リンクを、画面から出せません。</p>
            @endif
            <p><x-link :href="route('owner.password-resets.index')">再設定リンクを出す一覧を開く</x-link></p>
        </x-section>

        <x-section heading="リセット">
            <p>次のものを、すべて消します。サンプルのデータだけでなく、デモの間に登録したものや、書き直したものも消えます。消すと、元に戻せません。本物のデータは、リセットした後に入れてください。</p>
            <x-table :headings="['種類', '始めた直後', '今']" empty="消すものはありません。">
                @foreach ($rows as [$label, $initial, $current])
                    <tr>
                        <td>{{ $label }}</td>
                        <td>{{ number_format($initial) }}</td>
                        <td>{{ number_format($current) }}</td>
                    </tr>
                @endforeach
            </x-table>
            @if ($addedUsers > 0)
                <p>デモを始めた後に登録した人が{{ $addedUsers }}人います。この人たちも消え、ログインできなくなります。</p>
            @endif
            <p>あなたのアカウントとパスワード、サーバーの設定は変わりません。</p>
            <form method="POST" action="{{ route('owner.demo.destroy') }}">
                @csrf
                @method('DELETE')
                <input type="hidden" name="{{ ResetDemoRequest::SEEN }}" value="{{ $seen }}">
                <x-stack>
                    <x-checkbox :name="ResetDemoRequest::CONFIRMED" label="上のものがすべて消えることを確かめました" />
                    <x-button>デモをリセットする</x-button>
                </x-stack>
            </form>
        </x-section>
    </x-page>
</x-layouts::app>

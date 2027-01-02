{{ $app }} で、エラーが起きました。

日時: {{ $occurred }}
エラーの種類: {{ $exceptionType }}
@if ($causes->isNotEmpty())
元のエラー: {{ $causes }}
@endif
場所: {{ $sourceLine }}
動いていた処理: {{ $process }}

くわしい内容は、サーバーのログにあります。storage/logs の laravel-{{ $logDate }}.log を開き、上の日時の行を見てください。このファイルが無ければ、laravel.log を見てください。

同じエラーが続いても、知らせは1時間に1通だけです。起きた回数も、ログで分かります。
@if ($isAddressMalformed)

.env の FAILURE_NOTICE_ADDRESS の形が違うので、このメールはオーナーへ送りました。別の宛先へ送るならメールアドレスを1つだけ、止めるなら off と書きます。
@endif

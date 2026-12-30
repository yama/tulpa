{{--
    登録フォームに添えるファイルの受け取りが、合計の上限で止まっていること（ExecPlan 031 U4。access-control-and-roles.md「6.13」）。
    ダッシュボードと、エンジニアの一覧の登録フォームの状態に出す
--}}
@use('App\Models\EngineerLeadFile')
@php($room = intdiv(EngineerLeadFile::MAX_KILOBYTES, 1024).'MB')
<p>登録フォームで、ファイルの受け取りが止まっています。受け取れるのは全部で{{ intdiv(EngineerLeadFile::TOTAL_MAX_KILOBYTES, 1024 * 1024) }}GBまでで、残りが{{ $room }}より少なくなりました。ファイルを添えた見込みエンジニアのうち、要らなくなった人を消してください。残りが{{ $room }}以上になると、また受け取れます。ファイルを付けない登録には影響しません。</p>

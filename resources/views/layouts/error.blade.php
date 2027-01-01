{{--
    エラーの画面のレイアウト（ExecPlan 027 U3。ui-and-screen-design.md「5.4」）。中身の文の下に、最初の画面へのリンクを置く
    （ほかの戻り先を中身に書く画面は、home を false にする）。
    足すときは errors/<状態の番号>.blade.php をこのレイアウトで書く。見出しは、フレームワークの文の訳（lang/ja.json）を使う。
    - DB やセッションが使えないときにも出すので、DB も、セッションの保存先も読みに行かない。ログイン中かどうかも調べない
      （@auth・auth()・<x-logout-button> を使わない）。base の @livewireScripts は CSRF のトークンを埋めるが、この要求で既に読み込んだ
      セッションの値を使うだけで、セッションを始められなかったときは空になる
    - ブラウザに残させない指定が付かないので、氏名などの利用者の情報を出さない。例外の文（$exception）も出さない
--}}
@props(['heading', 'home' => true])
<x-layouts::guest :title="$heading" :heading="$heading" :demo-banner="false">
    {{ $slot }}
    @if ($home)
        <p><x-link :href="url('/')">最初の画面へ戻る</x-link></p>
    @endif
</x-layouts::guest>

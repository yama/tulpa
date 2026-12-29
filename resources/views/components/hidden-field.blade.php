{{--
    人には見えない欄（迷惑な送信への備え）。自動の送信はこの欄も埋めるので、埋まっていたら受け付けない。display: none なので、
    キーボードの移動と読み上げの対象にならない。戻った画面では、直前の値を戻さずに空にする
--}}
@props(['name'])
<div class="hidden" aria-hidden="true">
    <label>この欄は空のままにしてください<input type="text" name="{{ $name }}" value="" tabindex="-1" autocomplete="off"></label>
</div>

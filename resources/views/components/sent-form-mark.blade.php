{{--
    送り終えた画面に置く、見えない印。フォームの画面の x-sent-form-clear（同じ form の名前）が読み、「戻る」で欄に戻った値を空にする。
    印はこのタブにだけ残り、閉じると消える。書いた値は入れない。
    Alpine にしないのは、起動する前に「戻る」を押されると、印が付かないため
--}}
@props(['form'])
<script>sessionStorage.setItem({{ Js::from("sent-form:{$form}") }}, '1')</script>

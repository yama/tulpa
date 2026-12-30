{{--
    送る前に、画面の中（Alpine）で見つけた誤りの文。message は、文を持つ Alpine の変数の名前で、空なら何も出さない。JavaScript が動かなければ出ない。
    読み上げに伝わるよう、囲みは最初から置く。送った後の誤りは x-form-error を使う
--}}
@props(['name', 'message'])
<div aria-live="assertive">
    <p id="error-{{ $name }}" class="alert alert-error" hidden x-bind:hidden="{{ $message }} === ''" x-text="{{ $message }}"></p>
</div>

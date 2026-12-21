{{--
    1行の入力欄。ラベルと、その入力の誤りの文を含む。name は1つの画面の中で重ねない（誤りの文の id に使う）。
    value は今の値（編集の画面）。送り直しのときは直前の値を戻す（App\View\FieldValue）。パスワードはどちらも出さない
--}}
@props(['name', 'label', 'type', 'value' => null])
<div class="flex flex-col gap-2">
    <label class="flex flex-col gap-1">
        <span>{{ $label }}</span>
        <input
            type="{{ $type }}"
            name="{{ $name }}"
            @if ($type !== 'password') value="{{ \App\View\FieldValue::for($name, $value) }}" @endif
            @error($name) aria-invalid="true" aria-describedby="error-{{ $name }}" @enderror
            {{ $attributes->class(['input w-full', 'input-error' => $errors->has($name)]) }}
        >
    </label>
    @error($name)
        <p id="error-{{ $name }}" role="alert" class="alert alert-error">{{ $message }}</p>
    @enderror
</div>

{{--
    複数行の入力欄。ラベルと、その入力の誤りの文を含む。name は1つの画面の中で重ねない（誤りの文と目安の文の id に使う）。
    value は今の値（編集の画面）。送り直しのときは直前の値を戻す（App\View\FieldValue）。hint は、書く目安の文
--}}
@props(['name', 'label', 'value' => null, 'hint' => null])
<div class="flex flex-col gap-2">
    <label class="flex flex-col gap-1">
        <span>{{ $label }}</span>
        <textarea
            name="{{ $name }}"
            rows="6"
            @if ($errors->has($name)) aria-invalid="true" aria-describedby="error-{{ $name }}{{ $hint === null ? '' : " hint-{$name}" }}" @elseif ($hint !== null) aria-describedby="hint-{{ $name }}" @endif
            {{ $attributes->class(['textarea w-full', 'textarea-error' => $errors->has($name)]) }}
        >{{ \App\View\FieldValue::for($name, $value) }}</textarea>
    </label>
    @if ($hint !== null)
        <p id="hint-{{ $name }}" class="text-sm">{{ $hint }}</p>
    @endif
    @error($name)
        <p id="error-{{ $name }}" role="alert" class="alert alert-error">{{ $message }}</p>
    @enderror
</div>

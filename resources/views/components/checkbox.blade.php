{{-- 1つの印の欄。ラベルと、その入力の誤りの文を含む。付いていれば 1 を送る。name は1つの画面の中で重ねない（誤りの文の id に使う） --}}
@props(['name', 'label', 'checked' => false])
<div class="flex flex-col gap-2">
    <label class="flex items-start gap-2">
        <input
            type="checkbox"
            name="{{ $name }}"
            value="1"
            @checked($checked)
            @error($name) aria-invalid="true" aria-describedby="error-{{ $name }}" @enderror
            {{ $attributes->class(['checkbox', 'checkbox-error' => $errors->has($name)]) }}
        >
        <span>{{ $label }}</span>
    </label>
    @error($name)
        <p id="error-{{ $name }}" role="alert" class="alert alert-error">{{ $message }}</p>
    @enderror
</div>

{{--
    ファイルを1つ選ぶ欄。ラベル・受け付ける種類などの説明（hint）・その入力の誤りの文を含む。name は1つの画面の中で重ねない（説明と誤りの文の id に使う）。
    送り直しのときも、選んだファイルは戻らない（ブラウザが戻さない）
--}}
@props(['name', 'label', 'hint'])
<div class="flex flex-col gap-2">
    <label class="flex flex-col gap-1">
        <span>{{ $label }}</span>
        <input
            type="file"
            name="{{ $name }}"
            aria-describedby="@error($name)error-{{ $name }} @enderror{{ "hint-{$name}" }}"
            @error($name) aria-invalid="true" @enderror
            {{ $attributes->class(['file-input w-full', 'file-input-error' => $errors->has($name)]) }}
        >
    </label>
    <p id="hint-{{ $name }}" class="text-sm">{{ $hint }}</p>
    @error($name)
        <p id="error-{{ $name }}" role="alert" class="alert alert-error">{{ $message }}</p>
    @enderror
</div>

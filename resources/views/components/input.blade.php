{{--
    1行の入力欄。ラベルと、その入力の誤りの文を含む。name は1つの画面の中で重ねない（誤りの文の id に使う）。
    送り直しのときは直前の値を戻す。文字列でない値（配列など）とパスワードは戻さない
--}}
@props(['name', 'label', 'type'])
<div class="flex flex-col gap-2">
    <label class="flex flex-col gap-1">
        <span>{{ $label }}</span>
        <input
            type="{{ $type }}"
            name="{{ $name }}"
            @if ($type !== 'password') value="{{ is_string(old($name)) ? old($name) : '' }}" @endif
            @error($name) aria-invalid="true" aria-describedby="error-{{ $name }}" @enderror
            {{ $attributes->class(['input w-full', 'input-error' => $errors->has($name)]) }}
        >
    </label>
    @error($name)
        <p id="error-{{ $name }}" role="alert" class="alert alert-error">{{ $message }}</p>
    @enderror
</div>

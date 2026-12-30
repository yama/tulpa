{{--
    選択欄。ラベルと、その入力の誤りの文を含む。name は1つの画面の中で重ねない（誤りの文の id に使う）。
    options は「値 => 表記」の並び。value は今の値（編集の画面）。送り直しのときは直前の値を選ぶ（App\View\FieldValue）。
    placeholder を渡すと、値の無い最初の選択肢になる（選び忘れを入力の誤りにする）。
    placeholder が無いのに直前の値が options に無ければ、今の値を選ぶ（何も選ばないと、ブラウザが先頭の選択肢を選び、そのまま保存できてしまう）
--}}
@props(['name', 'label', 'options', 'value' => null, 'placeholder' => null])
@php
    $chosen = \App\View\FieldValue::for($name, $value);
    if ($placeholder === null && ! array_key_exists($chosen, $options)) {
        $chosen = (string) $value;
    }
@endphp
<div class="flex flex-col gap-2">
    <label class="flex flex-col gap-1">
        <span>{{ $label }}</span>
        <select
            name="{{ $name }}"
            @error($name) aria-invalid="true" aria-describedby="error-{{ $name }}" @enderror
            {{ $attributes->class(['select w-full', 'select-error' => $errors->has($name)]) }}
        >
            @if ($placeholder !== null)
                <option value="" @selected($chosen === '')>{{ $placeholder }}</option>
            @endif
            @foreach ($options as $optionValue => $optionLabel)
                <option value="{{ $optionValue }}" @selected($chosen === (string) $optionValue)>{{ $optionLabel }}</option>
            @endforeach
        </select>
    </label>
    @error($name)
        <p id="error-{{ $name }}" role="alert" class="alert alert-error">{{ $message }}</p>
    @enderror
</div>

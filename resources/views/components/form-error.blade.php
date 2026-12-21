{{--
    欄に結び付かない入力の誤り（操作が契約の規則に反して拒否したときの文など）。name は誤りのキーで、1つの画面の中で
    入力欄の name と重ねない（誤りの文の id に使う）。誤りが無ければ何も出さない
--}}
@props(['name'])
@error($name)
    <p id="error-{{ $name }}" role="alert" class="alert alert-error">{{ $message }}</p>
@enderror

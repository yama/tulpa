{{--
    ログイン無しで個人の情報を書くフォームの中に置く。送り終えた後（x-sent-form-mark のある画面を出した後）に「戻る」で開くと、ブラウザが欄に戻した値を
    空にする。同じ端末を使う次の人に見せないため。
    - autocomplete="off" で済ませないのは、氏名とメールアドレスの欄に入力の補助（autocomplete="name" など。WCAG 1.3.5）を残すため。補助の指定のある欄は、
      フォームに off を付けても値が戻る。off では、送る前に別の画面へ行って戻った人の入力も消える
    - 印は消さない。誤りを直して送った人は、「戻る」を重ねると、直す前の画面にも書いた値が残っている
    - 誤りで戻った画面と、新しく開いた画面では、何もしない
--}}
@props(['form'])
<div hidden x-data x-on:pageshow.window="
    if (sessionStorage.getItem({{ Js::from("sent-form:{$form}") }}) !== null && ($event.persisted || performance.getEntriesByType('navigation')[0]?.type === 'back_forward')) {
        $el.closest('form').querySelectorAll('input:not([type=hidden]), textarea').forEach((field) => {
            if (field.type === 'checkbox') { field.checked = false } else { field.value = '' }
            field.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }
"></div>

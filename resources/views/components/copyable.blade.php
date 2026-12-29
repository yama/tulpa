{{--
    写して使う文字（登録リンクなど）。中身（slot）が写す文字で、button はボタンの文字。
    - 長い文字は途中で折り、狭い画面を横に広げない。1回押すと全体が選ばれ、ボタンが無くても選んで写せる
    - ボタンは、ブラウザが書き込みを許す環境（HTTPS か localhost）でだけ出す。写せたか、写せなかったかを文で伝える
--}}
@props(['label', 'button'])
<div class="flex flex-col gap-2" x-data="{ message: '' }">
    <p class="font-semibold">{{ $label }}</p>
    <p x-ref="text" class="rounded-box border border-base-content/20 p-4 break-all select-all">{{ $slot }}</p>
    <template x-if="navigator.clipboard">
        <x-button
            type="button"
            x-on:click="navigator.clipboard.writeText($refs.text.textContent.trim()).then(() => message = '写しました。', () => message = '写せませんでした。上の文字を選んで写してください。')"
        >{{ $button }}</x-button>
    </template>
    <p role="{{ \App\View\Notice::ROLE }}" x-text="message"></p>
</div>

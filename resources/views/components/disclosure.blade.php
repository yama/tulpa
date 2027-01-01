{{--
    押すと開き、もう一度押すと閉じるまとまり。summary は押す所の文（押すと何が出るかが、閉じたままで分かる文にする）。最初は閉じている。
    ブラウザの標準の開閉なので、JavaScript が無くても、キーボードでも動き、開いているかは三角の向きと読み上げに出る。
    見出しは summary に入れず、外に置く（ブラウザと読み上げの組み合わせによっては、summary の中の見出しが見出しとして伝わらない）
--}}
@props(['summary'])
<details {{ $attributes }}>
    <summary class="cursor-pointer py-2 underline">{{ $summary }}</summary>
    <div class="flex flex-col gap-4 pt-2">{{ $slot }}</div>
</details>

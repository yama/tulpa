<?php

use App\Models\User;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

use function Pest\Laravel\actingAs;

// UI 部品（resources/views/components/）を描画して確かめる（ExecPlan 008 U1）

const COMPONENT_TEXT = '<b>"文字" & 記号</b>';

/**
 * 画面の $errors を用意する（要求の処理では ShareErrorsFromSession が用意する）
 *
 * @param  array<string, string>  $errors
 */
function shareErrors(array $errors): void
{
    View::share('errors', (new ViewErrorBag)->put('default', new MessageBag($errors)));
}

/**
 * 部品を描画した HTML を XPath で読む。
 *
 * @param  array<string, mixed>  $data
 */
function renderedComponent(string $template, array $data = []): DOMXPath
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.Blade::render($template, $data), LIBXML_NOERROR);

    return new DOMXPath($document);
}

/** XPath に当たる、ただ1つの要素 */
function onlyElement(DOMXPath $html, string $expression): DOMElement
{
    $nodes = $html->query($expression);
    $node = $nodes === false ? null : $nodes->item(0);
    if ($nodes === false || $nodes->length !== 1 || ! $node instanceof DOMElement) {
        throw new UnexpectedValueException("{$expression} に当たる要素が1つでない");
    }

    return $node;
}

test('部品に渡した文字は、エスケープされて1回だけ出る', function (string $template) {
    shareErrors([]);

    $html = Blade::render($template, ['text' => COMPONENT_TEXT]);

    expect($html)->not->toContain('<b>')
        ->and(substr_count($html, e(COMPONENT_TEXT)))->toBe(1);
})->with([
    'ボタン' => '<x-button>{{ $text }}</x-button>',
    'カード' => '<x-card>{{ $text }}</x-card>',
    '縦の並び' => '<x-stack>{{ $text }}</x-stack>',
    'リンクの文字' => '<x-link href="/">{{ $text }}</x-link>',
    'リンクの行き先' => '<x-link :href="$text">戻る</x-link>',
    '空状態' => '<x-empty-state>{{ $text }}</x-empty-state>',
    'ページの見出し' => '<x-page :heading="$text">本文</x-page>',
    'ページの本文' => '<x-page heading="見出し">{{ $text }}</x-page>',
    '入力欄のラベル' => '<x-input name="email" :label="$text" type="email" />',
    '入力欄の名前' => '<x-input :name="$text" label="名前" type="text" />',
    '入力欄に渡した属性' => '<x-input name="email" label="名前" type="email" :placeholder="$text" />',
]);

test('入力欄はラベルと結び付き、渡した属性が付く。誤りが無ければ誤りの印も文も無い', function () {
    // ほかの入力欄の誤りは出さない
    shareErrors(['password' => 'パスワードを入力してください。']);

    $html = renderedComponent('<x-input name="email" label="メールアドレス" type="email" autocomplete="username" required />');

    $input = onlyElement($html, '//label[normalize-space(span)="メールアドレス"]//input');
    expect($input->getAttribute('type'))->toBe('email')
        ->and($input->getAttribute('name'))->toBe('email')
        ->and($input->getAttribute('autocomplete'))->toBe('username')
        ->and($input->hasAttribute('required'))->toBeTrue()
        ->and($input->hasAttribute('aria-invalid'))->toBeFalse()
        ->and($input->hasAttribute('aria-describedby'))->toBeFalse()
        ->and($html->evaluate('count(//*[@role="alert"])'))->toBe(0.0);
});

test('入力欄に誤りがあると、aria-invalid と、エスケープした誤りの文が付き、欄ごとに結び付く', function () {
    shareErrors(['email' => COMPONENT_TEXT, 'password' => 'パスワードを入力してください。']);

    $html = renderedComponent(<<<'BLADE'
        <x-input name="email" label="メールアドレス" type="email" />
        <x-input name="password" label="パスワード" type="password" />
        BLADE);

    foreach (['email' => COMPONENT_TEXT, 'password' => 'パスワードを入力してください。'] as $name => $message) {
        $input = onlyElement($html, "//input[@name='{$name}']");
        expect($input->getAttribute('aria-invalid'))->toBe('true');

        $error = onlyElement($html, "//*[@id='{$input->getAttribute('aria-describedby')}']");
        expect($error->textContent)->toBe($message)
            ->and($error->getAttribute('role'))->toBe('alert');
    }
});

test('入力欄は直前の値をエスケープして戻す。配列とパスワードは戻さない', function (string $type, mixed $old, string $expected) {
    shareErrors([]);
    $session = app(Store::class);
    $session->flashInput(['field' => $old]);
    request()->setLaravelSession($session);

    $html = renderedComponent('<x-input name="field" label="欄" :type="$type" />', ['type' => $type]);

    expect(onlyElement($html, '//input')->getAttribute('value'))->toBe($expected);
})->with([
    '文字列' => ['email', COMPONENT_TEXT, COMPONENT_TEXT],
    '配列' => ['email', ['owner@example.com'], ''],
    'パスワード' => ['password', 'secret', ''],
]);

test('ログアウトのボタンは、ログインしているときだけ、ボタンの部品で出る', function () {
    expect(trim(Blade::render('<x-logout-button />')))->toBe('');

    actingAs(User::factory()->makeOne());

    $button = onlyElement(renderedComponent('<x-logout-button />'), '//form[@method="POST"]//button[@type="submit"]');
    expect($button->textContent)->toBe('ログアウト')
        ->and($button->getAttribute('class'))->toBe('btn btn-outline btn-sm');
});

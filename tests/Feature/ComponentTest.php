<?php

use App\Models\User;
use App\View\Notice;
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
    '折り返す文' => '<x-wrapped-text>{{ $text }}</x-wrapped-text>',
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
    '入力欄の今の値' => '<x-input name="email" label="名前" type="email" :value="$text" />',
    // ExecPlan 011 U2
    '複数行の入力欄のラベル' => '<x-textarea name="notes" :label="$text" />',
    '複数行の入力欄の名前' => '<x-textarea :name="$text" label="名前" />',
    '複数行の入力欄の今の値' => '<x-textarea name="notes" label="名前" :value="$text" />',
    '複数行の入力欄に渡した属性' => '<x-textarea name="notes" label="名前" :placeholder="$text" />',
    '複数行の入力欄の目安の文' => '<x-textarea name="notes" label="名前" :hint="$text" />',
    '通知表示' => '<x-notice>{{ $text }}</x-notice>',
    '表の見出し' => '<x-table :headings="[$text]" empty="空"><tr><td>行</td></tr></x-table>',
    '表の行' => '<x-table :headings="[\'列\']" empty="空"><tr><td>{{ $text }}</td></tr></x-table>',
    '表の空状態の文' => '<x-table :headings="[\'列\']" :empty="$text"></x-table>',
    '項目の並びの名前' => '<x-description-list><x-description-list.item :term="$text">値</x-description-list.item></x-description-list>',
    '項目の並びの値' => '<x-description-list><x-description-list.item term="名前">{{ $text }}</x-description-list.item></x-description-list>',
    'まとまりの見出し' => '<x-section :heading="$text">本文</x-section>',
    'まとまりの本文' => '<x-section heading="見出し">{{ $text }}</x-section>',
    // ExecPlan 011 U3
    '選択欄のラベル' => '<x-select name="kind" :label="$text" :options="[\'a\' => \'A\']" />',
    '選択欄の名前' => '<x-select :name="$text" label="種類" :options="[\'a\' => \'A\']" />',
    '選択欄の選択肢の表記' => '<x-select name="kind" label="種類" :options="[\'a\' => $text]" />',
    '選択欄の選択肢の値' => '<x-select name="kind" label="種類" :options="[$text => \'A\']" />',
    '選択欄の空の選択肢' => '<x-select name="kind" label="種類" :options="[\'a\' => \'A\']" :placeholder="$text" />',
    '選択欄に渡した属性' => '<x-select name="kind" label="種類" :options="[\'a\' => \'A\']" :title="$text" />',
    // ExecPlan 013 U4
    '主な操作へ進むリンクの文字' => '<x-button-link href="/">{{ $text }}</x-button-link>',
    '主な操作へ進むリンクの行き先' => '<x-button-link :href="$text">進む</x-button-link>',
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

// 以下は ExecPlan 011 U2

/**
 * XPath に当たる要素の文字（文書の順）
 *
 * @return list<string>
 */
function nodeTexts(DOMXPath $html, string $expression): array
{
    $nodes = $html->query($expression);
    if ($nodes === false) {
        throw new UnexpectedValueException("{$expression} を読めない");
    }

    $texts = [];
    foreach ($nodes as $node) {
        $texts[] = $node instanceof DOMNode ? $node->textContent : throw new UnexpectedValueException("{$expression} が名前空間に当たった");
    }

    return $texts;
}

/**
 * 直前の入力をセッションに入れる（送り直しの状態）
 *
 * @param  array<string, mixed>  $input
 */
function flashOldInput(array $input): void
{
    $session = app(Store::class);
    $session->flashInput($input);
    request()->setLaravelSession($session);
}

test('入力欄と複数行の入力欄は、直前の入力があればそれを、無ければ今の値を出す', function (string $template, string $expression, Closure $read) {
    /** @var Closure(DOMElement): string $read */
    shareErrors([]);
    $data = ['value' => '今の値'];

    // 直前の入力が無い: 今の値
    expect($read(onlyElement(renderedComponent($template, $data), $expression)))->toBe('今の値');

    // 直前の入力がある: その値（今の値より優先）
    flashOldInput(['field' => '直前の値']);
    expect($read(onlyElement(renderedComponent($template, $data), $expression)))->toBe('直前の値');

    // 送り直しで、この欄を空にして送った（null）・配列だった: 今の値に戻さず空
    flashOldInput(['field' => null, 'other' => 'x']);
    expect($read(onlyElement(renderedComponent($template, $data), $expression)))->toBe('');
    flashOldInput(['field' => ['a']]);
    expect($read(onlyElement(renderedComponent($template, $data), $expression)))->toBe('');
})->with([
    '入力欄' => ['<x-input name="field" label="欄" type="text" :value="$value" />', '//input', fn (DOMElement $input): string => $input->getAttribute('value')],
    '複数行の入力欄' => ['<x-textarea name="field" label="欄" :value="$value" />', '//textarea', fn (DOMElement $textarea): string => $textarea->textContent],
]);

test('入力欄と複数行の入力欄は、今の値が無ければ空', function (string $template, string $expression, Closure $read) {
    /** @var Closure(DOMElement): string $read */
    shareErrors([]);

    expect($read(onlyElement(renderedComponent($template), $expression)))->toBe('');
})->with([
    '入力欄' => ['<x-input name="field" label="欄" type="text" />', '//input', fn (DOMElement $input): string => $input->getAttribute('value')],
    '複数行の入力欄' => ['<x-textarea name="field" label="欄" />', '//textarea', fn (DOMElement $textarea): string => $textarea->textContent],
]);

test('パスワードの入力欄は、今の値を渡しても出さない', function () {
    shareErrors([]);

    expect(onlyElement(renderedComponent('<x-input name="password" label="パスワード" type="password" value="secret" />'), '//input')->hasAttribute('value'))->toBeFalse();
});

test('複数行の入力欄はラベルと結び付き、渡した属性が付く。誤りが無ければ誤りの印も文も無い', function () {
    shareErrors(['name' => 'ほかの欄の誤り']);

    $html = renderedComponent('<x-textarea name="notes" label="社内用メモ" maxlength="16000" required />');

    $textarea = onlyElement($html, '//label[normalize-space(span)="社内用メモ"]//textarea');
    expect($textarea->getAttribute('name'))->toBe('notes')
        ->and($textarea->getAttribute('maxlength'))->toBe('16000')
        ->and($textarea->hasAttribute('required'))->toBeTrue()
        ->and($textarea->hasAttribute('aria-invalid'))->toBeFalse()
        ->and($textarea->hasAttribute('aria-describedby'))->toBeFalse()
        ->and($html->evaluate('count(//*[@role="alert"])'))->toBe(0.0);
});

test('複数行の入力欄に誤りがあると、aria-invalid と、エスケープした誤りの文が付き、欄に結び付く', function () {
    shareErrors(['notes' => COMPONENT_TEXT]);

    $html = renderedComponent('<x-textarea name="notes" label="社内用メモ" />');

    $textarea = onlyElement($html, '//textarea');
    expect($textarea->getAttribute('aria-invalid'))->toBe('true');
    $error = onlyElement($html, "//*[@id='{$textarea->getAttribute('aria-describedby')}']");
    expect($error->textContent)->toBe(COMPONENT_TEXT)
        ->and($error->getAttribute('role'))->toBe('alert');
});

// ExecPlan 018 U1
test('複数行の入力欄の目安の文は、欄に結び付き、誤りがあれば誤りの文と両方が結び付く', function (array $errors, string $describedBy) {
    /** @var array<string, string> $errors */
    shareErrors($errors);

    $html = renderedComponent('<x-textarea name="notes" label="社内用メモ" hint="書く目安" />');

    expect(onlyElement($html, '//textarea')->getAttribute('aria-describedby'))->toBe($describedBy)
        ->and(onlyElement($html, '//*[@id="hint-notes"]')->textContent)->toBe('書く目安');
})->with([
    '誤りが無い' => [[], 'hint-notes'],
    '誤りがある' => [['notes' => '誤りの文'], 'error-notes hint-notes'],
]);

test('表は、行があれば見出しと行を出し、空状態の文を出さない', function () {
    $html = renderedComponent(<<<'BLADE'
        <x-table :headings="['名前', '住所']" empty="まだありません。">
            @foreach ($rows as $row)
                <tr><td>{{ $row }}</td></tr>
            @endforeach
        </x-table>
        BLADE, ['rows' => ['1行目', '2行目']]);

    expect(nodeTexts($html, '//table/thead//th[@scope="col"]'))->toBe(['名前', '住所'])
        ->and(nodeTexts($html, '//table/tbody/tr/td'))->toBe(['1行目', '2行目'])
        ->and($html->evaluate('count(//*[contains(text(), "まだありません。")])'))->toBe(0.0);
});

test('表は、行が無いと表を出さず、空状態の文を出す', function () {
    $html = renderedComponent(<<<'BLADE'
        <x-table :headings="['名前']" empty="まだありません。">
            @foreach ($rows as $row)
                <tr><td>{{ $row }}</td></tr>
            @endforeach
        </x-table>
        BLADE, ['rows' => []]);

    expect($html->evaluate('count(//table)'))->toBe(0.0)
        ->and(onlyElement($html, '//p')->textContent)->toBe('まだありません。');
});

test('通知表示は role="status" で出る', function () {
    $notice = onlyElement(renderedComponent('<x-notice>保存しました。</x-notice>'), '//*[@role="status"]');

    expect($notice->textContent)->toBe('保存しました。');
});

test('ページは、通知の文があるときだけ、見出しの後に通知表示を出す', function () {
    expect(renderedComponent('<x-page heading="見出し">本文</x-page>')->evaluate('count(//*[@role="status"])'))->toBe(0.0);

    session()->flash(Notice::SESSION_KEY, COMPONENT_TEXT);
    $html = renderedComponent('<x-page heading="見出し">本文</x-page>');

    expect(onlyElement($html, '//h1/following-sibling::*[@role="status"]')->textContent)->toBe(COMPONENT_TEXT);
});

test('項目の並びは、dl の中に名前（dt）と値（dd）を順に出す', function () {
    $html = renderedComponent(<<<'BLADE'
        <x-description-list>
            <x-description-list.item term="名前">値1</x-description-list.item>
            <x-description-list.item term="メモ" multiline>値2</x-description-list.item>
        </x-description-list>
        BLADE);

    expect(nodeTexts($html, '//dl//dt | //dl//dd'))->toBe(['名前', '値1', 'メモ', '値2']);
});

// 以下は ExecPlan 011 U3

/** 選択欄の選択肢（値 => 表記）。数字の値は PHP の配列で整数のキーになる */
const SELECT_OPTIONS = ['before_start' => '稼働前', 'active' => '稼働中', '10' => '十'];

/**
 * 選択欄の選んだ選択肢の値の一覧（文書の順）
 *
 * @return list<string>
 */
function selectedOptionValues(DOMXPath $html): array
{
    $values = [];
    foreach ($html->query('//select/option[@selected]') ?: [] as $option) {
        $values[] = $option instanceof DOMElement ? $option->getAttribute('value') : throw new UnexpectedValueException('option が要素でない');
    }

    return $values;
}

test('選択欄はラベルと結び付き、選択肢を順に出し、渡した属性が付く。誤りが無ければ誤りの印も文も無い', function () {
    shareErrors(['other' => 'ほかの欄の誤り']);

    $html = renderedComponent('<x-select name="kind" label="状態" :options="$options" placeholder="選んでください" required />', ['options' => SELECT_OPTIONS]);

    $select = onlyElement($html, '//label[normalize-space(span)="状態"]//select');
    expect($select->getAttribute('name'))->toBe('kind')
        ->and($select->hasAttribute('required'))->toBeTrue()
        ->and($select->hasAttribute('aria-invalid'))->toBeFalse()
        ->and($select->hasAttribute('aria-describedby'))->toBeFalse()
        ->and(nodeTexts($html, '//select/option'))->toBe(['選んでください', '稼働前', '稼働中', '十'])
        ->and(nodeTexts($html, '//select/option/@value'))->toBe(['', 'before_start', 'active', '10'])
        ->and($html->evaluate('count(//*[@role="alert"])'))->toBe(0.0);
});

test('選択欄は、空の選択肢を渡さなければ出さない', function () {
    shareErrors([]);

    $html = renderedComponent('<x-select name="kind" label="状態" :options="$options" />', ['options' => SELECT_OPTIONS]);

    expect(nodeTexts($html, '//select/option/@value'))->toBe(['before_start', 'active', '10']);
});

test('選択欄に誤りがあると、aria-invalid と、エスケープした誤りの文が付き、欄に結び付く', function () {
    shareErrors(['kind' => COMPONENT_TEXT]);

    $html = renderedComponent('<x-select name="kind" label="状態" :options="$options" />', ['options' => SELECT_OPTIONS]);

    $select = onlyElement($html, '//select');
    expect($select->getAttribute('aria-invalid'))->toBe('true');
    $error = onlyElement($html, "//*[@id='{$select->getAttribute('aria-describedby')}']");
    expect($error->textContent)->toBe(COMPONENT_TEXT)
        ->and($error->getAttribute('role'))->toBe('alert');
});

test('選択欄は、直前の入力があればそれを、無ければ今の値を選ぶ', function (?string $value, ?array $old, array $expected) {
    /** @var array<string, mixed>|null $old */
    shareErrors([]);
    if ($old !== null) {
        flashOldInput($old);
    }

    $html = renderedComponent('<x-select name="kind" label="状態" :options="$options" :value="$value" placeholder="選んでください" />', [
        'options' => SELECT_OPTIONS,
        'value' => $value,
    ]);

    expect(selectedOptionValues($html))->toBe($expected);
})->with([
    '今の値' => ['active', null, ['active']],
    '数字の値' => ['10', null, ['10']],
    '今の値が無い' => [null, null, ['']],
    '今の値が選択肢に無い' => ['unknown', null, []],
    '直前の入力が今の値より優先' => ['active', ['kind' => 'before_start'], ['before_start']],
    '直前の入力が空（今の値に戻さない）' => ['active', ['kind' => null, 'other' => 'x'], ['']],
    '直前の入力が配列' => ['active', ['kind' => ['active']], ['']],
    '直前の入力が選択肢に無い' => ['active', ['kind' => 'unknown'], []],
]);

test('欄に結び付かない誤りの表示は、そのキーの誤りがあるときだけ、エスケープした文を role="alert" で出す（ExecPlan 011 U4）', function () {
    shareErrors(['other' => 'ほかの欄の誤り']);
    expect(trim(Blade::render('<x-form-error name="contract" />')))->toBe('');

    shareErrors(['contract' => COMPONENT_TEXT]);
    $html = renderedComponent('<x-form-error name="contract" />');

    $error = onlyElement($html, '//p[@id="error-contract"]');
    expect($error->textContent)->toBe(COMPONENT_TEXT)
        ->and($error->getAttribute('role'))->toBe('alert')
        ->and(Blade::render('<x-form-error name="contract" />'))->not->toContain('<b>');
});

test('欄に結び付かない誤りの表示に text を渡すと、送り直しの誤りが無くても、その文をエスケープして出す（ExecPlan 018 U2）', function () {
    $template = '<x-form-error name="skill_sheet" :text="$text" />';

    $error = onlyElement(renderedComponent($template, ['text' => COMPONENT_TEXT]), '//p[@id="error-skill_sheet"]');
    expect($error->textContent)->toBe(COMPONENT_TEXT)
        ->and($error->getAttribute('role'))->toBe('alert')
        ->and(Blade::render($template, ['text' => COMPONENT_TEXT]))->not->toContain('<b>');
});

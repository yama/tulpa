<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\get;

// 訳（ExecPlan 007 U3）。ロケールは ja だけで、書き漏れは本番以外で例外になる（AppServiceProvider）。
// 今使う文が揃っていることは、画面の文を確かめるテスト（LoginTest など）が例外にならずに通ることで確かめる

test('訳の書き漏れは、本番以外では例外になる', function (string $key) {
    expect(fn () => __($key))->toThrow(LogicException::class, "訳が無い: {$key}");
})->with([
    'ファイルのキー' => ['auth.no_such_key'],
    '無いファイル' => ['no_such_group.key'],
    '文のキー（lang/ja.json）' => ['No such sentence'],
    '検査の文の無い規則' => ['validation.no_such_rule'],
    'custom に似た名前' => ['validation.customx'],
    'values に似た名前' => ['validation.values_x'],
]);

test('検査の規則が任意の上書きを探すキーは、例外にしない', function (string $key) {
    expect(__($key))->toBe($key);
})->with([
    'validation.custom.email.required',
    'validation.custom',
    'validation.values.status.draft',
]);

test('本番では、書き漏れを例外にせずキーをそのまま出す', function () {
    $original = app()->environment();
    app()->detectEnvironment(fn (): string => 'production');
    Lang::handleMissingKeysUsing(null);
    try {
        (new AppServiceProvider(app()))->boot();
        $line = __('auth.no_such_key');
    } finally {
        app()->detectEnvironment(fn (): string => $original);
        (new AppServiceProvider(app()))->boot();
    }

    expect($line)->toBe('auth.no_such_key');
});

test('フレームワークのエラーの画面が、日本語の見出しで出る', function (int $status, string $title) {
    // APP_DEBUG が有効だと、500 などは訳の無いときにも詳しいエラーの画面で同じ文を返しうるので、本番と同じく無効にする
    config(['app.debug' => false]);
    Route::get('/translation-error-page', fn () => abort($status))->middleware('web');

    get('/translation-error-page')->assertStatus($status)->assertSee($title);
})->with([
    [401, 'ログインが必要です'],
    [402, '支払いが必要です'],
    [404, 'ページが見つかりません'],
    [419, 'ページの有効期限が切れました'],
    [429, 'アクセスが多すぎます'],
    [500, 'サーバーのエラー'],
    [503, 'ただいま利用できません'],
]);

test('入力の誤りが2つ以上の例外の要約も、訳がある', function () {
    $validator = validator(['email' => '', 'password' => ''], ['email' => ['required'], 'password' => ['required']]);

    expect(fn () => $validator->validate())->toThrow(ValidationException::class, '（ほかに 1 件の誤り）');
});

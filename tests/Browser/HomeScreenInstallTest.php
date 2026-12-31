<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PageSmoke;
use Tests\Support\RepositoryFiles;

use function Pest\Laravel\actingAs;

// ホーム画面に追加するためのマニフェストとアイコンを本物のブラウザが読めることと、Service Worker を登録しないこと
// （ExecPlan 027 U1。ui-and-screen-design.md「5.4」）。応答の中身とサブディレクトリの形は tests/Feature/WebAppManifestTest.php が見る

uses(RefreshDatabase::class);

/** Service Worker の登録の数（使えない環境なら例外になり、テストが落ちる） */
const SERVICE_WORKER_REGISTRATIONS = 'navigator.serviceWorker.getRegistrations().then((registrations) => registrations.length)';

/** <head> のリンクからマニフェストを読み、その URL を基準にアイコンを開いた結果（宣言した大きさ=実際の大きさ） */
const LOADED_ICONS = <<<'JS'
    (async () => {
        const url = document.querySelector('link[rel=manifest]').href;
        const manifest = await (await fetch(url, { credentials: 'omit' })).json();
        const loaded = await Promise.all(manifest.icons.map(async (icon) => {
            const image = new Image();
            image.src = new URL(icon.src, url).href;
            await image.decode();

            return `${icon.sizes}=${image.naturalWidth}x${image.naturalHeight}`;
        }));

        return loaded.join();
    })()
    JS;

test('ブラウザが、ログイン画面のリンクからマニフェストとアイコンを読める', function () {
    $page = visit('/login');

    $page->assertScript(LOADED_ICONS, '192x192=192x192,512x512=512x512,512x512=512x512');
    PageSmoke::assertClean($page);
});

test('どの画面も Service Worker を登録しない', function (?UserRole $role, string $path) {
    if ($role !== null) {
        actingAs(User::factory()->createOne(['role' => $role]));
    }

    $page = visit($path);

    $page->assertPathIs($path)
        ->assertScript('document.readyState', 'complete')
        ->assertScript(SERVICE_WORKER_REGISTRATIONS, 0);
})->with([
    'ログイン画面' => [null, '/login'],
    'エンジニアの入口' => [UserRole::Engineer, '/engineer'],
    'エージェントの入口' => [UserRole::Agent, '/agent'],
    'クライアント担当者の入口' => [UserRole::ClientContact, '/client'],
    '403 の画面' => [UserRole::Engineer, '/agent'],
]);

test('ビューに Service Worker を登録するコードは、差戻しの通知を受け取る設定（ExecPlan 037 U2）と、ログアウトの後に購読を解く部品（同 U3）にだけある', function () {
    $files = array_filter(
        RepositoryFiles::files('resources/views'),
        fn (string $file): bool => stripos(RepositoryFiles::contents($file), 'serviceWorker') !== false,
    );

    expect(array_values($files))->toBe(['resources/views/auth/push-unsubscribe.blade.php', 'resources/views/engineer/profile/push.blade.php'])
        // 登録するのは、設定だけ
        ->and(RepositoryFiles::contents('resources/views/auth/push-unsubscribe.blade.php'))->not->toContain('.register(');
});

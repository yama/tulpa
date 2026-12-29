<?php

use App\Enums\UserRole;
use App\Models\User;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RepositoryFiles;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\withServerVariables;

// スマホのホーム画面に追加するためのマニフェストとアイコン（ExecPlan 027 U1。ui-and-screen-design.md「5.4」）。
// ブラウザが読めることは tests/Browser/HomeScreenInstallTest.php が見る

uses(RefreshDatabase::class);

/** <head> に1つずつ置くリンクの rel と、その行き先（設置した場所からの相対） */
const HOME_SCREEN_LINKS = [
    'manifest' => 'manifest.webmanifest',
    'apple-touch-icon' => 'app-icons/apple-touch-icon.png',
    'icon' => 'favicon.ico',
];

/**
 * <head> の link のうち、HOME_SCREEN_LINKS の rel のもの
 *
 * @return list<array{string, string}> rel と href の組（出た順）
 */
function homeScreenLinks(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $nodes = (new DOMXPath($document))->query('/html/head/link') ?: throw new RuntimeException('link を探せない');

    $links = [];
    foreach ($nodes as $node) {
        if ($node instanceof DOMElement && isset(HOME_SCREEN_LINKS[$node->getAttribute('rel')])) {
            $links[] = [$node->getAttribute('rel'), $node->getAttribute('href')];
        }
    }

    return $links;
}

/**
 * $base（/ で終わる、設置した場所のパス）の下を指すときの homeScreenLinks() の値
 *
 * @return list<array{string, string}>
 */
function expectedHomeScreenLinks(string $base): array
{
    return array_map(fn (string $rel, string $path): array => [$rel, $base.$path], array_keys(HOME_SCREEN_LINKS), HOME_SCREEN_LINKS);
}

/**
 * マニフェストの icons
 *
 * @return list<array{src: string, sizes: string, type: string, purpose: string}>
 */
function manifestIcons(): array
{
    /** @var list<array{src: string, sizes: string, type: string, purpose: string}> $icons */
    $icons = get('/manifest.webmanifest')->assertOk()->json('icons');

    return $icons;
}

/**
 * PNG の画素数と、透明な画素を持ちえないか（色の種類が透明度の無い RGB で、透明にする色の指定 tRNS も無い）
 *
 * @return array{size: string, opaque: bool}
 */
function pngInfo(string $relative): array
{
    $png = RepositoryFiles::contents($relative);
    expect(substr($png, 0, 8))->toBe("\x89PNG\r\n\x1a\n");
    $header = unpack('Nwidth/Nheight/Cdepth/Ccolor', $png, 16);
    if ($header === false || ! is_int($header['width']) || ! is_int($header['height'])) {
        throw new RuntimeException("{$relative} の見出しを読めない");
    }

    return [
        'size' => "{$header['width']}x{$header['height']}",
        'opaque' => $header['color'] === 2 && ! str_contains($png, 'tRNS'),
    ];
}

test('未ログインで開け、名前は APP_NAME で、クッキーを付けない', function () {
    config(['app.name' => '架空エージェント']);

    $response = get('/manifest.webmanifest')->assertOk()
        ->assertHeader('Content-Type', 'application/manifest+json')
        ->assertHeaderMissing('Set-Cookie')
        ->assertJsonPath('name', '架空エージェント')
        ->assertJsonPath('short_name', '架空エージェント')
        ->assertJsonPath('display', 'standalone');

    expect($response->headers->getCookies())->toBe([]);
});

test('値に、http:// か https:// を含む URL と、/ で始まる URL が無い', function () {
    $values = [];
    $manifest = (array) get('/manifest.webmanifest')->assertOk()->json();
    array_walk_recursive($manifest, function (mixed $value) use (&$values): void {
        $values[] = $value;
    });

    expect($values)->not->toBeEmpty()
        ->and(array_filter($values, fn (mixed $value): bool => ! is_string($value) || preg_match('~https?://|\A/~i', $value) === 1))->toBe([]);
});

test('ログインして開いても、未ログインと同じ中身で、クッキーを付けない', function () {
    $guest = get('/manifest.webmanifest')->assertOk()->getContent();
    $response = actingAs(User::factory()->engineer()->createOne())->get('/manifest.webmanifest')->assertOk()->assertHeaderMissing('Set-Cookie');

    expect($response->getContent())->toBe($guest);
});

test('アイコンは、192 と 512 の通常の画像と 512 の切り抜き用があり、実際の画素数が宣言と一致する', function () {
    $icons = manifestIcons();

    expect(array_map(fn (array $icon): string => "{$icon['sizes']} {$icon['purpose']}", $icons))
        ->toBe(['192x192 any', '512x512 any', '512x512 maskable']);
    foreach ($icons as $icon) {
        expect($icon['type'])->toBe('image/png')
            ->and(pngInfo("public/{$icon['src']}")['size'])->toBe($icon['sizes']);
    }
});

test('iOS 用は 180×180、切り抜き用は 512×512 で、どちらも透明な画素が無い', function () {
    expect(pngInfo('public/app-icons/apple-touch-icon.png'))->toBe(['size' => '180x180', 'opaque' => true])
        ->and(pngInfo('public/app-icons/icon-maskable-512.png'))->toBe(['size' => '512x512', 'opaque' => true])
        // 透明の検査が働くこと（角の丸い通常の画像は、角が透明）
        ->and(pngInfo('public/app-icons/icon-512.png')['opaque'])->toBeFalse();
});

test('favicon.ico は、16・32・48 の画像を持つ', function () {
    $ico = RepositoryFiles::contents('public/favicon.ico');

    expect(substr($ico, 0, 6))->toBe(pack('vvv', 0, 1, 3));
    foreach ([16, 32, 48] as $index => $size) {
        expect(substr($ico, 6 + 16 * $index, 2))->toBe(chr($size).chr($size));
    }
});

test('ログイン画面・3つの入口・403 の画面の <head> に、マニフェストとアイコンへのリンクが1つずつある', function (?UserRole $role, string $path, int $status) {
    if ($role !== null) {
        actingAs(User::factory()->createOne(['role' => $role]));
    }

    $html = (string) get($path)->assertStatus($status)->getContent();

    expect(homeScreenLinks($html))->toBe(expectedHomeScreenLinks('/'));
})->with([
    'ログイン画面' => [null, '/login', 200],
    'エンジニアの入口' => [UserRole::Engineer, '/engineer', 200],
    'エージェントの入口' => [UserRole::Agent, '/agent', 200],
    'クライアント担当者の入口' => [UserRole::ClientContact, '/client', 200],
    '403 の画面' => [UserRole::Engineer, '/agent', 403],
]);

// 利用者は https で開くが、Laravel には http で届く（信頼するプロキシを設定していない）
test('HTTPS をプロキシが終端する環境でも、リンクに http:// が付かない', function () {
    $html = (string) get('http://tulpa.example/login', ['X-Forwarded-Proto' => 'https'])->assertOk()->getContent();

    expect(homeScreenLinks($html))->toBe(expectedHomeScreenLinks('/'));
});

test('サブディレクトリに置くと、リンクもマニフェストの中の URL も、その下を指す', function (string $prefix) {
    withServerVariables(['SCRIPT_NAME' => '/tulpa/index.php', 'SCRIPT_FILENAME' => public_path('index.php')]);

    $html = (string) get("{$prefix}/login")->assertOk()->getContent();
    expect(homeScreenLinks($html))->toBe(expectedHomeScreenLinks('/tulpa/'));

    $manifestUrl = new Uri('https://tulpa.example'.expectedHomeScreenLinks('/tulpa/')[0][1]);
    // 完全な URL で要求する（パスだけだと、テストの get() が前の要求の /tulpa をもう一度付ける）
    $manifest = get((string) $manifestUrl)->assertOk();
    $resolve = function (mixed $url) use ($manifestUrl): string {
        expect($url)->toBeString();

        return (string) UriResolver::resolve($manifestUrl, new Uri(is_string($url) ? $url : ''));
    };

    expect($resolve($manifest->json('start_url')))->toBe('https://tulpa.example/tulpa/')
        ->and($resolve($manifest->json('scope')))->toBe('https://tulpa.example/tulpa/')
        ->and(array_map($resolve, (array) $manifest->json('icons.*.src')))->toBe([
            'https://tulpa.example/tulpa/app-icons/icon-192.png',
            'https://tulpa.example/tulpa/app-icons/icon-512.png',
            'https://tulpa.example/tulpa/app-icons/icon-maskable-512.png',
        ]);
})->with([
    'index.php を書かない URL' => ['/tulpa'],
    'index.php を書いた URL' => ['/tulpa/index.php'],
]);

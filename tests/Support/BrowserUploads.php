<?php

namespace Tests\Support;

use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\Response as LaravelResponse;
use Pest\Browser\Api\PendingAwaitablePage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ブラウザテスト（tests/Browser/）で、ファイルを送る・取り出すための仕掛け（ExecPlan 022 U5）。テストの中だけで働く。
 *
 * Pest がテストのプロセスの中で立てるサーバは、ファイルを含む送信（multipart/form-data）の本文を読まずに渡し、流して返す応答は前後の空白を
 * 削って返す。accept() は、アプリの最初のミドルウェアとしてこのクラスを足し、本文を PHP と同じ形（入力とファイル）に読み、応答を1つの文字列にする。
 * PHP の大きさの上限や、受け取りの失敗は再現しない（tests/Feature の稼働報告のファイルのテストが見る）
 */
final class BrowserUploads
{
    /**
     * このテストのアプリで、ファイルを含む送信を受け取れるようにする
     */
    public static function accept(): void
    {
        app(Kernel::class)->prependMiddleware(self::class);
    }

    /**
     * ファイルの欄に、ファイルを1つ入れる。Pest の attach() はブラウザの側の場所しか渡せないので、画面の中でファイルを作る
     */
    public static function choose(PendingAwaitablePage $page, string $field, string $name, string $content): void
    {
        $page->assertVisible("input[type=file][name=\"{$field}\"]");
        [$field, $name, $content] = array_map(fn (string $value): string => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [$field, $name, base64_encode($content)]);
        $page->assertScript(<<<JS
            (() => {
                const files = new DataTransfer();
                files.items.add(new File([Uint8Array.from(atob({$content}), (byte) => byte.charCodeAt(0))], {$name}));
                const input = document.querySelector(`input[type=file][name=\${{$field}}]`);
                input.files = files.files;
                input.dispatchEvent(new Event('change', { bubbles: true }));

                return input.files.length;
            })()
            JS, 1);
    }

    /**
     * 名前が $name のリンク（上から $index 番目）を開くと、開かずに保存する応答で、中身が $content と同じになる。リンクを押しても、画面は移らない
     */
    public static function assertDownload(PendingAwaitablePage $page, string $name, string $content, int $index = 0): void
    {
        $quoted = json_encode($name, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        BrowserMemory::forget();
        $page->assertScript(<<<JS
            (async () => {
                const link = [...document.querySelectorAll('main a')].filter((element) => element.textContent.trim() === {$quoted})[{$index}];
                const response = await fetch(link.href);
                const bytes = new Uint8Array(await response.arrayBuffer());

                return [response.status, response.headers.get('Content-Disposition').split(';')[0], btoa(String.fromCharCode(...bytes))];
            })()
            JS, [200, 'attachment', base64_encode($content)]);
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (preg_match('/\Amultipart\/form-data;.*boundary="?([^";]+)"?/i', (string) $request->headers->get('Content-Type'), $matches) === 1) {
            self::read($request, $matches[1]);
        }
        $response = $next($request);
        if (! $response instanceof StreamedResponse) {
            return $response;
        }

        ob_start();
        $response->sendContent();

        return new LaravelResponse((string) ob_get_clean(), $response->getStatusCode(), $response->headers->all());
    }

    private static function read(Request $request, string $boundary): void
    {
        // 最初の区切りの前と、最後の区切りの後（--）を除く
        foreach (array_slice(explode("\r\n--{$boundary}", "\r\n".$request->getContent()), 1, -1) as $part) {
            [$head, $body] = explode("\r\n\r\n", $part, 2);
            if (preg_match('/\bname="([^"]*)"(?:; filename="([^"]*)")?/', $head, $matches) !== 1) {
                throw new RuntimeException('送信の本文を読めない');
            }
            $name = $matches[1];
            if (! isset($matches[2])) {
                $request->request->set($name, $body);
            } elseif ($matches[2] !== '') {
                $request->files->set($name, WorkReportUploads::upload($matches[2], $body));
            }
        }
    }
}

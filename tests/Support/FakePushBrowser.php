<?php

namespace Tests\Support;

use App\Services\Base64Url;
use Closure;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Pest\Browser\Api\PendingAwaitablePage;
use Symfony\Component\HttpFoundation\Response;

/**
 * ブラウザのプッシュ通知の API を、偽物に差し替える（ExecPlan 037 U2）。本物は Google などの配信サービスと通信するので、テストでは使わない。
 *
 * 画面のスクリプトより先に動くよう、応答の <head> の最初に差し込む。購読・許しの状態・呼び出しの記録は sessionStorage に持ち、画面を移っても残る
 */
final class FakePushBrowser
{
    /** 許しの状態・押したときの答え・配信先・この API があるか・iPhone か・購読と、その解除を失敗させるか・答えないままにするもの（permission・ready・subscribe・late・server。late は、画面が待つのをやめた後に答える） */
    private const DEFAULTS = ['permission' => 'default', 'answer' => 'granted', 'endpoint' => 'https://fcm.googleapis.com/fcm/send/browser', 'supported' => true, 'userAgent' => null, 'standalone' => false, 'subscribeFails' => false, 'unsubscribeFails' => false, 'hangs' => null];

    private const SCRIPT = <<<'JS'
        (() => {
            const read = () => JSON.parse(sessionStorage.getItem('fakePush') ?? 'null') ?? { permission: OPTIONS.permission, subscription: null, calls: [] };
            const write = (change) => { const now = read(); change(now); sessionStorage.setItem('fakePush', JSON.stringify(now)); };
            const called = (name) => {
                // 画面が読み直しと登録を繰り返しても、テストが終わるようにする
                if (read().calls.length >= 30) throw new Error('呼び出しが多すぎる');
                write((now) => now.calls.push(name));
            };
            // 画面が受け止めなかった失敗。どのテストの一覧にも無いので、起きれば落ちる
            window.addEventListener('unhandledrejection', () => called('unhandled'));
            // 画面が読み直しを繰り返しても、テストが終わるようにする
            const loads = Number(sessionStorage.getItem('fakePushLoads')) + 1;
            sessionStorage.setItem('fakePushLoads', loads);
            if (loads > 40) {
                window.stop();
                throw new Error('画面の読み直しが多すぎる');
            }
            const never = new Promise(() => {});
            if (OPTIONS.hangs) {
                // 画面の待つ時間（10秒以上）を縮める
                const wait = window.setTimeout.bind(window);
                window.setTimeout = (callback, delay, ...rest) => wait(callback, delay >= 10000 ? 300 : delay, ...rest);
                AbortSignal.timeout = () => { const abort = new AbortController(); wait(() => abort.abort(), 300); return abort.signal; };
            }
            if (OPTIONS.hangs === 'server') {
                window.fetch = (url, { signal }) => new Promise((resolve, reject) => signal?.addEventListener('abort', () => reject(signal.reason)));
            }
            const encode = (bytes) => btoa(String.fromCharCode(...new Uint8Array(bytes))).replaceAll('+', '-').replaceAll('/', '_').replaceAll('=', '');
            const decode = (text) => Uint8Array.from(atob(text.replaceAll('-', '+').replaceAll('_', '/')), (character) => character.charCodeAt(0));
            const define = (target, name, value) => Object.defineProperty(target, name, { configurable: true, get: () => value });
            window.fakePush = { read, write };
            if (OPTIONS.userAgent) define(navigator, 'userAgent', OPTIONS.userAgent);
            if (OPTIONS.standalone) define(navigator, 'standalone', true);
            if (! OPTIONS.supported) {
                delete window.PushManager;
                return;
            }
            const subscription = () => {
                const saved = read().subscription;
                return saved && {
                    endpoint: saved.endpoint,
                    options: { applicationServerKey: decode(saved.key).buffer },
                    toJSON: () => ({ endpoint: saved.endpoint, keys: OPTIONS.keys }),
                    unsubscribe: async () => { called('unsubscribe'); if (OPTIONS.unsubscribeFails) throw new Error('解けない'); write((now) => now.subscription = null); return true; },
                };
            };
            const registration = {
                pushManager: {
                    getSubscription: async () => subscription(),
                    subscribe: async ({ userVisibleOnly, applicationServerKey }) => {
                        called('subscribe');
                        if (! userVisibleOnly || OPTIONS.subscribeFails) throw new DOMException('Registration failed', 'AbortError');
                        if (OPTIONS.hangs === 'subscribe') return never;
                        if (OPTIONS.hangs === 'late') await new Promise((resolve) => setTimeout(resolve, 1500));
                        write((now) => now.subscription = { endpoint: OPTIONS.endpoint, key: encode(applicationServerKey) });
                        return subscription();
                    },
                },
            };
            define(navigator, 'serviceWorker', {
                register: async (url, { scope }) => { called(`register ${url} ${scope}`); return registration; },
                getRegistration: async () => read().calls.some((name) => name.startsWith('register')) ? registration : undefined,
                ready: OPTIONS.hangs === 'ready' ? never : Promise.resolve(registration),
            });
            define(window, 'PushManager', class {});
            define(window, 'Notification', {
                get permission() { return read().permission; },
                requestPermission: async () => {
                    called('requestPermission');
                    if (OPTIONS.hangs === 'permission') return never;
                    write((now) => now.permission = OPTIONS.answer);
                    return OPTIONS.answer;
                },
            });
        })();
        JS;

    /** iPhone の Safari の名乗り */
    public const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    /** @var array<string, mixed> */
    private static array $options = [];

    /**
     * これから開く画面の API を差し替える。もう一度呼ぶと、次に開く画面から変わる
     *
     * @param  array<string, mixed>  $options  DEFAULTS を変えるもの
     */
    public static function install(array $options = []): void
    {
        $isInstalled = self::$options !== [] && app()->bound(self::class);
        self::$options = [...self::DEFAULTS, 'keys' => ['p256dh' => Base64Url::encode("\x04".random_bytes(64)), 'auth' => Base64Url::encode(random_bytes(16))], ...$options];
        if ($isInstalled) {
            return;
        }

        app()->instance(self::class, new self);
        app(Kernel::class)->pushMiddleware(self::class);
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $html = $response->getContent();
        if (is_string($html) && str_contains($html, '<head>')) {
            $script = str_replace('OPTIONS', json_encode(self::$options, JSON_THROW_ON_ERROR | JSON_HEX_TAG), self::SCRIPT);
            $response->setContent(str_replace('<head>', "<head><script>{$script}</script>", $html));
        }

        return $response;
    }

    /**
     * 呼ばれた API の名前（呼ばれた順）が $calls になるまで待つ
     *
     * @param  list<string>  $calls
     */
    public static function assertCalled(PendingAwaitablePage $page, array $calls): void
    {
        $page->assertScript('window.fakePush.read().calls.join()', implode(',', $calls));
    }
}

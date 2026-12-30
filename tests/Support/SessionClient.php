<?php

namespace Tests\Support;

use Illuminate\Auth\AuthManager;
use Illuminate\Session\Store;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withCookie;
use function Pest\Laravel\withCredentials;
use function Pest\Laravel\withServerVariables;

/**
 * ブラウザのように、セッションのクッキーだけでリクエストをつなぐテスト用の利用者（ExecPlan 007 U3）。
 *
 * Laravel のテストは、前のリクエストのログイン状態（認証のガードが覚えたユーザー）とセッションの中身をメモリに
 * 持ち越すので、そのままではログインやログアウトがセッションに残ったかを確かめられない。ここでは毎回、ガードを捨て、
 * セッションのメモリ上の中身を空にしてから、応答のクッキーで受け取ったセッション ID だけを次へ送る。セッションの
 * 中身は、保存先（セッションのドライバのハンドラ。テストでは array）から ID で読み直される。
 * セッションのオブジェクトそのものは捨てない（リダイレクトなどのシングルトンが同じものを掴んでいるため）。
 * 利用者ごとに IP を持つ。CSRF の検査は Laravel がテストの実行中は働かせない（ルートにかかっていることは RouteAccess が見る）。
 */
final class SessionClient
{
    private string $sessionId = '';

    public function __construct(private readonly string $ip = '127.0.0.1') {}

    /**
     * @return TestResponse<Response>
     */
    public function get(string $uri): TestResponse
    {
        $this->prepare();

        return $this->remember(get($uri));
    }

    /**
     * @param  array<string, mixed>  $data  UploadedFile を入れると、ファイルを付けて送る
     * @return TestResponse<Response>
     */
    public function post(string $uri, array $data = []): TestResponse
    {
        $this->prepare();

        return $this->remember(post($uri, $data));
    }

    /**
     * JSON の通信で送る（Livewire の更新の通信など）。テストの JSON の通信は、withCredentials() を呼ばないとクッキーを付けない
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    public function postJson(string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->prepare();
        withCredentials();

        return $this->remember(postJson($uri, $data, $headers));
    }

    /**
     * 直前の応答で受け取ったセッション ID（まだ無ければ空）
     */
    public function sessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * 今のセッションの保存先にある中身（そのまま。無ければ空）
     */
    public function storedSession(): string
    {
        $stored = self::store()->getHandler()->read($this->sessionId);

        return is_string($stored) ? $stored : '';
    }

    /**
     * 今のセッションでログインしているか（セッションの保存先から読み直して確かめる。メモリのガードは見ない）
     */
    public function isAuthenticated(): bool
    {
        $this->prepare();
        $store = self::store();
        $store->setId($this->sessionId);
        $store->start();

        return app(AuthManager::class)->guard('web')->check();
    }

    private function prepare(): void
    {
        app(AuthManager::class)->forgetGuards();
        self::store()->flush();
        withServerVariables(['REMOTE_ADDR' => $this->ip]);
        withCookie(self::cookieName(), $this->sessionId);
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return TestResponse<Response>
     */
    private function remember(TestResponse $response): TestResponse
    {
        $cookie = $response->getCookie(self::cookieName());
        $value = $cookie?->getValue();
        if (! is_string($value) || $value === '') {
            throw new RuntimeException('応答にセッションのクッキーが無い');
        }
        $this->sessionId = $value;

        return $response;
    }

    private static function store(): Store
    {
        return app('session.store');
    }

    private static function cookieName(): string
    {
        $name = config('session.cookie');
        if (! is_string($name) || $name === '') {
            throw new RuntimeException('config(\'session.cookie\') が空でない文字列でない');
        }

        return $name;
    }
}

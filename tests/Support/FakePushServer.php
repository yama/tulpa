<?php

namespace Tests\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * 本物の通信で確かめるための、偽の配信先（ExecPlan 037 U4）。この端末の中だけで、HTTPS で待ち受ける。
 *
 * アプリの検査（許す配信先・https・証明書）は緩めない。テストの側が、HTTP クライアントのつなぐ先だけを差し替える。どのホストへの通信も 127.0.0.1 へ向け、
 * 認めるのはここで作った証明書だけなので、差し替えが効かなくても、本物の配信先とは通信が成り立たない
 */
final class FakePushServer
{
    private const HOSTS = ['fcm.googleapis.com', 'web.push.apple.com'];

    /** @var resource|null */
    private $process;

    private int $port = 0;

    private function __construct(private readonly string $directory) {}

    /**
     * 始めて、以後の HTTP をすべてここへ向ける。テストの終わりに stop() を呼ぶ
     */
    public static function start(): self
    {
        $directory = sys_get_temp_dir().'/tulpa-push-'.bin2hex(random_bytes(8));
        File::makeDirectory($directory);
        $server = new self($directory);
        $server->reply(201);
        $server->createCertificate();
        $process = proc_open([PHP_BINARY, base_path('tests/Fixtures/push/server.php'), $directory], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', "{$directory}/errors", 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('偽の配信先を始められない');
        }
        $server->process = $process;
        for ($tries = 0; ! file_exists("{$directory}/port"); $tries++) {
            if ($tries > 500) {
                throw new RuntimeException('偽の配信先が待ち受けを始めない: '.file_get_contents("{$directory}/errors"));
            }
            usleep(10_000);
        }
        $server->port = (int) file_get_contents("{$directory}/port");
        self::redirectAllTo($server->port, "{$directory}/server.pem");

        return $server;
    }

    /**
     * 以後の HTTP を、どのホストへのものも、この端末の $port へ向ける
     */
    public static function redirectAllTo(int $port, ?string $certificate = null): void
    {
        Http::preventStrayRequests(false);
        // つなぐ先の差し替えが、ほかの設定で上書きされて消えていたら、通信の前に止める
        Http::globalMiddleware(fn (callable $next): callable => function (RequestInterface $request, array $options) use ($next): mixed {
            $curl = $options['curl'] ?? null;
            if (! is_array($curl) || ! isset($curl[CURLOPT_CONNECT_TO], $curl[CURLOPT_RESOLVE])) {
                throw new RuntimeException('つなぐ先が、偽の配信先に差し替わっていない');
            }

            return $next($request, $options);
        });
        Http::globalOptions([
            'verify' => $certificate ?? true,
            'proxy' => '',
            'curl' => [
                CURLOPT_CONNECT_TO => ["::127.0.0.1:{$port}"],
                CURLOPT_RESOLVE => array_map(fn (string $host): string => "{$host}:443:127.0.0.1", self::HOSTS),
            ],
        ]);
    }

    /**
     * この配信先の証明書を、信じないようにする（つなぐ先は変えない）
     */
    public function distrust(): void
    {
        self::redirectAllTo($this->port);
    }

    /**
     * 配信先へ、書いたとおりのバイトだけを送って切る（HTTP クライアントを通さない）
     *
     * @param  int  $method  TLS の版（STREAM_CRYPTO_METHOD_…）
     */
    public function sendRaw(string $bytes, int $method): void
    {
        $context = stream_context_create(['ssl' => ['cafile' => "{$this->directory}/server.pem", 'peer_name' => self::HOSTS[0]]]);
        $connection = stream_socket_client("tcp://127.0.0.1:{$this->port}", timeout: 5, context: $context);
        if ($connection === false || stream_socket_enable_crypto($connection, true, $method) !== true) {
            throw new RuntimeException('偽の配信先へつながらない');
        }
        fwrite($connection, $bytes);
        fclose($connection);
    }

    /**
     * これから返す応答。0 なら、つながった後に黙ったまま
     */
    public function reply(int $status, string $body = '', ?string $location = null): void
    {
        File::put("{$this->directory}/reply.json", json_encode(['status' => $status, 'body' => $body, 'location' => $location], JSON_THROW_ON_ERROR));
    }

    /**
     * 受けた要求の URL（要求の行と Host から組み立てたもの）と、ヘッダーと、本文
     *
     * @return list<array{url: string, head: string, body: string}>
     */
    public function requests(): array
    {
        $requests = [];
        foreach (file_exists("{$this->directory}/requests") ? (array) file("{$this->directory}/requests") : [] as $line) {
            $request = json_decode((string) $line, true);
            if (! is_array($request) || ! is_string($request[0] ?? null) || ! is_string($request[1] ?? null)) {
                continue;
            }
            preg_match('/\APOST (\S+) HTTP\/1\.1\r\n/', $request[0], $target);
            preg_match('/^Host: (\S+)\r$/mi', $request[0], $host);
            $requests[] = ['url' => 'https://'.($host[1] ?? '').($target[1] ?? ''), 'head' => $request[0], 'body' => (string) base64_decode($request[1], true)];
        }

        return $requests;
    }

    public function stop(): void
    {
        if ($this->process !== null) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
            $this->process = null;
        }
        File::deleteDirectory($this->directory);
    }

    /**
     * 許した配信先の名前の、このテストだけの証明書
     */
    private function createCertificate(): void
    {
        $config = "{$this->directory}/openssl.cnf";
        File::put($config, "[req]\ndistinguished_name=dn\n[dn]\n[ext]\nbasicConstraints=CA:TRUE\nsubjectAltName=".implode(',', array_map(fn (string $host): string => "DNS:{$host}", self::HOSTS))."\n");
        $options = ['config' => $config, 'x509_extensions' => 'ext', 'digest_alg' => 'sha256', 'private_key_bits' => 2048];
        $key = openssl_pkey_new($options);
        $request = $key instanceof OpenSSLAsymmetricKey ? openssl_csr_new(['commonName' => 'fake-push'], $key, $options) : false;
        $certificate = ! $key instanceof OpenSSLAsymmetricKey || ! $request instanceof \OpenSSLCertificateSigningRequest ? false : openssl_csr_sign($request, null, $key, 1, $options);
        if (! $key instanceof OpenSSLAsymmetricKey || $certificate === false || ! openssl_x509_export($certificate, $pem) || ! openssl_pkey_export($key, $keyPem, null, $options) || ! is_string($pem) || ! is_string($keyPem)) {
            throw new RuntimeException('偽の配信先の証明書を作れない');
        }
        File::put("{$this->directory}/server.pem", $pem.$keyPem);
    }
}

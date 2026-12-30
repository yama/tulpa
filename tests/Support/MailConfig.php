<?php

namespace Tests\Support;

use App\Services\OutboundMailManager;
use Illuminate\Support\Facades\Mail;
use LogicException;
use ReflectionMethod;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * メールの設定を、テストの中で決めた値だけにする（.env に頼らない。ExecPlan 026 U2）。宛先と送信元はどれも架空で、送信先は 127.0.0.1 だけ
 */
final class MailConfig
{
    public const PASSWORD = 'himitsu/no+Smtp';

    /**
     * @param  array<string, array<string, mixed>>  $mailers  標準の定義に足す、か置き換えるメーラー
     * @param  bool  $trustsFake  偽の送信先の証明書を信じるか。false なら、送る仕組みに何も足さない
     */
    public static function use(string $default, array $mailers = [], string $environment = 'production', string $url = 'https://tulpa.example.net', ?string $from = 'noreply@tulpa.example.net', int $port = 1, bool $trustsFake = true): void
    {
        app()->detectEnvironment(fn (): string => $environment);
        config([
            'app.url' => $url,
            'mail' => [
                'default' => $default,
                'from' => ['address' => $from, 'name' => 'Tulpa'],
                'mailers' => [
                    'smtp' => self::smtp($port),
                    'sendmail' => ['transport' => 'sendmail', 'path' => '/bin/false -bs'],
                    'ses' => ['transport' => 'ses'],
                    'postmark' => ['transport' => 'postmark'],
                    'resend' => ['transport' => 'resend'],
                    'log' => ['transport' => 'log'],
                    'array' => ['transport' => 'array'],
                    ...$mailers,
                ],
            ],
        ]);
        // 前に作ったメーラーを使い回さない
        Mail::forgetMailers();
        if ($trustsFake && $environment === 'production') {
            self::trustFakeServer();
        }
    }

    /**
     * 本番の処理（OutboundMailManager::createSmtpTransport）で作った接続に、信じる証明書のファイルだけを足す。確かめは外さない。
     * 環境変数（SSL_CERT_FILE）は使えない。Sail の PHP には権限（capability）が付いていて、OpenSSL が読まないため
     */
    private static function trustFakeServer(): void
    {
        $manager = Mail::getFacadeRoot();
        if (! $manager instanceof OutboundMailManager) {
            return;
        }
        $manager->extend('smtp', function (array $config) use ($manager): EsmtpTransport {
            $transport = (new ReflectionMethod($manager, 'createSmtpTransport'))->invoke($manager, $config);
            $stream = $transport instanceof EsmtpTransport ? $transport->getStream() : null;
            if (! $transport instanceof EsmtpTransport || ! $stream instanceof SocketStream) {
                throw new LogicException('SMTP の送る仕組みの形が変わった');
            }
            $stream->setStreamOptions(array_replace_recursive($stream->getStreamOptions(), ['ssl' => ['cafile' => FakeCertificates::authorities()]]));

            return $transport;
        });
    }

    /**
     * 実際の config/mail.php の smtp と同じ定義で、送信先と認証だけを決めたもの
     *
     * @return array<string, mixed>
     */
    public static function smtp(int $port): array
    {
        return [
            'transport' => 'smtp', 'scheme' => null, 'url' => null, 'host' => '127.0.0.1', 'port' => $port,
            'username' => 'tulpa-smtp', 'password' => self::PASSWORD, 'timeout' => self::timeout(), 'local_domain' => 'tulpa.example.net',
        ];
    }

    /**
     * @param  array<array-key, mixed>  $children
     * @return array<string, mixed>
     */
    public static function group(string $transport, array $children): array
    {
        return ['transport' => $transport, 'mailers' => $children, 'retry_after' => 60];
    }

    private static function timeout(): mixed
    {
        $config = require base_path('config/mail.php');

        return data_get($config, 'mailers.smtp.timeout');
    }
}

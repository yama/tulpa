<?php

namespace Tests\Support;

use RuntimeException;

/**
 * 127.0.0.1 だけで待つ偽の SMTP サーバー（ExecPlan 026 U2）。別のプロセスで動かし、この値が捨てられたら止める
 */
final class FakeSmtpServer
{
    /**
     * @param  resource  $process
     */
    private function __construct(private $process, public readonly int $port, private readonly string $log) {}

    /**
     * @param  'accept'|'reject'|'auth'|'silent'|'hang-ehlo'|'hang-mail'|'hang-first'  $mode  受け取る・宛先を断る・認証を断る・つながるが何も返さない・EHLO か MAIL から先に答えない・最初の接続だけ MAIL から先に答えない
     * @param  'starttls'|'none'|'refuse'|'hang'|'no-ehlo'|'busy'|'implicit'  $encryption  暗号化のしかた（tests/Fixtures/mail/smtp-server.php）
     * @param  'trusted'|'untrusted'|'wrong-name'  $certificate  信じられる証明書・自己署名で知らない証明書・名前の合わない証明書
     */
    public static function start(string $mode = 'accept', string $encryption = 'starttls', string $certificate = 'trusted'): self
    {
        $log = tempnam(sys_get_temp_dir(), 'tulpa-smtp-');
        if ($log === false) {
            throw new RuntimeException('偽の送信先の記録を作れない');
        }
        $process = proc_open([PHP_BINARY, base_path('tests/Fixtures/mail/smtp-server.php'), $mode, $log, FakeCertificates::path($certificate), $encryption], [1 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('偽の送信先を起動できない');
        }
        $port = (int) fgets($pipes[1]);
        if ($port === 0) {
            throw new RuntimeException('偽の送信先が待ち始めない');
        }

        return new self($process, $port, $log);
    }

    /**
     * 受け取った行（つながっただけなら「接続」だけ、つながっていなければ空）
     */
    public function received(): string
    {
        return (string) file_get_contents($this->log);
    }

    /**
     * 誰も待っていないポート
     */
    public static function closedPort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        if ($server === false) {
            throw new RuntimeException('空いているポートを取れない');
        }
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public function __destruct()
    {
        proc_terminate($this->process, 9);
        proc_close($this->process);
        unlink($this->log);
    }
}

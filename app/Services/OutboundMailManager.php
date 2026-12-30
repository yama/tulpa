<?php

namespace App\Services;

use App\Exceptions\OutboundMailBlockedException;
use Illuminate\Mail\MailManager;
use InvalidArgumentException;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * 本番以外では、メールを外へ送らない MailManager（ExecPlan 026 U2。open-questions.md「2.12」）。本番では、暗号化できない送信サーバーへ送らない（同「7.31」）。
 *
 * 既定のメーラーも、名前で選んだメーラーも、failover・roundrobin の中のメーラーも、送信の仕組み（transport）は createSymfonyTransport で
 * 作られる。ここで、許した transport のほかをすべて断る（知らないものも断る）。見るのは MAIL_URL を解いた後の値
 */
final class OutboundMailManager extends MailManager
{
    /** 外へ送らない transport */
    public const LOCAL = ['log', 'array'];

    /** ほかのメーラーへ渡すだけの transport。中のメーラーも1つずつ同じ検査を通る */
    public const GROUPS = ['failover', 'roundrobin'];

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws OutboundMailBlockedException 本番以外で、許した transport でない
     */
    #[Override]
    public function createSymfonyTransport(array $config)
    {
        if (! $this->app->environment('production')) {
            $transport = $config['transport'] ?? config('mail.driver');
            // extend で足した処理は、名前が log でも中身が分からない
            if (! is_string($transport) || ! in_array($transport, [...self::LOCAL, ...self::GROUPS], true) || isset($this->customCreators[$transport])) {
                throw new OutboundMailBlockedException;
            }
        }

        return parent::createSymfonyTransport($config);
    }

    /**
     * 送信サーバーとの暗号化を、いつも必須にする（open-questions.md「7.31」）。failover・roundrobin の中も、名前で選んだメーラーも、ここを通る。
     * 本番以外では、上の createSymfonyTransport が smtp を断るので、ここには来ない
     *
     * @param  array<array-key, mixed>  $config
     */
    #[Override]
    protected function createSmtpTransport(array $config)
    {
        return parent::createSmtpTransport([...$config, ...array_fill_keys(SmtpEncryption::OPTIONS, true)]);
    }

    /**
     * MAIL_URL を解いた後の、実際に使われる設定。メーラーの定義が無ければ null
     *
     * @return array<array-key, mixed>|null
     *
     * @throws InvalidArgumentException MAIL_URL の形が正しくない
     */
    public function resolvedConfig(string $name): ?array
    {
        return $this->getConfig($name);
    }

    /**
     * @return array<array-key, mixed>|null
     */
    #[Override]
    protected function getConfig(string $name)
    {
        try {
            /** @var array<array-key, mixed>|null */
            return parent::getConfig($name);
        } catch (Throwable) {
            // 元の例外のトレースには、パスワードを含む MAIL_URL が引数として残る
            throw new InvalidArgumentException("メーラー {$name} の MAIL_URL の形が正しくない");
        }
    }

    /**
     * 標準との違いは、渡すログだけ。標準は、中のメーラーの失敗を例外ごとログに書き、トレースに認証の値が残りうる
     *
     * @param  array<array-key, mixed>  $config
     */
    #[Override]
    protected function createRoundrobinTransportOfClass(array $config, string $class)
    {
        $transports = [];
        foreach (is_array($config['mailers'] ?? null) ? $config['mailers'] : [] as $name) {
            $mailer = is_string($name) ? $this->getConfig($name) : null;
            if ($mailer === null) {
                throw new InvalidArgumentException('failover か roundrobin の中に、定義の無いメーラーがある');
            }
            $transports[] = $this->createSymfonyTransport($mailer);
        }
        $retryAfter = $config['retry_after'] ?? null;

        return new $class($transports, is_numeric($retryAfter) ? (int) $retryAfter : 60, new MailFailureLogger($this->app->make(LoggerInterface::class)));
    }
}

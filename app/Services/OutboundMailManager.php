<?php

namespace App\Services;

use App\Exceptions\OutboundMailBlockedException;
use Illuminate\Mail\MailManager;
use InvalidArgumentException;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Throwable;

/**
 * 本番以外では、メールを外へ送らない MailManager（ExecPlan 026 U2。open-questions.md「2.12」）。本番では、暗号化できない送信サーバーへ送らない（同「7.31」）。
 * 本番以外の例外は、開発環境（local）の Mailpit だけ（同「7.40」）。外へ転送しない、Compose の中の受け皿なので。
 * デモの間は、どの環境でも、どのメーラーでも送らない（ExecPlan 040 U2。access-control-and-roles.md「6.21」）。
 *
 * 既定のメーラーも、名前で選んだメーラーも、failover・roundrobin の中のメーラーも、送信の仕組み（transport）は allowedTransport() で
 * 作られる。ここで、許した transport のほかをすべて断る（知らないものも断る）。見るのは MAIL_URL を解いた後の値。
 * 一度作ったメーラーは使い回され、送信の仕組みを作り直さないので、デモ中かは、OutboundMailer が送る直前に、そのつど見る
 */
final class OutboundMailManager extends MailManager
{
    /** 外へ送らない transport */
    public const LOCAL = ['log', 'array'];

    /** ほかのメーラーへ渡すだけの transport。中のメーラーも1つずつ同じ検査を通る */
    public const GROUPS = ['failover', 'roundrobin'];

    /** compose.yaml の mailpit サービスの名前。Compose の中だけで通じる */
    private const MAILPIT_HOST = 'mailpit';

    /**
     * 送る直前にデモ中かを見るメーラーを作る。名前で選ぶメーラーも、ここで作られる（resolve() が、名前を付けて呼ぶ）。標準との違いは、メーラーのクラスだけ
     *
     * @param  array<array-key, mixed>  $config
     *
     * @throws OutboundMailBlockedException 本番以外で、許した transport でない。名前を付けずに作るとき（Mail::build()）は、デモの間か、デモ中かを読めないときも
     */
    #[Override]
    public function build($config)
    {
        $name = $config['name'] ?? null;
        if ($name === null) {
            // その場で作ってすぐ使うものなので、作るところで断る。名前で選ぶメーラーは、作るだけでは DB を読まない
            $this->assertNotDemo();
        }
        $mailer = new OutboundMailer(is_string($name) ? $name : 'ondemand', $this->app->make('view'), $this->allowedTransport($config), $this->app->make('events'), $this->assertNotDemo(...));
        if ($this->app->bound('queue')) {
            $mailer->setQueue($this->app->make('queue'));
        }

        return $mailer;
    }

    /**
     * 送信の仕組みだけを直に取り出す道。メーラーの検査を通らずに送れるので、ここでデモ中かを見る。アプリの中では使っていない
     *
     * @param  array<array-key, mixed>  $config
     *
     * @throws OutboundMailBlockedException 本番以外で、許した transport でない。デモの間か、デモ中かを読めない
     */
    #[Override]
    public function createSymfonyTransport(array $config)
    {
        $this->assertNotDemo();

        return $this->allowedTransport($config);
    }

    /**
     * @param  array<array-key, mixed>  $config
     *
     * @throws OutboundMailBlockedException 本番以外で、許した transport でない
     */
    private function allowedTransport(array $config): TransportInterface
    {
        if (! $this->app->environment('production') && ! $this->isMailpit($config)) {
            $transport = $config['transport'] ?? config('mail.driver');
            // extend で足した処理は、名前が log でも中身が分からない
            if (! is_string($transport) || ! in_array($transport, [...self::LOCAL, ...self::GROUPS], true) || isset($this->customCreators[$transport])) {
                throw new OutboundMailBlockedException;
            }
        }

        return parent::createSymfonyTransport($config);
    }

    /**
     * 開発環境の Mailpit へ渡す設定か。localhost などは、本物の送信サーバーがありうるので通さない
     *
     * @param  array<array-key, mixed>  $config  MAIL_URL を解いた後の、メーラーの設定
     */
    public function isMailpit(array $config): bool
    {
        return $this->app->environment('local')
            && ($config['transport'] ?? null) === 'smtp'
            && ($config['host'] ?? null) === self::MAILPIT_HOST
            && ! isset($this->customCreators['smtp']);
    }

    private function assertNotDemo(): void
    {
        $refusal = $this->app->make(DemoMode::class)->sendingRefusal();
        if ($refusal !== null) {
            throw new OutboundMailBlockedException($refusal);
        }
    }

    /**
     * 送信サーバーとの暗号化を、いつも必須にする（open-questions.md「7.31」）。failover・roundrobin の中も、名前で選んだメーラーも、ここを通る。
     * 本番以外でここに来るのは、暗号化に対応していない開発環境の Mailpit だけ。暗号化せずに渡す
     *
     * @param  array<array-key, mixed>  $config
     */
    #[Override]
    protected function createSmtpTransport(array $config)
    {
        return parent::createSmtpTransport([...$config, ...array_fill_keys(SmtpEncryption::OPTIONS, ! $this->isMailpit($config))]);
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
            $transports[] = $this->allowedTransport($mailer);
        }
        $retryAfter = $config['retry_after'] ?? null;

        return new $class($transports, is_numeric($retryAfter) ? (int) $retryAfter : 60, new MailFailureLogger($this->app->make(LoggerInterface::class)));
    }
}

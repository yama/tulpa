<?php

namespace App\Services;

use App\Exceptions\OutboundMailBlockedException;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\View\Factory;
use Illuminate\Mail\Mailer;
use Override;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;

/**
 * 送る直前に、そのつど、送ってよいかを確かめるメーラー（ExecPlan 040 U2。access-control-and-roles.md「6.21」）。OutboundMailManager が作るのは、どれもこれ。
 *
 * Mailer の送り方（send・sendNow・raw・html・plain・Mailable・通知）は、どれも sendSymfonyMessage() だけで送信の仕組みへ渡す。取り出すときには見ないので、
 * メーラーを用意するだけなら DB を読まず、前に取り出したメーラーを使い続けても、送るときに止まる
 */
final class OutboundMailer extends Mailer
{
    /**
     * @param  Closure(): void  $assertSendable  送ってはいけなければ、OutboundMailBlockedException を投げる
     */
    public function __construct(string $name, Factory $views, TransportInterface $transport, ?Dispatcher $events, private readonly Closure $assertSendable)
    {
        parent::__construct($name, $views, $transport, $events);
    }

    /**
     * @throws OutboundMailBlockedException デモの間か、デモ中かを読めない
     */
    #[Override]
    protected function sendSymfonyMessage(Email $message)
    {
        ($this->assertSendable)();

        return parent::sendSymfonyMessage($message);
    }
}

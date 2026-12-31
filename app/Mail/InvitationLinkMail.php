<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;
use SensitiveParameter;

/**
 * 登録リンクのメール（ExecPlan 035 U1。access-control-and-roles.md「6.17」）。どの種類の招待も同じ文。
 * 受け取るのはリンクと期限だけにし、入力された氏名・招待した人・会社名・招待の種類を渡せない形にする
 */
final class InvitationLinkMail extends Mailable implements ShouldQueue
{
    /** メールのクラスは ShouldQueue にする決まり（tests/Arch）。溜めずに送るのは PasswordResetLinkMail と同じ（送るのは SendInvitationMail の sendNow） */
    public string $connection = 'sync';

    public function __construct(#[SensitiveParameter] private readonly string $url, private readonly CarbonImmutable $expiresAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '登録への招待');
    }

    public function content(): Content
    {
        // 文だけのメールなので、記号を HTML の書き方に直さない（HtmlString）
        return new Content(text: 'mail.invitation-link', with: [
            'app' => new HtmlString(config()->string('app.name')),
            'link' => new HtmlString($this->url),
            'expires' => $this->expiresAt->format('Y-m-d H:i'),
        ]);
    }
}

<?php

namespace App\Mail;

use App\Actions\PasswordResetRules;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;
use SensitiveParameter;

/**
 * 再設定リンクのメール（ExecPlan 026 U3）。文だけのメールで、氏名は書かない
 */
final class PasswordResetLinkMail extends Mailable
{
    public function __construct(#[SensitiveParameter] private readonly string $url, private readonly CarbonImmutable $expiresAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'パスワードの再設定');
    }

    public function content(): Content
    {
        // 文だけのメールなので、記号を HTML の書き方に直さない（HtmlString）
        return new Content(text: 'mail.password-reset-link', with: [
            'app' => new HtmlString(config()->string('app.name')),
            'link' => new HtmlString($this->url),
            'expires' => $this->expiresAt->format('Y-m-d H:i'),
            'minutes' => PasswordResetRules::validMinutes(),
        ]);
    }
}

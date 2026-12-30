<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * パスワードが変わったことを知らせるメール（ExecPlan 026 U3）。リンクと、オーナーやエージェントの氏名・メールアドレスは書かない（open-questions.md「2.12」）
 */
final class PasswordChangedMail extends Mailable
{
    public function __construct(private readonly CarbonImmutable $changedAt) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'パスワードが変わりました');
    }

    public function content(): Content
    {
        return new Content(text: 'mail.password-changed', with: [
            'app' => new HtmlString(config()->string('app.name')),
            'changed' => $this->changedAt->format('Y-m-d H:i'),
        ]);
    }
}

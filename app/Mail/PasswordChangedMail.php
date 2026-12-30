<?php

namespace App\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * パスワードが変わったことを知らせるメール（ExecPlan 026 U3）。リンクと、オーナーやエージェントの氏名・メールアドレスは書かない（open-questions.md「2.12」）
 */
final class PasswordChangedMail extends Mailable implements ShouldQueue
{
    /** メールのクラスは ShouldQueue にする決まり（tests/Arch）。常駐のワーカーは無いので、どのキューの設定でも溜めず、DB へも書かない（送るのは DeliverPasswordResetMail の sendNow） */
    public string $connection = 'sync';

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

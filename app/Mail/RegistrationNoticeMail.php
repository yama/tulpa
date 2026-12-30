<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * 新しい登録があったことを、共有アドレスへ知らせるメール（ExecPlan 033 U1。access-control-and-roles.md「6.15」）。
 * 受け取るのは日時とリンクだけにし、登録された人の情報を渡せない形にする
 */
final class RegistrationNoticeMail extends Mailable implements ShouldQueue
{
    /** メールのクラスは ShouldQueue にする決まり（tests/Arch）。溜めずに送るのは PasswordChangedMail と同じ（送るのは SendRegistrationNotice の sendNow） */
    public string $connection = 'sync';

    public function __construct(private readonly CarbonInterface $registeredAt, private readonly string $url) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'エンジニアの新しい登録がありました');
    }

    public function content(): Content
    {
        // 文だけのメールなので、記号を HTML の書き方に直さない（HtmlString）
        return new Content(text: 'mail.registration-notice', with: [
            'app' => new HtmlString(config()->string('app.name')),
            'registered' => $this->registeredAt->format('Y-m-d H:i'),
            'link' => new HtmlString($this->url),
        ]);
    }
}

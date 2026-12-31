<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * 登録を受け付けたことを、登録した人へ知らせるメール（ExecPlan 033 U2。access-control-and-roles.md「6.15」）。
 * 受け取るのは日時と、導入者が決めた会社名・問い合わせ先だけにし、登録した人が入力した値を渡せない形にする（他人へ好きな文を届ける踏み台にしない）。
 * 問い合わせ先はメールアドレスとは限らないので、返信先は付けない
 */
final class RegistrationAcknowledgementMail extends Mailable implements ShouldQueue
{
    /** メールのクラスは ShouldQueue にする決まり（tests/Arch）。溜めずに送るのは RegistrationNoticeMail と同じ（送るのは SendRegistrationAcknowledgement の sendNow） */
    public string $connection = 'sync';

    public function __construct(private readonly CarbonInterface $registeredAt, private readonly string $companyName, private readonly string $contactPoint) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'エンジニアの登録を受け付けました');
    }

    public function content(): Content
    {
        // 文だけのメールなので、記号を HTML の書き方に直さない（HtmlString）
        return new Content(text: 'mail.registration-acknowledgement', with: [
            'company' => new HtmlString($this->companyName),
            'registered' => $this->registeredAt->format('Y-m-d H:i'),
            'contact' => new HtmlString($this->contactPoint),
        ]);
    }
}

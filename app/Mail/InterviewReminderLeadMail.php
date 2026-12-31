<?php

namespace App\Mail;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * 面談の予定があることを、見込みエンジニア本人へ知らせるメール（ExecPlan 038 U3。access-control-and-roles.md「6.20」）。
 * 受け取るのは、日時と、導入者が決めた会社名・問い合わせ先だけにし、本人が入力した値も、担当者の情報も、リンクも渡せない形にする
 * （アドレスが打ち間違いなら、他人に届くため）
 */
final class InterviewReminderLeadMail extends Mailable implements ShouldQueue
{
    /** メールのクラスは ShouldQueue にする決まり（tests/Arch）。溜めずに送るのは RegistrationNoticeMail と同じ（送るのは SendInterviewReminder の sendNow） */
    public string $connection = 'sync';

    /**
     * @param  bool  $isToday  面談が今日か（違えば明日）
     */
    public function __construct(
        private readonly CarbonInterface $scheduledAt,
        private readonly bool $isToday,
        private readonly string $companyName,
        private readonly string $contactPoint,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->day()}、面談の予定があります");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.interview-reminder-lead', with: $this->values());
    }

    /**
     * 届く文。送る前の見本に使う
     */
    public function sampleText(): string
    {
        return view('mail.interview-reminder-lead', $this->values())->render();
    }

    /**
     * @return array<string, mixed>
     */
    private function values(): array
    {
        // 文だけのメールなので、記号を HTML の書き方に直さない（HtmlString）
        return [
            'day' => $this->day(),
            'scheduled' => $this->scheduledAt->format('Y-m-d H:i'),
            'company' => new HtmlString($this->companyName),
            'contact' => new HtmlString($this->contactPoint),
        ];
    }

    private function day(): string
    {
        return $this->isToday ? '本日' : '明日';
    }
}

<?php

namespace App\Mail;

use App\Enums\InterviewReminderFallback;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * 面談の予定があることを、担当者か共有アドレスへ知らせるメール（ExecPlan 038 U1。access-control-and-roles.md「6.20」）。
 * 受け取るのは、日時・リンク・共有アドレスへ送る理由だけにし、面談の相手の情報を渡せない形にする
 */
final class InterviewReminderAgentMail extends Mailable implements ShouldQueue
{
    /** メールのクラスは ShouldQueue にする決まり（tests/Arch）。溜めずに送るのは RegistrationNoticeMail と同じ（送るのは SendInterviewReminder の sendNow） */
    public string $connection = 'sync';

    /**
     * @param  bool  $isToday  面談が今日か（違えば明日）
     */
    public function __construct(
        private readonly CarbonInterface $scheduledAt,
        private readonly bool $isToday,
        private readonly ?InterviewReminderFallback $fallback,
        private readonly string $url,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->day()}、面談の予定があります");
    }

    public function content(): Content
    {
        return new Content(text: 'mail.interview-reminder-agent', with: $this->values());
    }

    /**
     * 届く文。送る前の見本に使う
     */
    public function sampleText(): string
    {
        return view('mail.interview-reminder-agent', $this->values())->render();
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
            'because' => $this->fallback?->because(),
            'link' => new HtmlString($this->url),
        ];
    }

    private function day(): string
    {
        return $this->isToday ? '本日' : '明日';
    }
}

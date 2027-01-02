<?php

namespace App\Mail;

use App\Services\FailureDetails;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\HtmlString;

/**
 * 予期しないエラーが起きたことを知らせるメール（ExecPlan 041 U2。access-control-and-roles.md「6.22」）。
 * 例外そのものを受け取らず、書いてよいことだけを取り出した FailureDetails を受け取る
 */
final class FailureNoticeMail extends Mailable implements ShouldQueue
{
    /** メールのクラスは ShouldQueue にする決まり（tests/Arch）。溜めずに送る（送るのは FailureNoticeSender の sendNow） */
    public string $connection = 'sync';

    public function __construct(private readonly FailureDetails $details, private readonly string $process, private readonly bool $isAddressMalformed) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'エラーが起きました');
    }

    public function content(): Content
    {
        // 文だけのメールなので、記号を HTML の書き方に直さない（HtmlString）
        return new Content(text: 'mail.failure-notice', with: [
            'app' => new HtmlString(config()->string('app.name')),
            'occurred' => $this->details->occurredAt->format('Y-m-d H:i:s'),
            'logDate' => $this->details->occurredAt->format('Y-m-d'),
            'exceptionType' => new HtmlString($this->details->types[0]),
            'causes' => new HtmlString(implode('、', array_slice($this->details->types, 1))),
            'sourceLine' => new HtmlString($this->details->place),
            'process' => new HtmlString($this->process),
            'isAddressMalformed' => $this->isAddressMalformed,
        ]);
    }
}

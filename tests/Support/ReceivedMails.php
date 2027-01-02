<?php

namespace Tests\Support;

/**
 * 偽の送信サーバー（FakeSmtpServer）が受け取ったメールを、読める形に直したもの（ExecPlan 041 U2）
 */
final readonly class ReceivedMails
{
    private function __construct(public string $headers, public string $subject, public string $body) {}

    /**
     * @return list<self>
     */
    public static function of(FakeSmtpServer $server): array
    {
        preg_match_all('/^DATA\r\n(.*?)\r\n\r\n(.*?)\r\n\.\r\n/ms', $server->received(), $matches, PREG_SET_ORDER);

        return array_map(function (array $match): self {
            $headers = (string) preg_replace('/\r\n[ \t]+/', ' ', $match[1]);
            $body = preg_match('/^Content-Transfer-Encoding: base64/mi', $headers) === 1 ? (string) base64_decode($match[2]) : quoted_printable_decode($match[2]);
            preg_match('/^Subject: (.*)$/m', $headers, $subject);

            $decode = fn (string $line): string => mb_decode_mimeheader(trim($line));

            return new self(implode("\n", array_map($decode, explode("\n", $headers))), $decode($subject[1] ?? ''), str_replace("\r\n", "\n", $body));
        }, $matches);
    }

    /**
     * 件名・ヘッダー・本文のすべて
     */
    public function all(): string
    {
        return "{$this->headers}\n{$this->subject}\n{$this->body}";
    }
}

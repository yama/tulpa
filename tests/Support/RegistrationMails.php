<?php

namespace Tests\Support;

use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use LogicException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\HeaderInterface;

use function Pest\Laravel\get;

/**
 * 登録を知らせる2通のメールを、テストで読む道具（ExecPlan 033 U2）
 */
final class RegistrationMails
{
    public const NOTICE = 'エンジニアの新しい登録がありました';

    public const ACKNOWLEDGEMENT = 'エンジニアの登録を受け付けました';

    /**
     * Mail::fake() をやめ、実際のメーラーで送る（送信先は、この後に決める array か 127.0.0.1 の偽の送信先だけ）
     */
    public static function useRealMailer(): void
    {
        app()->forgetInstance('mail.manager');
        Mail::clearResolvedInstance('mail.manager');
    }

    /**
     * array のメーラーに送られた、実際に組み立てられたメール（送った順）。件名を渡すと、その件名のものだけ
     *
     * @return list<Email>
     */
    public static function messages(?string $subject = null): array
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        if (! $transport instanceof ArrayTransport) {
            throw new LogicException('array のメーラーでない');
        }

        $messages = [];
        foreach ($transport->messages() as $sent) {
            $message = $sent instanceof SentMessage ? $sent->getOriginalMessage() : null;
            if (! $message instanceof Email) {
                throw new LogicException('組み立てられたメールでない');
            }
            if ($subject === null || $message->getSubject() === $subject) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * 件名・本文・ヘッダーのすべて。ヘッダーは、組み立てられた形と読める形の両方
     */
    public static function everything(Email $message): string
    {
        $all = $message->getSubject()."\n".$message->getTextBody()."\n".$message->getHtmlBody();
        foreach ($message->getHeaders()->all() as $header) {
            if (! $header instanceof HeaderInterface) {
                throw new LogicException('ヘッダーでない');
            }
            $all .= "\n".$header->toString()."\n".iconv_mime_decode($header->getBodyAsString(), 0, 'UTF-8');
        }

        return $all;
    }

    /**
     * 詳細の「登録のメール」に出ている行（種類 => 結果）。同じ種類が2つ以上あれば例外
     *
     * @return array<string, string>
     */
    public static function shown(EngineerLead $lead): array
    {
        $rows = [];
        foreach (self::cards($lead) as $cells) {
            $type = $cells['種類'] ?? throw new LogicException('種類が無い');
            isset($rows[$type]) && throw new LogicException("{$type} が2つある");
            $rows[$type] = $cells['結果'] ?? '';
        }

        return $rows;
    }

    /**
     * 詳細の「登録のメール」か、渡した見出しの下に出ている記録（項目の名前 => 値）。並びは画面のまま
     *
     * @return list<array<string, string>>
     */
    public static function cards(EngineerLead $lead, string $heading = '登録のメール'): array
    {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent(), LIBXML_NOERROR);
        $path = new DOMXPath($document);
        $rows = [];
        foreach ($path->query('//main//section[h2="'.$heading.'"]//dl') ?: [] as $list) {
            if (! $list instanceof DOMElement) {
                continue;
            }
            $cells = [];
            foreach ($list->getElementsByTagName('dt') as $index => $term) {
                $cells[trim($term->textContent)] = trim((string) preg_replace('/\s+/u', ' ', (string) $list->getElementsByTagName('dd')->item($index)?->textContent));
            }
            $rows[] = $cells;
        }

        return $rows;
    }

    /**
     * メールに入れない語。使わない語は、書き写さずに正本（AGENTS.md の表と、legal-guardrails-for-outsourcing.md「3.1」の最初の一覧）から読む
     *
     * @return list<string>
     */
    public static function avoidedWords(): array
    {
        preg_match('/^### 3\.1 .*?\n((?:- [^\n]+\n)+)/ms', (string) file_get_contents(base_path('docs/notes/legal-guardrails-for-outsourcing.md')), $list);
        preg_match_all('/^- (.+)$/m', $list[1] ?? '', $legal);
        if (count($legal[1]) < 5) {
            throw new LogicException('使わない語の一覧を読めない');
        }

        return [...Terminology::forbiddenTerms((string) file_get_contents(base_path('AGENTS.md'))), ...$legal[1], '至急', '早急', '未対応', 'お早めに', '必ず', '忘れずに', '遅れ', '期限'];
    }

    /**
     * 1つの種類の記録の、結果と理由の種類（作った順）
     *
     * @return list<array{string, string|null}>
     */
    public static function results(string $type): array
    {
        return array_values(EngineerLeadMail::query()->where('type', $type)->orderBy('id')->get()->map(fn (EngineerLeadMail $mail): array => [$mail->result->value, $mail->reason?->value])->all());
    }
}

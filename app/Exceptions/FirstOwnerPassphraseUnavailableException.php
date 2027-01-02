<?php

namespace App\Exceptions;

use App\Services\FirstOwnerPassphrase;
use RuntimeException;

/**
 * 最初のオーナーを作る画面の合言葉を、用意できない（ExecPlan 043）。文は画面にそのまま出すので、サーバーの絶対パスを入れない
 */
final class FirstOwnerPassphraseUnavailableException extends RuntimeException
{
    private const WRITABLE = 'Tulpa の storage フォルダと、その中のフォルダに、Web サーバー（PHP）が書き込めるようにしてください。';

    /**
     * @param  string  $reason  同じ理由かを見分ける値（ログの間引きに使う）
     * @param  list<string>  $steps  直し方
     */
    private function __construct(string $message, public readonly string $reason, public readonly array $steps)
    {
        parent::__construct($message);
    }

    public static function notWritable(): self
    {
        return new self('合言葉のファイル（'.FirstOwnerPassphrase::PATH.'）を作れません。', 'not-writable', [self::WRITABLE, '直したら、この画面を開き直してください。']);
    }

    public static function unreadable(): self
    {
        return new self('合言葉のファイル（'.FirstOwnerPassphrase::PATH.'）から、合言葉を読み取れません。', 'unreadable', [
            'そのファイルを消して、この画面を開き直してください。新しいファイルができます。',
            '消しても同じときは、'.self::WRITABLE,
        ]);
    }
}

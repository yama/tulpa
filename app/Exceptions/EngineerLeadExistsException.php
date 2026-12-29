<?php

namespace App\Exceptions;

use DomainException;

/**
 * 見込みを選ばない招待のメールアドレスに、まだ正式登録していない見込みエンジニアがいるときの例外（open-questions.md「2.8」）。
 * 文は日本語で、画面にそのまま出せる。投げたとき DB は何も変わっていない
 */
final class EngineerLeadExistsException extends DomainException
{
    /**
     * @param  non-empty-list<int>  $leadIds  その見込みの全員（どの人から招待するかを、詳細を見て選んでもらう）
     */
    public function __construct(public readonly array $leadIds)
    {
        parent::__construct('このメールアドレスの見込みエンジニアがいるので、招待は作っていません。下の詳細を開いて、そこから招待してください。');
    }
}

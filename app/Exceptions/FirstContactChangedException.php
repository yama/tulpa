<?php

namespace App\Exceptions;

use App\Models\EngineerLead;
use App\View\EngineerLeadDisplay;
use DomainException;

/**
 * 画面を開いた後に、ほかの人が初回連絡を記録したか、直したか、未実施に戻していたときの例外（ExecPlan 028 U3。open-questions.md「2.14」）。
 * 文は日本語で、今の値を含み、画面にそのまま出せる。氏名とメールアドレスは入れない。投げたとき DB は何も変わっていない
 */
final class FirstContactChangedException extends DomainException
{
    /**
     * @param  EngineerLead  $current  読み直した今の見込み
     * @param  bool  $wasRecorded  画面を開いた時点で記録があったか
     */
    public static function from(EngineerLead $current, bool $wasRecorded): self
    {
        if ($current->first_contacted_at === null) {
            return new self('画面を開いた後に、初回連絡が未実施に戻っています。今回の操作は反映していません。');
        }

        $now = '今の記録は '.EngineerLeadDisplay::dateTime($current->first_contacted_at)."、{$current->first_contact_method?->label()}です。今回の操作は反映していません。";

        return new self(($wasRecorded ? '画面を開いた後に、初回連絡の記録が変わっています。' : '先に初回連絡が記録されています。').$now);
    }
}

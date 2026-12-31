<?php

namespace App\Actions;

use App\Exceptions\InterviewSupplementLinkNotIssuableException;
use App\Models\EngineerLead;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * 面談の補足を書くリンクを出し直す（ExecPlan 036 U3。access-control-and-roles.md「6.18」）。前のリンクは使えなくなり、期限と通数を数え直す。
 * 届いた補足は変えない。期限切れでも、通数に達していても出し直せる。行ってよい人かは、呼ぶ側が先に確かめる
 *
 * - 画面に出した時点のリンク（$stamp）が今のリンクと違えば、何も変えない。応答の画面を読み込み直すと同じ送信がもう一度届き、
 *   渡したばかりのリンクが使えなくなるため（ReissueInvitation と同じ）
 * - 送信（SendInterviewSupplement）と同じく、見込み → リンクの順にロックする。外側のトランザクションの中から呼ばない
 */
final class ReissueInterviewSupplementLink
{
    /** 自分の送り直しでも、ほかの人がさらに出し直した後でも合う文にする */
    public const ALREADY_REISSUED = '補足を書くリンクは、既に出し直されています。今の操作では、リンクを変えていません。手元のリンクが使えなければ、もう一度出し直してください。';

    public const GONE = '補足を書くリンクは、既に取り消されています。新しいリンクは作っていません。';

    public function __construct(private readonly InterviewSupplementLinkRules $rules) {}

    /**
     * @throws InterviewSupplementLinkNotIssuableException 出し直せない（何も変えていない）
     * @throws ModelNotFoundException<EngineerLead> 画面を開いた後に、見込みが消された
     */
    public function handle(EngineerLead $lead, string $stamp): IssuedInterviewSupplementLink
    {
        if ($this->rules->problems() !== []) {
            throw new InterviewSupplementLinkNotIssuableException(IssueInterviewSupplementLink::MISCONFIGURED);
        }

        return DB::transaction(function () use ($lead, $stamp): IssuedInterviewSupplementLink {
            if (InterviewSupplementLinkRules::lockLead($lead->id) === null) {
                throw (new ModelNotFoundException)->setModel(EngineerLead::class);
            }
            $link = InterviewSupplementLinkRules::lockLinkOf($lead->id);
            if (InterviewSupplementLinkRules::isRegistered($lead->id)) {
                throw new InterviewSupplementLinkNotIssuableException(IssueInterviewSupplementLink::REGISTERED);
            }
            if ($link === null) {
                throw new InterviewSupplementLinkNotIssuableException(self::GONE);
            }
            if (! hash_equals($link->stamp(), $stamp)) {
                throw new InterviewSupplementLinkNotIssuableException(self::ALREADY_REISSUED);
            }

            return InterviewSupplementLinkRules::renew($link);
        });
    }
}

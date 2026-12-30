<?php

namespace App\Actions;

use App\Exceptions\InterviewSupplementLinkNotIssuableException;
use App\Models\EngineerLead;
use App\Models\InterviewSupplementLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * 正式登録の前の見込みエンジニアに渡す、面談の補足を書くリンクを出す（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。
 * 行ってよい人かは、呼ぶ側が先に確かめる（InterviewSupplementLinkPolicy::create）
 *
 * - 見込みの状態・面談の記録・招待中かは見ない（出せるかどうかから、面談の結果が本人に分かるため）
 * - リンクは見込み1人に1つ。見込みの行をロックしてから、もう出してあるかを見る。同時に出しても、後のほうは断る
 */
final class IssueInterviewSupplementLink
{
    public const MISCONFIGURED = '設定が足りないので、補足を書くリンクを出せません。';

    public const REGISTERED = 'この見込みエンジニアは正式登録済みなので、補足を書くリンクは出せません。';

    public const ISSUED = '補足を書くリンクは、もう出してあります。新しいリンクは作っていません。';

    public function __construct(private readonly InterviewSupplementLinkRules $rules) {}

    /**
     * @throws InterviewSupplementLinkNotIssuableException 出せない（何も変えていない）
     * @throws ModelNotFoundException<EngineerLead> 画面を開いた後に、見込みが消された
     */
    public function handle(EngineerLead $lead): IssuedInterviewSupplementLink
    {
        if ($this->rules->problems() !== []) {
            throw new InterviewSupplementLinkNotIssuableException(self::MISCONFIGURED);
        }

        return DB::transaction(function () use ($lead): IssuedInterviewSupplementLink {
            if (InterviewSupplementLinkRules::lockLead($lead->id) === null) {
                throw (new ModelNotFoundException)->setModel(EngineerLead::class);
            }
            if (($reason = self::blockedReason($lead)) !== null) {
                throw new InterviewSupplementLinkNotIssuableException($reason);
            }

            $token = InterviewSupplementLinkRules::newToken();
            $expiresAt = CarbonImmutable::now()->addDays(InterviewSupplementLinkRules::VALID_DAYS);
            (new InterviewSupplementLink)->forceFill([
                'engineer_lead_id' => $lead->id,
                'token_hash' => InterviewSupplementLinkRules::hash($token),
                'expires_at' => $expiresAt,
                'received_count' => 0,
            ])->save();

            return new IssuedInterviewSupplementLink($token, $expiresAt);
        });
    }

    /**
     * 見込みの今の様子で、出せない理由（出せるなら null）
     *
     * @phpstan-impure DB を読むので、呼ぶたびに変わりうる
     */
    public static function blockedReason(EngineerLead $lead): ?string
    {
        return match (true) {
            InterviewSupplementLinkRules::isRegistered($lead->id) => self::REGISTERED,
            $lead->interviewSupplementLink()->exists() => self::ISSUED,
            default => null,
        };
    }
}

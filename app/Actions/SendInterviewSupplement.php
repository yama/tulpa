<?php

namespace App\Actions;

use App\Enums\InterviewSupplementSource;
use App\Exceptions\InterviewSupplementNotSavedException;
use App\Exceptions\UnusableInterviewSupplementLinkException;
use App\Models\InterviewSupplement;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/**
 * リンクを受け取った人が、面談の補足を1通送る（ExecPlan 036 U2。access-control-and-roles.md「6.18」）
 *
 * - どの見込みへの補足かは、リンクの行だけで決める。日時と、どこから届いたかも、送られた値でなくここで決める
 * - 見込み → リンクの順にロックし、使えるかを確かめ直してから、補足を足して通数を数える。どちらかだけが残ることは無い。
 *   外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に決まらないように。ContractRules）
 * - 本文とリンクの元の値は、例外の文・元の例外・トレースの引数に残さない
 */
final class SendInterviewSupplement
{
    public function __construct(private readonly InterviewSupplementLinkRules $rules) {}

    /**
     * @throws UnusableInterviewSupplementLinkException 使えないリンク
     * @throws InterviewSupplementNotSavedException
     */
    public function handle(#[SensitiveParameter] string $token, #[SensitiveParameter] string $content): void
    {
        $found = $this->rules->usable($token);

        DB::transaction(function () use ($found, $token, $content): void {
            $link = InterviewSupplementLinkRules::lockUsable($found, $token);

            try {
                (new InterviewSupplement)->forceFill([
                    'engineer_lead_id' => $link->engineer_lead_id,
                    'source' => InterviewSupplementSource::Link,
                    'content' => $content,
                    'logged_at' => now(),
                ])->save();
                $link->forceFill(['received_count' => $link->received_count + 1])->save();
            } catch (QueryException $exception) {
                throw InterviewSupplementNotSavedException::from($exception);
            }
        });
    }
}

<?php

namespace App\Actions;

use App\Exceptions\EngineerLeadNotDeletableException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 見込みエンジニアを消す（ExecPlan 028 U4。access-control-and-roles.md「6.10」）。行ってよい人かは、呼ぶ側が先に確かめる（EngineerLeadPolicy::delete）
 *
 * - 見込みの行をロックしてから、指している記録が無いことを確かめる。外側のトランザクションの中から呼ばない（読み取りの時点がロックの
 *   前に決まらないように。ContractRules）
 * - 確かめた後に割り込んだ記録と、ここで知らない表からの参照は、外部キーが拒む。これも同じ例外にする
 * - その見込みの面談メモを、本文を消したものも含めて、先に行ごと消す（ExecPlan 029 U3。access-control-and-roles.md「6.11」）。見込みを消せなければ、
 *   面談メモも残る
 * - 消した人の id・見込みの id・一緒に消した面談メモの件数をログに残す（日時はログの行に付く）。残せなければ消さないよう、トランザクションの中で書く。
 *   LOG_LEVEL を上げた環境でも残るよう warning にする。氏名とメールアドレスは入れない。
 *   トランザクションの確定に失敗すると、消えていないのに、消したというログだけが残る
 */
final class DeleteEngineerLead
{
    public const REGISTERED = 'この見込みエンジニアは正式登録済みなので、消せません。';

    public const INVITED = 'この見込みエンジニアは招待中なので、消せません。エンジニアの一覧の「招待中」で招待を取り消すと、消せるようになります。';

    public const REFERENCED = 'この見込みエンジニアは、ほかの記録から使われているので、消せません。';

    /** 外部キーの制約が親の行の削除を拒んだときの番号（MySQL・MariaDB。1217 は、制約の詳細を見る権限が無いとき） */
    private const PARENT_ROW_REFERENCED = [1451, 1217];

    /**
     * @throws EngineerLeadNotDeletableException
     */
    public function handle(User $actor, EngineerLead $lead): void
    {
        DB::transaction(function () use ($actor, $lead): void {
            $current = EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id']);

            if (($reason = self::blockedReason($current)) !== null) {
                throw new EngineerLeadNotDeletableException($reason);
            }

            try {
                $noteCount = InterviewNote::query()->where('engineer_lead_id', $current->id)->delete();
                EngineerLead::query()->whereKey($current->id)->delete();
            } catch (QueryException $exception) {
                if (! in_array($exception->errorInfo[1] ?? null, self::PARENT_ROW_REFERENCED, true)) {
                    throw $exception;
                }

                throw new EngineerLeadNotDeletableException(self::blockedReason($current) ?? self::REFERENCED);
            }

            Log::warning('見込みエンジニアを消した', ['user_id' => $actor->id, 'engineer_lead_id' => $current->id, 'interview_note_count' => $noteCount]);
        });
    }

    /**
     * 消せない理由（消せるなら null）。画面が、消す操作の代わりに出す。招待中かを先に読む（InviteEngineer と同じ理由）
     *
     * @phpstan-impure DB を読むので、呼ぶたびに変わりうる
     */
    public static function blockedReason(EngineerLead $lead): ?string
    {
        $isInvited = Invitation::query()->where('engineer_lead_id', $lead->id)->exists();

        return match (true) {
            Engineer::query()->where('engineer_lead_id', $lead->id)->exists() => self::REGISTERED,
            $isInvited => self::INVITED,
            default => null,
        };
    }
}

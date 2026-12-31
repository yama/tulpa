<?php

namespace App\Actions;

use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use App\Enums\InterviewReminderOutcome;
use App\Exceptions\InterviewReminderNotSentException;
use App\Mail\InterviewReminderAgentMail;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use App\Services\InterviewReminderPlan;
use App\Services\InterviewReminderRules;
use App\Services\LinkIssuance;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Mail\Mailer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 面談の予定があることを、担当者か共有アドレスへ知らせる（ExecPlan 038 U1・U2。access-control-and-roles.md「6.20」）。手で送ってよい人かは、呼ぶ側が
 * 先に確かめる（EngineerLeadPolicy::update）
 *
 * - 見込みの行をロックしてから読み直して判定し（InterviewReminderRules）、「送信前」の行を足す（claim()）。外側のトランザクションの中から呼ばない
 *   （読み取りの時点がロックの前に決まらないように。DeleteEngineerLead と同じ）
 * - 送るのは、確定してロックを外した後（deliver()）。送信サーバーを待つ間、日時の変更・見込みの削除とほかの人の操作を待たせない
 * - 途中で落ちると「送信前」が残る。時間がたつまでは、手でもう一度送れない。自動では、その面談にもう送らない
 */
final class SendInterviewReminder
{
    public const CHANGED = 'この画面を開いた後に、面談の確定日時・担当者・リマインダーの記録などが変わりました。今回は送っていません。下の「面談のリマインダー」で今の内容を確かめ、まだ要るときは、もう一度送ってください。';

    public function __construct(
        private readonly InterviewReminderRules $rules,
        private readonly LinkIssuance $links,
        private readonly DeliverEngineerLeadMail $deliver,
    ) {}

    /**
     * 手で送る
     *
     * @param  string  $openedKey  画面を開いたときの InterviewReminderPlan::$openedKey（無いか、形が違えば空文字）
     * @return EngineerLeadMail|null 結果の付いた記録。送っている間に見込みが消されていれば null
     *
     * @throws InterviewReminderNotSentException
     */
    public function byHand(User $actor, EngineerLead $lead, string $openedKey): ?EngineerLeadMail
    {
        [$record, $plan] = $this->claim($lead->id, function (EngineerLead $current, InterviewReminderPlan $plan) use ($actor, $openedKey): EngineerLeadMail {
            if ($plan->refusal !== null) {
                throw new InterviewReminderNotSentException($plan->refusal->message());
            }
            if ($plan->openedKey !== $openedKey) {
                throw new InterviewReminderNotSentException(self::CHANGED);
            }

            return EngineerLeadMail::recordPendingReminder($current, EngineerLeadMailType::InterviewReminderAgent, $actor);
        });
        $this->deliver($record, $plan);

        return $record->fresh();
    }

    /**
     * 自動で送る（ExecPlan 038 U2）。送る番かは、見込みの行をロックしてから読み直した値で決める。設定か知らせる相手が足りなければ、同じロックの中で
     * 「送らなかった」を残し、同じ面談では繰り返さない
     */
    public function automatically(int $leadId): InterviewReminderOutcome
    {
        try {
            [$record, $plan] = $this->claim($leadId, function (EngineerLead $current, InterviewReminderPlan $plan): ?EngineerLeadMail {
                if (! $plan->isDueAutomatically) {
                    return null;
                }
                $record = EngineerLeadMail::recordPendingReminder($current, EngineerLeadMailType::InterviewReminderAgent, null);
                if ($plan->refusal !== null) {
                    $record->finish(EngineerLeadMailResult::Skipped, $plan->refusal->skipReason());
                }

                return $record;
            });
        } catch (ModelNotFoundException) {
            // 対象を調べた後に、見込みが消された
            return InterviewReminderOutcome::NotDue;
        }

        if ($record === null) {
            return InterviewReminderOutcome::NotDue;
        }
        if ($plan->refusal === null) {
            $this->deliver($record, $plan);
        }

        return match ($record->fresh()?->result) {
            null => InterviewReminderOutcome::Removed,
            EngineerLeadMailResult::Sent => InterviewReminderOutcome::Sent,
            EngineerLeadMailResult::Failed => InterviewReminderOutcome::Failed,
            EngineerLeadMailResult::Skipped => InterviewReminderOutcome::Skipped,
            // DeliverEngineerLeadMail は、思わぬ例外を外へ出さず、ログに残して「送信前」のままにする
            EngineerLeadMailResult::Pending => InterviewReminderOutcome::Unfinished,
        };
    }

    /**
     * 見込みの行のロックの中で読み直して判定し、送るなら「送信前」の記録を確定する。同時の操作は、この記録を見て止まる
     *
     * @template T of EngineerLeadMail|null
     *
     * @param  Closure(EngineerLead, InterviewReminderPlan): T  $record  送り方ごとの条件を見て、記録を残す
     * @return array{T, InterviewReminderPlan}
     */
    private function claim(int $leadId, Closure $record): array
    {
        return DB::transaction(function () use ($leadId, $record): array {
            $current = EngineerLead::query()->whereKey($leadId)->lockForUpdate()->firstOrFail(InterviewReminderRules::LEAD_COLUMNS);
            $plan = $this->rules->judge($current);

            return [$record($current, $plan), $plan];
        });
    }

    /**
     * 確保した1通を送り、結果を記録に付ける。例外は外へ出ない（DeliverEngineerLeadMail）
     */
    private function deliver(EngineerLeadMail $record, InterviewReminderPlan $plan): void
    {
        $this->deliver->handle($record, fn () => null, fn (Mailer $mailer) => $mailer->to($plan->address)->sendNow(new InterviewReminderAgentMail(
            self::scheduledAt($record),
            isToday: self::scheduledAt($record)->isSameDay($record->recorded_at),
            fallback: $plan->fallback,
            url: $this->links->publicUrl('agent.engineers.leads.show', ['engineerLead' => (string) $record->engineer_lead_id]),
        )));
    }

    private static function scheduledAt(EngineerLeadMail $record): CarbonInterface
    {
        return $record->interview_scheduled_at ?? throw new LogicException('面談の日時の無いリマインダーの記録');
    }
}

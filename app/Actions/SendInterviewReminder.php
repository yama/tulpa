<?php

namespace App\Actions;

use App\Enums\EngineerLeadMailType;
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
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * 面談の予定があることを、担当者か共有アドレスへ知らせる（ExecPlan 038 U1。access-control-and-roles.md「6.20」）。行ってよい人かは、呼ぶ側が先に
 * 確かめる（EngineerLeadPolicy::update）
 *
 * - 見込みの行をロックしてから読み直して判定し（InterviewReminderRules）、「送信前」の行を足す（claim()）。外側のトランザクションの中から呼ばない
 *   （読み取りの時点がロックの前に決まらないように。DeleteEngineerLead と同じ）
 * - 送るのは、確定してロックを外した後（deliver()）。送信サーバーを待つ間、日時の変更・見込みの削除とほかの人の操作を待たせない
 * - 途中で落ちると「送信前」が残る。時間がたつまでは、もう一度送れない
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
        [$record, $plan] = $this->claim($lead->id, $actor, function (InterviewReminderPlan $plan) use ($openedKey): void {
            if ($plan->openedKey !== $openedKey) {
                throw new InterviewReminderNotSentException(self::CHANGED);
            }
        });
        $this->deliver($record, $plan);

        return $record->fresh();
    }

    /**
     * 見込みの行のロックの中で、送ってよいかを確かめ、「送信前」の記録を確定する。同時の操作は、この記録を見て止まる
     *
     * @param  User|null  $sentBy  手で送る人（自動なら null）
     * @param  Closure(InterviewReminderPlan): void  $check  送り方ごとの条件。送らないなら例外を投げる
     * @return array{EngineerLeadMail, InterviewReminderPlan}
     *
     * @throws InterviewReminderNotSentException
     */
    private function claim(int $leadId, ?User $sentBy, Closure $check): array
    {
        return DB::transaction(function () use ($leadId, $sentBy, $check): array {
            $current = EngineerLead::query()->whereKey($leadId)->lockForUpdate()->firstOrFail(InterviewReminderRules::LEAD_COLUMNS);
            $plan = $this->rules->judge($current);
            if ($plan->refusal !== null) {
                throw new InterviewReminderNotSentException($plan->refusal->message());
            }
            $check($plan);

            return [EngineerLeadMail::recordPendingReminder($current, EngineerLeadMailType::InterviewReminderAgent, $sentBy), $plan];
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

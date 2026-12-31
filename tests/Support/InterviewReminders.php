<?php

namespace Tests\Support;

use App\Http\Controllers\Agent\EngineerLeadInterviewReminderController;
use App\Models\EngineerLead;
use App\Models\User;
use App\Services\InterviewReminderRules;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

use function Pest\Laravel\get;

/**
 * 面談のリマインダーのテストの、例の値と、詳細の読み方（ExecPlan 038 の受け入れ条件の「例の値」）
 */
final class InterviewReminders
{
    public const TYPE = 'interview_reminder_agent';

    public const BUTTON = 'リマインダーを送る</button>';

    /**
     * 確定日時が 2027-01-14 10:00 の「山田 花子」。担当者は、渡さなければ未定
     *
     * @param  array<string, mixed>  $values
     */
    public static function lead(?User $assignee = null, array $values = []): EngineerLead
    {
        return EngineerLead::factory()->createOne([
            'name' => '山田 花子', 'email' => 'hanako@example.com', 'interview_scheduled_at' => '2027-01-14 10:00:00', 'assigned_agent_id' => $assignee?->id, ...$values,
        ]);
    }

    /** 担当者の佐藤 */
    public static function sato(): User
    {
        return User::factory()->agent()->createOne(['name' => '佐藤', 'email' => 'sato@example.com']);
    }

    public static function url(EngineerLead $lead): string
    {
        return route('agent.engineers.leads.interview-reminder.store', $lead);
    }

    /**
     * 詳細の「面談のリマインダー」の節の HTML
     */
    public static function section(EngineerLead $lead): string
    {
        $html = (string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent();

        return preg_match('#<section[^>]*>\s*<h2[^>]*>\s*面談のリマインダー\s*</h2>.*?</section>#s', $html, $found) === 1 ? $found[0] : throw new LogicException('節が無い');
    }

    /**
     * 詳細を開き、送るボタンと一緒に送られる値を返す（ボタンが無ければ null）
     *
     * @return array<string, string>|null
     */
    public static function opened(EngineerLead $lead): ?array
    {
        $section = self::section($lead);
        if (! str_contains($section, self::BUTTON)) {
            return null;
        }

        return preg_match('/name="'.EngineerLeadInterviewReminderController::OPENED_FIELD.'" value="([^"]+)"/', $section, $found) === 1
            ? [EngineerLeadInterviewReminderController::OPENED_FIELD => $found[1]] : throw new LogicException('開いたときの内容の欄が無い');
    }

    /**
     * 今の値で画面を開いたときと同じ、送る値（ボタンが出ないときでも作る。画面によらず直接送るときのため）
     *
     * @return array<string, string>
     */
    public static function fresh(EngineerLead $lead): array
    {
        return [EngineerLeadInterviewReminderController::OPENED_FIELD => app(InterviewReminderRules::class)->judge($lead->refresh())->openedKey];
    }

    /** 番号の回目の、見込みの行のロックの直前に、1回だけ割り込む */
    public static function beforeLock(int $turn, Closure $interrupt): void
    {
        $locks = 0;
        DB::beforeExecuting(function (string $sql) use (&$locks, $turn, $interrupt): void {
            if (str_contains($sql, '`engineer_leads`') && str_ends_with($sql, 'for update') && ++$locks === $turn) {
                $interrupt();
            }
        });
    }
}

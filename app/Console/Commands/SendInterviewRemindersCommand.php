<?php

namespace App\Console\Commands;

use App\Actions\SendInterviewReminder;
use App\Enums\InterviewReminderOutcome;
use App\Models\EngineerLead;
use App\Services\InterviewReminderRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 今日の面談のリマインダーを、まだ知らせていない人の分だけ送る（ExecPlan 038 U2。access-control-and-roles.md「6.20」）。定期の登録は
 * routes/console.php。何度動かしても、同じ面談には1回しか送らない
 *
 * - 1人ずつ、確保してはすぐ送る。送ってよいかは、その人の番に SendInterviewReminder が読み直して決める
 * - メンテナンス中かを、始めるときと、1人ごとの前に見る。Cron へ直接登録した環境では、スケジューラーの守りが効かないため
 * - 1人の失敗で、残りの人を止めない。終了コードを 0 でなくすのは、思わぬ例外のときだけ
 * - 端末には件数だけ、ログには id と種類だけを出す
 */
final class SendInterviewRemindersCommand extends Command
{
    public const MAINTENANCE = 'メンテナンス中なので、面談のリマインダーを送りませんでした。メンテナンスが終わった後の実行で、面談の前の人に送ります。';

    public const STOPPED = 'メンテナンスに入ったので、残りの人には送りませんでした。メンテナンスが終わった後の実行で、面談の前の人に送ります。';

    /**
     * @var string
     */
    protected $signature = 'tulpa:send-interview-reminders';

    /**
     * @var string
     */
    protected $description = '今日の面談のリマインダーを、まだ知らせていない人の分だけ送る（当日の8時から、面談の前まで）';

    public function handle(SendInterviewReminder $send): int
    {
        if ($this->isDown()) {
            $this->warn(self::MAINTENANCE);

            return self::SUCCESS;
        }

        $outcomes = [];
        $errors = 0;
        foreach ($this->leadIds() as $leadId) {
            if ($this->isDown()) {
                $this->warn(self::STOPPED);

                break;
            }
            try {
                $outcomes[] = $send->automatically($leadId);
            } catch (Throwable $exception) {
                // 例外の文には値が入りうるので、種類だけを残す
                Log::error('面談のリマインダーを自動で送る処理に失敗した', ['engineer_lead_id' => $leadId, 'exception_type' => $exception::class, 'code' => $exception->getCode()]);
                $errors++;
            }
        }

        $count = fn (InterviewReminderOutcome $outcome): int => count(array_filter($outcomes, fn (InterviewReminderOutcome $each): bool => $each === $outcome));
        $this->info("面談のリマインダー: 送った {$count(InterviewReminderOutcome::Sent)}件、送れなかった {$count(InterviewReminderOutcome::Failed)}件、送らなかった {$count(InterviewReminderOutcome::Skipped)}件");
        if ($count(InterviewReminderOutcome::Removed) > 0) {
            $this->warn("送っている間に見込みエンジニアが消され、結果を残せなかった {$count(InterviewReminderOutcome::Removed)}件");
        }
        $errors += $count(InterviewReminderOutcome::Unfinished);
        if ($errors > 0) {
            $this->error("処理の途中で失敗した {$errors}件。ログ（storage/logs）を見てください。");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @phpstan-impure 送っている間にも変わりうる
     */
    private function isDown(): bool
    {
        return $this->laravel->isDownForMaintenance();
    }

    /**
     * 今日の、これからの面談の見込み（面談の早い順）。8時の前は空
     *
     * @return list<int>
     */
    private function leadIds(): array
    {
        $now = now();
        if ($now->hour < InterviewReminderRules::AUTOMATIC_FROM_HOUR) {
            return [];
        }

        return array_values(EngineerLead::query()->interviewOn($now)->where('interview_scheduled_at', '>', $now)
            ->orderBy('interview_scheduled_at')->orderBy('id')->get(['id'])->map(fn (EngineerLead $lead): int => $lead->id)->all());
    }
}

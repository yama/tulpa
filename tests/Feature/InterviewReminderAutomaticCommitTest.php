<?php

use App\Http\Controllers\Agent\EngineerLeadInterviewReminderController;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\InterviewReminders;
use Tests\Support\MailConfig;
use Tests\Support\ParallelProcesses;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\travelTo;

// 面談のリマインダーの自動の送信の、同時の実行と、手の送信との重なり（ExecPlan 038 U2）。コマンドを直接、別々のプロセスで動かすので、スケジューラーの
// 重なりの防止は効かない。別の接続から見えるよう本当に確定させるので、RefreshDatabase を使わない（InterviewReminderCommitTest と同じ）

const REMIND_AUTO_NOW = '2027-01-14 08:00:00';

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    travelTo(CarbonImmutable::parse(REMIND_AUTO_NOW, 'Asia/Tokyo'));
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
});

afterEach(function () {
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

/**
 * 別々の担当者（agent1@example.com から）が受け持つ、10:00 の面談の見込み
 *
 * @return list<EngineerLead>
 */
function remindAutoLeads(int $count): array
{
    return array_map(fn (int $number): EngineerLead => InterviewReminders::lead(User::factory()->agent()->createOne(['email' => "agent{$number}@example.com"])), range(1, $count));
}

/**
 * どのプロセスかによらず、届いた宛先（並べ替える）
 *
 * @param  list<string>  $results
 * @return list<string>
 */
function remindAutoDelivered(array $results): array
{
    preg_match_all('/\S+@example\.com/', implode("\n", $results), $found);
    sort($found[0]);

    return $found[0];
}

/** メンテナンス中の印の設定は、別のプロセスへも渡す */
const REMIND_AUTO_CONFIG = ['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array'];

test('[038 U2-14] 3つの実行が同時に動いても、届くのは1人1通で、どれも終了コード 0', function () {
    remindAutoLeads(5);

    $results = ParallelProcesses::start('remind.php', array_fill(0, 3, ['now' => REMIND_AUTO_NOW, 'automatic' => true]), REMIND_AUTO_CONFIG)->finish();

    expect($results)->each->toStartWith('exit 0')
        ->and(remindAutoDelivered($results))->toBe(array_map(fn (int $number): string => "agent{$number}@example.com", range(1, 5)))
        ->and(EngineerLeadMail::query()->get()->map(fn (EngineerLeadMail $mail): string => $mail->result->value)->all())->toBe(array_fill(0, 5, 'sent'));
});

test('[038 U2-14] 実行と手の送信が重なっても、届くのは1人1通', function () {
    [$lead] = remindAutoLeads(1);
    $byHand = fn (): array => [
        'now' => REMIND_AUTO_NOW, 'actor' => User::factory()->agent()->createOne()->id, 'lead' => $lead->id,
        'opened' => InterviewReminders::fresh($lead)[EngineerLeadInterviewReminderController::OPENED_FIELD],
    ];

    $results = ParallelProcesses::start('remind.php', [$byHand(), ['now' => REMIND_AUTO_NOW, 'automatic' => true], $byHand(), ['now' => REMIND_AUTO_NOW, 'automatic' => true]], REMIND_AUTO_CONFIG)->finish();

    expect(remindAutoDelivered($results))->toBe(['agent1@example.com'])
        ->and([$results[1], $results[3]])->each->toStartWith('exit 0')
        ->and(EngineerLeadMail::query()->get()->map(fn (EngineerLeadMail $mail): string => $mail->result->value)->all())->toBe(['sent']);
});

test('[038 U2-14] 手の送信が見込みの行をロックしている間の実行は、それを待ってから、記録を見て送らない', function () {
    [$lead] = remindAutoLeads(1);
    DB::beginTransaction();
    EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->first();
    $process = ParallelProcesses::start('remind.php', [['now' => REMIND_AUTO_NOW, 'automatic' => true]], REMIND_AUTO_CONFIG);
    // 対象を調べ、ロックを待つ所まで進ませる
    usleep(700_000);
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->pending()->createOne(['sent_by_user_id' => $lead->assigned_agent_id]);
    DB::commit();

    expect($process->finish())->toBe(['exit 0'])->and(EngineerLeadMail::query()->count())->toBe(1);
});

test('[038 U2-14] 1人ずつ確保してはすぐ送り、送信の間は、ロックもトランザクションも無く、後の人の記録はまだ無い', function () {
    remindAutoLeads(3);
    $other = RegistrationUploads::otherConnection();
    $other->statement('set session innodb_lock_wait_timeout = 1');
    $seen = [];
    Event::listen(MessageSending::class, function () use (&$seen, $other): void {
        // 全部の見込みの行をロックできる
        $other->transaction(fn () => $other->table('engineer_leads')->lockForUpdate()->get());
        $seen[] = [DB::transactionLevel(), $other->table('engineer_lead_mails')->orderBy('id')->pluck('result')->all()];
    });

    expect(Artisan::call('tulpa:send-interview-reminders'))->toBe(0)
        ->and($seen)->toBe([[0, ['pending']], [0, ['sent', 'pending']], [0, ['sent', 'sent', 'pending']]]);
});

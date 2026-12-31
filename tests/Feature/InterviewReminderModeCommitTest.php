<?php

use App\Actions\SendInterviewReminder;
use App\Enums\EngineerLeadMailReason;
use App\Enums\InterviewReminderMode;
use App\Http\Controllers\Agent\EngineerLeadInterviewReminderController;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InterviewReminders;
use Tests\Support\MailConfig;
use Tests\Support\ParallelProcesses;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\travelTo;

// 面談のリマインダーの送り方の変更と、送信との重なり、マイグレーション（ExecPlan 038 U3）。別の接続から見えるよう本当に確定させるので、
// RefreshDatabase を使わない（InterviewReminderCommitTest と同じ）

const REMIND_MODE_NOW = '2027-01-14 08:00:00';

const REMIND_MODE_MIGRATIONS = [
    '2026_12_31_000903_add_reminder_mode_to_engineer_leads_table',
    '2026_12_31_000904_add_reminder_mode_check_to_engineer_leads_table',
    '2026_12_31_000905_allow_sender_missing_in_reason_check_on_engineer_lead_mails_table',
    '2026_12_31_000906_allow_interview_reminder_lead_in_type_check_on_engineer_lead_mails_table',
];

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    travelTo(CarbonImmutable::parse(REMIND_MODE_NOW, 'Asia/Tokyo'));
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
});

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

/**
 * @param  'up'|'down'  $direction
 */
function remindModeMigrate(string $name, string $direction): void
{
    $step = [require database_path("migrations/{$name}.php"), $direction];
    is_callable($step) ? $step() : throw new UnexpectedValueException("マイグレーションに {$direction} が無い");
}

test('[038 U3-5][038 U3-6] 送り方の変更が見込みの行をロックしている間の送信は、それを待つ。自動なら新しい宛先へ送り、手なら送らない', function (bool $isAutomatic, InterviewReminderMode $from, InterviewReminderMode $to, string $result) {
    $lead = InterviewReminders::lead(InterviewReminders::sato(), ['reminder_mode' => $from]);
    $input = $isAutomatic ? ['now' => REMIND_MODE_NOW, 'automatic' => true] : [
        'now' => REMIND_MODE_NOW, 'actor' => User::factory()->agent()->createOne()->id, 'lead' => $lead->id,
        'opened' => InterviewReminders::fresh($lead)[EngineerLeadInterviewReminderController::OPENED_FIELD],
    ];
    DB::beginTransaction();
    EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->first();
    $process = ParallelProcesses::start('remind.php', [$input], ['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    // ロックを待つ所まで進ませる
    usleep(700_000);
    $lead->forceFill(['reminder_mode' => $to])->save();
    DB::commit();

    expect($process->finish())->toBe([$result])
        ->and(EngineerLeadMail::query()->count())->toBe($isAutomatic ? 1 : 0);
})->with([
    '自動で、本人へ' => [true, InterviewReminderMode::Agent, InterviewReminderMode::Lead, 'exit 0 hanako@example.com'],
    '自動で、担当者へ' => [true, InterviewReminderMode::Lead, InterviewReminderMode::Agent, 'exit 0 sato@example.com'],
    '手で、本人へ' => [false, InterviewReminderMode::Agent, InterviewReminderMode::Lead, 'refused '.SendInterviewReminder::CHANGED],
    '手で、担当者へ' => [false, InterviewReminderMode::Lead, InterviewReminderMode::Agent, 'refused '.SendInterviewReminder::CHANGED],
]);

test('[038 U3-3] 前からある見込みは、進めると「担当者へ知らせる」になり、ほかの値も、前からの記録も変わらない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->skipped(EngineerLeadMailReason::RecipientMissing)->createOne();
    $row = fn (): array => get_object_vars(DB::table('engineer_leads')->sole());
    $mails = fn (): string => DB::table('engineer_lead_mails')->get()->toJson();
    $before = $row();
    unset($before['reminder_mode']);
    $beforeMails = $mails();

    foreach (array_reverse(REMIND_MODE_MIGRATIONS) as $name) {
        remindModeMigrate($name, 'down');
    }
    expect(Schema::hasColumn('engineer_leads', 'reminder_mode'))->toBeFalse()->and($row())->toBe($before)->and($mails())->toBe($beforeMails);
    // 戻した後の制約は、前の値だけを許す
    expect(fn () => DB::table('engineer_lead_mails')->update(['type' => 'interview_reminder_lead']))->toThrow(QueryException::class, 'engineer_lead_mails_type_check');
    expect(fn () => DB::table('engineer_lead_mails')->update(['reason' => 'sender_missing']))->toThrow(QueryException::class, 'engineer_lead_mails_reason_check');

    foreach (REMIND_MODE_MIGRATIONS as $name) {
        remindModeMigrate($name, 'up');
    }
    expect($row())->toEqual([...$before, 'reminder_mode' => 'agent'])->and($mails())->toBe($beforeMails);
});

test('[038 U3-3] 本人へのリマインダーの行があると、戻しは最初の段で DB が断り、行も制約も残る', function () {
    EngineerLeadMail::factory()->leadReminder('2027-01-14 10:00:00')->skipped(EngineerLeadMailReason::SenderMissing)->createOne();
    $before = DB::table('engineer_lead_mails')->get()->toJson();

    expect(fn () => remindModeMigrate(REMIND_MODE_MIGRATIONS[3], 'down'))->toThrow(QueryException::class, 'engineer_lead_mails_type_check');
    expect(fn () => remindModeMigrate(REMIND_MODE_MIGRATIONS[2], 'down'))->toThrow(QueryException::class, 'engineer_lead_mails_reason_check');

    expect(DB::table('engineer_lead_mails')->get()->toJson())->toBe($before);
    expect(fn () => DB::table('engineer_lead_mails')->update(['type' => 'unknown']))->toThrow(QueryException::class, 'engineer_lead_mails_type_check');
});

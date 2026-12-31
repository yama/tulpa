<?php

use App\Actions\SendInterviewReminder;
use App\Enums\EngineerLeadMailReason;
use App\Enums\InterviewReminderRefusal;
use App\Http\Controllers\Agent\EngineerLeadInterviewReminderController;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InterviewReminders;
use Tests\Support\MailConfig;
use Tests\Support\ParallelProcesses;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 面談のリマインダーの送信と、ほかの人の操作との重なり、マイグレーション（ExecPlan 038 U1）。別の接続から見えるよう本当に確定させるので、
// RefreshDatabase を使わない。途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

const REMIND_NOW = '2027-01-14 08:30:00';

const REMIND_MIGRATIONS = [
    '2026_12_31_000900_add_interview_scheduled_at_to_engineer_lead_mails_table',
    '2026_12_31_000901_allow_recipient_missing_in_reason_check_on_engineer_lead_mails_table',
    '2026_12_31_000902_allow_interview_reminder_agent_in_type_check_on_engineer_lead_mails_table',
];

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    travelTo(CarbonImmutable::parse(REMIND_NOW, 'Asia/Tokyo'));
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
});

afterEach(function () {
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

/**
 * 別のプロセスへ渡す、画面を開いてから送る人の値
 *
 * @return array<string, mixed>
 */
function remindInput(EngineerLead $lead, User $actor): array
{
    return ['now' => REMIND_NOW, 'actor' => $actor->id, 'lead' => $lead->id, 'opened' => InterviewReminders::fresh($lead)[EngineerLeadInterviewReminderController::OPENED_FIELD]];
}

/**
 * 別の人の接続で、待たされずに行えるか
 *
 * @param  Closure(Connection): mixed  $run
 */
function remindIsFree(Closure $run): bool
{
    $other = RegistrationUploads::otherConnection();
    $other->statement('set session innodb_lock_wait_timeout = 1');
    try {
        $run($other);

        return true;
    } catch (QueryException $exception) {
        return ($exception->errorInfo[1] ?? null) === 1205 ? false : throw $exception;
    }
}

/**
 * @param  'up'|'down'  $direction
 */
function remindMigrate(string $name, string $direction): void
{
    $step = [require database_path("migrations/{$name}.php"), $direction];
    is_callable($step) ? $step() : throw new UnexpectedValueException("マイグレーションに {$direction} が無い");
}

test('[038 U1-8] 3人が同じ画面から同時に送っても、届くのは1通で、ほかの人は送れない理由を受け取る', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $inputs = array_map(fn (User $agent): array => remindInput($lead, $agent), array_values(User::factory()->agent()->count(3)->create()->all()));

    $results = ParallelProcesses::start('remind.php', $inputs)->finish();

    expect(array_filter($results, fn (string $result): bool => str_starts_with($result, 'sent ')))->toHaveCount(1)
        ->and(array_values(array_unique(array_filter($results, fn (string $result): bool => ! str_starts_with($result, 'sent ')))))
        // 先の人の送信がまだ終わっていなければ「送っている途中」、終わっていれば「送ってある」
        ->each->toBeIn(['refused '.InterviewReminderRefusal::Sending->message(), 'refused '.InterviewReminderRefusal::AlreadySent->message()])
        ->and(RegistrationMails::results(InterviewReminders::TYPE))->toBe([['sent', null]]);
});

test('[038 U1-8] ほかの操作が見込みの行をロックしている間の送信は、それを待ってから、変わった値で判定する', function (Closure $change, string $result) {
    $sato = InterviewReminders::sato();
    $lead = InterviewReminders::lead($sato);
    $input = remindInput($lead, User::factory()->agent()->createOne());
    DB::beginTransaction();
    EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->first();
    $process = ParallelProcesses::start('remind.php', [$input]);
    // ロックを待つ所まで進ませる
    usleep(700_000);
    $change($lead);
    DB::commit();

    expect($process->finish())->toBe([$result])
        ->and(EngineerLeadMail::query()->where('result', 'sent')->whereNotNull('sent_by_user_id')->count())->toBe(0);
})->with([
    '日時' => [fn (EngineerLead $lead) => $lead->forceFill(['interview_scheduled_at' => '2027-01-14 11:00:00'])->save(), 'refused '.SendInterviewReminder::CHANGED],
    '見送り' => [fn (EngineerLead $lead) => $lead->forceFill(['status' => 'not_pursued'])->save(), 'refused '.InterviewReminderRefusal::NotPursued->message()],
    '担当者' => [fn (EngineerLead $lead) => $lead->forceFill(['assigned_agent_id' => null])->save(), 'refused '.SendInterviewReminder::CHANGED],
    '担当者の無効化' => [fn (EngineerLead $lead) => User::query()->whereKey($lead->assigned_agent_id)->update(['is_active' => false]), 'refused '.SendInterviewReminder::CHANGED],
    '別の人の送信' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->createOne(), 'refused '.InterviewReminderRefusal::AlreadySent->message()],
    '削除' => [fn (EngineerLead $lead) => $lead->delete(), 'missing'],
]);

test('[038 U1-8][038 U1-12] 判定から記録を足すまで見込みの行をロックし、送信の間は、ロックもトランザクションも無く、記録は確定していて、別の接続から日時を変えられる', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    actingAs(User::factory()->agent()->createOne());
    $opened = InterviewReminders::fresh($lead);
    $lock = fn (Connection $other) => $other->transaction(fn () => $other->table('engineer_leads')->where('id', $lead->id)->lockForUpdate()->first());
    $locked = [];
    DB::listen(function (QueryExecuted $query) use (&$locked, $lock): void {
        if ($query->connectionName !== 'registration-file-other' && str_starts_with($query->sql, 'insert into `engineer_lead_mails`')) {
            $locked[] = remindIsFree($lock);
        }
    });
    $sending = [];
    Event::listen(MessageSending::class, function () use (&$sending, $lead): void {
        $sending[] = [
            DB::transactionLevel(),
            RegistrationUploads::otherConnection()->table('engineer_lead_mails')->pluck('result')->all(),
            remindIsFree(fn (Connection $other) => $other->table('engineer_leads')->where('id', $lead->id)->update(['interview_scheduled_at' => '2027-01-14 11:00:00'])),
        ];
    });

    post(InterviewReminders::url($lead), $opened)->assertSessionHasNoErrors();

    expect($locked)->toBe([false])->and($sending)->toBe([[0, ['pending'], true]])
        // 送ったのは変わる前の日時の分で、記録にもその日時が残る。新しい日時の面談には、また送れる
        ->and(RegistrationMails::messages()[0]->getTextBody())->toContain('2027-01-14 10:00')
        ->and($lead->mails()->sole()->interview_scheduled_at?->format('H:i'))->toBe('10:00')
        ->and($lead->refresh()->interview_scheduled_at?->format('H:i'))->toBe('11:00')
        ->and(InterviewReminders::opened($lead))->not->toBeNull();
});

test('[038 U1-12] 送信の間に、別の接続から見込みを消せる。消されても例外にならず、記録は作り直されない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    actingAs(User::factory()->agent()->createOne());
    $opened = InterviewReminders::fresh($lead);
    $isDeleted = null;
    Event::listen(MessageSending::class, function () use (&$isDeleted, $lead): void {
        $isDeleted = remindIsFree(fn (Connection $other) => $other->transaction(function () use ($other, $lead): void {
            $other->table('engineer_leads')->where('id', $lead->id)->lockForUpdate()->first();
            $other->table('engineer_lead_mails')->where('engineer_lead_id', $lead->id)->delete();
            $other->table('engineer_leads')->where('id', $lead->id)->delete();
        }));
    });

    post(InterviewReminders::url($lead), $opened)->assertRedirect(route('agent.engineers.index'));

    expect($isDeleted)->toBeTrue()
        ->and(RegistrationMails::messages())->toHaveCount(1)
        ->and(EngineerLeadMail::query()->count())->toBe(0);
});

test('[038 U1-12] 送信と削除を別々のプロセスで同時に行っても、どちらも 500 にならない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $agent = User::factory()->agent()->createOne();
    $input = remindInput($lead, $agent);
    actingAs($agent);

    $process = ParallelProcesses::start('remind.php', [$input]);
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertRedirect(route('agent.engineers.index'));

    // 記録を確かめる前に消されれば、1通も送らない（空）
    expect($process->finish()[0])->toBeIn(['missing', '', 'sent sato@example.com 本日、面談の予定があります'])
        ->and(EngineerLead::query()->count())->toBe(0)
        ->and(EngineerLeadMail::query()->count())->toBe(0);
});

test('[038 U1-15] マイグレーションは、登録のメールの記録がある状態で戻して進められ、前の行の種類・結果・理由は変わらない', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadMail::factory()->for($lead)->failed()->createOne();
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->createOne(['sent_by_user_id' => User::factory()->agent()->createOne()->id]);
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->skipped()->createOne();
    $rows = fn (): string => DB::table('engineer_lead_mails')->orderBy('id')->get(['id', 'engineer_lead_id', 'type', 'result', 'reason', 'recorded_at', 'sent_by_user_id'])->toJson();
    $before = $rows();

    foreach (array_reverse(REMIND_MIGRATIONS) as $name) {
        remindMigrate($name, 'down');
    }
    expect(Schema::hasColumn('engineer_lead_mails', 'interview_scheduled_at'))->toBeFalse()->and($rows())->toBe($before);
    // 戻した後の制約は、前の値だけを許す
    expect(fn () => DB::table('engineer_lead_mails')->update(['type' => InterviewReminders::TYPE]))->toThrow(QueryException::class, 'engineer_lead_mails_type_check');
    expect(fn () => DB::table('engineer_lead_mails')->update(['reason' => 'recipient_missing']))->toThrow(QueryException::class, 'engineer_lead_mails_reason_check');

    foreach (REMIND_MIGRATIONS as $name) {
        remindMigrate($name, 'up');
    }
    expect($rows())->toBe($before)
        ->and(DB::table('engineer_lead_mails')->whereNotNull('interview_scheduled_at')->count())->toBe(0);
});

test('[038 U1-15] リマインダーの行があると、戻しは最初の段で DB が断り、行も日時も制約も残る', function () {
    EngineerLeadMail::factory()->agentReminder('2027-01-14 10:00:00')->skipped(EngineerLeadMailReason::RecipientMissing)->createOne();
    $before = DB::table('engineer_lead_mails')->get()->toJson();

    // 戻すのは新しい順なので、いちばん先に戻るのは種類の制約
    expect(fn () => remindMigrate(REMIND_MIGRATIONS[2], 'down'))->toThrow(QueryException::class, 'engineer_lead_mails_type_check');
    // 理由だけを狭める戻しも、足した理由の行があると断られる
    expect(fn () => remindMigrate(REMIND_MIGRATIONS[1], 'down'))->toThrow(QueryException::class, 'engineer_lead_mails_reason_check');

    expect(DB::table('engineer_lead_mails')->get()->toJson())->toBe($before);
    expect(fn () => DB::table('engineer_lead_mails')->update(['type' => 'unknown']))->toThrow(QueryException::class, 'engineer_lead_mails_type_check');
    expect(fn () => DB::table('engineer_lead_mails')->update(['reason' => 'unknown']))->toThrow(QueryException::class, 'engineer_lead_mails_reason_check');
});

<?php

use App\Actions\ResendRegistrationAcknowledgement;
use App\Http\Controllers\Agent\EngineerLeadAcknowledgementController;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MailConfig;
use Tests\Support\ParallelProcesses;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\post;

// 受付完了メールの送り直しと、ほかの人の操作との重なり（ExecPlan 033 U3）。別の接続から見えるよう本当に確定させるので、RefreshDatabase を使わない。
// 途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    RegistrationForm::config();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
});

afterEach(function () {
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

/**
 * 見込みと、送れなかった受付完了メールの記録を作る
 *
 * @return array{EngineerLead, int}
 */
function resendCommitted(): array
{
    $lead = EngineerLead::factory()->createOne(['email' => 'hanako@example.com']);

    return [$lead, EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed()->createOne()->id];
}

/**
 * 別の人の接続から、見込みの行をロックできるか
 */
function resendIsLeadFree(Connection $other, EngineerLead $lead): bool
{
    $other->statement('set session innodb_lock_wait_timeout = 1');
    try {
        $other->transaction(fn () => $other->table('engineer_leads')->where('id', $lead->id)->lockForUpdate()->first());

        return true;
    } catch (QueryException $exception) {
        return ($exception->errorInfo[1] ?? null) === 1205 ? false : throw $exception;
    }
}

test('[U3-6] 2人が同じ画面から同時に送り直しても、届くのは1通で、もう片方には先に送り直されたことが出る', function () {
    [$lead, $seen] = resendCommitted();
    $inputs = array_map(fn (User $agent): array => ['actor' => $agent->id, 'lead' => $lead->id, 'seen' => $seen], array_values(User::factory()->agent()->count(3)->create()->all()));

    $results = ParallelProcesses::start('resend.php', $inputs)->finish();

    sort($results);
    expect($results)->toBe(['refused '.ResendRegistrationAcknowledgement::ALREADY_RESENT, 'refused '.ResendRegistrationAcknowledgement::ALREADY_RESENT, 'sent 1'])
        ->and(RegistrationMails::results('registration_acknowledgement'))->toBe([['failed', 'undelivered'], ['sent', null]]);
});

test('[U3-6][U3-9] 確かめてから記録を足すまで見込みの行をロックし、送信の間は、ロックもトランザクションも無く、記録は確定している', function () {
    [$lead, $seen] = resendCommitted();
    actingAs(User::factory()->agent()->createOne());
    $other = RegistrationUploads::otherConnection();
    $locked = [];
    DB::listen(function (QueryExecuted $query) use (&$locked, $other, $lead): void {
        if ($query->connection !== $other && str_starts_with($query->sql, 'insert into `engineer_lead_mails`')) {
            $locked[] = resendIsLeadFree($other, $lead);
        }
    });
    $sending = [];
    Event::listen(MessageSending::class, function () use (&$sending, $other, $lead): void {
        $sending[] = [DB::transactionLevel(), resendIsLeadFree($other, $lead), $other->table('engineer_lead_mails')->orderBy('id')->pluck('result')->all()];
    });

    post(route('agent.engineers.leads.acknowledgement.store', $lead), [EngineerLeadAcknowledgementController::SEEN_FIELD => (string) $seen])->assertSessionHasNoErrors();

    expect($locked)->toBe([false])->and($sending)->toBe([[0, true, ['failed', 'pending']]]);
});

test('[U3-9] 見込みを開いた後、ロックを取る前に消されたら、404 で、送られず、記録も残らない', function () {
    [$lead, $seen] = resendCommitted();
    actingAs(User::factory()->agent()->createOne());
    $other = RegistrationUploads::otherConnection();
    $isDeleted = false;
    DB::beforeExecuting(function (string $sql, array $bindings, Connection $connection) use (&$isDeleted, $other, $lead): void {
        if (! $isDeleted && $connection !== $other && str_ends_with($sql, 'for update')) {
            $isDeleted = true;
            $other->table('engineer_lead_mails')->where('engineer_lead_id', $lead->id)->delete();
            $other->table('engineer_leads')->where('id', $lead->id)->delete();
        }
    });

    post(route('agent.engineers.leads.acknowledgement.store', $lead), [EngineerLeadAcknowledgementController::SEEN_FIELD => (string) $seen])->assertNotFound();

    expect($isDeleted)->toBeTrue()
        ->and(RegistrationMails::messages())->toBe([])
        ->and(EngineerLeadMail::query()->count())->toBe(0);
});

test('[U3-9] 削除が見込みの行をロックしている間の送り直しは、削除を待ってから、見込みが無いことになる', function () {
    [$lead, $seen] = resendCommitted();
    $agent = User::factory()->agent()->createOne();
    DB::beginTransaction();
    EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->first();
    $process = ParallelProcesses::start('resend.php', [['actor' => $agent->id, 'lead' => $lead->id, 'seen' => $seen]]);
    // ロックを待つ所まで進ませる
    usleep(700_000);
    EngineerLeadMail::query()->where('engineer_lead_id', $lead->id)->delete();
    EngineerLead::query()->whereKey($lead->id)->delete();
    DB::commit();

    expect($process->finish())->toBe(['missing'])->and(EngineerLeadMail::query()->count())->toBe(0);
});

test('[U3-9] 送り直しと削除を別々のプロセスと接続で同時に行っても、どちらも 500 にならない', function () {
    [$lead, $seen] = resendCommitted();
    $agent = User::factory()->agent()->createOne();
    actingAs($agent);

    $process = ParallelProcesses::start('resend.php', [['actor' => $agent->id, 'lead' => $lead->id, 'seen' => $seen]]);
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertRedirect(route('agent.engineers.index'));

    expect($process->finish()[0])->toBeIn(['missing', 'sent 1'])
        ->and(EngineerLead::query()->count())->toBe(0)
        ->and(EngineerLeadMail::query()->count())->toBe(0);
});

test('送った人の列は、記録の行がある状態で戻して進められ、前からある行は空になり、ほかの列は変わらない', function () {
    [$lead] = resendCommitted();
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->createOne(['sent_by_user_id' => User::factory()->agent()->createOne()->id]);
    $rows = fn (): string => DB::table('engineer_lead_mails')->orderBy('id')->get(['id', 'engineer_lead_id', 'type', 'result', 'reason', 'recorded_at'])->toJson();
    $before = $rows();
    $run = function (string $direction): void {
        $step = [require database_path('migrations/2026_12_31_000104_add_sent_by_user_id_to_engineer_lead_mails_table.php'), $direction];
        is_callable($step) ? $step() : throw new UnexpectedValueException("マイグレーションに {$direction} が無い");
    };

    $run('down');
    expect(Schema::hasColumn('engineer_lead_mails', 'sent_by_user_id'))->toBeFalse()->and($rows())->toBe($before);

    $run('up');
    expect($rows())->toBe($before)
        ->and(DB::table('engineer_lead_mails')->whereNotNull('sent_by_user_id')->count())->toBe(0);
});

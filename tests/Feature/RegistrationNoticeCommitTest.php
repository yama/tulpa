<?php

use App\Enums\EngineerLeadMailResult;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

// 新規登録の通知のうち、本当に確定させないと確かめられないものと、マイグレーション（ExecPlan 033 U1）。RefreshDatabase を使わない
// （EngineerRegistrationFileCommitTest と同じ）。途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
});

afterEach(function () {
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

test('[U1-7][U2] 送信サーバーと通信する間、登録のロックは誰も持っておらず、トランザクションも開いておらず、登録は確定している', function () {
    $seen = [];
    Event::listen(MessageSending::class, function () use (&$seen): void {
        $seen[] = [
            RegistrationUploads::isLockFree(),
            DB::transactionLevel(),
            RegistrationUploads::otherConnection()->table('engineer_leads')->count(),
            RegistrationUploads::otherConnection()->table('engineer_lead_mails')->pluck('result')->all(),
        ];
    });

    post('/engineer-registration', RegistrationForm::input())->assertRedirect(url('/engineer-registration/received'));

    expect($seen)->toBe([[true, 0, 1, ['pending', 'pending']], [true, 0, 1, ['sent', 'pending']]])
        ->and(EngineerLeadMail::query()->pluck('result')->all())->toBe([EngineerLeadMailResult::Sent, EngineerLeadMailResult::Sent]);
});

test('[U1-10] 登録の確定が失敗したら、通知は送られず、記録も残らない', function () {
    Mail::fake();
    $isBroken = false;
    Event::listen(TransactionCommitting::class, function () use (&$isBroken): void {
        $isBroken = true;
        throw new RuntimeException('確定できない');
    });

    post('/engineer-registration', RegistrationForm::input())->assertInternalServerError();
    // 確定できなかった接続が切れると、DB は変更を捨てる
    DB::connection()->getPdo()->rollBack();

    Mail::assertNothingSent();
    expect($isBroken)->toBeTrue()
        ->and(EngineerLead::query()->count())->toBe(0)
        ->and(EngineerLeadMail::query()->count())->toBe(0);
});

test('[U1-14] マイグレーションは、見込みの行がある状態で進めて戻せ、前の行は変わらず、記録の行があっても戻せる', function () {
    $migrations = array_map(function (string $name): Migration {
        $migration = require database_path("migrations/{$name}.php");

        return $migration instanceof Migration ? $migration : throw new UnexpectedValueException("{$name} が Migration を返さない");
    }, ['2026_12_31_000100_create_engineer_lead_mails_table', '2026_12_31_000101_add_type_check_to_engineer_lead_mails_table', '2026_12_31_000102_add_result_check_to_engineer_lead_mails_table', '2026_12_31_000103_add_reason_check_to_engineer_lead_mails_table', '2026_12_31_000104_add_sent_by_user_id_to_engineer_lead_mails_table',
        // 今の画面が読む列と値を足すもの（ExecPlan 038 U1・U3）
        '2026_12_31_000900_add_interview_scheduled_at_to_engineer_lead_mails_table',
        '2026_12_31_000901_allow_recipient_missing_in_reason_check_on_engineer_lead_mails_table',
        '2026_12_31_000902_allow_interview_reminder_agent_in_type_check_on_engineer_lead_mails_table',
        '2026_12_31_000905_allow_sender_missing_in_reason_check_on_engineer_lead_mails_table',
        '2026_12_31_000906_allow_interview_reminder_lead_in_type_check_on_engineer_lead_mails_table',
    ]);
    $run = function (Migration $migration, string $direction): void {
        $step = [$migration, $direction];
        is_callable($step) ? $step() : throw new UnexpectedValueException("マイグレーションに {$direction} が無い");
    };
    $rows = fn (): string => DB::table('engineer_leads')->orderBy('id')->get()->toJson();
    $down = fn () => array_map(fn (Migration $migration) => $run($migration, 'down'), array_reverse($migrations));

    $down();
    expect(Schema::hasTable('engineer_lead_mails'))->toBeFalse();
    $lead = EngineerLead::factory()->createOne();
    $before = $rows();

    array_map(fn (Migration $migration) => $run($migration, 'up'), $migrations);
    expect($rows())->toBe($before);
    actingAs(User::factory()->agent()->createOne());
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSeeInOrder(['登録のメール', '記録なし', '登録の削除']);

    EngineerLeadMail::factory()->for($lead)->failed()->createOne();
    $down();
    expect(Schema::hasTable('engineer_lead_mails'))->toBeFalse()
        ->and($rows())->toBe($before);
});

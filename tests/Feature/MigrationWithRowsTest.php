<?php

use App\Enums\InterviewReminderMode;
use App\Enums\UserRole;
use App\Models\ClientContact;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\Invitation;
use App\Models\PasswordResetEvent;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// パスワードの再設定（ExecPlan 026 U1）・エージェントの招待（030 U1）・エージェントの無効化（032 U1）のマイグレーションを、行のある表で続けて進めて戻す。
// 1つずつの適用と取り消しは AgentInvitationMigrationTest・AgentActiveMigrationTest、行の無い表での全部の取り消しは MigrationRollbackTest。
// DDL がトランザクションを確定させるので、RefreshDatabase を使わない。行を残さないよう、最後に表を作り直す

test('再設定・エージェントの招待・無効化のマイグレーションは、行があっても続けて進められ、前の行は変わらない。その後の行があっても、最初まで戻して、また進められる', function () {
    $added = count(array_filter(glob(database_path('migrations/*.php')) ?: [], fn (string $path): bool => basename($path) >= '2026_12_30_000400'));
    $rows = fn (): array => array_map(
        fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => Arr::except(get_object_vars($row), match ($table) {
            'users' => 'is_active',
            // ExecPlan 038 U3 が足す列。前からの行の値は InterviewReminderModeCommitTest が見る
            'engineer_leads' => 'reminder_mode',
            // ExecPlan 035 が足す列。値は InvitationMailMigrationTest が見る
            'invitations' => ['mail_result', 'mail_reason', 'mail_recorded_at'],
            default => [],
        }))->all(),
        ['users', 'engineer_leads', 'client_contacts', 'invitations'],
    );

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        foreach (UserRole::cases() as $role) {
            User::factory()->createOne(['role' => $role]);
        }
        Invitation::factory()->for(EngineerLead::factory())->createOne();
        Invitation::factory()->forContact(ClientContact::factory()->createOne())->createOne();

        expect(Artisan::call('migrate:rollback', ['--step' => $added]))->toBe(0)
            ->and(Schema::hasTable('password_reset_events'))->toBeFalse()
            ->and(Schema::hasColumn('users', 'is_active'))->toBeFalse();
        $before = $rows();
        expect(array_map(count(...), $before))->toBe([4, 1, 1, 2])
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and($rows())->toBe($before);

        // 足した表・種類・値を使う行
        Invitation::factory()->forAgent()->createOne();
        PasswordResetEvent::factory()->createOne();
        PasswordResetEvent::factory()->createOne(['type' => 'link_mail_unencrypted']);
        PasswordResetEvent::factory()->createOne(['type' => 'notice_mail_unencrypted']);
        User::factory()->deactivatedAgent()->createOne();
        expect(Artisan::call('migrate:reset'))->toBe(0)
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and(DB::table('users')->count())->toBe(0);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

test('[038] 036（面談の補足を書くリンク）と 038（面談のリマインダー）のマイグレーションは、両方の行があっても、まとめて戻して、また進められる。リマインダーの記録があれば戻せず、補足とリンクは残る', function () {
    $added = count(array_filter(glob(database_path('migrations/*.php')) ?: [], fn (string $path): bool => basename($path) >= '2026_12_31_000800'));
    $rows = fn (): array => array_map(
        fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => Arr::except(get_object_vars($row), match ($table) {
            'engineer_leads' => 'reminder_mode',
            'engineer_lead_mails' => 'interview_scheduled_at',
            default => ['source', 'erased_by_user_id'],
        }))->all(),
        ['engineer_leads', 'engineer_lead_mails', 'interview_supplements'],
    );

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        $lead = EngineerLead::factory()->createOne(['reminder_mode' => InterviewReminderMode::Lead]);
        EngineerLeadMail::factory()->for($lead)->createOne();
        InterviewSupplement::factory()->for($lead)->createOne();
        InterviewSupplement::factory()->for($lead)->erased()->createOne();
        InterviewSupplementLink::factory()->for($lead)->createOne();
        $before = $rows();
        $reminder = EngineerLeadMail::factory()->for($lead)->leadReminder('2027-01-14 10:00:00')->createOne();
        $supplements = DB::table('interview_supplements')->orderBy('id')->get()->toJson();

        expect(fn () => Artisan::call('migrate:rollback', ['--step' => $added]))->toThrow(QueryException::class, 'engineer_lead_mails_type_check');
        expect(DB::table('interview_supplements')->orderBy('id')->get()->toJson())->toBe($supplements)
            ->and(DB::table('interview_supplement_links')->count())->toBe(1)
            ->and(DB::table('engineer_lead_mails')->where('id', $reminder->id)->value('type'))->toBe('interview_reminder_lead')
            ->and(Artisan::call('migrate'))->toBe(0);

        $reminder->delete();
        expect(Artisan::call('migrate:rollback', ['--step' => $added]))->toBe(0)
            ->and(Schema::hasTable('interview_supplement_links'))->toBeFalse()
            ->and(Schema::hasColumn('engineer_leads', 'reminder_mode'))->toBeFalse()
            ->and($rows())->toBe($before)
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and($rows())->toBe($before)
            ->and(DB::table('engineer_leads')->value('reminder_mode'))->toBe('agent')
            ->and(DB::table('interview_supplements')->pluck('source')->all())->toBe(['engineer', 'engineer']);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

<?php

use App\Enums\InvitationMailReason;
use App\Enums\InvitationMailResult;
use App\Models\ClientContact;
use App\Models\Invitation;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 招待にメールの記録の列を足すマイグレーションの、行のある表での適用と取り消し（ExecPlan 035 U3）。
// DDL がトランザクションを確定させるので、RefreshDatabase を使わない（MigrationRollbackTest と同じ）。行を残さないよう、最後に表を作り直す

/** このマイグレーションだけを動かす（InvitationTypeMigrationTest と同じ理由） */
const INVITATION_MAIL_MIGRATIONS = ['--path' => [
    'database/migrations/2026_12_31_000500_add_mail_columns_to_invitations_table.php',
    'database/migrations/2026_12_31_000501_add_mail_result_check_to_invitations_table.php',
    'database/migrations/2026_12_31_000502_add_mail_reason_check_to_invitations_table.php',
]];

const INVITATION_MAIL_COLUMNS = ['mail_result', 'mail_reason', 'mail_recorded_at'];

test('3種類の招待があり、結果も入っている表で、戻すと3列だけが無くなり、また進めると記録なしになる。前からの列の値は変わらない', function () {
    $rows = fn (): array => DB::table('invitations')->orderBy('id')->get()->map(fn (object $row): array => get_object_vars($row))->all();

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        Invitation::factory()->mailed(InvitationMailResult::Sent)->createOne();
        Invitation::factory()->forContact(ClientContact::factory()->createOne())->mailed(InvitationMailResult::Failed, InvitationMailReason::Refused)->createOne();
        Invitation::factory()->forAgent()->mailed(InvitationMailResult::Skipped, InvitationMailReason::MailUnsendable)->createOne();
        $columns = Schema::getColumnListing('invitations');
        $recorded = $rows();
        $before = array_map(fn (array $row): array => Arr::except($row, INVITATION_MAIL_COLUMNS), $recorded);
        expect(array_column($recorded, 'mail_result'))->toBe(['sent', 'failed', 'skipped'])
            ->and(array_column($recorded, 'mail_recorded_at'))->not->toContain(null);

        expect(Artisan::call('migrate:rollback', INVITATION_MAIL_MIGRATIONS))->toBe(0)
            ->and(Schema::getColumnListing('invitations'))->toBe(array_values(array_diff($columns, INVITATION_MAIL_COLUMNS)))
            ->and($rows())->toBe($before);

        expect(Artisan::call('migrate', INVITATION_MAIL_MIGRATIONS))->toBe(0)
            ->and(Schema::getColumnListing('invitations'))->toBe($columns)
            ->and($rows())->toBe(array_map(fn (array $row): array => [...$row, ...array_fill_keys(INVITATION_MAIL_COLUMNS, null)], $before));
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

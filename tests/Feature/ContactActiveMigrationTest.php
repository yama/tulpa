<?php

use App\Models\ClientContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 担当者に is_active を足すマイグレーションの、行のある表での適用と取り消し（ExecPlan 024 U3）。
// DDL がトランザクションを確定させるので、RefreshDatabase を使わない（MigrationRollbackTest と同じ）。行を残さないよう、最後に表を作り直す

const CONTACT_ACTIVE_MIGRATION = ['--path' => ['database/migrations/2026_12_30_000000_add_is_active_to_client_contacts_table.php']];

test('前からいる担当者は、登録の有無によらずすべて有効になり、ほかの値は変わらない。取り消すと列だけが消える', function () {
    $rows = fn (): array => DB::table('client_contacts')->orderBy('id')->get()->map(fn (object $row): array => Arr::except(get_object_vars($row), 'is_active'))->all();

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        ClientContact::factory()->createOne();
        ClientContact::factory()->for(User::factory()->clientContact())->createOne();
        expect(Artisan::call('migrate:rollback', CONTACT_ACTIVE_MIGRATION))->toBe(0);
        $columns = Schema::getColumnListing('client_contacts');
        $before = $rows();
        expect($columns)->not->toContain('is_active')
            ->and($before)->toHaveCount(2);

        expect(Artisan::call('migrate', CONTACT_ACTIVE_MIGRATION))->toBe(0)
            ->and($rows())->toBe($before)
            ->and(ClientContact::query()->get()->map(fn (ClientContact $contact): bool => $contact->is_active)->all())->toBe([true, true]);

        DB::table('client_contacts')->update(['is_active' => false]);
        expect(Artisan::call('migrate:rollback', CONTACT_ACTIVE_MIGRATION))->toBe(0)
            ->and(Schema::getColumnListing('client_contacts'))->toBe($columns)
            ->and($rows())->toBe($before);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

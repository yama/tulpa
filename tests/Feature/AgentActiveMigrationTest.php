<?php

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// users に is_active と、無効にできる行を絞る CHECK 制約を足すマイグレーションの、行のある表での適用と取り消し（ExecPlan 032 U1）。
// DDL がトランザクションを確定させるので、RefreshDatabase を使わない（ContactActiveMigrationTest と同じ）。行を残さないよう、最後に表を作り直す

const AGENT_ACTIVE_MIGRATIONS = ['--path' => [
    'database/migrations/2026_12_30_000600_add_is_active_to_users_table.php',
    'database/migrations/2026_12_30_000601_add_deactivation_check_to_users_table.php',
]];

test('前からいる人は、4つのロールともすべて有効になり、ほかの値は変わらない。取り消すと、無効の人がいても、列と制約だけが消える', function () {
    $rows = fn (): array => DB::table('users')->orderBy('id')->get()->map(fn (object $row): array => Arr::except(get_object_vars($row), 'is_active'))->all();

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        foreach (UserRole::cases() as $role) {
            User::factory()->createOne(['role' => $role]);
        }
        expect(Artisan::call('migrate:rollback', AGENT_ACTIVE_MIGRATIONS))->toBe(0);
        $columns = Schema::getColumnListing('users');
        $before = $rows();
        expect($columns)->not->toContain('is_active')
            ->and($before)->toHaveCount(4);

        expect(Artisan::call('migrate', AGENT_ACTIVE_MIGRATIONS))->toBe(0)
            ->and($rows())->toBe($before)
            ->and(DB::table('users')->where('is_active', 1)->count())->toBe(4)
            ->and(User::query()->get()->contains(fn (User $user): bool => $user->isDeactivated()))->toBeFalse()
            ->and(fn () => DB::table('users')->where('role', 'owner')->update(['is_active' => 0]))->toThrow(QueryException::class, 'users_deactivation_check');

        DB::table('users')->where('role', 'agent')->update(['is_active' => 0]);
        expect(Artisan::call('migrate:rollback', AGENT_ACTIVE_MIGRATIONS))->toBe(0)
            ->and(Schema::getColumnListing('users'))->toBe($columns)
            ->and($rows())->toBe($before);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

<?php

use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// DDL がトランザクションを確定させるので、RefreshDatabase を使わない。行を残さないよう、最後に表を作り直す

test('案件の商流の列は、前からある案件を空のまま残して足せて、戻しても案件のほかの値は変わらない', function () {
    $migration = ['--path' => 'database/migrations/2027_01_02_000000_add_commercial_flow_to_projects_table.php'];
    $rows = fn (): string => DB::table('projects')->orderBy('id')->get()->map(fn (object $row): array => array_diff_key(get_object_vars($row), ['commercial_flow' => null]))->toJson();

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        Project::factory()->createOne(['commercial_flow' => '元請けの会社 → 自社']);
        $before = $rows();

        expect(Artisan::call('migrate:rollback', $migration))->toBe(0)
            ->and(Schema::hasColumn('projects', 'commercial_flow'))->toBeFalse()
            ->and($rows())->toBe($before)
            ->and(Artisan::call('migrate', $migration))->toBe(0)
            ->and($rows())->toBe($before)
            ->and(DB::table('projects')->pluck('commercial_flow')->all())->toBe([null]);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

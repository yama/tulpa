<?php

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// MySQL・MariaDB では DDL がトランザクションを確定させるので、RefreshDatabase を使わない。
// 途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

test('マイグレーションを全部戻して、もう一度実行できる', function () {
    $tables = fn (): array => array_column(Schema::getTables(DB::connection()->getDatabaseName()), 'name');

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        $migrated = $tables();
        expect($migrated)->toContain('users', 'engineer_leads', 'engineers', 'skill_sheets', 'clients', 'client_contacts', 'projects', 'contracts', 'work_records', 'work_record_revisions', 'work_reports', 'work_report_events', 'work_report_files', 'invitations', 'password_reset_events', 'interview_supplements', 'interview_supplement_links', 'engineer_lead_mails', 'demo_runs');

        expect(Artisan::call('migrate:reset'))->toBe(0)
            ->and($tables())->toBe(['migrations'])
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and($tables())->toBe($migrated);
    } finally {
        RefreshDatabaseState::$migrated = false;
    }
});

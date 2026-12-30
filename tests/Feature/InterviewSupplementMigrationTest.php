<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 補足の表と、その CHECK 制約を足すマイグレーション（ExecPlan 034 U3 の受け入れ条件の [U3] の12行目、U4）を、行のある表で進めて戻す。
// DDL がトランザクションを確定させるので、RefreshDatabase を使わない。行を残さないよう、最後に表を作り直す

test('[U3-12] 行がある状態で、補足の表を足して戻し、また足せる。ほかの表の行は変わらない', function () {
    $path = ['database/migrations/2026_12_31_000000_create_interview_supplements_table.php', 'database/migrations/2026_12_31_000001_add_erasure_check_to_interview_supplements_table.php'];
    $rows = fn (): array => array_map(
        fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(),
        ['users', 'engineer_leads', 'engineers', 'interview_notes'],
    );

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        $lead = EngineerLead::factory()->createOne();
        Engineer::factory()->for($lead)->createOne();
        InterviewNote::factory()->for($lead)->createOne();
        InterviewSupplement::factory()->for($lead)->createOne();
        InterviewSupplement::factory()->for($lead)->erased()->createOne();
        $before = $rows();

        expect(Artisan::call('migrate:rollback', ['--path' => $path]))->toBe(0)
            ->and(Schema::hasTable('interview_supplements'))->toBeFalse()
            ->and($rows())->toBe($before)
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and($rows())->toBe($before)
            ->and(DB::table('interview_supplements')->count())->toBe(0);
        InterviewSupplement::factory()->for($lead)->createOne();
        expect(DB::table('interview_supplements')->count())->toBe(1);

        // CHECK 制約だけを、本文のある行と消した跡がある状態で外し、また足す
        InterviewSupplement::factory()->for($lead)->erased()->createOne();
        $supplements = DB::table('interview_supplements')->orderBy('id')->get()->toJson();
        expect(Artisan::call('migrate:rollback', ['--path' => $path[1]]))->toBe(0)
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and(DB::table('interview_supplements')->orderBy('id')->get()->toJson())->toBe($supplements);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

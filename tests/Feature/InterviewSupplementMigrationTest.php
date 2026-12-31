<?php

use App\Enums\InvitationMailResult;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\Invitation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 補足の表と、その CHECK 制約を足すマイグレーション（ExecPlan 034 U3 の受け入れ条件の [U3] の12行目、U4）と、どこから届いたかの列を足すもの（ExecPlan 036 U1）、消した人の列を足すもの（同 U4）を、行のある表で進めて戻す。
// DDL がトランザクションを確定させるので、RefreshDatabase を使わない。行を残さないよう、最後に表を作り直す

/** どこから届いたかの列と、その CHECK 制約（ExecPlan 036 U1） */
const SUPPLEMENT_SOURCE_MIGRATIONS = [
    'database/migrations/2026_12_31_000800_add_source_to_interview_supplements_table.php',
    'database/migrations/2026_12_31_000801_add_source_check_to_interview_supplements_table.php',
];

/** 本文を消した人の列と、その CHECK 制約（ExecPlan 036 U4） */
const SUPPLEMENT_ERASER_MIGRATIONS = [
    'database/migrations/2026_12_31_000803_add_erased_by_to_interview_supplements_table.php',
    'database/migrations/2026_12_31_000804_add_eraser_check_to_interview_supplements_table.php',
];

test('[U3-12] 行がある状態で、補足の表を足して戻し、また足せる。ほかの表の行は変わらない', function () {
    $path = ['database/migrations/2026_12_31_000000_create_interview_supplements_table.php', 'database/migrations/2026_12_31_000001_add_erasure_check_to_interview_supplements_table.php', ...SUPPLEMENT_SOURCE_MIGRATIONS, ...SUPPLEMENT_ERASER_MIGRATIONS];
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

test('[036 U1] 前からある補足は「ログインした本人」になり、ほかの値は変わらない。既定値は残らず、入れ忘れは拒否される。リンクから届いた行があれば、まとめても1つずつでも戻せず、何も変わらない', function () {
    $rows = fn (): string => DB::table('interview_supplements')->orderBy('id')->get()->toJson();
    // 列の並びと形・CHECK 制約の、DB が持つ定義の全文
    $definition = fn (): string => (string) json_encode(DB::select('SHOW CREATE TABLE interview_supplements'));
    $ran = fn (): array => DB::table('migrations')->orderBy('id')->get()->all();

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0)
            ->and(Artisan::call('migrate:rollback', ['--path' => [...SUPPLEMENT_SOURCE_MIGRATIONS, ...SUPPLEMENT_ERASER_MIGRATIONS]]))->toBe(0)
            ->and(Schema::getColumnListing('interview_supplements'))->toBe(['id', 'engineer_lead_id', 'content', 'logged_at', 'erased_at']);
        $lead = EngineerLead::factory()->createOne();
        $old = ['engineer_lead_id' => $lead->id, 'logged_at' => '2027-01-20 09:00:00'];
        DB::table('interview_supplements')->insert([...$old, 'content' => '034 で書いた補足', 'erased_at' => null]);
        DB::table('interview_supplements')->insert([...$old, 'content' => null, 'erased_at' => '2027-01-21 09:00:00']);
        $before = $rows();
        $oldDefinition = $definition();

        expect(Artisan::call('migrate'))->toBe(0)
            ->and(DB::table('interview_supplements')->pluck('source')->all())->toBe(['engineer', 'engineer'])
            ->and(DB::table('interview_supplements')->orderBy('id')->get(['id', 'engineer_lead_id', 'content', 'logged_at', 'erased_at'])->toJson())->toBe($before)
            ->and(fn () => DB::table('interview_supplements')->insert([...$old, 'content' => '入れ忘れ']))->toThrow(QueryException::class, 'source');
        $column = collect(Schema::getColumns('interview_supplements'))->firstWhere('name', 'source');
        expect($column['default'] ?? null)->toBeNull()->and($column['nullable'] ?? null)->toBeFalse();

        InterviewSupplement::factory()->for($lead)->fromLink()->createOne();
        $state = fn (): array => [$rows(), $definition(), $ran()];
        $stuck = $state();
        foreach ([[...SUPPLEMENT_SOURCE_MIGRATIONS, ...SUPPLEMENT_ERASER_MIGRATIONS], SUPPLEMENT_SOURCE_MIGRATIONS, [SUPPLEMENT_SOURCE_MIGRATIONS[0]], [SUPPLEMENT_SOURCE_MIGRATIONS[1]]] as $path) {
            expect(fn () => Artisan::call('migrate:rollback', ['--path' => $path]))->toThrow(RuntimeException::class, 'リンクから届いた面談の補足がある');
            expect($state())->toEqual($stuck);
        }

        DB::table('interview_supplements')->where('source', 'link')->delete();
        expect(Artisan::call('migrate:rollback', ['--path' => [...SUPPLEMENT_SOURCE_MIGRATIONS, ...SUPPLEMENT_ERASER_MIGRATIONS]]))->toBe(0)
            ->and($rows())->toBe($before)
            ->and(preg_replace('/ AUTO_INCREMENT=\d+/', '', $definition()))->toBe(preg_replace('/ AUTO_INCREMENT=\d+/', '', $oldDefinition))
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and(DB::table('interview_supplements')->pluck('source')->all())->toBe(['engineer', 'engineer']);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

test('[036 U4] 前からある補足は、消した人の列が空になるだけで、ほかの値は変わらない。リンクから届いた行があれば、まとめても1つずつでも戻せず、何も変わらない', function () {
    $rows = fn (): string => DB::table('interview_supplements')->orderBy('id')->get()->toJson();
    $definition = fn (): string => (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) json_encode(DB::select('SHOW CREATE TABLE interview_supplements')));

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0)
            ->and(Artisan::call('migrate:rollback', ['--path' => SUPPLEMENT_ERASER_MIGRATIONS]))->toBe(0);
        $lead = EngineerLead::factory()->createOne();
        $old = ['engineer_lead_id' => $lead->id, 'source' => 'engineer', 'logged_at' => '2027-01-20 09:00:00'];
        DB::table('interview_supplements')->insert([...$old, 'content' => '本人の補足', 'erased_at' => null]);
        DB::table('interview_supplements')->insert([...$old, 'content' => null, 'erased_at' => '2027-01-21 09:00:00']);
        DB::table('interview_supplements')->insert([...$old, 'source' => 'link', 'content' => 'リンクの文', 'erased_at' => null]);
        $columns = ['id', 'engineer_lead_id', 'source', 'content', 'logged_at', 'erased_at'];
        $before = $rows();
        $oldDefinition = $definition();

        expect(Artisan::call('migrate'))->toBe(0)
            ->and(DB::table('interview_supplements')->orderBy('id')->get($columns)->toJson())->toBe($before)
            ->and(DB::table('interview_supplements')->pluck('erased_by_user_id')->all())->toBe([null, null, null]);

        $stuck = [$rows(), $definition()];
        foreach ([SUPPLEMENT_ERASER_MIGRATIONS, [SUPPLEMENT_ERASER_MIGRATIONS[0]], [SUPPLEMENT_ERASER_MIGRATIONS[1]]] as $path) {
            expect(fn () => Artisan::call('migrate:rollback', ['--path' => $path]))->toThrow(RuntimeException::class, 'リンクから届いた面談の補足がある');
            expect([$rows(), $definition()])->toBe($stuck);
        }

        DB::table('interview_supplements')->where('source', 'link')->delete();
        expect(Artisan::call('migrate:rollback', ['--path' => SUPPLEMENT_ERASER_MIGRATIONS]))->toBe(0)
            ->and($definition())->toBe($oldDefinition)
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and(DB::table('interview_supplements')->count())->toBe(2);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

test('[036] 登録のメールと招待のメールの記録がある表で、036 のマイグレーションの全部を戻して、また進められる。ほかの表の行と、本人の補足は変わらない', function () {
    $path = [...SUPPLEMENT_SOURCE_MIGRATIONS, 'database/migrations/2026_12_31_000802_create_interview_supplement_links_table.php', ...SUPPLEMENT_ERASER_MIGRATIONS];
    $rows = fn (): array => [
        ...array_map(fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), ['users', 'engineer_leads', 'engineer_lead_mails', 'invitations', 'interview_notes']),
        DB::table('interview_supplements')->orderBy('id')->get(['id', 'engineer_lead_id', 'content', 'logged_at', 'erased_at'])->toJson(),
    ];

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        $lead = EngineerLead::factory()->createOne();
        EngineerLeadMail::factory()->for($lead)->createOne();
        Invitation::factory()->mailed(InvitationMailResult::Sent)->createOne(['engineer_lead_id' => $lead->id]);
        InterviewNote::factory()->for($lead)->createOne();
        InterviewSupplement::factory()->for($lead)->createOne();
        InterviewSupplement::factory()->for($lead)->erased()->createOne();
        InterviewSupplementLink::factory()->for($lead)->createOne();
        $before = $rows();
        $linked = InterviewSupplement::factory()->for($lead)->fromLink()->createOne();
        $ran = DB::table('migrations')->orderBy('id')->pluck('migration')->all();

        // リンクから届いた文があれば、まとめて戻しても最初に止まり、リンクの表も残る
        expect(fn () => Artisan::call('migrate:rollback', ['--path' => $path]))->toThrow(RuntimeException::class, 'リンクから届いた面談の補足がある');
        expect(DB::table('migrations')->orderBy('id')->pluck('migration')->all())->toBe($ran)
            ->and(DB::table('interview_supplement_links')->count())->toBe(1);

        $linked->delete();
        expect(Artisan::call('migrate:rollback', ['--path' => $path]))->toBe(0)
            ->and(Schema::hasTable('interview_supplement_links'))->toBeFalse()
            ->and(Schema::getColumnListing('interview_supplements'))->toBe(['id', 'engineer_lead_id', 'content', 'logged_at', 'erased_at'])
            ->and($rows())->toBe($before)
            ->and(Artisan::call('migrate'))->toBe(0)
            ->and($rows())->toBe($before)
            ->and(DB::table('interview_supplements')->pluck('source')->all())->toBe(['engineer', 'engineer']);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

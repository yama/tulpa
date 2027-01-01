<?php

use App\Actions\ResetDemo;
use App\Models\Client;
use App\Models\Contract;
use App\Models\DemoRun;
use App\Services\DemoTables;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\DemoData;

// デモを始めるときに空かを見る表・リセットで消す表・触らない表の一覧（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。
// 表を足すので（DDL がトランザクションを確定させる）、RefreshDatabase を使わない。最後に表を作り直す

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
});

afterEach(function () {
    Schema::dropIfExists('other_application_notes');
    RefreshDatabaseState::$migrated = false;
});

test('[U1-4] DB の全部の表が、空かを見て消す・人で選んで消す・触らない・印の、どれか1つに、ちょうど1回だけある。一覧に無い表を足すと落ちる', function () {
    $tables = DemoData::tables();
    $listed = [...array_keys(DemoTables::EMPTIED), ...DemoTables::SELECTED, ...DemoTables::KEPT, DemoTables::MARKER];

    expect(DemoTables::misplaced($tables))->toBe([])
        // 一覧に、もう無い表も残さない
        ->and($listed)->toEqualCanonicalizing($tables)
        ->and(DemoTables::MARKER)->toBe((new DemoRun)->getTable());

    // 業務の表を、触らない方へ移して済ませない。ここに足すのは、フレームワークの表だけ
    expect(DemoTables::KEPT)->toBe(['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs'])
        ->and(DemoTables::SELECTED)->toBe(['password_reset_events', 'password_reset_tokens', 'sessions', 'users']);

    Schema::create('other_application_notes', fn (Blueprint $table) => $table->id());
    expect(DemoTables::misplaced(DemoData::tables()))->toBe(['other_application_notes'])
        ->and(fn () => DemoTables::rows('other_application_notes', 1))->toThrow(LogicException::class)
        ->and(fn () => DemoTables::rows('migrations', 1))->toThrow(LogicException::class);
});

test('[U1-4] 消す表のどれも、外部キーで指す側が先に並ぶ', function () {
    $order = array_flip([...array_keys(DemoTables::EMPTIED), ...DemoTables::SELECTED]);
    $checked = 0;
    foreach (array_keys($order) as $table) {
        foreach (Schema::getForeignKeys($table) as $key) {
            expect($order[$table])->toBeLessThan($order[$key['foreign_table']], "{$table} が {$key['foreign_table']} より後にある");
            $checked++;
        }
    }
    expect($checked)->toBeGreaterThan(30);
});

test('[U1-4] DB に知らない表があっても、始めるとリセットは動き、その表の行は変わらない', function () {
    Schema::create('other_application_notes', function (Blueprint $table) {
        $table->id();
        $table->string('body');
    });
    DB::table('other_application_notes')->insert(['body' => 'ほかのアプリの行']);
    $before = DemoData::snapshot();

    $owner = DemoData::start();
    expect(Client::query()->count())->toBe(18);
    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));

    expect(Client::query()->count() + Contract::query()->count())->toBe(0)
        ->and(DemoData::snapshot()['other_application_notes'])->toBe($before['other_application_notes'])->toHaveCount(1);
});

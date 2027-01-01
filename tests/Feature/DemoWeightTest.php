<?php

use App\Models\DemoRun;
use App\Models\User;
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DemoData;
use Tests\Support\ParallelProcesses;

use function Pest\Laravel\travelTo;

// 小さいサーバーでも、デモを始めてリセットできる重さか（ExecPlan 040 U5）。全部のサンプルを、別のプロセスから、PHP のメモリの上限を 128MB にして、
// 確定するまで動かす。秒数は計算機で変わるので、ここでは落とさず、実測を計画に残す。
// 行を確定させるので、RefreshDatabase を使わない。最後に、表を作り直す目印を下ろす（DemoRaceTest と同じ）

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
    Storage::fake(WorkReportFile::DISK);
});

afterEach(fn () => RefreshDatabaseState::$migrated = false);

/**
 * 別のプロセスで1回の要求を送り、応答と重さを返す
 *
 * @param  array<string, mixed>  $input
 * @return array{response: string, queries: int, bytes: int, values: int, limit: string}
 */
function demoWeight(User $owner, array $input): array
{
    [$result] = ParallelProcesses::start('../demo/process.php', [['owner' => $owner->id, 'now' => DemoData::NOW, 'memory_limit' => '128M', ...$input]], [
        'filesystems.disks.'.WorkReportFile::DISK.'.root' => Storage::disk(WorkReportFile::DISK)->path(''),
    ])->finish();

    /** @var array{response: string, queries: int, bytes: int, values: int, limit: string} */
    return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
}

test('[U5-1] 全部のサンプルで、メモリの上限が 128MB でも、始めるのもリセットも終わり、SQL の数と1文の大きさとファイルの大きさが上限に収まる', function () {
    $owner = DemoData::owner();

    $start = demoWeight($owner, ['action' => 'start']);
    expect($start['response'])->toStartWith('302 /owner/demo')
        ->and($start['limit'])->toBe('128M')
        ->and(DemoRun::query()->count())->toBe(1)
        ->and($start['queries'])->toBeGreaterThan(0)->toBeLessThanOrEqual(300)
        // DB の、1文の大きさの上限（max_allowed_packet。設定で変わる）と、値の数の上限（65,535個）に、余裕を残す
        ->and($start['bytes'])->toBeLessThanOrEqual(256 * 1024)
        ->and($start['values'])->toBeLessThanOrEqual(10_000);

    $disk = Storage::disk(WorkReportFile::DISK);
    $files = $disk->allFiles();
    expect($files)->toHaveCount(16)
        ->and(array_sum(array_map(fn (string $path): int => $disk->size($path), $files)))->toBeLessThanOrEqual(1024 * 1024);

    $reset = demoWeight($owner, ['action' => 'reset', 'seen' => DemoData::seen($owner)]);
    expect($reset['response'])->toStartWith('302 /agent')
        ->and($reset['limit'])->toBe('128M')
        ->and(DemoRun::query()->count())->toBe(0)
        ->and(User::query()->count())->toBe(1)
        ->and($disk->allFiles())->toBe([])
        ->and($reset['queries'])->toBeGreaterThan(0)->toBeLessThanOrEqual(100);
});

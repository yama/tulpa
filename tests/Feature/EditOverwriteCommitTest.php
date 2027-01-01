<?php

use App\Models\Client;
use App\Models\Contract;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\OpenedRows;
use Tests\Support\ParallelProcesses;

use function Pest\Laravel\travelTo;

// 別々のプロセスの編集が重なったとき（App\Actions\OpenedRow）。別の接続から見えるよう本当に確定させるので、RefreshDatabase を使わない

const EDIT_RACE_NOW = '2027-03-10 10:00:00';

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    travelTo(CarbonImmutable::parse(EDIT_RACE_NOW, 'Asia/Tokyo'));
});

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

dataset('edit race screens', [
    '登録内容の修正' => ['contract', ['700000', '800000']],
    '条件の変更' => ['terms', ['700000', '800000']],
    '途中終了' => ['early-end', ['2027-10-31', '2027-09-30']],
    'クライアント' => ['client', ['甲社', '乙社']],
    '案件' => ['project', ['案件甲', '案件乙']],
]);

function editRaceRow(string $screen): Client|Contract|Project
{
    return match ($screen) {
        'client' => Client::factory()->createOne(),
        'project' => Project::factory()->createOne(),
        default => Contract::factory()->createOne(['start_date' => '2027-05-01', 'end_date' => '2028-04-30', 'rate' => 500000]),
    };
}

/**
 * 保存された値（条件の変更は、足した契約の単価。無ければ null）
 */
function editRaceSaved(string $screen, int $id): ?string
{
    return match ($screen) {
        'client' => Client::query()->findOrFail($id)->name,
        'project' => Project::query()->findOrFail($id)->title,
        'contract' => (string) Contract::query()->findOrFail($id)->rate,
        'terms' => ($next = Contract::query()->whereKeyNot($id)->first()) === null ? null : (string) $next->rate,
        default => Contract::query()->findOrFail($id)->end_date->toDateString(),
    };
}

test('同じ画面を開いた2人が同時に保存すると、片方だけが保存され、もう片方は断られる', function (string $screen, array $values) {
    /** @var list<string> $values */
    $row = editRaceRow($screen);
    $inputs = array_map(fn (string $value): array => ['now' => EDIT_RACE_NOW, 'screen' => $screen, 'id' => $row->id, 'opened' => OpenedRows::key($row), 'value' => $value], $values);

    $results = ParallelProcesses::start('../edit/save.php', $inputs)->finish();

    expect($results)->toContain('refused')->toContain('saved '.editRaceSaved($screen, $row->id))
        ->and(Contract::query()->count())->toBe(match ($screen) {
            'client', 'project' => 0,
            'terms' => 2,
            default => 1,
        });
})->with('edit race screens');

test('保存がロックを待つ間に別の人の変更が確定すると、読み直した行と照らして断る', function (string $screen, array $values) {
    /** @var list<string> $values */
    $row = editRaceRow($screen);
    $changed = match ($screen) {
        'client' => ['notes' => '先の人のメモ'],
        'project' => ['location' => '先の人の勤務地'],
        default => ['end_date' => '2027-12-31'],
    };
    $opened = OpenedRows::key($row);
    DB::beginTransaction();
    $current = $row->newQuery()->whereKey($row->id)->lockForUpdate()->firstOrFail();
    $process = ParallelProcesses::start('../edit/save.php', [['now' => EDIT_RACE_NOW, 'screen' => $screen, 'id' => $row->id, 'opened' => $opened, 'value' => $values[0]]]);
    // ロックを待つ所まで進ませる
    usleep(700_000);
    $current->forceFill($changed)->save();
    DB::commit();
    $after = $row->newQuery()->findOrFail($row->id)->getAttributes();

    expect($process->finish())->toBe(['refused'])
        ->and($row->newQuery()->findOrFail($row->id)->getAttributes())->toBe($after)
        ->and($after)->toMatchArray($changed)
        ->and($row->newQuery()->count())->toBe(1);
})->with('edit race screens');

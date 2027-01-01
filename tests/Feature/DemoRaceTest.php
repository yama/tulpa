<?php

use App\Actions\RegisterEngineerLead;
use App\Actions\ResetDemo;
use App\Actions\StartDemo;
use App\Exceptions\DemoNotResetException;
use App\Exceptions\DemoNotStartedException;
use App\Http\Controllers\Owner\DemoController;
use App\Models\Client;
use App\Models\Contract;
use App\Models\DemoRun;
use App\Models\EngineerLead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\DemoData;
use Tests\Support\ParallelProcesses;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\travelTo;

// デモを始める・リセットする処理が、ほかの操作と本当に重なったとき（ExecPlan 040 U1）。別のプロセスから要求を送る。
// 別の接続から見えるよう、行を確定させるので、RefreshDatabase を使わない。最後に、表を作り直す目印を下ろす（InterviewSupplementLinkRaceTest と同じ）

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

/**
 * @param  list<array<string, mixed>>  $inputs
 */
function demoProcesses(User $owner, array $inputs): ParallelProcesses
{
    return ParallelProcesses::start('../demo/process.php', array_map(fn (array $input): array => ['owner' => $owner->id, 'now' => DemoData::NOW, ...$input], $inputs));
}

/** $isTarget に合う文を実行した直後に、1回だけ $run を呼ぶ */
function demoInterrupt(Closure $isTarget, Closure $run): void
{
    $isCalled = false;
    DB::listen(function (QueryExecuted $query) use (&$isCalled, $isTarget, $run): void {
        if (! $isCalled && $query->connectionName !== 'registration-file-other' && $isTarget($query->sql)) {
            $isCalled = true;
            $run();
        }
    });
}

test('[U1-6] 始めるを2つ同時に送ると、1回分だけ入り、もう1つには始まっていることが出る', function () {
    $owner = DemoData::owner();
    $results = demoProcesses($owner, [['action' => 'start'], ['action' => 'start']])->finish();

    expect($results)->toEqualCanonicalizing(['302 /owner/demo '.DemoController::STARTED, '302 /owner/demo '.StartDemo::RUNNING])
        ->and([DemoRun::query()->count(), Client::query()->count(), User::query()->count(), Contract::query()->count()])->toBe([1, 18, 68, 64])
        ->and(RegistrationUploads::isLockFree())->toBeTrue();
});

test('[U1-6] リセットを2つ同時に送ると、1回だけ消え、もう1つには済んでいることが出る', function () {
    $owner = DemoData::start();
    $seen = DemoData::seen($owner);
    // 2つとも、印の行のロックを待つ所まで進めてから放す
    DB::beginTransaction();
    DemoRun::query()->lockForUpdate()->sole();
    $processes = demoProcesses($owner, [['action' => 'reset', 'seen' => $seen], ['action' => 'reset', 'seen' => $seen]]);
    usleep(1_500_000);
    expect(RegistrationUploads::otherConnection()->table('clients')->count())->toBe(18);
    DB::commit();

    expect($processes->finish())->toEqualCanonicalizing(['302 /agent '.DemoController::RESET, '302 /agent '.ResetDemo::OVER])
        ->and([DemoRun::query()->count(), Client::query()->count(), User::query()->count()])->toBe([0, 0, 1]);
});

test('始めている間に、別のタブで本物のクライアントが登録されると、始めるのをやめ、登録されたものだけが残る', function (string $sql) {
    $owner = DemoData::owner();
    $results = [];
    demoInterrupt(fn (string $query): bool => str_starts_with($query, $sql), function () use (&$results, $owner): void {
        $results = demoProcesses($owner, [['action' => 'client']])->finish();
    });

    expect(fn () => app(StartDemo::class)->handle($owner))->toThrow(DemoNotStartedException::class, StartDemo::INTERRUPTED);
    expect($results)->toHaveCount(1)->and($results[0])->toStartWith('302 /agent/clients/')
        ->and(Client::query()->pluck('name')->all())->toBe(['本物の株式会社'])
        ->and([DemoRun::query()->count(), User::query()->count(), Contract::query()->count()])->toBe([0, 1, 0])
        ->and(RegistrationUploads::isLockFree())->toBeTrue();
})->with(['サンプルを入れる前' => ['insert into `users`'], '最後の業務の表を入れた後' => ['insert into `contracts`'], '印を入れた後' => ['insert into `demo_runs`']]);

test('件数を数え直した後に来た登録は、始める処理の確定まで待たされ、デモの間に入れたものとして数えられる', function () {
    $owner = DemoData::owner();
    $process = null;
    $duringStart = null;
    demoInterrupt(fn (string $query): bool => str_starts_with($query, 'select count(*) as `aggregate` from `users`') && str_ends_with($query, 'for update'), function () use (&$process, &$duringStart, $owner): void {
        $process = demoProcesses($owner, [['action' => 'client']]);
        usleep(1_500_000);
        $duringStart = RegistrationUploads::otherConnection()->table('clients')->count();
    });
    app(StartDemo::class)->handle($owner);

    expect($process?->finish()[0] ?? '')->toStartWith('302 /agent/clients/')
        ->and($duringStart)->toBe(0)
        ->and(Client::query()->count())->toBe(19)
        ->and(DemoRun::query()->sole()->initial_counts['clients'])->toBe(18);
});

test('登録フォームの送信と同じロックを、確定の後まで持つ。先にロックを持つ登録が済むのを待ち、その登録があれば始めない', function () {
    $owner = DemoData::owner();
    $other = RegistrationUploads::otherConnection();
    $other->scalar('select get_lock(?, 0)', [RegisterEngineerLead::mutexName()]);
    $process = demoProcesses($owner, [['action' => 'start']]);
    usleep(1_500_000);
    EngineerLead::factory()->createOne();
    $other->scalar('select release_lock(?)', [RegisterEngineerLead::mutexName()]);

    expect($process->finish()[0])->toContain('302 /agent')->toContain('見込みエンジニア')
        ->and([DemoRun::query()->count(), EngineerLead::query()->count(), Client::query()->count()])->toBe([0, 1, 0]);

    DB::table('engineer_leads')->delete();
    $isHeld = null;
    Event::listen(TransactionCommitted::class, function () use (&$isHeld): void {
        $isHeld ??= ! RegistrationUploads::isLockFree();
    });
    app(StartDemo::class)->handle($owner);
    expect($isHeld)->toBeTrue()->and(RegistrationUploads::isLockFree())->toBeTrue()->and(DemoRun::query()->count())->toBe(1);
});

test('リセットが件数を数えた後に来た登録は、確定まで待たされ、消えずに残る', function () {
    $owner = DemoData::start();
    $seen = DemoData::seen($owner);
    $process = null;
    demoInterrupt(fn (string $query): bool => str_starts_with($query, 'select count(*) as `aggregate` from `users`') && str_ends_with($query, 'for update'), function () use (&$process, $owner): void {
        $process = demoProcesses($owner, [['action' => 'client']]);
        usleep(1_500_000);
    });
    app(ResetDemo::class)->handle($owner, $seen);

    expect($process?->finish()[0] ?? '')->toStartWith('302 /agent/clients/')
        ->and(Client::query()->pluck('name')->all())->toBe(['本物の株式会社'])
        ->and(User::query()->count())->toBe(1);
});

test('足す行を待たせられない分離レベルの DB でも、数えた後に確定した登録を、見せないまま消さない', function () {
    $owner = DemoData::start();
    $seen = DemoData::seen($owner);
    DB::statement('set session transaction isolation level read committed');
    $results = [];
    demoInterrupt(fn (string $query): bool => str_starts_with($query, 'delete from `work_report_events`'), function () use (&$results, $owner): void {
        $results = demoProcesses($owner, [['action' => 'client']])->finish();
    });

    try {
        expect(fn () => app(ResetDemo::class)->handle($owner, $seen))->toThrow(DemoNotResetException::class, ResetDemo::CHANGED);
    } finally {
        DB::statement('set session transaction isolation level repeatable read');
    }
    expect($results)->toHaveCount(1)->and($results[0])->toStartWith('302 /agent/clients/')
        ->and(Client::query()->count())->toBe(19)
        ->and(Contract::query()->count())->toBe(64);
});

test('[U1-13] 開発用の依存（Faker）を読み込めない本番でも、始められる', function () {
    $owner = DemoData::owner();

    expect(demoProcesses($owner, [['action' => 'start-without-faker']])->finish())->toBe(['started'])
        ->and(Client::query()->count())->toBe(18);
});

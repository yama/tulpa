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
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DemoData;
use Tests\Support\ParallelProcesses;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// デモを始める・リセットする処理が、ほかの操作と本当に重なったとき（ExecPlan 040 U1）。別のプロセスから要求を送る。
// 別の接続から見えるよう、行を確定させるので、RefreshDatabase を使わない。最後に、表を作り直す目印を下ろす（InterviewSupplementLinkRaceTest と同じ）

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
    Storage::fake(WorkReportFile::DISK);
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
    return ParallelProcesses::start('../demo/process.php', array_map(fn (array $input): array => ['owner' => $owner->id, 'now' => DemoData::NOW, ...$input], $inputs), [
        // ファイルは、テストの偽のディスクと同じ所に置く
        'filesystems.disks.'.WorkReportFile::DISK.'.root' => Storage::disk(WorkReportFile::DISK)->path(''),
    ]);
}

/** $needle を含む文を、今実行している（待っている）接続の数 */
function demoWaiting(string $needle): int
{
    return count(array_filter(DB::select('show full processlist'), fn (mixed $row): bool => str_contains(strtolower(json_encode($row, JSON_THROW_ON_ERROR)), $needle)));
}

/**
 * 値が $expected になるまで待つ（なるまでの時間に左右されないように）
 *
 * @param  Closure(): int  $value
 */
function demoWaitFor(Closure $value, int $expected): void
{
    for ($tries = 0; $value() !== $expected; $tries++) {
        $tries > 150 && throw new RuntimeException('別のプロセスが、待つ所まで進まない');
        usleep(100_000);
    }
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
    // 2つとも、名前付きロックを待つ所まで進めてから放す
    $other = RegistrationUploads::otherConnection();
    $other->scalar('select get_lock(?, 0)', [RegisterEngineerLead::mutexName()]);
    $processes = demoProcesses($owner, [['action' => 'start'], ['action' => 'start']]);
    demoWaitFor(fn (): int => demoWaiting('get_lock('), 2);
    expect(DemoRun::query()->count())->toBe(0);
    $other->scalar('select release_lock(?)', [RegisterEngineerLead::mutexName()]);

    expect($processes->finish())->toEqualCanonicalizing(['302 /owner/demo '.DemoController::STARTED, '302 /owner/demo '.StartDemo::RUNNING])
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
    demoWaitFor(fn (): int => demoWaiting('from `demo_runs` limit 1 for update'), 2);
    expect(RegistrationUploads::otherConnection()->table('clients')->count())->toBe(18);
    DB::commit();

    expect($processes->finish())->toEqualCanonicalizing(['302 /agent '.DemoController::RESET, '302 /agent '.ResetDemo::OVER])
        ->and([DemoRun::query()->count(), Client::query()->count(), User::query()->count()])->toBe([0, 0, 1]);
});

test('始めている間に、別のタブで本物のクライアントが登録されると、始めるのをやめ、登録されたものだけが残る', function (string $sql) {
    $owner = DemoData::owner();
    $results = [];
    Storage::disk(WorkReportFile::DISK)->put('work-report-files/orphan.pdf', '前からあるファイル');
    demoInterrupt(fn (string $query): bool => str_starts_with($query, $sql), function () use (&$results, $owner): void {
        $results = demoProcesses($owner, [['action' => 'client']])->finish();
    });

    expect(fn () => app(StartDemo::class)->handle($owner))->toThrow(DemoNotStartedException::class, StartDemo::INTERRUPTED);
    expect($results)->toHaveCount(1)->and($results[0])->toStartWith('302 /agent/clients/')
        ->and(Client::query()->pluck('name')->all())->toBe(['本物の株式会社'])
        ->and([DemoRun::query()->count(), User::query()->count(), Contract::query()->count()])->toBe([0, 1, 0])
        ->and(Storage::disk(WorkReportFile::DISK)->allFiles())->toBe(['work-report-files/orphan.pdf'])
        ->and(RegistrationUploads::isLockFree())->toBeTrue();
})->with(['サンプルを入れる前' => ['insert into `users`'], '最後の業務の表を入れた後' => ['insert into `password_reset_events`'], '印を入れた後' => ['insert into `demo_runs`']]);

test('件数を数え直した後に来た登録は、始める処理の確定まで待たされ、デモの間に入れたものとして数えられる', function () {
    $owner = DemoData::owner();
    $process = null;
    $duringStart = null;
    demoInterrupt(fn (string $query): bool => str_starts_with($query, 'select count(*) as `aggregate` from `users`') && str_ends_with($query, 'for update'), function () use (&$process, &$duringStart, $owner): void {
        $process = demoProcesses($owner, [['action' => 'client']]);
        demoWaitFor(fn (): int => demoWaiting('insert into `clients`'), 1);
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
    demoWaitFor(fn (): int => demoWaiting('get_lock('), 1);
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

test('確定の直前で失敗して確定していなかったら、元のままとは言い切らず、開き直した画面で、前のままだと分かる', function (bool $isReset) {
    $owner = $isReset ? DemoData::start() : DemoData::owner();
    $before = DemoData::snapshot();
    actingAs($owner);
    $paths = [];
    Log::listen(function (MessageLogged $log) use (&$paths): void {
        $paths = is_array($log->context['paths'] ?? null) ? $log->context['paths'] : $paths;
    });
    Event::listen(TransactionCommitting::class, function () use (&$isFailed): void {
        if (! $isFailed) {
            $isFailed = true;
            throw new RuntimeException('確定できない');
        }
    });

    $isReset
        ? delete('/owner/demo', ['confirmed' => '1', 'seen' => DemoData::seen($owner)])->assertRedirect('/agent')
        : from('/agent')->post('/owner/demo')->assertRedirect('/agent');
    // 接続が切れ、確定していない変更が DB で戻った形
    DB::disconnect();

    $page = get('/agent')->assertOk()->assertSee($isReset ? ResetDemo::UNCERTAIN : StartDemo::UNCERTAIN);
    $isReset ? $page->assertSee('ここに入れたものは、リセットですべて消えます。') : $page->assertDontSee('ここに入れたものは、リセットですべて消えます。');
    // 確定しているかが分からないので、ファイルは消さない。始めるときは、場所をログに残す。リセットは、確定の前に消している
    expect($isFailed)->toBeTrue()->and(DemoData::snapshot())->toBe($before)
        ->and(Storage::disk(WorkReportFile::DISK)->allFiles())->toEqualCanonicalizing($isReset ? [] : $paths)
        ->and($paths)->toHaveCount($isReset ? 0 : 16);
})->with(['始める' => [false], 'リセット' => [true]]);

test('[U2-3] 登録フォームの送信がロックを待つ間にデモが始まると、その登録は 404 で、保存されない。リセットの後は受け付ける', function () {
    $owner = DemoData::owner();
    RegistrationForm::config();
    $register = fn (): array => ['action' => 'register', 'input' => RegistrationForm::input(), 'registration' => config('engineer_registration')];
    $process = null;
    demoInterrupt(fn (string $query): bool => str_starts_with($query, 'insert into `demo_runs`'), function () use (&$process, $owner, $register): void {
        $process = demoProcesses($owner, [$register()]);
        // 画面を開く前の確認は通り（まだ確定していない）、ロックを待っている
        demoWaitFor(fn (): int => demoWaiting('get_lock('), 1);
    });
    app(StartDemo::class)->handle($owner);

    expect($process?->finish())->toBe(['404'])
        ->and([DemoRun::query()->count(), EngineerLead::query()->count()])->toBe([1, 50])
        ->and(EngineerLead::query()->where('email', RegistrationForm::input()['email'])->exists())->toBeFalse();

    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));
    expect(demoProcesses($owner, [$register()])->finish())->toBe(['302 /engineer-registration/received'])
        ->and(EngineerLead::query()->count())->toBe(1);
});

test('リセットが件数を数えた後に来た登録は、確定まで待たされ、消えずに残る', function () {
    $owner = DemoData::start();
    $seen = DemoData::seen($owner);
    $process = null;
    demoInterrupt(fn (string $query): bool => str_starts_with($query, 'select count(*) as `aggregate` from `users`') && str_ends_with($query, 'for update'), function () use (&$process, $owner): void {
        $process = demoProcesses($owner, [['action' => 'client']]);
        demoWaitFor(fn (): int => demoWaiting('insert into `clients`'), 1);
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

// 表を消すので、確定させるこのファイルに置く（ExecPlan 040 U5）
test('[U5-2] デモモードの無い版のバックアップを、表を残して戻した環境では、手順書のとおりに印の表を消してから作り直すと、帯が消え、本物のデータは変わらない', function () {
    $owner = DemoData::owner();
    $client = Client::factory()->createOne(['name' => '本物の株式会社']);
    (new DemoRun)->forceFill(['id' => DemoRun::ONLY_ID, 'owner_user_id' => $owner->id, 'run_key' => 'x', 'initial_counts' => [], 'started_at' => now()])->save();
    $contents = fn (): array => array_diff_key(DemoData::snapshot(), ['demo_runs' => true, 'migrations' => true]);
    $before = $contents();
    expect(DB::table('migrations')->where('migration', 'like', '%_create_demo_runs_table')->delete())->toBe(1);

    // 手順書に書いた文で止まる
    expect(fn () => Artisan::call('migrate', ['--force' => true]))->toThrow(QueryException::class, "Table 'demo_runs' already exists");
    DB::connection()->getPdo()->exec(DemoData::guideSql('DROP TABLE demo_runs'));
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(DB::table('migrations')->where('migration', 'like', '%_create_demo_runs_table')->count())->toBe(1)
        ->and($contents())->toBe($before);

    actingAs($owner);
    get('/agent/clients')->assertOk()->assertDontSee('デモ中')->assertSee($client->name);
});

test('[U5-2] エラーが出ていないのに印の表を消してしまっても、手順書のとおりに、migrations の記録を消してから流すと、表が戻り、本物のデータは変わらない', function () {
    actingAs(DemoData::owner());
    $client = Client::factory()->createOne(['name' => '本物の株式会社']);
    $contents = fn (): array => array_diff_key(DemoData::snapshot(), ['demo_runs' => true, 'migrations' => true]);
    $before = $contents();
    DB::connection()->getPdo()->exec(DemoData::guideSql('DROP TABLE demo_runs'));
    // もう一度流すだけでは戻らない
    expect(Artisan::call('migrate', ['--force' => true]))->toBe(0)->and(Schema::hasTable('demo_runs'))->toBeFalse();

    $migrations = DB::table('migrations')->count();
    DB::connection()->getPdo()->exec(DemoData::guideSql('DELETE FROM migrations'));
    expect(DB::table('migrations')->count())->toBe($migrations - 1)
        ->and(Artisan::call('migrate', ['--force' => true]))->toBe(0)
        ->and(DB::table('demo_runs')->count())->toBe(0)
        ->and($contents())->toBe($before);
    get('/agent/clients')->assertOk()->assertDontSee('デモ中')->assertSee($client->name);
});

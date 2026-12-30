<?php

use App\Actions\EngineerLeadUpload;
use App\Actions\RegisterEngineerLead;
use App\Enums\RegistrationRefusal;
use App\Exceptions\EngineerLeadFileNotStoredException;
use App\Exceptions\EngineerLeadNotSavedException;
use App\Exceptions\RegistrationRefusedException;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\User;
use App\Models\WorkReportFile;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToRetrieveMetadata;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationUploads;
use Tests\Support\TraceLog;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// 登録の操作（RegisterEngineerLead）が、添えられたファイルを見込みと一緒に保存することと、断る・失敗する道の後始末（ExecPlan 031 U2。
// access-control-and-roles.md「6.13」、hosting-and-operations-constraints.md「3.3」）。操作を直に呼ぶ。テストの名前の先頭の [U2-n] は、
// 受け入れ条件の [U2] の n 行目（2行目は U3 で受け取りに変わった。フォームからの送信は EngineerRegistrationFormFileTest）。本当に確定させる確かめ（重なった登録、確定の失敗）は EngineerRegistrationFileCommitTest

uses(RefreshDatabase::class);

beforeEach(function () {
    RegistrationForm::config();
    Storage::fake(EngineerLeadFile::DISK);
});

/** 受けられる最後の合計（1019MB） */
const REGISTRATION_FILE_LAST_TOTAL = 1019 * 1024 * 1024;

/**
 * 見込み・添付の行・置き場所のファイルの数
 *
 * @return array{int, int, int}
 */
function registrationFileCounts(): array
{
    return [EngineerLead::query()->count(), EngineerLeadFile::query()->count(), count(Storage::disk(EngineerLeadFile::DISK)->allFiles())];
}

/**
 * 断られた理由（受け付けたら null）
 */
function registrationFileRefusal(string $ip = '192.0.2.1'): ?RegistrationRefusal
{
    try {
        RegistrationUploads::register($ip);
    } catch (RegistrationRefusedException $exception) {
        return $exception->reason;
    }

    return null;
}

/**
 * 残ったログの、文と中身
 *
 * @return ArrayObject<int, array{string, array<mixed>}>
 */
function registrationFileLogs(): ArrayObject
{
    /** @var ArrayObject<int, array{string, array<mixed>}> $logs */
    $logs = new ArrayObject;
    Log::listen(function (MessageLogged $log) use ($logs): void {
        $logs->append([$log->message, $log->context]);
    });

    return $logs;
}

/**
 * 置くときと消すときに $called（「put」か「delete」を渡す）を呼び、本物の置き場所で行うディスク
 *
 * @param  Closure(string): void  $called
 */
function registrationFileWatchDisk(Closure $called): void
{
    $real = Storage::disk(EngineerLeadFile::DISK);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->andReturnUsing(function (string $directory, UploadedFile $file, string $name) use ($real, $called): string|false {
        $called('put');
        $path = $real->putFileAs($directory, $file, $name);
        $called('put');

        return $path;
    });
    $disk->shouldReceive('delete')->andReturnUsing(function (string $path) use ($real, $called): bool {
        $called('delete');

        return $real->delete($path);
    });
    $disk->shouldReceive('size')->andReturnUsing(fn (string $path): int => $real->size($path));
    $disk->shouldReceive('path')->andReturnUsing(fn (string $path): string => $real->path($path));
    $disk->shouldReceive('allFiles')->andReturnUsing(fn (): array => $real->allFiles());
    Storage::set(EngineerLeadFile::DISK, $disk);
}

test('[U2-1] 見込み・添付の行・ファイルが1つずつ増え、エージェントが取り出すと同じになる。保存する名前は乱数', function () {
    RegistrationUploads::register();

    $lead = EngineerLead::query()->sole();
    $file = $lead->file()->sole();
    expect(registrationFileCounts())->toBe([1, 1, 1])
        ->and($lead->only(['name', 'email', 'years_of_experience', 'consent_text']))->toBe(['name' => '山田 花子', 'email' => 'hanako@example.com', 'years_of_experience' => 8, 'consent_text' => RegistrationForm::PURPOSE_TEXT])
        ->and($file->name)->toBe('職務経歴書.pdf')
        ->and($file->size)->toBe(300 * 1024)
        ->and($file->path)->toMatch('#\Aengineer-lead-files/[A-Za-z0-9]{40}\.pdf\z#')
        ->and(Storage::disk(EngineerLeadFile::DISK)->allFiles())->toBe([$file->path]);

    actingAs(User::factory()->agent()->createOne());
    expect(get(route('agent.engineers.leads.file', $lead))->assertOk()->streamedContent())->toBe(EngineerLeadFiles::content());

    // 同じファイルでも、別の名前になる
    RegistrationUploads::register();
    expect(registrationFileCounts())->toBe([2, 2, 2]);
});

test('[U2-1] ファイルを渡さなければ、合計が上限でも、今までどおり登録できる。合計は数えない', function () {
    EngineerLeadFile::factory()->createOne(['size' => REGISTRATION_FILE_LAST_TOTAL + 1]);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    app(RegisterEngineerLead::class)->handle(RegistrationUploads::content(), '192.0.2.1');
    expect(implode("\n", $queries))->not->toContain('engineer_lead_files')
        ->and(registrationFileCounts())->toBe([2, 1, 0]);
});

test('[U2-3] 合計が 1019MB ちょうどなら受け、1バイト多ければ、何も保存せずに断る。稼働報告のファイルは数えない', function () {
    WorkReportFile::factory()->createOne(['size' => 1024 * 1024 * 1024]);
    // 2つの行の和で見る
    EngineerLeadFile::factory()->createOne(['size' => 1000 * 1024 * 1024]);
    $last = EngineerLeadFile::factory()->createOne(['size' => 19 * 1024 * 1024 + 1]);
    $writes = 0;
    registrationFileWatchDisk(function () use (&$writes): void {
        $writes++;
    });

    expect(registrationFileRefusal())->toBe(RegistrationRefusal::FileTotalLimit)
        ->and(registrationFileCounts())->toBe([2, 2, 0])
        // 先に分かる上限では、置きもしない
        ->and($writes)->toBe(0);

    $last->forceFill(['size' => 19 * 1024 * 1024])->save();
    expect(registrationFileRefusal())->toBeNull()
        ->and(registrationFileCounts())->toBe([3, 3, 1]);
    // 受けた後は、上限を超えている
    expect(registrationFileRefusal())->toBe(RegistrationRefusal::FileTotalLimit)
        ->and(registrationFileCounts())->toBe([3, 3, 1]);
});

test('[U2-3] 5MB ちょうどのファイルは渡せて、超えるものは、操作へ渡せない', function () {
    RegistrationUploads::register(upload: RegistrationUploads::upload(content: WorkReportUploads::pdf(5 * 1024 * 1024)));
    expect(registrationFileCounts())->toBe([1, 1, 1])
        ->and(fn () => RegistrationUploads::upload(content: WorkReportUploads::pdf(5 * 1024 * 1024 + 1)))->toThrow(LogicException::class);
});

test('[U2-4] 先に分かる件数の上限では、ファイルを置きもせず、順番も待たない', function (Closure $reach, RegistrationRefusal $reason) {
    $reach();
    $before = registrationFileCounts();
    $calls = $waits = 0;
    registrationFileWatchDisk(function () use (&$calls): void {
        $calls++;
    });
    DB::listen(function (QueryExecuted $query) use (&$waits): void {
        $waits += str_starts_with($query->sql, 'select get_lock') ? 1 : 0;
    });

    expect(registrationFileRefusal())->toBe($reason)
        ->and([$calls, $waits])->toBe([0, 0])
        ->and(registrationFileCounts())->toBe($before);
})->with([
    '同じ IP' => [fn () => RateLimiter::increment('engineer-registration|'.hash('sha256', '192.0.2.1'), 3600, 10), RegistrationRefusal::AddressLimit],
    '全体' => [fn () => EngineerLead::factory()->count(50)->create(), RegistrationRefusal::DailyLimit],
]);

test('[U2-4][U2-5] 置いた後に上限に達したか順番が来なかったときは、ロックを外した後に、置いたファイルを消す', function (Closure $reach, RegistrationRefusal $reason) {
    $calls = [];
    registrationFileWatchDisk(function (string $what) use (&$calls, $reach): void {
        // 自分がロックを持っているか（混雑では、ほかの接続が持っている）
        $isMine = RegistrationUploads::otherConnection()->scalar('select is_used_lock(?)', [RegisterEngineerLead::mutexName()]) === DB::scalar('select connection_id()');
        $calls[] = [$what, $isMine];
        if (count($calls) === 2) {
            $reach();
        }
    });

    expect(registrationFileRefusal())->toBe($reason)
        ->and($calls)->toBe([['put', false], ['put', false], ['delete', false]])
        ->and(EngineerLeadFile::query()->where('name', '職務経歴書.pdf')->where('size', 300 * 1024)->count())->toBe(0)
        ->and(EngineerLead::query()->where('name', '山田 花子')->count())->toBe(0)
        ->and(Storage::disk(EngineerLeadFile::DISK)->allFiles())->toBe([]);
    RegistrationUploads::otherConnection()->disconnect();
})->with([
    '同じ IP' => [fn () => RateLimiter::increment('engineer-registration|'.hash('sha256', '192.0.2.1'), 3600, 10), RegistrationRefusal::AddressLimit],
    '全体' => [fn () => EngineerLead::factory()->count(50)->create(['name' => 'ほかの人']), RegistrationRefusal::DailyLimit],
    'ファイルの合計' => [fn () => EngineerLeadFile::factory()->for(EngineerLead::factory()->state(['name' => 'ほかの人']))->createOne(['size' => 1020 * 1024 * 1024]), RegistrationRefusal::FileTotalLimit],
    '混雑' => [fn () => RegistrationUploads::otherConnection()->scalar('select get_lock(?, 0)', [RegisterEngineerLead::mutexName()]), RegistrationRefusal::Busy],
]);

test('[U2-5] 受けるときも、ファイルを書く間、ロックは誰も持っていない', function () {
    $free = [];
    registrationFileWatchDisk(function (string $what) use (&$free): void {
        $free[] = [$what, RegistrationUploads::isLockFree()];
    });
    RegistrationUploads::register();

    expect($free)->toBe([['put', true], ['put', true]])
        ->and(RegistrationUploads::isLockFree())->toBeTrue()
        ->and(registrationFileCounts())->toBe([1, 1, 1]);
});

test('[U2-6] ファイルを保存できなければ、見込みは増えず、書きかけも残らず、場所と大きさだけがログに残る。順番も待たない', function (bool $written, ?int $size) {
    $real = Storage::disk(EngineerLeadFile::DISK);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $path = '';
    $disk->shouldReceive('putFileAs')->once()->andReturnUsing(function (string $directory, UploadedFile $file, string $name) use ($real, $written, &$path): string|false {
        $real->put($path = "{$directory}/{$name}", '%PDF');

        return $written ? $path : false;
    });
    $disk->shouldReceive('size')->andReturnUsing(fn (string $path): int => $size ?? throw UnableToRetrieveMetadata::fileSize($path));
    $disk->shouldReceive('delete')->once()->andReturnUsing(fn (string $path): bool => $real->delete($path));
    $disk->shouldReceive('path')->andReturnUsing(fn (string $path): string => $real->path($path));
    Storage::set(EngineerLeadFile::DISK, $disk);
    $logs = registrationFileLogs();
    $waits = 0;
    DB::listen(function (QueryExecuted $query) use (&$waits): void {
        $waits += str_starts_with($query->sql, 'select get_lock') ? 1 : 0;
    });

    expect(fn () => RegistrationUploads::register())->toThrow(EngineerLeadFileNotStoredException::class);
    expect(EngineerLead::query()->count())->toBe(0)
        ->and($real->allFiles())->toBe([])
        ->and($waits)->toBe(0)
        ->and($logs->getArrayCopy())->toBe([['登録フォームのファイルを保存できなかった', ['path' => $path, 'size' => 300 * 1024, 'stored_size' => $written ? $size : null]]]);
})->with([
    'false が返る' => [false, 4],
    '途中までしか書けない' => [true, 4],
    '保存された大きさを読めない' => [true, null],
]);

test('[U2-6] 途中までしか書けなかったことを記録できなくても、書きかけのファイルは消える', function () {
    $real = Storage::disk(EngineerLeadFile::DISK);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('putFileAs')->once()->andReturnUsing(fn (string $directory, UploadedFile $file, string $name): string|bool => $real->put("{$directory}/{$name}", '%PDF'));
    $disk->shouldReceive('size')->andReturn(4);
    $disk->shouldReceive('delete')->once()->andReturnUsing(fn (string $path): bool => $real->delete($path));
    $disk->shouldReceive('path')->andReturnUsing(fn (string $path): string => $real->path($path));
    Storage::set(EngineerLeadFile::DISK, $disk);
    Log::listen(fn () => throw new RuntimeException('ログに書けない'));

    expect(fn () => RegistrationUploads::register())->toThrow(RuntimeException::class, 'ログに書けない');
    expect($real->allFiles())->toBe([])
        ->and([EngineerLead::query()->count(), EngineerLeadFile::query()->count()])->toBe([0, 0]);
});

test('[U2-6] 置き場所のディレクトリに書けないか、ルートを用意できなくても、見込みは増えず、場所と大きさだけがログに残る', function (bool $isRootBroken) {
    $logs = registrationFileLogs();
    if ($isRootBroken) {
        WorkReportUploads::breakDisk();
    } else {
        // 同じ名前のファイルがあると、ディレクトリを作れない（権限で止める形は、root で動く環境では効かない）
        Storage::disk(EngineerLeadFile::DISK)->put(EngineerLeadFile::DIRECTORY, 'x');
    }

    expect(fn () => RegistrationUploads::register())->toThrow(EngineerLeadFileNotStoredException::class);
    expect([EngineerLead::query()->count(), EngineerLeadFile::query()->count()])->toBe([0, 0]);
    $path = $logs[0][1]['path'] ?? '';
    expect($path)->toStartWith(EngineerLeadFile::DIRECTORY.'/')
        ->and($logs[0])->toBe(['登録フォームのファイルを保存できなかった', ['path' => $path, 'size' => 300 * 1024, 'stored_size' => null]])
        // 残ったかを確かめられないときは、その場所も残す
        ->and(array_slice($logs->getArrayCopy(), 1))->toBe($isRootBroken ? [['登録できなかった人のファイルを消せなかった', ['path' => $path]]] : []);
})->with(['書けない' => [false], 'ルートを用意できない' => [true]]);

test('[U2-7] 見込みか添付の行の保存で DB の例外が起きると、どちらの行もファイルも残らず、氏名・メールアドレス・ファイルの名前・場所がどこにも残らない', function (string $table) {
    // 保存の問い合わせだけを、送った値の入った QueryException で失敗させる
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($table): void {
        if (str_starts_with($query, "insert into `{$table}`")) {
            DB::insert(str_replace("`{$table}`", '`missing_table`', $query), $bindings);
        }
    });
    $upload = RegistrationUploads::upload('Keirekisho.pdf');

    [$exception, $log] = TraceLog::capture(function () use ($upload): Throwable {
        try {
            app(RegisterEngineerLead::class)->handle(RegistrationUploads::content('Hanako'), '192.0.2.1', $upload);
        } catch (Throwable $exception) {
            report($exception);

            return $exception;
        }
        throw new LogicException('保存できてしまった');
    });

    expect($exception)->toBeInstanceOf(EngineerLeadNotSavedException::class)
        ->and($exception->getPrevious())->toBeNull()
        ->and($log)->toContain('見込みエンジニアを保存できなかった（SQLSTATE: ', 'RegisterEngineerLead')
        ->and(registrationFileCounts())->toBe([0, 0, 0]);
    foreach (['Hanako', 'hanako', 'Keirekisho', EngineerLeadFile::DIRECTORY, '192.0.2.1'] as $value) {
        expect($exception.$log)->not->toContain($value);
    }
})->with(['engineer_leads', 'engineer_lead_files']);

test('[U2-7] ファイルを置く所で思わぬ例外が起きても、トレースに名前が無い', function () {
    Storage::shouldReceive('disk')->andReturnUsing(fn () => throw new RuntimeException('ディスクの設定が無い'));

    [, $log] = TraceLog::capture(function (): void {
        try {
            RegistrationUploads::register(upload: RegistrationUploads::upload('Keirekisho.pdf'));
        } catch (RuntimeException $exception) {
            report($exception);
        }
    });
    expect($log)->toContain('ディスクの設定が無い')
        ->and($log)->not->toContain('Keirekisho');
});

test('[U2-7] 大きすぎるファイルを渡した誤りのトレースにも、名前が無い', function () {
    [, $log] = TraceLog::capture(function (): void {
        try {
            RegistrationUploads::upload('Keirekisho.pdf', WorkReportUploads::pdf(5 * 1024 * 1024 + 1));
        } catch (LogicException $exception) {
            // 道具（RegistrationUploads）の引数のトレースは見ない
            expect($exception->getTrace()[0]['class'] ?? '')->toBe(EngineerLeadUpload::class)
                ->and($exception->getTrace()[0]['args'][1] ?? null)->toBeInstanceOf(SensitiveParameterValue::class);
        }
    });
    expect($log)->not->toContain('Keirekisho');
});

test('[U2-7] 回数を数えられなければ、行もファイルも残らない', function () {
    Event::listen(WritingKey::class, function (): void {
        if (EngineerLeadFile::query()->exists()) {
            throw new RuntimeException('キャッシュに書けない');
        }
    });

    expect(fn () => RegistrationUploads::register())->toThrow(RuntimeException::class, 'キャッシュに書けない');
    expect(registrationFileCounts())->toBe([0, 0, 0]);
});

test('後始末で消せなければ、元の失敗を隠さずに、場所だけがログに残る', function () {
    $real = Storage::disk(EngineerLeadFile::DISK);
    $path = '';
    EngineerLeadFile::creating(function (EngineerLeadFile $file) use ($real, &$path): void {
        // 同じ場所をディレクトリにすると、ファイルとしては消せない（権限で止める形は、root で動く環境では効かない）
        $path = $file->path;
        $real->delete($path);
        $real->put("{$path}/x", '');
        throw new RuntimeException('保存できない');
    });
    $logs = registrationFileLogs();
    expect(fn () => RegistrationUploads::register())->toThrow(RuntimeException::class, '保存できない');

    expect(EngineerLead::query()->count())->toBe(0)
        ->and($path)->not->toBe('')
        ->and($logs->getArrayCopy())->toBe([['登録できなかった人のファイルを消せなかった', ['path' => $path]]]);
});

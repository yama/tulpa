<?php

use App\Enums\RegistrationRefusal;
use App\Exceptions\RegistrationRefusedException;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationUploads;
use Tests\Support\WorkReportUploads;

// ファイルを添えた登録のうち、本当に確定させないと確かめられないもの（ExecPlan 031 U2 の受け入れ条件の [U2] の3行目と8行目）。
// ほかの接続から確定した行が見え、COMMIT が本当に走るよう、RefreshDatabase を使わない（EngineerLeadForeignKeyTest と同じ）。
// 途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    RegistrationForm::config();
    Storage::fake(EngineerLeadFile::DISK);
});

afterEach(function () {
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

test('[U2-3] もう1つで上限に達するときに2つの登録が重なっても、片方だけが入り、合計は 1GB を超えず、断られたほうのファイルは残らない', function () {
    EngineerLeadFile::factory()->createOne(['size' => 1019 * 1024 * 1024]);
    $isStarted = false;
    DB::listen(function (QueryExecuted $query) use (&$isStarted): void {
        // 1つ目が、ファイルを置く前に合計を見た直後（まだ受けられる）に、別の接続の2つ目を、確定まで進める
        if (! $isStarted && $query->connectionName !== 'registration-file-other' && str_contains($query->sql, 'sum(`size`)')) {
            $isStarted = true;
            RegistrationUploads::otherConnection();
            DB::usingConnection('registration-file-other', fn () => RegistrationUploads::register('192.0.2.2', RegistrationUploads::upload('2つ目.pdf', WorkReportUploads::pdf(5 * 1024 * 1024))));
        }
    });

    $reason = null;
    try {
        RegistrationUploads::register('192.0.2.1', RegistrationUploads::upload('1つ目.pdf', WorkReportUploads::pdf(5 * 1024 * 1024)));
    } catch (RegistrationRefusedException $exception) {
        $reason = $exception->reason;
    }

    expect($isStarted)->toBeTrue()
        ->and($reason)->toBe(RegistrationRefusal::FileTotalLimit)
        ->and((int) EngineerLeadFile::query()->sum('size'))->toBe(1024 * 1024 * 1024)
        ->and(EngineerLead::query()->count())->toBe(2)
        ->and(EngineerLeadFile::query()->latest('id')->firstOrFail()->name)->toBe('2つ目.pdf')
        ->and(Storage::disk(EngineerLeadFile::DISK)->allFiles())->toBe([EngineerLeadFile::query()->latest('id')->value('path')]);
});

test('[U2-3] 1つ目がロックの中で合計を数えた直後に2つ目が来ても、順番が来ずに断られ、合計は 1GB を超えない', function () {
    EngineerLeadFile::factory()->createOne(['size' => 1019 * 1024 * 1024]);
    $sums = 0;
    $reason = null;
    DB::listen(function (QueryExecuted $query) use (&$sums, &$reason): void {
        if ($query->connectionName === 'registration-file-other' || ! str_contains($query->sql, 'sum(`size`)') || ++$sums !== 2) {
            return;
        }
        RegistrationUploads::otherConnection();
        try {
            DB::usingConnection('registration-file-other', fn () => RegistrationUploads::register('192.0.2.2'));
        } catch (RegistrationRefusedException $exception) {
            $reason = $exception->reason;
        }
    });
    RegistrationUploads::register('192.0.2.1', RegistrationUploads::upload('1つ目.pdf', WorkReportUploads::pdf(5 * 1024 * 1024)));

    expect($sums)->toBe(2)
        ->and($reason)->toBe(RegistrationRefusal::Busy)
        ->and((int) EngineerLeadFile::query()->sum('size'))->toBe(1024 * 1024 * 1024)
        ->and(Storage::disk(EngineerLeadFile::DISK)->allFiles())->toHaveCount(1);
});

test('[U2-8] 確定の所で失敗すると、操作は成功を返さず、ファイルは消さずに、場所だけがログに残る', function (bool $isCommitted) {
    // 確定の前で落ちたか、DB では確定した後に返事だけが届かなかったか。操作からは見分けられない
    Event::listen(TransactionCommitting::class, function () use ($isCommitted): void {
        if ($isCommitted) {
            DB::connection()->getPdo()->commit();
        }
        throw new RuntimeException('確定の返事が無い');
    });
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = [$log->message, $log->context];
    });

    expect(fn () => RegistrationUploads::register())->toThrow(RuntimeException::class, '確定の返事が無い');
    if (! $isCommitted) {
        // 確定できなかった接続が切れると、DB は変更を捨てる
        DB::connection()->getPdo()->rollBack();
    }

    $paths = Storage::disk(EngineerLeadFile::DISK)->allFiles();
    expect($paths)->toHaveCount(1)
        ->and($logs)->toBe([['登録の確定に失敗した。このファイルを指す行が無ければ、ファイルは消してよい', ['path' => $paths[0]]]])
        ->and(EngineerLeadFile::query()->pluck('path')->all())->toBe($isCommitted ? $paths : [])
        ->and(EngineerLead::query()->count())->toBe($isCommitted ? 1 : 0)
        ->and(RegistrationUploads::isLockFree())->toBeTrue();
})->with(['確定していない' => [false], '確定していた' => [true]]);

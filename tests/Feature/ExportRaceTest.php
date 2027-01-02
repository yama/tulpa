<?php

use App\Mail\FailureNoticeMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Support\ExportFiles;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeader;
use function Pest\Laravel\withSession;

// 書き出しの読み取りの途中で、別の接続が行を足したとき・DB が切れたとき（ExecPlan 042）。
// 別の接続から見えるよう、行を確定させるので、RefreshDatabase を使わない。最後に、表を作り直す目印を下ろす（DemoRaceTest と同じ）

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    travelTo(CarbonImmutable::parse(ExportFiles::NOW, 'Asia/Tokyo'));
});

afterEach(function () {
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

/** 稼働記録の1回目の読み取りの直後に、1回だけ $run を呼ぶ */
function exportInterrupt(Closure $run): void
{
    $isCalled = false;
    DB::listen(function (QueryExecuted $query) use (&$isCalled, $run): void {
        if (! $isCalled && $query->connectionName !== 'registration-file-other' && str_contains($query->sql, 'from `work_records` left join')) {
            $isCalled = true;
            $run();
        }
    });
}

test('[U1] 読み取りの途中で、別の接続が稼働記録を足して確定しても、その CSV には入らず、重複も抜けも無い', function (string $level) {
    ['owner' => $owner, 'contract' => $contract] = ExportFiles::example();
    ExportFiles::addWorkRecords($contract, 4999);
    DB::statement("set session transaction isolation level {$level}");
    $other = RegistrationUploads::otherConnection();
    exportInterrupt(function () use ($other, $contract): void {
        // 読み終えた所より後ろの行を、足し、変える。案件の名前も変える
        $other->table('work_records')->orderByDesc('id')->limit(1)->update(['start_time' => '05:05:00']);
        $other->table('work_records')->insert(['contract_id' => $contract->id, 'work_date' => '2027-02-11', 'start_time' => '22:22:00', 'end_time' => '23:23:00']);
        $other->table('projects')->update(['title' => '後から変えた案件']);
    });

    $rows = ExportFiles::rows($owner, 'work-records');

    expect($other->table('work_records')->count())->toBe(5001)
        ->and($rows)->toHaveCount(5000)
        ->and(array_values(array_unique(array_column($rows, '作業開始'))))->toBe(['09:00'])
        ->and(array_values(array_unique(array_column($rows, '案件名'))))->toBe(['案件A']);
    // 120日に、同じ数ずつ入れた。抜けも重複も無ければ、日付ごとの数が元のまま
    $expected = $other->table('work_records')->where('start_time', '!=', '22:22:00')->selectRaw('work_date, count(*) as total')->groupBy('work_date')->pluck('total', 'work_date')->all();
    expect(array_count_values(array_column($rows, '日付')))->toEqualCanonicalizing($expected);

    // もう一度取り出すと入る
    expect(ExportFiles::column($owner, 'work-records', '作業開始'))->toHaveCount(5001)->toContain('22:22');
})->with(['既定の分離レベル' => ['repeatable read'], '低い分離レベルが既定の DB' => ['read committed']]);

test('[U1] 読み取りの途中で DB が切れると 500 の画面になり、CSV は渡らない。知らせに、氏名・SQL・種類の名前が出ない', function () {
    ['owner' => $owner, 'contract' => $contract] = ExportFiles::example();
    ExportFiles::addWorkRecords($contract, 4999);
    config(['app.debug' => false, 'failure_notice.address' => null, 'logging.default' => 'null', 'cache.default' => 'array']);
    Cache::flush();
    Mail::fake();
    MailConfig::use('smtp');
    $messages = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$messages): void {
        $messages[] = $event->message;
    });
    $isCut = false;
    exportInterrupt(function () use (&$isCut): void {
        $id = DB::scalar('select connection_id()');
        RegistrationUploads::otherConnection()->statement('kill '.(is_numeric($id) ? (int) $id : throw new RuntimeException('接続の番号を読めない')));
        $isCut = true;
    });

    // メールを送れる本番の設定にしたので、CSRF の検査も働く
    withSession(['_token' => 'export']);
    withHeader('X-CSRF-TOKEN', 'export');
    $response = ExportFiles::request($owner, 'work-records');

    expect($isCut)->toBeTrue();
    $response->assertStatus(500)->assertSee('<title>サーバーのエラー</title>', false)->assertHeaderMissing('Content-Disposition')
        ->assertDontSee('契約の番号')->assertDontSee('山田 花子')->assertDontSee('案件A');
    expect($messages)->not->toBe([])->and($messages)->not->toContain('データを書き出した');

    $mail = Mail::sent(FailureNoticeMail::class)->sole();
    $text = $mail instanceof FailureNoticeMail ? $mail->render().$mail->subject : '';
    expect($text)->toContain('PDOException')->toContain('owner/exports/{type}');
    foreach (['山田', '高橋', 'hanako', 'takahashi', '案件A', 'select', 'work_records', 'work-records', '稼働記録'] as $hidden) {
        expect($text)->not->toContain($hidden);
    }
    expect(User::query()->count())->toBe(2);
});

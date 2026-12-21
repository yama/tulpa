<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\travelTo;

// アプリと DB 接続の時間帯（ExecPlan 011 U1）。「今日」（稼働中・開始前の修正の判定）は日本時間の日付
// （project-contract-lifecycle.md 4.3）。アプリは Asia/Tokyo、DB 接続の time_zone は +09:00 に揃える

uses(RefreshDatabase::class);

test('アプリの時間帯が Asia/Tokyo', function () {
    expect(config('app.timezone'))->toBe('Asia/Tokyo')
        ->and(date_default_timezone_get())->toBe('Asia/Tokyo');
});

test('既定の DB 接続のセッションの時間帯が +09:00', function () {
    expect(DB::scalar('select @@session.time_zone'))->toBe('+09:00');
});

test('日本時間の1月1日 0時30分（協定世界時では前の日の 15時30分）の今日が1月1日', function () {
    travelTo(CarbonImmutable::parse('2026-12-31 15:30:00', 'UTC'));

    expect(CarbonImmutable::today()->toDateString())->toBe('2027-01-01')
        ->and(CarbonImmutable::now()->format('Y-m-d H:i:s'))->toBe('2027-01-01 00:30:00');
});

test('日本時間の1月1日 0時30分に保存したユーザーの created_at が、読み直しても同じ日本時間の時刻', function () {
    $fixed = CarbonImmutable::parse('2027-01-01 00:30:00', 'Asia/Tokyo');
    travelTo($fixed);

    $user = User::factory()->owner()->createOne();

    $reloaded = User::query()->findOrFail($user->id);

    expect($reloaded->created_at)->not->toBeNull()
        ->and($reloaded->created_at?->format('Y-m-d H:i:s'))->toBe('2027-01-01 00:30:00')
        ->and($reloaded->created_at?->getTimestamp())->toBe($fixed->getTimestamp());

    // DB 側でも、格納した TIMESTAMP を日本時間の時刻として解釈している（接続の時間帯が UTC なら9時間ずれる）
    $epoch = DB::scalar('select unix_timestamp(created_at) from users where id = ?', [$user->id]);
    expect($epoch)->toBeNumeric();
    assert(is_numeric($epoch));
    expect((int) $epoch)->toBe($fixed->getTimestamp());
});

test('DB の CURRENT_TIMESTAMP が日本時間の時刻を返す', function () {
    // 2つの時刻を1つの問い合わせで取り、問い合わせの間の時間差でテストが揺れないようにする
    $row = (array) DB::selectOne('select current_timestamp as cur, utc_timestamp() as utc');
    $current = $row['cur'] ?? null;
    $utc = $row['utc'] ?? null;
    expect($current)->toBeString()
        ->and($utc)->toBeString();
    assert(is_string($current) && is_string($utc));

    $dbNow = CarbonImmutable::parse($current, 'Asia/Tokyo');
    $utcNow = CarbonImmutable::parse($utc, 'UTC');

    expect((int) $utcNow->diffInSeconds($dbNow, true))->toBeLessThanOrEqual(2);
});

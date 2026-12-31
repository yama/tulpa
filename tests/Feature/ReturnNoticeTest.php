<?php

use App\Actions\WorkReportRules;
use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\WorkReport;
use App\Services\Base64Url;
use App\Services\WebPushPrivateKey;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakePushServer;
use Tests\Support\PushDevices;
use Tests\Support\PushEndpoints;
use Tests\Support\PushReceiver;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withServerVariables;

// 稼働報告を差し戻すと、エンジニア本人の、受け取ると選んだ端末へ通知が送られること（ExecPlan 037 U4。access-control-and-roles.md「6.19」、
// open-questions.md「2.24」）。どのテストも、外へは通信しない。本物の通信で見るものは、この端末の中の偽の配信先（FakePushServer）へつなぐ。
// 端末の側の動きは tests/Browser/PushSettingJourneyTest.php

uses(RefreshDatabase::class);

const NOTICE_COMMENT = '5日の時間を確かめてください';

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-01 09:00:00', 'Asia/Tokyo'));
    noticeIn('production');
    PushDevices::configure();
});

/**
 * アプリの環境を変える。送信は同じサイトからとする（本番の環境では、CSRF の検査も働く）
 */
function noticeIn(string $environment): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.url' => 'https://tulpa.example.com', 'app.name' => '見本エージェント']);
    withServerVariables(['HTTP_SEC_FETCH_SITE' => 'same-origin']);
}

/**
 * 提出済みの、花子の1月の報告
 */
function noticeReport(WorkReportStatus $status = WorkReportStatus::Submitted): WorkReport
{
    $contract = Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => '株式会社みほん']))->state(['title' => '架空の在庫管理の案件']))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '山田 花子'])))
        ->createOne(['start_date' => '2027-01-01', 'end_date' => '2027-04-30']);

    return WorkReport::factory()->for($contract)->createOne(['status' => $status, 'target_month' => '2027-01-01', 'submitted_at' => '2027-02-01 08:00:00']);
}

function noticeHanako(WorkReport $report): User
{
    return $report->contract()->sole()->engineer()->sole()->user()->sole();
}

/**
 * 差し戻す人（クライアント担当者の鈴木 一郎か、エージェントかオーナー）
 */
function noticeActor(WorkReport $report, UserRole $role): User
{
    $user = User::factory()->createOne(['role' => $role, 'name' => '鈴木 一郎']);
    if ($role === UserRole::ClientContact) {
        ClientContact::factory()->for($report->contract()->sole()->project()->sole()->client()->sole())->for($user)->createOne();
    }

    return $user;
}

/**
 * 差し戻す
 *
 * @param  array<string, string>  $input
 * @return TestResponse<Response>
 */
function noticeReturn(WorkReport $report, ?User $actor = null, array $input = []): TestResponse
{
    $actor ??= noticeActor($report, UserRole::ClientContact);
    actingAs($actor);
    $route = $actor->role === UserRole::ClientContact ? 'client.work-reports.return' : 'agent.clients.work-reports.return';

    return post(route($route, $report, false), [
        'opened_report' => WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id)),
        'comment' => NOTICE_COMMENT,
        ...$input,
    ]);
}

/**
 * 差し戻した後に移る画面
 */
function noticeScreen(WorkReport $report, UserRole $role): string
{
    return $role === UserRole::ClientContact
        ? route('client.work-reports.show', $report)
        : route('agent.clients.contracts.work-reports.show', [$report->contract_id, '2027-01']);
}

/**
 * 花子の端末（配信先の末尾の名前）
 */
function noticeDevice(WorkReport $report, string $name): PushReceiver
{
    return PushReceiver::register(noticeHanako($report)->id, "https://fcm.googleapis.com/fcm/send/{$name}");
}

/**
 * 偽の応答を決め、送られた先の URL を集める
 *
 * @param  array<string, int>  $statuses  配信先の末尾の名前 => 状態の番号（無ければ 201）
 * @return ArrayObject<int, string>
 */
function noticeFake(array $statuses = [], ?Closure $during = null): ArrayObject
{
    /** @var ArrayObject<int, string> $sent */
    $sent = new ArrayObject;
    Http::fake(function (Request $request) use ($statuses, $during, $sent) {
        $sent->append($request->url());
        $during?->__invoke(basename($request->url()), $request);

        return Http::response('応答の本文 secret-body', $statuses[basename($request->url())] ?? 201);
    });

    return $sent;
}

/**
 * ログの、送れなかった記録（登録の id・種類・番号）
 *
 * @return list<array<mixed>>
 */
function noticeFailures(string $log): array
{
    preg_match_all('/差戻しの通知を送れなかった (\{.*\})/u', $log, $matches);

    return array_map(fn (string $json): array => (array) json_decode($json, true), $matches[1]);
}

/**
 * @return array{push_subscription_id: int, kind: string, status: int|null}
 */
function noticeFailure(PushReceiver $device, string $kind, ?int $status = null): array
{
    return ['push_subscription_id' => $device->subscription->id, 'kind' => $kind, 'status' => $status];
}

/**
 * @return list<int>
 */
function noticeLeft(): array
{
    return array_values(PushSubscription::query()->orderBy('id')->get(['id'])->map(fn (PushSubscription $row): int => $row->id)->all());
}

test('正常系の通し: 差し戻すと、花子の2つの端末へ1通ずつ送られ、次郎には送られない。再提出の後の差戻しでも、もう1通ずつ送られる', function (UserRole $role, WorkReportStatus $status) {
    $report = noticeReport($status);
    [$phone, $pc] = [noticeDevice($report, 'phone'), noticeDevice($report, 'pc')];
    PushReceiver::register(User::factory()->engineerRoleOnly()->createOne(['name' => '佐藤 次郎'])->id, 'https://fcm.googleapis.com/fcm/send/jiro');
    $actor = noticeActor($report, $role);
    $sent = noticeFake();
    $expected = [$phone->subscription->endpoint, $pc->subscription->endpoint];

    noticeReturn($report, $actor)->assertRedirect()->assertSessionHasNoErrors();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Returned)->and($sent->getArrayCopy())->toBe($expected);

    $report->forceFill(['status' => WorkReportStatus::Submitted])->save();
    noticeReturn($report, $actor)->assertSessionHasNoErrors();
    expect($sent->getArrayCopy())->toBe([...$expected, ...$expected])->and(noticeLeft())->toHaveCount(3);
})->with([
    'クライアント担当者' => [UserRole::ClientContact, WorkReportStatus::Submitted],
    'エージェントが確認済みを' => [UserRole::Agent, WorkReportStatus::Confirmed],
    'オーナーが確認済みを' => [UserRole::Owner, WorkReportStatus::Confirmed],
]);

test('送る中身は aes128gcm で暗号化され、解くと種類だけ。業務の中身は、中身にもヘッダーにも無い。TTL は1日で、同じ topic にまとめる', function () {
    $server = FakePushServer::start();
    try {
        $report = noticeReport();
        $phone = noticeDevice($report, 'phone');

        noticeReturn($report)->assertSessionHasNoErrors();

        $requests = $server->requests();
        expect($requests)->toHaveCount(1);
        $plain = $phone->decrypt($requests[0]['body'] ?? '');
        $head = $requests[0]['head'] ?? '';
        expect($plain)->toBe('{"type":"work_report_returned"}')
            ->and($head)->toContain("Content-Encoding: aes128gcm\r\n")->toContain("TTL: 86400\r\n")->toContain("Topic: work-report-returned\r\n")
            ->and(preg_match('/^Authorization: vapid t=[\w-]+\.([\w-]+)\.[\w-]+, k=([\w-]+)\r$/m', $head, $matches))->toBe(1)
            ->and($matches[2] ?? '')->toBe(config('web_push.public_key'));
        $claims = (array) json_decode((string) base64_decode(strtr($matches[1] ?? '', '-_', '+/')), true);
        expect($claims['aud'] ?? null)->toBe('https://fcm.googleapis.com')->and($claims['sub'] ?? null)->toBe('https://tulpa.example.com');
        PushDevices::assertHasNone($plain.$head.json_encode($claims, JSON_UNESCAPED_UNICODE), ['山田', '花子', 'みほん', '在庫', NOTICE_COMMENT, '2027', '01月', '1月', '鈴木', 'work-reports', '見本エージェント']);
        // 暗号化した本文にも、そのままの文は無い
        PushDevices::assertHasNone($requests[0]['body'] ?? '', ['work_report_returned']);
    } finally {
        $server->stop();
    }
});

test('差戻しが断られたときは、担当者の道でもエージェントの道でも、何も送られない', function (array $input, UserRole $role, WorkReportStatus $status, string $error) {
    /** @var array<string, string> $input */
    $report = noticeReport($status);
    noticeDevice($report, 'phone');
    $sent = noticeFake();

    noticeReturn($report, noticeActor($report, $role), $input)->assertSessionHasErrors($error);

    expect($report->refresh()->status)->toBe($status)->and($sent->count())->toBe(0);
})->with([
    // コントローラーの中で断られる（RULE_ERROR）
    '担当者の古い画面' => [['opened_report' => '999'], UserRole::ClientContact, WorkReportStatus::Submitted, WorkRecordDisplay::RULE_ERROR],
    'エージェントの古い画面' => [['opened_report' => '999'], UserRole::Agent, WorkReportStatus::Submitted, WorkRecordDisplay::RULE_ERROR],
    'エージェントが確認済みを、古い画面で' => [['opened_report' => '999'], UserRole::Agent, WorkReportStatus::Confirmed, WorkRecordDisplay::RULE_ERROR],
    'オーナーが確認済みを、古い画面で' => [['opened_report' => '999'], UserRole::Owner, WorkReportStatus::Confirmed, WorkRecordDisplay::RULE_ERROR],
    '担当者が確認済みを' => [[], UserRole::ClientContact, WorkReportStatus::Confirmed, WorkRecordDisplay::RULE_ERROR],
    'エージェントが差戻し済みを' => [[], UserRole::Agent, WorkReportStatus::Returned, WorkRecordDisplay::RULE_ERROR],
    // コントローラーの前の、入力の検査で断られる
    '担当者の空のコメント' => [['comment' => ''], UserRole::ClientContact, WorkReportStatus::Submitted, 'comment'],
    'エージェントの空のコメント' => [['comment' => ''], UserRole::Agent, WorkReportStatus::Submitted, 'comment'],
    '担当者の空白だけのコメント' => [['comment' => '　 '], UserRole::ClientContact, WorkReportStatus::Submitted, 'comment'],
    'エージェントの空白だけのコメント' => [['comment' => '　 '], UserRole::Agent, WorkReportStatus::Submitted, 'comment'],
]);

test('差し戻す権限の無い人が送っても、何も送られない', function (Closure $actor, int $status) {
    /** @var Closure(): User $actor */
    $report = noticeReport();
    noticeDevice($report, 'phone');
    $sent = noticeFake();

    $response = noticeReturn($report, $actor());

    expect($response->status())->toBe($status)->and($report->refresh()->status)->toBe(WorkReportStatus::Submitted)->and($sent->count())->toBe(0);
})->with([
    'エージェントの道へ、エンジニア' => [fn () => User::factory()->engineerRoleOnly()->createOne(), 403],
    '担当者の道へ、別の会社の担当者' => [fn () => noticeActor(noticeReport(), UserRole::ClientContact), 404],
]);

test('鍵が無いときは登録を読まずに、登録が0件のときは送らずに、差戻しは今と同じに済む', function (bool $hasKeys, UserRole $role) {
    $report = noticeReport();
    $actor = noticeActor($report, $role);
    if (! $hasKeys) {
        noticeDevice($report, 'phone');
        config(['web_push.public_key' => null]);
    }
    $sent = noticeFake();
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report, $actor));

    $response->assertRedirect(noticeScreen($report, $role))->assertSessionHas('notice', '2027年1月の稼働報告を差し戻しました');
    expect($sent->count())->toBe(0)->and(trim($log))->toBe('')->and($report->refresh()->status)->toBe(WorkReportStatus::Returned)
        ->and(str_contains(implode("\n", $sql), 'push_subscriptions'))->toBe($hasKeys);
})->with(['鍵なし' => false, '登録なし' => true])->with(['担当者' => UserRole::ClientContact, 'エージェント' => UserRole::Agent]);

test('通信している間、差戻しは確定済みで、トランザクションは開いておらず、応答はもうできている', function (UserRole $role) {
    $report = noticeReport();
    noticeDevice($report, 'phone');
    $actor = noticeActor($report, $role);
    $outer = DB::transactionLevel();
    $seen = [];
    $isHandled = false;
    Event::listen(RequestHandled::class, function () use (&$isHandled): void {
        $isHandled = true;
    });
    noticeFake(during: function () use (&$seen, &$isHandled, $report): void {
        $seen[] = [DB::transactionLevel(), WorkReport::query()->findOrFail($report->id)->status, $isHandled];
    });

    noticeReturn($report, $actor);

    expect($seen)->toBe([[$outer, WorkReportStatus::Returned, true]]);
})->with([UserRole::ClientContact, UserRole::Agent]);

test('404 と 410 なら、その登録だけが消え、ほかの失敗では残る。どの場合も、応答は同じで、ほかの端末へは送り、送り直さない', function (int $status, ?string $kind, bool $isRemoved) {
    $report = noticeReport();
    [$phone, $pc] = [noticeDevice($report, 'phone'), noticeDevice($report, 'pc')];
    $sent = noticeFake(['phone' => $status]);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report));

    $response->assertRedirect(route('client.work-reports.show', $report))->assertSessionHas('notice', '2027年1月の稼働報告を差し戻しました');
    expect($sent->getArrayCopy())->toBe([$phone->subscription->endpoint, $pc->subscription->endpoint])
        ->and(noticeLeft())->toBe($isRemoved ? [$pc->subscription->id] : [$phone->subscription->id, $pc->subscription->id])
        ->and(noticeFailures($log))->toBe($kind === null ? [] : [noticeFailure($phone, $kind, $status)]);
})->with([
    [201, null, false], [404, 'Gone', true], [410, 'Gone', true],
    [400, 'Refused', false], [401, 'Refused', false], [403, 'Refused', false], [413, 'Refused', false], [429, 'Refused', false], [500, 'Failed', false],
]);

test('つながらない・途中で例外が起きる端末があっても、応答は同じで、ほかの端末へは送り、登録は残る', function (Closure $break, string $kind, UserRole $role) {
    $report = noticeReport();
    $actor = noticeActor($report, $role);
    [$phone, $pc] = [noticeDevice($report, 'phone'), noticeDevice($report, 'pc')];
    $sent = noticeFake(during: function (string $name) use ($break, $phone): void {
        if ($name === 'phone') {
            $break($phone);
        }
    });
    if ($kind === 'Error') {
        // 曲線の上に無い点。暗号化で落ちる
        $phone->subscription->forceFill(['p256dh' => Base64Url::encode("\x04".str_repeat('a', 64))])->save();
    }

    [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report, $actor));

    $response->assertSessionHasNoErrors()->assertRedirect(noticeScreen($report, $role));
    expect($sent->getArrayCopy())->toContain($pc->subscription->endpoint)
        ->and(noticeLeft())->toHaveCount(2)
        ->and(noticeFailures($log))->toBe([noticeFailure($phone, $kind)]);
})->with([
    'つながらない' => [fn () => throw new ConnectException('つながらない secret-url', new GuzzleHttp\Psr7\Request('POST', 'https://fcm.googleapis.com/secret-url')), 'Undelivered'],
    '中身を作れない' => [fn () => null, 'Error'],
])->with(['担当者' => UserRole::ClientContact, 'エージェント' => UserRole::Agent]);

test('偽の配信先が受けた要求の URL が、DB の値と完全に同じ', function (string $endpoint) {
    $server = FakePushServer::start();
    try {
        $report = noticeReport();
        PushReceiver::register(noticeHanako($report)->id, $endpoint);

        [, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report));

        expect(noticeFailures($log))->toBe([])
            ->and(array_column($server->requests(), 'url'))->toBe([$endpoint])
            ->and(PushSubscription::query()->sole()->endpoint)->toBe($endpoint);
    } finally {
        $server->stop();
    }
})->with([
    'https://fcm.googleapis.com/fcm/send/dGVzdA:APA91b-_x=',
    'https://web.push.apple.com/QGuQ/a?b=c&d=%2F',
    '記号' => "https://web.push.apple.com/Q%2F%2f%7e-_~!$&'()*+,;=:@//x?a=b/c?d&e=%41+f",
    'https://fcm.googleapis.com/',
    'https://fcm.googleapis.com//evil.example/x',
    '2048文字' => str_pad('https://web.push.apple.com/', 2048, 'aB-_'),
]);

test('配信先が別の URL への転送を返しても、追わずに失敗として扱い、登録は残る', function (int $status, string $location) {
    $server = FakePushServer::start();
    try {
        $server->reply($status, 'secret-body', $location);
        $report = noticeReport();
        $phone = noticeDevice($report, 'phone');

        [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report));

        $response->assertSessionHasNoErrors();
        expect(array_column($server->requests(), 'url'))->toBe([$phone->subscription->endpoint])
            ->and(noticeFailures($log))->toBe([noticeFailure($phone, 'Redirected', $status)])
            ->and(noticeLeft())->toHaveCount(1);
        PushDevices::assertHasNone($log, ['127.0.0.1', 'secret-body', 'moved']);
    } finally {
        $server->stop();
    }
})->with([[302, 'http://127.0.0.1/moved'], [307, 'https://fcm.googleapis.com/moved'], [308, 'https://fcm.googleapis.com/moved']]);

test('DB の配信先が許していない URL に変わっていたら、通信せずに登録を消し、ログに残す。ほかの端末へは送る', function (string $endpoint) {
    $report = noticeReport();
    [$phone, $pc] = [noticeDevice($report, 'phone'), noticeDevice($report, 'pc')];
    DB::table('push_subscriptions')->where('id', $phone->subscription->id)->update(['endpoint' => $endpoint]);
    $sent = noticeFake();

    [, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report));

    expect($sent->getArrayCopy())->toBe([$pc->subscription->endpoint])
        ->and(noticeLeft())->toBe([$pc->subscription->id])
        ->and(noticeFailures($log))->toBe([noticeFailure($phone, 'NotAllowed')]);
    PushDevices::assertHasNone($log, ['secret', 'http']);
})->with(fn (): array => array_map(fn (array $case): string => $case[0], array_diff_key(PushEndpoints::refused(), ['2049文字' => true])));

test('応答しない配信先は1台5秒で諦め、始めて10秒を過ぎたら残りへは送り始めない。5台とも応答しなくても、15秒以内に終わる', function () {
    $server = FakePushServer::start();
    try {
        $server->reply(0);
        $report = noticeReport();
        $devices = array_map(fn (int $number): PushReceiver => noticeDevice($report, (string) $number), range(1, 5));
        $actor = noticeActor($report, UserRole::ClientContact);
        $startedAt = hrtime(true);

        [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report, $actor));

        $seconds = (hrtime(true) - $startedAt) / 1e9;
        $response->assertSessionHasNoErrors();
        expect($seconds)->toBeGreaterThan(9.9)->toBeLessThan(15)
            ->and(array_column($server->requests(), 'url'))->toBe([$devices[0]->subscription->endpoint, $devices[1]->subscription->endpoint])
            ->and(noticeFailures($log))->toBe([
                noticeFailure($devices[0], 'Undelivered'), noticeFailure($devices[1], 'Undelivered'),
                noticeFailure($devices[2], 'OutOfTime'), noticeFailure($devices[3], 'OutOfTime'), noticeFailure($devices[4], 'OutOfTime'),
            ])
            ->and(noticeLeft())->toHaveCount(5);
    } finally {
        $server->stop();
    }
});

test('つながらない配信先は、2秒で諦める', function () {
    // 受け付けない待ち受け。暗号化の始まりを待つ
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    FakePushServer::redirectAllTo((int) parse_url('tcp://'.stream_socket_get_name($listener ?: throw new RuntimeException('待ち受けられない'), false), PHP_URL_PORT));
    $report = noticeReport();
    $phone = noticeDevice($report, 'phone');
    $actor = noticeActor($report, UserRole::ClientContact);
    $startedAt = hrtime(true);

    [, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report, $actor));

    expect((hrtime(true) - $startedAt) / 1e9)->toBeGreaterThan(1.9)->toBeLessThan(4.5)
        ->and(noticeFailures($log))->toBe([noticeFailure($phone, 'Undelivered')]);
    fclose($listener);
});

test('証明書を確かめられない配信先へは、中身を送らない', function () {
    $server = FakePushServer::start();
    try {
        $server->distrust();
        $report = noticeReport();
        $phone = noticeDevice($report, 'phone');

        [, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report));

        expect($server->requests())->toBe([])->and(noticeFailures($log))->toBe([noticeFailure($phone, 'Undelivered')]);
    } finally {
        $server->stop();
    }
});

test('偽の配信先は、1バイトも送られなかった接続を数えず、途中まで送られた要求は残す', function (int $method) {
    $server = FakePushServer::start();
    try {
        // 順に受けるので、最後の要求が残っていれば、前の接続は処理が済んでいる
        foreach (['', 'P', "POST /a HTTP/1.1\r\nHost: x\r\n", '', "POST /b HTTP/1.1\r\nHost: x\r\nContent-Length: 9\r\n\r\nabc"] as $bytes) {
            $server->sendRaw($bytes, $method);
        }
        for ($tries = 0; count($server->requests()) < 3 && $tries < 500; $tries++) {
            usleep(10_000);
        }

        expect(array_map(fn (array $request): array => [$request['head'], $request['body']], $server->requests()))->toBe([
            ['P', ''], ["POST /a HTTP/1.1\r\nHost: x\r\n", ''], ["POST /b HTTP/1.1\r\nHost: x\r\nContent-Length: 9\r\n\r\n", 'abc'],
        ]);
    } finally {
        $server->stop();
    }
})->with(['TLS 1.2' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT, 'TLS 1.3' => STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT]);

test('送っている間に、次の端末の登録が消えた・持ち主が替わった・持ち主がエンジニアでなくなったら、そこへは送らない', function (Closure $change) {
    $report = noticeReport();
    [$phone, $pc] = [noticeDevice($report, 'phone'), noticeDevice($report, 'pc')];
    $sent = noticeFake(during: fn () => $change($pc->subscription));

    [, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report));

    expect($sent->getArrayCopy())->toBe([$phone->subscription->endpoint])->and(trim($log))->toBe('');
})->with([
    '登録が消えた' => [fn (PushSubscription $row) => PushSubscription::query()->whereKey($row->id)->delete()],
    '持ち主が替わった' => [fn (PushSubscription $row) => PushSubscription::query()->whereKey($row->id)->update(['user_id' => User::factory()->engineerRoleOnly()->createOne()->id])],
    'エージェントになった' => [fn (PushSubscription $row) => User::query()->whereKey($row->user_id)->update(['role' => UserRole::Agent])],
    '無効のエージェントになった' => [fn (PushSubscription $row) => User::query()->whereKey($row->user_id)->update(['role' => UserRole::Agent, 'is_active' => false])],
]);

test('配信先が「もう無い」と返す間に、その登録の持ち主が替わっていたら、消さない', function () {
    $report = noticeReport();
    $phone = noticeDevice($report, 'phone');
    $jiro = User::factory()->engineerRoleOnly()->createOne(['name' => '佐藤 次郎']);
    noticeFake(['phone' => 410], fn () => PushSubscription::query()->whereKey($phone->subscription->id)->update(['user_id' => $jiro->id]));

    noticeReturn($report);

    expect(PushSubscription::query()->sole()->user_id)->toBe($jiro->id);
});

test('鍵を作り直した後は、前の鍵の登録へは送らずに消す。「プロフィール」では受け取っていないと出て、もう一度登録すると、新しい鍵で届く', function () {
    $report = noticeReport();
    $hanako = noticeHanako($report);
    actingAs($hanako);
    $token = PushDevices::token(PushDevices::register(PushDevices::input('https://fcm.googleapis.com/fcm/send/phone')));
    $id = PushSubscription::query()->sole()->id;
    PushDevices::configure();
    $sent = noticeFake();

    [, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report));

    expect($sent->count())->toBe(0)->and(noticeLeft())->toBe([])
        ->and(noticeFailures($log))->toBe([['push_subscription_id' => $id, 'kind' => 'OldKey', 'status' => null]]);
    actingAs($hanako);
    PushDevices::profile($token)->assertDontSee('この端末で受け取るのをやめる');
    // 画面と同じ道で登録し直す。端末の鍵は、送れる本物の形にする
    $again = PushReceiver::make($hanako->id, 'https://fcm.googleapis.com/fcm/send/again');
    PushDevices::register([...PushDevices::input($again->subscription->endpoint), ...$again->browserKeys()], $token)->assertStatus(201);
    $report->refresh()->forceFill(['status' => WorkReportStatus::Submitted])->save();
    noticeReturn($report);
    expect($sent->getArrayCopy())->toBe([$again->subscription->endpoint])->and(noticeLeft())->toHaveCount(1);
});

test('ログ・例外の文・トレースに残るのは、登録の id・種類・番号だけ', function (Closure $reply) {
    $server = FakePushServer::start();
    try {
        $reply($server);
        $report = noticeReport();
        $phone = noticeDevice($report, 'secret-phone');
        $bad = noticeDevice($report, 'secret-bad');
        $bad->subscription->forceFill(['p256dh' => Base64Url::encode("\x04".str_repeat('a', 64))])->save();
        $private = config('web_push.private_key');
        $value = $private instanceof WebPushPrivateKey ? $private->reveal() : null;

        [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report));

        $response->assertSessionHasNoErrors();
        expect(noticeFailures($log))->toHaveCount(2)
            ->and(substr_count(trim($log), "\n"))->toBe(1)
            ->and(array_unique(array_map(fn (array $row): string => implode(',', array_keys($row)), noticeFailures($log))))->toBe(['push_subscription_id,kind,status']);
        foreach ([$phone->subscription, $bad->subscription] as $row) {
            PushDevices::assertHasNone($log, [$row->endpoint, substr($row->p256dh, 0, 12), substr($row->auth, 0, 12)]);
        }
        PushDevices::assertHasNone($log, ['secret', 'https://', 'fcm.goo', substr(is_string($value) ? $value : throw new RuntimeException('鍵が無い'), 0, 12), '花子', '鈴木', 'みほん', NOTICE_COMMENT, '#0']);
    } finally {
        $server->stop();
    }
})->with([
    '断る' => [fn (FakePushServer $server) => $server->reply(403, 'secret-body')],
    '壊れた証明書' => [fn (FakePushServer $server) => $server->distrust()],
]);

test('登録を読む DB の処理が失敗しても、差戻しは成功のままで、ログに値が残らない', function () {
    $report = noticeReport();
    noticeDevice($report, 'secret');
    $actor = noticeActor($report, UserRole::ClientContact);
    $sent = noticeFake();
    DB::beforeExecuting(function (string $sql, array $bindings): void {
        if (str_starts_with($sql, 'select `id` from `push_subscriptions`')) {
            throw new QueryException('mysql', $sql, $bindings, new PDOException('読めない secret'));
        }
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report, $actor));

    $response->assertRedirect(route('client.work-reports.show', $report))->assertSessionHasNoErrors();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Returned)->and($sent->count())->toBe(0)
        ->and($log)->toContain('差戻しの通知を送る処理が途中で止まった');
    PushDevices::assertHasNone($log, ['secret', 'push_subscriptions` where', '#0']);
});

test('本番以外では、鍵が正しくても通信が起きず、送らなかったことだけがログに残る', function (string $environment, UserRole $role) {
    noticeIn($environment);
    $report = noticeReport();
    $actor = noticeActor($report, $role);
    noticeDevice($report, 'phone');
    $sent = noticeFake();

    [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeReturn($report, $actor));

    $response->assertSessionHasNoErrors();
    expect($sent->count())->toBe(0)->and(noticeLeft())->toHaveCount(1)
        ->and(preg_match('/\A\[[^\]]+\] '.$environment.'\.INFO: 本番の環境でないので、差戻しの通知を送らなかった *\z/u', trim($log)))->toBe(1);
})->with(['local', 'staging', 'testing', 'Production'])->with(['担当者' => UserRole::ClientContact, 'エージェント' => UserRole::Agent]);

test('偽の応答を決めていない HTTP は、どのテストでも、外へ送られずに例外になる', function () {
    expect(fn () => Http::get('https://example.com/'))->toThrow(StrayRequestException::class);
});

test('テストの中の本物の通信は、つなぐ先が差し替わっていなければ、始まる前に止まる', function () {
    $server = FakePushServer::start();
    try {
        // 設定を丸ごと置き換えると、差し替えも消える
        Http::globalOptions(['verify' => true]);

        expect(fn () => Http::get('https://localhost:1/'))->toThrow(RuntimeException::class, 'つなぐ先が、偽の配信先に差し替わっていない');
    } finally {
        $server->stop();
    }
});

test('差し戻した人の画面は、相手が受け取る設定か、送れたかによらず同じで、通知のことは出ない', function (UserRole $role) {
    $screens = [];
    foreach ([null, 201, 410, 500] as $status) {
        $report = noticeReport();
        if ($status !== null) {
            noticeDevice($report, 'phone');
        }
        Http::swap(new HttpFactory);
        noticeFake(['phone' => $status ?? 201]);
        $location = noticeReturn($report, noticeActor($report, $role))->headers->get('Location');
        $html = (string) get((string) $location)->assertOk()->assertSee('差し戻しました')->assertDontSee('通知')->getContent();
        preg_match('/<main.*<\/main>/s', $html, $main);
        // 行ごとに違う番号と、フォームの印は比べない
        $screens[] = preg_replace(['/(work-reports|contracts|clients|projects|engineers)\/\d+/', '/value="\w+"/'], '', $main[0] ?? throw new RuntimeException('本文が無い'));
        PushSubscription::query()->delete();
    }
    expect(array_unique($screens))->toHaveCount(1);
})->with([UserRole::ClientContact, UserRole::Agent]);

<?php

use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\FakePushBrowser;
use Tests\Support\FakePushServer;
use Tests\Support\NarrowJourney;
use Tests\Support\PushDevices;
use Tests\Support\PushReceiver;

use function Pest\Laravel\travelTo;

// 花子が差戻しの通知を受け取ると選び、別のブラウザの鈴木が差し戻し、花子が報告を開き、受け取るのをやめ、もう一度選んでログアウトするまでを、狭い画面で通す
// （ExecPlan 037 U5。access-control-and-roles.md「6.19」）。ブラウザの API は偽物（FakePushBrowser）で、送る先は、この端末の中の偽の配信先
// （FakePushServer。差し替えが効いていなければ、通信の前に止まる）。場合分けは PushSettingJourneyTest と tests/Feature/ReturnNoticeTest.php

uses(RefreshDatabase::class);

const NOTICE_JOURNEY_ENDPOINT = 'https://fcm.googleapis.com/fcm/send/hanako-phone';
const NOTICE_JOURNEY_COMMENT = '5日の時間を確かめてください';
const NOTICE_JOURNEY_REGISTERED = ['requestPermission', 'register /push-worker.js /', 'subscribe'];

/**
 * 提出済みの、花子の1月の報告（記録があるので、差し戻されるとホームに出る）。来年にするのは、今より前の日だと、ログインのクッキーをブラウザが捨てるため
 */
function startNoticeJourney(): WorkReport
{
    $year = CarbonImmutable::now('Asia/Tokyo')->year + 1;
    travelTo(CarbonImmutable::create($year, 2, 1, 9, 0, 0, 'Asia/Tokyo'));
    $client = Client::factory()->createOne(['name' => '株式会社みほん']);
    ClientContact::factory()->for($client)->for(User::factory()->state(['role' => UserRole::ClientContact, 'name' => '鈴木 一郎', 'email' => 'suzuki@example.com']))->createOne();
    $contract = Contract::factory()
        ->for(Project::factory()->for($client)->state(['title' => '架空の在庫管理の案件']))
        ->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '山田 花子', 'email' => 'hanako@example.com'])))
        ->createOne(['start_date' => "{$year}-01-01", 'end_date' => "{$year}-04-30"]);
    WorkRecord::factory()->for($contract)->createOne(['work_date' => "{$year}-01-05"]);

    return WorkReport::factory()->for($contract)->createOne(['status' => WorkReportStatus::Submitted, 'target_month' => "{$year}-01-01", 'submitted_at' => "{$year}-02-01 08:00:00"]);
}

function loginOnNoticeJourney(PendingAwaitablePage $page, string $email, string $path, string $heading): void
{
    BrowserActions::enter($page, ['email' => $email, 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    NarrowJourney::assertScreen($page, $path, $heading);
}

/**
 * 「プロフィール」で「この端末で受け取る」を押し、受け取っていると出るまで
 */
function receiveOnNoticeJourney(PendingAwaitablePage $page): void
{
    $page->assertSee('この端末では、受け取っていません。');
    NarrowJourney::press($page, 'この端末で受け取る', tabs: true);
    $page->assertSee('この端末で、差戻しの通知を受け取るようにしました。')->assertSee('この端末で、受け取っています。');
    NarrowJourney::assertScreen($page, '/engineer/profile', 'プロフィール');
    expect(PushSubscription::query()->sole()->endpoint)->toBe(NOTICE_JOURNEY_ENDPOINT);
}

test('受け取ると選ぶと、差戻しで1通届き、ホームから報告を開ける。やめて、もう一度選んでからログアウトすると、登録は0件になる', function (bool $dark) {
    $report = startNoticeJourney();
    [$year, $month] = [$report->target_month->year, "{$report->target_month->year}年1月"];
    PushDevices::configure();
    config(['app.name' => '見本エージェント']);
    $phone = PushReceiver::make($report->contract()->sole()->engineer()->sole()->user_id, NOTICE_JOURNEY_ENDPOINT);
    FakePushBrowser::install(['endpoint' => NOTICE_JOURNEY_ENDPOINT, 'keys' => $phone->browserKeys()]);
    $server = FakePushServer::start();
    try {
        $hanako = NarrowJourney::open('/login', $dark);
        $suzuki = NarrowJourney::open('/login', $dark);
        // 本番のときだけ送る。Pest は画面を開くたびに APP_URL を自分のサーバーに変えるので、開き終えてから本番の値にする
        app()->detectEnvironment(fn (): string => 'production');
        config(['app.url' => 'https://tulpa.example.com']);

        // 花子が受け取ると選ぶ
        loginOnNoticeJourney($hanako, 'hanako@example.com', '/engineer', 'ホーム');
        $hanako->assertDontSee('差し戻された稼働報告');
        BrowserActions::press($hanako, 'nav:visible :text-is("プロフィール")');
        NarrowJourney::assertScreen($hanako, '/engineer/profile', 'プロフィール');
        $hanako->assertDontSee('この環境では');
        receiveOnNoticeJourney($hanako);
        expect($server->requests())->toBe([]);

        // 鈴木が差し戻す。花子の端末へ、種類だけの1通が送られる
        loginOnNoticeJourney($suzuki, 'suzuki@example.com', '/client', '稼働報告');
        BrowserActions::press($suzuki, "main a:text-is(\"{$month}\")");
        NarrowJourney::assertScreen($suzuki, "/client/work-reports/{$report->id}", "{$month}の稼働報告");
        BrowserActions::enter($suzuki, ['comment' => NOTICE_JOURNEY_COMMENT]);
        NarrowJourney::press($suzuki, '差し戻す', tabs: false);
        $suzuki->assertSee("{$month}の稼働報告を差し戻しました")->assertDontSee('通知');
        NarrowJourney::assertScreen($suzuki, "/client/work-reports/{$report->id}", "{$month}の稼働報告");
        $requests = $server->requests();
        expect(array_column($requests, 'url'))->toBe([NOTICE_JOURNEY_ENDPOINT])
            ->and($phone->decrypt($requests[0]['body'] ?? ''))->toBe('{"type":"work_report_returned"}');

        // 花子がホームから報告を開く
        BrowserActions::press($hanako, 'nav:visible :text-is("ホーム")');
        NarrowJourney::assertScreen($hanako, '/engineer', 'ホーム');
        $hanako->assertSee('差し戻された稼働報告');
        NarrowJourney::press($hanako, "{$month}の稼働報告", tabs: true, element: 'a');
        NarrowJourney::assertScreen($hanako, "/engineer/contracts/{$report->contract_id}/work-reports/{$year}-01", "{$month}の稼働報告");
        $hanako->assertSee(NOTICE_JOURNEY_COMMENT);

        // 受け取るのをやめ、もう一度選んでから、ログアウトする
        BrowserActions::press($hanako, 'nav:visible :text-is("プロフィール")');
        NarrowJourney::assertScreen($hanako, '/engineer/profile', 'プロフィール');
        NarrowJourney::press($hanako, 'この端末で受け取るのをやめる', tabs: true);
        $hanako->assertSee('この端末で、差戻しの通知を受け取るのをやめました。');
        NarrowJourney::assertScreen($hanako, '/engineer/profile', 'プロフィール');
        expect(PushSubscription::query()->count())->toBe(0);
        receiveOnNoticeJourney($hanako);
        BrowserActions::press($hanako, 'header button:text-is("ログアウト")');
        NarrowJourney::assertScreen($hanako, '/login', '見本エージェント');
        FakePushBrowser::assertCalled($hanako, [...NOTICE_JOURNEY_REGISTERED, 'unsubscribe', ...NOTICE_JOURNEY_REGISTERED, 'unsubscribe']);
        expect(PushSubscription::query()->count())->toBe(0)->and($server->requests())->toHaveCount(1);
    } finally {
        $server->stop();
    }
})->with(['明るい表示' => false, '暗い表示' => true]);

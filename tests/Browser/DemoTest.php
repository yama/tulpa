<?php

use App\Http\Controllers\Owner\DemoController;
use App\Models\Client;
use App\Models\User;
use App\Models\WorkReportFile;
use App\Services\Demo\DemoSample;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BottomTabs;
use Tests\Support\BrowserActions;
use Tests\Support\DemoData;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

// デモを始めて、件数を見て、リセットするまでを、本物のブラウザで通す（ExecPlan 040 U1）。中身の文と、消さない守りは tests/Feature/DemoModeTest.php

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
    Storage::fake(WorkReportFile::DISK);
});

/** 帯が、画面のいちばん上に、幅いっぱいに見えているか */
const DEMO_BANNER_AT_TOP = '(({ top, left, width, height }) => top === 0 && left === 0 && width === document.documentElement.clientWidth && height > 0)(document.querySelector("aside[aria-label]").getBoundingClientRect())';

test('[U1-1] オーナーが「はじめに」からデモを始め、件数を確かめて、リセットする', function (int $width) {
    DemoData::owner();

    $page = visit('/login');
    $page->resize($width, 800);
    BrowserActions::enter($page, ['email' => 'owner@tulpa.test', 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    $page->assertPathIs('/agent')->assertSee('はじめに')->assertScript('document.querySelectorAll("aside").length', 0);
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    BrowserActions::press($page, 'デモを始める');
    $page->assertPathIs('/owner/demo')->assertSee(DemoController::STARTED)
        ->assertScript(DEMO_BANNER_AT_TOP)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    // 印を付けずに送ると、消えずに、付けるよう出る
    BrowserActions::press($page, 'デモをリセットする');
    $page->assertSee('消えることを確かめて、印を付けてください。');
    Readability::assertClean($page);
    expect(Client::query()->count())->toBe(18);

    $page->check('confirmed');
    BrowserActions::press($page, 'デモをリセットする');
    $page->assertPathIs('/agent')->assertSee(DemoController::RESET)->assertSee('はじめに')->assertScript('document.querySelectorAll("aside").length', 0);
    PageSmoke::assertClean($page);
    expect(Client::query()->count() + User::query()->count())->toBe(1);
})->with(['狭い画面' => [375], '広い画面' => [1280]]);

test('[U1-10] 帯は、4つのロールの入口とログインの画面で、いちばん上に読める色で出て、下部のタブを隠さない', function (string $kind, string $path, int $width) {
    $owner = DemoData::start();
    if ($kind !== '') {
        actingAs($kind === 'owner' ? $owner : User::query()->where('email', DemoSample::email($kind, 1))->sole());
    }

    $page = visit($path);
    $page->resize($width, 800)->assertSee('ここに入れたものは、リセットですべて消えます。')
        ->assertScript(DEMO_BANNER_AT_TOP)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth')
        ->assertScript('[...document.querySelectorAll(".dock")].filter((tabs) => tabs.offsetParent !== null).every((tabs) => '.BottomTabs::IS_AT_BOTTOM.'(tabs.getBoundingClientRect()))');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
})->with([['owner', '/agent'], ['agent', '/agent'], ['engineer', '/engineer'], ['client', '/client'], ['', '/login']])->with(['狭い画面' => [375], '広い画面' => [1280]]);

<?php

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\WorkRecord;
use App\Services\JapaneseHolidays;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentClientSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\seed;
use function Pest\Laravel\travelTo;

// 開発用のエンジニアが、本物のブラウザの狭い画面で、「稼働」と年間カレンダーを行き来する（ExecPlan 019 U3。
// work-record-and-report-design.md「6.3」）。規則の細かい場合分けは AnnualCalendarScreenTest と WorkRecordMonthHolidayTest。
// 今日は来年の2月15日に固定する（今より前にすると、ログインのクッキーの期限が過ぎてブラウザが捨てる）。祝日は、その年だけを収録した
// 一覧に差し替えるので、同梱の一覧の最後の年によらない。画面を開く前に BrowserMemory::forget() で前の通信のログイン状態を捨てる

uses(RefreshDatabase::class);

/**
 * $year 年の元日と成人の日（1月の第2月曜日）だけを収録した一覧に差し替える
 */
function useHolidaysOnCalendarJourney(int $year, CarbonImmutable $comingOfAge): void
{
    $path = (string) tempnam(sys_get_temp_dir(), 'holidays');
    try {
        file_put_contents($path, "国民の祝日・休日月日,国民の祝日・休日名称\n{$year}/1/1,元日\n{$comingOfAge->format('Y/n/j')},成人の日\n");
        app()->instance(JapaneseHolidays::class, new JapaneseHolidays($path));
    } finally {
        unlink($path);
    }
}

/**
 * 着いた画面を、パスと問い合わせ・h1・h2 で確かめ（どれも満たすまで待つ）、横にはみ出さず、JavaScript のエラーが無く、読みやすいことを見る
 */
function assertCalendarJourneyScreen(PendingAwaitablePage $page, string $url, string $heading, ?string $section = null): void
{
    $page->assertScript('location.pathname + location.search', $url)
        ->assertScript('document.querySelector("h1")?.textContent.trim()', $heading);
    if ($section !== null) {
        $page->assertScript('[...document.querySelectorAll("h2")].map((h2) => h2.textContent.trim())', [$section]);
    }
    // CSS の読み込みの前や、取得に失敗した画面を見て、コントラストとはみ出しの検査が空振りしないようにする
    $page->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
}

/**
 * 年間カレンダーが崩れていないこと: 12か月が縦に並び、日のマスの字がマスからはみ出さず、下まで送ると、12月の見出しのリンク・数字と
 * その下のリンクが、下部のタブにもほかの要素にも隠れない
 */
function assertCalendarFitsOnJourney(PendingAwaitablePage $page): void
{
    $page->assertScript(<<<'JS'
        (() => {
            const months = [...document.querySelectorAll('main h3')].map((h3) => h3.closest('.card').getBoundingClientRect());

            return months.length === 12 && months.every((month, i) => i === 0 || (month.left === months[0].left && month.top >= months[i - 1].bottom));
        })()
        JS)
        ->assertScript(<<<'JS'
        (() => {
            const inside = (inner, outer) => inner.left >= outer.left && inner.right <= outer.right && inner.top >= outer.top && inner.bottom <= outer.bottom;
            const cells = [...document.querySelectorAll('main td')].filter((td) => td.textContent.trim() !== '');

            return cells.length >= 365 && cells.every((td) => [...td.querySelectorAll('span:not(.sr-only)')]
                .every((span) => inside(span.getBoundingClientRect(), td.getBoundingClientRect())));
        })()
        JS)
        ->assertScript(<<<'JS'
        (() => {
            scrollTo(0, document.documentElement.scrollHeight);
            const tabs = document.querySelector('.dock').getBoundingClientRect();
            const december = [...document.querySelectorAll('main h3')].at(-1).closest('.card');
            const targets = [december.querySelector('h3 a'), ...december.querySelectorAll('dd'), ...[...document.querySelectorAll('main p a')].slice(-2)];

            // 下まで送ったときのタブの下端は、ページの高さの端数だけ画面の下端とずれる
            return december.querySelector('h3').textContent.trim() === '12月' && targets.length === 5
                && tabs.height > 0 && Math.abs(tabs.bottom - innerHeight) < 1 && targets.every((target) => {
                    const box = target.getClientRects()[0];

                    return box.height > 0 && box.top >= 0 && box.bottom <= tabs.top
                        && target.contains(document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2));
                });
        })()
        JS);
}

test('[U3] 開発用のエンジニアが狭い画面で、「稼働」から年間カレンダーを開き、次の年と前の年を見て、月の見出しから「稼働」のその月へ進む', function (bool $dark) {
    $year = CarbonImmutable::now('Asia/Tokyo')->year + 1;
    travelTo(CarbonImmutable::create($year, 2, 15, 9, 0, 0, 'Asia/Tokyo'));
    // 1月の第2月曜日と、その前の土曜、翌日の火曜
    $comingOfAge = CarbonImmutable::parse("second monday of january {$year}");
    [$saturday, $tuesday] = [$comingOfAge->subDays(2), $comingOfAge->addDay()];
    useHolidaysOnCalendarJourney($year, $comingOfAge);
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $contract = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->whereDate('start_date', "{$year}-02-01")->sole();
    foreach ([$saturday, $comingOfAge, $tuesday] as $date) {
        WorkRecord::factory()->for($contract)->createOne(['work_date' => $date->toDateString()]);
    }
    $nextYear = $year + 1;
    $marks = '[...document.querySelectorAll("main td")].filter((td) => td.textContent.includes("記録")).map((td) => td.textContent.replace(/\\s+/g, " ").trim())';

    BrowserMemory::forget();
    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize(390, 844);
    BrowserActions::enter($page, ['email' => DevelopmentEngineerSeeder::ENGINEER_EMAIL, 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'ログイン');
    assertCalendarJourneyScreen($page, '/engineer', 'ホーム');
    BrowserActions::press($page, 'nav:visible :text-is("稼働")');
    assertCalendarJourneyScreen($page, '/engineer/work-records', '稼働', "{$year}年2月の稼働記録");

    BrowserActions::press($page, 'main a:text-is("年間カレンダー")');
    assertCalendarJourneyScreen($page, '/engineer/work-records/calendar', '年間カレンダー', "{$year}年");
    $page->assertScript($marks, ["{$saturday->day} 記録", "{$comingOfAge->day} 祝 成人の日 記録", "{$tuesday->day} 記録"])
        // 祝日は差し替えた一覧の2つだけ（同梱の一覧のままなら、ほかの祝日も出て落ちる）
        ->assertScript('[...document.querySelectorAll("main td")].filter((td) => td.textContent.includes("祝")).map((td) => td.textContent.replace(/\\s+/g, " ").trim())', ['1 祝 元日', "{$comingOfAge->day} 祝 成人の日 記録"])
        ->assertDontSee('未反映');
    assertCalendarFitsOnJourney($page);

    BrowserActions::press($page, "main a:text-is(\"次の年（{$nextYear}年）\")");
    assertCalendarJourneyScreen($page, "/engineer/work-records/calendar?year={$nextYear}", '年間カレンダー', "{$nextYear}年");
    $page->assertSee("{$nextYear}年の祝日は未反映です。")
        ->assertScript($marks, []);
    assertCalendarFitsOnJourney($page);

    BrowserActions::press($page, "main a:text-is(\"前の年（{$year}年）\")");
    assertCalendarJourneyScreen($page, "/engineer/work-records/calendar?year={$year}", '年間カレンダー', "{$year}年");

    BrowserActions::press($page, 'main h3 a:text-is("1月")');
    assertCalendarJourneyScreen($page, "/engineer/work-records?month={$year}-01", '稼働', "{$year}年1月の稼働記録");
    // 土曜と祝日は枠で囲まれ、祝日には名前が出る。火曜には何も足されない（[日付, 囲む枠の線, 値の最初の字]）
    $page->assertScript('[...document.querySelectorAll("main hr + dl dt")].map((dt) => [dt.textContent.trim(), dt.querySelector("span") ? getComputedStyle(dt.querySelector("span")).borderTopStyle : "", dt.nextElementSibling.firstElementChild.textContent.trim()])', [
        ["1月{$saturday->day}日（土）", 'dashed', '9:00〜12:00'],
        ["1月{$comingOfAge->day}日（月）", 'dashed', '成人の日'],
        ["1月{$tuesday->day}日（火）", '', '9:00〜12:00'],
    ]);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

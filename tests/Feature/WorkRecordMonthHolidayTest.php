<?php

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\User;
use App\Models\WorkRecord;
use App\Services\JapaneseHolidays;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 「稼働」の月の画面で、土日と祝日・休日を見分けられること（ExecPlan 019 U3。requirements.md「4.1.3」、
// work-record-and-report-design.md「6.3」）。画面のほかのことは EngineerWorkRecordScreenTest。
// 「今」は2027年2月10日 10時0分（日本時間）。契約は2026年12月1日〜2027年4月30日

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo')));

/**
 * 契約のあるエンジニアを作ってログインし、契約を返す
 */
function monthHolidayLogin(): Contract
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    actingAs($engineer->user()->sole());

    return Contract::factory()->for($engineer)->createOne([
        'contract_party_type' => ContractPartyType::AgentEngineer,
        'start_date' => '2026-12-01',
        'end_date' => '2027-04-30',
    ]);
}

/**
 * 月の画面の日ごとの記録（[日付の字, 枠で囲んでいるか, 値の字]）と、本文の段落
 *
 * @return array{days: list<array{string, bool, string}>, paragraphs: list<string>}
 */
function monthHolidayScreen(string $month): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get(route('engineer.work-records.index', ['month' => $month]))->assertOk()->getContent(), LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $text = fn (DOMNode|DOMNameSpaceNode|null $node): string => trim((string) preg_replace('/\s+/u', ' ', (string) $node?->nodeValue));

    $days = [];
    foreach ($xpath->query('//main//hr/following-sibling::dl[1]/div') ?: [] as $row) {
        if (! $row instanceof DOMElement) {
            throw new LogicException('div の行が要素でない');
        }
        $term = ($xpath->query('./dt', $row) ?: null)?->item(0);
        $frames = $xpath->query('./dt/span[contains(@class, "border-dashed")]', $row) ?: null;
        $days[] = [$text($term), $frames?->length === 1, $text(($xpath->query('./dd', $row) ?: null)?->item(0))];
    }
    $paragraphs = [];
    foreach ($xpath->query('//main//p') ?: [] as $node) {
        $paragraphs[] = $text($node);
    }

    return ['days' => $days, 'paragraphs' => $paragraphs];
}

test('[U3] 記録のある土曜・日曜・祝日は枠で囲んで名前を添え、平日には何も足さない', function () {
    $contract = monthHolidayLogin();
    foreach (['2027-01-08', '2027-01-09', '2027-01-10', '2027-01-11', '2027-01-12'] as $date) {
        WorkRecord::factory()->for($contract)->createOne(['work_date' => $date]);
    }

    $screen = monthHolidayScreen('2027-01');
    $times = '9:00〜12:00 合計 3時間0分';
    expect($screen['days'])->toBe([
        ['1月8日（金）', false, $times],
        ['1月9日（土）', true, $times],
        ['1月10日（日）', true, $times],
        ['1月11日（月）', true, "成人の日 {$times}"],
        ['1月12日（火）', false, $times],
    ])
        ->and(implode($screen['paragraphs']))->not->toContain('未反映');
});

test('[U3] 振替休日と日曜の祝日にも、一覧の名前が出る', function () {
    $contract = monthHolidayLogin();
    foreach (['2027-03-21', '2027-03-22'] as $date) {
        WorkRecord::factory()->for($contract)->createOne(['work_date' => $date]);
    }

    expect(monthHolidayScreen('2027-03')['days'])->toBe([
        ['3月21日（日）', true, '春分の日 9:00〜12:00 合計 3時間0分'],
        ['3月22日（月）', true, '休日 9:00〜12:00 合計 3時間0分'],
    ]);
});

test('[U3] 収録外の年の月には、記録の有無によらず祝日が未反映だと出る。土日は見分けられる', function (bool $hasRecords) {
    app()->instance(JapaneseHolidays::class, new JapaneseHolidays(base_path('tests/Fixtures/holidays/until-2027.csv')));
    $contract = monthHolidayLogin();
    if ($hasRecords) {
        foreach (['2028-01-01', '2028-01-03'] as $date) {
            WorkRecord::factory()->for($contract)->createOne(['work_date' => $date]);
        }
    }
    $message = '2028年の祝日は未反映です。日ごとの記録に、祝日の名前は出ません。';

    $screen = monthHolidayScreen('2028-01');
    expect($screen['paragraphs'])->toContain($message)
        ->and($screen['days'])->toBe($hasRecords ? [
            ['1月1日（土）', true, '9:00〜12:00 合計 3時間0分'],
            ['1月3日（月）', false, '9:00〜12:00 合計 3時間0分'],
        ] : [])
        // 収録のある年の月には出ない
        ->and(implode(monthHolidayScreen('2027-12')['paragraphs']))->not->toContain('未反映');
})->with(['記録がある' => [true], '記録が無い' => [false]]);

test('[U3] 祝日と土曜にも、これまでどおり手動入力できる', function (string $date) {
    $contract = monthHolidayLogin();

    post(route('engineer.work-records.store'), ['contract_id' => (string) $contract->id, 'work_date' => $date, 'start_time' => '09:00', 'end_time' => '12:00'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
    $record = WorkRecord::query()->sole();
    expect($record->contract_id)->toBe($contract->id)
        ->and($record->work_date->toDateString())->toBe($date)
        ->and($record->minutes())->toBe(180);
})->with(['祝日' => '2027-01-11', '土曜' => '2027-01-09', '振替休日でない日曜' => '2027-01-10']);

<?php

use App\Enums\ContractPartyType;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

// エンジニアのホームの組み方を、本物のブラウザで見る（ExecPlan 039 U3）。規則の細かい場合分けは EngineerHomeOverviewTest。
// 日は来年の2月12日に固定する（今より前の日にすると、クッキーの期限が過去になり、ブラウザが捨てる）

uses(RefreshDatabase::class);

test('[039 U3-1] 狭い画面と広い画面で、今日の記録のボタンと案件名のリンクが送らずに押せ、今月の稼働状況はその下にあり、案件名を押すと契約の詳細が開く', function (int $width, int $height) {
    travelTo(CarbonImmutable::create(CarbonImmutable::now('Asia/Tokyo')->year + 1, 2, 12, 20, 0, 0, 'Asia/Tokyo'));
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '花子']))->createOne();
    $contract = Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => '株式会社見本']))->state(['title' => '案件A']))
        ->for($engineer)
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => CarbonImmutable::today()->startOfYear(), 'end_date' => CarbonImmutable::today()->endOfYear()->startOfDay()]);
    actingAs($engineer->user()->sole());

    $page = visit('/engineer');
    $page->resize($width, $height)->assertSee('月末見込み まだ出せません')
        // ボタンとリンクの真ん中を押すと、下部のタブなどに隠れず、そのものに当たる
        ->assertScript(<<<'JS'
            [...document.querySelectorAll('main dl a, main button')].map((target) => {
                const rect = target.getBoundingClientRect();
                return [target.textContent.trim(), target.contains(document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2))].join();
            })
            JS, ['案件A,true', '作業開始,true'])
        ->assertScript('(([today, month]) => today.getBoundingClientRect().bottom <= month.getBoundingClientRect().top)(document.querySelectorAll("main section"))')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
    $page->click('main a:text-is("案件A")')->assertPathIs("/engineer/contracts/{$contract->id}")->assertSee('支払いサイト');
})->with(['狭い画面' => [375, 667], '広い画面' => [1280, 800]]);

test('[039 U3-2] 狭い画面で、空白の無い長い案件名の契約が2件あっても、横にはみ出さない', function () {
    travelTo(CarbonImmutable::create(CarbonImmutable::now('Asia/Tokyo')->year + 1, 2, 12, 20, 0, 0, 'Asia/Tokyo'));
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    foreach (['a', 'b'] as $letter) {
        Contract::factory()
            ->for(Project::factory()->for(Client::factory())->state(['title' => str_repeat($letter, 120)]))
            ->for($engineer)
            ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => CarbonImmutable::today()->startOfYear(), 'end_date' => CarbonImmutable::today()->endOfYear()->startOfDay()]);
    }
    actingAs($engineer->user()->sole());

    $page = visit('/engineer');
    $page->resize(375, 667)->assertSee('月末見込み まだ出せません')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth')
        // 文字が、カードの右端を越えない
        ->assertScript('[...document.querySelectorAll("main section p, main section dd")].every((e) => e.scrollWidth <= e.clientWidth)');
    PageSmoke::assertClean($page);
});

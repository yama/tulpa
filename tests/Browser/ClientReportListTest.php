<?php

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\actingAs;

// クライアント担当者の入口の、報告がまだ無いときの枠を、本物のブラウザで見る（ExecPlan 039 U4）。日付は画面に出ない。
// 報告があるときの通しは WorkReportReviewJourneyTest、規則は ClientReportListTest

uses(RefreshDatabase::class);

test('[039 U4-1] 狭い画面と広い画面で、報告がまだ無いときの枠が1つだけ、はみ出さずに読める', function (int $width) {
    $user = User::factory()->clientContact()->createOne(['name' => '田中']);
    ClientContact::factory()->for(Client::factory())->for($user)->createOne(['name' => '田中']);
    actingAs($user);

    $page = visit('/client');
    $page->resize($width, 667)->assertSee('稼働報告はまだありません。エンジニアが月の稼働報告を提出すると、ここに並びます。')
        ->assertScript('document.querySelectorAll("main h2, main table").length', 0)
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
})->with(['狭い画面' => [375], '広い画面' => [1280]]);

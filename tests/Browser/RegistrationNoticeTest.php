<?php

use App\Enums\EngineerLeadMailReason;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MailConfig;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;

// 新規登録の通知の結果と宛先を、狭い画面で読める（ExecPlan 033 U1）。登録から送り直しまでの通しは U4

uses(RefreshDatabase::class);

test('狭い画面で、見込みの詳細の「登録のメール」の結果と、一覧の通知の宛先か送らない理由を読めて、横にはみ出さない', function (string $address, Closure $record, string $result, string $state) {
    RegistrationForm::config(['notification_address' => $address]);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    $record($lead);
    actingAs(User::factory()->agent()->createOne(['name' => '佐藤']));

    foreach ([route('agent.engineers.leads.show', $lead, absolute: false) => $result, route('agent.engineers.index', absolute: false) => $state] as $url => $text) {
        $page = visit($url);
        $page->resize(375, 800)->assertSee($text)->assertScript('document.documentElement.scrollWidth <= innerWidth');
        PageSmoke::assertClean($page);
        Readability::assertClean($page);
    }
})->with([
    '送った' => ['leads@example.com', fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->createOne(), '送った', 'leads@example.com へメールで送ります。'],
    '送れなかった・長い共有アドレス' => [str_repeat('a', 64).'@example.com', fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->failed(EngineerLeadMailReason::Undelivered)->createOne(), '送れなかった（送信サーバーへ渡せませんでした）', 'へメールで送ります。'],
    '送らなかった' => ['leads', fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->skipped(EngineerLeadMailReason::AddressInvalid)->createOne(), '送らなかった（共有アドレスの形が違います）', '通知のメールを送りません。'],
]);

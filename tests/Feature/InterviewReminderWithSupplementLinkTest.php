<?php

use App\Enums\EngineerLeadMailResult;
use App\Enums\InterviewReminderMode;
use App\Models\EngineerLeadMail;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\InterviewReminders;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\delete;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;

// 面談のリマインダー（ExecPlan 038）と、面談の補足を書くリンク（ExecPlan 036）が、同じ見込みにあっても、互いの記録を読まず、変えないこと

uses(RefreshDatabase::class);

const SUPPLEMENT_LINK_TOKEN = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMN';

beforeEach(function () {
    RegistrationForm::config();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    withHeaders(['Sec-Fetch-Site' => 'same-origin']);
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    travelTo(CarbonImmutable::parse('2027-01-14 08:00:00', 'Asia/Tokyo'));
});

/**
 * 操作の間に流れた SQL
 *
 * @return list<string>
 */
function reminderSupplementQueries(Closure $operation): array
{
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $operation();

    return $queries;
}

test('[038] 補足のリンクを出してある人へのリマインダーは、リンクも補足も読まず、文にリンクが無い', function (InterviewReminderMode $mode) {
    $lead = InterviewReminders::lead(InterviewReminders::sato(), ['reminder_mode' => $mode]);
    InterviewSupplementLink::factory()->for($lead)->withToken(SUPPLEMENT_LINK_TOKEN)->createOne();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => '午後だと助かります']);

    $queries = implode("\n", reminderSupplementQueries(fn () => Artisan::call('tulpa:send-interview-reminders')));

    $sent = RegistrationMails::messages();
    expect($sent)->toHaveCount(1)
        ->and($queries)->toContain('`engineer_lead_mails`')
        ->and(str_contains($queries, 'interview_supplement'))->toBeFalse();
    $text = RegistrationMails::everything($sent[0]);
    expect(str_contains($text, 'interview-supplements'))->toBeFalse()
        ->and(str_contains($text, SUPPLEMENT_LINK_TOKEN))->toBeFalse()
        ->and(str_contains($text, '補足'))->toBeFalse();
})->with(InterviewReminderMode::cases());

test('[038] リマインダーを送った人も、リンクから補足を書ける。リマインダーの記録は読まれず、変わらない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    InterviewSupplementLink::factory()->for($lead)->withToken(SUPPLEMENT_LINK_TOKEN)->createOne();
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->createOne();
    $before = DB::table('engineer_lead_mails')->get()->toJson();

    $queries = implode("\n", reminderSupplementQueries(fn () => post(route('interview-supplement-links.store', SUPPLEMENT_LINK_TOKEN), ['content' => '午後だと助かります'])->assertRedirect(route('interview-supplement-links.received'))));

    expect($queries)->toContain('`interview_supplement_links`')
        ->and(str_contains($queries, 'engineer_lead_mails'))->toBeFalse()
        ->and(DB::table('engineer_lead_mails')->get()->toJson())->toBe($before)
        ->and(InterviewSupplement::query()->value('content'))->toBe('午後だと助かります');
});

test('[038] 見込みを消すと、リマインダーの記録・補足・補足のリンクが一緒に消える', function () {
    $lead = InterviewReminders::lead();
    InterviewSupplementLink::factory()->for($lead)->createOne();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne();
    EngineerLeadMail::factory()->for($lead)->leadReminder('2027-01-14 10:00:00')->createOne(['result' => EngineerLeadMailResult::Sent]);
    actingAs(User::factory()->agent()->createOne());

    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertRedirect(route('agent.engineers.index'));

    foreach (['engineer_leads', 'engineer_lead_mails', 'interview_supplements', 'interview_supplement_links'] as $table) {
        assertDatabaseCount($table, 0);
    }
});

<?php

use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadStatus;
use App\Enums\InterviewReminderMode;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\InterviewNote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InterviewReminders;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// ダッシュボードの「今日の面談」（ExecPlan 038 U4。access-control-and-roles.md「6.20」、open-questions.md「2.25」）。
// テストの名前の先頭の [038 U4-n] は、受け入れ条件の [U4] の n 行目

uses(RefreshDatabase::class);

beforeEach(function () {
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    todayAt('01-14 08:30');
    actingAs(User::factory()->agent()->createOne(['name' => '鈴木']));
});

/** 2027年の月日と時刻にする */
function todayAt(string $time): void
{
    travelTo(CarbonImmutable::parse("2027-{$time}", 'Asia/Tokyo'));
}

/** 「初回連絡が未実施の登録者」に出ない（初回連絡の済んだ）、面談の見込み */
function todayLead(string $time = '01-14 10:00', ?User $assignee = null, string $name = '山田 花子'): EngineerLead
{
    return InterviewReminders::lead($assignee, ['name' => $name, 'interview_scheduled_at' => "2027-{$time}:00", 'first_contacted_at' => '2027-01-05 10:00:00', 'first_contact_method' => 'email']);
}

/**
 * ダッシュボードの中の文字（XPath ごと。続く空白は1つにする）
 *
 * @return list<string>
 */
function todayTexts(string $query): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get('/agent')->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query($query) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', $node instanceof DOMNode ? $node->textContent : ''));
    }

    return $texts;
}

/**
 * 「今日の面談」の行（列の文字を「 | 」でつなぐ）
 *
 * @return list<string>
 */
function todayRows(): array
{
    return array_map(fn (array $row): string => implode(' | ', $row), array_chunk(todayTexts('//section[h2="今日の面談"]//td'), 4));
}

test('[038 U4-1] 面談が今日の人が、時刻の順に、担当者とリマインダーの結果と一緒に出て、氏名から詳細へ進める。「今日は対応不要です」は出ない', function () {
    $late = todayLead('01-14 15:00', name: '田中 五月');
    $lead = todayLead(assignee: InterviewReminders::sato());
    post(InterviewReminders::url($lead), InterviewReminders::opened($lead) ?? [])->assertSessionHasNoErrors();

    expect(todayTexts('//section[h2="今日の面談"]//th'))->toBe(['時刻', '氏名', '担当者', 'リマインダー'])
        ->and(todayRows())->toBe(['10:00 | 山田 花子 | 佐藤 | 送った', '15:00 | 田中 五月 | 未定 | まだ送っていません'])
        ->and(todayTexts('//section[h2="今日の面談"]//a/@href'))->toBe([route('agent.engineers.leads.show', $lead), route('agent.engineers.leads.show', $late)])
        ->and(todayTexts('//section[h2="今日の面談"]/p'))->toBe(['全部で2人です。'])
        ->and(todayTexts('//main//h2'))->toBe(['今日の面談']);
    get('/agent')->assertDontSee('今日は対応不要です');
});

test('[038 U4-1] オーナーにも出る。登録内容・候補日時・面談メモ・メールアドレスは出ない', function () {
    $lead = todayLead(assignee: InterviewReminders::sato());
    $lead->forceFill(['interview_candidates' => '1/12 の午後', 'skills' => 'PHP、Laravel', 'residence' => '東京都', 'profile_text' => '3月から参加できます', 'status' => EngineerLeadStatus::OnHold, 'reminder_mode' => InterviewReminderMode::Lead])->save();
    InterviewNote::factory()->for($lead)->createOne(['content' => '落ち着いた話し方']);
    actingAs(User::factory()->owner()->createOne());

    expect(todayRows())->toBe(['10:00 | 山田 花子 | 佐藤 | まだ送っていません']);
    $html = (string) get('/agent')->getContent();
    foreach (['1/12 の午後', 'PHP、Laravel', '東京都', '3月から参加', '落ち着いた', 'hanako@example.com', 'sato@example.com', '保留'] as $secret) {
        expect($html)->not->toContain($secret);
    }
});

test('[038 U4-2] 前後の日の人・見送り・正式登録済み・確定日時なしは出ず、「今日は対応不要です」になる', function () {
    todayLead('01-13 23:59');
    todayLead('01-15 00:00');
    todayLead()->forceFill(['status' => EngineerLeadStatus::NotPursued])->save();
    Engineer::factory()->for(todayLead())->createOne();
    todayLead()->forceFill(['interview_scheduled_at' => null])->save();

    expect(todayTexts('//main//h1 | //main//h2 | //main//p'))->toBe(['ダッシュボード', '今日は対応不要です']);
});

test('[038 U4-2] 面談の時刻を過ぎても、その日の終わりまで、前と同じ文と見た目で出る。日が変わると消える', function () {
    todayLead();
    $section = function (): string {
        return preg_match('#<section[^>]*>\s*<h2[^>]*>今日の面談</h2>.*?</section>#s', (string) get('/agent')->getContent(), $found) === 1 ? $found[0] : '';
    };
    todayAt('01-14 00:00');
    $before = $section();
    expect($before)->toContain('山田 花子');

    foreach (['01-14 10:00', '01-14 10:01', '01-14 23:59:59'] as $time) {
        todayAt($time);
        expect($section())->toBe($before);
    }
    todayAt('01-15 00:00');
    expect($section())->toBe('');
});

test('[038 U4-3] リマインダーの結果は、今の確定日時の分のいちばん新しいものだけが出る', function (Closure $records, string $result) {
    /** @var Closure(EngineerLead): mixed $records */
    $records(todayLead());

    expect(todayRows())->toBe(["10:00 | 山田 花子 | 未定 | {$result}"]);
})->with([
    '記録なし' => [fn (EngineerLead $lead) => null, 'まだ送っていません'],
    '送れなかった' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->failed()->create(), '送れなかった（送信サーバーへ渡せませんでした）'],
    '送らなかった' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->leadReminder('2027-01-14 10:00:00')->skipped(EngineerLeadMailReason::SenderMissing)->create(), '送らなかった（会社名か問い合わせ先の設定がありません）'],
    '10分ちょうどの送信前' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->pending()->create(['recorded_at' => '2027-01-14 08:20:00']), '送信前'],
    '10分を過ぎた送信前' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->pending()->create(['recorded_at' => '2027-01-14 08:19:59']), '送れたか分からない（10分たっても結果が付いていません）'],
    '失敗の後に、本人へ送った' => [function (EngineerLead $lead): void {
        EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->failed()->create();
        EngineerLeadMail::factory()->for($lead)->leadReminder('2027-01-14 10:00:00')->create();
    }, '送った'],
    '前の日時の分だけ' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 09:00:00')->create(), 'まだ送っていません'],
    // 最後に届いた知らせは 15:00 なので、今の日時はまだ知らせていない（InterviewReminderRules と同じ見方）
    '別の日時の分を送ってから戻した' => [function (EngineerLead $lead): void {
        EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->create();
        EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 15:00:00')->create();
    }, 'まだ送っていません'],
    '登録のメールだけ' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->acknowledgement()->create(), 'まだ送っていません'],
    '送った後に、受付完了メールを送り直した' => [function (EngineerLead $lead): void {
        EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->create();
        EngineerLeadMail::factory()->for($lead)->acknowledgement()->create();
    }, '送った'],
    '別の人の分だけ' => [fn () => EngineerLeadMail::factory()->for(todayLead('01-15 10:00'))->agentReminder('2027-01-14 10:00:00')->create(), 'まだ送っていません'],
]);

test('[038 U4-3] メールを送れない設定でも、登録フォームを閉じていても、欄は出る', function () {
    RegistrationForm::config(['enabled' => false, 'company_name' => null, 'contact' => null]);
    MailConfig::use('smtp', environment: 'testing', url: 'https://tulpa.example.com');
    todayLead();

    expect(todayRows())->toBe(['10:00 | 山田 花子 | 未定 | まだ送っていません']);
});

test('[038 U4-4] 21人いれば20人までと全員の数が出る。同じ時刻は登録の順', function () {
    foreach (range(1, 21) as $number) {
        todayLead(name: "人{$number}番");
    }
    // 対象外の人は、全員の数にも入らない
    todayLead('01-13 23:59');
    todayLead('01-15 00:00');
    todayLead()->forceFill(['status' => EngineerLeadStatus::NotPursued])->save();
    Engineer::factory()->for(todayLead())->createOne();

    $rows = todayRows();
    expect($rows)->toHaveCount(20)
        ->and($rows[0])->toContain('人1番')->and($rows[19])->toContain('人20番')
        ->and(todayTexts('//section[h2="今日の面談"]/p'))->toBe(['全部で21人です。時刻の早い順に20人を出しています。']);
});

test('[038 U4-4] 問い合わせの数は、人数と記録が増えても同じ', function () {
    $count = 0;
    DB::listen(function (QueryExecuted $query) use (&$count): void {
        $count++;
    });
    $counts = [];
    foreach ([1, 19] as $added) {
        for ($i = 0; $i < $added; $i++) {
            $lead = todayLead(assignee: User::factory()->agent()->createOne());
            EngineerLeadMail::factory()->count(3)->for($lead)->agentReminder('2027-01-14 10:00:00')->failed()->create();
        }
        $count = 0;
        expect(todayRows())->toHaveCount($added === 1 ? 1 : 20);
        $counts[] = $count;
    }

    expect($counts[0])->toBeGreaterThan(0)->and($counts[1])->toBe($counts[0]);
});

test('[038 U4-4] 無効の担当者の氏名には「（無効）」が添う。氏名の <b> は文字として出る', function () {
    $sato = InterviewReminders::sato();
    todayLead(assignee: $sato, name: '<b>山田</b>');
    $sato->forceFill(['is_active' => false])->save();

    expect(todayRows())->toBe(['10:00 | <b>山田</b> | 佐藤（無効） | まだ送っていません']);
    get('/agent')->assertDontSee('<b>山田', escape: false);
});

test('ほかの欄と一緒に、停止と失敗の知らせの次、初回連絡が未実施の登録者の前に出る', function () {
    $lead = InterviewReminders::lead();
    EngineerLeadMail::factory()->for($lead)->failed()->createOne();

    expect(todayTexts('//main//h2'))->toBe(['新規登録の通知', '今日の面談', '初回連絡が未実施の登録者']);
});

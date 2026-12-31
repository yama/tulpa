<?php

use App\Enums\EngineerLeadMailReason;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\EngineerLeadMailFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// 登録を知らせるメールを送れなかったことに、ダッシュボードで気づける（ExecPlan 033 U3。open-questions.md「2.20」）。
// テストの名前の先頭の [U3-n] は、受け入れ条件の [U3] の n 行目

uses(RefreshDatabase::class);

const MAIL_DASHBOARD_NOTHING = ['ダッシュボード', '今日は対応不要です'];

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-01-05 10:10:01', 'Asia/Tokyo'));
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    actingAs(User::factory()->agent()->createOne(['name' => '佐藤']));
});

/**
 * ダッシュボードの、XPath に当たる要素の文字（空白をまとめる）
 *
 * @return list<string>
 */
function mailDashboard(string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get('/agent')->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query($path) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * 初回連絡が未実施の登録者の、氏名の欄
 *
 * @return list<string>
 */
function mailDashboardNames(): array
{
    return mailDashboard('//main//section[h2="初回連絡が未実施の登録者"]//tr/td[1]');
}

/**
 * 「新規登録の通知」の節（出ていなければ空）
 */
function mailDashboardNotice(): string
{
    return implode('', mailDashboard('//main//section[h2="新規登録の通知"]'));
}

/** 初回連絡を済ませ、ほかに対応の無い見込み */
function mailDashboardContacted(): EngineerLead
{
    return EngineerLead::factory()->createOne(['first_contacted_at' => now(), 'first_contact_method' => 'phone']);
}

test('[U3-1][U3-2][U3-11] 初回連絡が未実施の人の行に、いちばん新しい受付完了メールを送れなかったか、送れたか分からないことだけが出る', function (Closure $records, string $shown) {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    $records(EngineerLeadMail::factory()->for($lead)->acknowledgement());
    // ほかの人の記録は、この人の行に出ない
    EngineerLeadMail::factory()->for(mailDashboardContacted())->acknowledgement()->failed()->createOne();

    expect(mailDashboardNames())->toBe([trim("山田 花子 {$shown}")])
        ->and(mailDashboard('//main//h2'))->toBe(['初回連絡が未実施の登録者']);
})->with([
    '送れなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->failed(EngineerLeadMailReason::Refused)->createOne(), '受付のメールを送れませんでした'],
    '10分を過ぎた送信前' => [fn (EngineerLeadMailFactory $factory) => $factory->pending()->createOne(['recorded_at' => '2027-01-05 10:00:00']), '受付のメールを送れたか分かりません'],
    '10分以内の送信前' => [fn (EngineerLeadMailFactory $factory) => $factory->pending()->createOne(['recorded_at' => '2027-01-05 10:00:01']), ''],
    '送った' => [fn (EngineerLeadMailFactory $factory) => $factory->createOne(), ''],
    '上限で送らなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->skipped(EngineerLeadMailReason::LimitReached)->createOne(), ''],
    '送れない設定で送らなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->skipped(EngineerLeadMailReason::MailUnsendable)->createOne(), ''],
    '失敗の後に送り直した' => [fn (EngineerLeadMailFactory $factory) => [$factory->failed()->createOne(), $factory->createOne()], ''],
    '送り直しも失敗した' => [fn (EngineerLeadMailFactory $factory) => [$factory->createOne(), $factory->failed()->createOne()], '受付のメールを送れませんでした'],
    '記録が無い' => [fn () => null, ''],
]);

test('[U3-1] 通知だけに失敗した人の行には、受付のメールのことは出ない', function () {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    EngineerLeadMail::factory()->for($lead)->failed()->createOne();
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->createOne();

    expect(mailDashboardNames())->toBe(['山田 花子']);
});

test('[U3-11] 初回連絡を記録した人と正式登録した人は、受付完了メールに失敗していても出ず、ほかに対応が無ければ「今日は対応不要です」になる', function () {
    EngineerLeadMail::factory()->for(mailDashboardContacted())->acknowledgement()->failed()->createOne();
    $registered = EngineerLead::factory()->createOne();
    Engineer::factory()->for($registered)->createOne();
    EngineerLeadMail::factory()->for($registered)->acknowledgement()->failed()->createOne();

    expect(mailDashboard('//main/*'))->toBe(MAIL_DASHBOARD_NOTHING);
});

test('[U3-10] いちばん新しい通知を送れなかったか、送れたか分からないなら、日時・理由・設定を見ることが出て、「今日は対応不要です」は出ない。次の通知を送れると消える', function (Closure $record, string $result) {
    /** @var EngineerLeadMailFactory $factory */
    $factory = $record(EngineerLeadMail::factory()->for(mailDashboardContacted()));
    $factory->createOne(['recorded_at' => '2027-01-05 10:00:00']);

    expect(mailDashboardNotice())->toBe("新規登録の通知 2027-01-05 10:00 の登録の通知を、共有アドレスへ送れませんでした。結果: {$result} メールの設定と、送信サーバーを見てください。次の登録の通知を送れると、この表示は消えます。 通知の宛先をエンジニアの一覧で見る")
        ->and(mailDashboard('//main//h2'))->toBe(['新規登録の通知']);
    get('/agent')->assertDontSee('今日は対応不要です')->assertDontSee('leads@example.com');

    EngineerLeadMail::factory()->for(mailDashboardContacted())->createOne();
    expect(mailDashboard('//main/*'))->toBe(MAIL_DASHBOARD_NOTHING);
})->with([
    '送れなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->failed(EngineerLeadMailReason::Unencrypted), '送れなかった（送信サーバーと、暗号化した通信を始められませんでした）'],
    '送れたか分からない' => [fn (EngineerLeadMailFactory $factory) => $factory->pending(), '送れたか分からない（10分たっても結果が付いていません）'],
]);

test('[U3-10] 通知を送らなかった・10分以内の送信前・前の失敗の後に送れた・受付完了メールだけの失敗では、通知のことは出ない', function (Closure $records) {
    $records(EngineerLeadMail::factory()->for(mailDashboardContacted()));

    expect(mailDashboard('//main/*'))->toBe(MAIL_DASHBOARD_NOTHING);
})->with([
    '共有アドレスが無い' => [fn (EngineerLeadMailFactory $factory) => $factory->skipped(EngineerLeadMailReason::AddressMissing)->createOne()],
    '送れない設定' => [fn (EngineerLeadMailFactory $factory) => $factory->skipped(EngineerLeadMailReason::MailUnsendable)->createOne()],
    '10分以内の送信前' => [fn (EngineerLeadMailFactory $factory) => $factory->pending()->createOne(['recorded_at' => '2027-01-05 10:00:01'])],
    '前の失敗の後に送れた' => [fn (EngineerLeadMailFactory $factory) => [$factory->failed()->createOne(), $factory->createOne()]],
    '受付完了メールだけの失敗' => [fn (EngineerLeadMailFactory $factory) => [$factory->createOne(), $factory->acknowledgement()->failed()->createOne()]],
    '記録が無い' => [fn () => null],
]);

test('[U3-10] フォームを閉じている間は、通知を送れなかったことは出ない', function (array $values) {
    EngineerLeadMail::factory()->for(mailDashboardContacted())->failed()->createOne();
    expect(mailDashboardNotice())->not->toBe('');

    /** @var array<string, mixed> $values */
    RegistrationForm::config($values);
    expect(mailDashboard('//main/*'))->toBe(MAIL_DASHBOARD_NOTHING);
})->with(['閉じている' => [['enabled' => false]], '設定が足りずに閉じている' => [['contact' => null]]]);

test('[U3-11] ダッシュボードの問い合わせの数は、失敗した人が増えても変わらない', function () {
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    $counts = [];
    foreach ([1, 24] as $added) {
        foreach (EngineerLead::factory()->count($added)->create() as $lead) {
            EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed()->createOne();
            EngineerLeadMail::factory()->for($lead)->failed()->createOne();
        }
        $count = 0;
        expect(mailDashboardNames())->toHaveCount(min(20, $added === 1 ? 1 : 25));
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
});

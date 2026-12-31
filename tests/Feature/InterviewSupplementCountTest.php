<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\NarrowSelect;
use Tests\Support\RegistrationForm;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// 届いた面談の補足の件数といちばん新しい日時を、エンジニアの一覧の見込みの行と、エンジニアの詳細に出すこと
// （ExecPlan 036 U5。access-control-and-roles.md「6.18」）。テストの名前の先頭の [U5-n] は、受け入れ条件の [U5] の n 行目

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo'));
    RegistrationForm::config();
});

const COUNT_TOKEN = 'Kz4tokenKz4tokenKz4tokenKz4tokenKz4token';
const COUNT_LINKED = 'そのうち%d件は、リンクから届いた文です。本人が書いたかは確かめていません。';
const COUNT_READ = '見込みエンジニアの詳細で読む';

function countLead(string $name = '山田 花子'): EngineerLead
{
    return EngineerLead::factory()->createOne(['name' => $name, 'email' => 'hanako@example.com', 'created_at' => '2027-01-05 10:00:00']);
}

function countRegister(EngineerLead $lead): string
{
    $user = User::factory()->engineerRoleOnly()->createOne(['email' => $lead->email]);

    return '/agent/engineers/'.Engineer::factory()->for($user)->for($lead)->createOne()->id;
}

/**
 * 画面の、$path に合う要素の文字（空白をまとめる。並び順）
 *
 * @return list<string>
 */
function countTexts(string $url, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query($path) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * 一覧の、見込みの行のセル
 *
 * @return list<string>
 */
function countRow(string $name): array
{
    return countTexts('/agent/engineers', "//section[h2='見込みエンジニア']//tbody/tr[td[1]/a='{$name}']/td");
}

/**
 * エンジニアの詳細の「本人の補足」の段落
 *
 * @return list<string>
 */
function countDetail(string $url): array
{
    return countTexts($url, "//section[h2='本人の補足']//p");
}

test('[U5-1] 花子がリンクから2通送ると、一覧の花子の行に、2件といちばん新しい日時が出る。本文は出ず、補足の無い人の行とダッシュボードは変わらない', function () {
    $lead = countLead();
    countLead('鈴木 一郎');
    InterviewSupplementLink::factory()->for($lead)->withToken(COUNT_TOKEN)->createOne();
    actingAs(User::factory()->agent()->createOne());
    $before = countRow('山田 花子');
    $other = countRow('鈴木 一郎');
    // 守りの値は、開くたびに変わる
    $dashboard = fn (): string => (string) preg_replace('/(name="_token" value|name="csrf-token" content|data-csrf)="[^"]*"/', '', (string) get('/agent')->assertOk()->getContent());
    $home = $dashboard();
    expect($before)->toBe(['山田 花子 重複の候補あり', '未判断', '', 'hanako@example.com', '2027-01-05 10:00'])
        ->and($other)->toBe(['鈴木 一郎 重複の候補あり', ...array_slice($before, 1)]);

    foreach (['2027-02-01 10:05:00' => 'Naiyou-1', '2027-02-02 15:30:00' => 'Naiyou-2'] as $time => $content) {
        travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
        $visitor = new SessionClient('10.0.0.8');
        $visitor->get('/interview-supplements/'.COUNT_TOKEN)->assertOk();
        $visitor->post('/interview-supplements/'.COUNT_TOKEN, ['content' => $content])->assertRedirect();
    }

    travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo'));
    actingAs(User::factory()->agent()->createOne(['name' => User::query()->where('role', 'agent')->sole()->name]));
    expect(countRow('山田 花子'))->toBe(['山田 花子 重複の候補あり 本人の補足 2件（いちばん新しいもの: 2027-02-02 15:30）', ...array_slice($before, 1)])
        ->and(countRow('鈴木 一郎'))->toBe($other)
        ->and($dashboard())->toBe($home);
    get('/agent/engineers')->assertDontSee('Naiyou');
});

test('[U5-2] 本文を消した補足は、件数にも日時にも数えず、全部消してあれば出さない。催促に読める語は出ない', function () {
    $lead = countLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['logged_at' => '2027-01-20 09:00:00']);
    InterviewSupplement::factory()->for($lead)->fromLink()->erased()->createOne(['logged_at' => '2027-01-31 09:00:00']);
    // ほかの見込みの補足は入らない
    $gone = countLead('消した人');
    InterviewSupplement::factory()->for($gone)->fromLink()->erased()->count(2)->create();
    actingAs(User::factory()->agent()->createOne());

    $cell = countRow('山田 花子')[0];
    expect($cell)->toBe('山田 花子 重複の候補あり 本人の補足 1件（いちばん新しいもの: 2027-01-20 09:00）')
        ->and(countRow('消した人')[0])->toBe('消した人 重複の候補あり');
    $main = implode(' ', countTexts('/agent/engineers', "//section[h2='見込みエンジニア']"));
    expect(array_values(array_filter(['未対応', '遅れ', '未読', '急ぎ', '至急', '早く', '期限切れ', '放置', '返信'], fn (string $word): bool => str_contains($main, $word))))->toBe([]);

    // 正式登録の後の詳細も同じ
    expect(countDetail(countRegister($gone)))->toBe(['本人の補足はまだありません。']);
});

test('[U5-3] 正式登録の後の詳細に、全部の件数・いちばん新しい日時・リンクから届いた件数が出る。リンクの分が無いか消してあれば、リンクのことは出ない', function () {
    $lead = countLead();
    $linked = InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['logged_at' => '2027-01-20 09:00:00', 'content' => 'Naiyou']);
    InterviewSupplement::factory()->for($lead)->fromLink()->erased()->createOne(['logged_at' => '2027-01-31 09:00:00']);
    InterviewSupplement::factory()->for($lead)->count(2)->create(['logged_at' => '2027-01-25 09:00:00']);
    // ほかの見込みの補足は入らない
    InterviewSupplement::factory()->fromLink()->createOne(['logged_at' => '2027-01-31 10:00:00']);
    $url = countRegister($lead);
    actingAs(User::factory()->agent()->createOne());

    expect(countDetail($url))->toBe(['本人の補足 3件（いちばん新しいもの: 2027-01-25 09:00）', sprintf(COUNT_LINKED, 1), COUNT_READ]);
    get($url)->assertDontSee('Naiyou');

    $linked->delete();
    expect(countDetail($url))->toBe(['本人の補足 2件（いちばん新しいもの: 2027-01-25 09:00）', COUNT_READ]);

    InterviewSupplement::query()->where('engineer_lead_id', $lead->id)->delete();
    InterviewSupplement::factory()->for($lead)->fromLink()->count(2)->create(['logged_at' => '2027-01-26 09:00:00']);
    expect(countDetail($url))->toBe(['本人の補足 2件（いちばん新しいもの: 2027-01-26 09:00）', sprintf(COUNT_LINKED, 2), COUNT_READ]);
});

test('[U5-3] 見込みに結ばれていないエンジニアの詳細は、補足の節を出さずに開ける', function () {
    $engineer = Engineer::factory()->createOne(['engineer_lead_id' => null]);
    actingAs(User::factory()->agent()->createOne());

    expect(countTexts("/agent/engineers/{$engineer->id}", '//h2'))->not->toContain('本人の補足');
});

test('[U5-4] 見込みが1人でも20人でも、補足が1通でも10通でも、一覧の問い合わせの数は変わらず、本文と全列を読まない', function () {
    $agent = User::factory()->agent()->createOne();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $counts = [];
    foreach ([[1, 1], [19, 10]] as [$leads, $supplements]) {
        EngineerLead::factory()->count($leads)->has(InterviewSupplement::factory()->fromLink()->count($supplements))->create();
        actingAs(User::query()->findOrFail($agent->id));
        $queries = [];
        NarrowSelect::assertNarrow(fn () => get('/agent/engineers')->assertOk()->assertSee("本人の補足 {$supplements}件"), ['users', 'engineer_leads', 'interview_supplements']);
        $counts[] = count($queries);
        expect(implode("\n", $queries))->not->toContain('`content`');
    }

    expect(EngineerLead::query()->count())->toBe(20)
        ->and($counts[1])->toBe($counts[0]);
});

test('[U5-5] 詳細の件数・日時・リンクから届いた数は、1つの問い合わせで読む。読んだ直後に全部消えても、食い違わない', function () {
    $lead = countLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['logged_at' => '2027-01-20 09:00:00']);
    InterviewSupplement::factory()->for($lead)->createOne(['logged_at' => '2027-01-25 09:00:00']);
    $url = countRegister($lead);
    actingAs(User::factory()->agent()->createOne());
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, '`interview_supplements`') && ++$reads === 1) {
            DB::table('interview_supplements')->delete();
        }
    });

    expect(NarrowSelect::assertNarrow(fn (): array => countDetail($url), ['engineer_leads']))->toBe(['本人の補足 2件（いちばん新しいもの: 2027-01-25 09:00）', sprintf(COUNT_LINKED, 1), COUNT_READ])
        ->and($reads)->toBe(1)
        ->and(countDetail($url))->toBe(['本人の補足はまだありません。']);
});

test('[U5-5] 件数を取り出していない見込みから読むと、0件とせずに例外にする', function () {
    expect(fn (): int => countLead()->supplementCount())->toThrow(LogicException::class, '補足の件数を取り出していない');
});

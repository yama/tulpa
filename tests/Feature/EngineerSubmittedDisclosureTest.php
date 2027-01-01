<?php

use App\Actions\SaveSkillSheet;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// スキルシートの登録の画面で、登録フォームで送った内容を閉じておく（ExecPlan 039 U5）。開いた・閉じたときの見え方と操作は
// tests/Browser/SubmittedDisclosureTest。出してよい項目と漏れは EngineerSubmittedContentTest と EngineerSkillSheetInitialValueTest。
// テストの名前の先頭の [039 U5-n] は、受け入れ条件の [U5] の n 行目

uses(RefreshDatabase::class);

const DISCLOSURE_CREATE = '/engineer/profile/skill-sheet/create';

/** 送った内容の7項目 */
const DISCLOSURE_TERMS = ['氏名', 'メールアドレス', '居住地', '経験年数', '登録時のスキル', '希望する働き方', '自由記述メモ'];

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-12 10:00:00', 'Asia/Tokyo')));

/**
 * 登録フォームから入り、正式登録した花子でログインする
 *
 * @param  array<string, mixed>  $lead
 */
function disclosureLogin(array $lead = []): void
{
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    Engineer::factory()->for($user)->for(EngineerLead::factory()->state(['name' => '山田 花子', 'email' => 'hanako@example.com', ...$lead]))->createOne();
    actingAs($user->refresh());
}

/**
 * 本文の枠の中の、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @param  TestResponse<Response>  $page
 * @return list<string>
 */
function disclosureTexts(TestResponse $page, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$page->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

test('[039 U5-2][039 U5-3][039 U5-4] 登録の画面では、見出しの下に、閉じた開閉が1つだけあり、7項目はどれもその中にある。見出しと押す所は外から見える', function () {
    disclosureLogin();
    $page = get(DISCLOSURE_CREATE);

    expect(disclosureTexts($page, '//section[h2="登録フォームで送った内容"]/details[not(@open)]/summary'))->toBe(['送った内容を読む'])
        ->and(disclosureTexts($page, '//details'))->toHaveCount(1)
        ->and(disclosureTexts($page, '//details//dt'))->toBe(DISCLOSURE_TERMS)
        ->and(disclosureTexts($page, '//dt'))->toBe(DISCLOSURE_TERMS)
        // 標準の役割（押すと開閉するもの）と名前を、別の役割や名前で上書きしない
        ->and(disclosureTexts($page, '//*[self::details or self::summary]/@*[name() = "role" or name() = "tabindex" or starts-with(name(), "aria-")]'))->toBe([])
        // 入力欄と、スキルの欄の説明は、開閉の中に入れない
        ->and(disclosureTexts($page, '//details//*[self::textarea or self::button or self::a]'))->toBe([]);
});

test('[039 U5-3] 入力の誤りで戻ると、入力した文は残り、送った内容は閉じている', function () {
    disclosureLogin(['skills' => 'PHP、Laravel']);

    $page = from(DISCLOSURE_CREATE)->followingRedirects()->post('/engineer/profile/skill-sheet', [
        'opened_content' => SaveSkillSheet::openedKey(null), 'skills' => '', 'ai_skills' => '書いたAIスキル', 'experience' => '書いた経験',
    ]);

    expect(disclosureTexts($page, '//textarea'))->toBe(['', '書いたAIスキル', '書いた経験'])
        ->and(disclosureTexts($page, '//details[not(@open)]/summary'))->toBe(['送った内容を読む'])
        ->and(disclosureTexts($page, '//form/@autocomplete'))->toBe(['off']);
});

test('[039 U5-5] 「プロフィール」では、送った内容は開いたままで、開閉する所が無い', function () {
    disclosureLogin();
    $page = get('/engineer/profile');

    expect(disclosureTexts($page, '//section[h2="登録フォームで送った内容"]/*[self::p or self::div]//dt | //section[h2="登録フォームで送った内容"]/dl/dt'))->toBe(DISCLOSURE_TERMS)
        ->and(disclosureTexts($page, '//section[h2="登録フォームで送った内容"]//*[self::details or self::summary]'))->toBe([]);
});

test('[039 U5-5] 登録フォームから入っていない人の登録の画面には、見出しも開閉する所も出ない', function () {
    actingAs(Engineer::factory()->createOne()->user()->sole());

    expect(disclosureTexts(get(DISCLOSURE_CREATE), '//*[self::details or self::summary or self::h2]'))->toBe([]);
});

test('[039 U5-5] <b> を含む値は、登録の画面の閉じた中でも、文字として出る', function () {
    disclosureLogin(['profile_text' => '<b>太字</b>のメモ']);
    $page = get(DISCLOSURE_CREATE);

    expect(disclosureTexts($page, '//details//dt[.="自由記述メモ"]/following-sibling::dd[1]'))->toBe(['<b>太字</b>のメモ'])
        ->and(disclosureTexts($page, '//details//b'))->toBe([]);
});

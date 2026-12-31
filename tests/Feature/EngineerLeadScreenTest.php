<?php

use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// 見込みエンジニアの登録フォームの項目・同意の記録と、登録フォームの設定の状態の表示（ExecPlan 028 U1。access-control-and-roles.md「6.10」）。
// 開ける人と Policy は EngineerScreenTest。テストの名前の先頭の [U1-n] は、ExecPlan 028 の受け入れ条件の [U1] の n 行目

uses(RefreshDatabase::class);

/**
 * 詳細の画面の「登録内容」の項目（項目の名前 => 値の文字）
 *
 * @return array<string, string>
 */
function leadDetails(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $details = [];
    foreach ($xpath->query('//main//section[h2="登録内容"]//dt') ?: [] as $term) {
        if ($term instanceof DOMElement) {
            $details[$term->textContent] = $term->nextElementSibling->textContent ?? '';
        }
    }

    return $details;
}

/**
 * 本文の枠の中のリンクの行き先（並び順）
 *
 * @return list<string>
 */
function leadScreenLinks(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $links = [];
    foreach ((new DOMXPath($document))->query('//main//a') ?: [] as $link) {
        if ($link instanceof DOMElement) {
            $links[] = $link->getAttribute('href');
        }
    }

    return $links;
}

/**
 * 登録フォームの設定の状態の文（見込みエンジニアの節の、表より前の文と箇条書き。並び順）
 *
 * @return list<string>
 */
function leadFormState(): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get(route('agent.engineers.index'))->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main//section[h2="見込みエンジニア"]/*[self::p or self::ul/li]/descendant-or-self::*[self::p or self::li]') ?: [] as $node) {
        $texts[] = trim((string) $node->nodeValue);
    }

    // 1つ目は、見込みエンジニアの説明
    expect(array_shift($texts))->toBe('登録フォームから入った、正式登録の前の人です。');

    return $texts;
}

test('[U1-1] 全項目と同意の記録を持つ見込みは、一覧に氏名と登録日時、詳細に全項目・同意の日時・そのとき示した文が出る', function () {
    $lead = EngineerLead::factory()->createOne([
        'name' => '山田 花子',
        'email' => 'hanako@example.com',
        'residence' => '東京都',
        'years_of_experience' => 8,
        'skills' => 'PHP、Laravel',
        'desired_work_style' => '週4日・リモート',
        'profile_text' => '3月から参加できます',
        'consented_at' => '2027-01-05 10:00:00',
        'consent_text' => RegistrationForm::PURPOSE_TEXT,
        'created_at' => '2027-01-05 10:00:00',
    ]);
    actingAs(User::factory()->agent()->createOne());

    get(route('agent.engineers.index'))->assertOk()->assertSeeInOrder(['登録日時', '山田 花子', 'hanako@example.com', '2027-01-05 10:00']);
    expect(leadDetails((string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent()))->toBe([
        '氏名' => '山田 花子',
        'メールアドレス' => 'hanako@example.com',
        '居住地' => '東京都',
        '経験年数' => '8年',
        'スキル' => 'PHP、Laravel',
        '希望する働き方' => '週4日・リモート',
        '自由記述メモ' => '3月から参加できます',
        'スキルシートか職務経歴書' => 'なし',
        '同意の日時' => '2027-01-05 10:00',
        '同意のときに示した文' => RegistrationForm::PURPOSE_TEXT,
    ]);
});

test('[U1-1][U1-5] 任意の項目が空なら「未登録」、同意の記録が無ければ「記録なし」と出る', function () {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'skills' => 'PHP', 'profile_text' => null]);
    actingAs(User::factory()->agent()->createOne());

    get(route('agent.engineers.index'))->assertOk()->assertSee('山田 花子');
    expect(leadDetails((string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent()))->toBe([
        '氏名' => '山田 花子',
        'メールアドレス' => 'hanako@example.com',
        '居住地' => '未登録',
        '経験年数' => '未登録',
        'スキル' => 'PHP',
        '希望する働き方' => '未登録',
        '自由記述メモ' => '未登録',
        'スキルシートか職務経歴書' => 'なし',
        '同意の日時' => '記録なし',
        '同意のときに示した文' => '記録なし',
    ]);
});

test('[U1-1] 経験年数の0年は「未登録」でなく「0年」と出る', function () {
    $lead = EngineerLead::factory()->createOne(['years_of_experience' => 0]);
    actingAs(User::factory()->agent()->createOne());

    expect(leadDetails((string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent())['経験年数'])->toBe('0年');
});

test('[U1-4] タグと引用符を含む値と、URL を含むメモは、詳細で文字のまま出て、リンクにならない', function () {
    RegistrationForm::config();
    $raw = '<b>"値"</b> <a href="https://evil.example/">https://evil.example/</a>';
    $columns = ['name', 'email', 'residence', 'skills', 'desired_work_style', 'profile_text', 'consent_text'];
    $lead = EngineerLead::factory()->createOne([...array_fill_keys($columns, $raw), 'consented_at' => '2027-01-05 10:00:00']);
    actingAs(User::factory()->agent()->createOne());

    $html = (string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent();

    $details = leadDetails($html);
    foreach (['氏名', 'メールアドレス', '居住地', 'スキル', '希望する働き方', '自由記述メモ', '同意のときに示した文'] as $term) {
        expect($details[$term])->toBe($raw);
    }
    expect($html)->not->toContain('<b>')
        ->and(leadScreenLinks($html))->toBe([route('agent.engineers.leads.first-contact.edit', $lead), route('agent.engineers.leads.state.edit', $lead), route('agent.engineers.leads.interview.edit', $lead), route('agent.engineers.leads.interview-reminder.mode.edit', $lead), route('agent.engineers.leads.next-action.edit', $lead), route('agent.engineers.leads.interview-notes.create', $lead), route('agent.engineers.leads.supplement-link.create', $lead), route('agent.engineers.leads.invitations.create', $lead), route('agent.engineers.leads.deletion.show', $lead), route('agent.engineers.index')]);
});

// 環境変数の値（null はキーが無い）と、一覧に出る文。環境変数から読むのは、config が値を読み替えると落ちるようにするため
const LEAD_FORM_WRONG_SWITCH = [
    '登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。',
    '切り替え（ENGINEER_REGISTRATION_ENABLED）の値が違います。開けるときは true、閉じておくときは false にします。',
];

test('[U1-3] 切り替えの値ごとに、閉じていることか、値が違うので閉じていることが一覧に出る。既にある見込みは読める', function (?string $value, array $expected) {
    // 切り替えのほかは空のまま。閉じているときと値が違うときは、足りない設定を並べない
    RegistrationForm::env(['ENGINEER_REGISTRATION_ENABLED' => $value]);
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    actingAs(User::factory()->agent()->createOne());

    expect(leadFormState())->toBe($expected);
    get(route('agent.engineers.index'))->assertSee('山田 花子');
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee('山田 花子');
})->with([
    '無い' => [null, ['登録フォームは閉じています。']],
    '空' => ['', ['登録フォームは閉じています。']],
    'false' => ['false', ['登録フォームは閉じています。']],
    // Laravel の env() が、偽・null・空に読み替える書き方
    'FALSE' => ['FALSE', ['登録フォームは閉じています。']],
    '(false)' => ['(false)', ['登録フォームは閉じています。']],
    'null' => ['null', ['登録フォームは閉じています。']],
    '(null)' => ['(null)', ['登録フォームは閉じています。']],
    'empty' => ['empty', ['登録フォームは閉じています。']],
    '(empty)' => ['(empty)', ['登録フォームは閉じています。']],
    'off' => ['off', LEAD_FORM_WRONG_SWITCH],
    'no' => ['no', LEAD_FORM_WRONG_SWITCH],
    'disabled' => ['disabled', LEAD_FORM_WRONG_SWITCH],
    '0' => ['0', LEAD_FORM_WRONG_SWITCH],
    '1' => ['1', LEAD_FORM_WRONG_SWITCH],
    'ture（誤記）' => ['ture', LEAD_FORM_WRONG_SWITCH],
]);

const LEAD_FORM_NO_COMPANY = '会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。';
const LEAD_FORM_NO_URL = 'プライバシーポリシーの URL（ENGINEER_REGISTRATION_PRIVACY_POLICY_URL）がありません。';
const LEAD_FORM_WRONG_URL = 'プライバシーポリシーの URL（ENGINEER_REGISTRATION_PRIVACY_POLICY_URL）の形が違います。https:// か http:// で始まる URL にします。';
const LEAD_FORM_NO_CONTACT = '問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。';
const LEAD_FORM_NOT_HTTPS = 'このサイトの URL（APP_URL）が https:// で始まっていません。';

test('[U1-3] 切り替えが true で足りない設定か違う設定があると、どれかが一覧に出る。既にある見込みは読める', function (?string $company, ?string $url, ?string $contact, array $expected) {
    RegistrationForm::env(array_combine(RegistrationForm::ENV, ['true', $company, $url, $contact]));
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    actingAs(User::factory()->agent()->createOne());

    expect(leadFormState())->toBe(['登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。', ...$expected]);
    get(route('agent.engineers.index'))->assertSee('山田 花子');
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee('山田 花子');
})->with([
    '会社名が無い' => [null, 'https://example.com/privacy', 'contact@example.com', [LEAD_FORM_NO_COMPANY]],
    '会社名が空白だけ' => [' 　', 'https://example.com/privacy', 'contact@example.com', [LEAD_FORM_NO_COMPANY]],
    'URL が空' => ['見本エージェント', '', 'contact@example.com', [LEAD_FORM_NO_URL]],
    'URL に https:// が無い' => ['見本エージェント', 'example.com/privacy', 'contact@example.com', [LEAD_FORM_WRONG_URL]],
    'URL が javascript:' => ['見本エージェント', 'javascript:alert(1)', 'contact@example.com', [LEAD_FORM_WRONG_URL]],
    'URL が ftp://' => ['見本エージェント', 'ftp://example.com/privacy', 'contact@example.com', [LEAD_FORM_WRONG_URL]],
    'URL が https:// だけ' => ['見本エージェント', 'https://', 'contact@example.com', [LEAD_FORM_WRONG_URL]],
    '問い合わせ先が無い' => ['見本エージェント', 'http://example.com/privacy', null, [LEAD_FORM_NO_CONTACT]],
    '3つとも無い' => [null, null, null, [LEAD_FORM_NO_COMPANY, LEAD_FORM_NO_URL, LEAD_FORM_NO_CONTACT]],
]);

test('[U1-3][U2] APP_URL が https:// で始まらないことは、本番のときだけ一覧に出る。設定がそろえば、公開中であることと URL が出る', function (string $environment, string $url, array $values, ?array $expected) {
    /** @var array<string, mixed> $values */
    RegistrationForm::config($values);
    config(['app.url' => $url]);
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    actingAs(User::factory()->agent()->createOne());
    app()->detectEnvironment(fn (): string => $environment);

    // null は、開いている URL のままのフォーム
    expect(leadFormState())->toBe($expected ?? ['登録フォームを公開しています: '.url('/engineer-registration')]);
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee('山田 花子');
})->with([
    '本番で http://' => ['production', 'http://tulpa.example.com', [], ['登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。', LEAD_FORM_NOT_HTTPS]],
    '本番で http:// で、会社名も無い' => ['production', 'http://tulpa.example.com', ['company_name' => null], ['登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。', LEAD_FORM_NO_COMPANY, LEAD_FORM_NOT_HTTPS]],
    '本番で http:// で、閉じている' => ['production', 'http://tulpa.example.com', ['enabled' => false], ['登録フォームは閉じています。']],
    '本番で https://' => ['production', 'https://tulpa.example.com', [], ['登録フォームを公開しています: https://tulpa.example.com/engineer-registration']],
    '本番以外で http://' => ['local', 'http://localhost', [], null],
]);

test('同意の日時と示した文は、一括代入できない', function () {
    // 厳格な Eloquent の設定で、対象外の列は例外になる
    expect(fn () => (new EngineerLead)->fill(['consented_at' => '2027-01-05 10:00:00']))->toThrow(MassAssignmentException::class)
        ->and(fn () => (new EngineerLead)->fill(['consent_text' => 'ほかの文']))->toThrow(MassAssignmentException::class);
});

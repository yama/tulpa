<?php

use App\Enums\UserRole;
use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

// 見込みエンジニアの登録フォームの項目・同意の記録と、登録フォームの設定の状態の表示（ExecPlan 028 U1。access-control-and-roles.md「6.10」）。
// 開ける人と Policy は EngineerScreenTest。テストの名前の先頭の [U1-n] は、ExecPlan 028 の受け入れ条件の [U1] の n 行目

uses(RefreshDatabase::class);

/** access-control-and-roles.md「6.10」の「利用目的の文」の例を写したもの。実装の定数から作らない */
const LEAD_CONSENT_TEXT = '入力された情報は、見本エージェントが、案件の紹介、面談の日程の連絡、エンジニアとしての登録の手続きのために使います。くわしくはプライバシーポリシー（https://example.com/privacy）を見てください。問い合わせ先:contact@example.com';

/** 登録フォームの設定の環境変数（config/engineer_registration.php の順） */
const LEAD_FORM_ENV = ['ENGINEER_REGISTRATION_ENABLED', 'ENGINEER_REGISTRATION_COMPANY_NAME', 'ENGINEER_REGISTRATION_PRIVACY_POLICY_URL', 'ENGINEER_REGISTRATION_CONTACT'];

/**
 * 登録フォームの設定を入れる。省いた値は、開ける状態の例の値
 *
 * @param  array<string, mixed>  $values
 */
function leadFormConfig(array $values = []): void
{
    config(['engineer_registration' => [
        'enabled' => true,
        'company_name' => '見本エージェント',
        'privacy_policy_url' => 'https://example.com/privacy',
        'contact' => 'contact@example.com',
        ...$values,
    ]]);
}

/**
 * 環境変数だけを入れた状態で、config/engineer_registration.php を読み直して反映する。null は、キーが無い状態
 *
 * @param  array<string, string|null>  $values
 */
function leadFormEnv(array $values): void
{
    $saved = [];
    foreach (LEAD_FORM_ENV as $key) {
        $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
        if (isset($values[$key])) {
            $_ENV[$key] = $_SERVER[$key] = $values[$key];
        }
    }

    try {
        config(['engineer_registration' => require config_path('engineer_registration.php')]);
    } finally {
        foreach ($saved as $key => [$process, $env, $server]) {
            unset($_ENV[$key], $_SERVER[$key]);
            if ($process !== false) {
                putenv("{$key}={$process}");
            }
            if ($env !== null) {
                $_ENV[$key] = $env;
            }
            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
        }
    }
}

/**
 * 詳細の画面の項目（項目の名前 => 値の文字）
 *
 * @return array<string, string>
 */
function leadDetails(string $html): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $details = [];
    foreach ($xpath->query('//main//dt') ?: [] as $term) {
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
function leadLinks(string $html): array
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
        'consent_text' => LEAD_CONSENT_TEXT,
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
        'プロフィール' => '3月から参加できます',
        '同意の日時' => '2027-01-05 10:00',
        '同意のときに示した文' => LEAD_CONSENT_TEXT,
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
        'プロフィール' => '未登録',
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
    $raw = '<b>"値"</b> <a href="https://evil.example/">https://evil.example/</a>';
    $columns = ['name', 'email', 'residence', 'skills', 'desired_work_style', 'profile_text', 'consent_text'];
    $lead = EngineerLead::factory()->createOne([...array_fill_keys($columns, $raw), 'consented_at' => '2027-01-05 10:00:00']);
    actingAs(User::factory()->agent()->createOne());

    $html = (string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent();

    $details = leadDetails($html);
    foreach (['氏名', 'メールアドレス', '居住地', 'スキル', '希望する働き方', 'プロフィール', '同意のときに示した文'] as $term) {
        expect($details[$term])->toBe($raw);
    }
    expect($html)->not->toContain('<b>')
        ->and(leadLinks($html))->toBe([route('agent.engineers.index')]);
});

test('[U1-2] 登録フォームの設定によらず、フォームの表示と送信は 404 で、見込みは増えない', function (array $values, string $environment, ?UserRole $role) {
    /** @var array<string, mixed> $values */
    leadFormConfig($values);
    config(['app.url' => 'https://tulpa.example.com']);
    app()->detectEnvironment(fn (): string => $environment);
    if ($role !== null) {
        actingAs(User::factory()->createOne(['role' => $role]));
    }

    get('/engineer-registration')->assertNotFound();
    post('/engineer-registration', ['name' => '山田 花子', 'email' => 'hanako@example.com', 'skills' => 'PHP、Laravel', 'consent' => '1'])->assertNotFound();

    expect(EngineerLead::query()->count())->toBe(0);
})->with([
    '設定がそろっている' => [[]],
    '閉じている' => [['enabled' => false]],
    '会社名が無い' => [['company_name' => null]],
])->with(['testing', 'production'])->with([null, UserRole::Agent]);

// 環境変数の値（null はキーが無い）と、一覧に出る文。環境変数から読むのは、config が値を読み替えると落ちるようにするため
const LEAD_FORM_WRONG_SWITCH = [
    '登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。',
    '切り替え（ENGINEER_REGISTRATION_ENABLED）の値が違います。開けるときは true、閉じておくときは false にします。',
];

test('[U1-3] 切り替えの値ごとに、閉じていることか、値が違うので閉じていることが一覧に出る。既にある見込みは読める', function (?string $value, array $expected) {
    // 切り替えのほかは空のまま。閉じているときと値が違うときは、足りない設定を並べない
    leadFormEnv(['ENGINEER_REGISTRATION_ENABLED' => $value]);
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    actingAs(User::factory()->agent()->createOne());

    expect(leadFormState())->toBe($expected);
    get(route('agent.engineers.index'))->assertSee('山田 花子');
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee('山田 花子');
})->with([
    '無い' => [null, ['登録フォームは閉じています。']],
    '空' => ['', ['登録フォームは閉じています。']],
    'false' => ['false', ['登録フォームは閉じています。']],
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
    leadFormEnv(array_combine(LEAD_FORM_ENV, ['true', $company, $url, $contact]));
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

test('[U1-3] APP_URL が https:// で始まらないことは、本番のときだけ一覧に出る', function (string $environment, string $url, array $values, array $expected) {
    /** @var array<string, mixed> $values */
    leadFormConfig($values);
    config(['app.url' => $url]);
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    actingAs(User::factory()->agent()->createOne());
    app()->detectEnvironment(fn (): string => $environment);

    expect(leadFormState())->toBe($expected);
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee('山田 花子');
})->with([
    '本番で http://' => ['production', 'http://tulpa.example.com', [], ['登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。', LEAD_FORM_NOT_HTTPS]],
    '本番で http:// で、会社名も無い' => ['production', 'http://tulpa.example.com', ['company_name' => null], ['登録フォームは閉じています。設定（.env）に、次の足りない所か違う所があります。', LEAD_FORM_NO_COMPANY, LEAD_FORM_NOT_HTTPS]],
    '本番で http:// で、閉じている' => ['production', 'http://tulpa.example.com', ['enabled' => false], ['登録フォームは閉じています。']],
    '本番で https://' => ['production', 'https://tulpa.example.com', [], ['登録フォームは閉じています。設定はそろっていますが、フォームの画面はまだありません。']],
    '本番以外で http://' => ['local', 'http://localhost', [], ['登録フォームは閉じています。設定はそろっていますが、フォームの画面はまだありません。']],
]);

test('同意の日時と示した文は、一括代入できない', function () {
    // 厳格な Eloquent の設定で、対象外の列は例外になる
    expect(fn () => (new EngineerLead)->fill(['consented_at' => '2027-01-05 10:00:00']))->toThrow(MassAssignmentException::class)
        ->and(fn () => (new EngineerLead)->fill(['consent_text' => 'ほかの文']))->toThrow(MassAssignmentException::class);
});

<?php

use App\Actions\RegisterEngineerLead;
use App\Enums\UserRole;
use App\Exceptions\RegistrationRefusedException;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use App\Services\EngineerRegistrationSettings;
use Carbon\CarbonImmutable;
use Dotenv\Dotenv;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RegistrationForm;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;

// エンジニアの登録フォーム（ExecPlan 028 U2。access-control-and-roles.md「6.10」、open-questions.md「2.14」）。
// 一覧に出る設定の状態は EngineerLeadScreenTest、送信中のボタンと狭い画面は tests/Browser/EngineerRegistrationTest.php

uses(RefreshDatabase::class);

const REGISTRATION = '/engineer-registration';

const REGISTRATION_RECEIVED = '/engineer-registration/received';

/** 上限か混雑で断ったときの文 */
const REGISTRATION_REFUSED = 'いまは登録を受け付けられません。入力した内容は登録していません。時間をおいてからもう一度送るか、問い合わせ先（contact@example.com）へ連絡してください。';

beforeEach(function () {
    RegistrationForm::config();
    travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo'));
});

/**
 * 本番の環境にし、APP_URL を入れる。CSRF の検査が働くので、同じサイトの画面からの送信に付くヘッダーを付ける
 */
function registrationInProduction(string $url): void
{
    app()->detectEnvironment(fn (): string => 'production');
    config(['app.url' => $url]);
    withHeaders(['Sec-Fetch-Site' => 'same-origin']);
}

/**
 * 残ったログ（レベル・文・文脈）を集める
 *
 * @return ArrayObject<int, array{string, string, array<mixed>}>
 */
function registrationLogs(): ArrayObject
{
    /** @var ArrayObject<int, array{string, string, array<mixed>}> $logs */
    $logs = new ArrayObject;
    Event::listen(function (MessageLogged $event) use ($logs): void {
        $logs->append([$event->level, (string) $event->message, $event->context]);
    });

    return $logs;
}

function registrationXPath(string $html): DOMXPath
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);

    return new DOMXPath($document);
}

/**
 * フォームの欄の値（印の欄は、付いていれば 1、付いていなければ空。_token を除く）。
 * ファイルの欄は、ブラウザが値を戻さないので除く（欄の数と名前は EngineerRegistrationFormFileTest が見る）
 *
 * @return array<string, string>
 */
function registrationFields(string $html): array
{
    $fields = [];
    foreach (registrationXPath($html)->query('//form//*[self::input or self::textarea]') ?: [] as $field) {
        if (! $field instanceof DOMElement || $field->getAttribute('name') === '_token' || $field->getAttribute('type') === 'file') {
            continue;
        }
        $fields[$field->getAttribute('name')] = match (true) {
            $field->nodeName === 'textarea' => $field->textContent,
            $field->getAttribute('type') === 'checkbox' => $field->hasAttribute('checked') ? $field->getAttribute('value') : '',
            default => $field->getAttribute('value'),
        };
    }

    return $fields;
}

/**
 * 誤りの文（並び順）
 *
 * @return list<string>
 */
function registrationErrors(string $html): array
{
    $errors = [];
    foreach (registrationXPath($html)->query('//*[@role="alert"]') ?: [] as $error) {
        $errors[] = trim((string) $error->nodeValue);
    }

    return $errors;
}

/**
 * フォームの送信先
 */
function registrationAction(string $html): string
{
    $form = (registrationXPath($html)->query('//form') ?: throw new RuntimeException('フォームを探せない'))->item(0);

    return $form instanceof DOMElement ? $form->getAttribute('action') : throw new RuntimeException('フォームが無い');
}

/**
 * 送り、誤りで戻ったフォームの HTML
 *
 * @param  array<string, string|list<string>>  $input
 */
function registrationReturned(SessionClient $client, array $input): string
{
    $client->post(REGISTRATION, $input)->assertRedirect(url(REGISTRATION));

    return (string) $client->get(REGISTRATION)->assertOk()->getContent();
}

/**
 * 直近に登録された見込みを足す
 */
function registrationExisting(int $count, string $createdAt = '2027-01-05 09:00:00'): void
{
    EngineerLead::factory()->count($count)->create(['created_at' => $createdAt]);
}

/**
 * 登録された見込みを、メールの記録（ExecPlan 033。見込みを指すので先に消す）ごと消し、消した見込みの件数を返す
 */
function registrationClear(): int
{
    EngineerLeadMail::query()->delete();

    return EngineerLead::query()->toBase()->delete();
}

test('[U2] 未ログインで開くと、会社名・利用目的・プライバシーポリシーへのリンク・問い合わせ先が送信ボタンより前に出て、例の値を送ると受け付けた画面が出て、見込みに全部残る', function () {
    $client = new SessionClient;
    $html = (string) $client->get(REGISTRATION)->assertOk()
        ->assertSeeInOrder(['見本エージェント', RegistrationForm::PURPOSE_TEXT, 'href="https://example.com/privacy"', '登録する</button>'], false)
        ->getContent();
    expect(registrationFields($html)['consent'])->toBe('')
        ->and(registrationErrors($html))->toBe([]);

    $client->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    foreach (['送った直後', '読み込み直し'] as $_) {
        $client->get(REGISTRATION_RECEIVED)->assertOk()
            ->assertSeeInOrder(['登録を受け付けました', '担当者から連絡します', '受付のメールを送ります。届かないことがありますが、登録は済んでいます。', '問い合わせ先: contact@example.com'])
            ->assertDontSee('hanako@example.com')
            ->assertDontSee('山田 花子');
    }

    $lead = EngineerLead::query()->sole();
    expect($lead->only(['name', 'email', 'residence', 'years_of_experience', 'skills', 'desired_work_style', 'profile_text', 'consent_text']))->toBe([
        'name' => '山田 花子',
        'email' => 'hanako@example.com',
        'residence' => '東京都',
        'years_of_experience' => 8,
        'skills' => 'PHP、Laravel',
        'desired_work_style' => '週4日・リモート',
        'profile_text' => '3月から参加できます',
        'consent_text' => RegistrationForm::PURPOSE_TEXT,
    ]);
    actingAs(User::factory()->agent()->createOne());
    get(route('agent.engineers.index'))->assertSeeInOrder(['山田 花子', '2027-01-05 10:00']);
    get(route('agent.engineers.leads.show', $lead))
        ->assertSeeInOrder(['山田 花子', 'hanako@example.com', '東京都', '8年', 'PHP、Laravel', '週4日・リモート', '3月から参加できます', '2027-01-05 10:00', RegistrationForm::PURPOSE_TEXT]);
});

test('[U2] 受け付けていないのに受付の画面の URL を開くと、フォームへ送られる', function () {
    $client = new SessionClient;
    $client->get(REGISTRATION_RECEIVED)->assertRedirect(url(REGISTRATION));

    // 前に受け付けた後でも、次の送信が断られていれば出ない
    $client->post(REGISTRATION, RegistrationForm::input());
    $client->post(REGISTRATION, RegistrationForm::input(['name' => '']));
    $client->get(REGISTRATION_RECEIVED)->assertRedirect(url(REGISTRATION));
});

test('[U2] どのロールでも、ログインしたままフォームを開いて登録でき、その人の氏名とメールアドレスは出ない', function (UserRole $role) {
    $user = User::factory()->createOne(['role' => $role, 'name' => 'ログイン中の人', 'email' => 'me@example.com']);
    actingAs($user);

    get(REGISTRATION)->assertOk()->assertDontSee('ログイン中の人')->assertDontSee('me@example.com');
    post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    get(REGISTRATION_RECEIVED)->assertOk()->assertDontSee('ログイン中の人')->assertDontSee('me@example.com');
    expect(EngineerLead::query()->count())->toBe(1);
})->with(UserRole::cases());

/**
 * フォームの表示・送信・受付の画面がどれも 404 で、見込みが増えないことを確かめる
 */
function registrationAssertClosed(): void
{
    get(REGISTRATION)->assertNotFound();
    // 入力の誤りがあっても 404（入力の検査より先に見る）
    post(REGISTRATION, RegistrationForm::input())->assertNotFound();
    post(REGISTRATION, [])->assertNotFound();
    get(REGISTRATION_RECEIVED)->assertNotFound();
    expect(EngineerLead::query()->count())->toBe(0);
}

test('[U2] 切り替えの値が true（env() が真に読み替える書き方を含む）のときだけ開き、ほかはどれも 404', function (?string $value, bool $open) {
    RegistrationForm::env(array_combine(RegistrationForm::ENV, [$value, '見本エージェント', 'https://example.com/privacy', 'contact@example.com']));

    if ($open) {
        get(REGISTRATION)->assertOk();
        post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
        expect(EngineerLead::query()->count())->toBe(1);
    } else {
        registrationAssertClosed();
    }
})->with([
    'true' => ['true', true],
    'TRUE' => ['TRUE', true],
    '(true)' => ['(true)', true],
    '無い' => [null, false],
    '空' => ['', false],
    'false' => ['false', false],
    'FALSE' => ['FALSE', false],
    '(false)' => ['(false)', false],
    'null' => ['null', false],
    '(null)' => ['(null)', false],
    'empty' => ['empty', false],
    '(empty)' => ['(empty)', false],
    'off' => ['off', false],
    'no' => ['no', false],
    'disabled' => ['disabled', false],
    '1' => ['1', false],
    'on' => ['on', false],
    'ture（誤記）' => ['ture', false],
]);

test('[U2] 会社名・プライバシーポリシーの URL・問い合わせ先のどれかが空か、URL の形が違うと 404', function (array $values) {
    /** @var array<string, mixed> $values */
    RegistrationForm::config($values);

    registrationAssertClosed();
})->with([
    '会社名が無い' => [['company_name' => null]],
    'URL が空' => [['privacy_policy_url' => '']],
    'URL の形が違う' => [['privacy_policy_url' => 'example.com/privacy']],
    'URL が javascript:' => [['privacy_policy_url' => 'javascript:alert(1)']],
    '問い合わせ先が無い' => [['contact' => null]],
]);

test('[U2] プライバシーポリシーの URL は http:// でも開く', function () {
    RegistrationForm::config(['privacy_policy_url' => 'http://example.com/privacy']);

    get(REGISTRATION)->assertOk()->assertSee('href="http://example.com/privacy"', false);
});

test('[U2] .env.example をそのまま写した状態では閉じていて、切り替えと3つの設定のキーがある', function () {
    $env = Dotenv::parse((string) file_get_contents(base_path('.env.example')));
    expect($env)->toHaveKeys(RegistrationForm::ENV);
    RegistrationForm::env(array_intersect_key($env, array_flip(RegistrationForm::ENV)));

    registrationAssertClosed();
    expect(app(EngineerRegistrationSettings::class)->isSwitchedOff())->toBeTrue();
});

test('[U2] 設定が足りずに閉じているときに開かれると、足りない設定の分かる警告が1時間に1回だけ残り、導入者が閉じているときは残らない', function () {
    $logs = registrationLogs();
    RegistrationForm::config(['enabled' => false, 'contact' => null]);
    get(REGISTRATION)->assertNotFound();
    expect($logs->getArrayCopy())->toBe([]);

    RegistrationForm::config(['contact' => null]);
    $warning = ['warning', '登録フォームを開けない: 設定に足りない所か違う所がある', ['problems' => ['問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。']]];
    get(REGISTRATION)->assertNotFound();
    post(REGISTRATION, RegistrationForm::input())->assertNotFound();
    get(REGISTRATION_RECEIVED)->assertNotFound();
    expect($logs->getArrayCopy())->toBe([$warning]);

    travelTo(CarbonImmutable::parse('2027-01-05 11:00:01', 'Asia/Tokyo'));
    post(REGISTRATION, RegistrationForm::input())->assertNotFound();
    expect($logs->getArrayCopy())->toBe([$warning, $warning]);
});

test('[U2] 本番で APP_URL が http:// なら 404。本番以外なら http:// でも開いて登録できる', function () {
    config(['app.url' => 'http://tulpa.example.com']);
    post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    expect(registrationClear())->toBe(1);

    registrationInProduction('http://tulpa.example.com');
    registrationAssertClosed();
});

test('[U2] 本番では、要求が HTTP に見えても、Host を変えられても、転送せずに開き、送信先と移る先は APP_URL から作る https:// の URL', function (string $origin, array $headers, string $appUrl) {
    /** @var array<string, string> $headers */
    registrationInProduction($appUrl);
    withHeaders($headers);
    $form = 'https://tulpa.example.com'.REGISTRATION;

    expect(registrationAction((string) get($origin.REGISTRATION)->assertOk()->getContent()))->toBe($form);
    post($origin.REGISTRATION, RegistrationForm::input(['name' => '']))->assertRedirect($form);
    post($origin.REGISTRATION, RegistrationForm::input())->assertRedirect($form.'/received');
    $received = get($origin.REGISTRATION_RECEIVED)->assertOk();
    expect((string) $received->getContent())->toContain("href=\"{$form}\"");

    registrationExisting(RegisterEngineerLead::DAILY_LIMIT);
    $refused = post($origin.REGISTRATION, RegistrationForm::input())->assertTooManyRequests();
    expect(registrationAction((string) $refused->getContent()))->toBe($form);
    // 受け付けていない人が受付の画面を開いたときに移る先も同じ
    get($origin.REGISTRATION);
    get($origin.REGISTRATION_RECEIVED)->assertRedirect($form);
})->with([
    'HTTP で開いた' => ['http://tulpa.example.com', [], 'https://tulpa.example.com'],
    'APP_URL の末尾に /' => ['http://tulpa.example.com', [], 'https://tulpa.example.com/'],
    'Host が違う' => ['http://evil.example', [], 'https://tulpa.example.com'],
    'X-Forwarded-Host が違う' => ['http://tulpa.example.com', ['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http'], 'https://tulpa.example.com'],
]);

test('[U2] 本番では、CSRF の印の無い送信は、フォームが開いていても閉じていても 419 で、見込みは増えない', function (bool $enabled) {
    // CSRF の検査は、開いているかの判定より先に働く
    RegistrationForm::config(['enabled' => $enabled]);
    app()->detectEnvironment(fn (): string => 'production');
    config(['app.url' => 'https://tulpa.example.com']);

    post(REGISTRATION, RegistrationForm::input())->assertStatus(419)->assertDontSee('登録を受け付けました');
    expect(EngineerLead::query()->count())->toBe(0);
})->with(['開いている' => true, '閉じている' => false]);

test('[U2] 本番で APP_URL にサブディレクトリがあれば、送信先にも入る', function () {
    registrationInProduction('https://example.com/tulpa');

    expect(registrationAction((string) get(REGISTRATION)->getContent()))->toBe('https://example.com/tulpa'.REGISTRATION);
});

test('[U2] 入力の誤りは、理由が日本語で出て、見込みは増えず、ほかの入力は残る', function (array $values, string $field, string $message) {
    /** @var array<string, string|list<string>|null> $values */
    $input = RegistrationForm::input($values);
    $html = registrationReturned(new SessionClient, $input);

    expect(registrationErrors($html))->toBe(['まだ登録していません。入力の誤りを直して、もう一度送ってください。', $message])
        ->and(EngineerLead::query()->count())->toBe(0);
    $kept = array_diff_key(RegistrationForm::input(), [$field => true]);
    expect(array_intersect_key(registrationFields($html), $kept))->toEqual($kept);
})->with([
    '氏名が空' => [['name' => ''], 'name', '氏名を入力してください。'],
    '氏名が空白だけ' => [['name' => ' 　'], 'name', '氏名を入力してください。'],
    '氏名が長い' => [['name' => str_repeat('あ', 256)], 'name', '氏名は 255 文字以内で入力してください。'],
    '氏名に改行' => [['name' => "山田\n花子"], 'name', '氏名に、改行などの使えない文字があります。入力し直してください。'],
    '氏名に制御文字' => [['name' => "山田\x07花子"], 'name', '氏名に、改行などの使えない文字があります。入力し直してください。'],
    '氏名が UTF-8 でない' => [['name' => "山田\xFF"], 'name', '氏名に使えない文字があります。入力し直してください。'],
    '氏名が配列' => [['name' => ['山田']], 'name', '氏名は文字列で入力してください。'],
    'メールアドレスが空' => [['email' => ''], 'email', 'メールアドレスを入力してください。'],
    'メールアドレスの形が違う' => [['email' => 'hanako'], 'email', 'メールアドレスの形が正しくありません。'],
    'メールアドレスに全角' => [['email' => 'ｈanako@example.com'], 'email', 'メールアドレスには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。'],
    'メールアドレスが長い' => [['email' => str_repeat('a', 250).'@example.com'], 'email', 'メールアドレスは 255 文字以内で入力してください。'],
    '居住地が長い' => [['residence' => str_repeat('あ', 256)], 'residence', '居住地は 255 文字以内で入力してください。'],
    '経験年数が負' => [['years_of_experience' => '-1'], 'years_of_experience', '経験年数は 0 以上で入力してください。'],
    '経験年数が小数' => [['years_of_experience' => '1.5'], 'years_of_experience', '経験年数は整数で入力してください。'],
    '経験年数が61' => [['years_of_experience' => '61'], 'years_of_experience', '経験年数は 60 以下で入力してください。'],
    '経験年数が文字' => [['years_of_experience' => '八'], 'years_of_experience', '経験年数は整数で入力してください。'],
    'スキルが空' => [['skills' => ''], 'skills', 'スキルを入力してください。'],
    'スキルが長い' => [['skills' => str_repeat('あ', 16001)], 'skills', 'スキルは 16000 文字以内で入力してください。'],
    '希望する働き方が長い' => [['desired_work_style' => str_repeat('あ', 16001)], 'desired_work_style', '希望する働き方は 16000 文字以内で入力してください。'],
    'メモが長い' => [['profile_text' => str_repeat('あ', 16001)], 'profile_text', '自由記述メモは 16000 文字以内で入力してください。'],
    'メモが UTF-8 でない' => [['profile_text' => "\xE3\x81"], 'profile_text', '自由記述メモに使えない文字があります。入力し直してください。'],
    '同意の印が無い' => [['consent' => null], 'consent', '利用目的を読み、同意の印を付けてください。'],
]);

test('[U2] 上限ちょうどの長さと、経験年数の 0 と 60 は登録できる', function (string $years) {
    // 改行は1文字に数える（ブラウザは CRLF で送る）
    $long = str_repeat("😀\r\n", 8000);
    post(REGISTRATION, RegistrationForm::input([
        'name' => str_repeat('😀', 255), 'residence' => str_repeat('あ', 255), 'years_of_experience' => $years,
        'skills' => 'a'.substr($long, 0, -2), 'desired_work_style' => 'a'.substr($long, 0, -2), 'profile_text' => 'a'.substr($long, 0, -2),
    ]))->assertRedirect(url(REGISTRATION_RECEIVED));

    $lead = EngineerLead::query()->sole();
    expect($lead->years_of_experience)->toBe((int) $years)
        ->and(mb_strlen($lead->profile_text ?? ''))->toBe(16000);
})->with(['0', '60']);

test('[U2] 任意の4項目が空でも、欄が無くても登録でき、空は null で残る', function (?string $value) {
    post(REGISTRATION, RegistrationForm::input(array_fill_keys(['residence', 'years_of_experience', 'desired_work_style', 'profile_text'], $value)))
        ->assertRedirect(url(REGISTRATION_RECEIVED));

    expect(EngineerLead::query()->sole()->only(['residence', 'years_of_experience', 'desired_work_style', 'profile_text']))
        ->toBe(['residence' => null, 'years_of_experience' => null, 'desired_work_style' => null, 'profile_text' => null]);
})->with(['空' => '', '欄が無い' => null]);

test('[U2] 同意の日時・示した文・登録日時・担当者・初回連絡を足して送っても、保存されない', function () {
    post(REGISTRATION, RegistrationForm::input([
        'id' => '999', 'consented_at' => '2020-01-01 00:00:00', 'consent_text' => '別の文', 'created_at' => '2020-01-01 00:00:00', 'updated_at' => '2020-01-01 00:00:00',
        'assigned_agent_id' => '1', 'first_contacted_at' => '2020-01-01 00:00:00',
    ]))->assertRedirect(url(REGISTRATION_RECEIVED));

    $lead = EngineerLead::query()->sole();
    expect($lead->id)->not->toBe(999)
        ->and($lead->consented_at?->format('Y-m-d H:i:s'))->toBe('2027-01-05 10:00:00')
        ->and($lead->created_at?->format('Y-m-d H:i:s'))->toBe('2027-01-05 10:00:00')
        ->and($lead->updated_at?->format('Y-m-d H:i:s'))->toBe('2027-01-05 10:00:00')
        ->and($lead->consent_text)->toBe(RegistrationForm::PURPOSE_TEXT);
});

test('[U2] 会社名の設定を変えても、前の見込みに残る文は変わらない。会社名に置き換えの印と同じ文字があっても、そのまま出る', function () {
    post(REGISTRATION, RegistrationForm::input());
    RegistrationForm::config(['company_name' => '新（URL）<b>社']);

    $text = str_replace('見本エージェント', '新（URL）<b>社', RegistrationForm::PURPOSE_TEXT);
    get(REGISTRATION)->assertOk()->assertSee($text)->assertDontSee('<b>', false);
    post(REGISTRATION, RegistrationForm::input());
    expect(EngineerLead::query()->orderBy('id')->pluck('consent_text')->all())->toBe([RegistrationForm::PURPOSE_TEXT, $text]);
});

test('[U2] フォームを開いた後に示す文が変わっていたら、保存せずに新しい文を出し、入力を残して、同意の印を外す', function () {
    $client = new SessionClient;
    $opened = registrationFields((string) $client->get(REGISTRATION)->getContent());
    $input = [...RegistrationForm::input(), 'purpose_key' => $opened['purpose_key']];
    RegistrationForm::config(['company_name' => '新しい会社']);

    $html = registrationReturned($client, $input);
    $fields = registrationFields($html);

    expect(EngineerLead::query()->count())->toBe(0)
        ->and(registrationErrors($html))->toBe(['画面を開いた後に、利用目的の文が変わりました。入力した内容は登録していません。新しい文を読み、同意の印を付け直してください。'])
        ->and($html)->toContain(str_replace('見本エージェント', '新しい会社', RegistrationForm::PURPOSE_TEXT))
        ->and($fields['consent'])->toBe('')
        ->and($fields['name'])->toBe('山田 花子')
        ->and($fields['profile_text'])->toBe('3月から参加できます');

    // 戻った画面で印を付け直せば登録でき、新しい文が残る
    $client->post(REGISTRATION, [...$fields, 'consent' => '1'])->assertRedirect(url(REGISTRATION_RECEIVED));
    expect(EngineerLead::query()->sole()->consent_text)->toContain('新しい会社');
});

test('[U2] 同じメールアドレスの見込みか User があっても無くても、応答は同じで、そのメールアドレスを調べる問い合わせを出さず、前の見込みは変わらない', function (bool $lead, bool $user) {
    $send = function (): array {
        $client = new SessionClient;
        $response = $client->post(REGISTRATION, RegistrationForm::input());
        $received = registrationXPath((string) $client->get(REGISTRATION_RECEIVED)->assertOk()->getContent());

        return [$response->getStatusCode(), $response->headers->get('Location'), $response->getContent(), $received->evaluate('concat(//title, //main)')];
    };
    $first = $send();
    registrationClear();
    $existing = $lead ? EngineerLead::factory()->createOne(['name' => '前の人', 'email' => 'hanako@example.com'])->refresh() : null;
    if ($user) {
        User::factory()->createOne(['email' => 'hanako@example.com', 'role' => UserRole::Engineer]);
    }

    /** @var list<string> $queries */
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $second = $send();

    $reads = array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select')));
    expect($second)->toBe($first)
        ->and($reads)->toBe([
            // デモ中か（ExecPlan 040）は、フォームを受け付ける前・ロックの中・メールを送れる設定かを見るとき・メーラーを取り出して送るときに読む
            'select exists(select * from `demo_runs`) as `exists`',
            'select get_lock(?, ?)',
            'select exists(select * from `demo_runs`) as `exists`',
            'select count(*) as `aggregate` from `engineer_leads` where `created_at` > ?',
            'select exists(select * from `demo_runs`) as `exists`',
            'select release_lock(?)',
            'select exists(select * from `demo_runs`) as `exists`',
            // 応答の後に受付完了メールを送る処理（ExecPlan 033 U2）。どちらも、いま登録した行を id で読む
            'select exists(select * from `engineer_lead_mails` where `engineer_lead_mails`.`id` = ? and `result` = ?) as `exists`',
            'select exists(select * from `demo_runs`) as `exists`',
            'select `email` from `engineer_leads` where `engineer_leads`.`id` = ? limit 1',
            'select exists(select * from `demo_runs`) as `exists`',
            'select exists(select * from `demo_runs`) as `exists`',
            // 次に開いた画面の帯が、デモ中かを読む（ExecPlan 040 U1）
            'select exists(select * from `demo_runs`) as `exists`',
        ])
        ->and(EngineerLead::query()->count())->toBe($lead ? 2 : 1)
        ->and($existing?->fresh()?->getAttributes())->toBe($existing?->getAttributes());
})->with(['見込みだけ' => [true, false], 'User だけ' => [false, true], '両方' => [true, true]]);

test('[U2] 見えない欄が埋まった送信は、送れなかったと出て増えず、ほかの入力は残る。戻った画面では空になり、そのまま送れば登録できる', function () {
    $logs = registrationLogs();
    $client = new SessionClient;
    $html = registrationReturned($client, RegistrationForm::input(['entry_check' => 'https://spam.example']));

    expect(registrationErrors($html))->toBe(['送信できませんでした。入力した内容は登録していません。もう一度送ってください。続けて送れないときは、問い合わせ先（contact@example.com）へ連絡してください。'])
        ->and(EngineerLead::query()->count())->toBe(0)
        ->and(registrationFields($html))->toEqual(RegistrationForm::input());

    // もう一度断っても、同じ理由の警告は1時間に1回まで
    registrationReturned($client, RegistrationForm::input(['entry_check' => ['a']]));
    expect($logs->getArrayCopy())->toBe([['warning', '登録フォームの送信を断った: 人には見えない欄が埋まっていた', []]]);

    $client->post(REGISTRATION, registrationFields($html))->assertRedirect(url(REGISTRATION_RECEIVED));
    expect(EngineerLead::query()->count())->toBe(1);
});

/**
 * 同じ DB への、もう1本の接続。別の人の送信（別のプロセス）の代わりに使う。テストのトランザクションの外なので、足した行は自分で消す
 */
function registrationOtherConnection(): Connection
{
    config(['database.connections.registration-other' => config('database.connections.'.config()->string('database.default'))]);

    return DB::connection('registration-other');
}

/**
 * 登録の順番待ちのロックが空いているか（1 なら空き）
 */
function registrationLockIsFree(): mixed
{
    return registrationOtherConnection()->scalar('select is_free_lock(?)', [RegisterEngineerLead::mutexName()]);
}

/**
 * 上限か混雑で断られたことを確かめる: 429、文と問い合わせ先、入力の残り、ブラウザに残させない指定。入力はセッションに残らない
 *
 * @param  TestResponse<Response>  $response
 */
function registrationAssertRefused(SessionClient $client, TestResponse $response): void
{
    $response->assertTooManyRequests()->assertHeader('Cache-Control', 'no-store, private')->assertDontSee('登録を受け付けました');
    $html = (string) $response->getContent();
    expect(registrationErrors($html))->toBe([REGISTRATION_REFUSED])
        ->and(registrationFields($html))->toEqual(RegistrationForm::input());
    expect($client->storedSession())->not->toBe('')
        ->and($client->storedSession())->not->toContain('hanako');
    $client->get(REGISTRATION_RECEIVED)->assertRedirect(url(REGISTRATION));
}

test('[U2] 同じ IP から1時間に10件まで登録でき、11件目は 429。最初の登録から1時間でまた登録でき、別の IP は別に数え、入力の誤りは数えない', function () {
    $logs = registrationLogs();
    $client = new SessionClient('192.0.2.1');
    for ($i = 1; $i <= 10; $i++) {
        travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo')->addMinutes(5 * ($i - 1)));
        $client->post(REGISTRATION, RegistrationForm::input(['name' => '']))->assertRedirect(url(REGISTRATION));
        $client->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    }

    travelTo(CarbonImmutable::parse('2027-01-05 10:59:59', 'Asia/Tokyo'));
    registrationAssertRefused($client, $client->post(REGISTRATION, RegistrationForm::input()));
    registrationAssertRefused($client, $client->post(REGISTRATION, RegistrationForm::input()));
    expect(EngineerLead::query()->count())->toBe(10)
        ->and($logs->getArrayCopy())->toBe([['warning', '登録フォームの送信を断った: 同じ IP アドレスからの件数が上限に達した', []]]);

    (new SessionClient('192.0.2.2'))->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));

    travelTo(CarbonImmutable::parse('2027-01-05 11:00:01', 'Asia/Tokyo'));
    $client->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    expect(EngineerLead::query()->count())->toBe(12);
});

test('[U2] 直近の24時間の見込みが49件なら登録でき、50件なら、どの IP からも 429。24時間より前の分は数えない', function () {
    $logs = registrationLogs();
    registrationExisting(5, '2027-01-04 10:00:00');
    registrationExisting(49, '2027-01-04 10:00:01');

    (new SessionClient('192.0.2.1'))->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    foreach (['192.0.2.1', '192.0.2.2'] as $ip) {
        $client = new SessionClient($ip);
        registrationAssertRefused($client, $client->post(REGISTRATION, RegistrationForm::input()));
    }
    expect(EngineerLead::query()->count())->toBe(55)
        ->and($logs->getArrayCopy())->toBe([['warning', '登録フォームの送信を断った: 直近の24時間の件数が上限に達した', []]]);

    travelTo(CarbonImmutable::parse('2027-01-05 10:00:01', 'Asia/Tokyo'));
    (new SessionClient)->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
});

test('[U2] 49件のときに2つの送信が重なっても、50件を超えない。順番が来なかったほうは保存されない', function (int $stoppedSeconds) {
    registrationExisting(49);
    $register = app(RegisterEngineerLead::class);
    $content = ['name' => '山田 花子', 'email' => 'hanako@example.com', 'residence' => null, 'years_of_experience' => null, 'skills' => 'PHP', 'desired_work_style' => null, 'profile_text' => null];

    // 1つ目が件数を読んだ直後（保存の前）に、別の IP からの2つ目を、別の接続で割り込ませる
    $other = registrationOtherConnection();
    $second = null;
    $added = null;
    $started = false;
    DB::listen(function (QueryExecuted $query) use ($register, $content, $other, $stoppedSeconds, &$second, &$added, &$started): void {
        if ($started || ! str_starts_with($query->sql, 'select count(*)')) {
            return;
        }
        $started = true;
        travelTo(now()->addSeconds($stoppedSeconds));
        try {
            DB::usingConnection('registration-other', fn () => $register->handle($content, '192.0.2.2'));
        } catch (RegistrationRefusedException $exception) {
            $second = $exception->getMessage();
        } finally {
            // 別の接続から見える行は、確定した行だけ
            $added = $other->table('engineer_leads')->pluck('id')->all();
            if ($added !== []) {
                $other->table('engineer_leads')->whereIn('id', $added)->delete();
            }
        }
    });
    $register->handle($content, '192.0.2.1');

    expect($started)->toBeTrue()
        ->and(EngineerLead::query()->count())->toBe(50)
        ->and($added)->toBe([])
        ->and($second)->toBe('登録フォームの送信を断った: 同時の送信が続き、順番が来なかった');
})->with(['続けて' => [0], '1つ目が10分止まった後' => [600]]);

test('登録の順番待ちのロックは、保存の確定まで持ち、済むか断るか失敗すると外す', function () {
    $atCommit = null;
    Event::listen(TransactionCommitted::class, function () use (&$atCommit): void {
        $atCommit ??= registrationLockIsFree();
    });
    post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    expect($atCommit)->toBe(0)->and(registrationLockIsFree())->toBe(1);

    registrationExisting(49);
    post(REGISTRATION, RegistrationForm::input())->assertTooManyRequests();
    expect(registrationLockIsFree())->toBe(1);

    registrationClear();
    EngineerLead::creating(fn () => throw new RuntimeException('保存できない'));
    post(REGISTRATION, RegistrationForm::input())->assertInternalServerError();
    expect(registrationLockIsFree())->toBe(1);
});

test('登録の順番待ちのロックは、トランザクションの中で取る', function () {
    // 外で取ると、途中で接続が切れたときに Laravel がつなぎ直し、ロックの無いまま保存する
    $level = DB::transactionLevel();
    $levels = [];
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        if (str_starts_with($query->sql, 'select get_lock')) {
            $levels[] = $query->connection->transactionLevel();
        }
    });
    post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));

    expect($levels)->toBe([$level + 1]);
});

test('順番を待つあいだに、同じ IP の別の送信が上限に達したら、受け付けない', function () {
    $key = 'engineer-registration|'.hash('sha256', '127.0.0.1');
    DB::listen(function (QueryExecuted $query) use ($key): void {
        if (str_starts_with($query->sql, 'select get_lock')) {
            RateLimiter::increment($key, 3600, 10);
        }
    });
    post(REGISTRATION, RegistrationForm::input())->assertTooManyRequests();

    expect(EngineerLead::query()->count())->toBe(0);
});

test('同じ IP の上限に達した送信は、順番を待たずに断る。1時間が過ぎれば受け付ける', function () {
    $logs = registrationLogs();
    $client = new SessionClient('192.0.2.1');
    for ($i = 1; $i <= 10; $i++) {
        $client->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    }
    $waits = 0;
    DB::listen(function (QueryExecuted $query) use (&$waits): void {
        $waits += str_starts_with($query->sql, 'select get_lock') ? 1 : 0;
    });
    registrationAssertRefused($client, $client->post(REGISTRATION, RegistrationForm::input()));
    expect($waits)->toBe(0)
        ->and($logs->getArrayCopy())->toBe([['warning', '登録フォームの送信を断った: 同じ IP アドレスからの件数が上限に達した', []]]);

    travelTo(now()->addHour()->addSecond());
    $client->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    expect($waits)->toBe(1);
});

test('[U2] 順番が来なかった送信も 429 で、入力が残り、警告が残る', function () {
    $logs = registrationLogs();
    $other = registrationOtherConnection();
    expect($other->scalar('select get_lock(?, 0)', [RegisterEngineerLead::mutexName()]))->toBe(1);

    $client = new SessionClient;
    registrationAssertRefused($client, $client->post(REGISTRATION, RegistrationForm::input()));
    expect(EngineerLead::query()->count())->toBe(0)
        ->and($logs->getArrayCopy())->toBe([['warning', '登録フォームの送信を断った: 同時の送信が続き、順番が来なかった', []]]);
    $other->disconnect();
});

test('[U2] DB が保存を拒否すると、受け付けたと出さずに 500 になり、例外の文・元の例外・トレースとログに、送られた値と IP が入らない', function () {
    // スタックトレースに引数を残す設定（php.ini が無いときの既定）で確かめる
    $trace = ['zend.exception_ignore_args' => '0', 'zend.exception_string_param_max_len' => '15'];
    $saved = array_map(fn (string $name): string|false => ini_get($name), array_combine(array_keys($trace), array_keys($trace)));
    foreach ($trace as $name => $value) {
        expect(ini_set($name, $value))->not->toBeFalse();
    }
    /** @var ArrayObject<int, string> $logged */
    $logged = new ArrayObject;
    Event::listen(function (MessageLogged $event) use ($logged): void {
        $exception = $event->context['exception'] ?? null;
        $logged->append($event->message.($exception instanceof Throwable ? (string) $exception : ''));
    });
    // 保存の問い合わせだけを、送った値の入った QueryException で失敗させる
    EngineerLead::resolveConnection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_starts_with($query, 'insert into `engineer_leads`')) {
            DB::insert(str_replace('`engineer_leads`', '`missing_table`', $query), $bindings);
        }
    });

    try {
        $client = new SessionClient('192.0.2.1');
        $response = $client->post(REGISTRATION, RegistrationForm::input(['name' => 'Hanako', 'skills' => 'Cobol']));
    } finally {
        foreach ($saved as $name => $value) {
            ini_set($name, (string) $value);
        }
    }

    $response->assertInternalServerError();
    $text = implode("\n", $logged->getArrayCopy());
    expect($text)->toContain('見込みエンジニアを保存できなかった（SQLSTATE: ');
    foreach (['Hanako', 'hanako', 'Cobol', '東京都', '週4日', '3月から', '192.0.2.1'] as $value) {
        expect($text)->not->toContain($value);
    }
    expect(EngineerLead::query()->count())->toBe(0);
    $client->get(REGISTRATION_RECEIVED)->assertRedirect(url(REGISTRATION));
});

test('[U2] 回数を数えられなければ、保存も取り消す', function () {
    Event::listen(WritingKey::class, function (WritingKey $event): void {
        if (EngineerLead::query()->exists()) {
            throw new RuntimeException('キャッシュに書けない');
        }
    });

    post(REGISTRATION, RegistrationForm::input())->assertInternalServerError();
    expect(EngineerLead::query()->count())->toBe(0);
});

/**
 * ブラウザに残させず、ほかのサイトのページへの埋め込みを拒否し、送った値が URL に入らない画面であることを確かめる
 *
 * @param  TestResponse<Response>  $response
 */
function registrationAssertProtected(TestResponse $response): void
{
    $response->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'");
}

test('[U2] フォーム・誤りで戻った画面・429・受付の画面は、どれもブラウザに残させず、ほかのサイトへの埋め込みを拒否し、URL に送った値が入らない', function () {
    $client = new SessionClient;
    $form = $client->get(REGISTRATION)->assertOk();
    registrationAssertProtected($form);
    // 送信が GET だと、送った値が URL に入る
    expect(registrationXPath((string) $form->getContent())->evaluate('string(//form/@method)'))->toBe('POST');

    // 移る先は、値の付かない URL と完全に一致する
    $client->post(REGISTRATION, RegistrationForm::input(['name' => '']))->assertRedirect(url(REGISTRATION));
    registrationAssertProtected($client->get(REGISTRATION)->assertOk()->assertSee('hanako@example.com'));

    $client->post(REGISTRATION, RegistrationForm::input())->assertRedirect(url(REGISTRATION_RECEIVED));
    registrationAssertProtected($client->get(REGISTRATION_RECEIVED)->assertOk());

    registrationExisting(RegisterEngineerLead::DAILY_LIMIT);
    $refused = $client->post(REGISTRATION, RegistrationForm::input())->assertTooManyRequests()->assertHeaderMissing('Location');
    registrationAssertProtected($refused);
    expect(registrationAction((string) $refused->getContent()))->toBe(url(REGISTRATION));
});

test('見込みに IP アドレスの列を持たない', function () {
    expect(array_filter(Schema::getColumnListing('engineer_leads'), fn (string $column): bool => str_contains($column, 'ip_') || $column === 'ip'))->toBe([]);
});

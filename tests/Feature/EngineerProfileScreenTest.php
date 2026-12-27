<?php

use App\Actions\RegisterSkillSheet;
use App\Enums\UserRole;
use App\Http\Controllers\Engineer\ProfileController;
use App\Models\Engineer;
use App\Models\SkillSheet;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

// エンジニア本人の「プロフィール」と、スキルシートの登録の画面（ExecPlan 018 U1。ui-and-screen-design.md「3.1」、open-questions.md「2.4」）。
// Policy そのものは EngineerPolicyTest、ナビゲーションの今の項目は NavigationTest

uses(RefreshDatabase::class);

const PROFILE_PATH = '/engineer/profile';
const PROFILE_CREATE_PATH = '/engineer/profile/skill-sheet/create';
const PROFILE_STORE_PATH = '/engineer/profile/skill-sheet';

/** 登録の入口の文字 */
const PROFILE_ENTRY = 'スキルシートを登録する';

const PROFILE_INPUT = [
    'skills' => "PHP 10年\nLaravel 5年",
    'ai_skills' => "Claude Code を毎日使う\nテストの下書きに活用",
    'experience' => "決済基盤の開発\n3人のチームのリード",
];

/** エスケープの要る文字 */
const PROFILE_MARKUP = '<b>太字</b> "引用" & 記号 </textarea>';

/**
 * エンジニアを作り、そのユーザーでログインする
 */
function profileLogin(): Engineer
{
    $engineer = Engineer::factory()->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

/**
 * 全員のスキルシート（持ち主の id と3つの内容）
 *
 * @return list<array<string, mixed>>
 */
function profileRows(): array
{
    return array_values(SkillSheet::query()->orderBy('id')->get()
        ->map(fn (SkillSheet $sheet): array => $sheet->only(['engineer_id', 'skills', 'ai_skills', 'experience']))
        ->all());
}

/**
 * 登録の画面から送り、移った先の画面まで開く
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function profileSubmit(array $input): TestResponse
{
    return from(PROFILE_CREATE_PATH)->followingRedirects()->post(PROFILE_STORE_PATH, $input)->assertOk();
}

/**
 * 本文の枠の中の、XPath に当たる要素の文字（並び順。前後の空白も残す）
 *
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function profileTexts(TestResponse $response, string $expression): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$expression) ?: [] as $node) {
        $texts[] = $node instanceof DOMNode ? $node->textContent : '';
    }

    return $texts;
}

/**
 * 画面に出ている保存済みの内容（スキル・AIスキル・経験の順）
 *
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function profileContent(TestResponse $response): array
{
    return profileTexts($response, '//dd');
}

test('未登録なら、その旨と登録への入口が出る', function () {
    profileLogin();

    $response = get(PROFILE_PATH)->assertOk()
        ->assertSee('<title>プロフィール</title>', false)
        ->assertSee('スキルシートはまだ登録されていません。')
        ->assertSee('href="'.url(PROFILE_CREATE_PATH).'"', false)
        ->assertSee(PROFILE_ENTRY)
        ->assertDontSee('準備中');
    PageHeading::assertOne((string) $response->getContent(), 'プロフィール');
});

test('登録の画面は、3つの欄と、書く目安を、欄に結び付けて出す', function () {
    profileLogin();

    $response = get(PROFILE_CREATE_PATH)->assertOk()->assertDontSee('role="alert"', false);

    PageHeading::assertOne((string) $response->getContent(), 'スキルシートの登録');
    expect(profileTexts($response, '//form[@method="POST"][@action="'.url(PROFILE_STORE_PATH).'"]//label/span'))
        ->toBe(['スキル', 'AIスキル（任意）', '経験（任意）'])
        ->and(profileTexts($response, '//*[@id=//textarea[@name="skills"]/@aria-describedby]')[0] ?? '')
        ->toContain('経験年数')->toContain('得意領域')
        ->and(profileTexts($response, '//*[@id=//textarea[@name="ai_skills"]/@aria-describedby]')[0] ?? '')
        ->toContain('使用ツール')->toContain('活用レベル')->toContain('具体的な活用事例')
        ->and(profileTexts($response, '//form//input[@name="_token"]'))->toHaveCount(1);
});

test('登録すると「プロフィール」へ移り、保存したことと3つの内容が改行を保って出て、持ち主は本人になる', function () {
    $engineer = profileLogin();

    post(PROFILE_STORE_PATH, PROFILE_INPUT)->assertRedirect(PROFILE_PATH);

    expect(profileRows())->toBe([['engineer_id' => $engineer->id, ...PROFILE_INPUT]]);
    $response = get(PROFILE_PATH)->assertOk()
        ->assertSee('スキルシートを登録しました。')
        // 登録済みなら、登録への入口は出ない
        ->assertDontSee(PROFILE_ENTRY)
        ->assertDontSee(PROFILE_CREATE_PATH);
    expect(profileContent($response))->toBe(array_values(PROFILE_INPUT))
        ->and(substr_count((string) $response->getContent(), 'whitespace-pre-line'))->toBe(3);
});

test('ブラウザが送る CRLF の改行は、LF に揃えて保存する', function () {
    profileLogin();

    post(PROFILE_STORE_PATH, str_replace("\n", "\r\n", PROFILE_INPUT))->assertRedirect(PROFILE_PATH);

    expect(SkillSheet::query()->sole()->only(array_keys(PROFILE_INPUT)))->toBe(PROFILE_INPUT);
});

test('スキルだけでも登録でき、空か空白だけの任意の欄は null で保存されて「未登録」と出る', function (string $empty) {
    profileLogin();

    $response = profileSubmit(['skills' => 'PHP', 'ai_skills' => $empty, 'experience' => $empty]);

    expect(SkillSheet::query()->sole()->only(array_keys(PROFILE_INPUT)))->toBe(['skills' => 'PHP', 'ai_skills' => null, 'experience' => null])
        ->and(profileContent($response))->toBe(['PHP', '未登録', '未登録']);
})->with(['空' => '', '空白だけ' => " \r\n　"]);

test('誤りの入力は、その欄に結び付いた誤りになり、保存されず、ほかの欄に入れた文が残る', function (string $field, mixed $value, string $message) {
    profileLogin();

    $response = profileSubmit([...PROFILE_INPUT, $field => $value]);

    expect(SkillSheet::query()->count())->toBe(0)
        ->and(profileTexts($response, '//*[@role="alert"]'))->toBe([$message])
        ->and(profileTexts($response, "//textarea[@name='{$field}'][@aria-invalid='true'][contains(@aria-describedby, 'error-{$field}')]"))->toHaveCount(1)
        ->and(profileTexts($response, "//*[@id='error-{$field}']"))->toBe([$message]);
    foreach (array_diff_key(PROFILE_INPUT, [$field => true]) as $other => $text) {
        expect(profileTexts($response, "//textarea[@name='{$other}']"))->toBe([$text]);
    }
})->with([
    'スキルが空' => ['skills', '', 'スキルを入力してください。'],
    'スキルが空白だけ' => ['skills', " \r\n　", 'スキルを入力してください。'],
    'スキルが上限より1文字長い' => ['skills', str_repeat('あ', 16001), 'スキルは 16000 文字以内で入力してください。'],
    'スキルが文字列でない' => ['skills', ['配列'], 'スキルは文字列で入力してください。'],
    'AIスキルが上限より1文字長い' => ['ai_skills', str_repeat('あ', 16001), 'AIスキルは 16000 文字以内で入力してください。'],
    'AIスキルが文字列でない' => ['ai_skills', ['配列'], 'AIスキルは文字列で入力してください。'],
    '経験が上限より1文字長い' => ['experience', str_repeat('あ', 16001), '経験は 16000 文字以内で入力してください。'],
    '経験が文字列でない' => ['experience', ['配列'], '経験は文字列で入力してください。'],
]);

test('欄のキーを省いた送信は拒否する', function (string $field, string $message) {
    profileLogin();

    profileSubmit(array_diff_key(PROFILE_INPUT, [$field => true]))->assertSee($message);

    expect(SkillSheet::query()->count())->toBe(0);
})->with([
    'スキル' => ['skills', 'スキルを入力してください。'],
    'AIスキル' => ['ai_skills', 'AIスキルの欄がありません。'],
    '経験' => ['experience', '経験の欄がありません。'],
]);

test('どの欄も、4バイトの文字で上限ちょうどまで保存でき、読み直した値が同じになる。CRLF の改行は1文字に数える', function () {
    profileLogin();
    $text = "😀\n".str_repeat('😀', 15998);
    expect(mb_strlen($text))->toBe(16000);

    post(PROFILE_STORE_PATH, array_fill_keys(array_keys(PROFILE_INPUT), str_replace("\n", "\r\n", $text)))->assertRedirect(PROFILE_PATH);

    expect(SkillSheet::query()->sole()->only(array_keys(PROFILE_INPUT)) === array_fill_keys(array_keys(PROFILE_INPUT), $text))->toBeTrue();
});

test('同じ内容で2回続けて送ると、2回目も保存できたときと同じ画面になり、1件のまま', function (array $input) {
    /** @var array<string, string> $input */
    $engineer = profileLogin();

    $first = profileSubmit($input);
    $rows = profileRows();
    $second = profileSubmit($input)->assertSee('スキルシートを登録しました。')->assertDontSee('role="alert"', false);

    expect(profileTexts($second, ''))->toBe(profileTexts($first, ''))
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['engineer_id'])->toBe($engineer->id)
        ->and(profileRows())->toBe($rows);
})->with([
    '3つの欄' => [PROFILE_INPUT],
    'スキルだけ' => [['skills' => 'PHP', 'ai_skills' => '', 'experience' => '']],
]);

test('別の画面で先に登録されていると、違う内容の登録は拒否され、先の内容が残り、登録済みの内容と送った内容が並ぶ', function () {
    profileLogin();
    get(PROFILE_CREATE_PATH)->assertOk();
    $late = ['skills' => '後から送ったスキル', 'ai_skills' => '後から送ったAIスキル', 'experience' => ''];

    profileSubmit(PROFILE_INPUT);
    $before = profileRows();
    $response = profileSubmit($late)->assertDontSee('スキルシートを登録しました。');

    expect(profileRows())->toBe($before)
        ->and(profileTexts($response, '//*[@id="error-'.ProfileController::STALE_ERROR.'"][@role="alert"]'))->toBe([RegisterSkillSheet::ALREADY_REGISTERED])
        ->and(profileContent($response))->toBe(array_values(PROFILE_INPUT))
        ->and(profileTexts($response, '//textarea'))->toBe(array_values($late));
});

test('任意の欄だけが違う登録も、先に登録されていれば拒否する', function (string $field) {
    profileLogin();
    profileSubmit(PROFILE_INPUT);
    $before = profileRows();

    profileSubmit([...PROFILE_INPUT, $field => ''])->assertSee(RegisterSkillSheet::ALREADY_REGISTERED);

    expect(profileRows())->toBe($before);
})->with(['ai_skills', 'experience']);

test('登録済みの人が登録の画面を開くと、「プロフィール」へ送られる', function () {
    SkillSheet::factory()->for(profileLogin())->createOne();

    get(PROFILE_CREATE_PATH)->assertRedirect(PROFILE_PATH);
});

test('ほかのエンジニアの engineer_id を足して送っても、持ち主は本人で、その人の「プロフィール」に出ない', function () {
    $other = Engineer::factory()->createOne();
    $engineer = profileLogin();

    post(PROFILE_STORE_PATH, [...PROFILE_INPUT, 'engineer_id' => $other->id])->assertRedirect(PROFILE_PATH);

    expect(profileRows())->toBe([['engineer_id' => $engineer->id, ...PROFILE_INPUT]]);
    actingAs($other->user()->sole());
    get(PROFILE_PATH)->assertOk()->assertSee('スキルシートはまだ登録されていません。')->assertDontSee('PHP 10年');
});

test('オーナー・エージェント・クライアント担当者は、「プロフィール」と登録の画面・送信のどれも 403 で、保存されない', function (UserRole $role) {
    actingAs(User::factory()->createOne(['role' => $role]));

    get(PROFILE_PATH)->assertForbidden();
    get(PROFILE_CREATE_PATH)->assertForbidden();
    post(PROFILE_STORE_PATH, PROFILE_INPUT)->assertForbidden();

    expect(SkillSheet::query()->count())->toBe(0);
})->with([UserRole::Owner, UserRole::Agent, UserRole::ClientContact]);

test('未ログインは、「プロフィール」と登録の画面・送信のどれも、ログイン画面へ送られる', function () {
    get(PROFILE_PATH)->assertRedirect('/login');
    get(PROFILE_CREATE_PATH)->assertRedirect('/login');
    post(PROFILE_STORE_PATH, PROFILE_INPUT)->assertRedirect('/login');

    expect(SkillSheet::query()->count())->toBe(0);
});

test('Engineer の無いエンジニアは、「プロフィール」は開けるが登録への入口が無く、登録の画面と送信は 403', function () {
    actingAs(User::factory()->engineerRoleOnly()->createOne());

    get(PROFILE_PATH)->assertOk()
        ->assertSee('エンジニアとしての登録がまだ無いので、スキルシートは登録できません。')
        ->assertDontSee(PROFILE_ENTRY)
        ->assertDontSee(PROFILE_CREATE_PATH);
    get(PROFILE_CREATE_PATH)->assertForbidden();
    // 権限は、入力の検査より先に見る
    post(PROFILE_STORE_PATH, [])->assertForbidden();
    post(PROFILE_STORE_PATH, PROFILE_INPUT)->assertForbidden();

    expect(SkillSheet::query()->count())->toBe(0);
});

test('Policy が拒否すると、エンジニアでも、登録の画面と送信は 403 で、保存されない', function () {
    profileLogin();
    Gate::before(fn (): bool => false);

    get(PROFILE_CREATE_PATH)->assertForbidden();
    post(PROFILE_STORE_PATH, PROFILE_INPUT)->assertForbidden();

    expect(SkillSheet::query()->count())->toBe(0);
});

test('HTML の記号を含む内容は、「プロフィール」・誤りで戻った入力欄・エージェント用の詳細のどこでも、文字として出る', function () {
    $engineer = profileLogin();
    $input = array_fill_keys(array_keys(PROFILE_INPUT), PROFILE_MARKUP);

    // 誤りで戻った入力欄（1つの欄を誤りにして、ほかの2つを見る）
    foreach (['skills' => '', 'ai_skills' => str_repeat('あ', 16001)] as $field => $invalid) {
        $form = profileSubmit([...$input, $field => $invalid])->assertDontSee('<b>', false);
        foreach (array_diff(array_keys($input), [$field]) as $other) {
            expect(profileTexts($form, "//textarea[@name='{$other}']"))->toBe([PROFILE_MARKUP]);
        }
    }

    $profile = profileSubmit($input)->assertDontSee('<b>', false);
    expect(profileContent($profile))->toBe(array_values($input));

    // 先に登録されていて拒否された画面
    $stale = profileSubmit([...$input, 'experience' => '別の経験 '.PROFILE_MARKUP])->assertDontSee('<b>', false);
    expect(profileContent($stale))->toBe(array_values($input))
        ->and(profileTexts($stale, "//textarea[@name='experience']"))->toBe(['別の経験 '.PROFILE_MARKUP]);

    actingAs(User::factory()->agent()->createOne());
    $detail = get(route('agent.engineers.show', $engineer))->assertOk()->assertDontSee('<b>', false);
    expect(array_slice(profileContent($detail), -3))->toBe(array_values($input));
});

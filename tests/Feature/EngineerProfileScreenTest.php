<?php

use App\Actions\SaveSkillSheet;
use App\Enums\UserRole;
use App\Http\Controllers\Engineer\ProfileController;
use App\Models\Engineer;
use App\Models\SkillSheet;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\withSession;

// エンジニア本人の「プロフィール」と、スキルシートの登録・編集の画面（ExecPlan 018 U1・U2。ui-and-screen-design.md「3.1」、open-questions.md「2.4」）。
// Policy そのものは EngineerPolicyTest、ナビゲーションの今の項目は NavigationTest

uses(RefreshDatabase::class);

const PROFILE_PATH = '/engineer/profile';
const PROFILE_CREATE_PATH = '/engineer/profile/skill-sheet/create';
const PROFILE_STORE_PATH = '/engineer/profile/skill-sheet';
const PROFILE_EDIT_PATH = '/engineer/profile/skill-sheet/edit';
const PROFILE_UPDATE_PATH = '/engineer/profile/skill-sheet';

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
        ->and(profileTexts($response, '//*[@id="error-'.ProfileController::STALE_ERROR.'"][@role="alert"]'))->toBe([SaveSkillSheet::STALE])
        ->and(profileContent($response))->toBe(array_values(PROFILE_INPUT))
        ->and(profileTexts($response, '//textarea'))->toBe(array_values($late));
});

test('任意の欄だけが違う登録も、先に登録されていれば拒否する', function (string $field) {
    profileLogin();
    profileSubmit(PROFILE_INPUT);
    $before = profileRows();

    profileSubmit([...PROFILE_INPUT, $field => ''])->assertSee(SaveSkillSheet::STALE);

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

// ---- 編集（U2） ----

/**
 * スキルシートを登録済みのエンジニアを作り、そのユーザーでログインする
 *
 * @param  array<string, ?string>  $content
 */
function profileLoginWithSheet(array $content = PROFILE_INPUT): Engineer
{
    $engineer = profileLogin();
    SkillSheet::factory()->for($engineer)->createOne($content);

    return $engineer;
}

/**
 * 画面の隠し欄にある、画面に見せた内容（登録か編集の画面）
 *
 * @param  TestResponse<Response>  $response
 */
function profileOpenedKey(TestResponse $response): string
{
    $keys = profileTexts($response, '//form//input[@name="opened_content"]/@value');
    expect($keys)->toHaveCount(1);

    return $keys[0] ?? '';
}

/**
 * 編集の画面を今開いたときに、隠し欄に入る値
 */
function profileOpenEdit(): string
{
    return profileOpenedKey(get(PROFILE_EDIT_PATH)->assertOk());
}

/**
 * 編集の画面から送り、移った先の画面まで開く
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function profileUpdate(string $openedKey, array $input): TestResponse
{
    return from(PROFILE_EDIT_PATH)->followingRedirects()->put(PROFILE_UPDATE_PATH, [...$input, 'opened_content' => $openedKey])->assertOk();
}

/**
 * 変更が先に入ったと知らせる画面か（今の内容と、送った内容の入った入力欄が並ぶ）
 *
 * @param  TestResponse<Response>  $response
 * @param  array<string, string>  $current
 * @param  array<string, string>  $sent
 */
function profileAssertStale(TestResponse $response, array $current, array $sent): void
{
    PageHeading::assertOne((string) $response->getContent(), 'スキルシートの編集');
    expect(profileTexts($response, '//*[@id="error-'.ProfileController::STALE_ERROR.'"][@role="alert"]'))->toBe([SaveSkillSheet::STALE])
        ->and(profileContent($response))->toBe(array_values($current))
        ->and(profileTexts($response, '//textarea'))->toBe(array_values($sent));
}

const PROFILE_FIRST = ['skills' => '先に保存したスキル', 'ai_skills' => '先に保存したAIスキル', 'experience' => '先に保存した経験'];
const PROFILE_LATE = ['skills' => '後から送ったスキル', 'ai_skills' => '', 'experience' => '後から送った経験'];

/** PROFILE_LATE が保存された形 */
const PROFILE_LATE_SAVED = ['skills' => '後から送ったスキル', 'ai_skills' => null, 'experience' => '後から送った経験'];

test('編集の画面に今の内容が入っていて、スキルを変えAIスキルを空にして保存すると、本人・エージェント・オーナーの画面に同じ内容が出る', function () {
    $engineer = profileLoginWithSheet();
    get(PROFILE_PATH)->assertOk()->assertSee('href="'.url(PROFILE_EDIT_PATH).'"', false)->assertSee('スキルシートを編集する');

    $form = get(PROFILE_EDIT_PATH)->assertOk()->assertDontSee('role="alert"', false);
    PageHeading::assertOne((string) $form->getContent(), 'スキルシートの編集');
    expect(profileTexts($form, '//form[@method="POST"][@action="'.url(PROFILE_UPDATE_PATH).'"]//textarea'))->toBe(array_values(PROFILE_INPUT))
        ->and(profileTexts($form, '//form//input[@name="_method"]/@value'))->toBe(['PUT'])
        ->and(profileTexts($form, '//form//input[@name="_token"]'))->toHaveCount(1)
        // 今の内容を別に並べるのは、変更が先に入ったときだけ
        ->and(profileContent($form))->toBe([]);

    $response = profileUpdate(profileOpenedKey($form), [...PROFILE_INPUT, 'skills' => "Go 2年\nPHP 11年", 'ai_skills' => ''])
        ->assertSee('<title>プロフィール</title>', false)
        ->assertSee('スキルシートを保存しました。');

    $shown = ["Go 2年\nPHP 11年", '未登録', PROFILE_INPUT['experience']];
    expect(profileContent($response))->toBe($shown)
        ->and(profileRows())->toBe([['engineer_id' => $engineer->id, 'skills' => "Go 2年\nPHP 11年", 'ai_skills' => null, 'experience' => PROFILE_INPUT['experience']]]);
    foreach ([UserRole::Agent, UserRole::Owner] as $role) {
        actingAs(User::factory()->createOne(['role' => $role]));
        expect(array_slice(profileContent(get(route('agent.engineers.show', $engineer))->assertOk()), -3))->toBe($shown);
    }
});

test('編集の誤りの入力は、その欄に結び付いた誤りになり、保存済みの内容は変わらず、ほかの欄に入れた文が残る', function (string $field, mixed $value, string $message) {
    profileLoginWithSheet();
    $before = profileRows();

    $response = profileUpdate(profileOpenEdit(), [...PROFILE_FIRST, $field => $value]);

    PageHeading::assertOne((string) $response->getContent(), 'スキルシートの編集');
    expect(profileRows())->toBe($before)
        ->and(profileTexts($response, '//*[@role="alert"]'))->toBe([$message])
        ->and(profileTexts($response, "//textarea[@name='{$field}'][@aria-invalid='true'][contains(@aria-describedby, 'error-{$field}')]"))->toHaveCount(1)
        ->and(profileTexts($response, "//*[@id='error-{$field}']"))->toBe([$message]);
    foreach (array_diff_key(PROFILE_FIRST, [$field => true]) as $other => $text) {
        expect(profileTexts($response, "//textarea[@name='{$other}']"))->toBe([$text]);
    }

    // 直して送れば、そのまま通る
    profileUpdate(profileOpenedKey($response), PROFILE_FIRST)->assertSee('スキルシートを保存しました。');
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

test('編集でも、欄のキーを省いた送信は拒否する', function (string $field, string $message) {
    profileLoginWithSheet();
    $before = profileRows();

    profileUpdate(profileOpenEdit(), array_diff_key(PROFILE_FIRST, [$field => true]))->assertSee($message);

    expect(profileRows())->toBe($before);
})->with([
    'スキル' => ['skills', 'スキルを入力してください。'],
    'AIスキル' => ['ai_skills', 'AIスキルの欄がありません。'],
    '経験' => ['experience', '経験の欄がありません。'],
]);

test('編集でも、どの欄も4バイトの文字で上限ちょうどまで保存できる', function () {
    profileLoginWithSheet();
    $text = "😀\n".str_repeat('😀', 15998);

    put(PROFILE_UPDATE_PATH, [...array_fill_keys(array_keys(PROFILE_INPUT), str_replace("\n", "\r\n", $text)), 'opened_content' => profileOpenEdit()])
        ->assertRedirect(PROFILE_PATH);

    expect(SkillSheet::query()->sole()->only(array_keys(PROFILE_INPUT)) === array_fill_keys(array_keys(PROFILE_INPUT), $text))->toBeTrue();
});

test('2つの画面で編集を開くと、後の保存は拒否され、今の内容と送った内容が並び、その画面からもう一度保存すると通る', function () {
    $engineer = profileLoginWithSheet();
    $opened = profileOpenEdit();

    profileUpdate($opened, PROFILE_FIRST)->assertSee('スキルシートを保存しました。');
    $stale = profileUpdate($opened, PROFILE_LATE)->assertDontSee('スキルシートを保存しました。');

    expect(profileRows())->toBe([['engineer_id' => $engineer->id, ...PROFILE_FIRST]]);
    profileAssertStale($stale, PROFILE_FIRST, PROFILE_LATE);

    profileUpdate(profileOpenedKey($stale), PROFILE_LATE)->assertSee('スキルシートを保存しました。');
    expect(profileRows())->toBe([['engineer_id' => $engineer->id, ...PROFILE_LATE_SAVED]]);
});

test('拒否された画面を見ている間にさらに変わっていたら、もう一度の保存も拒否し、その時点の今の内容を見せる', function () {
    profileLoginWithSheet();
    $opened = profileOpenEdit();
    profileUpdate($opened, PROFILE_FIRST);
    $stale = profileUpdate($opened, PROFILE_LATE);
    $second = [...PROFILE_FIRST, 'experience' => 'さらに変えた経験'];
    profileUpdate(profileOpenEdit(), $second);
    $before = profileRows();

    $again = profileUpdate(profileOpenedKey($stale), PROFILE_LATE);

    expect(profileRows())->toBe($before);
    profileAssertStale($again, $second, PROFILE_LATE);
});

test('任意の欄だけが先に変わっていても、編集を拒否する', function (string $field) {
    profileLoginWithSheet();
    $opened = profileOpenEdit();
    profileUpdate($opened, [...PROFILE_INPUT, $field => '']);
    $before = profileRows();

    profileUpdate($opened, PROFILE_LATE)->assertSee(SaveSkillSheet::STALE);

    expect(profileRows())->toBe($before);
})->with(['ai_skills', 'experience']);

test('入力の誤りで戻る間に先に変わっていたら、その画面で今の内容を見せ、見せた後の保存は通る', function () {
    $engineer = profileLoginWithSheet();
    $opened = profileOpenEdit();
    profileUpdate($opened, PROFILE_FIRST);

    $response = profileUpdate($opened, [...PROFILE_LATE, 'skills' => ''])->assertSee('スキルを入力してください。');

    profileAssertStale($response, PROFILE_FIRST, [...PROFILE_LATE, 'skills' => '']);
    profileUpdate(profileOpenedKey($response), PROFILE_LATE)->assertSee('スキルシートを保存しました。');
    expect(profileRows())->toBe([['engineer_id' => $engineer->id, ...PROFILE_LATE_SAVED]]);
});

test('拒否された画面を開き直すと、入力した文の無い、今の内容の入った編集の画面になる', function () {
    profileLoginWithSheet();
    $opened = profileOpenEdit();
    profileUpdate($opened, PROFILE_FIRST);
    profileUpdate($opened, PROFILE_LATE)->assertSee(SaveSkillSheet::STALE);

    $reloaded = get(PROFILE_EDIT_PATH)->assertOk()->assertDontSee('role="alert"', false);

    expect(profileTexts($reloaded, '//textarea'))->toBe(array_values(PROFILE_FIRST));
});

test('画面に見せた内容の欄が無いか文字列でなければ、変更が先に入ったときと同じに扱い、もう一度の保存は通る', function (array $extra) {
    /** @var array<string, mixed> $extra */
    profileLoginWithSheet();
    $before = profileRows();

    $response = from(PROFILE_EDIT_PATH)->followingRedirects()->put(PROFILE_UPDATE_PATH, [...PROFILE_LATE, ...$extra])->assertOk();

    expect(profileRows())->toBe($before);
    profileAssertStale($response, PROFILE_INPUT, PROFILE_LATE);
    profileUpdate(profileOpenedKey($response), PROFILE_LATE)->assertSee('スキルシートを保存しました。');
})->with([
    '無い' => [[]],
    '空' => [['opened_content' => '']],
    '配列' => [['opened_content' => ['x']]],
    '未登録の画面の値' => [['opened_content' => 'unregistered']],
]);

test('未登録のうちに開いた登録の画面から、別の画面での登録の後に違う内容を送ると、今の内容と送った内容が並び、もう一度保存すると1件のまま変わる', function () {
    $engineer = profileLogin();
    $opened = profileOpenedKey(get(PROFILE_CREATE_PATH)->assertOk());
    profileSubmit([...PROFILE_FIRST, 'opened_content' => $opened]);

    $stale = profileSubmit([...PROFILE_LATE, 'opened_content' => $opened])->assertDontSee('スキルシートを登録しました。');

    expect(profileRows())->toBe([['engineer_id' => $engineer->id, ...PROFILE_FIRST]]);
    profileAssertStale($stale, PROFILE_FIRST, PROFILE_LATE);

    profileUpdate(profileOpenedKey($stale), PROFILE_LATE)->assertSee('スキルシートを保存しました。');
    expect(profileRows())->toBe([['engineer_id' => $engineer->id, ...PROFILE_LATE_SAVED]]);
});

test('登録の画面の送信は、今の内容の「画面に見せた内容」を足しても、登録済みの内容を変えない', function () {
    profileLoginWithSheet();
    $before = profileRows();

    profileSubmit([...PROFILE_LATE, 'opened_content' => profileOpenEdit()])->assertSee(SaveSkillSheet::STALE);

    expect(profileRows())->toBe($before);
});

test('登録の入力の誤りで戻る間に別の画面で登録されていたら、入力した文と誤りを持って編集の画面へ移る', function () {
    profileLogin();
    $opened = profileOpenedKey(get(PROFILE_CREATE_PATH)->assertOk());
    profileSubmit(PROFILE_FIRST);

    $response = profileSubmit([...PROFILE_LATE, 'skills' => '', 'opened_content' => $opened])->assertSee('スキルを入力してください。');

    profileAssertStale($response, PROFILE_FIRST, [...PROFILE_LATE, 'skills' => '']);
});

test('ほかの画面の直前の入力が残っていても、登録済みの人に登録の画面を出さず、編集の画面には今の内容が入る', function () {
    profileLoginWithSheet();
    $other = ['_old_input' => ['reason' => '時刻の誤り'], '_flash' => ['old' => [], 'new' => ['_old_input']]];

    withSession($other)->get(PROFILE_CREATE_PATH)->assertRedirect(PROFILE_PATH);
    $form = withSession($other)->get(PROFILE_EDIT_PATH)->assertOk()->assertDontSee('role="alert"', false);

    expect(profileTexts($form, '//textarea'))->toBe(array_values(PROFILE_INPUT));
});

test('同じ編集を2回続けて送ると、2回目も保存できたときと同じ画面になる', function () {
    profileLoginWithSheet();
    $opened = profileOpenEdit();

    $first = profileUpdate($opened, PROFILE_LATE)->assertSee('スキルシートを保存しました。');
    $rows = profileRows();
    $second = profileUpdate($opened, PROFILE_LATE)->assertDontSee('role="alert"', false);

    expect(profileTexts($second, ''))->toBe(profileTexts($first, ''))
        ->and($rows)->toHaveCount(1)
        ->and(profileRows())->toBe($rows);
});

test('LF の改行・前後の空白・空の欄のある保存済みの内容を、変えずにブラウザの改行で送っても、変更が先に入ったとは扱わない', function (array $content) {
    /** @var array<string, ?string> $content */
    profileLoginWithSheet($content);
    $form = get(PROFILE_EDIT_PATH)->assertOk();
    $input = array_combine(array_keys(PROFILE_INPUT), profileTexts($form, '//textarea'));

    profileUpdate(profileOpenedKey($form), str_replace("\n", "\r\n", $input))
        ->assertSee('スキルシートを保存しました。')
        ->assertDontSee('role="alert"', false);

    expect(SkillSheet::query()->count())->toBe(1);
})->with([
    'LF の改行' => [PROFILE_INPUT],
    '任意の欄が null' => [['skills' => "PHP\nGo", 'ai_skills' => null, 'experience' => null]],
    '前後の空白と CRLF（この画面の外で入れた値）' => [['skills' => "  PHP\r\nGo \n", 'ai_skills' => '', 'experience' => ' 経験 ']],
]);

test('登録と編集は、自分のトランザクションだけを始め、エンジニアの行のロック、スキルシートの読み取り、保存の順に行う', function (bool $registered, string $write) {
    $engineer = $registered ? profileLoginWithSheet() : profileLogin();
    $opened = $registered ? profileOpenEdit() : '';
    $begun = 0;
    $queries = [];
    Event::listen(TransactionBeginning::class, function () use (&$begun, &$queries): void {
        $begun++;
        // 見るのは、操作のトランザクションの中の問い合わせだけ（権限の判定は、その前に読む）
        $queries = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = [$query->sql, $query->bindings];
    });

    $response = $registered
        ? put(PROFILE_UPDATE_PATH, [...PROFILE_LATE, 'opened_content' => $opened])
        : post(PROFILE_STORE_PATH, PROFILE_LATE);
    $response->assertRedirect(PROFILE_PATH);

    $sql = array_column($queries, 0);
    expect($begun)->toBe(1)
        ->and($sql)->toHaveCount(3)
        ->and($sql[0] ?? '')->toContain('from `engineers`')->toContain('for update')
        ->and($queries[0][1] ?? null)->toBe([$engineer->id])
        ->and($sql[1] ?? '')->toStartWith('select')->toContain('from `skill_sheets`')
        ->and($sql[2] ?? '')->toContain($write);
})->with([
    '登録' => [false, 'insert into `skill_sheets`'],
    '編集' => [true, 'update `skill_sheets`'],
]);

test('権限の判定でスキルシートを読んだ後、ロックの前に入った別の画面の保存も、上書きしない', function (bool $registered) {
    $engineer = $registered ? profileLoginWithSheet() : profileLogin();
    $opened = $registered ? profileOpenEdit() : '';
    $interrupted = false;
    DB::listen(function (QueryExecuted $query) use (&$interrupted, $engineer): void {
        if (! $interrupted && str_contains($query->sql, 'from `skill_sheets`')) {
            $interrupted = true;
            DB::table('skill_sheets')->updateOrInsert(['engineer_id' => $engineer->id], PROFILE_FIRST);
        }
    });

    $response = $registered ? profileUpdate($opened, PROFILE_LATE) : profileSubmit(PROFILE_LATE);

    expect($interrupted)->toBeTrue()
        ->and(profileRows())->toBe([['engineer_id' => $engineer->id, ...PROFILE_FIRST]]);
    profileAssertStale($response, PROFILE_FIRST, PROFILE_LATE);
})->with(['登録' => false, '編集' => true]);

test('ほかのエンジニアの engineer_id を足して編集しても、変わるのは本人のスキルシートだけ', function () {
    $other = Engineer::factory()->createOne();
    SkillSheet::factory()->for($other)->createOne(PROFILE_FIRST);
    $engineer = profileLoginWithSheet();

    profileUpdate(profileOpenEdit(), [...PROFILE_LATE, 'engineer_id' => $other->id])->assertSee('スキルシートを保存しました。');

    expect(profileRows())->toBe([
        ['engineer_id' => $other->id, ...PROFILE_FIRST],
        ['engineer_id' => $engineer->id, ...PROFILE_LATE_SAVED],
    ]);
});

test('オーナー・エージェント・クライアント担当者は編集の画面と送信のどちらも 403、未ログインはログイン画面へ送られ、保存済みの内容は変わらない', function (?UserRole $role) {
    SkillSheet::factory()->for(Engineer::factory())->createOne(PROFILE_FIRST);
    $before = profileRows();
    if ($role !== null) {
        actingAs(User::factory()->createOne(['role' => $role]));
    }

    foreach ([get(PROFILE_EDIT_PATH), put(PROFILE_UPDATE_PATH, PROFILE_LATE)] as $response) {
        $role === null ? $response->assertRedirect('/login') : $response->assertForbidden();
    }

    expect(profileRows())->toBe($before);
})->with([
    'オーナー' => UserRole::Owner,
    'エージェント' => UserRole::Agent,
    'クライアント担当者' => UserRole::ClientContact,
    '未ログイン' => null,
]);

test('Engineer の無いエンジニアは、編集の画面と送信も 403', function () {
    actingAs(User::factory()->engineerRoleOnly()->createOne());

    get(PROFILE_EDIT_PATH)->assertForbidden();
    // 権限は、入力の検査より先に見る
    put(PROFILE_UPDATE_PATH, [])->assertForbidden();
    put(PROFILE_UPDATE_PATH, PROFILE_LATE)->assertForbidden();

    expect(SkillSheet::query()->count())->toBe(0);
});

test('Policy が編集を拒否すると、本人でも、編集への入口が無く、画面も送信も拒否され、保存済みの内容は変わらない', function () {
    profileLoginWithSheet();
    $before = profileRows();
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'update' ? false : null);

    get(PROFILE_PATH)->assertOk()->assertDontSee(PROFILE_EDIT_PATH);
    get(PROFILE_EDIT_PATH)->assertForbidden();
    put(PROFILE_UPDATE_PATH, PROFILE_LATE)->assertForbidden();

    expect(profileRows())->toBe($before);
});

test('まだ登録していない人が編集の画面を開くと、「プロフィール」へ送られる', function () {
    profileLogin();

    get(PROFILE_EDIT_PATH)->assertRedirect(PROFILE_PATH);
});

test('HTML の記号を含む内容は、編集の入力欄・変更が先に入った画面・誤りで戻った入力欄でも、文字として出る', function () {
    $markup = array_fill_keys(array_keys(PROFILE_INPUT), PROFILE_MARKUP);
    profileLoginWithSheet($markup);

    $form = get(PROFILE_EDIT_PATH)->assertOk()->assertDontSee('<b>', false);
    expect(profileTexts($form, '//textarea'))->toBe(array_values($markup));

    $invalid = profileUpdate(profileOpenedKey($form), [...$markup, 'skills' => ''])->assertDontSee('<b>', false);
    expect(profileTexts($invalid, '//textarea'))->toBe(['', PROFILE_MARKUP, PROFILE_MARKUP]);

    $sent = [...$markup, 'experience' => '別の経験 '.PROFILE_MARKUP];
    profileAssertStale(profileUpdate('', $sent)->assertDontSee('<b>', false), $markup, $sent);
});

test('「プロフィール」・編集の画面・保存は、スキルシートを全列で読まず、users を読まない', function () {
    $engineer = profileLoginWithSheet();
    $opened = profileOpenEdit();
    actingAs($engineer->user()->sole());
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = $query->sql;
    });

    NarrowSelect::assertNarrow(fn () => get(PROFILE_PATH)->assertOk(), ['skill_sheets']);
    NarrowSelect::assertNarrow(fn () => get(PROFILE_EDIT_PATH)->assertOk(), ['skill_sheets']);
    NarrowSelect::assertNarrow(fn () => put(PROFILE_UPDATE_PATH, [...PROFILE_LATE, 'opened_content' => $opened])->assertRedirect(PROFILE_PATH), ['skill_sheets']);

    expect($sql)->not->toBe([])
        ->and(array_filter($sql, fn (string $query): bool => str_contains($query, '`users`')))->toBe([]);
});

test('登録と編集のどちらの入力欄も、読み込み直したときに、ブラウザが直前の文を戻さないようにする', function (bool $registered, string $path) {
    $registered ? profileLoginWithSheet() : profileLogin();

    // 直前の文だけが戻り、隠し欄が新しくなると、間に入った変更を見せないまま上書きできてしまう（Firefox で起きる。ExecPlan 018 U3）
    expect(profileTexts(get($path)->assertOk(), '//form[.//textarea]/@autocomplete'))->toBe(['off']);
})->with([
    '登録' => [false, PROFILE_CREATE_PATH],
    '編集' => [true, PROFILE_EDIT_PATH],
]);

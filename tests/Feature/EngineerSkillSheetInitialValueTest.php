<?php

use App\Actions\SaveSkillSheet;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\SkillSheet;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\withSession;

// まだスキルシートの無い人の登録の画面に、登録フォームで送ったスキルを最初の値として入れる（ExecPlan 034 U2。access-control-and-roles.md「6.16」）。
// テストの名前の先頭の [U2-n] は、受け入れ条件の [U2] の n 行目。登録そのものの規則は EngineerProfileScreenTest、出してはいけない値は EngineerSubmittedContentTest

uses(RefreshDatabase::class);

const INITIAL_CREATE = '/engineer/profile/skill-sheet/create';
const INITIAL_STORE = '/engineer/profile/skill-sheet';
const INITIAL_FILLED = '「スキル」の欄には、登録フォームで送ったスキル（登録時のスキル）が入っています。そのままでも、直してからでも登録できます。';
const INITIAL_UNSAVED = '「登録する」を押すまで、スキルシートは登録されません。';

/**
 * 見込みから正式登録した花子でログインする
 *
 * @param  array<string, mixed>  $attributes  見込みの値
 */
function initialLogin(array $attributes = []): Engineer
{
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'residence' => '東京都', 'years_of_experience' => 8,
        'skills' => 'PHP、Laravel', 'desired_work_style' => '週4日', 'profile_text' => '水曜は連絡が遅れます', ...$attributes]);
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    $engineer = Engineer::factory()->for($user)->for($lead)->createOne();
    actingAs($user->refresh());

    return $engineer;
}

/**
 * 本文の枠の中の、XPath に当たる要素の文字（並び順）
 *
 * @param  TestResponse<Response>  $page
 * @return list<string>
 */
function initialTexts(TestResponse $page, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$page->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = (string) $node->nodeValue;
    }

    return $texts;
}

/**
 * 画面の3つの欄（スキル・AIスキル・経験）に入っている文
 *
 * @param  TestResponse<Response>  $page
 * @return list<string>
 */
function initialFields(TestResponse $page): array
{
    return initialTexts($page, '//textarea');
}

/**
 * ブラウザのように、登録の画面の隠し欄も付けて送り、移った先の画面まで開く
 *
 * @param  array<string, string>  $input
 * @return TestResponse<Response>
 */
function initialSubmit(array $input): TestResponse
{
    return from(INITIAL_CREATE)->followingRedirects()->post(INITIAL_STORE, ['opened_content' => SaveSkillSheet::openedKey(null), 'ai_skills' => '', 'experience' => '', ...$input]);
}

test('[U2-1] 正常系の通し: 登録の画面の「スキル」だけに送ったスキルが入り、送った内容が並ぶ。直して保存すると、その内容でスキルシートができ、エージェントの詳細に出て、見込みは変わらない', function () {
    $engineer = initialLogin();
    $before = $engineer->engineerLead()->sole()->getAttributes();

    $page = get(INITIAL_CREATE)->assertSee(INITIAL_FILLED)->assertSee(INITIAL_UNSAVED);
    expect(initialFields($page))->toBe(['PHP、Laravel', '', ''])
        ->and(initialTexts($page, '//section[h2="登録フォームで送った内容"]//dd'))
        ->toBe(['山田 花子', 'hanako@example.com', '東京都', '8年', 'PHP、Laravel', '週4日', '水曜は連絡が遅れます']);

    initialSubmit(['skills' => 'PHP、Laravel（8年）'])->assertSee('スキルシートを登録しました。');
    expect(SkillSheet::query()->sole()->only(['engineer_id', 'skills', 'ai_skills', 'experience']))
        ->toBe(['engineer_id' => $engineer->id, 'skills' => 'PHP、Laravel（8年）', 'ai_skills' => null, 'experience' => null])
        ->and($engineer->engineerLead()->sole()->getAttributes())->toBe($before);

    actingAs(User::factory()->agent()->createOne());
    expect(initialTexts(get("/agent/engineers/{$engineer->id}"), '//section[h2="スキルシート"]//dd'))->toBe(['PHP、Laravel（8年）', '未登録', '未登録']);
});

test('[U2-2] 登録の画面を開いただけでは、何も書き込まず、エージェントには「まだ登録されていません」と出る', function () {
    $engineer = initialLogin();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    get(INITIAL_CREATE)->assertOk()->assertSee(INITIAL_UNSAVED);
    get(INITIAL_CREATE)->assertOk();

    expect($writes)->toBe([])->and(SkillSheet::query()->count())->toBe(0);
    actingAs(User::factory()->agent()->createOne());
    get("/agent/engineers/{$engineer->id}")->assertOk()->assertSee('スキルシートはまだ登録されていません。');
});

test('[U2-2] 見込みを読む問い合わせは1回だけで、id と7項目だけを取り出す', function () {
    initialLogin();
    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, '`engineer_leads`')) {
            $reads[] = $query->sql;
        }
    });

    get(INITIAL_CREATE)->assertOk();

    expect($reads)->toHaveCount(1)
        ->and($reads[0])->toStartWith('select `id`, `name`, `email`, `residence`, `years_of_experience`, `skills`, `desired_work_style`, `profile_text` from `engineer_leads`');
});

test('[U2-3] 「スキル」を空か空白だけにして送ると、理由が出て、欄は空のまま戻る。もう一度開くと、最初の値が入る', function (string $empty) {
    initialLogin();

    $page = initialSubmit(['skills' => $empty, 'experience' => '決済基盤の開発'])->assertSee('スキルを入力してください。')->assertDontSee(INITIAL_FILLED)->assertSee(INITIAL_UNSAVED);

    expect(initialFields($page))->toBe(['', '', '決済基盤の開発'])
        ->and(SkillSheet::query()->count())->toBe(0)
        ->and(initialFields(get(INITIAL_CREATE)))->toBe(['PHP、Laravel', '', '']);
})->with(['空' => '', '空白だけ' => " \r\n　"]);

test('[U2-3] 3つの欄をどれも空にして送っても、欄が1つも無い送信でも、最初の値に戻らない', function (array $input) {
    /** @var array<string, string> $input */
    initialLogin();

    $page = from(INITIAL_CREATE)->followingRedirects()->post(INITIAL_STORE, $input)->assertSee('スキルを入力してください。');

    expect(initialFields($page))->toBe(['', '', '']);
})->with([
    '3つとも空' => [['opened_content' => 'unregistered', 'skills' => '', 'ai_skills' => '', 'experience' => '']],
    '欄が無い' => [[]],
]);

test('[U2-3] 長すぎる「経験」で戻ると、直した「スキル」が残る', function () {
    initialLogin();
    $long = str_repeat('あ', 16001);

    $page = initialSubmit(['skills' => 'PHP、Laravel（8年）', 'experience' => $long])->assertSee('経験は 16000 文字以内で入力してください。');

    expect(initialFields($page))->toBe(['PHP、Laravel（8年）', '', $long])->and(SkillSheet::query()->count())->toBe(0);
});

test('[U2-3] ほかの画面の直前の入力が残っていても、登録の画面には出ず、最初の値が入る', function (array $old) {
    /** @var array<string, string> $old */
    initialLogin();

    withSession(['_old_input' => $old, '_flash' => ['new' => [], 'old' => ['_old_input']]]);

    expect(initialFields(get(INITIAL_CREATE)))->toBe(['PHP、Laravel', '', '']);
})->with(['稼働記録' => [['work_date' => '2027-02-01']], '登録フォーム' => [['name' => '別の人', 'skills' => '別の人のスキル']]]);

test('[U2-4] 2つのタブで開き、1つ目で保存した後に2つ目で違う内容を保存すると、上書きせず、今の内容と入力した文が並ぶ', function (string $late) {
    initialLogin();
    get(INITIAL_CREATE)->assertOk();
    initialSubmit(['skills' => 'PHP、Laravel（8年）'])->assertSee('スキルシートを登録しました。');

    $page = initialSubmit(['skills' => $late, 'experience' => '決済基盤の開発'])->assertSee(SaveSkillSheet::STALE);

    expect(initialTexts($page, '//h1'))->toBe(['スキルシートの編集'])
        ->and(initialTexts($page, '//section[h2="今の内容"]//dd'))->toBe(['PHP、Laravel（8年）', '未登録', '未登録'])
        ->and(initialFields($page))->toBe([$late, '', '決済基盤の開発'])
        ->and(SkillSheet::query()->sole()->skills)->toBe('PHP、Laravel（8年）');
})->with(['直した文' => 'PHP、Laravel、Go', '最初の値のまま' => 'PHP、Laravel']);

test('[U2-4] 2つ目のタブが「スキル」を空にして送って戻る間に、1つ目で保存されていても、空のまま編集の画面に出る', function () {
    $engineer = initialLogin();
    from(INITIAL_CREATE)->post(INITIAL_STORE, ['opened_content' => 'unregistered', 'skills' => '', 'ai_skills' => '', 'experience' => '経験だけ'])->assertRedirect(INITIAL_CREATE);
    SkillSheet::factory()->for($engineer)->createOne(['skills' => '先に保存したスキル']);

    $page = get(INITIAL_CREATE)->assertRedirect('/engineer/profile/skill-sheet/edit');
    $page = get('/engineer/profile/skill-sheet/edit');

    expect(initialFields($page))->toBe(['', '', '経験だけ']);
});

test('[U2-5] スキルシートが既にある人の画面には、送ったスキルが入らない。登録の画面はプロフィールへ送り、編集の欄は今の内容だけ', function () {
    SkillSheet::factory()->for(initialLogin())->createOne(['skills' => 'Go', 'ai_skills' => null, 'experience' => null]);

    get(INITIAL_CREATE)->assertRedirect('/engineer/profile');
    $page = get('/engineer/profile/skill-sheet/edit')->assertDontSee('PHP、Laravel')->assertDontSee(INITIAL_FILLED)->assertDontSee(INITIAL_UNSAVED)->assertDontSee('登録フォームで送った内容');

    expect(initialFields($page))->toBe(['Go', '', '']);
});

test('[U2-5] メールアドレスが違う人・見込みの無い人の登録の画面は、今までと同じで、最初の値は空', function (bool $hasLead) {
    $engineer = initialLogin(['email' => 'hanako@example.net']);
    if (! $hasLead) {
        $engineer->engineerLead()->dissociate()->save();
        actingAs($engineer->user()->sole());
    }

    $page = get(INITIAL_CREATE)->assertDontSee('PHP、Laravel')->assertDontSee(INITIAL_FILLED)->assertDontSee(INITIAL_UNSAVED)->assertDontSee('登録フォームで送った内容');

    expect(initialFields($page))->toBe(['', '', ''])
        // 見出し・入力欄・プロフィールへ戻るリンクのほかに、何も足していない
        ->and(initialTexts($page, '/*[not(self::h1 or self::form or self::p[a])]'))->toBe([]);
})->with(['メールアドレスが違う' => true, '見込みが無い' => false]);

test('[U2-5] 見込みのスキルが空の人は、欄が空で開き、入っているとは出ない。送った内容は並ぶ', function () {
    initialLogin(['skills' => null]);

    $page = get(INITIAL_CREATE)->assertDontSee(INITIAL_FILLED)->assertSee(INITIAL_UNSAVED)->assertSee('登録フォームで送った内容');

    expect(initialFields($page))->toBe(['', '', '']);
});

test('[U2-6] 上限の 16000 文字で、改行と <b> を含むスキルが、そのまま欄に入り、直さずに保存できる', function () {
    $head = "<b>太字</b> </textarea> & \"引用\"\n\n2行目\n";
    $skills = $head.str_repeat('😀', 16000 - mb_strlen($head));
    initialLogin(['skills' => $skills]);

    $page = get(INITIAL_CREATE)->assertDontSee('<b>', false);
    $field = initialFields($page)[0] ?? '';
    expect($field === $skills)->toBeTrue()->and(mb_strlen($field))->toBe(16000);
    // ブラウザは改行を CRLF で送る
    initialSubmit(['skills' => str_replace("\n", "\r\n", $field)])->assertSee('スキルシートを登録しました。');

    expect(SkillSheet::query()->sole()->skills === $skills)->toBeTrue();
});

// ブラウザは <textarea> の先頭の改行を1つ落とす。登録フォームが前後の空白と改行を除くので、最初の値の先頭が改行になることは無い
test('[U2-6] 登録フォームから送ったスキルの先頭と末尾の改行は、見込みに残らず、途中の改行は LF になる', function () {
    RegistrationForm::config();

    post('/engineer-registration', RegistrationForm::input(['skills' => "\r\n\r\nPHP\r\nLaravel\r\n"]))->assertSessionHasNoErrors();

    expect(EngineerLead::query()->sole()->skills)->toBe("PHP\nLaravel");
});

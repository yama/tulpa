<?php

use App\Models\Client;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\View\DashboardTask;
use App\View\FirstSteps;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\DashboardStates;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 導入した直後のダッシュボードの「はじめに」（ExecPlan 039 U2。open-questions.md「2.26」）。
// テストの名前の先頭の [039 U2-n] は、受け入れ条件の [U2] の n 行目

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse(DashboardStates::NOW, 'Asia/Tokyo'));
});

/** 導入した直後のオーナー（高橋） */
function firstStepsOwner(): User
{
    return User::factory()->owner()->createOne(['name' => '高橋', 'email' => 'takahashi@example.com']);
}

/**
 * ダッシュボードの中の文字（XPath ごと。続く空白は1つにする）
 *
 * @return list<string>
 */
function firstStepsTexts(string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get('/agent')->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query($path) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/** 「はじめに」のリンク */
const FIRST_STEPS_LINKS = '//main//section[h2="はじめに"]//ul/li/a';

/** リンクの後の、デモを始める所（オーナーだけ。ExecPlan 040 U1） */
const FIRST_STEPS_DEMO = '架空のサンプルのデータで、先に試すこともできます。リセットすると、今の状態に戻ります。何か1つでも登録した後は、始められません。 デモを始める';

test('[039 U2-1][039 U2-4] オーナーだけの環境でログインすると、「今日は対応不要です」の下に3つのリンクだけが出て、どれも開ける。クライアントを登録すると消える', function () {
    firstStepsOwner();
    post('/login', ['email' => 'takahashi@example.com', 'password' => 'password'])->assertRedirect('/');
    get('/')->assertRedirect('/agent');

    // 画面の中の全部を見るので、進み具合・残りの数・急がせる文が足されても落ちる
    expect(firstStepsTexts('//main/*'))->toBe(['ダッシュボード', '今日は対応不要です', 'はじめに クライアントを登録する エンジニアを招待する エージェントを招待する '.FIRST_STEPS_DEMO])
        ->and(firstStepsTexts(FIRST_STEPS_LINKS))->toBe(['クライアントを登録する', 'エンジニアを招待する', 'エージェントを招待する'])
        ->and(firstStepsTexts('//main//nav'))->toBe([]);
    $links = firstStepsTexts(FIRST_STEPS_LINKS.'/@href');
    expect($links)->toBe([route('agent.clients.create'), route('agent.engineers.invitations.create'), route('owner.agents.invitations.create')]);
    foreach ($links as $link) {
        get($link)->assertOk();
    }

    post(route('agent.clients.store'), ['name' => '株式会社見本', 'address' => '', 'notes' => ''])->assertSessionHasNoErrors();
    expect(Client::query()->sole()->name)->toBe('株式会社見本');
    // 登録の知らせは、次の1画面（詳細）に出る
    get(route('agent.clients.show', Client::query()->sole()))->assertOk();
    expect(firstStepsTexts('//main/*'))->toBe(['ダッシュボード', '今日は対応不要です']);
});

test('[039 U2-2] エージェントには「エージェントを招待する」が出ず、ほかの2つが出て、どちらも開ける。その画面の URL を直に開くと 403', function () {
    firstStepsOwner();
    actingAs(User::factory()->agent()->createOne(['name' => '佐藤']));

    expect(firstStepsTexts('//main/*'))->toBe(['ダッシュボード', '今日は対応不要です', 'はじめに クライアントを登録する エンジニアを招待する']);
    foreach (firstStepsTexts(FIRST_STEPS_LINKS.'/@href') as $link) {
        get($link)->assertOk();
    }
    get(route('owner.agents.invitations.create'))->assertForbidden();
});

test('[039 U2-3] クライアント・エンジニア・見込みのどれか1件だけでもあれば、「はじめに」は出ない', function (Closure $make) {
    actingAs(firstStepsOwner());
    expect(firstStepsTexts(FIRST_STEPS_LINKS))->toHaveCount(3);
    $make();

    expect([Client::query()->count(), Engineer::query()->count(), EngineerLead::query()->count()])->toEqualCanonicalizing([1, 0, 0])
        ->and(firstStepsTexts('//main/*'))->toBe(['ダッシュボード', '今日は対応不要です']);
})->with([
    'クライアント' => [fn () => Client::factory()->createOne()],
    'エンジニア' => [fn () => Engineer::factory()->createOne()],
    '見込みエンジニア（初回連絡は済み）' => [fn () => DashboardStates::contacted()],
]);

test('[039 U2-3] 3つとも0件でも、対応が1件あれば、「はじめに」は出ない', function () {
    // 画面からは作れない状態なので、種類の一覧に1件ある状態を渡す（ExecPlan 039 の Decision Log）
    $owner = firstStepsOwner();

    expect(FirstSteps::links($owner, [new DashboardTask('registration-full', '登録フォームの受付', null, [])]))->toBe([])
        ->and(FirstSteps::links($owner, []))->toHaveCount(3);
});

test('[039 U2-3] エンジニアとエージェントを招待しただけでは、「はじめに」は消えない', function () {
    RegistrationForm::config();
    actingAs(firstStepsOwner());
    Invitation::factory()->createOne(['name' => '山田 花子']);
    Invitation::factory()->forAgent()->createOne();

    expect(firstStepsTexts(FIRST_STEPS_LINKS))->toBe(['クライアントを登録する', 'エンジニアを招待する', 'エージェントを招待する']);
});

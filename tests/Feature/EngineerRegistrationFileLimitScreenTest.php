<?php

use App\Actions\EngineerLeadFileLimit;
use App\Actions\WorkReportFileLimit;
use App\Enums\EngineerLeadStatus;
use App\Models\ClientContact;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PageHeading;
use Tests\Support\RegistrationForm;
use Tests\Support\RepositoryFiles;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\delete;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;

// 登録フォームの大きすぎる送信と、添えられたファイルの合計の上限が、登録する人と担当者に分かること（ExecPlan 031 U4。
// access-control-and-roles.md「6.13」、hosting-and-operations-constraints.md「3.3」）。テストの名前の先頭の [U4-n] は、受け入れ条件の [U4] の
// n 行目。送る前の大きさの検査は tests/Browser/EngineerRegistrationTest.php、稼働報告の 413 は WorkReportFileSubmissionTest

uses(RefreshDatabase::class);

const FILE_LIMIT_REPORT_413 = '最初の画面から、もう一度開いてください。1つ 5MB までのファイルを選び直し、稼働報告の合計など、ほかの欄も入れ直してください。';
const FILE_LIMIT_FULL = '登録フォームで、ファイルの受け取りが止まっています。受け取れるのは全部で1GBまでで、残りが5MBより少なくなりました。ファイルを添えた見込みエンジニアのうち、要らなくなった人を消してください。残りが5MB以上になると、また受け取れます。ファイルを付けない登録には影響しません。';
const FILE_LIMIT_PHP = '登録フォームで、ファイルを受け取れません。Tulpa を設置した人に、PHP の設定（file_uploads・max_file_uploads・upload_max_filesize・post_max_size）を確かめてもらってください。ファイルを付けない登録には影響しません。';
const FILE_LIMIT_NOTHING = '今日は対応不要です';

beforeEach(function () {
    config(['app.debug' => false]);
    RegistrationForm::config();
    Storage::fake(EngineerLeadFile::DISK);
    fileLimitPhp();
    // 稼働報告の 413 の上限も、動いている PHP の設定（初めの値は 2M）で変わるので固定する（WorkReportFileSubmissionTest と同じ）
    app()->instance(WorkReportFileLimit::class, new WorkReportFileLimit('100M', '100M'));
});

/**
 * 動いている PHP の設定の代わり
 */
function fileLimitPhp(string $upload = '5M', string $fileUploads = '1'): void
{
    app()->instance(EngineerLeadFileLimit::class, new EngineerLeadFileLimit($upload, '8M', $fileUploads, '20'));
}

/**
 * @return list<string> 本文の枠の中で、XPath に当たる要素の文字
 */
function fileLimitTexts(string $html, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * PHP の上限を超える長さを申告した送信の、413 の画面
 */
function fileLimitTooLarge(string $uri, string $method = 'POST'): string
{
    $response = call($method, $uri, server: ['CONTENT_LENGTH' => (string) PHP_INT_MAX])->assertStatus(413);
    $html = (string) $response->getContent();
    PageHeading::assertOne($html, '送った内容が大きすぎます');
    expect($html)->not->toContain('POST data');

    return $html;
}

/**
 * 合計の上限（1019MB）を1バイト超えた状態にし、消せる1件（1バイト）を返す
 */
function fileLimitReach(): EngineerLead
{
    // 初回連絡の欄に出ないよう、見送りにしておく
    $leads = EngineerLead::factory()->count(2)->create(['status' => EngineerLeadStatus::NotPursued]);
    EngineerLeadFile::factory()->for($leads->firstOrFail())->createOne(['size' => 1019 * 1024 * 1024]);
    $small = $leads->last() ?? throw new RuntimeException('見込みが無い');
    EngineerLeadFile::factory()->for($small)->createOne(['size' => 1]);

    return $small;
}

/**
 * @return list<string>
 */
function fileLimitPage(string $route): array
{
    return fileLimitTexts((string) get(route($route))->assertOk()->getContent(), '//p');
}

test('[U4-2] 登録フォームの大きすぎる送信は 413 で、登録していないこと・送れる大きさ・入力し直しになること・フォームへのリンクが出て、何も増えない', function (string $upload, string $fileUploads, string $size) {
    fileLimitPhp($upload, $fileUploads);
    $html = fileLimitTooLarge('/engineer-registration');

    expect(fileLimitTexts($html, '//p'))->toBe([
        '送られた内容が大きすぎて、受け取れませんでした。登録していません。',
        $size,
        '入力した内容は残っていません。登録フォームを開いて、入力し直してください。',
        '登録フォームを開く',
    ])->and(fileLimitTexts($html, '//a/@href'))->toBe([url('/engineer-registration')])
        ->and($html)->not->toContain('稼働報告')
        ->and([EngineerLead::query()->count(), EngineerLeadFile::query()->count(), Storage::disk(EngineerLeadFile::DISK)->allFiles()])->toBe([0, 0, []]);
})->with([
    '5MB' => ['5M', '1', '付けられるファイルは、1つ 5MB までです。小さいファイルに替えるか、ファイルを付けずに登録してください。'],
    '2MB' => ['2M', '1', '付けられるファイルは、1つ 2MB までです。小さいファイルに替えるか、ファイルを付けずに登録してください。'],
    '受け取れない設定' => ['5M', '0', 'いまはファイルを受け取れません。ファイルを付けずに登録できます。'],
]);

test('[U4-2] 413 の画面は DB を読まない', function () {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });
    fileLimitTooLarge('/engineer-registration');

    expect($queries)->toBe(0);
});

test('[U4-2] 本番では、413 の画面のリンクも、要求のホスト名でなく APP_URL の https:// になる', function () {
    app()->instance('env', 'production');
    config(['app.url' => 'https://tulpa.example.com']);

    expect(fileLimitTexts(fileLimitTooLarge('http://other.example.com/engineer-registration'), '//a/@href'))->toBe(['https://tulpa.example.com/engineer-registration']);
});

test('[U4-2][U4-3] フォームが閉じているときの登録フォームの URL と、ほかの URL の 413 は、022 の画面のままで、フォームのことを出さない', function (string $uri, array $config, string $method = 'POST') {
    /** @var array<string, mixed> $config */
    RegistrationForm::config($config);
    $html = fileLimitTooLarge($uri, $method);

    expect(fileLimitTexts($html, '//p'))->toBe(['ファイルが大きすぎて、受け取れませんでした。何も保存していません。', FILE_LIMIT_REPORT_413, '最初の画面へ戻る'])
        ->and(fileLimitTexts($html, '//a/@href'))->toBe([url('/')])
        ->and($html)->not->toContain('登録フォーム')
        ->and($html)->not->toContain('engineer-registration');
})->with([
    '閉じている' => ['/engineer-registration', ['enabled' => false]],
    '設定が足りない' => ['/engineer-registration', ['contact' => '']],
    '稼働報告の提出' => ['/engineer/contracts/1/work-reports/2027-01/file', []],
    'ログイン' => ['/login', []],
    '無い URL' => ['/engineer-registration/x', []],
    '受付の画面' => ['/engineer-registration/received', []],
    '登録フォームへの、送信でない要求' => ['/engineer-registration', [], 'PUT'],
]);

test('[U4-4] 合計の上限で止まると、ダッシュボードとエンジニアの一覧に出て、「今日は対応不要です」は出ない。1件消すと戻る', function (string $role) {
    $lead = fileLimitReach();
    actingAs($role === 'owner' ? User::factory()->owner()->createOne() : User::factory()->agent()->createOne());

    expect(fileLimitPage('agent.dashboard'))->toBe([FILE_LIMIT_FULL, 'エンジニアの一覧を開く'])
        ->and(fileLimitPage('agent.engineers.index'))->toContain(FILE_LIMIT_FULL)
        ->and(fileLimitPage('agent.engineers.index'))->not->toContain(FILE_LIMIT_PHP);

    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();
    // 先に一覧を開く（消したことの知らせは、次の1画面だけに出る）
    expect(fileLimitPage('agent.engineers.index'))->not->toContain(FILE_LIMIT_FULL)
        ->and(fileLimitPage('agent.dashboard'))->toBe([FILE_LIMIT_NOTHING]);
})->with(['agent', 'owner']);

test('[U4-4] フォームが閉じているか、設定が足りなければ、合計の上限に達していても、ダッシュボードにも一覧にも出ない', function (array $config) {
    /** @var array<string, mixed> $config */
    RegistrationForm::config($config);
    fileLimitReach();
    fileLimitPhp(fileUploads: '0');
    actingAs(User::factory()->agent()->createOne());

    expect(fileLimitPage('agent.dashboard'))->toBe([FILE_LIMIT_NOTHING])
        ->and(array_intersect([FILE_LIMIT_FULL, FILE_LIMIT_PHP], fileLimitPage('agent.engineers.index')))->toBe([]);
})->with(['閉じている' => [['enabled' => false]], '足りない' => [['contact' => '']]]);

test('[U4-4] PHP の設定で受け取れないときは、一覧に、設定を見るよう出る。ダッシュボードには出ない', function () {
    fileLimitPhp(fileUploads: '0');
    actingAs(User::factory()->agent()->createOne());

    expect(array_values(array_intersect([FILE_LIMIT_FULL, FILE_LIMIT_PHP], fileLimitPage('agent.engineers.index'))))->toBe([FILE_LIMIT_PHP])
        ->and(fileLimitPage('agent.dashboard'))->toBe([FILE_LIMIT_NOTHING]);
});

test('[U4-4] エンジニアとクライアント担当者の入口には、合計の上限のことが出ない', function (Closure $user) {
    fileLimitReach();
    /** @var User $actor */
    $actor = $user();
    actingAs($actor);

    foreach (['agent.dashboard', 'agent.engineers.index'] as $route) {
        get(route($route))->assertForbidden()->assertDontSee('ファイルの受け取り');
    }
    // それぞれの入口へ送られる
    followingRedirects()->get(route('home'))->assertOk()->assertDontSee('ファイルの受け取り');
})->with([
    'エンジニア' => [fn () => User::factory()->engineer()->createOne()],
    'クライアント担当者' => [fn () => ClientContact::factory()->for(User::factory()->clientContact())->createOne()->user()->sole()],
]);

test('[U4-4] ダッシュボードと一覧の問い合わせの数は、見込みとファイルが増えても変わらない', function (string $route) {
    actingAs(User::factory()->agent()->createOne());
    $count = function () use ($route): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        get(route($route))->assertOk();
        DB::disableQueryLog();

        return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'engineer_lead')));
    };
    EngineerLeadFile::factory()->createOne();
    $first = $count();
    EngineerLeadFile::factory()->count(5)->create();

    expect($count())->toBe($first);
})->with(['agent.dashboard', 'agent.engineers.index']);

test('[U4-5] 導入ガイドに、要る PHP の設定・合計の上限・消し方・バックアップのことがある', function (string $heading, array $texts) {
    /** @var list<string> $texts */
    $guide = RepositoryFiles::contents('docs/setup/installation.md');
    $section = explode("\n## ", explode("\n## {$heading}\n", $guide)[1] ?? '')[0];

    foreach ($texts as $text) {
        expect($section)->toContain($text);
    }
})->with([
    '設定' => ['ファイルを受け取るための設定', ['登録フォーム', 'file_uploads', 'max_file_uploads', 'upload_max_filesize = 5M', 'post_max_size = 8M', 'fileinfo']],
    '登録フォーム' => ['エンジニアの登録フォーム', ['全部で 1GB', '要らなくなった人を消し、残りが 5MB 以上になると、また受け取る', '正式登録済みの人と招待中の人は消せず、その人たちのファイルも残る', '添えられたファイルも消える', 'storage/app/private/'.EngineerLeadFile::DIRECTORY, 'もう一度消す', '氏名とメールアドレスも残っている']],
    'バックアップ' => ['バックアップ', ['登録フォームで添えられたファイルも', '間に消された見込みエンジニアのファイルは入らない']],
]);

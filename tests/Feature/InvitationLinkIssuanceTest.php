<?php

use App\Actions\InviteEngineer;
use App\Actions\ReissueInvitation;
use App\Exceptions\LinkNotIssuableException;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InviteForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\withSession;

// 本番の APP_URL が https:// で始まらないとき、登録リンクを出さない（open-questions.md「2.15」「7.26」）。
// 招待・再発行・取り消しそのものの規則は EngineerInvitationTest・EngineerLeadInvitationTest・InvitationReissueCancelTest

uses(RefreshDatabase::class);

const ISSUANCE_INDEX = '/agent/engineers';

const ISSUANCE_CREATE = '/agent/engineers/invitations/create';

const ISSUANCE_TOKEN = 'IssuanceIssuanceIssuanceIssuanceIssuance';

const ISSUANCE_CSRF = 'issuance-csrf-token';

const ISSUANCE_INPUT = ['name' => '山田 花子', 'email' => 'hanako@example.com', '_token' => ISSUANCE_CSRF];

dataset('リンクを出せる設定', [
    '本番で https://' => ['production', 'https://tulpa.example.com'],
    '本番でなく http://' => ['local', 'http://localhost'],
]);

/**
 * 環境と APP_URL を変える。画面を開いてから変えると、入力欄の出ない設定で送信だけが届いた形になる。
 * CSRF の検査は環境が testing のときだけ外れるので、セッションに印を入れ、送信にも付ける
 */
function issuanceEnvironment(string $environment, string $url): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.url' => $url]);
    withSession(['_token' => ISSUANCE_CSRF]);
}

function issuanceInsecureProduction(): void
{
    issuanceEnvironment('production', 'http://tulpa.example.com');
}

function issuanceInvitation(): Invitation
{
    return Invitation::factory()->withToken(ISSUANCE_TOKEN)->createOne(['name' => '鈴木 三郎', 'email' => 'saburo@example.com'])->refresh();
}

/**
 * @return list<array<array-key, mixed>>
 */
function issuanceRows(): array
{
    return array_values(DB::table('invitations')->orderBy('id')->get()->map(fn (object $row) => get_object_vars($row))->all());
}

/**
 * 画面の誤りが、リンクを出せない理由と直し方の1つだけ
 *
 * @param  TestResponse<Response>  $page
 */
function assertIssuanceReason(TestResponse $page): void
{
    $html = (string) $page->assertOk()->getContent();

    expect(substr_count($html, 'role="alert"'))->toBe(1)
        ->and($html)->toContain('role="alert" class="alert alert-error">'.LinkIssuance::REFUSAL.'</p>');
}

test('リンクを出せるのは、本番でないか、APP_URL が小文字の https:// で始まるときだけ', function (string $environment, string $url, bool $issuable) {
    issuanceEnvironment($environment, $url);

    expect(app(LinkIssuance::class)->refusal())->toBe($issuable ? null : LinkIssuance::REFUSAL);
})->with([
    ['production', 'https://tulpa.example.com', true],
    ['production', 'http://tulpa.example.com', false],
    ['production', 'http://localhost', false],
    ['production', 'HTTPS://tulpa.example.com', false],
    ['production', ' https://tulpa.example.com', false],
    ['production', 'https:tulpa.example.com', false],
    ['production', 'tulpa.example.com', false],
    ['production', 'http://tulpa.example.com/https://', false],
    ['production', '', false],
    ['local', 'http://localhost', true],
    ['testing', 'http://localhost', true],
]);

test('要求が HTTPS で届いても、本番の APP_URL が http:// なら出さない', function () {
    actingAs(User::factory()->agent()->createOne());
    issuanceInsecureProduction();

    assertIssuanceReason(get('https://tulpa.example.com'.ISSUANCE_CREATE));
});

test('一覧からの招待: 出せない設定では、開くと入力欄の代わりに理由が出て、送っても招待を作らない', function () {
    actingAs(User::factory()->agent()->createOne());
    $key = InviteForm::key(get(ISSUANCE_CREATE)->assertOk());
    issuanceInsecureProduction();

    $page = get(ISSUANCE_CREATE)->assertDontSee('name="email"', false)->assertDontSee('登録リンクを作る');
    assertIssuanceReason($page);
    post(ISSUANCE_CREATE, [...ISSUANCE_INPUT, ...$key])->assertRedirect(ISSUANCE_CREATE);
    assertIssuanceReason(get(ISSUANCE_CREATE));
    expect(issuanceRows())->toBe([]);
});

test('一覧からの招待: 出せる設定では、理由を出さず、送ると登録リンクが出る', function (string $environment, string $url) {
    actingAs(User::factory()->agent()->createOne());
    issuanceEnvironment($environment, $url);

    $page = get(ISSUANCE_CREATE)->assertOk()->assertDontSee('role="alert"', false)->assertSee('登録リンクを作る');
    post(ISSUANCE_CREATE, [...ISSUANCE_INPUT, ...InviteForm::key($page)])->assertOk()->assertSee('/invitations/');
    expect(Invitation::query()->sole()->email)->toBe('hanako@example.com');
})->with('リンクを出せる設定');

test('見込みからの招待: 出せない設定では、開くと入力欄の代わりに理由が出て、送っても招待を作らない', function () {
    actingAs(User::factory()->agent()->createOne());
    $path = '/agent/engineer-leads/'.EngineerLead::factory()->createOne()->id.'/invitations/create';
    $key = InviteForm::key(get($path)->assertOk());
    issuanceInsecureProduction();

    $page = get($path)->assertDontSee('name="email"', false)->assertDontSee('登録リンクを作る');
    assertIssuanceReason($page);
    post($path, [...ISSUANCE_INPUT, ...$key])->assertRedirect($path);
    assertIssuanceReason(get($path));
    expect(issuanceRows())->toBe([]);
});

test('見込みからの招待: 出せる設定では、理由を出さず、送ると登録リンクが出る', function (string $environment, string $url) {
    actingAs(User::factory()->agent()->createOne());
    $lead = EngineerLead::factory()->createOne();
    $path = "/agent/engineer-leads/{$lead->id}/invitations/create";
    issuanceEnvironment($environment, $url);

    $page = get($path)->assertOk()->assertDontSee('role="alert"', false)->assertSee('登録リンクを作る');
    post($path, [...ISSUANCE_INPUT, ...InviteForm::key($page)])->assertOk()->assertSee('/invitations/');
    expect(Invitation::query()->sole()->engineer_lead_id)->toBe($lead->id);
})->with('リンクを出せる設定');

test('再発行: 出せない設定では、一覧に理由が出てボタンが無く、送っても招待を変えない', function () {
    actingAs(User::factory()->agent()->createOne());
    $invitation = issuanceInvitation();
    $before = issuanceRows();
    issuanceInsecureProduction();

    $page = get(ISSUANCE_INDEX)->assertSee('鈴木 三郎')->assertDontSee('再発行する')->assertSee('渡した登録リンクは、期限まで使えます。');
    assertIssuanceReason($page);
    post(ISSUANCE_INDEX."/invitations/{$invitation->uuid}/reissue", ['version' => $invitation->version, '_token' => ISSUANCE_CSRF])
        ->assertRedirect(ISSUANCE_INDEX);
    assertIssuanceReason(get(ISSUANCE_INDEX));
    expect(issuanceRows())->toBe($before);
});

test('再発行: 出せる設定では、理由を出さず、送ると新しい登録リンクが出る', function (string $environment, string $url) {
    actingAs(User::factory()->agent()->createOne());
    $invitation = issuanceInvitation();
    issuanceEnvironment($environment, $url);

    get(ISSUANCE_INDEX)->assertOk()->assertDontSee('role="alert"', false)->assertSee('再発行する');
    post(ISSUANCE_INDEX."/invitations/{$invitation->uuid}/reissue", ['version' => $invitation->version, '_token' => ISSUANCE_CSRF])
        ->assertOk()->assertSee('/invitations/');
    expect($invitation->refresh()->version)->toBe(2);
})->with('リンクを出せる設定');

test('取り消し: どの設定でも、一覧にボタンがあり、取り消せる', function (string $environment, string $url) {
    actingAs(User::factory()->agent()->createOne());
    $invitation = issuanceInvitation();
    issuanceEnvironment($environment, $url);

    get(ISSUANCE_INDEX)->assertOk()->assertSee('取り消す（鈴木 三郎）');
    delete(ISSUANCE_INDEX."/invitations/{$invitation->uuid}", ['_token' => ISSUANCE_CSRF])->assertRedirect(ISSUANCE_INDEX);
    get(ISSUANCE_INDEX)->assertOk()->assertSee('招待を取り消しました。')->assertDontSee('role="alert"', false);
    expect(issuanceRows())->toBe([]);
})->with([
    '本番で http://' => ['production', 'http://tulpa.example.com'],
    '本番で https://' => ['production', 'https://tulpa.example.com'],
    '本番でなく http://' => ['local', 'http://localhost'],
]);

test('画面を通さず操作を呼んでも、出せない設定では招待を作らず、変えない', function (Closure $issue) {
    $invitation = issuanceInvitation();
    $before = issuanceRows();
    issuanceInsecureProduction();

    expect(fn () => $issue($invitation))->toThrow(LinkNotIssuableException::class, LinkIssuance::REFUSAL)
        ->and(issuanceRows())->toBe($before);
})->with([
    '招待' => [fn () => app(InviteEngineer::class)->handle('山田 花子', 'hanako@example.com')],
    '見込みからの招待' => [fn () => app(InviteEngineer::class)->handle('山田 花子', 'hanako@example.com', EngineerLead::factory()->createOne())],
    '再発行' => [fn (Invitation $invitation) => app(ReissueInvitation::class)->handle($invitation, $invitation->version)],
]);

test('既に渡したリンクは、出せない設定でも開けて、登録できる', function () {
    issuanceInvitation();
    issuanceInsecureProduction();

    get('/invitations/'.ISSUANCE_TOKEN)->assertOk()->assertSee('鈴木 三郎');
    post('/invitations/'.ISSUANCE_TOKEN, ['name' => '鈴木 三郎', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba', '_token' => ISSUANCE_CSRF])
        ->assertRedirect()->assertSessionHasNoErrors();
    expect(User::query()->where('email', 'saburo@example.com')->exists())->toBeTrue()
        ->and(issuanceRows())->toBe([]);
});

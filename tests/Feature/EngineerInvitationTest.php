<?php

use App\Actions\InvitationRules;
use App\Actions\InviteEngineer;
use App\Enums\InvitationType;
use App\Enums\UserRole;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\InviteForm;
use Tests\Support\NarrowSelect;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// エージェントがエンジニアを招待し、登録リンクを受け取る（ExecPlan 023 U1。access-control-and-roles.md「6.7」、open-questions.md「2.8」「7.20」）。
// 受け取った本人の側は InvitationRegistrationTest

uses(RefreshDatabase::class);

const INVITE_PATH = '/agent/engineers/invitations/create';

const INVITE_INPUT = ['name' => '山田 花子', 'email' => 'hanako@example.com'];

/** 招待できるロール。RouteAccess の表から作らず直に書く */
const INVITE_ROLES = [UserRole::Owner, UserRole::Agent];

function inviteLogin(UserRole $role = UserRole::Agent): User
{
    $user = User::factory()->createOne(['role' => $role]);
    actingAs($user);

    return $user;
}

/**
 * 招待の画面を開き、そこから送る（送信は、画面を開くたびに1回だけ受け付ける）
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function invitePost(array $input): TestResponse
{
    return post(INVITE_PATH, [...$input, ...InviteForm::key(get(INVITE_PATH)->assertOk())]);
}

/**
 * 発行の画面に出た登録リンク（1つだけ）
 *
 * @param  TestResponse<Response>  $response
 */
function issuedUrl(TestResponse $response): string
{
    $count = preg_match_all('~>(http[^<\s]*/invitations/[^<\s]+)</p>~', (string) $response->getContent(), $matches);
    expect($count)->toBe(1);

    return $matches[1][0] ?? '';
}

function issuedToken(string $url): string
{
    return Str::afterLast($url, '/');
}

/**
 * 招待の画面から送り、戻った入力の画面の、その欄の誤りの文を確かめる
 *
 * @param  array<string, mixed>  $input
 */
function assertInviteRefused(array $input, string $field, string $message): void
{
    invitePost($input)->assertRedirect(INVITE_PATH);
    $html = (string) get(INVITE_PATH)->assertOk()->getContent();

    expect($html)->toMatch('/<p id="error-'.$field.'" role="alert"[^>]*>'.preg_quote($message, '/').'</')
        ->and(substr_count($html, 'role="alert"'))->toBe(1);
}

test('エンジニアの一覧から招待の画面へ進み、送ると、応答の画面に登録リンクと期限と、1回だけ使えること・この画面でしか見られないことが出る', function (UserRole $role) {
    travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo'));
    inviteLogin($role);

    get('/agent/engineers')->assertOk()->assertSee('href="'.url(INVITE_PATH).'"', false);
    PageHeading::assertOne((string) get(INVITE_PATH)->assertOk()->getContent(), 'エンジニアの招待');
    $response = invitePost(INVITE_INPUT)->assertOk()
        ->assertSee('山田 花子')
        ->assertSee('hanako@example.com')
        ->assertSee('2027-01-12 10:00')
        ->assertSee('この画面でしか見られません')
        ->assertSee('1回だけ使えます');

    PageHeading::assertOne((string) $response->getContent(), '登録リンクを作りました');
    $invitation = Invitation::query()->sole();
    expect($invitation->name)->toBe('山田 花子')
        ->and($invitation->email)->toBe('hanako@example.com')
        ->and($invitation->engineer_lead_id)->toBeNull()
        ->and($invitation->expires_at->toDateTimeString())->toBe('2027-01-12 10:00:00')
        ->and($invitation->token_hash)->toBe(InvitationRules::hash(issuedToken(issuedUrl($response))))
        ->and(User::query()->count())->toBe(1);
})->with(INVITE_ROLES);

test('写すボタンは、ブラウザが許す環境でだけ出し、リンクそのものは JavaScript が無くても文字で出る', function () {
    inviteLogin();

    $html = (string) invitePost(INVITE_INPUT)->assertOk()->getContent();

    expect($html)->toMatch('~<template x-if="navigator\.clipboard">\s*<button~')
        ->toMatch('~<p x-ref="text" class="[^"]*\bbreak-all\b[^"]*\bselect-all\b[^"]*">http~');
});

test('招待の画面と送信は、エンジニアとクライアント担当者には 403、未ログインはログイン画面へ送り、招待は増えない', function () {
    get(INVITE_PATH)->assertRedirect('/login');
    post(INVITE_PATH, INVITE_INPUT)->assertRedirect('/login');

    foreach ([UserRole::Engineer, UserRole::ClientContact] as $role) {
        inviteLogin($role);
        get(INVITE_PATH)->assertForbidden();
        post(INVITE_PATH, INVITE_INPUT)->assertForbidden();
        // 入力の誤りより先に断る
        post(INVITE_PATH)->assertForbidden();
    }

    expect(Invitation::query()->count())->toBe(0);
});

test('招待の Policy は、一覧・作成・再発行・取り消しをオーナーとエージェントだけに許し、ほかは 403', function (UserRole $role) {
    $user = User::factory()->createOne(['role' => $role]);
    $invitation = Invitation::factory()->createOne();
    $expected = in_array($role, INVITE_ROLES, true) ? 200 : 403;

    expect(PolicyProbe::status($user, 'viewAny', Invitation::class))->toBe($expected)
        ->and(PolicyProbe::status($user, 'create', [Invitation::class, InvitationType::Engineer]))->toBe($expected)
        ->and(PolicyProbe::status($user, 'update', $invitation))->toBe($expected)
        ->and(PolicyProbe::status($user, 'delete', $invitation))->toBe($expected);
})->with(UserRole::cases());

test('Policy が拒否すると、オーナーとエージェントでも、招待の画面も送信も 403', function () {
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'create' && ($arguments[0] ?? null) === Invitation::class ? false : null);
    inviteLogin();

    get(INVITE_PATH)->assertForbidden();
    post(INVITE_PATH, INVITE_INPUT)->assertForbidden();
});

test('登録済みか招待中のメールアドレスは、綴りの大文字と前後の空白が違っても、招待の期限が切れていても、理由を出して招待を増やさない', function (string $existing, string $email) {
    [$reason] = match ($existing) {
        '登録済み' => [InviteEngineer::REGISTERED, User::factory()->agent()->createOne(['email' => 'hanako@example.com'])],
        '招待中' => [InviteEngineer::INVITED, Invitation::factory()->createOne(['email' => 'hanako@example.com'])],
        '期限切れ' => [InviteEngineer::INVITED, Invitation::factory()->createOne(['email' => 'hanako@example.com', 'expires_at' => now()->subDay()])],
        default => throw new RuntimeException("知らない場合: {$existing}"),
    };
    $before = Invitation::query()->get()->toArray();
    inviteLogin();

    assertInviteRefused(['name' => '別の 花子', 'email' => $email], 'email', $reason);

    expect(Invitation::query()->get()->toArray())->toBe($before);
})->with(['登録済み', '招待中', '期限切れ'])->with(['hanako@example.com', 'HANAKO@example.com', ' hanako@example.com ']);

test('氏名とメールアドレスの形が合わなければ、理由を日本語で出して招待を増やさない', function (array $input, string $field, string $message) {
    /** @var array<string, mixed> $input */
    inviteLogin();

    assertInviteRefused([...INVITE_INPUT, ...$input], $field, $message);

    expect(Invitation::query()->count())->toBe(0);
})->with([
    '全角を含むメールアドレス' => [['email' => 'ｈanako@example.com'], 'email', 'メールアドレスには、空白や全角の文字を含まない半角の英数字と記号だけを使えます。'],
    '空のメールアドレス' => [['email' => ''], 'email', 'メールアドレスを入力してください。'],
    '空白だけのメールアドレス' => [['email' => '  '], 'email', 'メールアドレスを入力してください。'],
    '形の違うメールアドレス' => [['email' => 'hanako@'], 'email', 'メールアドレスの形が正しくありません。'],
    '256文字のメールアドレス' => [['email' => str_repeat('a', 244).'@example.com'], 'email', 'メールアドレスは 255 文字以内で入力してください。'],
    '空の氏名' => [['name' => ''], 'name', '氏名を入力してください。'],
    '256文字の氏名' => [['name' => str_repeat('あ', 256)], 'name', '氏名は 255 文字以内で入力してください。'],
    '文字列でない氏名' => [['name' => ['山田']], 'name', '氏名は文字列で入力してください。'],
]);

test('前後に空白を付けた新しいメールアドレスは、空白を除いて招待できる', function () {
    inviteLogin();

    invitePost(['name' => '山田 花子', 'email' => ' hanako@example.com '])->assertOk();

    expect(Invitation::query()->sole()->email)->toBe('hanako@example.com');
});

test('存在の確認の後に同じメールアドレスの招待が割り込んでも、招待中という理由で拒否し、割り込んだ招待は変わらない', function () {
    inviteLogin();
    $interrupted = null;
    DB::listen(function (QueryExecuted $query) use (&$interrupted): void {
        if ($interrupted === null && str_contains($query->sql, 'from `invitations`')) {
            $interrupted = false;
            $interrupted = Invitation::factory()->createOne(['email' => 'HANAKO@example.com']);
        }
    });

    assertInviteRefused(INVITE_INPUT, 'email', InviteEngineer::INVITED);

    assert($interrupted instanceof Invitation);
    expect(Invitation::query()->sole()->token_hash)->toBe($interrupted->token_hash);
});

test('送った値の期限・ハッシュ・見込み・ロールは使わない', function () {
    travelTo(CarbonImmutable::parse('2027-01-05 10:00:00', 'Asia/Tokyo'));
    $lead = EngineerLead::factory()->createOne();
    inviteLogin();

    $response = invitePost([
        ...INVITE_INPUT, 'expires_at' => '2099-01-01 00:00:00', 'token_hash' => str_repeat('0', 64), 'engineer_lead_id' => $lead->id, 'version' => 9, 'role' => 'owner',
    ])->assertOk();

    $invitation = Invitation::query()->sole();
    expect($invitation->expires_at->toDateTimeString())->toBe('2027-01-12 10:00:00')
        ->and($invitation->token_hash)->toBe(InvitationRules::hash(issuedToken(issuedUrl($response))))
        ->and($invitation->engineer_lead_id)->toBeNull()
        ->and($invitation->version)->toBe(1);
});

test('2件の招待のリンクの値は互いに違い、使う文字の種類と長さから求めた強さが128ビット以上になる', function () {
    inviteLogin();

    $tokens = array_map(
        fn (string $email): string => issuedToken(issuedUrl(invitePost(['name' => '山田 花子', 'email' => $email])->assertOk())),
        ['first@example.com', 'second@example.com'],
    );

    expect($tokens[0])->not->toBe($tokens[1]);
    foreach ($tokens as $token) {
        // 16進の値なら16種類、ほかの英数字なら62種類として数える（出た文字の種類でなく、使いうる種類で見る）
        expect($token)->toMatch('/\A[A-Za-z0-9]+\z/');
        $kinds = preg_match('/\A[0-9a-f]+\z/', $token) === 1 ? 16 : 62;
        expect(strlen($token) * log($kinds, 2))->toBeGreaterThanOrEqual(128);
    }
});

test('発行の後、招待の表のどの列にも、発行した人のセッションにも、アプリのログにも、リンクの元の値が無い。応答は no-store', function () {
    $agent = User::factory()->agent()->createOne();
    $client = new SessionClient;
    $client->post('/login', ['email' => $agent->email, 'password' => 'password'])->assertRedirect('/');
    $key = InviteForm::key($client->get(INVITE_PATH)->assertOk());

    [$response, $log] = TraceLog::capture(function () use ($client, $key): TestResponse {
        $response = $client->post(INVITE_PATH, [...INVITE_INPUT, ...$key]);
        // ログを捕まえていることを、同じ間に書いた行で確かめる
        logger()->info('捕まえた');

        return $response;
    });
    $response->assertOk();
    $token = issuedToken(issuedUrl($response));

    $rows = json_encode(DB::table('invitations')->get(), JSON_THROW_ON_ERROR);
    $session = $client->storedSession();

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($log)->toContain('捕まえた')
        ->and($log)->not->toContain($token)
        ->and($rows)->toContain('hanako@example.com')
        ->and($rows)->not->toContain($token)
        ->and($session)->toContain('_token')
        ->and($session)->not->toContain($token);
    // 次の画面を開いても残らない
    $client->get('/agent/engineers')->assertOk();
    $session = $client->storedSession();
    expect($session)->toContain('_token')
        ->and($session)->not->toContain($token);
});

test('発行の途中で例外が起きても、ログとトレースにリンクの元の値が無い', function () {
    inviteLogin();
    $random = [];
    Str::createRandomStringsUsing(function (int $length) use (&$random): string {
        return $random[] = substr(bin2hex(random_bytes(max(1, $length))), 0, $length);
    });
    $hash = null;
    Event::listen('eloquent.creating: '.Invitation::class, function (Invitation $invitation) use (&$hash): never {
        $hash = $invitation->token_hash;
        throw new RuntimeException('作成の途中の失敗（テスト）');
    });

    try {
        [$response, $log] = TraceLog::capture(fn (): TestResponse => invitePost(INVITE_INPUT));
    } finally {
        Str::createRandomStringsNormally();
    }

    $response->assertServerError();
    $token = array_values(array_filter($random, fn (string $value): bool => InvitationRules::hash($value) === $hash));
    expect($token)->toHaveCount(1);
    // 引数が残る設定で動いたこと（メールアドレスは先頭15バイトが残る）も見る
    expect($log)->toContain("InviteEngineer->handle('")->toContain("'hanako@example.")
        ->and($log)->not->toContain(substr($token[0] ?? '', 0, 12));
});

test('<b> と " を含む氏名が、発行の画面で文字として出る', function () {
    inviteLogin();

    invitePost([...INVITE_INPUT, 'name' => '<b>花子</b> "引用"'])->assertOk()
        ->assertSee('<b>花子</b> "引用"')
        ->assertDontSee('<b>', false);
});

test('招待の画面と送信は、users と招待の表を全列で読まない', function () {
    inviteLogin();

    NarrowSelect::assertNarrow(fn () => invitePost(INVITE_INPUT)->assertOk(), ['users', 'invitations']);
});

test('招待に結んだ見込みエンジニアの行は消せない', function () {
    $lead = EngineerLead::factory()->createOne();
    Invitation::factory()->for($lead)->createOne();

    expect(fn () => $lead->delete())->toThrow(QueryException::class);
    expect(EngineerLead::query()->whereKey($lead->id)->exists())->toBeTrue();
});

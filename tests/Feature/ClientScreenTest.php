<?php

use App\Enums\UserRole;
use App\Http\Requests\ClientRequest;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OpenedRows;
use Tests\Support\PageHeading;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

// クライアントの一覧・登録・詳細・編集の画面（ExecPlan 011 U2。requirements.md「3.3」、access-control-and-roles.md「3.1」「3.2」「6.4」）。
// 部品そのものは ComponentTest、ナビゲーションの今の項目は NavigationTest

uses(RefreshDatabase::class);

/** 画面に出す値。日本語とエスケープの要る記号を含める */
const CLIENT_INPUT = [
    'name' => '株式会社<b>"テスト" & 商事</b>',
    'address' => '東京都千代田区丸の内1-1-1',
    'notes' => "1行目のメモ\n2行目のメモ",
];

/** 開けるロール。RouteAccess の表から作らず直に書く */
const CLIENT_SCREEN_ROLES = [UserRole::Owner, UserRole::Agent];

function clientEditor(UserRole $role = UserRole::Agent): User
{
    return User::factory()->createOne(['role' => $role]);
}

/**
 * ルートへ要求を送る（get・post・put）。get は本文を送らない
 *
 * @param  array<string, mixed>  $data
 * @return TestResponse<Response>
 */
function clientRequest(string $method, string $url, array $data = []): TestResponse
{
    return match ($method) {
        'get' => get($url),
        'post' => post($url, $data),
        'put' => put($url, $data),
        default => throw new LogicException("知らないメソッド: {$method}"),
    };
}

/**
 * クライアントの行（比べる列だけ）
 *
 * @return list<array<string, mixed>>
 */
function clientRows(): array
{
    return array_values(Client::query()->orderBy('id')->get(['id', 'name', 'address', 'notes'])
        ->map(fn (Client $client): array => $client->only(['id', 'name', 'address', 'notes']))
        ->all());
}

// 足したルートすべて（メソッド・ルート名・クライアントを渡すか）
dataset('client routes', [
    '一覧' => ['get', 'agent.clients.index', false],
    '登録の画面' => ['get', 'agent.clients.create', false],
    '登録' => ['post', 'agent.clients.store', false],
    '詳細' => ['get', 'agent.clients.show', true],
    '編集の画面' => ['get', 'agent.clients.edit', true],
    '編集' => ['put', 'agent.clients.update', true],
]);

test('クライアントの画面は、オーナーとエージェントだけが開け、ほかのロールは 403', function (string $method, string $name, bool $withClient, UserRole $role) {
    $client = Client::factory()->createOne();
    $url = route($name, $withClient ? $client : []);

    actingAs(clientEditor($role));
    $response = clientRequest($method, $url, [...CLIENT_INPUT, ...OpenedRows::field($client)]);

    if (! in_array($role, CLIENT_SCREEN_ROLES, true)) {
        $response->assertForbidden();
    } elseif ($method === 'get') {
        $response->assertOk();
    } else {
        // 登録・編集は、保存したクライアントの詳細へ移る（ログイン画面へ送られたのではない）
        $saved = $withClient ? $client : Client::query()->whereKeyNot($client->id)->sole();
        $response->assertRedirect(route('agent.clients.show', $saved));
        expect($response->headers->get('Location'))->not->toContain('/login');
    }
})->with('client routes')->with(UserRole::cases());

test('Policy が拒否すると、オーナーとエージェントでも、どのクライアントの画面も 403 で、行は増えず変わらない', function (string $method, string $name, bool $withClient, UserRole $role) {
    // ルートのロールの制限とは別に、コントローラーと ClientRequest が Policy を通していることを確かめる
    $client = Client::factory()->createOne();
    $before = clientRows();
    Gate::before(fn (): bool => false);
    actingAs(clientEditor($role));

    clientRequest($method, route($name, $withClient ? $client : []), CLIENT_INPUT)->assertForbidden();

    expect(clientRows())->toBe($before);
})->with('client routes')->with(CLIENT_SCREEN_ROLES);

test('クライアントの画面を未ログインで開くと、ログイン画面へ送られ、行は増えず変わらない', function (string $method, string $name, bool $withClient) {
    $client = Client::factory()->createOne();
    $before = clientRows();

    clientRequest($method, route($name, $withClient ? $client : []), CLIENT_INPUT)->assertRedirect('/login');

    expect(clientRows())->toBe($before);
})->with('client routes');

test('ほかのロールが登録・編集を送っても、行は増えず変わらない', function (UserRole $role) {
    $client = Client::factory()->createOne();
    $before = clientRows();

    actingAs(clientEditor($role));
    post(route('agent.clients.store'), CLIENT_INPUT)->assertForbidden();
    put(route('agent.clients.update', $client), [...CLIENT_INPUT, ...OpenedRows::field($client)])->assertForbidden();

    expect(clientRows())->toBe($before);
})->with([UserRole::Engineer, UserRole::ClientContact]);

test('登録すると詳細へ移り、通知表示と保存した値が出て、一覧の表に名前が出る', function (UserRole $role) {
    actingAs(clientEditor($role));

    $response = post(route('agent.clients.store'), CLIENT_INPUT);

    $client = Client::query()->sole();
    $response->assertRedirect(route('agent.clients.show', $client));
    expect($client->only(['name', 'address', 'notes']))->toBe(CLIENT_INPUT);

    $show = get(route('agent.clients.show', $client))->assertOk()
        ->assertSee('<p role="status" class="alert alert-success">クライアントを登録しました。</p>', false)
        ->assertSee(e(CLIENT_INPUT['address']), false)
        ->assertSee(e(CLIENT_INPUT['notes']), false);
    PageHeading::assertOne((string) $show->getContent(), CLIENT_INPUT['name']);
    expect((string) $show->getContent())->not->toContain('<b>');

    // 通知は1回だけ（もう一度開くと出ない）
    get(route('agent.clients.show', $client))->assertOk()->assertDontSee('role="status"', false);

    $index = get(route('agent.clients.index'))->assertOk();
    expect((string) $index->getContent())
        ->toMatch('#<td><a href="'.preg_quote(route('agent.clients.show', $client), '#').'" class="link">'.preg_quote(e(CLIENT_INPUT['name']), '#').'</a>\s*</td>#');
})->with(CLIENT_SCREEN_ROLES);

test('住所と社内用メモは空でも登録でき、詳細に「未登録」と出る', function () {
    actingAs(clientEditor());

    post(route('agent.clients.store'), ['name' => '株式会社テスト', 'address' => '', 'notes' => ''])->assertRedirect();

    $client = Client::query()->sole();
    expect($client->only(['name', 'address', 'notes']))->toBe(['name' => '株式会社テスト', 'address' => null, 'notes' => null]);
    get(route('agent.clients.show', $client))->assertOk()->assertSeeInOrder(['住所', '未登録', '社内用メモ', '未登録']);
});

test('編集の画面は今の値を出し、保存すると値が変わって詳細へ移る', function (UserRole $role) {
    $client = Client::factory()->createOne(['name' => '元の名前', 'address' => '元の住所', 'notes' => '元のメモ']);
    $other = Client::factory()->createOne();
    $otherBefore = $other->only(['name', 'address', 'notes']);
    actingAs(clientEditor($role));

    get(route('agent.clients.edit', $client))->assertOk()
        ->assertSee('value="元の名前"', false)
        ->assertSee('value="元の住所"', false)
        ->assertSee('>元のメモ</textarea>', false);

    put(route('agent.clients.update', $client), [...CLIENT_INPUT, ...OpenedRows::field($client)])->assertRedirect(route('agent.clients.show', $client));

    expect($client->refresh()->only(['name', 'address', 'notes']))->toBe(CLIENT_INPUT)
        ->and($other->refresh()->only(['name', 'address', 'notes']))->toBe($otherBefore);
    get(route('agent.clients.show', $client))->assertOk()->assertSee('変更を保存しました。');
})->with(CLIENT_SCREEN_ROLES);

// 誤りの入力（欄・値・誤りの文）
dataset('invalid client input', [
    'クライアント名が空' => ['name', '', 'クライアント名を入力してください。'],
    'クライアント名が空白だけ' => ['name', '   ', 'クライアント名を入力してください。'],
    'クライアント名が256文字' => ['name', str_repeat('あ', 256), 'クライアント名は 255 文字以内で入力してください。'],
    'クライアント名が文字列でない' => ['name', ['配列'], 'クライアント名は文字列で入力してください。'],
    '住所が256文字' => ['address', str_repeat('あ', 256), '住所は 255 文字以内で入力してください。'],
    '社内用メモが16001文字' => ['notes', str_repeat('あ', 16001), '社内用メモは 16000 文字以内で入力してください。'],
]);

test('誤りの入力で登録すると、誤りの文が出て、行は増えない', function (string $field, mixed $value, string $message) {
    actingAs(clientEditor());

    $response = from(route('agent.clients.create'))->followingRedirects()
        ->post(route('agent.clients.store'), [...CLIENT_INPUT, $field => $value]);

    $response->assertOk()->assertSee($message);
    expect((string) $response->getContent())->toContain('aria-invalid="true" aria-describedby="error-'.$field.'"')
        ->and(Client::query()->count())->toBe(0);
})->with('invalid client input');

test('誤りの入力で編集すると、誤りの文が出て、値は変わらない', function (string $field, mixed $value, string $message) {
    $client = Client::factory()->createOne();
    $before = clientRows();
    actingAs(clientEditor());

    $response = from(route('agent.clients.edit', $client))->followingRedirects()
        ->put(route('agent.clients.update', $client), [...OpenedRows::field($client), ...CLIENT_INPUT, $field => $value]);

    $response->assertOk()->assertSee($message);
    expect((string) $response->getContent())->toContain('aria-invalid="true" aria-describedby="error-'.$field.'"')
        ->and(clientRows())->toBe($before);
})->with('invalid client input');

test('住所・社内用メモのキーを本文から省くと、登録でも編集でも誤りの文が出て、行は増えず変わらない', function (string $field, string $message) {
    $client = Client::factory()->createOne();
    $before = clientRows();
    $input = CLIENT_INPUT;
    unset($input[$field]);
    actingAs(clientEditor());

    from(route('agent.clients.create'))->followingRedirects()
        ->post(route('agent.clients.store'), $input)
        ->assertOk()->assertSee($message);
    from(route('agent.clients.edit', $client))->followingRedirects()
        ->put(route('agent.clients.update', $client), [...$input, ...OpenedRows::field($client)])
        ->assertOk()->assertSee($message);

    expect(clientRows())->toBe($before);
})->with([
    '住所' => ['address', '住所の欄がありません。'],
    '社内用メモ' => ['notes', '社内用メモの欄がありません。'],
]);

test('誤りの後の編集の画面は、今の値でなく直前の入力を出す（空にして送った欄も空のまま）', function () {
    $client = Client::factory()->createOne(['name' => '元の名前', 'address' => '元の住所']);
    actingAs(clientEditor());

    from(route('agent.clients.edit', $client))->followingRedirects()
        ->put(route('agent.clients.update', $client), [...OpenedRows::field($client), 'name' => '', 'address' => '新しい住所', 'notes' => ''])
        ->assertOk()
        ->assertSee('value=""', false)
        ->assertDontSee('value="元の名前"', false)
        ->assertSee('value="新しい住所"', false);
});

test('上限ちょうどの長さは保存できる', function () {
    $input = ['name' => str_repeat('あ', 255), 'address' => str_repeat('😀', 255), 'notes' => str_repeat('😀', 16000)];
    actingAs(clientEditor());

    post(route('agent.clients.store'), $input)->assertRedirect();

    expect(Client::query()->sole()->only(['name', 'address', 'notes']))->toBe($input);
});

test('詳細に、そのクライアントの担当者の氏名とメールアドレスが出て、ほかのクライアントの担当者は出ない', function () {
    $client = Client::factory()->createOne();
    ClientContact::factory()->for($client)->createOne(['name' => '担当 一郎', 'email' => 'ichiro@example.com']);
    ClientContact::factory()->for($client)->createOne(['name' => '担当 二郎', 'email' => 'jiro@example.com']);
    ClientContact::factory()->for(Client::factory())->createOne(['name' => '他社 三郎', 'email' => 'saburo@example.com']);
    actingAs(clientEditor());

    get(route('agent.clients.show', $client))->assertOk()
        ->assertSeeInOrder(['クライアント担当者', '担当 一郎', 'ichiro@example.com', '担当 二郎', 'jiro@example.com'])
        ->assertDontSee('他社 三郎')
        ->assertDontSee('saburo@example.com');
});

test('担当者のいないクライアントの詳細と、クライアントの無い一覧は、空状態の文を出す', function () {
    actingAs(clientEditor());

    get(route('agent.clients.index'))->assertOk()->assertSee('クライアントはまだ登録されていません。')->assertDontSee('<table', false);

    $client = Client::factory()->createOne();
    get(route('agent.clients.show', $client))->assertOk()->assertSee('クライアント担当者はまだいません。');
});

test('一覧の見出しとタイトルは「クライアント」', function () {
    actingAs(clientEditor());

    $response = get(route('agent.clients.index'))->assertOk()->assertSee('<title>クライアント</title>', false);

    PageHeading::assertOne((string) $response->getContent(), 'クライアント');
});

/**
 * 画面の中の、action が $action のフォーム（ただ1つ）の、隠し入力の名前と値。レイアウトのログアウトのフォームは数えない
 *
 * @param  TestResponse<Response>  $response
 * @return array<string, string>
 */
function clientFormHiddenInputs(TestResponse $response, string $action): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent(), LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    $forms = $xpath->query('//form[@method="POST"][@action="'.$action.'"]');
    expect($forms === false ? 0 : $forms->length)->toBe(1);

    $inputs = [];
    foreach ($xpath->query('//form[@action="'.$action.'"]//input[@type="hidden"]') ?: [] as $input) {
        if ($input instanceof DOMElement) {
            $inputs[$input->getAttribute('name')] = $input->getAttribute('value');
        }
    }

    return $inputs;
}

test('登録の画面は、CSRF のトークンを付けて、登録のルートへ POST で送るフォームを出す', function () {
    actingAs(clientEditor());

    $inputs = clientFormHiddenInputs(get(route('agent.clients.create'))->assertOk(), route('agent.clients.store'));

    expect(array_keys($inputs))->toBe(['_token'])
        ->and($inputs['_token'])->toBe(session()->token());
});

test('編集の画面は、CSRF のトークンと PUT の指定を付けて、そのクライアントの編集のルートへ送るフォームを出す', function () {
    $client = Client::factory()->createOne();
    actingAs(clientEditor());

    $inputs = clientFormHiddenInputs(get(route('agent.clients.edit', $client))->assertOk(), route('agent.clients.update', $client));

    expect($inputs)->toBe(['_token' => session()->token(), '_method' => 'PUT', ...OpenedRows::field($client)]);
});

// クライアントを結び付けるルート（メソッド・ルート名）
dataset('client routes with id', [
    '詳細' => ['get', 'agent.clients.show'],
    '編集の画面' => ['get', 'agent.clients.edit'],
    '編集' => ['put', 'agent.clients.update'],
]);

test('存在しないクライアントの詳細・編集の画面・編集は、オーナーとエージェントには 404 で、行は増えない', function (string $method, string $name, UserRole $role) {
    $client = Client::factory()->createOne();
    actingAs(clientEditor($role));

    clientRequest($method, route($name, $client->id + 1), CLIENT_INPUT)->assertNotFound();

    expect(Client::query()->count())->toBe(1);
})->with('client routes with id')->with(CLIENT_SCREEN_ROLES);

test('範囲外のロールには、クライアントの id が有っても無くても 403（id の有無を漏らさない）', function (string $method, string $name, UserRole $role) {
    // ロールの制限が、ルートのモデルの結び付けより先にかかる（bootstrap/app.php のミドルウェアの優先順。access-control-and-roles.md「6.4」）
    $client = Client::factory()->createOne();
    $before = clientRows();
    actingAs(clientEditor($role));

    clientRequest($method, route($name, $client), CLIENT_INPUT)->assertForbidden();
    clientRequest($method, route($name, $client->id + 1), CLIENT_INPUT)->assertForbidden();

    expect(clientRows())->toBe($before);
})->with('client routes with id')->with([UserRole::Engineer, UserRole::ClientContact]);

test('存在しないクライアントの詳細・編集の画面・編集を未ログインで開くと、ログイン画面へ送られる', function (string $method, string $name) {
    $client = Client::factory()->createOne();

    clientRequest($method, route($name, $client->id + 1), CLIENT_INPUT)->assertRedirect('/login');
})->with('client routes with id');

test('登録と編集で、本文の id・日時は使わない', function () {
    actingAs(clientEditor());
    $other = Client::factory()->createOne();

    post(route('agent.clients.store'), [...CLIENT_INPUT, 'id' => $other->id, 'created_at' => '2000-01-01 00:00:00'])->assertRedirect();

    $created = Client::query()->whereKeyNot($other->id)->sole();
    expect($created->created_at?->year)->not->toBe(2000)
        ->and($other->refresh()->name)->not->toBe(CLIENT_INPUT['name']);
});

test('ClientRequest を、クライアントを結び付けないルート（{client} が文字列のまま）で使うと、登録の判定に落とさず例外にする', function () {
    Route::put('/client-request-probe/{client}', fn (ClientRequest $request): string => 'ok')->middleware(['web', 'auth']);
    actingAs(clientEditor());

    $response = put('/client-request-probe/1', CLIENT_INPUT);

    $response->assertInternalServerError();
    expect($response->exception)->toBeInstanceOf(LogicException::class)
        ->and($response->exception?->getMessage())->toBe('ClientRequest を、クライアントを結び付けないルートで使っている');
});

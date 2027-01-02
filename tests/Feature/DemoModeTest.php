<?php

use App\Actions\IssuePasswordResetLink;
use App\Actions\ResetDemo;
use App\Actions\StartDemo;
use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Exceptions\DemoNotResetException;
use App\Http\Controllers\Owner\DemoController;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\DemoRun;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\InterviewSupplementLink;
use App\Models\Invitation;
use App\Models\PasswordResetEvent;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use App\Services\Demo\DemoSample;
use App\Services\Demo\SamplePdf;
use App\Services\DemoMode;
use App\Services\DemoTables;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\DemoData;
use Tests\Support\OpenedRows;
use Tests\Support\ProductionBoot;
use Tests\Support\RegistrationForm;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withSession;

// デモを始める・見る・リセットする（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。
// テストの名前の先頭の [U1-n] は、受け入れ条件の [U1] の n 行目。別々のプロセスで競うものは DemoRaceTest、サンプルの中身は DemoSampleTest

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
    Storage::fake(WorkReportFile::DISK);
});

const DEMO_BANNER = 'ここに入れたものは、リセットですべて消えます。';

/**
 * 画面に出た目印と、確かめた印を付けて、リセットを送る
 *
 * @param  array<string, mixed>  $changes
 * @return TestResponse<Response>
 */
function demoReset(array $changes = []): TestResponse
{
    return delete('/owner/demo', [...['confirmed' => '1', 'seen' => demoSeen((string) get('/owner/demo')->getContent())], ...$changes]);
}

function demoSeen(string $html): string
{
    return preg_match('/name="seen" value="([0-9a-f]{64})"/', $html, $matches) === 1 ? $matches[1] : '';
}

/**
 * デモの画面の表（種類 => [始めた直後, 今]）
 *
 * @return array<string, array{string, string}>
 */
function demoRows(string $html): array
{
    preg_match_all('#<tr>\s*<td>([^<]+)</td>\s*<td>([^<]+)</td>\s*<td>([^<]+)</td>\s*</tr>#u', $html, $matches, PREG_SET_ORDER);
    $rows = [];
    foreach ($matches as $row) {
        $rows[$row[1]] = [$row[2], $row[3]];
    }

    return $rows;
}

/** 別の人でログインし直す。前の人のセッションを残すと、パスワードが違うのでログインが切れる */
function demoActAs(User $person): void
{
    session()->invalidate();
    actingAs($person);
}

/** $isTarget に合う文を、最初の1回だけ失敗させる */
function demoFailOnce(Closure $isTarget): void
{
    $isFailed = false;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$isFailed, $isTarget): void {
        if (! $isFailed && $isTarget($query)) {
            $isFailed = true;
            throw new QueryException('mysql', $query, $bindings, new RuntimeException('わざと起こした失敗'));
        }
    });
}

test('[U1-1][U1-8] ダッシュボードのボタンで始め、会社を足し、案件名を変え、件数を見てリセットすると、「はじめに」に戻り、本物のクライアントを登録できる', function () {
    DemoData::owner();
    $owner = new SessionClient;
    $owner->post('/login', ['email' => 'owner@tulpa.test', 'password' => 'password'])->assertRedirect('/');
    $owner->get('/agent')->assertSee('はじめに')->assertSee('デモを始める')->assertSee('action="'.route('owner.demo.store').'"', false)->assertDontSee(DEMO_BANNER);

    $owner->post('/owner/demo')->assertRedirect('/owner/demo');
    $owner->get('/owner/demo')->assertOk()->assertSee(DemoController::STARTED)->assertSee(DEMO_BANNER);
    expect(substr_count((string) $owner->get('/agent/clients')->assertOk()->getContent(), '（見本）'))->toBe(18)
        ->and(preg_match_all('#href="[^"]*/agent/engineers/\d+"#', (string) $owner->get('/agent/engineers')->assertOk()->getContent()))->toBe(40);
    $owner->get('/agent')->assertOk()->assertDontSee('はじめに');

    $owner->post('/agent/clients', ['name' => '足した会社', 'address' => '', 'notes' => ''])->assertSessionHasNoErrors();
    $project = Project::query()->firstOrFail();
    $owner->post("/agent/projects/{$project->id}", [...OpenedRows::field($project), ...$project->only(['description', 'skills', 'rate_min', 'rate_max', 'location', 'utilization_rate', 'commercial_flow']), '_method' => 'PUT', 'title' => '変えた案件名', 'status' => 'active'])->assertSessionHasNoErrors();
    expect($project->refresh()->title)->toBe('変えた案件名');

    $html = (string) $owner->get('/owner/demo')->assertOk()->getContent();
    expect(demoRows($html))->toBe([
        'ユーザー（オーナーのほか）' => ['67', '67'], 'パスワードの再設定の記録' => ['6', '6'], 'クライアント' => ['18', '19'], 'クライアント担当者' => ['30', '30'], '案件' => ['40', '40'],
        '見込みエンジニア' => ['50', '50'], '登録のメールと面談のリマインダーの記録' => ['104', '104'], '見込みエンジニアの添付ファイル' => ['6', '6'], '面談の補足を書くリンク' => ['2', '2'], '面談の補足' => ['12', '12'], '面談メモ' => ['25', '25'], '招待' => ['8', '8'],
        'エンジニア' => ['40', '40'], 'スキルシート' => ['36', '36'], '契約' => ['64', '64'],
        '稼働記録' => ['7,238', '7,238'], '現場指定のファイル' => ['10', '10'], '稼働報告' => ['262', '262'], '稼働記録の修正履歴' => ['30', '30'], '稼働報告の履歴' => ['552', '552'],
    ]);
    $owner->post('/owner/demo', ['_method' => 'DELETE', 'confirmed' => '1', 'seen' => demoSeen($html)])->assertRedirect('/agent');

    $owner->get('/agent')->assertOk()->assertSee(DemoController::RESET)->assertSee('はじめに')->assertSee('デモを始める')->assertDontSee(DEMO_BANNER);
    expect([Client::query()->count(), Engineer::query()->count(), User::query()->count()])->toBe([0, 0, 1]);

    $owner->post('/agent/clients', ['name' => '本物の会社', 'address' => '', 'notes' => ''])->assertSessionHasNoErrors();
    $owner->get('/agent/clients')->assertOk()->assertSee('本物の会社')->assertDontSee(DEMO_BANNER);
    expect(Client::query()->sole()->name)->toBe('本物の会社');
});

test('[U1-2] 始めてリセットすると、キャッシュとセッションのほかの全部の表が始める前と同じになり、オーナーのログインは切れず、同じパスワードで入れる。もう一度始めても同じ件数になる', function () {
    DemoData::owner();
    config(['session.driver' => 'database']);
    $owner = new SessionClient;
    $owner->post('/login', ['email' => 'owner@tulpa.test', 'password' => 'password'])->assertRedirect('/');
    $before = DemoData::snapshot();
    expect($before)->toHaveKeys([...array_keys(DemoTables::EMPTIED), 'users', 'demo_runs', 'migrations']);

    $owner->post('/owner/demo')->assertRedirect('/owner/demo');
    $first = DemoData::snapshot();
    expect($first)->not->toBe($before)->and($first['demo_runs'])->toHaveCount(1);
    $owner->post('/owner/demo', ['_method' => 'DELETE', 'confirmed' => '1', 'seen' => demoSeen((string) $owner->get('/owner/demo')->getContent())])->assertRedirect('/agent');

    expect(DemoData::snapshot())->toBe($before)
        ->and($owner->isAuthenticated())->toBeTrue();
    $owner->get('/agent')->assertOk();
    $again = new SessionClient('10.0.0.2');
    $again->post('/login', ['email' => 'owner@tulpa.test', 'password' => 'password'])->assertRedirect('/');
    $again->get('/agent')->assertOk();

    $owner->post('/owner/demo')->assertRedirect('/owner/demo');
    expect(array_map(count(...), DemoData::snapshot()))->toBe(array_map(count(...), $first));
});

test('[U1-3] 空かを見る表のどれか1つに1行だけあれば、始められず、何があるかが出て、行は増えも減りもしない', function (string $table) {
    actingAs(DemoData::owner());
    DemoData::insertAlone($table);
    $before = DemoData::snapshot();
    expect(array_sum(array_map(count(...), array_intersect_key($before, [...DemoTables::EMPTIED, 'demo_runs' => '']))))->toBe($table === 'users' ? 0 : 1);

    post('/owner/demo')->assertRedirect('/agent');
    expect(DemoData::snapshot())->toBe($before);
    get('/agent')->assertSee('今あるもの: '.DemoTables::label($table).'。');
})->with([...array_keys(DemoTables::EMPTIED), 'users']);

test('[U1-3] 招待だけがある環境では、「はじめに」とボタンは出るが、押すと理由が出て始まらない', function () {
    actingAs(DemoData::owner());
    Invitation::factory()->createOne();
    get('/agent')->assertSee('はじめに')->assertSee('デモを始める');

    from('/agent')->followingRedirects()->post('/owner/demo')->assertOk()->assertSee('今あるもの: 招待。')->assertSee('role="alert"', false)->assertDontSee(DEMO_BANNER);
    expect(DemoRun::query()->count() + Client::query()->count())->toBe(0);
});

test('[U1-3] クライアントがあり「はじめに」が出ない環境でも、始めるのを断った理由が出る', function () {
    actingAs(DemoData::owner());
    Client::factory()->createOne();

    from('/agent')->followingRedirects()->post('/owner/demo')->assertOk()->assertDontSee('はじめに')->assertSee('今あるもの: クライアント。');
});

test('[U1-3] オーナー自身の再設定の記録だけがある環境では始められ、リセットの後もその記録が残る', function () {
    actingAs($owner = DemoData::owner());
    PasswordResetEvent::factory()->createOne(['user_id' => $owner->id]);
    DB::table('password_reset_tokens')->insert(['email' => $owner->email, 'token' => 'x', 'created_at' => now()]);
    $before = DemoData::snapshot();

    post('/owner/demo')->assertRedirect('/owner/demo');
    // デモの人に再設定リンクを出した記録は、リセットで消える
    $guide = User::query()->where('email', DemoSample::email('agent', 1))->sole();
    PasswordResetEvent::factory()->createOne(['user_id' => $guide->id, 'issued_by_user_id' => $owner->id]);
    DB::table('password_reset_tokens')->insert(['email' => $guide->email, 'token' => 'y', 'created_at' => now()]);
    demoReset()->assertRedirect('/agent');

    expect(DemoData::snapshot())->toBe($before)->and($before['password_reset_events'])->toHaveCount(1);
});

test('[U1-5] 始める途中で失敗すると、DB は前のままで、画面に失敗が出て、もう一度押すと始まる', function (string $sql) {
    actingAs(DemoData::owner());
    $before = DemoData::snapshot();
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = $log->level.' '.json_encode([$log->message, $log->context], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    });
    Storage::disk(WorkReportFile::DISK)->put('work-report-files/orphan.pdf', '前からあるファイル');
    demoFailOnce(fn (string $query): bool => str_starts_with($query, $sql));

    from('/agent')->followingRedirects()->post('/owner/demo')->assertOk()->assertSee(StartDemo::FAILED);
    expect(DemoData::snapshot())->toBe($before)
        // 置いたサンプルのファイルは残らず、前からあるファイルは残る
        ->and(Storage::disk(WorkReportFile::DISK)->allFiles())->toBe(['work-report-files/orphan.pdf'])
        ->and($logs)->toHaveCount(1)
        ->and($logs[0] ?? '')->toStartWith('error ')->toContain('わざと起こした失敗')
        ->and($logs[0] ?? '')->not->toContain('$2y$');

    post('/owner/demo')->assertRedirect('/owner/demo');
    expect(Client::query()->count())->toBe(18);
})->with(['パスワードのある表' => ['insert into `users`'], '最後の業務の表' => ['insert into `password_reset_events`'], '印' => ['insert into `demo_runs`'], '数え直し' => ['select count(*) as `aggregate` from `users` where `id` != ? for update']]);

test('[U1-5] リセットの途中で失敗すると、DB は前のままで、画面に失敗が出て、もう一度押すと消える', function (string $sql) {
    actingAs(DemoData::start());
    $before = DemoData::snapshot();
    get('/owner/demo')->assertOk();
    demoFailOnce(fn (string $query): bool => str_starts_with($query, $sql));

    demoReset()->assertRedirect('/owner/demo');
    get('/owner/demo')->assertOk()->assertSee(ResetDemo::FAILED);
    expect(DemoData::snapshot())->toBe($before);

    demoReset()->assertRedirect('/agent');
    expect(User::query()->count())->toBe(1);
})->with(['最初の表' => ['delete from `work_report_events`'], '最後の表' => ['delete from `users`'], '印' => ['delete from `demo_runs`']]);

test('[U1-6] 続けて2回始めると、2回目には始まっていることが出て、件数は増えない。続けて2回リセットすると、2回目には済んでいることが出る', function () {
    actingAs(DemoData::start());
    $before = DemoData::snapshot();
    post('/owner/demo')->assertRedirect('/owner/demo');
    get('/owner/demo')->assertSee(StartDemo::RUNNING);
    expect(DemoData::snapshot())->toBe($before);

    $seen = demoSeen((string) get('/owner/demo')->getContent());
    demoReset(['seen' => $seen])->assertRedirect('/agent');
    get('/agent')->assertSee(DemoController::RESET);
    delete('/owner/demo', ['confirmed' => '1', 'seen' => $seen])->assertRedirect('/agent');
    get('/agent')->assertSee(ResetDemo::OVER);
});

/** 本物のデータのある環境（オーナー・クライアント・契約・見込みとそのファイル） */
function demoRealData(): User
{
    $owner = DemoData::owner();
    Contract::factory()->createOne();
    User::factory()->agent()->createOne();
    ClientContact::factory()->for(User::factory()->clientContact())->createOne();
    Storage::disk(EngineerLeadFile::DISK)->put('engineer-lead-files/real.pdf', '本物');
    EngineerLeadFile::factory()->createOne(['path' => 'engineer-lead-files/real.pdf']);

    return $owner;
}

/** その DB で、正しい件数の目印（印があれば） */
function demoTrueSeen(User $owner): string
{
    return DemoRun::query()->first()?->seenKey(DemoTables::counts($owner->id)) ?? (new DemoRun)->forceFill(['run_key' => ''])->seenKey(DemoTables::counts($owner->id));
}

test('[U1-7] 印が無ければ、本物のデータのある環境へリセットを直接送っても、1行も、1つのファイルも消えない', function () {
    actingAs($owner = demoRealData());
    $before = DemoData::snapshot();

    delete('/owner/demo', ['confirmed' => '1', 'seen' => demoTrueSeen($owner)])->assertRedirect('/agent');

    get('/agent')->assertSee(ResetDemo::OVER);
    expect(DemoData::snapshot())->toBe($before);
    Storage::disk(EngineerLeadFile::DISK)->assertExists('engineer-lead-files/real.pdf');
});

test('[U1-7] 印だけが残り、デモの人が居ない本物の環境では、件数の目印が合っていても、1行も、1つのファイルも消えない', function () {
    actingAs($owner = demoRealData());
    (new DemoRun)->forceFill(['id' => 1, 'owner_user_id' => $owner->id, 'run_key' => 'k', 'initial_counts' => [], 'started_at' => now()])->save();
    $before = DemoData::snapshot();

    demoReset()->assertRedirect('/owner/demo')->assertSessionHasErrors([DemoController::ERROR => ResetDemo::PEOPLE_MISSING]);

    expect(DemoData::snapshot())->toBe($before);
    Storage::disk(EngineerLeadFile::DISK)->assertExists('engineer-lead-files/real.pdf');
});

test('[U1-7] デモの人のうち、どれか1つのロールが居なければ消えない。ドメインが似ているだけの人は、デモの人と見なさない', function (UserRole $role, string $domain) {
    actingAs(DemoData::start());
    foreach (User::query()->where('role', $role)->get(['id', 'email']) as $user) {
        DB::table('users')->where('id', $user->id)->update(['email' => str_replace('@demo.example.com', $domain, $user->email)]);
    }
    $before = DemoData::snapshot();

    demoReset()->assertSessionHasErrors([DemoController::ERROR => ResetDemo::PEOPLE_MISSING]);
    expect(DemoData::snapshot())->toBe($before);
})->with([UserRole::Agent, UserRole::Engineer, UserRole::ClientContact])->with(['@example.com', '@demo.example.com.test', '@xdemo.example.com']);

test('[U1-7] 印に書いたオーナーが居ないか、押した人と違えば消えない', function (Closure $change) {
    /** @var Closure(User): User $change */
    $owner = DemoData::start();
    actingAs($change($owner));
    $before = DemoData::snapshot();

    demoReset()->assertSessionHasErrors([DemoController::ERROR => ResetDemo::OWNER_MISSING]);
    expect(DemoData::snapshot())->toBe($before);
})->with([
    '居ない' => [function (User $owner): User {
        DemoRun::query()->update(['owner_user_id' => 999_999]);

        return $owner;
    }],
    '別のオーナーが押した' => [fn (): User => User::factory()->owner()->createOne()],
    '印の人は、オーナーでない' => [function (User $owner): User {
        DemoRun::query()->update(['owner_user_id' => User::query()->where('role', UserRole::Agent)->value('id')]);

        return $owner;
    }],
]);

test('[U1-7] 押す間にオーナーでなくなった人が、印に書いた本人でも消えない', function () {
    $owner = DemoData::start();
    $seen = DemoData::seen($owner);
    DB::table('users')->where('id', $owner->id)->update(['role' => UserRole::Agent->value]);
    $before = DemoData::snapshot();

    expect(fn () => app(ResetDemo::class)->handle($owner, $seen))->toThrow(DemoNotResetException::class, ResetDemo::OWNER_MISSING);
    expect(DemoData::snapshot())->toBe($before);
});

test('[U1-7] 確かめた印を付けていなければ消えず、付けるよう出る。戻った画面の印は、付いていない', function (array $input) {
    actingAs(DemoData::start());
    $before = DemoData::snapshot();

    $seen = demoSeen((string) get('/owner/demo')->getContent());
    delete('/owner/demo', ['seen' => $seen, ...$input])->assertRedirect('/owner/demo');
    get('/owner/demo')->assertSee('消えることを確かめて、印を付けてください。')->assertDontSee('checked', false);
    expect(DemoData::snapshot())->toBe($before);
})->with(['無い' => [[]], '0' => [['confirmed' => '0']], '空' => [['confirmed' => '']]]);

test('[U1-7] 画面を開いた後に、どれかの種類の件数が変わっていれば消えず、今の件数で見せ直す', function (Closure $change) {
    actingAs($owner = DemoData::start());
    $seen = demoSeen((string) get('/owner/demo')->getContent());
    $change($owner);
    $before = DemoData::snapshot();

    delete('/owner/demo', ['confirmed' => '1', 'seen' => $seen])->assertRedirect('/owner/demo')->assertSessionHasErrors([DemoController::ERROR => ResetDemo::CHANGED]);
    expect(DemoData::snapshot())->toBe($before);

    // 見せ直した画面からは消せる
    demoReset()->assertRedirect('/agent');
    expect(User::query()->count())->toBe(1);
})->with([
    'クライアントが増えた' => [fn () => Client::factory()->createOne()],
    'クライアント担当者が減った' => [fn () => ClientContact::query()->whereNull('user_id')->firstOrFail()->delete()],
    '1件減って、別の種類が1件増えた' => [function (): void {
        ClientContact::query()->whereNull('user_id')->firstOrFail()->delete();
        EngineerLead::factory()->createOne();
    }],
    '人が登録した' => [fn () => User::factory()->agent()->createOne()],
    '見込みが入った' => [fn () => EngineerLead::factory()->createOne()],
    '再設定リンクを出した' => [fn (User $owner) => PasswordResetEvent::factory()->createOne(['user_id' => User::query()->where('email', DemoSample::email('client', 1))->value('id'), 'issued_by_user_id' => $owner->id])],
]);

test('[U1-7] 件数の目印が無い・文字でない・違う送信では消えない', function (mixed $seen) {
    actingAs(DemoData::start());
    $before = DemoData::snapshot();

    demoReset(['seen' => $seen])->assertSessionHasErrors([DemoController::ERROR => ResetDemo::CHANGED]);
    expect(DemoData::snapshot())->toBe($before);
})->with([[null], [''], ['0'], [['x']], [str_repeat('a', 64)]]);

test('[U1-7] リセットして始め直した後に、前の画面から送っても消えない', function () {
    actingAs(DemoData::start());
    $old = demoSeen((string) get('/owner/demo')->getContent());
    demoReset()->assertRedirect('/agent');
    post('/owner/demo')->assertRedirect('/owner/demo');
    $before = DemoData::snapshot();

    delete('/owner/demo', ['confirmed' => '1', 'seen' => $old])->assertSessionHasErrors([DemoController::ERROR => ResetDemo::CHANGED]);
    expect(DemoData::snapshot())->toBe($before)->and(Client::query()->count())->toBe(18);
});

test('[U1-7] 件数を数えた後に増えた行があれば（ロックが効かない DB でも）、消さずに戻す', function () {
    actingAs($owner = DemoData::start());
    $seen = DemoData::seen($owner);
    $isAdded = false;
    DB::listen(function (QueryExecuted $query) use (&$isAdded): void {
        if (! $isAdded && str_starts_with($query->sql, 'delete from `work_report_events`')) {
            $isAdded = true;
            DB::table('clients')->insert(['name' => '数えた後に入った会社']);
        }
    });

    delete('/owner/demo', ['confirmed' => '1', 'seen' => $seen])->assertSessionHasErrors([DemoController::ERROR => ResetDemo::CHANGED]);
    expect($isAdded)->toBeTrue()->and(Client::query()->count())->toBe(18)->and(Contract::query()->count())->toBe(64);
});

test('[U1-8] 始めた後に登録した人がいれば、その人数が別に出る。いなければ出ない', function () {
    actingAs(DemoData::start());
    get('/owner/demo')->assertOk()->assertDontSee('始めた後に登録した人');
    Engineer::factory()->count(2)->create();

    $page = get('/owner/demo')->assertOk()->assertSee('デモを始めた後に登録した人が2人います。');
    expect(demoRows((string) $page->getContent()))->toMatchArray(['ユーザー（オーナーのほか）' => ['67', '69'], 'エンジニア' => ['40', '42']]);
});

test('[U1-8] デモ中でないときにデモの画面を開くと、ダッシュボードへ移る', function () {
    actingAs(DemoData::owner());
    get('/owner/demo')->assertRedirect('/agent');
});

test('[U1-9] 始めるときもリセットのときも、TRUNCATE と、外部キーの検査を止める文を使わない', function () {
    $owner = DemoData::owner();
    $sql = [];
    DB::listen(function (QueryExecuted $query) use (&$sql): void {
        $sql[] = strtolower($query->sql);
    });
    DemoData::start($owner);
    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));

    $deletes = array_values(array_filter($sql, fn (string $query): bool => str_starts_with($query, 'delete')));
    expect(array_filter($sql, fn (string $query): bool => preg_match('/truncate|foreign_key_checks|drop |alter /', $query) === 1))->toBe([])
        ->and($deletes)->toHaveCount(count(DemoTables::EMPTIED) + count(DemoTables::SELECTED) + 1)
        ->and(count($sql))->toBeLessThan(200);
});

test('別の画面の直前の入力とその誤りは、デモの画面に出さない', function () {
    actingAs(DemoData::start());
    withSession(['_old_input' => ['confirmed' => '1'], 'errors' => ['default' => ['format' => ':message', 'messages' => ['confirmed' => ['別の画面の誤り']]]]]);
    get('/owner/demo')->assertOk()->assertDontSee('別の画面の誤り')->assertDontSee('checked', false);
});

/** デモの中の、ロールごとの1人 */
function demoPerson(string $kind): User
{
    return User::query()->where('email', DemoSample::email($kind, 1))->sole();
}

test('[U1-10] デモの間は、4つのロールの入口と、ログイン・登録リンク・面談の補足の画面に帯が出て、リンクはオーナーだけに出る。デモでなければ、どこにも出ない', function () {
    RegistrationForm::config();
    $invitation = str_repeat('a', 43);
    $supplement = str_repeat('b', 40);
    $link = 'href="'.route('owner.demo.show').'"';
    // オーナー・エージェント・エンジニア・担当者の入口と、ログインの要らない画面
    $screens = function (User ...$people) use ($invitation, $supplement): array {
        $pages = [];
        foreach ($people as $person) {
            demoActAs($person);
            $pages[] = (string) get(route($person->role->homeRouteName()))->assertOk()->getContent();
        }
        auth()->logout();
        foreach (['/login', "/invitations/{$invitation}", "/interview-supplements/{$supplement}", '/forgot-password'] as $path) {
            $pages[] = (string) get($path)->assertOk()->getContent();
        }

        return $pages;
    };

    $owner = DemoData::start();
    Invitation::factory()->withToken($invitation)->createOne();
    InterviewSupplementLink::factory()->withToken($supplement)->createOne();
    $pages = $screens($owner, demoPerson('agent'), demoPerson('engineer'), demoPerson('client'));
    expect(array_map(fn (string $html): int => substr_count($html, DEMO_BANNER), $pages))->toBe(array_fill(0, 8, 1))
        ->and(array_map(fn (string $html): bool => str_contains($html, $link), $pages))->toBe([true, ...array_fill(0, 7, false)]);

    demoActAs($owner);
    demoReset()->assertRedirect('/agent');
    Invitation::factory()->withToken($invitation)->createOne();
    InterviewSupplementLink::factory()->withToken($supplement)->createOne();
    $pages = $screens($owner, User::factory()->agent()->createOne(), Engineer::factory()->createOne()->user()->sole(), ClientContact::factory()->for(User::factory()->clientContact())->createOne()->user()->sole());
    expect(array_map(fn (string $html): int => substr_count($html, DEMO_BANNER), $pages))->toBe(array_fill(0, 8, 0))
        ->and(array_filter($pages, fn (string $html): bool => str_contains($html, $link)))->toBe([]);
});

test('[U1-10] デモの間も、エラーの画面と再設定リンクの画面は、印を読まず、帯も出さない', function () {
    actingAs(DemoData::start());
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        $reads += str_contains($query->sql, 'demo_runs') ? 1 : 0;
    });
    get('/no-such-page')->assertNotFound()->assertDontSee(DEMO_BANNER);
    demoActAs(demoPerson('engineer'));
    get('/agent')->assertForbidden()->assertDontSee(DEMO_BANNER);
    auth()->logout();
    get('/reset-password/'.str_repeat('a', 64))->assertOk()->assertDontSee(DEMO_BANNER);
    expect($reads)->toBe(0);

    get('/login')->assertOk();
    expect($reads)->toBe(1);
});

test('[U1-11] 帯を出す画面で印を読めなければ、帯の無い画面でなく、500 の画面になる', function (string $kind, string $path) {
    DemoData::start();
    if ($kind !== '') {
        actingAs($kind === 'owner' ? User::query()->where('role', UserRole::Owner)->sole() : demoPerson($kind));
    }
    config(['app.debug' => false]);
    get($path)->assertOk();
    DB::connection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_contains($query, 'demo_runs')) {
            throw new QueryException('mysql', $query, $bindings, new RuntimeException('読めない'));
        }
    });

    get($path)->assertStatus(500)->assertSee('最初の画面へ戻る')->assertDontSee(DEMO_BANNER);
})->with([['owner', '/agent'], ['agent', '/agent/clients'], ['engineer', '/engineer'], ['client', '/client'], ['', '/login']]);

test('デモ中かは、呼ぶたびに DB を読み、前の答えを覚えない', function () {
    $owner = DemoData::owner();
    $mode = app(DemoMode::class);
    expect($mode->isActive())->toBeFalse()->and($mode->current())->toBeNull();
    DemoData::start($owner);
    expect($mode->isActive())->toBeTrue()->and($mode->current()?->owner_user_id)->toBe($owner->id);
    DemoRun::query()->delete();
    expect($mode->isActive())->toBeFalse();
});

test('[U1-13] デモの画面・始める・リセットは、オーナーだけができる。ほかのロール（サンプルの人も）は 403、未ログインは /login で、何も変わらない', function (string $who, bool $isDemo) {
    $owner = $isDemo ? DemoData::start() : DemoData::owner();
    $person = match (true) {
        $who === 'guest' => null,
        $isDemo => demoPerson($who),
        $who === 'agent' => User::factory()->agent()->createOne(),
        $who === 'engineer' => Engineer::factory()->createOne()->user()->sole(),
        default => ClientContact::factory()->for(User::factory()->clientContact())->createOne()->user()->sole(),
    };
    $seen = demoTrueSeen($owner);
    if ($person !== null) {
        actingAs($person);
    }
    $before = DemoData::snapshot();

    foreach ([get('/owner/demo'), post('/owner/demo'), delete('/owner/demo', ['confirmed' => '1', 'seen' => $seen]), delete('/owner/demo')] as $response) {
        $person === null ? $response->assertRedirect('/login') : $response->assertForbidden();
    }
    expect(DemoData::snapshot())->toBe($before);
    foreach (['viewAny', 'create', 'deleteAny'] as $ability) {
        expect(Gate::forUser($person)->allows($ability, DemoRun::class))->toBeFalse()
            ->and(Gate::forUser($owner)->allows($ability, DemoRun::class))->toBeTrue();
    }
})->with(['agent', 'engineer', 'client', 'guest'])->with(['デモ中' => [true], 'デモでない' => [false]]);

test('[U1-13] APP_ENV=production でも、始めてリセットでき、ほかのロールは 403', function () {
    $owner = DemoData::owner();
    $before = DemoData::snapshot();
    ProductionBoot::run(function () use ($owner): void {
        actingAs($owner);
        withSession(['_token' => 'csrf']);
        post('/owner/demo', ['_token' => 'csrf'])->assertRedirect('/owner/demo');
        expect(Client::query()->count())->toBe(18);
        get('/owner/demo')->assertOk()->assertSee(DEMO_BANNER);

        demoActAs(demoPerson('agent'));
        withSession(['_token' => 'csrf']);
        post('/owner/demo', ['_token' => 'csrf'])->assertForbidden();

        demoActAs($owner);
        withSession(['_token' => 'csrf']);
        demoReset(['_token' => 'csrf'])->assertRedirect('/agent');
    });
    expect(DemoData::snapshot())->toBe($before);
});

test('[U1-14] 始めた直後は、サンプルの誰も、ありがちなパスワードでログインできない。元の値は、どこにも残らない', function () {
    actingAs(DemoData::start());
    expect(User::query()->where('email', 'like', '%@'.DemoSample::MAIL_DOMAIN)->distinct()->count('password'))->toBe(1);
    $hash = demoPerson('agent')->password;
    foreach (['', 'password', 'demo', 'tulpa', 'demo.example.com', 'owner@tulpa.test', 'demodemodemo', 'passwordpassword', $hash] as $guess) {
        expect(Hash::check($guess, $hash))->toBeFalse();
    }
    auth()->logout();
    foreach (['agent', 'engineer', 'client'] as $index => $kind) {
        (new SessionClient("10.0.1.{$index}"))->post('/login', ['email' => DemoSample::email($kind, 1), 'password' => 'password'])->assertRedirect('/login')->assertSessionHasErrors('email');
    }
});

/** DB では確定したのに、その応答を受け取れなかった形にする。確定していなかった形は DemoRaceTest */
function demoLoseCommitted(): void
{
    Event::listen(TransactionCommitted::class, function () use (&$isLost): void {
        if (! $isLost) {
            $isLost = true;
            throw new RuntimeException('確定の応答が無い');
        }
    });
}

test('始める処理が確定の所で失敗したら、元のままとは言い切らず、画面を開き直して確かめるよう出る', function () {
    actingAs(DemoData::owner());
    demoLoseCommitted();

    from('/agent')->followingRedirects()->post('/owner/demo')->assertOk()->assertSee(StartDemo::UNCERTAIN)->assertDontSee(StartDemo::FAILED)->assertSee(DEMO_BANNER);
    expect(Client::query()->count())->toBe(18);
});

test('リセットが確定の所で失敗したら、元のままとは言い切らず、開き直して確かめるよう、デモ中でなくても開ける画面に出る', function () {
    actingAs(DemoData::start());
    $seen = demoSeen((string) get('/owner/demo')->getContent());
    demoLoseCommitted();

    from('/owner/demo')->followingRedirects()->delete('/owner/demo', ['confirmed' => '1', 'seen' => $seen])->assertOk()
        ->assertSee(ResetDemo::UNCERTAIN)->assertDontSee(ResetDemo::FAILED)->assertDontSee(DEMO_BANNER);
    expect(Client::query()->count())->toBe(0);
});

test('リセットの記録は、ファイルを消す前に残す。残せなければ、DB もファイルも元のまま', function () {
    actingAs(DemoData::start());
    $disk = Storage::disk(WorkReportFile::DISK);
    $disk->put('work-report-files/a.pdf', '中身');
    WorkReportFile::factory()->createOne(['path' => 'work-report-files/a.pdf']);
    $before = DemoData::snapshot();
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs, $disk): void {
        $logs[] = [$log->message, $disk->exists('work-report-files/a.pdf')];
        if (count($logs) === 1) {
            throw new RuntimeException('ログを書けない');
        }
    });

    demoReset()->assertRedirect('/owner/demo');
    expect(DemoData::snapshot())->toBe($before);
    $disk->assertExists('work-report-files/a.pdf');

    demoReset()->assertRedirect('/agent');
    $message = 'デモのリセットで、DB の行を消した。続けてファイルを消し、確定する';
    expect($logs)->toBe([[$message, true], ['デモをリセットできなかった', true], [$message, true]]);
    $disk->assertMissing('work-report-files/a.pdf');
});

/** $isWritable に合う文のほかは、ログに書けない形にする */
function demoBreakLog(Closure $isWritable): void
{
    Log::listen(function (MessageLogged $log) use ($isWritable): void {
        if (! $isWritable($log->message)) {
            throw new RuntimeException('ログを書けない');
        }
    });
}

test('ログを1行も書けなければ、始めない。置いたファイルも残らず、理由の文が画面に出る', function () {
    actingAs(DemoData::owner());
    $before = DemoData::snapshot();
    $disk = Storage::disk(WorkReportFile::DISK);
    $disk->put('work-report-files/orphan.pdf', '前からあるファイル');
    demoBreakLog(fn (): bool => false);

    from('/agent')->followingRedirects()->post('/owner/demo')->assertOk()->assertSee(StartDemo::FAILED)->assertDontSee(DEMO_BANNER);
    expect(DemoData::snapshot())->toBe($before)->and($disk->allFiles())->toBe(['work-report-files/orphan.pdf']);
});

test('ログを1行も書けなければ、リセットしない。DB もファイルも元のままで、理由の文が画面に出る', function () {
    actingAs(DemoData::start());
    $before = DemoData::snapshot();
    $files = Storage::disk(WorkReportFile::DISK)->allFiles();
    $seen = demoSeen((string) get('/owner/demo')->getContent());
    demoBreakLog(fn (): bool => false);

    from('/owner/demo')->followingRedirects()->delete('/owner/demo', ['confirmed' => '1', 'seen' => $seen])->assertOk()->assertSee(ResetDemo::FAILED)->assertSee(DEMO_BANNER);
    expect(DemoData::snapshot())->toBe($before)->and($files)->toHaveCount(16)->and(Storage::disk(WorkReportFile::DISK)->allFiles())->toBe($files);
});

test('確定の所で失敗し、その失敗をログに書けなくても、開き直して確かめるよう出る。始めるときに置いたファイルは消さない', function () {
    actingAs(DemoData::owner());
    demoBreakLog(fn (string $message): bool => in_array($message, ['デモを始める', 'デモのリセットで、DB の行を消した。続けてファイルを消し、確定する'], true));
    demoLoseCommitted();
    from('/agent')->followingRedirects()->post('/owner/demo')->assertOk()->assertSee(StartDemo::UNCERTAIN)->assertSee(DEMO_BANNER);
    expect(Storage::disk(WorkReportFile::DISK)->allFiles())->toHaveCount(16);

    $seen = demoSeen((string) get('/owner/demo')->getContent());
    demoLoseCommitted();
    from('/owner/demo')->followingRedirects()->delete('/owner/demo', ['confirmed' => '1', 'seen' => $seen])->assertOk()->assertSee(ResetDemo::UNCERTAIN)->assertDontSee(DEMO_BANNER);
});

/** デモの画面の「ほかの立場で見る」の中（タグを除き、続く空白を1つにしたもの） */
function demoGuideText(): string
{
    $html = (string) get('/owner/demo')->assertOk()->getContent();

    return preg_match('#<section[^>]*>\s*<h2[^>]*>\s*ほかの立場で見る\s*</h2>.*?</section>#s', $html, $found) === 1 ? trim((string) preg_replace('/\s+/u', ' ', strip_tags($found[0]))) : '';
}

test('[U2-5][U2-6] デモの画面に、3人の氏名・メールアドレス・見どころと、再設定リンクの一覧へのリンクと、送っていないことが出る。開いても、何も変わらない', function () {
    actingAs(DemoData::start());
    $before = DemoData::snapshot();

    get('/owner/demo')->assertOk()->assertSee('デモの間は、メールも通知も送っていません。')
        ->assertSee('href="'.route('owner.password-resets.index').'"', false)->assertDontSee('role="alert"', false);
    $text = demoGuideText();
    foreach ([['agent', 'オーナーだけの操作はできません。'], ['engineer', '今の契約が2件あります。'], ['client', '自社に届いた稼働報告だけを見ます。']] as [$kind, $highlight]) {
        $person = demoPerson($kind);
        expect($text)->toContain("ロール {$person->role->label()} 氏名 {$person->name} メールアドレス {$person->email} 見どころ ")->toContain($highlight);
    }
    expect($text)->toContain('別のブラウザかプライベートウィンドウで開き')
        ->and($text)->not->toContain('見つかりません')
        ->and(DemoData::snapshot())->toBe($before);
});

test('[U2-5] 一覧から3人分の再設定リンクを出し、パスワードを決めてログインすると、それぞれの入口に着く。オーナーのログインは切れない', function () {
    DemoData::owner();
    $owner = new SessionClient;
    $owner->post('/login', ['email' => 'owner@tulpa.test', 'password' => 'password'])->assertRedirect('/');
    $owner->post('/owner/demo')->assertRedirect('/owner/demo');

    foreach (['agent' => '/agent', 'engineer' => '/engineer', 'client' => '/client'] as $kind => $home) {
        $person = demoPerson($kind);
        $owner->get('/owner/password-resets')->assertOk()->assertSee($person->email)->assertSee('action="'.route('owner.password-resets.store', $person).'"', false);
        $issued = (string) $owner->post("/owner/password-resets/{$person->id}", ['version' => ''])->assertOk()->getContent();
        expect(preg_match('#https?://[^/\s"<]+(/reset-password/[0-9a-f]{64})#', $issued, $link))->toBe(1);

        $guest = new SessionClient('10.0.2.'.($person->id % 200));
        $guest->get($link[1] ?? '')->assertOk();
        $guest->post($link[1] ?? '', ['email' => $person->email, 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'])->assertRedirect('/login');
        $guest->post('/login', ['email' => $person->email, 'password' => 'himitsu-no-aikotoba'])->assertRedirect('/');
        $guest->get('/')->assertRedirect($home);
        $guest->get($home)->assertOk()->assertSee($person->name)->assertSee(DEMO_BANNER);
    }
    $owner->get('/owner/demo')->assertOk();
});

test('[U2-5] APP_URL が http:// の本番では、デモの画面に、再設定リンクを出せない理由が出る', function () {
    actingAs(DemoData::start());
    config(['app.url' => 'http://tulpa.example.com']);

    ProductionBoot::run(function (): void {
        $refusal = (string) app(IssuePasswordResetLink::class)->screenRefusal();
        expect($refusal)->toContain('https://')
            ->and(demoGuideText())->toContain($refusal)
            ->and(demoGuideText())->not->toContain('別のブラウザか')
            ->and(demoGuideText())->toContain(demoPerson('agent')->email);
    });
});

test('[U2-6] 印だけがあり、デモの人が居ない本物の環境では、3人とも見つからないと出て、本物の人は出ない', function (bool $hasOtherRole) {
    $owner = demoRealData();
    if ($hasOtherRole) {
        // メールアドレスだけが合い、ロールの違う人も出さない
        User::factory()->agent()->createOne(['name' => '本物の人', 'email' => DemoSample::email('engineer', 1)]);
    }
    (new DemoRun)->forceFill(['id' => 1, 'owner_user_id' => $owner->id, 'run_key' => 'k', 'initial_counts' => [], 'started_at' => now()])->save();
    actingAs($owner);

    $text = demoGuideText();
    expect(substr_count($text, 'サンプルの人が見つかりません。'))->toBe(3)->and($text)->not->toContain('見どころ');
    foreach (User::query()->get(['name', 'email']) as $user) {
        expect($text)->not->toContain($user->name)->and($text)->not->toContain($user->email);
    }
})->with(['サンプルの人が居ない' => [false], 'ロールが違う' => [true]]);

test('[U2-7] 決めたパスワードでログイン中のデモの人は、リセットの後の次の操作でログイン画面へ戻り、同じパスワードで入れない', function (string $driver) {
    config(['session.driver' => $driver]);
    $owner = DemoData::start();
    $people = [];
    foreach (['agent' => '/agent', 'engineer' => '/engineer', 'client' => '/client'] as $kind => $home) {
        $person = demoPerson($kind);
        $person->forceFill(['password' => 'himitsu-no-aikotoba'])->save();
        $client = new SessionClient('10.0.3.'.($person->id % 200));
        $client->post('/login', ['email' => $person->email, 'password' => 'himitsu-no-aikotoba'])->assertRedirect('/');
        $client->get($home)->assertOk();
        $people[] = [$client, $home, $person->email];
    }

    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));

    foreach ($people as [$client, $home, $email]) {
        $client->get($home)->assertRedirect('/login');
        $client->post('/login', ['email' => $email, 'password' => 'himitsu-no-aikotoba'])->assertRedirect('/login')->assertSessionHasErrors('email');
        expect($client->isAuthenticated())->toBeFalse();
    }
})->with(['array', 'database']);

test('行が指すファイルは、リセットで消える。行が指さないファイルは残り、断ったリセットでは1つも消えない', function () {
    actingAs($owner = DemoData::start());
    $disk = Storage::disk(WorkReportFile::DISK);
    foreach (['work-report-files/a.pdf', 'engineer-lead-files/b.pdf', 'work-report-files/orphan.pdf'] as $path) {
        $disk->put($path, '中身');
    }
    WorkReportFile::factory()->createOne(['path' => 'work-report-files/a.pdf']);
    EngineerLeadFile::factory()->createOne(['path' => 'engineer-lead-files/b.pdf']);

    demoReset(['seen' => 'x'])->assertSessionHasErrors([DemoController::ERROR => ResetDemo::CHANGED]);
    // 足した3つと、サンプルの16
    expect($disk->allFiles())->toHaveCount(19);

    demoReset()->assertRedirect('/agent');
    expect($disk->allFiles())->toBe(['work-report-files/orphan.pdf']);
});

test('ファイルを消せなければ、DB は元のままで理由が出る。先に消えたファイルがあっても、直した後にもう一度リセットできる', function () {
    actingAs(DemoData::start());
    $disk = Storage::disk(WorkReportFile::DISK);
    $disk->put('work-report-files/a.pdf', '中身');
    WorkReportFile::factory()->createOne(['path' => 'work-report-files/a.pdf']);
    // ファイルの場所にディレクトリがあると、消せない
    $disk->put('engineer-lead-files/b.pdf/inner', '中身');
    EngineerLeadFile::factory()->createOne(['path' => 'engineer-lead-files/b.pdf']);
    $before = DemoData::snapshot();

    demoReset()->assertRedirect('/owner/demo')->assertSessionHasErrors([DemoController::ERROR => ResetDemo::FILE_NOT_DELETED]);
    expect(DemoData::snapshot())->toBe($before);
    $disk->assertMissing('work-report-files/a.pdf');

    $disk->deleteDirectory('engineer-lead-files/b.pdf');
    demoReset()->assertRedirect('/agent');
    expect(User::query()->count())->toBe(1);
});

test('ファイルを消し始めた後に失敗したら、元のままとは言わず、もう一度リセットできると出る', function (bool $isLogBroken) {
    actingAs(DemoData::start());
    $disk = Storage::disk(WorkReportFile::DISK);
    $disk->put('work-report-files/a.pdf', '中身');
    WorkReportFile::factory()->createOne(['path' => 'work-report-files/a.pdf']);
    $disk->put('engineer-lead-files/b.pdf/inner', '中身');
    EngineerLeadFile::factory()->createOne(['path' => 'engineer-lead-files/b.pdf']);
    $seen = demoSeen((string) get('/owner/demo')->getContent());
    $before = DemoData::snapshot();
    Log::listen(function (MessageLogged $log) use ($isLogBroken): void {
        if ($isLogBroken && $log->message === 'リセットで、ファイルを消せなかった') {
            throw new RuntimeException('ログを書けない');
        }
    });

    from('/owner/demo')->followingRedirects()->delete('/owner/demo', ['confirmed' => '1', 'seen' => $seen])->assertOk()
        ->assertSee($isLogBroken ? ResetDemo::FAILED_AFTER_FILES : ResetDemo::FILE_NOT_DELETED)
        ->assertSee('登録した内容は元に戻しましたが、添付のファイルは、一部が消えていることがあります。もう一度リセットできます。')
        ->assertDontSee('データは元のままです');
    expect(DemoData::snapshot())->toBe($before);
    $disk->assertMissing('work-report-files/a.pdf');

    $disk->deleteDirectory('engineer-lead-files/b.pdf');
    demoReset()->assertRedirect('/agent');
    expect(User::query()->count())->toBe(1);
})->with(['消せない' => [false], '思わぬ失敗' => [true]]);

test('[U3-4] デモの間に画面から提出したファイルも、サンプルのファイルも、リセットで無くなる。断ったリセットでは、1つも無くならない', function () {
    $owner = DemoData::start();
    $disk = Storage::disk(WorkReportFile::DISK);
    $disk->put('work-report-files/orphan.pdf', '前からあるファイル');
    $report = WorkReport::query()->where('status', WorkReportStatus::Returned)->whereRelation('contract.engineer.user', 'email', DemoSample::email('engineer', 1))->sole();
    $month = ['contract' => $report->contract_id, 'month' => $report->target_month->format('Y-m')];
    actingAs(User::query()->where('email', DemoSample::email('engineer', 1))->sole());
    preg_match('/name="opened_records" value="([^"]+)"/', (string) get(route('engineer.contracts.work-report-files.create', $month))->assertOk()->getContent(), $matches);
    post(route('engineer.contracts.work-report-files.store', $month), [
        'opened_records' => $matches[1] ?? '', 'file' => UploadedFile::fake()->createWithContent('現場の書式.pdf', SamplePdf::make('submitted')), 'hours' => '120', 'minutes' => '0',
    ])->assertSessionHasNoErrors()->assertRedirect();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Submitted)
        ->and($files = $disk->allFiles())->toHaveCount(18)->toContain((string) $report->file?->path);

    demoActAs($owner);
    demoReset(['seen' => 'x'])->assertSessionHasErrors([DemoController::ERROR => ResetDemo::CHANGED]);
    expect($disk->allFiles())->toBe($files);

    demoReset()->assertRedirect('/agent');
    expect($disk->allFiles())->toBe(['work-report-files/orphan.pdf']);
});

test('[U3-4] サンプルのファイルを置けなければ始まらず、DB は前のままで、直した後にもう一度始められる', function () {
    actingAs(DemoData::owner());
    $before = DemoData::snapshot();
    $disk = Storage::disk(WorkReportFile::DISK);
    // ディレクトリの場所にファイルがあると、置けない
    $disk->put(WorkReportFile::DIRECTORY, '中身');

    from('/agent')->followingRedirects()->post('/owner/demo')->assertOk()->assertSee(StartDemo::FAILED);
    expect(DemoData::snapshot())->toBe($before)->and($disk->allFiles())->toBe([WorkReportFile::DIRECTORY]);

    $disk->delete(WorkReportFile::DIRECTORY);
    post('/owner/demo')->assertRedirect('/owner/demo');
    expect($disk->allFiles())->toHaveCount(16);
});

test('[U5-2] 印だけが残った本物の環境で、手順書に書いた SQL を実行すると、印の行だけが消えて帯が消え、本物のデータは変わらない', function () {
    $owner = DemoData::owner();
    $client = Client::factory()->createOne(['name' => '本物の株式会社']);
    User::factory()->agent()->createOne();
    $before = DemoData::snapshot();
    (new DemoRun)->forceFill(['id' => DemoRun::ONLY_ID, 'owner_user_id' => $owner->id, 'run_key' => 'x', 'initial_counts' => [], 'started_at' => now()])->save();
    actingAs($owner);
    get('/agent/clients')->assertOk()->assertSee('デモ中')->assertSee($client->name);

    $people = DB::connection()->getPdo()->query(DemoData::guideSql('SELECT name, email FROM users'));
    expect($people === false ? [] : $people->fetchAll())->toHaveCount(2);
    DB::connection()->getPdo()->exec(DemoData::guideSql('DELETE FROM demo_runs'));

    get('/agent/clients')->assertOk()->assertDontSee('デモ中')->assertSee($client->name);
    expect(DemoData::snapshot())->toBe($before);
});

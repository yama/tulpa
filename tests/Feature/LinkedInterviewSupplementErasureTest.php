<?php

use App\Actions\DeleteEngineerLead;
use App\Actions\EraseLinkedInterviewSupplement;
use App\Enums\UserRole;
use App\Exceptions\LinkedInterviewSupplementNotErasableException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;
use Tests\Support\RegistrationForm;
use Tests\Support\SessionClient;
use Tests\Support\StoredText;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// リンクから届いた面談の補足の本文を、エージェントとオーナーが消す（ExecPlan 036 U4。access-control-and-roles.md「6.18」）。
// テストの名前の先頭の [U4-n] は、受け入れ条件の [U4] の n 行目。別のプロセスと本当に重ねるのは InterviewSupplementLinkRaceTest

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo'));
    RegistrationForm::config();
});

const LINKED_TEXT = 'チームの設計を2年まとめた経験を話せませんでした';
const LINKED_ENTRY = '本文を消す画面へ進む';

/**
 * リンクから届いた文
 *
 * @param  array<string, mixed>  $attributes
 */
function linkedText(EngineerLead $lead, array $attributes = []): InterviewSupplement
{
    return InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => LINKED_TEXT, ...$attributes]);
}

function linkedErasure(InterviewSupplement $supplement): string
{
    return "/agent/engineer-leads/{$supplement->engineer_lead_id}/interview-supplements/{$supplement->id}/erasure";
}

/**
 * 表の行のそのまま
 *
 * @return array<mixed>
 */
function linkedRow(InterviewSupplement $supplement): array
{
    return get_object_vars(DB::table('interview_supplements')->where('id', $supplement->id)->sole());
}

test('[U4-1] 正常系の通し: 2通のうち1通を、本文の出る確認の画面を挟んで消すと、詳細に、消した人・日時と、リンクから届いた文だったことが残り、本文は、DB・画面・応答・セッション・ログのどこにも無い。もう1通は残る', function (UserRole $role, string $name) {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'assigned_agent_id' => User::factory()->agent()->createOne()->id]);
    $link = InterviewSupplementLink::factory()->for($lead)->createOne(['received_count' => 2]);
    $erased = linkedText($lead, ['logged_at' => '2027-02-01 09:00:00']);
    $kept = linkedText($lead, ['content' => '残す文', 'logged_at' => '2027-02-01 09:30:00']);
    $actor = User::factory()->createOne(['role' => $role, 'name' => $name]);
    $login = function () use ($actor): SessionClient {
        $client = new SessionClient('10.0.0.1');
        $client->post('/login', ['email' => $actor->email, 'password' => 'password'])->assertRedirect();

        return $client;
    };
    $client = $login();
    $detail = "/agent/engineer-leads/{$lead->id}";
    $page = (string) $client->get($detail)->assertOk()->assertSee('href="'.url(linkedErasure($erased)).'"', false)->assertSee('href="'.url(linkedErasure($kept)).'"', false)->getContent();
    expect(substr_count($page, LINKED_ENTRY))->toBe(2);

    travelTo(CarbonImmutable::parse('2027-02-01 15:00:00', 'Asia/Tokyo'));
    // 前のセッションは切れている
    $client = $login();
    $confirm = $client->get(linkedErasure($erased))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertSeeInOrder(['山田 花子', '元に戻せません', 'リンクから届いた文です。本人が書いたかは確かめていません。', '2027-02-01 09:00', LINKED_TEXT, '本文を消す'])->assertDontSee('残す文')->assertDontSee(LINKED_ENTRY);
    PageHeading::assertOne((string) $confirm->getContent(), 'リンクから届いた文の本文の削除');
    // 開いただけでは消えない
    expect(linkedRow($erased)['content'])->toBe(LINKED_TEXT);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => $client->post(linkedErasure($erased), ['_method' => 'DELETE']));
    $response->assertRedirect(url($detail));
    expect(linkedRow($erased))->toBe(['id' => $erased->id, 'engineer_lead_id' => $lead->id, 'source' => 'link', 'content' => null, 'logged_at' => '2027-02-01 09:00:00', 'erased_at' => '2027-02-01 15:00:00', 'erased_by_user_id' => $actor->id])
        ->and(linkedRow($kept))->toMatchArray(['content' => '残す文', 'erased_at' => null, 'erased_by_user_id' => null])
        // 消しても、送れる数は戻らない
        ->and($link->refresh()->received_count)->toBe(2);

    $session = StoredText::plain($client->storedSession());
    $after = (string) $client->get($detail)->assertOk()->assertSee('リンクから届いた文の本文を消しました。')->assertSee("{$name}が 2027-02-01 15:00 に消した")->assertSee('残す文')->getContent();
    // 跡には、リンクから届いた文だった印が残り、消す入口は、残したほうにだけ出る
    expect(substr_count($after, 'リンクから届いた文です。本人が書いたかは確かめていません。'))->toBe(2)->and(substr_count($after, LINKED_ENTRY))->toBe(1);

    $places = ['応答' => $response->headers."\n".$response->getContent(), 'ログ' => $log, 'セッション' => $session, '詳細' => $after];
    foreach (['一覧' => '/agent/engineers', '確認' => linkedErasure($erased), '削除の確認' => "{$detail}/deletion", '入口' => '/agent'] as $place => $url) {
        $places[$place] = (string) $client->get($url)->getContent();
    }
    foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
        $places[$table] = DB::table($table)->get()->toJson();
    }
    $found = array_keys(array_filter($places, fn (string $text): bool => str_contains(StoredText::plain($text), 'チームの設計')));
    expect($found)->toBe([]);
    // 上の読み方で、残した文は見つかる
    expect(StoredText::plain($places['interview_supplements']))->toContain('残す文')->and($session)->toContain('リンクから届いた文の本文を消しました。');
})->with(['佐藤' => [UserRole::Agent, '佐藤'], '高橋' => [UserRole::Owner, '高橋']]);

test('[U4-2] ログインした本人が書いた補足には、消す入口が出ず、直接開いても送っても、無い番号と同じ 404 で、本文は残る', function (bool $isRegistered, bool $isErased) {
    config(['app.debug' => false]);
    $lead = EngineerLead::factory()->createOne();
    if ($isRegistered) {
        Engineer::factory()->for($lead)->createOne();
    }
    $factory = InterviewSupplement::factory()->for($lead);
    $own = ($isErased ? $factory->erased() : $factory)->createOne();
    $before = linkedRow($own);
    foreach ([User::factory()->agent()->createOne(), User::factory()->owner()->createOne()] as $user) {
        actingAs($user);
        get("/agent/engineer-leads/{$lead->id}")->assertOk()->assertDontSee(LINKED_ENTRY)->assertDontSee('/interview-supplements/');
        $missing = "/agent/engineer-leads/{$lead->id}/interview-supplements/999999/erasure";
        foreach ([get(...), delete(...)] as $send) {
            $response = $send(linkedErasure($own))->assertNotFound();
            $none = $send($missing)->assertNotFound();
            $body = fn (TestResponse $answer): string => (string) preg_replace('/(name="_token" value|data-csrf)="[^"]*"/', '', (string) $answer->getContent());
            expect($body($response))->toBe($body($none));
        }
    }
    expect(linkedRow($own))->toBe($before);
})->with(['登録の前' => [false], '登録の後' => [true]])->with(['本文がある' => [false], '消した跡' => [true]]);

test('[U4-3] 正式登録済みの見込みでは、消す入口が出ず、直接開いても送っても、消せない理由が出て本文は残る。前に消した跡と消した人は、登録の後も出る', function () {
    $lead = EngineerLead::factory()->createOne();
    $supplement = linkedText($lead);
    $erased = InterviewSupplement::factory()->for($lead)->fromLink()->erased()->createOne(['erased_by_user_id' => User::factory()->agent()->createOne(['name' => '田中'])->id]);
    Engineer::factory()->for($lead)->createOne();
    actingAs(User::factory()->agent()->createOne());
    $detail = "/agent/engineer-leads/{$lead->id}";
    $before = [linkedRow($supplement), linkedRow($erased)];

    get($detail)->assertOk()->assertSee(LINKED_TEXT)->assertSee('田中が 2027-02-01 10:00 に消した')->assertDontSee(LINKED_ENTRY);
    foreach ([$supplement, $erased] as $target) {
        foreach ([get(...), delete(...)] as $send) {
            $send(linkedErasure($target))->assertRedirect($detail);
            get($detail)->assertSee(LinkedInterviewSupplementNotErasableException::REGISTERED);
        }
    }
    expect([linkedRow($supplement), linkedRow($erased)])->toBe($before);
});

test('[U4-3][U4-4] 送信がロックを取る前に、ほかの操作が済んでいたら、読み直して断り、500 にならない', function (string $interrupt) {
    $lead = EngineerLead::factory()->createOne();
    $supplement = linkedText($lead);
    $other = User::factory()->owner()->createOne();
    actingAs(User::factory()->agent()->createOne());
    get(linkedErasure($supplement))->assertOk();
    $isDone = false;
    // 送信の URL の補足を読んだ直後
    DB::listen(function (QueryExecuted $query) use (&$isDone, $interrupt, $lead, $supplement, $other): void {
        if ($isDone || ! str_starts_with($query->sql, 'select * from `interview_supplements`')) {
            return;
        }
        $isDone = true;
        match ($interrupt) {
            '正式登録' => Engineer::factory()->for($lead)->createOne(),
            '別の人の消去' => DB::table('interview_supplements')->where('id', $supplement->id)->update(['content' => null, 'erased_at' => '2027-02-01 09:59:59', 'erased_by_user_id' => $other->id]),
            default => app(DeleteEngineerLead::class)->handle($other, $lead),
        };
    });
    $response = delete(linkedErasure($supplement));

    expect($isDone)->toBeTrue();
    match ($interrupt) {
        '正式登録' => $response->assertSessionHasErrors(['interview_supplement_erasure' => LinkedInterviewSupplementNotErasableException::REGISTERED]),
        '別の人の消去' => $response->assertSessionHasErrors(['interview_supplement_erasure' => LinkedInterviewSupplementNotErasableException::ALREADY_ERASED]),
        default => $response->assertNotFound(),
    };
    match ($interrupt) {
        '正式登録' => expect(linkedRow($supplement)['content'])->toBe(LINKED_TEXT),
        '別の人の消去' => expect(linkedRow($supplement))->toMatchArray(['erased_at' => '2027-02-01 09:59:59', 'erased_by_user_id' => $other->id]),
        default => expect(InterviewSupplement::query()->count())->toBe(0),
    };
})->with(['正式登録', '別の人の消去', '見込みの削除']);

test('[U4-4] もう消してあるものは、確認の画面も消す操作も、そのことを出し、最初に消した人と日時は変わらない', function () {
    $lead = EngineerLead::factory()->createOne();
    $first = User::factory()->agent()->createOne();
    $supplement = InterviewSupplement::factory()->for($lead)->fromLink()->erased()->createOne(['erased_by_user_id' => $first->id]);
    $before = linkedRow($supplement);
    travelTo(CarbonImmutable::parse('2027-02-02 10:00:00', 'Asia/Tokyo'));
    actingAs(User::factory()->owner()->createOne());

    foreach ([get(...), delete(...)] as $send) {
        $send(linkedErasure($supplement))->assertRedirect("/agent/engineer-leads/{$lead->id}");
        get("/agent/engineer-leads/{$lead->id}")->assertSee(LinkedInterviewSupplementNotErasableException::ALREADY_ERASED);
    }
    expect(linkedRow($supplement))->toBe($before);
});

test('[U4-4] 別の見込みの補足の番号を組み合わせると 404 で、本文は残る', function () {
    $supplement = linkedText(EngineerLead::factory()->createOne());
    $other = EngineerLead::factory()->createOne();
    actingAs(User::factory()->agent()->createOne());
    $path = "/agent/engineer-leads/{$other->id}/interview-supplements/{$supplement->id}/erasure";

    get($path)->assertNotFound()->assertDontSee(LINKED_TEXT);
    delete($path)->assertNotFound();
    expect(linkedRow($supplement)['content'])->toBe(LINKED_TEXT);
});

test('[U4-4] 見込み → 補足の順にロックしてから、正式登録かを読み、1つの更新で消す', function () {
    $supplement = linkedText(EngineerLead::factory()->createOne());
    $actor = User::factory()->agent()->createOne();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = (string) preg_replace('/^(select|update)\b.*?`(engineers|engineer_leads|interview_supplements)`.*?( for update)?$/', '$1 $2$3', $query->sql);
    });
    (new EraseLinkedInterviewSupplement)->handle($actor, $supplement);

    expect($queries)->toBe(['select engineer_leads for update', 'select interview_supplements for update', 'select engineers', 'update interview_supplements']);
});

test('[U4-5] 消した人の無いリンクの消した跡と、消した人のある本人の行と、消していないのに消した人のある行は、DB が拒否する', function (string $source, ?string $erasedAt, bool $hasActor, bool $isAccepted) {
    $lead = EngineerLead::factory()->createOne();
    $actor = User::factory()->agent()->createOne();
    $insert = fn (): bool => DB::table('interview_supplements')->insert(['engineer_lead_id' => $lead->id, 'source' => $source, 'content' => $erasedAt === null ? '文' : null, 'logged_at' => '2027-02-01 09:00:00', 'erased_at' => $erasedAt, 'erased_by_user_id' => $hasActor ? $actor->id : null]);

    $isAccepted ? expect($insert())->toBeTrue() : expect($insert)->toThrow(QueryException::class, 'interview_supplements_eraser_check');
})->with([
    'リンクの跡で、消した人が無い' => ['link', '2027-02-01 10:00:00', false, false],
    '本人の跡で、消した人がある' => ['engineer', '2027-02-01 10:00:00', true, false],
    'リンクの本文があり、消した人がある' => ['link', null, true, false],
    '本人の本文があり、消した人がある' => ['engineer', null, true, false],
    'リンクの跡で、消した人がある' => ['link', '2027-02-01 10:00:00', true, true],
    '本人の跡で、消した人が無い' => ['engineer', '2027-02-01 10:00:00', false, true],
    'リンクの本文がある' => ['link', null, false, true],
    '本人の本文がある' => ['engineer', null, false, true],
]);

test('[U4-6] エンジニアとクライアント担当者は、確認の画面も消す操作も、id の有無によらず 403。未ログインは /login。本文は残る', function () {
    $supplement = linkedText(EngineerLead::factory()->createOne(['email' => 'hanako@example.com']));
    $paths = [linkedErasure($supplement), "/agent/engineer-leads/{$supplement->engineer_lead_id}/interview-supplements/999999/erasure", '/agent/engineer-leads/999999/interview-supplements/999999/erasure'];
    foreach ($paths as $path) {
        get($path)->assertRedirect('/login');
        delete($path)->assertRedirect('/login');
    }
    foreach ([User::factory()->engineer()->createOne(['email' => 'hanako@example.com']), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        foreach ($paths as $path) {
            get($path)->assertForbidden()->assertDontSee(LINKED_TEXT);
            delete($path)->assertForbidden();
        }
    }
    expect(linkedRow($supplement)['content'])->toBe(LINKED_TEXT);
});

test('[U4-6] Policy: リンクの文を消せるのはエージェントとオーナーだけ。本人の文は 404。Policy が拒否すれば、画面も操作も 403', function () {
    $lead = EngineerLead::factory()->createOne();
    $linked = linkedText($lead);
    $own = InterviewSupplement::factory()->for($lead)->createOne();
    foreach (UserRole::cases() as $role) {
        $user = User::factory()->createOne(['role' => $role]);
        $isAgent = in_array($role, [UserRole::Agent, UserRole::Owner], true);
        expect(PolicyProbe::status($user, 'eraseLinked', $linked))->toBe($isAgent ? 200 : 403, $role->value)
            ->and(PolicyProbe::status($user, 'eraseLinked', $own))->toBe($isAgent ? 404 : 403, $role->value);
    }
    actingAs(User::factory()->agent()->createOne());
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'eraseLinked' ? false : null);
    get(linkedErasure($linked))->assertForbidden();
    delete(linkedErasure($linked))->assertForbidden();
    expect(linkedRow($linked)['content'])->toBe(LINKED_TEXT);
});

test('保存の途中で DB の例外が起きると、本文は残り、ログ・トレース・500 の画面に本文が無い', function () {
    config(['app.debug' => false]);
    $supplement = linkedText(EngineerLead::factory()->createOne(), ['content' => 'Naiyou']);
    actingAs(User::factory()->agent()->createOne());
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_starts_with($query, 'update `interview_supplements`')) {
            throw new RuntimeException('DB が落ちた');
        }
    });
    [$response, $log] = TraceLog::capture(fn (): TestResponse => delete(linkedErasure($supplement)));

    $response->assertInternalServerError()->assertDontSee('Naiyou');
    expect($log)->toContain('DB が落ちた')->and($log)->not->toContain('Naiyou')->and(linkedRow($supplement)['content'])->toBe('Naiyou');
});

test('詳細の消した人の氏名は、消した跡が何件あっても、問い合わせの数が増えない', function () {
    actingAs(User::factory()->agent()->createOne());
    $count = function (int $traces): int {
        $lead = EngineerLead::factory()->createOne();
        InterviewSupplement::factory($traces)->for($lead)->fromLink()->erased()->create();
        DB::flushQueryLog();
        DB::enableQueryLog();
        get("/agent/engineer-leads/{$lead->id}")->assertOk();

        return count(DB::getQueryLog());
    };

    expect($count(5))->toBe($count(1));
});

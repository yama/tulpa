<?php

use App\Actions\EraseInterviewNote;
use App\Actions\WriteInterviewNote;
use App\Enums\EngineerLeadStatus;
use App\Enums\InterviewNoteAudience;
use App\Enums\UserRole;
use App\Exceptions\InterviewNoteAlreadyErasedException;
use App\Exceptions\InterviewNoteNotSavedException;
use App\Http\Middleware\EnsureContactIsActive;
use App\Models\ClientContact;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PolicyProbe;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\delete;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 見込みエンジニアの面談メモ（ExecPlan 029 U3。access-control-and-roles.md「6.11」、open-questions.md「2.16」「7.27」）。
// テストの名前の先頭の [U3-n] は、受け入れ条件の [U3] の n 行目。見込みの外部キーの全部は EngineerLeadForeignKeyTest、CHECK 制約の形は EnumCheckGateTest

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-01-08 10:00:00')));

const NOTE_TEXT = '設計の経験が長い。2月に案件を紹介する';
const NOTE_ERASED_MESSAGE = 'この面談メモの本文は、もう消してあります。最初に消した人と日時は、下の「面談メモ」に出ています。';

/**
 * 本文の枠の中の、XPath に当たる要素の文字（空白をまとめる。並び順）
 *
 * @return list<string>
 */
function interviewNoteTexts(string $url, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function interviewNoteUser(string $name = '佐藤', UserRole $role = UserRole::Agent): User
{
    return User::factory()->createOne(['name' => $name, 'role' => $role]);
}

/** 例の見込み「山田 花子」 */
function interviewNoteLead(): EngineerLead
{
    return EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
}

function interviewNoteBy(User $author, EngineerLead $lead, string $content = NOTE_TEXT): InterviewNote
{
    return InterviewNote::factory()->for($lead)->for($author, 'author')->createOne(['content' => $content]);
}

function interviewNoteErasure(InterviewNote $note): string
{
    return route('agent.engineers.leads.interview-notes.erasure.show', [$note->engineer_lead_id, $note]);
}

/**
 * 詳細の「面談メモ」に並ぶ文（書いた人・書いた日時・本文か、消した跡）
 *
 * @return list<string>
 */
function listedInterviewNotes(EngineerLead $lead): array
{
    return interviewNoteTexts(route('agent.engineers.leads.show', $lead), '//section[h2="面談メモ"]//*[self::dd or (self::p and not(a))]');
}

/**
 * 全部の面談メモの、DB の行
 *
 * @return list<array<string, mixed>>
 */
function storedInterviewNotes(): array
{
    $rows = [];
    foreach (InterviewNote::query()->orderBy('id')->get() as $note) {
        $rows[] = $note->getAttributes();
    }

    return $rows;
}

test('[U3-1] 書いた面談メモは、本文・書いた人・日時が、エージェント全員とオーナーの詳細に新しい順で出て、状態を変えても残る', function () {
    [$sato, $suzuki, $takahashi] = [interviewNoteUser(), interviewNoteUser('鈴木'), interviewNoteUser('高橋', UserRole::Owner)];
    $lead = interviewNoteLead();
    $detail = route('agent.engineers.leads.show', $lead);
    $store = route('agent.engineers.leads.interview-notes.store', $lead);

    actingAs($sato);
    expect(listedInterviewNotes($lead))->toBe(['面談メモはまだありません。'])
        ->and(interviewNoteTexts(route('agent.engineers.leads.interview-notes.create', $lead), '//form/@action'))->toBe([$store]);
    post($store, ['content' => NOTE_TEXT])->assertRedirect($detail)->assertSessionHas('notice', '面談メモを保存しました。');
    foreach ([$sato, $suzuki, $takahashi] as $reader) {
        actingAs($reader);
        expect(listedInterviewNotes($lead))->toBe(['佐藤', '2027-01-08 10:00', NOTE_TEXT]);
    }

    travelTo(CarbonImmutable::parse('2027-01-09 11:30:00'));
    actingAs($suzuki);
    post($store, ['content' => "2件目\r\n希望は週4日"])->assertSessionHasNoErrors();
    $both = ['鈴木', '2027-01-09 11:30', '2件目 希望は週4日', '佐藤', '2027-01-08 10:00', NOTE_TEXT];
    expect(listedInterviewNotes($lead))->toBe($both)
        ->and(storedInterviewNotes()[1]['content'])->toBe("2件目\n希望は週4日");

    actingAs($sato);
    put(route('agent.engineers.leads.state.update', $lead), ['opened_status' => 'undecided', 'status' => 'follow_up'])->assertSessionHasNoErrors();
    expect($lead->refresh()->status)->toBe(EngineerLeadStatus::FollowUp)
        ->and(interviewNoteTexts($detail, '//section[h2="状態"]//dd'))->toBe(['継続フォロー'])
        ->and(listedInterviewNotes($lead))->toBe($both);
});

test('[U3-1] 同じ時刻に書いた面談メモは、後に書いたものを先に出す', function () {
    $lead = interviewNoteLead();
    actingAs($agent = interviewNoteUser());
    interviewNoteBy($agent, $lead, '先');
    interviewNoteBy($agent, $lead, '後');

    expect(listedInterviewNotes($lead))->toBe(['佐藤', '2027-01-08 10:00', '後', '佐藤', '2027-01-08 10:00', '先']);
});

test('[U3-2] 自分の面談メモの本文を、本文の出る確認の画面を挟んで消すと、消した人と日時だけが出て、本文はどこにも残らない', function () {
    [$sato, $suzuki] = [interviewNoteUser(), interviewNoteUser('鈴木')];
    $lead = interviewNoteLead();
    $note = interviewNoteBy($sato, $lead);
    interviewNoteBy($suzuki, $lead, '鈴木の1件');
    actingAs($sato);
    $detail = route('agent.engineers.leads.show', $lead);
    $url = interviewNoteErasure($note);

    travelTo(CarbonImmutable::parse('2027-01-08 15:00:00'));
    expect(interviewNoteTexts($detail, '//section[h2="面談メモ"]//a[contains(@href, "erasure")]/@href'))->toBe([$url])
        ->and(interviewNoteTexts($url, '//dd'))->toBe(['山田 花子', '佐藤', '2027-01-08 10:00', NOTE_TEXT])
        ->and(interviewNoteTexts($url, '//form/@action'))->toBe([$url])
        ->and(storedInterviewNotes()[0]['content'])->toBe(NOTE_TEXT);
    delete($url)->assertRedirect($detail)->assertSessionHas('notice', '面談メモの本文を消しました。')->assertDontSee('設計の経験');

    expect(listedInterviewNotes($lead))->toBe(['鈴木', '2027-01-08 10:00', '鈴木の1件', '佐藤が 2027-01-08 15:00 に消した'])
        ->and(storedInterviewNotes()[0])->toBe([
            'id' => $note->id, 'engineer_lead_id' => $lead->id, 'author_user_id' => $sato->id, 'audience' => 'internal', 'content' => null,
            'logged_at' => '2027-01-08 10:00:00', 'erased_by_user_id' => $sato->id, 'erased_at' => '2027-01-08 15:00:00',
        ]);
    foreach ([$detail, '/agent/engineers', '/agent', route('agent.engineers.leads.deletion.show', $lead), route('agent.engineers.leads.interview-notes.create', $lead)] as $page) {
        get($page)->assertOk()->assertDontSee('設計の経験');
    }
    get($url)->assertRedirect($detail)->assertDontSee('設計の経験');
});

test('[U3-2] 面談メモのルートは、書くことと本文を消すことだけで、直すルートは無い', function () {
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_contains($route->uri(), 'interview-note')) {
            $routes[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }

    expect($routes)->toBe([
        'GET|HEAD agent/engineer-leads/{engineerLead}/interview-notes/create',
        'POST agent/engineer-leads/{engineerLead}/interview-notes',
        'GET|HEAD agent/engineer-leads/{engineerLead}/interview-notes/{interviewNote}/erasure',
        'DELETE agent/engineer-leads/{engineerLead}/interview-notes/{interviewNote}/erasure',
    ]);
});

test('[U3-3] ほかのエージェントには消す入口が出ず、確認も消す操作も 403。オーナーは誰の本文でも消せ、跡にオーナーの名前が出る', function () {
    [$sato, $suzuki, $takahashi] = [interviewNoteUser(), interviewNoteUser('鈴木'), interviewNoteUser('高橋', UserRole::Owner)];
    $lead = interviewNoteLead();
    $first = interviewNoteBy($sato, $lead);
    $second = interviewNoteBy($suzuki, $lead, '鈴木の1件');
    $links = fn (): array => interviewNoteTexts(route('agent.engineers.leads.show', $lead), '//a[contains(@href, "erasure")]/@href');

    actingAs($suzuki);
    expect($links())->toBe([interviewNoteErasure($second)]);
    get(interviewNoteErasure($first))->assertForbidden()->assertDontSee('設計の経験');
    delete(interviewNoteErasure($first))->assertForbidden();
    expect(storedInterviewNotes()[0]['content'])->toBe(NOTE_TEXT);

    actingAs($takahashi);
    expect($links())->toBe([interviewNoteErasure($second), interviewNoteErasure($first)]);
    foreach ([$first, $second] as $note) {
        get(interviewNoteErasure($note))->assertOk();
        delete(interviewNoteErasure($note))->assertSessionHasNoErrors();
    }
    expect(listedInterviewNotes($lead))->toBe(['高橋が 2027-01-08 10:00 に消した', '高橋が 2027-01-08 10:00 に消した'])
        ->and($links())->toBe([])
        ->and(array_column(storedInterviewNotes(), 'content'))->toBe([null, null]);
});

test('[U3-4] もう本文を消してある面談メモは、確認の画面も消す操作も、消してあることを出し、最初に消した人と日時を変えない', function () {
    [$sato, $takahashi] = [interviewNoteUser(), interviewNoteUser('高橋', UserRole::Owner)];
    $lead = interviewNoteLead();
    $note = interviewNoteBy($sato, $lead);
    $detail = route('agent.engineers.leads.show', $lead);
    actingAs($sato);
    delete(interviewNoteErasure($note))->assertSessionHasNoErrors();
    $stored = storedInterviewNotes();

    travelTo(CarbonImmutable::parse('2027-01-10 09:00:00'));
    foreach ([$sato, $takahashi] as $user) {
        actingAs($user);
        foreach ([fn () => get(interviewNoteErasure($note)), fn () => delete(interviewNoteErasure($note))] as $send) {
            $send()->assertRedirect($detail)->assertSessionHasErrors(['interview_note_erasure' => NOTE_ERASED_MESSAGE])->assertSessionMissing('notice');
            // assertSessionHasErrors の後では、JSON で持つセッションの誤りの文が次の画面に渡らないので、送り直してから開く
            $send();
            get($detail)->assertSee(NOTE_ERASED_MESSAGE)->assertSee('佐藤が 2027-01-08 10:00 に消した');
        }
    }
    expect(storedInterviewNotes())->toBe($stored);

    // 読んだ後に別の人が消していても、操作がロックして読み直して見つける（$note は、消す前に読んだもの）
    expect(fn () => (new EraseInterviewNote)->handle($takahashi, $note))->toThrow(InterviewNoteAlreadyErasedException::class)
        ->and(storedInterviewNotes())->toBe($stored);
});

test('[U3-4] 本文を消す操作は、渡された面談メモでなく、ロックして読み直した今の行で、消してあるかを見る', function () {
    $stale = interviewNoteBy($sato = interviewNoteUser(), interviewNoteLead());
    (new EraseInterviewNote)->handle($sato, $stale);
    $stored = storedInterviewNotes();
    $takahashi = interviewNoteUser('高橋', UserRole::Owner);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(fn () => (new EraseInterviewNote)->handle($takahashi, $stale))->toThrow(InterviewNoteAlreadyErasedException::class)
        ->and($queries)->toHaveCount(1)
        ->and($queries[0])->toContain('from `interview_notes`')->toEndWith('for update')
        ->and(storedInterviewNotes())->toBe($stored);
});

test('[U3-5] 面談メモの画面と操作は、エンジニア（本人も）とクライアント担当者には id の有無によらず 403、未ログインは /login へ送り、変えない', function () {
    $lead = interviewNoteLead();
    Engineer::factory()->for($lead)->create();
    $note = interviewNoteBy(interviewNoteUser(), $lead);
    $stored = storedInterviewNotes();
    $requests = [];
    foreach ([$lead->id, $lead->id + 1000] as $leadId) {
        $requests[] = fn () => get(route('agent.engineers.leads.interview-notes.create', $leadId));
        $requests[] = fn () => post(route('agent.engineers.leads.interview-notes.store', $leadId), ['content' => '本文']);
        foreach ([$note->id, $note->id + 1000] as $noteId) {
            $requests[] = fn () => get(route('agent.engineers.leads.interview-notes.erasure.show', [$leadId, $noteId]));
            $requests[] = fn () => delete(route('agent.engineers.leads.interview-notes.erasure.destroy', [$leadId, $noteId]));
        }
    }

    foreach ($requests as $send) {
        $send()->assertRedirect('/login');
    }
    foreach ([User::query()->where('role', UserRole::Engineer)->sole(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        foreach ($requests as $send) {
            $send()->assertForbidden();
        }
    }
    expect(storedInterviewNotes())->toBe($stored);

    // エージェントには、見込みか面談メモの id が無いものだけ 404
    actingAs(interviewNoteUser());
    foreach (array_slice($requests, 4) as $send) {
        $send()->assertNotFound();
    }
});

test('[U3-5] 見込みエンジニアの状態・面談・期日・面談メモ・添えられたファイルのルートは、どれも無効の担当者を止める判定（EnsureContactIsActive）の中にあり、無効の担当者をログイン画面へ戻す', function () {
    $names = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (preg_match('#^agent/engineer-leads/\{engineerLead\}/(state|interview|next-action|interview-notes|file)(/|$)#', $route->uri()) !== 1) {
            continue;
        }
        $names[] = $route->getName();
        expect($route->gatherMiddleware())->toContain(EnsureContactIsActive::class);

        $contact = ClientContact::factory()->deactivated()->for(User::factory()->clientContact())->createOne();
        actingAs($contact->user()->sole());
        call($route->methods()[0], route((string) $route->getName(), ['engineerLead' => 1, 'interviewNote' => 1]))->assertRedirect('/login');
    }
    expect($names)->toHaveCount(11);
});

test('[U3-5] Policy は、読む・書くをエージェントとオーナーに、本文を消すことを書いた人とオーナーに許し、ほかの操作はすべて拒否する', function (UserRole $role, int $record, int $eraseOwn, int $eraseOther) {
    $user = interviewNoteUser(role: $role);
    $lead = interviewNoteLead();
    $own = interviewNoteBy($user, $lead);
    $other = interviewNoteBy(interviewNoteUser('鈴木'), $lead);

    expect([
        PolicyProbe::status($user, 'viewAny', InterviewNote::class),
        PolicyProbe::status($user, 'create', InterviewNote::class),
        PolicyProbe::status($user, 'erase', $own),
        PolicyProbe::status($user, 'erase', $other),
    ])->toBe([$record, $record, $eraseOwn, $eraseOther]);
    foreach (['view', 'update', 'delete', 'restore', 'forceDelete'] as $ability) {
        expect(PolicyProbe::status($user, $ability, $own))->toBe(403);
    }
})->with([
    'オーナー' => [UserRole::Owner, 200, 200, 200],
    'エージェント' => [UserRole::Agent, 200, 200, 403],
    'エンジニア' => [UserRole::Engineer, 403, 403, 403],
    'クライアント担当者' => [UserRole::ClientContact, 403, 403, 403],
]);

test('[U3-5] Policy が拒否すると、エージェントでも、書く・消す・詳細を読むことが 403 になる', function (string $denied, Closure $send) {
    /** @var Closure(EngineerLead, InterviewNote): TestResponse<Response> $send */
    $lead = interviewNoteLead();
    actingAs($agent = interviewNoteUser());
    $note = interviewNoteBy($agent, $lead);
    $stored = storedInterviewNotes();
    Gate::before(function (User $user, string $ability, array $arguments) use ($denied): ?bool {
        $target = $arguments[0] ?? null;

        return $ability === $denied && ($target === InterviewNote::class || $target instanceof InterviewNote) ? false : null;
    });

    $send($lead, $note)->assertForbidden();
    expect(storedInterviewNotes())->toBe($stored);
})->with([
    '読む' => ['viewAny', fn (EngineerLead $lead) => get(route('agent.engineers.leads.show', $lead))],
    '書く画面' => ['create', fn (EngineerLead $lead) => get(route('agent.engineers.leads.interview-notes.create', $lead))],
    '書く' => ['create', fn (EngineerLead $lead) => post(route('agent.engineers.leads.interview-notes.store', $lead), ['content' => '本文'])],
    '消す画面' => ['erase', fn (EngineerLead $lead, InterviewNote $note) => get(interviewNoteErasure($note))],
    '消す' => ['erase', fn (EngineerLead $lead, InterviewNote $note) => delete(interviewNoteErasure($note))],
]);

test('[U3-5] ほかの見込みの面談メモは、この見込みの URL からは読めず、消せない', function (UserRole $role) {
    actingAs($user = interviewNoteUser(role: $role));
    $lead = interviewNoteLead();
    $note = interviewNoteBy($user, EngineerLead::factory()->createOne());
    $url = route('agent.engineers.leads.interview-notes.erasure.show', [$lead, $note]);

    get($url)->assertNotFound()->assertDontSee('設計の経験');
    delete($url)->assertNotFound();
    get(route('agent.engineers.leads.show', $lead))->assertDontSee('設計の経験');
    expect(storedInterviewNotes()[0]['content'])->toBe(NOTE_TEXT);
})->with([UserRole::Agent, UserRole::Owner]);

test('[U3-6] 正式登録された本人のプロフィールとホームに、状態・面談・期日・面談メモは出ず、見込みの詳細は 403', function () {
    $lead = interviewNoteLead();
    $lead->forceFill(['status' => 'ready_to_introduce', 'interview_candidates' => '候補は火曜', 'interview_scheduled_at' => '2027-03-14 10:00:00', 'next_action_on' => '2027-03-15'])->save();
    interviewNoteBy(interviewNoteUser(), $lead);
    $engineer = Engineer::factory()->for($lead)->createOne();
    actingAs(User::query()->findOrFail($engineer->user_id));

    foreach (['/engineer', '/engineer/profile'] as $page) {
        $html = (string) get($page)->assertOk()->getContent();
        foreach (['案件紹介可', 'ready_to_introduce', '候補は火曜', '2027-03-14', '2027-03-15', '3月14日', '3月15日', '設計の経験', '面談メモ'] as $secret) {
            expect($html)->not->toContain($secret);
        }
    }
    get(route('agent.engineers.leads.show', $lead))->assertForbidden()->assertDontSee('設計の経験');
});

test('[U3-7] 本文が空・空白だけ・長すぎるなら、理由が出て増えず、入力は残る', function (array $input, string $message) {
    /** @var array<string, mixed> $input */
    $lead = interviewNoteLead();
    actingAs(interviewNoteUser());
    $create = route('agent.engineers.leads.interview-notes.create', $lead);

    from($create)->post(route('agent.engineers.leads.interview-notes.store', $lead), $input)->assertRedirect($create)->assertSessionHasErrors(['content' => $message]);
    expect(storedInterviewNotes())->toBe([]);
    $content = $input['content'] ?? null;
    // assertSessionHasErrors の後では、JSON で持つセッションの誤りの文が次の画面に渡らないので、送り直してから開く
    from($create)->post(route('agent.engineers.leads.interview-notes.store', $lead), $input);
    $page = get($create)->assertSee($message);
    if (is_string($content) && trim($content, " \n　") !== '') {
        $page->assertSee($content);
    }
})->with([
    '欄が無い' => [[], '面談メモを入力してください。'],
    '空' => [['content' => ''], '面談メモを入力してください。'],
    '空白だけ' => [['content' => " \n　"], '面談メモを入力してください。'],
    '長すぎる' => [['content' => str_repeat('あ', 5001)], '面談メモは 5000 文字以内で入力してください。'],
    '文字でない' => [['content' => ['a']], '面談メモは文字で入力してください。'],
]);

test('[U3-7] 入力の誤りで戻る前に、別の見込みの書く画面を開いても、前の人の面談メモの入力と誤りは出ない', function () {
    [$lead, $other] = [interviewNoteLead(), EngineerLead::factory()->createOne()];
    actingAs(interviewNoteUser());

    post(route('agent.engineers.leads.interview-notes.store', $lead), ['content' => '前の人の話'.str_repeat('あ', 5000)]);
    get(route('agent.engineers.leads.interview-notes.create', $other))->assertOk()->assertDontSee('前の人の話')->assertDontSee('文字以内で入力してください');
});

test('[U3-7] 本文は、改行を1文字と数えて、上限ちょうどまで書ける', function () {
    $lead = interviewNoteLead();
    actingAs(interviewNoteUser());

    post(route('agent.engineers.leads.interview-notes.store', $lead), ['content' => str_repeat("\u{1F600}\r\n", 2499).'あい'])->assertSessionHasNoErrors();
    expect(storedInterviewNotes()[0]['content'])->toBe(str_repeat("\u{1F600}\n", 2499).'あい');
});

test('[U3-7] 書いた人・日時・見せる相手・見込みを送っても、サーバーが決めた値になる', function () {
    $lead = interviewNoteLead();
    $other = EngineerLead::factory()->createOne();
    actingAs($agent = interviewNoteUser());
    $suzuki = interviewNoteUser('鈴木');

    post(route('agent.engineers.leads.interview-notes.store', $lead), [
        'content' => NOTE_TEXT, 'author_user_id' => $suzuki->id, 'author' => $suzuki->id, 'logged_at' => '2020-01-01 00:00:00', 'audience' => 'engineer',
        'engineer_lead_id' => $other->id, 'erased_by_user_id' => $suzuki->id, 'erased_at' => '2020-01-01 00:00:00',
    ])->assertSessionHasNoErrors();
    expect(array_diff_key(storedInterviewNotes()[0], ['id' => 0]))->toBe([
        'engineer_lead_id' => $lead->id, 'author_user_id' => $agent->id, 'audience' => 'internal', 'content' => NOTE_TEXT,
        'logged_at' => '2027-01-08 10:00:00', 'erased_by_user_id' => null, 'erased_at' => null,
    ]);
});

test('面談メモは一括代入できず、配列と JSON に本文が出ない', function () {
    expect(fn () => (new InterviewNote)->fill(['content' => '本文']))->toThrow(MassAssignmentException::class);

    $note = interviewNoteBy(interviewNoteUser(), interviewNoteLead(), 'Naiyou')->refresh();
    expect($note->toArray())->toHaveKey('audience')
        ->and($note->toArray())->not->toHaveKey('content')
        ->and($note->toJson())->not->toContain('Naiyou');
});

test('[U3-8] 書く欄に、書かない情報の案内が結び付いて出る', function () {
    actingAs(interviewNoteUser());
    $create = route('agent.engineers.leads.interview-notes.create', interviewNoteLead());

    $describedBy = interviewNoteTexts($create, '//textarea[@name="content"]/@aria-describedby')[0];
    expect(interviewNoteTexts($create, "//*[@id='{$describedBy}']"))
        ->toBe(['5000文字まで。健康状態、信条、家族のことなど、紹介の判断に要らない情報は書かないでください。']);
});

test('[U3-8] タグと URL を含む本文が、詳細と確認の画面で文字として出て、リンクにならない', function () {
    $text = '<b>太字</b> https://example.com/profile';
    actingAs($agent = interviewNoteUser());
    $note = interviewNoteBy($agent, $lead = interviewNoteLead(), $text);

    expect(listedInterviewNotes($lead)[2])->toBe($text);
    foreach ([route('agent.engineers.leads.show', $lead), interviewNoteErasure($note)] as $page) {
        get($page)->assertSee($text)->assertDontSee('<b>', false);
        expect(interviewNoteTexts($page, '//a[contains(@href, "example.com")]'))->toBe([]);
    }
});

test('[U3-8] 面談メモは、どの状態でも、面談の記録が無くても、正式登録済みでも書ける', function (?string $status, bool $isRegistered) {
    $lead = interviewNoteLead();
    $lead->forceFill(['status' => $status])->save();
    if ($isRegistered) {
        Engineer::factory()->for($lead)->create();
    }
    actingAs(interviewNoteUser());

    get(route('agent.engineers.leads.interview-notes.create', $lead))->assertOk();
    post(route('agent.engineers.leads.interview-notes.store', $lead), ['content' => NOTE_TEXT])->assertSessionHasNoErrors();
    expect(listedInterviewNotes($lead))->toBe(['佐藤', '2027-01-08 10:00', NOTE_TEXT]);
})->with([null, ...array_column(EngineerLeadStatus::cases(), 'value')])->with(['未登録' => false, '正式登録済み' => true]);

test('[U3-9] 見せる相手は internal だけで、DB もほかの値を拒む', function (string $audience) {
    expect(array_column(InterviewNoteAudience::cases(), 'value'))->toBe(['internal']);
    $note = interviewNoteBy(interviewNoteUser(), interviewNoteLead());

    expect(fn () => DB::table('interview_notes')->where('id', $note->id)->update(['audience' => $audience]))
        ->toThrow(QueryException::class, 'interview_notes_audience_check');
})->with(['engineer', 'agent', 'Internal', 'internal ', '']);

test('[U3-10] 見込みを消す確認の画面に、本文を消したものも含めた面談メモの件数が出る。無ければ何も出ない', function () {
    $lead = interviewNoteLead();
    InterviewNote::factory()->createOne();
    actingAs(interviewNoteUser());
    $deletion = route('agent.engineers.leads.deletion.show', $lead);
    get($deletion)->assertOk()->assertDontSee('面談メモ');

    InterviewNote::factory()->for($lead)->createOne();
    InterviewNote::factory()->for($lead)->erased()->createOne();
    get($deletion)->assertOk()->assertSee('面談メモ2件も消えます。');
});

test('[U3-11] 確認の画面を開いた後に足された面談メモも、見込みと一緒に消える', function () {
    $lead = interviewNoteLead();
    actingAs($agent = interviewNoteUser());
    get(route('agent.engineers.leads.deletion.show', $lead))->assertOk();
    interviewNoteBy($agent, $lead);

    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertRedirect(route('agent.engineers.index'))->assertSessionHasNoErrors();
    expect(EngineerLead::query()->count())->toBe(0)
        ->and(storedInterviewNotes())->toBe([]);
});

test('[U3-11] 面談メモを消した直後に別の面談メモが入って見込みを消せなくても、500 にならず、理由が出て、面談メモは元のまま残る', function () {
    $lead = interviewNoteLead();
    actingAs($agent = interviewNoteUser());
    interviewNoteBy($agent, $lead);
    $stored = storedInterviewNotes();
    $isAdded = false;
    DB::listen(function (QueryExecuted $query) use (&$isAdded, $agent, $lead): void {
        if (! $isAdded && str_starts_with($query->sql, 'delete from `interview_notes`')) {
            $isAdded = true;
            interviewNoteBy($agent, $lead, '後から');
        }
    });

    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertRedirect(route('agent.engineers.leads.show', $lead))->assertSessionHasErrors('lead_deletion');
    expect($isAdded)->toBeTrue()
        ->and(storedInterviewNotes())->toBe($stored)
        ->and(EngineerLead::query()->count())->toBe(1);
});

test('[U3-11] 面談メモの外部キーは、見込み・書いた人・消した人のどれも、面談メモのある間は消させない', function () {
    $keys = [];
    foreach (Schema::getForeignKeys('interview_notes') as $key) {
        $keys[implode(',', $key['columns'])] = [$key['foreign_table'], in_array($key['on_delete'], ['restrict', 'no action'], true)];
    }
    ksort($keys);
    expect($keys)->toBe(['author_user_id' => ['users', true], 'engineer_lead_id' => ['engineer_leads', true], 'erased_by_user_id' => ['users', true]]);

    $note = InterviewNote::factory()->erased()->createOne();
    foreach (['users' => [$note->author_user_id, $note->erased_by_user_id], 'engineer_leads' => [$note->engineer_lead_id]] as $table => $ids) {
        foreach ($ids as $id) {
            expect(fn () => DB::table($table)->where('id', $id)->delete())->toThrow(QueryException::class);
        }
    }
});

test('[U3-12] 見込みを消したログに、一緒に消した面談メモの件数が入り、本文・氏名・メールアドレスは入らない', function (int $count) {
    $lead = interviewNoteLead();
    actingAs($agent = interviewNoteUser('Sato'));
    InterviewNote::factory()->count($count)->for($lead)->for($agent, 'author')->create(['content' => 'Naiyou']);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => delete(route('agent.engineers.leads.deletion.destroy', $lead)));
    $response->assertSessionHasNoErrors();
    expect($log)->toContain('見込みエンジニアを消した {"user_id":'.$agent->id.',"engineer_lead_id":'.$lead->id.',"interview_note_count":'.$count.',"interview_supplement_count":0}');
    foreach (['Naiyou', '山田', 'hanako', 'Sato', $agent->email] as $secret) {
        expect($log)->not->toContain($secret);
    }
})->with([0, 2]);

test('[U3-13] 保存の途中で DB の例外が起きると、書けたとは出ず、増えず、ログ・例外の文・トレース・元の例外・500 の画面のどれにも本文が無い', function () {
    $lead = interviewNoteLead();
    actingAs($agent = interviewNoteUser());
    // 本番と同じ、詳しい誤りを出さない画面で見る
    config(['app.debug' => false]);
    // 保存の問い合わせだけを、本文の入った QueryException で失敗させる
    InterviewNote::resolveConnection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_starts_with($query, 'insert into `interview_notes`')) {
            DB::insert(str_replace('`interview_notes`', '`missing_table`', $query), $bindings);
        }
    });

    // トレースの引数は先頭の15バイトまでなので、短い語にする
    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(route('agent.engineers.leads.interview-notes.store', $lead), ['content' => 'Naiyou']));
    $response->assertInternalServerError()->assertSessionMissing('notice');
    expect($log)->toContain('面談メモを保存できなかった（SQLSTATE: ')
        // トレースの引数が残る設定で見ていること（ほかの引数は出ている）
        ->toContain('Object(App\\Models\\EngineerLead)')
        ->and($log)->not->toContain('Naiyou')
        ->and((string) $response->getContent())->not->toContain('Naiyou')
        ->and(storedInterviewNotes())->toBe([]);

    try {
        (new WriteInterviewNote)->handle($agent, $lead, 'Naiyou');
        $thrown = null;
    } catch (InterviewNoteNotSavedException $exception) {
        $thrown = $exception;
    }
    expect($thrown)->toBeInstanceOf(InterviewNoteNotSavedException::class)
        ->and($thrown?->getPrevious())->toBeNull();
});

test('[U3-14] 消した見込みへの、状態・面談・期日・面談メモの画面と操作は 404', function () {
    $lead = interviewNoteLead();
    actingAs($agent = interviewNoteUser());
    $note = interviewNoteBy($agent, $lead);
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();

    foreach (['state', 'interview', 'next-action'] as $screen) {
        get(route("agent.engineers.leads.{$screen}.edit", $lead))->assertNotFound();
        put(route("agent.engineers.leads.{$screen}.update", $lead))->assertNotFound();
    }
    get(route('agent.engineers.leads.interview-notes.create', $lead))->assertNotFound();
    post(route('agent.engineers.leads.interview-notes.store', $lead), ['content' => '本文'])->assertNotFound();
    get(interviewNoteErasure($note))->assertNotFound();
    delete(interviewNoteErasure($note))->assertNotFound();
});

test('[U3-14] 送信の権限を確かめた後に見込みが消えていても、500 にならず 404', function () {
    $lead = interviewNoteLead();
    actingAs(interviewNoteUser());
    // ルートが見込みを読んだ直後に、別の人が消す
    $isDone = false;
    EngineerLead::retrieved(function (EngineerLead $read) use (&$isDone): void {
        if (! $isDone) {
            $isDone = true;
            DB::table('engineer_leads')->where('id', $read->id)->delete();
        }
    });

    post(route('agent.engineers.leads.interview-notes.store', $lead), ['content' => '本文'])->assertNotFound();
    expect($isDone)->toBeTrue()
        ->and(storedInterviewNotes())->toBe([]);
});

test('[U3-15] 面談メモが増えても、詳細・一覧・ダッシュボードの問い合わせの数は変わらない', function (Closure $url) {
    /** @var Closure(EngineerLead): string $url */
    $lead = interviewNoteLead();
    $agent = interviewNoteUser();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 10] as $added) {
        InterviewNote::factory()->count($added)->for($lead)->create();
        InterviewNote::factory()->count($added)->for($lead)->erased()->create();
        actingAs(User::query()->findOrFail($agent->id));
        $count = 0;
        get($url($lead))->assertOk();
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
})->with([
    '詳細' => fn (EngineerLead $lead): string => route('agent.engineers.leads.show', $lead),
    '一覧' => fn (EngineerLead $lead): string => '/agent/engineers',
    'ダッシュボード' => fn (EngineerLead $lead): string => '/agent',
]);

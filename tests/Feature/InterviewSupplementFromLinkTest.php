<?php

use App\Enums\EngineerLeadStatus;
use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PolicyProbe;
use Tests\Support\RegistrationForm;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 正式登録の前に、リンクから届いた面談の補足（ExecPlan 036。access-control-and-roles.md「6.18」、open-questions.md「2.23」）。
// テストの名前の先頭の [U1-n] は、受け入れ条件の [U1] の n 行目。ログインした本人が書く補足は InterviewSupplementTest、
// 前からある行と戻すマイグレーションは InterviewSupplementMigrationTest

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo'));
    // 補足を書くリンクを出す入口を、いつも同じ形で出す
    RegistrationForm::config();
});

const LINK_SUPPLEMENT_TEXT = 'チームの設計を2年まとめた経験を話せませんでした';
const LINK_SUPPLEMENT_ENTRY = '補足を書くリンクを出す画面へ進む';
const LINK_SUPPLEMENT_MARK = 'リンクから届いた文です。本人が書いたかは確かめていません。';

function linkSupplementLead(): EngineerLead
{
    return EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'status' => EngineerLeadStatus::OnHold]);
}

/**
 * 見込みから正式登録した花子
 */
function linkSupplementRegister(EngineerLead $lead): User
{
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    Engineer::factory()->for($user)->for($lead)->createOne();

    return $user;
}

/**
 * 詳細の、$heading の節の中の文字（段落・項目の名前と値。空白をまとめる。並び順）
 *
 * @return list<string>
 */
function linkSupplementSection(EngineerLead $lead, string $heading = '本人の補足'): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get("/agent/engineer-leads/{$lead->id}")->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main//section[h2='{$heading}']//*[self::p or self::dt or self::dd or self::div[not(*)]]") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * 応答の本文から、要求ごとに変わる値（送信の印）だけを除いたもの
 *
 * @param  TestResponse<Response>  $response
 */
function linkSupplementBody(TestResponse $response): string
{
    return (string) preg_replace('/(name="_token" value|name="csrf-token" content|data-csrf)="[^"]*"/', '$1=""', (string) $response->getContent());
}

function linkSupplementRows(): string
{
    return DB::table('interview_supplements')->orderBy('id')->get()->toJson();
}

test('[U1-1] 正常系の通し: 正式登録の前の見込みの詳細に、リンクから届いた補足が、日時・本文・確かめていない印つきで出る。「面談メモ」には出ず、状態を変えても変わらない', function (UserRole $role) {
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => LINK_SUPPLEMENT_TEXT, 'logged_at' => '2027-02-01 09:00:00']);
    $rows = linkSupplementRows();
    actingAs(User::factory()->createOne(['role' => $role]));

    expect(linkSupplementSection($lead))->toBe([LINK_SUPPLEMENT_ENTRY, LINK_SUPPLEMENT_MARK, '届いた日時', '2027-02-01 09:00', '本文', LINK_SUPPLEMENT_TEXT, '本文を消す画面へ進む'])
        ->and(linkSupplementSection($lead, '面談メモ'))->toBe(['面談メモを書く', '面談メモはまだありません。']);

    put("/agent/engineer-leads/{$lead->id}/state", ['opened_status' => 'on_hold', 'status' => 'follow_up'])->assertSessionHasNoErrors();
    expect($lead->refresh()->status)->toBe(EngineerLeadStatus::FollowUp)
        ->and(linkSupplementRows())->toBe($rows)
        ->and(linkSupplementSection($lead))->toContain(LINK_SUPPLEMENT_TEXT);
})->with([UserRole::Agent, UserRole::Owner]);

test('[U1-1] 本人とクライアント担当者は、詳細を開けず 403。未ログインは /login', function () {
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => LINK_SUPPLEMENT_TEXT]);
    $url = "/agent/engineer-leads/{$lead->id}";
    get($url)->assertRedirect('/login');

    foreach ([linkSupplementRegister($lead), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        get($url)->assertForbidden()->assertDontSee(LINK_SUPPLEMENT_TEXT);
    }
});

test('[U1-2] 補足の無い、正式登録の前の見込みの詳細にも見出しが出て、「まだありません」と出る。ほかの見込みの補足は出ない', function () {
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->fromLink()->createOne();
    actingAs(User::factory()->agent()->createOne());

    expect(linkSupplementSection($lead))->toBe(['本人の補足はまだありません。', LINK_SUPPLEMENT_ENTRY]);
});

test('[U1-3] 正式登録の後に花子が書くと、担当者の詳細に2通が新しい順に並び、印はリンクの分にだけ付く。プロフィールには、ログインして書いた1通だけが出る', function () {
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => 'リンクの文', 'logged_at' => '2027-02-01 09:00:00']);
    actingAs(linkSupplementRegister($lead));
    post('/engineer/profile/interview-supplements', ['content' => LINK_SUPPLEMENT_TEXT, 'source' => 'link'])->assertSessionHasNoErrors();
    get('/engineer/profile')->assertOk()->assertSee(LINK_SUPPLEMENT_TEXT)->assertDontSee('リンクの文')->assertDontSee('リンクから届いた');

    actingAs(User::factory()->agent()->createOne());
    expect(linkSupplementSection($lead))->toBe([
        '書いた日時', '2027-02-01 10:00', '本文', LINK_SUPPLEMENT_TEXT,
        LINK_SUPPLEMENT_MARK, '届いた日時', '2027-02-01 09:00', '本文', 'リンクの文',
    ]);
});

test('[U1-3] リンクから届いた補足が何通あっても、本文を消してあっても、プロフィールの応答は1字も変わらない', function (bool $hasOwn) {
    $lead = linkSupplementLead();
    $user = linkSupplementRegister($lead);
    if ($hasOwn) {
        InterviewSupplement::factory()->for($lead)->createOne(['content' => '自分の文']);
    }
    $read = function () use ($user): string {
        actingAs(User::query()->findOrFail($user->id));

        return linkSupplementBody(get('/engineer/profile')->assertOk());
    };
    // Livewire は、部品の読み込みの行を、テストの中の最初の応答にだけ足す。1回目は比べない
    $read();
    $usual = $read();

    foreach ([1, 10] as $count) {
        InterviewSupplement::factory()->count($count)->for($lead)->fromLink()->create();
        InterviewSupplement::factory()->for($lead)->fromLink()->erased()->create();
        expect($read() === $usual)->toBeTrue("{$count}通を足すと、プロフィールが変わる");
    }
})->with(['自分の補足がある' => [true], '自分の補足が無い' => [false]]);

test('[U1-3] メールアドレスが違う人の詳細では、書けない理由と、リンクから届いた文の両方が出る', function () {
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => LINK_SUPPLEMENT_TEXT]);
    Engineer::factory()->for($lead)->createOne();
    actingAs(User::factory()->agent()->createOne());

    expect(linkSupplementSection($lead))->toBe([
        '登録フォームのメールアドレスと、正式登録した人のメールアドレスが違うので、本人は補足を書けません。',
        LINK_SUPPLEMENT_MARK, '届いた日時', '2027-02-01 10:00', '本文', LINK_SUPPLEMENT_TEXT,
    ]);
});

test('[U1-3] 本文を消してあるリンクの文は、「本人が消した」とは出さない', function () {
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->erased()->createOne(['erased_by_user_id' => User::factory()->agent()->createOne(['name' => '田中'])->id]);
    actingAs(User::factory()->agent()->createOne());

    expect(linkSupplementSection($lead))->toBe([LINK_SUPPLEMENT_ENTRY, LINK_SUPPLEMENT_MARK, '田中が 2027-02-01 10:00 に消した']);
});

test('[U1-4] 花子が、リンクから届いた補足の番号で消す確認を開いても、消す操作を送っても、無い番号と1字も違わない 404 で、行は変わらない', function (bool $isErased) {
    $lead = linkSupplementLead();
    $factory = InterviewSupplement::factory()->for($lead)->fromLink();
    $supplement = ($isErased ? $factory->erased() : $factory)->createOne();
    $rows = linkSupplementRows();
    actingAs(linkSupplementRegister($lead));
    $url = fn (int $id): string => "/engineer/profile/interview-supplements/{$id}/erasure";
    // 本番と同じ、詳しい誤りを出さない応答で見る
    config(['app.debug' => false]);
    // Livewire の、最初の応答にだけ足される行を先に出す
    get($url($supplement->id + 1000));

    foreach ([get(...), delete(...), getJson(...), deleteJson(...)] as $send) {
        $link = $send($url($supplement->id));
        $missing = $send($url($supplement->id + 1000));
        $link->assertNotFound()->assertSessionMissing('errors')->assertSessionMissing('notice');
        $missing->assertNotFound();
        expect(linkSupplementBody($link))->toBe(linkSupplementBody($missing));
    }
    expect(linkSupplementRows())->toBe($rows);
})->with(['本文がある' => [false], 'もう消してある' => [true]]);

test('[U1-4] Policy: リンクから届いた文の本文は、本人には 404、ほかのエンジニアには 404、ほかのロールには 403', function () {
    $lead = linkSupplementLead();
    $supplement = InterviewSupplement::factory()->for($lead)->fromLink()->createOne();
    $own = InterviewSupplement::factory()->for($lead)->createOne();
    $hanako = linkSupplementRegister($lead);

    expect(PolicyProbe::status($hanako, 'erase', $supplement))->toBe(404)
        ->and(PolicyProbe::status($hanako, 'erase', $own))->toBe(200)
        ->and(PolicyProbe::status(User::factory()->engineer()->createOne(), 'erase', $supplement))->toBe(404);
    foreach ([User::factory()->agent(), User::factory()->owner(), User::factory()->clientContact()] as $factory) {
        expect(PolicyProbe::status($factory->createOne(), 'erase', $supplement))->toBe(403);
    }
});

test('[U1-5] どこから届いたかを入れない行と、空の行を DB が拒否する', function (array $source) {
    $lead = linkSupplementLead();

    expect(fn () => DB::table('interview_supplements')->insert(['engineer_lead_id' => $lead->id, 'content' => '文', 'logged_at' => now(), ...$source]))
        ->toThrow(QueryException::class, 'source');
    expect(DB::table('interview_supplements')->count())->toBe(0);
})->with(['入れない' => [[]], '空' => [['source' => null]]]);

test('[U1-5] どこから届いたかは、決めた2つの値のほかを DB が拒否する', function (string $value) {
    $lead = linkSupplementLead();

    expect(fn () => DB::table('interview_supplements')->insert(['engineer_lead_id' => $lead->id, 'content' => '文', 'logged_at' => now(), 'source' => $value]))
        ->toThrow(QueryException::class, 'interview_supplements_source_check');
})->with(['agent', 'Link', 'link ', '空文字' => '']);

test('[U1-6] 補足2通（1通は本文を消してある）と面談メモ1件のある見込みを消すと、確認に補足2件が出て、一緒に消える。ログには id と件数だけが入り、ほかの見込みの補足は減らない', function () {
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => 'Naiyou']);
    InterviewSupplement::factory()->for($lead)->fromLink()->erased()->createOne();
    actingAs($agent = User::factory()->agent()->createOne());
    InterviewNote::factory()->for($lead)->for($agent, 'author')->createOne(['content' => 'Memo']);
    $kept = InterviewSupplement::factory()->fromLink()->createOne();
    $url = "/agent/engineer-leads/{$lead->id}/deletion";
    get($url)->assertOk()->assertSee('面談メモ1件も消えます。')->assertSee('本人の補足2件も消えます。本文を消したものも含みます。')->assertDontSee('Naiyou');
    get("/agent/engineer-leads/{$kept->engineer_lead_id}/deletion")->assertOk()->assertSee('本人の補足1件も消えます。');

    $tables = [];
    DB::listen(function (QueryExecuted $query) use (&$tables): void {
        if (preg_match('/^delete from `(\w+)`/', $query->sql, $matches) === 1) {
            $tables[] = $matches[1];
        }
    });
    [$response, $log] = TraceLog::capture(fn (): TestResponse => delete($url));

    $response->assertRedirect('/agent/engineers')->assertSessionHasNoErrors();
    expect(trim($log))->toEndWith('見込みエンジニアを消した {"user_id":'.$agent->id.',"engineer_lead_id":'.$lead->id.',"interview_note_count":1,"interview_supplement_count":2}')
        ->and($log)->not->toContain('Naiyou')
        // 補足は、面談メモの後、メールの記録・添付・見込みの前
        ->and($tables)->toBe(['interview_notes', 'interview_supplements', 'interview_supplement_links', 'engineer_lead_mails', 'engineer_lead_files', 'engineer_leads'])
        ->and(InterviewSupplement::query()->sole()->id)->toBe($kept->id)
        ->and(InterviewNote::query()->count())->toBe(0)
        ->and(EngineerLead::query()->whereKey($lead->id)->exists())->toBeFalse();
});

test('[U1-6] 補足の無い見込みの削除の確認には、補足のことを出さない', function () {
    $lead = linkSupplementLead();
    actingAs(User::factory()->agent()->createOne());

    get("/agent/engineer-leads/{$lead->id}/deletion")->assertOk()->assertDontSee('本人の補足');
});

test('[U1-6] 消す途中で失敗すると、見込みも補足も面談メモも残る', function () {
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => 'Naiyou']);
    InterviewSupplement::factory()->for($lead)->fromLink()->erased()->createOne();
    InterviewNote::factory()->for($lead)->createOne();
    actingAs(User::factory()->agent()->createOne());
    $read = fn (): array => array_map(fn (string $table): string => DB::table($table)->orderBy('id')->get()->toJson(), ['engineer_leads', 'interview_supplements', 'interview_notes']);
    $before = $read();
    $remaining = null;
    // 全部を消した後の、消した記録のログだけを失敗させる
    Log::listen(function (MessageLogged $log) use (&$remaining): void {
        if ($log->message === '見込みエンジニアを消した') {
            $remaining = InterviewSupplement::query()->count();
            throw new RuntimeException('ログに書けない');
        }
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => delete("/agent/engineer-leads/{$lead->id}/deletion"));
    $response->assertInternalServerError();
    expect($remaining)->toBe(0)->and($read())->toBe($before)->and($log)->not->toContain('Naiyou');
});

test('[U1-7] <b> と URL を含むリンクからの本文は、文字のまま出て、リンクにならず、改行は残る', function () {
    $raw = "<b>太字</b> </p> https://evil.example/\n2行目";
    $lead = linkSupplementLead();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => $raw]);
    actingAs(User::factory()->agent()->createOne());

    get("/agent/engineer-leads/{$lead->id}")->assertOk()->assertSee('whitespace-pre-line">'.e($raw).'</dd>', false)
        ->assertDontSee('<b>', false)->assertDontSee('href="https://evil.example', false);
});

test('[U1-7] リンクから届いた補足が増えても、正式登録の前の見込みの詳細の問い合わせの数は変わらない', function () {
    $lead = linkSupplementLead();
    $agent = User::factory()->agent()->createOne();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 10] as $added) {
        InterviewSupplement::factory()->count($added)->for($lead)->fromLink()->create();
        InterviewSupplement::factory()->for($lead)->fromLink()->erased()->create();
        actingAs(User::query()->findOrFail($agent->id));
        $count = 0;
        get("/agent/engineer-leads/{$lead->id}")->assertOk();
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
});

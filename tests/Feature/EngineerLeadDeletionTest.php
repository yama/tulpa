<?php

use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\Invitation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\NarrowSelect;
use Tests\Support\RegistrationForm;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 見込みエンジニアの重複の候補と削除（ExecPlan 028 U4。access-control-and-roles.md「6.10」、open-questions.md「2.14」）。
// テストの名前の先頭の [U4-n] は、受け入れ条件の [U4] の n 行目。知らない外部キーに拒まれたときは EngineerLeadForeignKeyTest

uses(RefreshDatabase::class);

const LEAD_REGISTERED_REASON = 'この見込みエンジニアは正式登録済みなので、消せません。';
const LEAD_INVITED_REASON = 'この見込みエンジニアは招待中なので、消せません。エンジニアの一覧の「招待中」で招待を取り消すと、消せるようになります。';

/**
 * 本文の枠の中の、XPath に当たる要素の文字（空白をまとめる。並び順）
 *
 * @return list<string>
 */
function leadDeletionTexts(string $url, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * 一覧の見込みエンジニアの、氏名の列の文字（重複の候補の印を含む）
 *
 * @return list<string>
 */
function leadDeletionList(): array
{
    return leadDeletionTexts('/agent/engineers', '//section[h2="見込みエンジニア"]//tr/td[1]');
}

/**
 * 詳細の「重複の候補」の節の、見出しと説明より後の文と表の値
 *
 * @return list<string>
 */
function leadDuplicates(EngineerLead $lead): array
{
    return array_slice(leadDeletionTexts(route('agent.engineers.leads.show', $lead), '//section[h2="重複の候補"]//*[self::p or self::td]'), 1);
}

/**
 * 全部の表の行数
 *
 * @return array<string, int>
 */
function leadDeletionCounts(): array
{
    $counts = [];
    foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
        $counts[$table] = DB::table($table)->count();
    }

    return $counts;
}

function leadDeletionLogin(UserRole $role = UserRole::Agent): User
{
    $user = User::factory()->createOne(['role' => $role]);
    actingAs($user);

    return $user;
}

test('[U4-1] 同じメールアドレスの2件が重複の候補と出て、片方を確認の画面から消すと、一覧からも、もう片方の候補の表示も消える', function (UserRole $role) {
    $first = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'created_at' => '2027-01-05 10:00:00']);
    $second = EngineerLead::factory()->createOne(['name' => '山田 はなこ', 'email' => 'hanako@example.com', 'created_at' => '2027-01-06 11:00:00']);
    EngineerLead::factory()->createOne(['name' => '別の人', 'email' => 'other@example.com']);
    leadDeletionLogin($role);

    expect(leadDeletionList())->toBe(['山田 花子 重複の候補あり', '山田 はなこ 重複の候補あり', '別の人'])
        ->and(leadDuplicates($first))->toBe(['山田 はなこ', '2027-01-06 11:00', '未判断'])
        ->and(leadDeletionTexts(route('agent.engineers.leads.show', $first), '//section[h2="重複の候補"]//a/@href'))->toBe([route('agent.engineers.leads.show', $second)])
        ->and(leadDuplicates($second))->toBe(['山田 花子', '2027-01-05 10:00', '未判断']);

    $deletion = route('agent.engineers.leads.deletion.show', $second);
    expect(leadDeletionTexts(route('agent.engineers.leads.show', $second), '//section[h2="登録の削除"]//a/@href'))->toBe([$deletion])
        ->and(leadDeletionTexts($deletion, '//dd'))->toBe(['山田 はなこ', 'hanako@example.com', '2027-01-06 11:00'])
        ->and(EngineerLead::query()->count())->toBe(3);

    delete($deletion)->assertRedirect(route('agent.engineers.index'));
    get('/agent/engineers')->assertSee('見込みエンジニアを消しました。');
    expect(leadDeletionList())->toBe(['山田 花子', '別の人'])
        ->and(leadDeletionTexts(route('agent.engineers.leads.show', $first), '//h2'))->not->toContain('重複の候補');
})->with(['エージェント' => [UserRole::Agent], 'オーナー' => [UserRole::Owner]]);

test('[U4-2] 大文字違いのメールアドレスも候補になる', function () {
    $lead = EngineerLead::factory()->createOne(['name' => '小文字', 'email' => 'hanako@example.com']);
    EngineerLead::factory()->createOne(['name' => '大文字', 'email' => 'HANAKO@example.com']);
    leadDeletionLogin();

    expect(leadDeletionList())->toBe(['小文字 重複の候補あり', '大文字 重複の候補あり'])
        ->and(leadDuplicates($lead)[0])->toBe('大文字');
});

test('[U4-2] 正式登録済みのエンジニアと同じなら、そのエンジニアへのリンクが出る', function () {
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['email' => 'HANAKO@example.com']))->createOne();
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    leadDeletionLogin();

    expect(leadDeletionList())->toBe(['山田 花子 重複の候補あり'])
        ->and(leadDuplicates($lead))->toBe(['正式登録済みのエンジニアと同じメールアドレスです。そのエンジニアの詳細を見る'])
        ->and(leadDeletionTexts(route('agent.engineers.leads.show', $lead), '//section[h2="重複の候補"]//a/@href'))->toBe([route('agent.engineers.show', $engineer)]);
});

test('[U4-2] ほかのロールの User と同じなら、登録済みのアカウントと同じことだけが出る', function (Closure $create) {
    $create();
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    leadDeletionLogin();

    $url = route('agent.engineers.leads.show', $lead);
    expect(leadDeletionList())->toBe(['山田 花子 重複の候補あり'])
        ->and(leadDuplicates($lead))->toBe(['登録済みのアカウントと同じメールアドレスです。'])
        ->and(leadDeletionTexts($url, '//section[h2="重複の候補"]//a'))->toBe([]);
})->with([
    'オーナー' => [fn () => User::factory()->owner()->createOne(['name' => 'アカウントの人', 'email' => 'hanako@example.com'])],
    'エージェント' => [fn () => User::factory()->agent()->createOne(['name' => 'アカウントの人', 'email' => 'hanako@example.com'])],
    'クライアント担当者' => [fn () => User::factory()->clientContact()->createOne(['name' => 'アカウントの人', 'email' => 'hanako@example.com'])],
    'Engineer を持つクライアント担当者' => [fn () => User::factory()->clientContact()->has(Engineer::factory())->createOne(['name' => 'アカウントの人', 'email' => 'hanako@example.com'])],
]);

test('[U4-2] その見込みから正式登録された本人は候補にしない。ほかに同じメールアドレスの見込みがあれば、それぞれに候補が出る', function () {
    $lead = EngineerLead::factory()->createOne(['name' => '登録済みの見込み', 'email' => 'hanako@example.com', 'created_at' => '2027-01-05 10:00:00']);
    Engineer::factory()->for($lead)->for(User::factory()->engineerRoleOnly()->state(['email' => 'hanako@example.com']))->createOne();
    leadDeletionLogin();
    expect(leadDeletionTexts(route('agent.engineers.leads.show', $lead), '//h2'))->not->toContain('重複の候補');

    $again = EngineerLead::factory()->createOne(['name' => 'もう一度', 'email' => 'hanako@example.com', 'created_at' => '2027-01-06 10:00:00']);
    expect(leadDuplicates($lead))->toBe(['もう一度', '2027-01-06 10:00', '未判断'])
        ->and(leadDuplicates($again))->toBe(['登録済みの見込み', '2027-01-05 10:00', '未判断', '正式登録済みのエンジニアと同じメールアドレスです。そのエンジニアの詳細を見る']);
});

test('[U4-2] 一覧と詳細は、見込みが増えても問い合わせの数が変わらず、全列で読まない', function (bool $isList) {
    $agent = leadDeletionLogin();
    $lead = EngineerLead::factory()->createOne(['email' => 'same@example.com']);
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 10] as $added) {
        EngineerLead::factory()->count($added)->create(['email' => 'same@example.com']);
        EngineerLead::factory()->count($added)->create();
        actingAs(User::query()->findOrFail($agent->id));
        $count = 0;
        NarrowSelect::assertNarrow(fn () => get($isList ? '/agent/engineers' : route('agent.engineers.leads.show', $lead))->assertOk(), ['users']);
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
})->with(['一覧' => [true], '詳細' => [false]]);

test('[U4-3] 削除の画面と操作は、エンジニア（本人も）とクライアント担当者には id の有無によらず 403、未ログインは /login へ送り、消さない', function () {
    // 消せる見込みと、正式登録済みで消せない見込みの両方
    $free = EngineerLead::factory()->createOne();
    $registered = EngineerLead::factory()->createOne();
    Engineer::factory()->for($registered)->create();
    $urls = array_map(fn (int $id): string => route('agent.engineers.leads.deletion.show', $id), [$free->id, $registered->id, $registered->id + 1000]);

    foreach ($urls as $url) {
        get($url)->assertRedirect('/login');
        delete($url)->assertRedirect('/login');
    }
    foreach ([User::query()->where('role', UserRole::Engineer)->sole(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        foreach ($urls as $url) {
            get($url)->assertForbidden();
            delete($url)->assertForbidden();
        }
    }
    expect(EngineerLead::query()->count())->toBe(2);
});

test('[U4-3] Policy の delete が拒否すると、エージェントでも、消せるかによらず確認の画面と操作は 403', function (bool $isRegistered) {
    $lead = EngineerLead::factory()->createOne();
    if ($isRegistered) {
        Engineer::factory()->for($lead)->create();
    }
    leadDeletionLogin();
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'delete' && ($arguments[0] ?? null) instanceof EngineerLead ? false : null);

    get(route('agent.engineers.leads.deletion.show', $lead))->assertForbidden();
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertForbidden();
    expect(EngineerLead::query()->count())->toBe(1);
})->with(['消せる' => [false], '正式登録済み' => [true]]);

test('[U4-4] 正式登録済みか招待中の見込みには、消す操作の代わりに理由が出て、直接送っても消えず、理由が出る', function (Closure $refer, string $reason) {
    $lead = EngineerLead::factory()->createOne();
    $refer($lead);
    leadDeletionLogin();
    $before = leadDeletionCounts();
    $url = route('agent.engineers.leads.show', $lead);
    $deletion = route('agent.engineers.leads.deletion.show', $lead);

    expect(leadDeletionTexts($url, '//section[h2="登録の削除"]/p'))->toBe([$reason])
        ->and(leadDeletionTexts($url, "//a[@href='{$deletion}']"))->toBe([]);
    get($deletion)->assertRedirect($url);
    delete($deletion)->assertRedirect($url);
    expect(leadDeletionTexts($url, '//*[@id="error-lead_deletion"]'))->toBe([$reason])
        ->and(leadDeletionCounts())->toBe($before);
})->with([
    '正式登録済み' => [fn (EngineerLead $lead) => Engineer::factory()->for($lead)->create(), LEAD_REGISTERED_REASON],
    '招待中' => [fn (EngineerLead $lead) => Invitation::factory()->createOne(['engineer_lead_id' => $lead->id]), LEAD_INVITED_REASON],
]);

test('[U4-4] 招待を取り消すと、消せるようになる', function () {
    $lead = EngineerLead::factory()->createOne();
    $invitation = Invitation::factory()->createOne(['engineer_lead_id' => $lead->id]);
    leadDeletionLogin();

    delete(route('agent.engineers.invitations.destroy', $invitation->uuid))->assertSessionHasNoErrors();
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();
    expect(EngineerLead::query()->count())->toBe(0);
});

test('[U4-4] 消せると確かめた後に、正式登録か招待が割り込んでも、消えず、理由が出る', function (string $table, Closure $refer, string $reason) {
    $lead = EngineerLead::factory()->createOne();
    leadDeletionLogin();
    // 削除の操作（行のロックの後）の、最後の確かめの直後に割り込む
    [$isLocked, $isDone] = [false, false];
    DB::listen(function (QueryExecuted $query) use (&$isLocked, &$isDone, $table, $refer, $lead): void {
        $isLocked = $isLocked || str_ends_with($query->sql, 'for update');
        if ($isLocked && ! $isDone && str_contains($query->sql, "from `{$table}`")) {
            $isDone = true;
            $refer($lead);
        }
    });

    delete(route('agent.engineers.leads.deletion.destroy', $lead))
        ->assertRedirect(route('agent.engineers.leads.show', $lead))
        ->assertSessionHasErrors(['lead_deletion' => $reason]);
    expect($isDone)->toBeTrue()
        ->and(EngineerLead::query()->count())->toBe(1);
})->with([
    // 招待中かを先に、正式登録済みかを後に読む。どちらも、読んだ後に割り込む
    '正式登録' => ['engineers', fn (EngineerLead $lead) => Engineer::factory()->for($lead)->create(), LEAD_REGISTERED_REASON],
    '招待' => ['invitations', fn (EngineerLead $lead) => Invitation::factory()->createOne(['engineer_lead_id' => $lead->id]), LEAD_INVITED_REASON],
]);

test('[U4-4][029 U3-10][031 U1][033 U1-13][036 U1] 消すのは見込みの1行と、その見込みの面談メモ・補足・補足のリンク・メールの記録・添えられたファイルの行だけで、ほかの表の行と、ほかの見込みの面談メモ・補足・記録・ファイルの行は減らない', function () {
    $agent = leadDeletionLogin();
    Engineer::factory()->for(EngineerLead::factory())->create();
    Invitation::factory()->createOne(['engineer_lead_id' => EngineerLead::factory()->createOne()->id]);
    $lead = EngineerLead::factory()->createOne(['assigned_agent_id' => $agent->id]);
    // 1件は本文を消してある。どちらも、消す人とは別の人が書いた
    InterviewNote::factory()->for($lead)->createOne();
    InterviewNote::factory()->for($lead)->erased()->createOne();
    $kept = InterviewNote::factory()->createOne();
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne();
    InterviewSupplement::factory()->for($lead)->fromLink()->erased()->createOne();
    InterviewSupplementLink::factory()->for($lead)->createOne();
    $keptLink = InterviewSupplementLink::factory()->createOne(['engineer_lead_id' => $kept->engineer_lead_id]);
    $keptSupplement = InterviewSupplement::factory()->fromLink()->createOne(['engineer_lead_id' => $kept->engineer_lead_id]);
    Storage::fake(EngineerLeadFile::DISK);
    EngineerLeadFiles::attach($lead);
    $keptFile = EngineerLeadFiles::attach(EngineerLead::query()->findOrFail($kept->engineer_lead_id));
    EngineerLeadMail::factory()->for($lead)->count(2)->create();
    $keptMail = EngineerLeadMail::factory()->createOne(['engineer_lead_id' => $kept->engineer_lead_id]);
    $before = leadDeletionCounts();

    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();
    expect(leadDeletionCounts())->toBe([...$before, 'engineer_leads' => 3, 'interview_notes' => 1, 'interview_supplements' => 1, 'interview_supplement_links' => 1, 'engineer_lead_files' => 1, 'engineer_lead_mails' => 1])
        ->and(InterviewSupplement::query()->sole()->id)->toBe($keptSupplement->id)
        ->and(InterviewSupplementLink::query()->sole()->id)->toBe($keptLink->id)
        ->and(EngineerLeadMail::query()->sole()->id)->toBe($keptMail->id)
        ->and(EngineerLeadFile::query()->sole()->id)->toBe($keptFile->id)
        ->and(InterviewNote::query()->sole()->id)->toBe($kept->id);
});

test('[U4-6] 消した見込みの詳細・割り当て・初回連絡の記録と取り消し・招待・2回目の削除は 404 になる', function () {
    $lead = EngineerLead::factory()->createOne();
    $agent = leadDeletionLogin();
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertRedirect();

    $contact = route('agent.engineers.leads.first-contact.edit', $lead);
    get(route('agent.engineers.leads.show', $lead))->assertNotFound();
    put(route('agent.engineers.leads.assignee.update', $lead), ['assigned_agent_id' => $agent->id])->assertNotFound();
    get($contact)->assertNotFound();
    put($contact, ['opened_contact' => 'none', 'contacted_at' => '2026-01-05T15:30', 'method' => 'email'])->assertNotFound();
    delete($contact, ['opened_contact' => 'none'])->assertNotFound();
    get(route('agent.engineers.leads.invitations.create', $lead))->assertNotFound();
    get(route('agent.engineers.leads.deletion.show', $lead))->assertNotFound();
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertNotFound();
});

test('[U4-6] 画面の見込みを読んだ後、ロックの前にほかの人が消していても 404 で、ログに残さない', function () {
    $lead = EngineerLead::factory()->createOne();
    leadDeletionLogin();
    Gate::after(function (User $user, string $ability) use ($lead): void {
        if ($ability === 'delete') {
            DB::table('engineer_leads')->where('id', $lead->id)->delete();
        }
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => delete(route('agent.engineers.leads.deletion.destroy', $lead)));
    $response->assertNotFound();
    expect($log)->not->toContain('見込みエンジニアを消した');
});

test('[U4-6] 消した人の id・見込みの id・日時がログに残り、氏名とメールアドレスは入らない。消せなければ残らない', function () {
    travelTo(CarbonImmutable::parse('2027-01-05 16:00:30'));
    $lead = EngineerLead::factory()->createOne(['id' => 7654321, 'name' => '山田 花子', 'email' => 'hanako@example.com']);
    $agent = leadDeletionLogin();
    $deletion = route('agent.engineers.leads.deletion.destroy', $lead);

    $engineer = Engineer::factory()->for($lead)->createOne();
    [, $refused] = TraceLog::capture(fn (): TestResponse => delete($deletion));
    expect(trim($refused))->toBe('');

    $engineer->delete();
    [$response, $log] = TraceLog::capture(fn (): TestResponse => delete($deletion));
    $response->assertSessionHasNoErrors();
    // 本番で LOG_LEVEL を warning に上げていても残る重さにする
    expect($log)->toMatch('/^\[\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}.*\] \w+\.WARNING: 見込みエンジニアを消した/')
        ->and($log)->toContain('"user_id":'.$agent->id, '"engineer_lead_id":7654321')
        ->and($log)->not->toContain('山田')
        ->and($log)->not->toContain('hanako');
});

test('[U4-7] 直近の24時間の登録が50件のとき、1件消すと、また1件だけ登録できる', function () {
    RegistrationForm::config();
    $leads = EngineerLead::factory()->count(50)->create();
    $agent = User::factory()->agent()->createOne();
    $send = fn (): TestResponse => post('/engineer-registration', RegistrationForm::input());

    $send();
    expect(EngineerLead::query()->count())->toBe(50);

    actingAs($agent);
    delete(route('agent.engineers.leads.deletion.destroy', $leads->firstOrFail()))->assertSessionHasNoErrors();
    expect(EngineerLead::query()->count())->toBe(49);
    auth()->logout();

    $send()->assertSessionHasNoErrors();
    expect(EngineerLead::query()->count())->toBe(50)
        ->and(EngineerLead::query()->where('email', 'hanako@example.com')->count())->toBe(1);
    $send();
    expect(EngineerLead::query()->count())->toBe(50);
});

test('見込みからの招待で、確かめた後に見込みが消されていたら 404 で、氏名とメールアドレスをログに残さない', function () {
    $lead = EngineerLead::factory()->createOne(['name' => 'Hanako Yamada', 'email' => 'hanako@example.com']);
    leadDeletionLogin();
    $url = route('agent.engineers.leads.invitations.create', $lead);
    $key = leadDeletionTexts($url, '//input[@name="form_key"]/@value')[0] ?? '';
    $isDone = false;
    DB::listen(function (QueryExecuted $query) use (&$isDone, $lead): void {
        // 招待を作る直前の確かめ（メールアドレスの User の有無）の後
        if (! $isDone && str_contains($query->sql, 'from `users` where `email`')) {
            $isDone = true;
            DB::table('engineer_leads')->where('id', $lead->id)->delete();
        }
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post($url, ['form_key' => $key, 'name' => 'Hanako Yamada', 'email' => 'hanako@example.com']));
    $response->assertNotFound();
    expect($isDone)->toBeTrue()
        ->and(Invitation::query()->count())->toBe(0)
        ->and($log)->not->toContain('Hanako')
        ->and($log)->not->toContain('hanako');
});

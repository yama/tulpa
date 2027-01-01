<?php

use App\Actions\SaveFirstContact;
use App\Enums\FirstContactMethod;
use App\Enums\UserRole;
use App\Exceptions\FirstContactChangedException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\DemoQuery;
use Tests\Support\NarrowSelect;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// ダッシュボードの初回連絡が未実施の登録者・受付の上限と、見込みの詳細での担当者の割り当て・初回連絡の記録（ExecPlan 028 U3。
// access-control-and-roles.md「6.10」、open-questions.md「2.14」）。テストの名前の先頭の [U3-n] は、受け入れ条件の [U3] の n 行目

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-01-05 16:00:30')));

const LEAD_CONTACT_INPUT = ['opened_contact' => 'none', 'contacted_at' => '2027-01-05T15:30', 'method' => 'email'];

/**
 * 本文の枠の中の、XPath に当たる要素の文字（空白をまとめる。並び順）
 *
 * @return list<string>
 */
function leadContactTexts(string $url, string $path): array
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
 * ダッシュボードの「初回連絡が未実施の登録者」の表の値（並び順）
 *
 * @return list<string>
 */
function leadContactDashboard(): array
{
    return leadContactTexts('/agent', '//section[h2="初回連絡が未実施の登録者"]//td');
}

/**
 * 保存されている担当者・初回連絡の日時・手段
 *
 * @return array{?int, ?string, ?string}
 */
function leadContactState(EngineerLead $lead): array
{
    $fresh = EngineerLead::query()->findOrFail($lead->id);

    return [$fresh->assigned_agent_id, $fresh->first_contacted_at?->format('Y-m-d H:i:s'), $fresh->first_contact_method?->value];
}

function leadContactUser(UserRole $role): User
{
    return User::factory()->createOne(['role' => $role]);
}

dataset('記録する人', ['エージェント' => [UserRole::Agent], 'オーナー' => [UserRole::Owner]]);

test('[U3-1] 登録に気づき、自分を担当者にして、メールで連絡したと記録すると、詳細に出て、ダッシュボードから消える', function (UserRole $role) {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'created_at' => '2027-01-05 10:00:00']);
    $agent = leadContactUser($role);
    actingAs($agent);
    $url = route('agent.engineers.leads.show', $lead);

    expect(leadContactDashboard())->toBe(['山田 花子', '2027-01-05 10:00', '未定'])
        ->and(leadContactTexts('/agent', '//td//a/@href'))->toBe([$url])
        ->and(leadContactTexts($url, '//section[h2="初回連絡"]//dd'))->toBe(['未実施']);

    put(route('agent.engineers.leads.assignee.update', $lead), ['assigned_agent_id' => (string) $agent->id])->assertRedirect($url);
    expect(leadContactTexts($url, '//option[@selected]'))->toBe([$agent->name])
        ->and(leadContactDashboard())->toBe(['山田 花子', '2027-01-05 10:00', $agent->name]);

    $edit = route('agent.engineers.leads.first-contact.edit', $lead);
    expect(leadContactTexts($edit, '//input[@name="opened_contact"]/@value'))->toBe(['none']);
    put(route('agent.engineers.leads.first-contact.update', $lead), LEAD_CONTACT_INPUT)->assertRedirect($url)->assertSessionHasNoErrors();
    expect(leadContactTexts($url, '//section[h2="初回連絡"]//dd'))->toBe(['2027-01-05 15:30', 'メール'])
        ->and(leadContactState($lead))->toBe([$agent->id, '2027-01-05 15:30:00', 'email'])
        ->and(leadContactTexts('/agent', '/*'))->toBe(['ダッシュボード', '今日は対応不要です']);
})->with('記録する人');

test('[U3-2] 割り当てと初回連絡の画面と操作は、エンジニアとクライアント担当者には 403、未ログインは /login へ送り、何も変えない', function () {
    $lead = EngineerLead::factory()->createOne();
    Engineer::factory()->for($lead)->create();
    $agent = leadContactUser(UserRole::Agent);
    $contact = route('agent.engineers.leads.first-contact.edit', $lead);
    $missing = route('agent.engineers.leads.first-contact.edit', $lead->id + 1000);
    $requests = [
        fn () => put(route('agent.engineers.leads.assignee.update', $lead), ['assigned_agent_id' => $agent->id]),
        fn () => get($contact),
        fn () => put($contact, LEAD_CONTACT_INPUT),
        fn () => delete($contact, ['opened_contact' => 'none']),
        // 無い見込みでも同じ応答にする（id の有無を漏らさない）
        fn () => put(route('agent.engineers.leads.assignee.update', $lead->id + 1000), ['assigned_agent_id' => $agent->id]),
        fn () => get($missing),
        fn () => put($missing, LEAD_CONTACT_INPUT),
        fn () => delete($missing, ['opened_contact' => 'none']),
    ];

    foreach ($requests as $request) {
        $request()->assertRedirect('/login');
    }
    // 見込みの本人も含む
    foreach ([User::query()->where('role', UserRole::Engineer)->sole(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        foreach ($requests as $request) {
            $request()->assertForbidden();
        }
    }
    expect(leadContactState($lead))->toBe([null, null, null]);
});

test('[U3-2] エージェントでも、Policy の update が拒否すると割り当てと初回連絡の画面・操作は 403、一覧の権限が無ければダッシュボードも 403', function () {
    $lead = EngineerLead::factory()->createOne();
    $agent = leadContactUser(UserRole::Agent);
    actingAs($agent);
    $denied = 'update';
    Gate::before(function (User $user, string $ability, array $arguments) use (&$denied): ?bool {
        $target = $arguments[0] ?? null;

        return $ability === $denied && ($target instanceof EngineerLead || $target === EngineerLead::class) ? false : null;
    });
    $contact = route('agent.engineers.leads.first-contact.edit', $lead);

    get('/agent')->assertOk();
    put(route('agent.engineers.leads.assignee.update', $lead), ['assigned_agent_id' => $agent->id])->assertForbidden();
    get($contact)->assertForbidden();
    put($contact, LEAD_CONTACT_INPUT)->assertForbidden();
    delete($contact, ['opened_contact' => 'none'])->assertForbidden();
    expect(leadContactState($lead))->toBe([null, null, null]);

    $denied = 'viewAny';
    get('/agent')->assertForbidden();
});

test('[U3-3] ダッシュボードは登録の古い順に20人まで出し、21人いれば全員の数と一覧へのリンクを出す。正式登録済みと初回連絡の済んだ人は数えず、出さない', function () {
    // id の順と登録の順を逆にする
    foreach (range(1, 21) as $day) {
        EngineerLead::factory()->createOne(['name' => "見込み{$day}", 'created_at' => CarbonImmutable::parse('2026-12-31')->subDays($day)]);
    }
    Engineer::factory()->for(EngineerLead::factory()->createOne(['name' => '正式登録済みの人', 'created_at' => '2026-01-01']))->create();
    EngineerLead::factory()->createOne(['name' => '連絡済みの人', 'created_at' => '2026-01-01', 'first_contacted_at' => '2026-01-02', 'first_contact_method' => 'phone']);
    actingAs(leadContactUser(UserRole::Agent));

    $section = '//section[h2="初回連絡が未実施の登録者"]';
    expect(leadContactTexts('/agent', "{$section}//tr/td[1]"))->toBe(array_map(fn (int $day): string => "見込み{$day}", range(21, 2)))
        ->and(leadContactTexts('/agent', "{$section}/p"))->toBe(['全部で21人です。登録の古い順に20人を出しています。エンジニアの一覧を見る'])
        ->and(leadContactTexts('/agent', "{$section}/p/a/@href"))->toBe([route('agent.engineers.index')]);

    EngineerLead::query()->where('name', '見込み21')->sole()->forceFill(['first_contacted_at' => now(), 'first_contact_method' => 'phone'])->save();
    expect(leadContactTexts('/agent', "{$section}//tr/td[1]"))->toHaveCount(20)
        ->and(leadContactTexts('/agent', "{$section}/p"))->toBe(['全部で20人です。エンジニアの一覧を見る']);
});

test('[U3-3] 確認待ちの稼働報告があれば、初回連絡が未実施の登録者と両方が出る', function () {
    WorkReport::factory()->createOne();
    EngineerLead::factory()->createOne();
    actingAs(leadContactUser(UserRole::Agent));

    expect(leadContactTexts('/agent', '//h2'))->toBe(['確認待ちの稼働報告', '初回連絡が未実施の登録者'])
        ->and(leadContactTexts('/agent', '//*[contains(., "今日は対応不要です")]'))->toBe([]);
});

test('[U3-3] 確認待ちの稼働報告か、初回連絡が未実施の登録者の片方だけがあるときも、「今日は対応不要です」は出ない', function (Closure $prepare, string $heading) {
    $prepare();
    actingAs(leadContactUser(UserRole::Agent));

    expect(leadContactTexts('/agent', '//h2'))->toBe([$heading])
        ->and(leadContactTexts('/agent', '//*[contains(., "今日は対応不要です")]'))->toBe([]);
})->with([
    '稼働報告だけ' => [fn () => WorkReport::factory()->createOne(), '確認待ちの稼働報告'],
    '登録者だけ' => [fn () => EngineerLead::factory()->createOne(), '初回連絡が未実施の登録者'],
]);

test('[U3-3] 招待中の人は、一覧にも人数にも出ない。招待が期限切れか取り消しになると、初回連絡が未実施ならまた出る', function () {
    EngineerLead::factory()->createOne(['name' => '招待していない人', 'created_at' => '2027-01-01']);
    $invited = [];
    foreach (['招待した人', '招待して連絡した人'] as $name) {
        $lead = EngineerLead::factory()->createOne(['name' => $name, 'created_at' => '2027-01-02']);
        $invited[] = Invitation::factory()->createOne(['engineer_lead_id' => $lead->id, 'expires_at' => '2027-01-12 16:00:30']);
    }
    EngineerLead::query()->where('name', '招待して連絡した人')->sole()->forceFill(['first_contacted_at' => now(), 'first_contact_method' => 'phone'])->save();
    actingAs(leadContactUser(UserRole::Agent));
    $section = '//section[h2="初回連絡が未実施の登録者"]';
    $names = fn (): array => leadContactTexts('/agent', "{$section}/p | {$section}//tr/td[1]");
    $without = ['全部で1人です。エンジニアの一覧を見る', '招待していない人'];
    $with = ['全部で2人です。エンジニアの一覧を見る', '招待していない人', '招待した人'];

    // 期限の時刻ちょうどから期限切れ（Invitation::isExpired() と同じ境目）
    travelTo(CarbonImmutable::parse('2027-01-12 16:00:29'));
    expect($names())->toBe($without)->and($invited[0]->isExpired())->toBeFalse();
    travelTo(CarbonImmutable::parse('2027-01-12 16:00:30'));
    expect($names())->toBe($with)->and($invited[0]->isExpired())->toBeTrue();

    // 再発行で招待中に戻ると消え、取り消すとまた出る
    $invited[0]->forceFill(['expires_at' => '2027-01-19 16:00:30'])->save();
    expect($names())->toBe($without);
    foreach ($invited as $invitation) {
        $invitation->delete();
    }
    expect($names())->toBe($with);
});

test('[U3-3] ダッシュボードは、登録者が増えても問い合わせの数が変わらず、全列で読まない', function () {
    RegistrationForm::config();
    $agent = leadContactUser(UserRole::Agent);
    $counts = [];
    $count = 0;
    DB::listen(function (QueryExecuted $query) use (&$count): void {
        // 受付の上限に達すると、それを出す前にデモ中かを1回見る（ExecPlan 040 U2）。登録者の数だけ増えるものではないので除く
        $count += DemoQuery::matches($query->sql) ? 0 : 1;
    });
    foreach ([1, 24] as $added) {
        EngineerLead::factory()->count($added)->create(['assigned_agent_id' => fn () => leadContactUser(UserRole::Agent)->id]);
        foreach (EngineerLead::factory()->count($added)->create() as $invited) {
            Invitation::factory()->createOne(['engineer_lead_id' => $invited->id]);
        }
        actingAs(User::query()->findOrFail($agent->id));
        $count = 0;
        NarrowSelect::assertNarrow(fn () => get('/agent')->assertOk(), ['users', 'engineer_leads']);
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
});

test('[U3-4] 直近の24時間の登録が上限に達し、フォームを開けているときだけ、受付が止まっていることが出る', function (int $recent, bool $isEnabled, bool $isShown) {
    RegistrationForm::config(['enabled' => $isEnabled]);
    // 初回連絡は済ませておき、受付のほかに対応が無い形にする。ちょうど24時間前の登録は数えない
    $contacted = ['first_contacted_at' => now(), 'first_contact_method' => 'phone'];
    EngineerLead::factory()->count($recent)->create([...$contacted, 'created_at' => now()->subDay()->addSecond()]);
    EngineerLead::factory()->count(3)->create([...$contacted, 'created_at' => now()->subDay()]);
    actingAs(leadContactUser(UserRole::Agent));

    expect(leadContactTexts('/agent', '/*'))->toBe($isShown
        ? ['ダッシュボード', '登録フォームの受付 受付が止まっています。直近の24時間の登録が、上限の50件に達しました。50件より少なくなると、また受け付けます。']
        : ['ダッシュボード', '今日は対応不要です']);
})->with([
    '50件で開けている' => [50, true, true],
    '49件で開けている' => [49, true, false],
    '50件で閉じている' => [50, false, false],
]);

test('[U3-5] 担当者の選択肢はエージェントとオーナーだけ。担当者は変えられ、外せる', function () {
    $owner = User::factory()->owner()->createOne(['name' => 'オーナーの人']);
    $agent = User::factory()->agent()->createOne(['name' => 'エージェントの人']);
    User::factory()->engineer()->createOne();
    User::factory()->clientContact()->createOne();
    $lead = EngineerLead::factory()->createOne();
    actingAs($agent);
    $url = route('agent.engineers.leads.show', $lead);
    expect(leadContactTexts($url, '//select[@name="assigned_agent_id"]/option'))->toBe(['未定', 'オーナーの人', 'エージェントの人']);

    foreach ([$owner->id, $agent->id, ''] as $value) {
        put(route('agent.engineers.leads.assignee.update', $lead), ['assigned_agent_id' => $value])->assertRedirect($url)->assertSessionHasNoErrors();
        expect(leadContactState($lead)[0])->toBe($value === '' ? null : $value);
    }
    expect(leadContactDashboard()[2])->toBe('未定');
});

test('[U3-5] エンジニア・クライアント担当者・存在しない人・形の違う値は、担当者にできず、理由が出て変わらない', function (Closure $input) {
    /** @var Closure(): array<string, mixed> $input */
    $agent = leadContactUser(UserRole::Agent);
    $lead = EngineerLead::factory()->createOne(['assigned_agent_id' => $agent->id]);
    actingAs($agent);
    $url = route('agent.engineers.leads.show', $lead);

    put(route('agent.engineers.leads.assignee.update', $lead), $input())->assertRedirect($url);
    expect(leadContactTexts($url, '//*[@id="error-assigned_agent_id"]'))->toBe(['担当者は、エージェントかオーナーから選んでください。'])
        ->and(leadContactState($lead)[0])->toBe($agent->id);
})->with([
    'エンジニア' => [fn (): array => ['assigned_agent_id' => User::factory()->engineer()->createOne()->id]],
    'クライアント担当者' => [fn (): array => ['assigned_agent_id' => User::factory()->clientContact()->createOne()->id]],
    '存在しない人' => [fn (): array => ['assigned_agent_id' => 999999]],
    '数でない値' => [fn (): array => ['assigned_agent_id' => 'abc']],
    '配列' => [fn (): array => ['assigned_agent_id' => ['1']]],
    '欄が無い' => [fn (): array => []],
]);

test('[U3-5] 担当者でないエージェントも、見込みを読み、初回連絡を記録でき、担当者は変わらない', function () {
    $assigned = leadContactUser(UserRole::Agent);
    $lead = EngineerLead::factory()->createOne(['assigned_agent_id' => $assigned->id]);
    actingAs(leadContactUser(UserRole::Agent));

    get(route('agent.engineers.leads.show', $lead))->assertOk();
    put(route('agent.engineers.leads.first-contact.update', $lead), LEAD_CONTACT_INPUT)->assertSessionHasNoErrors();
    expect(leadContactState($lead))->toBe([$assigned->id, '2027-01-05 15:30:00', 'email']);
});

test('[U3-6] 初回連絡の日時と手段の誤りは、理由が出て記録されず、入れた値が残る', function (array $input, string $field, string $message) {
    /** @var array<string, mixed> $input */
    $lead = EngineerLead::factory()->createOne();
    actingAs(leadContactUser(UserRole::Agent));
    $url = route('agent.engineers.leads.first-contact.edit', $lead);

    $sent = [...LEAD_CONTACT_INPUT, ...$input];
    put($url, $sent)->assertRedirect($url);
    // 直前の値は1回だけ戻るので、1回で読む。決めた値以外の手段は、選択肢に無いので選ばれない
    $shown = leadContactTexts($url, "//*[@id='error-{$field}'] | //main//input[@name='contacted_at']/@value | //main//option[@selected]/@value");
    $method = in_array($sent['method'], ['email', ''], true) ? [$sent['method']] : [];
    expect($shown)->toEqualCanonicalizing([$message, $sent['contacted_at'], ...$method])
        ->and(leadContactState($lead))->toBe([null, null, null]);
})->with([
    '日時が空' => [['contacted_at' => ''], 'contacted_at', '連絡した日時を入力してください。'],
    '日時の形が違う' => [['contacted_at' => '2027/01/05 15:30'], 'contacted_at', '連絡した日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。'],
    '無い日' => [['contacted_at' => '2026-02-30T10:00'], 'contacted_at', '連絡した日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。'],
    'DB が扱えない年' => [['contacted_at' => '0001-01-01T10:00'], 'contacted_at', '連絡した日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。'],
    '1分後' => [['contacted_at' => '2027-01-05T16:01'], 'contacted_at', '連絡した日時は、今より後にできません。'],
    '手段が空' => [['method' => ''], 'method', '連絡の手段を選んでください。'],
    '決めた値以外の手段' => [['method' => 'fax'], 'method', '連絡の手段は選択肢から選んでください。'],
    '大文字の手段' => [['method' => 'EMAIL'], 'method', '連絡の手段は選択肢から選んでください。'],
]);

test('[U3-6] 今と同じ分を、どの手段でも記録できる', function (FirstContactMethod $method, string $label) {
    $lead = EngineerLead::factory()->createOne();
    actingAs(leadContactUser(UserRole::Agent));

    expect(leadContactTexts(route('agent.engineers.leads.first-contact.edit', $lead), '//option'))->toBe(['選んでください', 'メール', '電話', 'メッセージ', 'その他']);
    put(route('agent.engineers.leads.first-contact.update', $lead), [...LEAD_CONTACT_INPUT, 'contacted_at' => '2027-01-05T16:00', 'method' => $method->value])->assertSessionHasNoErrors();
    expect(leadContactTexts(route('agent.engineers.leads.show', $lead), '//section[h2="初回連絡"]//dd'))->toBe(['2027-01-05 16:00', $label]);
})->with([
    [FirstContactMethod::Email, 'メール'],
    [FirstContactMethod::Phone, '電話'],
    [FirstContactMethod::Message, 'メッセージ'],
    [FirstContactMethod::Other, 'その他'],
]);

test('[U3-7] 画面を開いた後に、ほかの人が記録する・直す・未実施に戻すと、記録も修正も取り消しも上書きせず、今の値が出る', function (?string $openedAt, ?string $nowAt, string $action, string $message) {
    $values = fn (?string $at): array => ['first_contacted_at' => $at, 'first_contact_method' => $at === null ? null : 'phone'];
    $lead = EngineerLead::factory()->createOne($values($openedAt));
    actingAs(leadContactUser(UserRole::Agent));
    $contact = route('agent.engineers.leads.first-contact.edit', $lead);
    $opened = leadContactTexts($contact, '//input[@name="opened_contact"]/@value')[0];

    // ほかの人の操作
    $lead->forceFill($values($nowAt))->save();
    $before = leadContactState($lead);

    $input = [...LEAD_CONTACT_INPUT, 'opened_contact' => $opened];
    $response = $action === 'put' ? put($contact, $input) : delete($contact, $input);
    $url = route('agent.engineers.leads.show', $lead);
    $response->assertRedirect($url);
    expect(leadContactTexts($url, '//*[@id="error-first_contact"]'))->toBe([$message.'今回の操作は反映していません。'])
        ->and(leadContactState($lead))->toBe($before);
})->with([
    '記録の間に記録された' => [null, '2027-01-04 09:00:00', 'put', '先に初回連絡が記録されています。今の記録は 2027-01-04 09:00、電話です。'],
    '修正の間に直された' => ['2027-01-03 09:00:00', '2027-01-04 09:00:00', 'put', '画面を開いた後に、初回連絡の記録が変わっています。今の記録は 2027-01-04 09:00、電話です。'],
    '取り消しの間に直された' => ['2027-01-03 09:00:00', '2027-01-04 09:00:00', 'delete', '画面を開いた後に、初回連絡の記録が変わっています。今の記録は 2027-01-04 09:00、電話です。'],
    '修正の間に未実施に戻された' => ['2027-01-03 09:00:00', null, 'put', '画面を開いた後に、初回連絡が未実施に戻っています。'],
    '取り消しの間に未実施に戻された' => ['2027-01-03 09:00:00', null, 'delete', '画面を開いた後に、初回連絡が未実施に戻っています。'],
]);

test('[U3-7] 画面を開いた後に、手段だけが直されていても、上書きしない', function () {
    $lead = EngineerLead::factory()->createOne(['first_contacted_at' => '2027-01-04 09:00:00', 'first_contact_method' => 'phone']);
    actingAs(leadContactUser(UserRole::Agent));
    $url = route('agent.engineers.leads.first-contact.edit', $lead);
    $opened = leadContactTexts($url, '//input[@name="opened_contact"]/@value')[0];
    $lead->forceFill(['first_contact_method' => 'message'])->save();

    put($url, [...LEAD_CONTACT_INPUT, 'opened_contact' => $opened])->assertSessionHasErrors('first_contact');
    expect(leadContactState($lead))->toBe([null, '2027-01-04 09:00:00', 'message']);
});

test('[U3-7] 開いた時点の記録が送られないか、形が違えば、上書きしない', function (mixed $opened) {
    $lead = EngineerLead::factory()->createOne(['first_contacted_at' => '2027-01-04 09:00:00', 'first_contact_method' => 'phone']);
    actingAs(leadContactUser(UserRole::Agent));

    put(route('agent.engineers.leads.first-contact.update', $lead), [...LEAD_CONTACT_INPUT, 'opened_contact' => $opened])->assertSessionHasErrors(['first_contact' => '画面を開いた時点の記録が送られなかったので、変わっていないかを確かめられません。今の記録は 2027-01-04 09:00、電話です。今回の操作は反映していません。']);
    expect(leadContactState($lead))->toBe([null, '2027-01-04 09:00:00', 'phone']);
})->with(['空' => [''], '配列' => [['none']]]);

test('[U3-7] 入力の誤りで開き直しても、間に入ったほかの人の記録を上書きしない', function () {
    $lead = EngineerLead::factory()->createOne();
    actingAs(leadContactUser(UserRole::Agent));
    $url = route('agent.engineers.leads.first-contact.edit', $lead);

    put($url, [...LEAD_CONTACT_INPUT, 'method' => ''])->assertSessionHasErrors('method');
    $lead->forceFill(['first_contacted_at' => '2027-01-04 09:00:00', 'first_contact_method' => 'phone'])->save();
    expect(leadContactTexts($url, '//input[@name="opened_contact"]/@value'))->toBe(['none', 'none']);
});

test('入力の誤りで戻る前に、別の見込みの画面を開いても、前の人の入力と誤りは出ず、その人の今の値で開く', function () {
    $failed = EngineerLead::factory()->createOne();
    $opened = EngineerLead::factory()->createOne(['first_contacted_at' => '2027-01-04 09:00:00', 'first_contact_method' => 'phone']);
    actingAs(leadContactUser(UserRole::Agent));

    put(route('agent.engineers.leads.first-contact.update', $failed), [...LEAD_CONTACT_INPUT, 'contacted_at' => '2027-01-05T16:01'])->assertRedirect(route('agent.engineers.leads.first-contact.edit', $failed));
    expect(leadContactTexts(route('agent.engineers.leads.first-contact.edit', $opened), '//input[@name="contacted_at" or @name="opened_contact"]/@value | //main//option[@selected]/@value | //main//*[@role="alert"]'))
        ->toBe([SaveFirstContact::openedKey($opened), '2027-01-04T09:00', 'phone', SaveFirstContact::openedKey($opened)]);
});

test('入力の誤りで戻る前に、別の見込みか同じ見込みの詳細を開いても、担当者の欄は今の担当者のまま', function (string $failedRoute, string $returnRoute, array $input, bool $isSameLead) {
    /** @var array<string, string> $input */
    $agent = leadContactUser(UserRole::Agent);
    $opened = EngineerLead::factory()->createOne(['assigned_agent_id' => $agent->id]);
    $failed = $isSameLead ? $opened : EngineerLead::factory()->createOne();
    actingAs($agent);

    put(route($failedRoute, $failed), $input)->assertRedirect(route($returnRoute, $failed));
    expect(leadContactTexts(route('agent.engineers.leads.show', $opened), '//option[@selected]/@value | //main//*[@role="alert"]'))->toBe([(string) $agent->id]);
})->with([
    '別の見込みの担当者' => ['agent.engineers.leads.assignee.update', 'agent.engineers.leads.show', ['assigned_agent_id' => '999999'], false],
    '別の見込みの初回連絡' => ['agent.engineers.leads.first-contact.update', 'agent.engineers.leads.first-contact.edit', ['method' => 'fax'], false],
    '同じ見込みの初回連絡' => ['agent.engineers.leads.first-contact.update', 'agent.engineers.leads.first-contact.edit', ['method' => 'fax'], true],
]);

test('状態・面談・期日・面談メモの入力の誤りで戻る前に、別のタブで詳細を開いても、担当者の欄は「未定」にならず、今の担当者のまま', function (string $method, string $route, array $input, bool $isSameLead) {
    /** @var array<string, string> $input */
    $agent = leadContactUser(UserRole::Agent);
    $opened = EngineerLead::factory()->createOne(['assigned_agent_id' => $agent->id]);
    $failed = $isSameLead ? $opened : EngineerLead::factory()->createOne();
    actingAs($agent);

    call($method, route("agent.engineers.leads.{$route}", $failed), $input)->assertRedirect()->assertSessionHas('_old_input');
    expect(leadContactTexts(route('agent.engineers.leads.show', $opened), '//option[@selected]/@value | //main//*[@role="alert"]'))->toBe([(string) $agent->id]);
})->with([
    '状態' => ['PUT', 'state.update', ['status' => 'x']],
    '面談' => ['PUT', 'interview.update', ['interview_candidates' => '1/12 午後', 'interview_scheduled_at' => 'x']],
    '期日' => ['PUT', 'next-action.update', ['next_action_on' => 'x']],
    'リマインダーの送り方' => ['PUT', 'interview-reminder.mode.update', ['reminder_mode' => 'x']],
    '面談メモ' => ['POST', 'interview-notes.store', ['content' => str_repeat('長', 5001)]],
])->with(['同じ見込みの詳細' => true, '別の見込みの詳細' => false]);

test('担当者の誤りで戻った詳細には、理由が出る', function () {
    $lead = EngineerLead::factory()->createOne();
    actingAs(leadContactUser(UserRole::Agent));

    put(route('agent.engineers.leads.assignee.update', $lead), ['assigned_agent_id' => '999999'])->assertRedirect(route('agent.engineers.leads.show', $lead));
    expect(leadContactTexts(route('agent.engineers.leads.show', $lead), '//*[@role="alert"]'))->toBe(['担当者は、エージェントかオーナーから選んでください。']);
});

test('[U3-7] 操作は、渡された見込みでなくロックして読み直した今の行と比べる', function () {
    $stale = EngineerLead::factory()->createOne(['first_contacted_at' => null, 'first_contact_method' => null]);
    EngineerLead::query()->findOrFail($stale->id)->forceFill(['first_contacted_at' => '2027-01-04 09:00:00', 'first_contact_method' => 'phone'])->save();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(fn () => (new SaveFirstContact)->handle($stale, 'none', now(), FirstContactMethod::Email))->toThrow(FirstContactChangedException::class)
        ->and($queries)->toHaveCount(1)
        ->and($queries[0])->toEndWith('for update');
});

test('[U3-7] 記録の後に、日時と手段を直せる。未実施に戻すと、ダッシュボードにまた出る', function () {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'first_contacted_at' => '2027-01-04 09:00:00', 'first_contact_method' => 'phone']);
    actingAs(leadContactUser(UserRole::Agent));
    $url = route('agent.engineers.leads.first-contact.edit', $lead);
    $opened = fn (): string => leadContactTexts($url, '//input[@name="opened_contact"]/@value')[0];

    expect(leadContactTexts($url, '//input[@name="contacted_at"]/@value'))->toBe(['2027-01-04T09:00'])
        ->and(leadContactTexts($url, '//option[@selected]'))->toBe(['電話']);
    put($url, [...LEAD_CONTACT_INPUT, 'opened_contact' => $opened()])->assertSessionHasNoErrors();
    expect(leadContactState($lead))->toBe([null, '2027-01-05 15:30:00', 'email'])
        ->and(leadContactDashboard())->toBe([]);

    delete($url, ['opened_contact' => $opened()])->assertSessionHasNoErrors();
    expect(leadContactState($lead))->toBe([null, null, null])
        ->and(leadContactDashboard()[0])->toBe('山田 花子')
        ->and(leadContactTexts($url, '//button'))->toBe(['保存する']);
});

test('[U3-8] 連絡の手段は、決めた4つの値と空のほかを DB が拒否する', function (string $value) {
    $lead = EngineerLead::factory()->createOne();

    expect(fn () => DB::table('engineer_leads')->where('id', $lead->id)->update(['first_contact_method' => $value]))
        ->toThrow(QueryException::class, 'engineer_leads_first_contact_method_check');
})->with(['fax', 'Email', 'email ', '']);

test('詳細は、担当者・初回連絡・状態・初回面談・面談のリマインダー・次のアクション期日・面談メモ・本人の補足・正式登録・登録内容・削除の順に、見出しで分けて出す', function () {
    $lead = EngineerLead::factory()->createOne();
    Invitation::factory()->createOne(['engineer_lead_id' => $lead->id]);
    actingAs(leadContactUser(UserRole::Agent));
    $url = route('agent.engineers.leads.show', $lead);

    expect(leadContactTexts($url, '//h2'))->toBe(['担当者', '初回連絡', '状態', '初回面談', '面談のリマインダー', '次のアクション期日', '面談メモ', '本人の補足', '正式登録', '登録内容', '登録のメール', '登録の削除'])
        ->and(leadContactTexts($url, '//section[h2="正式登録"]/p')[0])->toStartWith('招待中です。');
});

test('担当者と初回連絡は、一括代入できない', function (string $column) {
    expect(fn () => (new EngineerLead)->fill([$column => null]))->toThrow(MassAssignmentException::class);
})->with(['assigned_agent_id', 'first_contacted_at', 'first_contact_method']);

test('今の担当者のロールが後で変わっても、詳細で「未定」に見えず、そのまま保存しても外れない。その人を新しく選ぶことはできない', function () {
    $changed = User::factory()->agent()->createOne(['name' => 'ロールの変わった人']);
    $lead = EngineerLead::factory()->createOne(['assigned_agent_id' => $changed->id]);
    $other = EngineerLead::factory()->createOne();
    $changed->forceFill(['role' => UserRole::ClientContact])->save();
    actingAs(leadContactUser(UserRole::Agent));

    expect(leadContactTexts(route('agent.engineers.leads.show', $lead), '//option[@selected]'))->toBe(['ロールの変わった人'])
        ->and(leadContactTexts(route('agent.engineers.leads.show', $other), '//option'))->not->toContain('ロールの変わった人');
    put(route('agent.engineers.leads.assignee.update', $lead), ['assigned_agent_id' => $changed->id])->assertSessionHasNoErrors();
    put(route('agent.engineers.leads.assignee.update', $other), ['assigned_agent_id' => $changed->id])->assertSessionHasErrors('assigned_agent_id');
    expect(leadContactState($lead)[0])->toBe($changed->id)
        ->and(leadContactState($other)[0])->toBeNull();
});

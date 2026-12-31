<?php

use App\Actions\ChangeAgentActivation;
use App\Enums\EngineerLeadStatus;
use App\Enums\UserRole;
use App\Http\Controllers\Owner\AgentDeactivationController;
use App\Http\Requests\AssignEngineerLeadRequest;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\Invitation;
use App\Models\User;
use App\View\AgentDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\InviteForm;
use Tests\Support\NarrowSelect;
use Tests\Support\ProductionBoot;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// エージェントを無効にした後の、見込みエンジニアの担当の見え方と選び直し、オーナーの一覧に並べる担当のままの人と招待中のクライアント担当者
// （ExecPlan 032 U2。access-control-and-roles.md「6.14」、open-questions.md「2.19」）。無効にすることとログインの停止は AgentDeactivationTest。
// 例の値は計画の「Validation and Acceptance」と同じ。A は「高橋 三郎」、B は「小林 四郎」。「今」は 2027-03-01 10:00:00（日本時間）

uses(RefreshDatabase::class);

const HANDOVER_LIST = '/owner/agents';

const HANDOVER_LEFT = '担当のままの見込みエンジニア';

const HANDOVER_INVITED = '招待中のクライアント担当者';

const HANDOVER_TOKEN = 'HandoverHandoverHandoverHandoverHandover';

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-03-01 10:00:00', 'Asia/Tokyo')));

/**
 * A と B と、A が担当する4人の見込み
 *
 * @return array{a: User, b: User, leads: array<string, EngineerLead>}
 */
function handoverData(): array
{
    $a = User::factory()->agent()->createOne(['name' => '高橋 三郎', 'email' => 'saburo@example.com']);
    $lead = fn (string $name, ?EngineerLeadStatus $status = null, bool $isContacted = false): EngineerLead => EngineerLead::factory()->createOne([
        'name' => $name,
        'assigned_agent_id' => $a->id,
        'status' => $status,
        'first_contacted_at' => $isContacted ? '2027-02-20 10:00:00' : null,
        'first_contact_method' => $isContacted ? 'email' : null,
    ]);
    $leads = [
        '田中 五月' => $lead('田中 五月'),
        '中村 六花' => $lead('中村 六花', EngineerLeadStatus::FollowUp, isContacted: true),
        '加藤 七海' => $lead('加藤 七海', EngineerLeadStatus::NotPursued),
        '伊藤 八重' => $lead('伊藤 八重'),
    ];
    Engineer::factory()->for($leads['伊藤 八重'])->create();

    return ['a' => $a, 'b' => User::factory()->agent()->createOne(['name' => '小林 四郎', 'email' => 'shiro@example.com']), 'leads' => $leads];
}

function handoverActivation(User $agent, bool $isActive = false): void
{
    app(ChangeAgentActivation::class)->handle($agent, $isActive);
}

function handoverLead(EngineerLead $lead): string
{
    return "/agent/engineer-leads/{$lead->id}";
}

/**
 * 本文の枠の中の、XPath に当たるものの文字（空白をまとめる。並び順）
 *
 * @return list<string>
 */
function handoverTexts(string $url, string $path): array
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
 * 詳細の担当者の選択肢（表記の並びと、選ばれているもの）
 *
 * @return array{list<string>, list<string>}
 */
function handoverOptions(EngineerLead $lead): array
{
    $option = '//select[@name="assigned_agent_id"]/option';

    return [handoverTexts(handoverLead($lead), $option), handoverTexts(handoverLead($lead), "{$option}[@selected]")];
}

/**
 * ダッシュボードの、初回連絡が未実施の人の担当者
 *
 * @return list<string>
 */
function handoverDashboard(): array
{
    return handoverTexts('/agent', '//section[h2="初回連絡が未実施の登録者"]//tbody/tr/td[3]');
}

/**
 * オーナーの一覧の、その氏名のカードに並ぶ、担当のままの人（氏名と行き先）
 *
 * @return list<string>
 */
function handoverLeft(string $agentName): array
{
    $links = '//section[h2="登録済みのエージェント"]//div[dt="氏名" and dd="'.$agentName.'"]/following-sibling::div[dt="'.HANDOVER_LEFT.'"]//a';

    return [...handoverTexts(HANDOVER_LIST, $links), ...handoverTexts(HANDOVER_LIST, "{$links}/@href")];
}

/**
 * 招待中のクライアント担当者
 *
 * @param  array<string, mixed>  $invitation
 */
function handoverContact(string $company, string $name, array $invitation = []): ClientContact
{
    $contact = ClientContact::factory()->for(Client::factory()->state(['name' => $company]))->createOne(['name' => $name]);
    Invitation::factory()->forContact($contact)->createOne(['expires_at' => CarbonImmutable::parse('2027-03-05 10:00:00', 'Asia/Tokyo'), ...$invitation]);

    return $contact->refresh();
}

test('[U2-1] A を無効にすると、B のダッシュボードと詳細で「高橋 三郎（無効）」になり、B に変えて保存すると「（無効）」が消え、選択肢から A も消える', function () {
    ['a' => $a, 'b' => $b, 'leads' => $leads] = handoverData();
    $lead = $leads['田中 五月'];
    actingAs($b);
    expect(handoverDashboard())->toBe(['高橋 三郎'])
        ->and(handoverOptions($lead))->toBe([['未定', '高橋 三郎', '小林 四郎'], ['高橋 三郎']]);

    handoverActivation($a);

    expect(handoverDashboard())->toBe(['高橋 三郎（無効）'])
        ->and(handoverOptions($lead))->toBe([['未定', '高橋 三郎（無効）', '小林 四郎'], ['高橋 三郎（無効）']]);
    put(handoverLead($lead).'/assignee', ['assigned_agent_id' => (string) $b->id])->assertRedirect(handoverLead($lead))->assertSessionHasNoErrors();
    expect(handoverDashboard())->toBe(['小林 四郎'])
        ->and(handoverOptions($lead))->toBe([['未定', '小林 四郎'], ['小林 四郎']]);
});

test('[U2-2] A を無効にしても有効に戻しても、4人の見込みの行は変わらず、戻すと「（無効）」が消える', function () {
    ['a' => $a, 'b' => $b, 'leads' => $leads] = handoverData();
    $rows = fn (): string => DB::table('engineer_leads')->orderBy('id')->get()->toJson();
    $before = $rows();
    actingAs($b);

    handoverActivation($a);
    expect($rows())->toBe($before);
    foreach ($leads as $lead) {
        expect(handoverOptions($lead)[1])->toBe(['高橋 三郎（無効）']);
    }
    handoverActivation($a, isActive: true);
    expect($rows())->toBe($before);
    foreach ($leads as $lead) {
        expect(handoverOptions($lead)[1])->toBe(['高橋 三郎']);
    }
    expect(handoverDashboard())->toBe(['高橋 三郎']);
});

test('[U2-3] 担当者が B か未定の見込みでは、選択肢に無効の A が出ず、有効なエージェントとオーナーが出る。A の id を直接送ると、理由が出て変わらない', function (bool $isAssigned) {
    ['a' => $a, 'b' => $b] = handoverData();
    $owner = User::factory()->owner()->createOne(['name' => 'オーナーの人']);
    $lead = EngineerLead::factory()->createOne(['assigned_agent_id' => $isAssigned ? $b->id : null]);
    handoverActivation($a);
    actingAs($b);

    expect(handoverOptions($lead)[0])->toBe(['未定', '小林 四郎', 'オーナーの人']);
    put(handoverLead($lead).'/assignee', ['assigned_agent_id' => (string) $a->id])->assertRedirect(handoverLead($lead));
    expect(handoverTexts(handoverLead($lead), '//*[@id="error-assigned_agent_id"]'))->toBe([AssignEngineerLeadRequest::DEACTIVATED])
        ->and($lead->refresh()->assigned_agent_id)->toBe($isAssigned ? $b->id : null);

    put(handoverLead($lead).'/assignee', ['assigned_agent_id' => (string) $owner->id])->assertSessionHasNoErrors();
    expect($lead->refresh()->assigned_agent_id)->toBe($owner->id);
})->with(['B' => true, '未定' => false]);

test('[U2-3] 担当者が無効の A の見込みは、選んだまま保存でき、担当は外れない。外すこともできる', function () {
    ['a' => $a, 'b' => $b, 'leads' => $leads] = handoverData();
    $lead = $leads['中村 六花'];
    handoverActivation($a);
    actingAs($b);

    put(handoverLead($lead).'/assignee', ['assigned_agent_id' => (string) $a->id])->assertSessionHasNoErrors();
    expect($lead->refresh()->assigned_agent_id)->toBe($a->id);
    put(handoverLead($lead).'/assignee', ['assigned_agent_id' => ''])->assertSessionHasNoErrors();
    expect($lead->refresh()->assigned_agent_id)->toBeNull();
    // 一度外した後は、もう選べない
    put(handoverLead($lead).'/assignee', ['assigned_agent_id' => (string) $a->id])->assertSessionHasErrors('assigned_agent_id');
    expect($lead->refresh()->assigned_agent_id)->toBeNull();
});

test('[U2-4] オーナーの一覧の無効の A に、担当のままの人が詳細へのリンクで並ぶ。見送りと正式登録済みの人は出ず、担当を変えると消え、有効なら見出しも出ない', function () {
    ['a' => $a, 'b' => $b, 'leads' => $leads] = handoverData();
    EngineerLead::factory()->createOne(['name' => '保留の人', 'assigned_agent_id' => $a->id, 'status' => EngineerLeadStatus::OnHold]);
    EngineerLead::factory()->createOne(['name' => '渡辺 九郎', 'assigned_agent_id' => $b->id]);
    $other = User::factory()->deactivatedAgent()->createOne(['name' => '担当の無い人']);
    actingAs(User::factory()->owner()->createOne());
    get(HANDOVER_LIST)->assertOk()->assertDontSee(HANDOVER_LEFT)->assertDontSee('田中 五月');

    handoverActivation($a);

    $names = handoverLeft('高橋 三郎');
    expect(array_slice($names, 0, 3))->toBe(['田中 五月', '中村 六花', '保留の人'])
        ->and(array_slice($names, 3, 2))->toBe([url(handoverLead($leads['田中 五月'])), url(handoverLead($leads['中村 六花']))])
        ->and(handoverLeft($other->name))->toBe([]);
    $html = (string) get(HANDOVER_LIST)->assertDontSee('加藤 七海')->assertDontSee('伊藤 八重')->assertDontSee('渡辺 九郎')->getContent();
    expect(substr_count($html, HANDOVER_LEFT))->toBe(1);

    foreach (EngineerLead::query()->where('assigned_agent_id', $a->id)->get() as $lead) {
        put(handoverLead($lead).'/assignee', ['assigned_agent_id' => (string) $b->id])->assertSessionHasNoErrors();
    }
    get(HANDOVER_LIST)->assertOk()->assertDontSee(HANDOVER_LEFT)->assertDontSee('田中 五月');
});

test('[U2-5] オーナーの一覧に、招待中のクライアント担当者が会社をまたいで並び、リンクの先で取り消すと消えて、登録リンクは使えなくなる', function () {
    $x = handoverContact('株式会社X', '鈴木 一郎', ['token_hash' => hash('sha256', HANDOVER_TOKEN)]);
    $y = handoverContact('株式会社Y', '佐々木 二葉', ['expires_at' => CarbonImmutable::parse('2027-02-28 10:00:00', 'Asia/Tokyo')]);
    actingAs(User::factory()->owner()->createOne());
    $guest = '/invitations/'.HANDOVER_TOKEN;
    $section = '//section[h2="'.HANDOVER_INVITED.'"]';

    expect(handoverTexts(HANDOVER_LIST, "{$section}//dd"))->toBe(['鈴木 一郎', '株式会社X', '2027-03-05 10:00', '佐々木 二葉', '株式会社Y', '2027-02-28 10:00（期限切れ）'])
        ->and(handoverTexts(HANDOVER_LIST, "{$section}//a/@href"))->toBe([url("/agent/clients/{$x->client_id}"), url("/agent/clients/{$y->client_id}")])
        ->and(handoverTexts(HANDOVER_LIST, "{$section}//form"))->toBe([]);
    (new SessionClient('10.0.0.2'))->get($guest)->assertOk();

    actingAs(User::query()->where('role', UserRole::Owner)->sole());
    $cancel = "/agent/client-contacts/{$x->id}/invitations/".Invitation::query()->where('client_contact_id', $x->id)->sole()->uuid;
    get("/agent/clients/{$x->client_id}")->assertOk()->assertSee('action="'.url($cancel).'"', false);
    delete($cancel)->assertRedirect("/agent/clients/{$x->client_id}");
    expect(handoverTexts(HANDOVER_LIST, "{$section}//dd"))->toBe(['佐々木 二葉', '株式会社Y', '2027-02-28 10:00（期限切れ）']);
    (new SessionClient('10.0.0.2'))->get($guest)->assertNotFound()->assertSee('この登録リンクは使えません');
});

test('[U2-6] 登録済み・未招待・無効の担当者は、招待の行が残っていても出ず、登録リンクの値とメールアドレスも出ない。招待中の人がいなければ見出しも出ない', function () {
    ClientContact::factory()->createOne(['name' => '未招待 花子']);
    ClientContact::factory()->deactivated()->createOne(['name' => '無効 花子']);
    handoverContact('株式会社Z', '招待残り 無効子')->forceFill(['is_active' => false])->save();
    handoverContact('株式会社Z', '招待残り 登録子')->user()->associate(User::factory()->clientContact()->createOne())->save();
    ClientContact::factory()->for(User::factory()->clientContact())->createOne(['name' => '登録済 花子']);
    Invitation::factory()->createOne(['name' => '招待中のエンジニア']);
    actingAs(User::factory()->owner()->createOne());
    get(HANDOVER_LIST)->assertOk()->assertDontSee(HANDOVER_INVITED)->assertDontSee('子')->assertDontSee('招待中のエンジニア')->assertDontSee('株式会社Z');

    $contact = handoverContact('株式会社X', '鈴木 一郎');
    $invitation = Invitation::query()->where('client_contact_id', $contact->id)->sole();
    $page = get(HANDOVER_LIST)->assertOk()->assertSee('鈴木 一郎')->assertDontSee('子')->assertDontSee('株式会社Z');
    foreach ([$invitation->token_hash, $invitation->uuid, $contact->email] as $hidden) {
        $page->assertDontSee($hidden);
    }
});

test('[U2-4][U2-6] 人数と会社が増えても問い合わせの数は変わらず、users・clients・見込み・担当者・招待を全列で読まない', function () {
    $owner = User::factory()->owner()->createOne();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 8] as $added) {
        foreach (range(1, $added) as $number) {
            EngineerLead::factory()->count(2)->create(['assigned_agent_id' => User::factory()->deactivatedAgent()->createOne()->id]);
            handoverContact("会社{$added}-{$number}", '招待中の担当者');
        }
        actingAs(User::query()->findOrFail($owner->id));
        $count = 0;
        NarrowSelect::assertNarrow(fn () => get(HANDOVER_LIST)->assertOk(), ['users', 'clients', 'engineer_leads', 'client_contacts', 'invitations']);
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
});

test('[U2-1] 無効の担当者が増えても、ダッシュボードと詳細の問い合わせの数は変わらず、users を全列で読まない', function () {
    $agent = User::factory()->agent()->createOne();
    $lead = EngineerLead::factory()->createOne();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 8] as $added) {
        EngineerLead::factory()->count($added)->create(['assigned_agent_id' => fn () => User::factory()->deactivatedAgent()->createOne()->id]);
        foreach (['/agent', handoverLead($lead)] as $url) {
            actingAs(User::query()->findOrFail($agent->id));
            $count = 0;
            NarrowSelect::assertNarrow(fn () => get($url)->assertOk(), ['users']);
            $counts[$url][] = $count;
        }
    }

    foreach ($counts as $url => $numbers) {
        expect(array_unique($numbers))->toHaveCount(1, $url);
    }
});

test('[U2-4][U2-6] <b> を含む氏名と会社名は、文字として出る', function () {
    $a = User::factory()->deactivatedAgent()->createOne(['name' => '<b>三郎</b>']);
    $lead = EngineerLead::factory()->createOne(['name' => '<b>五月</b>', 'assigned_agent_id' => $a->id]);
    handoverContact('<b>会社</b>', '<b>一郎</b>');
    actingAs(User::factory()->owner()->createOne());

    get(HANDOVER_LIST)->assertOk()->assertDontSee('<b>', false)->assertSee('<b>五月</b>')->assertSee('<b>会社</b>の詳細を見る')->assertSee('<b>一郎</b>');
    get('/agent')->assertOk()->assertDontSee('<b>', false)->assertSee('<b>三郎</b>（無効）');
    get(handoverLead($lead))->assertOk()->assertDontSee('<b>', false)->assertSee('<b>三郎</b>（無効）');
});

test('[U2-7] 無効にした後の案内から、招待中のエンジニアの一覧と、招待中のクライアント担当者の並びへ移れる。1社ずつ開くよう求める文は無く、開き直すと案内は消える', function (bool $hasContact) {
    ['a' => $a] = handoverData();
    if ($hasContact) {
        handoverContact('株式会社X', '鈴木 一郎');
    }
    Invitation::factory()->createOne(['name' => '招待中のエンジニア']);
    actingAs(User::factory()->owner()->createOne());
    $path = HANDOVER_LIST."/{$a->id}/deactivation";
    get(HANDOVER_LIST)->assertDontSee('招待中の人は、次の所で');

    post($path)->assertRedirect(HANDOVER_LIST);
    $html = (string) get(HANDOVER_LIST)->assertOk()->assertSee(AgentDeactivationController::DEACTIVATED)->assertSee('招待中の人は、次の所で')
        ->assertDontSee('1社')->assertDontSee('会社ごと')->getContent();
    expect($html)->toContain('href="'.url('/agent/engineers').'"')
        ->and(str_contains($html, 'href="#invited-contacts"'))->toBe($hasContact)
        ->and(substr_count($html, 'id="invited-contacts"'))->toBe($hasContact ? 1 : 0);
    get('/agent/engineers')->assertOk()->assertSee('招待中のエンジニア');
    get(HANDOVER_LIST)->assertDontSee('招待中の人は、次の所で');

    delete($path)->assertRedirect(HANDOVER_LIST);
    get(HANDOVER_LIST)->assertDontSee('招待中の人は、次の所で');
})->with(['担当者がいる' => true, 'いない' => false]);

test('[U2-8] 担当が無効の A の見込みでも、初回連絡・状態・面談・期日・面談メモの記録と、招待・削除ができ、担当は変わらない', function () {
    ['a' => $a, 'b' => $b, 'leads' => $leads] = handoverData();
    $lead = $leads['田中 五月'];
    $url = handoverLead($lead);
    handoverActivation($a);
    actingAs($b);
    // 画面が見せた値（隠した印）を付けて送る
    $save = function (string $screen, array $input) use ($url): void {
        $hidden = '//input[@type="hidden" and starts-with(@name, "opened")]';
        $opened = array_combine(handoverTexts("{$url}/{$screen}", "{$hidden}/@name"), handoverTexts("{$url}/{$screen}", "{$hidden}/@value"));
        expect($opened)->toHaveCount(1);
        put("{$url}/{$screen}", [...$opened, ...$input])->assertRedirect($url)->assertSessionHasNoErrors();
    };

    $save('first-contact', ['contacted_at' => '2027-03-01T09:00', 'method' => 'email']);
    $save('state', ['status' => 'ready_to_introduce']);
    $save('interview', ['interview_candidates' => '来週の火曜', 'interview_scheduled_at' => '2027-03-10T10:00']);
    $save('interview-reminder/mode', ['reminder_mode' => 'lead']);
    $save('next-action', ['next_action_on' => '2027-03-12']);
    post("{$url}/interview-notes", ['content' => '面談の記録'])->assertRedirect($url)->assertSessionHasNoErrors();
    $lead->refresh();
    expect($lead->first_contacted_at?->format('Y-m-d H:i'))->toBe('2027-03-01 09:00')
        ->and($lead->status)->toBe(EngineerLeadStatus::ReadyToIntroduce)
        ->and($lead->interview_scheduled_at?->format('Y-m-d H:i'))->toBe('2027-03-10 10:00')
        ->and($lead->next_action_on?->format('Y-m-d'))->toBe('2027-03-12')
        ->and(InterviewNote::query()->where('engineer_lead_id', $lead->id)->count())->toBe(1)
        ->and($lead->assigned_agent_id)->toBe($a->id);

    $form = "{$url}/invitations/create";
    post($form, ['name' => '田中 五月', 'email' => 'satsuki@example.com', ...InviteForm::key(get($form)->assertOk())])->assertOk();
    expect(Invitation::query()->sole()->engineer_lead_id)->toBe($lead->id);
    delete(handoverLead($leads['中村 六花']).'/deletion')->assertRedirect('/agent/engineers')->assertSessionHasNoErrors();
    expect(EngineerLead::query()->whereKey($leads['中村 六花']->id)->exists())->toBeFalse();
});

test('[U2-9] エンジニアとクライアント担当者の画面に、担当者の氏名も「（無効）」も出ず、オーナーの一覧はエージェントにも 403', function () {
    ['a' => $a, 'b' => $b, 'leads' => $leads] = handoverData();
    handoverContact('株式会社X', '鈴木 一郎');
    handoverActivation($a);
    $engineer = Engineer::query()->where('engineer_lead_id', $leads['伊藤 八重']->id)->sole()->user()->sole();
    $contact = ClientContact::factory()->for(User::factory()->clientContact())->createOne()->user()->sole();

    foreach ([[$engineer, ['/engineer', '/engineer/profile', '/engineer/contracts']], [$contact, ['/client']]] as [$user, $urls]) {
        actingAs($user);
        foreach ($urls as $url) {
            get($url)->assertOk()->assertDontSee('高橋')->assertDontSee('（無効）');
        }
        get(handoverLead($leads['伊藤 八重']))->assertForbidden()->assertDontSee('高橋');
    }
    foreach ([$b, $engineer, $contact] as $user) {
        actingAs($user);
        get(HANDOVER_LIST)->assertForbidden()->assertDontSee('鈴木 一郎')->assertDontSee('田中 五月');
    }
});

test('本番と同じく、取り出していない列で例外にならない設定でも、どの画面も、無効の人は無効、有効の人は有効に見える', function () {
    ['a' => $a, 'b' => $b, 'leads' => $leads] = handoverData();
    $ofB = EngineerLead::factory()->createOne(['name' => '渡辺 九郎', 'assigned_agent_id' => $b->id]);
    $owner = User::factory()->owner()->createOne(['name' => 'オーナーの人']);
    handoverActivation($a);

    ProductionBoot::run(function () use ($b, $leads, $ofB, $owner): void {
        actingAs($b);
        expect(handoverDashboard())->toBe(['高橋 三郎（無効）', '小林 四郎'])
            ->and(handoverOptions($leads['田中 五月'])[0])->toBe(['未定', '高橋 三郎（無効）', '小林 四郎', 'オーナーの人'])
            ->and(handoverOptions($ofB)[0])->toBe(['未定', '小林 四郎', 'オーナーの人']);
        actingAs($owner);
        expect(handoverTexts(HANDOVER_LIST, '//section[h2="登録済みのエージェント"]//div[dt="状態"]/dd'))->toBe(['無効', '利用中'])
            ->and(array_slice(handoverLeft('高橋 三郎'), 0, 2))->toBe(['田中 五月', '中村 六花']);
    });
    // 氏名の表記に要る列が欠けると、本番では見分けられない
    expect(AgentDisplay::NAME_COLUMNS)->toContain('role')->toContain('is_active');
});

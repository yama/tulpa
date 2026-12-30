<?php

use App\Actions\SaveEngineerLeadStatus;
use App\Enums\EngineerLeadStatus;
use App\Enums\UserRole;
use App\Exceptions\EngineerLeadStatusChangedException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use App\View\EngineerLeadDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\InviteForm;
use Tests\Support\RegistrationForm;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 見込みエンジニアの状態（ExecPlan 029 U1。access-control-and-roles.md「6.11」、open-questions.md「2.16」）。
// テストの名前の先頭の [U1-n] は、受け入れ条件の [U1] の n 行目。前からある行とマイグレーションは EngineerLeadMigrationTest、
// Enum と CHECK 制約の一致は EnumCheckGateTest

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-01-08 10:00:00')));

/** 状態の表記（未判断は、列の空） */
const LEAD_STATUS_LABELS = ['undecided' => '未判断', 'follow_up' => '継続フォロー', 'ready_to_introduce' => '案件紹介可', 'not_pursued' => '見送り', 'on_hold' => '保留'];

/**
 * 本文の枠の中の、XPath に当たる要素の文字（空白をまとめる。並び順）
 *
 * @return list<string>
 */
function leadStatusTexts(string $url, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function leadStatusLogin(UserRole $role = UserRole::Agent): User
{
    $user = User::factory()->createOne(['role' => $role]);
    actingAs($user);

    return $user;
}

/**
 * 例の見込み「山田 花子」（2027-01-05 10:00 の登録。初回連絡は未実施）
 *
 * @param  array<string, mixed>  $attributes
 */
function leadWithStatus(string $key = 'undecided', array $attributes = []): EngineerLead
{
    return EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'created_at' => '2027-01-05 10:00:00', 'status' => $key === 'undecided' ? null : $key, ...$attributes]);
}

/**
 * DB に保存されている状態（未判断は null）
 */
function storedLeadStatus(EngineerLead $lead): mixed
{
    return DB::table('engineer_leads')->where('id', $lead->id)->value('status');
}

function leadStatusUrl(EngineerLead $lead): string
{
    return route('agent.engineers.leads.state.edit', $lead);
}

/**
 * 詳細の「状態」の節に出ている値
 *
 * @return list<string>
 */
function shownLeadStatus(EngineerLead $lead): array
{
    return leadStatusTexts(route('agent.engineers.leads.show', $lead), '//section[h2="状態"]//dd');
}

/**
 * ダッシュボードの「初回連絡が未実施の登録者」の、人数の文と氏名
 *
 * @return list<string>
 */
function leadStatusDashboard(): array
{
    $section = '//section[h2="初回連絡が未実施の登録者"]';

    return leadStatusTexts('/agent', "{$section}/p | {$section}//tr/td[1]");
}

/**
 * 状態の画面を開き、出ている隠し欄のまま、状態を選んで送る
 */
function changeLeadStatus(EngineerLead $lead, string $key): void
{
    $opened = leadStatusTexts(leadStatusUrl($lead), '//input[@name="opened_status"]/@value')[0] ?? '';
    put(leadStatusUrl($lead), ['opened_status' => $opened, 'status' => $key])
        ->assertRedirect(route('agent.engineers.leads.show', $lead))->assertSessionHasNoErrors();
}

test('[U1-1] 見送りにすると、詳細と一覧に出て、ダッシュボードの初回連絡の欄と人数から消える。継続フォローに変えると、また出る', function (UserRole $role) {
    EngineerLead::factory()->createOne(['name' => '別の人', 'created_at' => '2027-01-06 10:00:00']);
    $lead = leadWithStatus();
    leadStatusLogin($role);
    $detail = route('agent.engineers.leads.show', $lead);
    $listed = fn (): array => leadStatusTexts('/agent/engineers', '//section[h2="見込みエンジニア"]//tr[td[1]/a="山田 花子"]/td');
    $withLead = ['全部で2人です。エンジニアの一覧を見る', '山田 花子', '別の人'];

    expect(shownLeadStatus($lead))->toBe(['未判断'])
        ->and($listed())->toBe(['山田 花子', '未判断', '', 'hanako@example.com', '2027-01-05 10:00'])
        ->and(leadStatusDashboard())->toBe($withLead)
        ->and(leadStatusTexts($detail, '//section[h2="状態"]//a/@href'))->toBe([leadStatusUrl($lead)]);

    changeLeadStatus($lead, 'not_pursued');
    get($detail)->assertSee('状態を保存しました。');
    expect(shownLeadStatus($lead))->toBe(['見送り'])
        ->and($listed())->toBe(['山田 花子', '見送り', '', 'hanako@example.com', '2027-01-05 10:00'])
        ->and(leadStatusDashboard())->toBe(['全部で1人です。エンジニアの一覧を見る', '別の人']);

    changeLeadStatus($lead, 'follow_up');
    expect(shownLeadStatus($lead))->toBe(['継続フォロー'])
        ->and(leadStatusDashboard())->toBe($withLead);
})->with(['エージェント' => [UserRole::Agent], 'オーナー' => [UserRole::Owner]]);

test('[U1-2] どの状態からどの状態へも変えられ、ほかの項目は変わらない', function (string $from) {
    leadStatusLogin();
    $lead = leadWithStatus($from);
    $others = fn (): array => array_diff_key((array) DB::table('engineer_leads')->where('id', $lead->id)->sole(), ['status' => true, 'updated_at' => true]);
    $before = $others();

    foreach (LEAD_STATUS_LABELS as $to => $label) {
        $lead->forceFill(['status' => $from === 'undecided' ? null : $from])->save();
        expect(leadStatusTexts(leadStatusUrl($lead), '//option'))->toBe(array_values(LEAD_STATUS_LABELS))
            ->and(leadStatusTexts(leadStatusUrl($lead), '//option[@selected]'))->toBe([LEAD_STATUS_LABELS[$from]]);

        changeLeadStatus($lead, $to);
        expect(storedLeadStatus($lead))->toBe($to === 'undecided' ? null : $to)
            ->and(shownLeadStatus($lead))->toBe([$label]);
        // 渡したモデルに、前の値が残らないようにする
        $lead->refresh();
    }
    expect($others())->toBe($before);
})->with(array_keys(LEAD_STATUS_LABELS));

test('[U1-2] 初回連絡の後でも、正式登録済みでも、招待中でも変えられる', function (Closure $prepare) {
    $lead = leadWithStatus();
    $prepare($lead);
    leadStatusLogin();

    foreach (['not_pursued', 'ready_to_introduce', 'undecided'] as $key) {
        changeLeadStatus($lead, $key);
        expect(shownLeadStatus($lead))->toBe([LEAD_STATUS_LABELS[$key]]);
    }
})->with([
    '初回連絡の後' => [fn (EngineerLead $lead) => $lead->forceFill(['first_contacted_at' => '2027-01-06 10:00:00', 'first_contact_method' => 'phone'])->save()],
    '正式登録済み' => [fn (EngineerLead $lead) => Engineer::factory()->for($lead)->create()],
    '招待中' => [fn (EngineerLead $lead) => Invitation::factory()->createOne(['engineer_lead_id' => $lead->id])],
]);

test('[U1-2] 決めた値のほかを送ると、理由が出て変わらない', function (array $input) {
    /** @var array<string, mixed> $input */
    $lead = leadWithStatus('on_hold');
    leadStatusLogin();

    put(leadStatusUrl($lead), ['opened_status' => 'on_hold', ...$input])->assertRedirect(leadStatusUrl($lead));
    expect(leadStatusTexts(leadStatusUrl($lead), '//*[@role="alert"]'))->toBe(['状態は、選択肢から選んでください。'])
        ->and(storedLeadStatus($lead))->toBe('on_hold');
})->with([
    '知らない値' => [['status' => 'rejected']],
    '大文字' => [['status' => 'FOLLOW_UP']],
    '画面の表記' => [['status' => '見送り']],
    '空' => [['status' => '']],
    '配列' => [['status' => ['follow_up']]],
    '欄が無い' => [[]],
]);

test('[U1-3] ダッシュボードの初回連絡の欄に、未判断・継続フォロー・案件紹介可の人は出て、見送りと保留の人は出ない。初回連絡の済んだ人は、どの状態でも出ない', function () {
    foreach (array_keys(LEAD_STATUS_LABELS) as $key) {
        leadWithStatus($key, ['name' => $key, 'email' => "{$key}@example.com"]);
        leadWithStatus($key, ['name' => "連絡済み {$key}", 'email' => "contacted-{$key}@example.com", 'first_contacted_at' => '2027-01-06 10:00:00', 'first_contact_method' => 'phone']);
    }
    leadStatusLogin();

    expect(leadStatusDashboard())->toBe(['全部で3人です。エンジニアの一覧を見る', 'undecided', 'follow_up', 'ready_to_introduce']);
});

test('[U1-3] 招待中の人は、継続フォローでも出ない。招待が期限切れなら、継続フォローの人は初回連絡の記録が無ければまた出て、見送りと保留の人は出ない', function () {
    // 期限の切れていない招待がある人（招待中）と、期限の切れた招待がある人
    foreach (['招待中' => '2027-01-08 10:00:01', '期限切れ' => '2027-01-08 10:00:00'] as $invited => $expiresAt) {
        foreach (['undecided', 'follow_up', 'not_pursued', 'on_hold'] as $key) {
            $lead = leadWithStatus($key, ['name' => "{$invited} {$key}"]);
            Invitation::factory()->createOne(['engineer_lead_id' => $lead->id, 'expires_at' => $expiresAt]);
        }
    }
    $contacted = leadWithStatus('follow_up', ['name' => '期限切れ 連絡済み', 'first_contacted_at' => '2027-01-06 10:00:00', 'first_contact_method' => 'phone']);
    Invitation::factory()->createOne(['engineer_lead_id' => $contacted->id, 'expires_at' => '2027-01-08 10:00:00']);
    leadStatusLogin();

    expect(leadStatusDashboard())->toBe(['全部で2人です。エンジニアの一覧を見る', '期限切れ undecided', '期限切れ follow_up']);
});

test('[U1-3] 見送りと保留の人しかいなければ、「今日は対応不要です」が出る', function () {
    leadWithStatus('not_pursued');
    leadWithStatus('on_hold');
    leadStatusLogin();

    expect(leadStatusTexts('/agent', '/*'))->toBe(['ダッシュボード', '今日は対応不要です']);
});

test('[U1-4] 見送りにした人が同じメールアドレスでもう一度登録すると、重複の候補に、前の見込みの氏名・登録日時・状態・リンクが出る。前の状態は変わらず、送られた状態は入らない', function () {
    RegistrationForm::config();
    $before = leadWithStatus('not_pursued');
    post('/engineer-registration', RegistrationForm::input(['name' => '山田 はなこ', 'email' => 'hanako@example.com', 'status' => 'on_hold']))->assertSessionHasNoErrors();
    $again = EngineerLead::query()->where('name', '山田 はなこ')->sole();
    leadStatusLogin();
    $detail = route('agent.engineers.leads.show', $again);

    expect(leadStatusTexts($detail, '//section[h2="重複の候補"]//tr/*'))->toBe(['氏名', '登録日時', '状態', '山田 花子', '2027-01-05 10:00', '見送り'])
        ->and(leadStatusTexts($detail, '//section[h2="重複の候補"]//td/a/@href'))->toBe([route('agent.engineers.leads.show', $before)])
        ->and(shownLeadStatus($again))->toBe(['未判断'])
        ->and(storedLeadStatus($before))->toBe('not_pursued');
});

test('[U1-5] 見送りの見込みの詳細にも招待への入口が出て、招待を作れる', function () {
    $lead = leadWithStatus('not_pursued');
    leadStatusLogin();
    $invite = route('agent.engineers.leads.invitations.create', $lead);

    expect(leadStatusTexts(route('agent.engineers.leads.show', $lead), '//section[h2="正式登録"]//a/@href'))->toBe([$invite]);
    post($invite, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...InviteForm::key(get($invite)->assertOk())])->assertOk();
    expect(Invitation::query()->sole()->engineer_lead_id)->toBe($lead->id)
        ->and(storedLeadStatus($lead))->toBe('not_pursued');
});

test('[U1-5] 見送りでも、消せる見込みは消せて、招待中か正式登録済みなら消せない', function (?Closure $refer) {
    $lead = leadWithStatus('not_pursued');
    if ($refer !== null) {
        $refer($lead);
    }
    leadStatusLogin();
    $deletion = route('agent.engineers.leads.deletion.show', $lead);

    expect(leadStatusTexts(route('agent.engineers.leads.show', $lead), '//section[h2="登録の削除"]//a/@href'))->toBe($refer === null ? [$deletion] : []);
    delete($deletion)->assertRedirect($refer === null ? route('agent.engineers.index') : route('agent.engineers.leads.show', $lead));
    expect(EngineerLead::query()->count())->toBe($refer === null ? 0 : 1);
})->with([
    '消せる' => [null],
    '招待中' => [fn (EngineerLead $lead) => Invitation::factory()->createOne(['engineer_lead_id' => $lead->id])],
    '正式登録済み' => [fn (EngineerLead $lead) => Engineer::factory()->for($lead)->create()],
]);

test('[U1-6] 画面を開いた後に、別のエージェントが状態を変えていたら、上書きせず、今の状態が出る', function (string $opened, string $changed) {
    $lead = leadWithStatus($opened);
    $sato = leadStatusLogin();
    $sent = leadStatusTexts(leadStatusUrl($lead), '//input[@name="opened_status"]/@value')[0];

    leadStatusLogin();
    changeLeadStatus($lead, $changed);

    actingAs($sato);
    put(leadStatusUrl($lead), ['opened_status' => $sent, 'status' => 'ready_to_introduce'])->assertRedirect(route('agent.engineers.leads.show', $lead));
    $label = LEAD_STATUS_LABELS[$changed];
    expect(leadStatusTexts(route('agent.engineers.leads.show', $lead), '//*[@role="alert"] | //main//section[h2="状態"]//dd'))
        ->toBe(["画面を開いた後に、状態が変わっています。今の状態は「{$label}」です。今回の操作は反映していません。", $label])
        ->and(EngineerLeadDisplay::stateLabel($lead->refresh()))->toBe($label);
})->with([
    '未判断から変えられた' => ['undecided', 'on_hold'],
    '別の値に変えられた' => ['follow_up', 'not_pursued'],
    '未判断に戻された' => ['not_pursued', 'undecided'],
]);

test('[U1-6] 開いた時点の状態が送られないか、形が違えば、上書きしない', function (array $opened) {
    /** @var array<string, mixed> $opened */
    $lead = leadWithStatus();
    leadStatusLogin();

    put(leadStatusUrl($lead), [...$opened, 'status' => 'follow_up'])
        ->assertSessionHasErrors(['lead_status' => '画面を開いた時点の状態が送られなかったので、変わっていないかを確かめられません。今の状態は「未判断」です。今回の操作は反映していません。']);
    expect(storedLeadStatus($lead))->toBeNull();
})->with(['欄が無い' => [[]], '空' => [['opened_status' => '']], '配列' => [['opened_status' => ['undecided']]]]);

test('[U1-6] 入力の誤りで開き直しても、開いた時点の状態は最初のまま送り、間に入った変更を上書きせず、欄は今の状態を選ぶ', function (string $sent) {
    $lead = leadWithStatus();
    leadStatusLogin();

    // 選択肢に無い値を送り直しても、欄は先頭の「未判断」でなく、今の状態を選ぶ
    put(leadStatusUrl($lead), ['opened_status' => 'undecided', 'status' => $sent])->assertSessionHasErrors('status');
    $lead->forceFill(['status' => EngineerLeadStatus::OnHold])->save();
    expect(leadStatusTexts(leadStatusUrl($lead), '//input[@name="opened_status"]/@value | //main//dt[.="今の状態"]/following-sibling::dd | //main//option[@selected]'))->toBe(['保留', 'undecided', '保留']);
})->with(['空' => [''], '知らない値' => ['rejected']]);

test('[U1-6] 操作は、渡された見込みでなく、ロックして読み直した今の行と比べる', function () {
    $stale = leadWithStatus();
    EngineerLead::query()->findOrFail($stale->id)->forceFill(['status' => EngineerLeadStatus::OnHold])->save();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(fn () => (new SaveEngineerLeadStatus)->handle($stale, 'undecided', EngineerLeadStatus::FollowUp))->toThrow(EngineerLeadStatusChangedException::class)
        ->and($queries)->toHaveCount(1)
        ->and($queries[0])->toEndWith('for update')
        ->and(storedLeadStatus($stale))->toBe('on_hold');
});

test('入力の誤りで戻る前に、別の見込みの状態の画面を開いても、前の人の入力と誤りは出ず、その人の今の値で開く', function () {
    $failed = leadWithStatus('follow_up');
    $opened = leadWithStatus('on_hold');
    leadStatusLogin();

    put(leadStatusUrl($failed), ['opened_status' => 'follow_up', 'status' => ''])->assertRedirect(leadStatusUrl($failed));
    expect(leadStatusTexts(leadStatusUrl($opened), '//input[@name="opened_status"]/@value | //main//option[@selected]/@value | //main//*[@role="alert"]'))
        ->toBe(['on_hold', 'on_hold']);
});

test('[U1-7] 状態の画面と操作は、エンジニア（本人も）とクライアント担当者には id の有無によらず 403、未ログインは /login へ送り、変えない', function () {
    $lead = leadWithStatus();
    Engineer::factory()->for($lead)->create();
    $urls = [leadStatusUrl($lead), route('agent.engineers.leads.state.edit', $lead->id + 1000)];
    $input = ['opened_status' => 'undecided', 'status' => 'on_hold'];

    foreach ($urls as $url) {
        get($url)->assertRedirect('/login');
        put($url, $input)->assertRedirect('/login');
    }
    foreach ([User::query()->where('role', UserRole::Engineer)->sole(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        foreach ($urls as $url) {
            get($url)->assertForbidden();
            put($url, $input)->assertForbidden();
        }
    }
    expect(storedLeadStatus($lead))->toBeNull();

    leadStatusLogin();
    get($urls[1])->assertNotFound();
    put($urls[1], $input)->assertNotFound();
});

test('[U1-7] Policy の update が拒否すると、エージェントでも状態の画面と操作は 403', function () {
    $lead = leadWithStatus();
    leadStatusLogin();
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof EngineerLead ? false : null);

    get(leadStatusUrl($lead))->assertForbidden();
    put(leadStatusUrl($lead), ['opened_status' => 'undecided', 'status' => 'on_hold'])->assertForbidden();
    expect(storedLeadStatus($lead))->toBeNull();
});

test('[U1-8] 状態は、決めた4つの値と空のほかを DB が拒否する', function (string $value) {
    $lead = leadWithStatus();

    expect(fn () => DB::table('engineer_leads')->where('id', $lead->id)->update(['status' => $value]))
        ->toThrow(QueryException::class, 'engineer_leads_status_check');
})->with(['undecided', 'Follow_up', 'on_hold ', '']);

test('状態は、一括代入できない', function () {
    expect(fn () => (new EngineerLead)->fill(['status' => 'on_hold']))->toThrow(MassAssignmentException::class);
});

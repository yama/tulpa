<?php

use App\Actions\SaveInterviewSchedule;
use App\Actions\SaveNextActionDate;
use App\Enums\UserRole;
use App\Exceptions\EngineerLeadNotSavedException;
use App\Exceptions\EngineerLeadRecordChangedException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 初回面談の候補日時・確定日時と、次のアクション期日（ExecPlan 029 U2。access-control-and-roles.md「6.11」、open-questions.md「2.16」）。
// テストの名前の先頭の [U2-n] は、受け入れ条件の [U2] の n 行目。前からある行とマイグレーションは EngineerLeadMigrationTest

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-01-08 10:00:00')));

const LEAD_CANDIDATES = '1/12 午後、1/14 10時から';

/** 2つの記録の、画面のルートの途中の名前・隠し欄・詳細の見出し・誤りの名前 */
const LEAD_RECORDS = ['面談' => ['interview', 'opened_interview', '初回面談', 'lead_interview'], '期日' => ['next-action', 'opened_next_action', '次のアクション期日', 'lead_next_action']];

/**
 * 本文の枠の中の、XPath に当たる要素の文字（空白をまとめる。並び順）
 *
 * @return list<string>
 */
function leadRecordTexts(string $url, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function leadRecordLogin(UserRole $role = UserRole::Agent): User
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
function leadToInterview(array $attributes = []): EngineerLead
{
    return EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'created_at' => '2027-01-05 10:00:00', ...$attributes]);
}

function leadRecordUrl(EngineerLead $lead, string $screen): string
{
    return route("agent.engineers.leads.{$screen}.edit", $lead);
}

/**
 * DB に保存されている、候補日時・確定日時・期日
 *
 * @return array{mixed, mixed, mixed}
 */
function storedLeadRecord(EngineerLead $lead): array
{
    $row = (array) DB::table('engineer_leads')->where('id', $lead->id)->sole();

    return [$row['interview_candidates'], $row['interview_scheduled_at'], $row['next_action_on']];
}

/**
 * 画面を開き、出ている隠し欄のまま送る
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function sendLeadRecord(EngineerLead $lead, string $record, array $input): TestResponse
{
    [$screen, $openedField] = LEAD_RECORDS[$record];
    $url = leadRecordUrl($lead, $screen);

    return put($url, [$openedField => leadRecordTexts($url, "//input[@name='{$openedField}']/@value")[0] ?? '', ...$input]);
}

/**
 * 詳細の、その見出しの節に出ている値
 *
 * @return list<string>
 */
function shownLeadRecord(EngineerLead $lead, string $heading): array
{
    return leadRecordTexts(route('agent.engineers.leads.show', $lead), "//section[h2='{$heading}']//dd");
}

/**
 * 一覧の見込みエンジニアの、氏名 => 期日
 *
 * @return array<string, string>
 */
function listedNextActions(): array
{
    $section = '//section[h2="見込みエンジニア"]';
    expect(leadRecordTexts('/agent/engineers', "{$section}//th[3]"))->toBe(['次のアクション期日']);

    return array_combine(leadRecordTexts('/agent/engineers', "{$section}//tr/td[1]//a"), leadRecordTexts('/agent/engineers', "{$section}//tr/td[3]"));
}

test('[U2-1] 候補日時と期日を入れると詳細に、期日は一覧にも出る。確定日時を入れて期日を空にすると、詳細に確定日時が出て、一覧の期日は空になる', function (UserRole $role) {
    $lead = leadToInterview();
    leadRecordLogin($role);
    $detail = route('agent.engineers.leads.show', $lead);
    expect(shownLeadRecord($lead, '初回面談'))->toBe(['記録なし', '記録なし'])
        ->and(shownLeadRecord($lead, '次のアクション期日'))->toBe(['記録なし'])
        ->and(leadRecordTexts($detail, '//section[h2="初回面談" or h2="次のアクション期日"]//a/@href'))->toBe([leadRecordUrl($lead, 'interview'), leadRecordUrl($lead, 'next-action')])
        ->and(listedNextActions())->toBe(['山田 花子' => '']);

    sendLeadRecord($lead, '面談', ['interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => ''])->assertRedirect($detail)->assertSessionHasNoErrors();
    get($detail)->assertSee('面談の日時を保存しました。');
    sendLeadRecord($lead, '期日', ['next_action_on' => '2027-01-08'])->assertRedirect($detail)->assertSessionHasNoErrors();
    get($detail)->assertSee('次のアクション期日を保存しました。');
    expect(shownLeadRecord($lead, '初回面談'))->toBe([LEAD_CANDIDATES, '記録なし'])
        ->and(shownLeadRecord($lead, '次のアクション期日'))->toBe(['2027-01-08'])
        ->and(listedNextActions())->toBe(['山田 花子' => '2027-01-08']);

    sendLeadRecord($lead, '面談', ['interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => '2027-01-14T10:00'])->assertSessionHasNoErrors();
    sendLeadRecord($lead, '期日', ['next_action_on' => ''])->assertSessionHasNoErrors();
    get($detail)->assertSee('次のアクション期日を空にしました。');
    expect(shownLeadRecord($lead, '初回面談'))->toBe([LEAD_CANDIDATES, '2027-01-14 10:00'])
        ->and(shownLeadRecord($lead, '次のアクション期日'))->toBe(['記録なし'])
        ->and(listedNextActions())->toBe(['山田 花子' => '']);
})->with(['エージェント' => [UserRole::Agent], 'オーナー' => [UserRole::Owner]]);

test('[U2-2] 期日が昨日・今日・明日のどれでも、一覧・詳細・期日の画面に同じ形で日付だけが出て、遅れを責める語も日数も出ない', function () {
    $dates = ['昨日の人' => '2027-01-07', '今日の人' => '2027-01-08', '明日の人' => '2027-01-09'];
    $leads = [];
    foreach ($dates as $name => $date) {
        $leads[$date] = leadToInterview(['name' => $name, 'email' => "{$date}@example.com", 'next_action_on' => $date]);
    }
    leadRecordLogin();
    // 日付のほかは、3人とも同じ HTML になること（強める色も、文の違いも無い）
    $cells = function (string $url, string $path): array {
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.get($url)->assertOk()->getContent(), LIBXML_NOERROR);
        $html = [];
        foreach ((new DOMXPath($document))->query($path) ?: [] as $node) {
            $html[] = $node instanceof DOMNode ? (string) $document->saveHTML($node) : '';
        }

        return $html;
    };

    expect(listedNextActions())->toBe($dates)
        ->and($cells('/agent/engineers', '//section[h2="見込みエンジニア"]//tr/td[3]'))->toBe(array_map(fn (string $date): string => "<td>{$date}</td>", array_values($dates)));
    $sections = [];
    foreach ($leads as $date => $lead) {
        expect(shownLeadRecord($lead, '次のアクション期日'))->toBe([$date]);
        $sections[] = str_replace([$date, "/{$lead->id}/"], ['日付', '/id/'], implode('', $cells(route('agent.engineers.leads.show', $lead), '//section[h2="次のアクション期日"]')));
    }
    expect(array_unique($sections))->toHaveCount(1);

    foreach (['/agent/engineers', ...array_merge(...array_map(fn (EngineerLead $lead): array => [route('agent.engineers.leads.show', $lead), leadRecordUrl($lead, 'next-action')], array_values($leads)))] as $url) {
        $text = implode(' ', leadRecordTexts($url, ''));
        foreach (['遅れ', '超過', '期限切れ', '至急', '未対応'] as $word) {
            expect($text)->not->toContain($word);
        }
        expect($text)->not->toMatch('/\d+\s*日(前|経過|過ぎ|後)/u');
    }
});

test('[U2-2] 期日のある人が増えても、一覧の問い合わせの数は変わらない', function () {
    $agent = leadRecordLogin();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 10] as $added) {
        EngineerLead::factory()->count($added)->create(['next_action_on' => '2027-01-08']);
        actingAs(User::query()->findOrFail($agent->id));
        $count = 0;
        get('/agent/engineers')->assertOk();
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
});

test('[U2-3] 期日が今日以前の人がいても、ダッシュボードの表示は変わらない', function () {
    $contacted = leadToInterview(['name' => '連絡済みの人', 'first_contacted_at' => '2027-01-06 10:00:00', 'first_contact_method' => 'phone']);
    $waiting = leadToInterview(['name' => '未実施の人', 'status' => 'on_hold']);
    leadRecordLogin();
    $dashboard = fn (): array => leadRecordTexts('/agent', '/*');
    expect($dashboard())->toBe(['ダッシュボード', '今日は対応不要です']);

    foreach (['2027-01-07', '2027-01-08'] as $date) {
        EngineerLead::query()->update(['next_action_on' => $date]);
        expect($dashboard())->toBe(['ダッシュボード', '今日は対応不要です']);
    }

    // ほかに出るものがあるときも、期日の有無で変わらない
    $waiting->forceFill(['status' => null])->save();
    $with = $dashboard();
    EngineerLead::query()->update(['next_action_on' => null]);
    expect($dashboard())->toBe($with)
        ->and(implode(' ', $with))->toContain('未実施の人')
        ->and(implode(' ', $with))->not->toContain($contacted->name)
        ->and(implode(' ', $with))->not->toContain('期日');
});

test('[U2-4] 確定日時は、今より前でも後でも入れられ、候補日時・確定日時・期日は、どれも空に戻せる', function (string $scheduledAt) {
    $lead = leadToInterview();
    leadRecordLogin();

    sendLeadRecord($lead, '面談', ['interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => $scheduledAt])->assertSessionHasNoErrors();
    sendLeadRecord($lead, '期日', ['next_action_on' => '2026-12-31'])->assertSessionHasNoErrors();
    expect(storedLeadRecord($lead))->toBe([LEAD_CANDIDATES, str_replace('T', ' ', $scheduledAt).':00', '2026-12-31'])
        // 開き直すと、今の値が欄に入っている
        ->and(leadRecordTexts(leadRecordUrl($lead, 'interview'), '//textarea | //main//input[@name="interview_scheduled_at"]/@value'))->toBe([LEAD_CANDIDATES, $scheduledAt])
        ->and(leadRecordTexts(leadRecordUrl($lead, 'next-action'), '//input[@name="next_action_on"]/@value'))->toBe(['2026-12-31']);

    sendLeadRecord($lead, '面談', ['interview_candidates' => '', 'interview_scheduled_at' => $scheduledAt])->assertSessionHasNoErrors();
    expect(storedLeadRecord($lead)[0])->toBeNull();
    sendLeadRecord($lead, '面談', ['interview_candidates' => '', 'interview_scheduled_at' => ''])->assertSessionHasNoErrors();
    sendLeadRecord($lead, '期日', ['next_action_on' => ''])->assertSessionHasNoErrors();
    expect(storedLeadRecord($lead))->toBe([null, null, null]);
})->with(['今より前' => ['2027-01-07T09:00'], '今より後' => ['2027-01-14T10:00']]);

test('[U2-4] 面談の入力の誤りは、理由が出て記録されず、ほかの入力は残る', function (array $input, string $field, string $message) {
    /** @var array<string, mixed> $input */
    $lead = leadToInterview(['interview_candidates' => '前の候補']);
    leadRecordLogin();
    $url = leadRecordUrl($lead, 'interview');
    $sent = ['interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => '2027-01-14T10:00', ...$input];

    sendLeadRecord($lead, '面談', $sent)->assertRedirect($url);
    // 直前の入力は1回だけ戻るので、1回で読む
    $shown = leadRecordTexts($url, '//*[@role="alert"] | //main//textarea | //main//input[@name="interview_scheduled_at"]/@value');
    $strings = array_filter(array_values($sent), is_string(...));
    expect($shown)->toEqualCanonicalizing([$message, ...$strings, ...array_fill(0, 2 - count($strings), '')])
        ->and(leadRecordTexts(route('agent.engineers.leads.show', $lead), "//*[@id='error-{$field}']"))->toBe([])
        ->and(storedLeadRecord($lead))->toBe(['前の候補', null, null]);
})->with([
    '候補が上限を超える' => [['interview_candidates' => str_repeat('あ', 501)], 'interview_candidates', '面談の候補日時は 500 文字以内で入力してください。'],
    '候補が配列' => [['interview_candidates' => ['a']], 'interview_candidates', '面談の候補日時は文字で入力してください。'],
    '確定日時の形が違う' => [['interview_scheduled_at' => '2027/01/14 10:00'], 'interview_scheduled_at', '面談の確定日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。'],
    '確定日時が無い日' => [['interview_scheduled_at' => '2027-02-30T10:00'], 'interview_scheduled_at', '面談の確定日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。'],
    '確定日時が DB の扱えない年' => [['interview_scheduled_at' => '0001-01-01T10:00'], 'interview_scheduled_at', '面談の確定日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。'],
    '確定日時が配列' => [['interview_scheduled_at' => ['2027-01-14T10:00']], 'interview_scheduled_at', '面談の確定日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。'],
]);

test('[U2-4] 期日の入力の誤りは、理由が出て記録されず、欄の無い送信で空にしない', function (array $input) {
    /** @var array<string, mixed> $input */
    $lead = leadToInterview(['interview_candidates' => LEAD_CANDIDATES, 'next_action_on' => '2027-01-20']);
    leadRecordLogin();
    $url = leadRecordUrl($lead, 'next-action');

    sendLeadRecord($lead, '期日', $input)->assertRedirect($url);
    $value = $input['next_action_on'] ?? '';
    expect(leadRecordTexts($url, '//*[@role="alert"] | //main//input[@name="next_action_on"]/@value'))->toEqualCanonicalizing(['次のアクション期日は日付（例: 2027-04-01）で入力してください。', is_string($value) ? $value : ''])
        ->and(storedLeadRecord($lead))->toBe([LEAD_CANDIDATES, null, '2027-01-20']);

    // 面談も、欄の無い送信で空にしない
    sendLeadRecord($lead, '面談', [])->assertSessionHasErrors(['interview_candidates', 'interview_scheduled_at']);
    expect(storedLeadRecord($lead))->toBe([LEAD_CANDIDATES, null, '2027-01-20']);
})->with([
    '形が違う' => [['next_action_on' => '2027/01/08']],
    '無い日' => [['next_action_on' => '2027-02-30']],
    '日時' => [['next_action_on' => '2027-01-08T10:00']],
    'DB の扱えない年' => [['next_action_on' => '0001-01-01']],
    '配列' => [['next_action_on' => ['2027-01-08']]],
    '欄が無い' => [[]],
]);

test('[U2-4] 候補日時は、改行を1文字と数えて、上限ちょうどまで入れられる', function () {
    $lead = leadToInterview();
    leadRecordLogin();

    sendLeadRecord($lead, '面談', ['interview_candidates' => str_repeat('あ', 249)."\r\n".str_repeat('い', 250), 'interview_scheduled_at' => ''])->assertSessionHasNoErrors();
    expect(storedLeadRecord($lead)[0])->toBe(str_repeat('あ', 249)."\n".str_repeat('い', 250));
});

test('[U2-5] 面談と期日は、どの状態でも記録でき、状態は変わらない', function (?string $status) {
    $lead = leadToInterview(['status' => $status]);
    leadRecordLogin();

    sendLeadRecord($lead, '面談', ['interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => '2027-01-14T10:00'])->assertSessionHasNoErrors();
    sendLeadRecord($lead, '期日', ['next_action_on' => '2027-01-08'])->assertSessionHasNoErrors();
    expect(storedLeadRecord($lead))->toBe([LEAD_CANDIDATES, '2027-01-14 10:00:00', '2027-01-08'])
        ->and($lead->refresh()->status?->value)->toBe($status);
})->with([null, 'follow_up', 'ready_to_introduce', 'not_pursued', 'on_hold']);

test('[U2-5] 正式登録済みの見込みでは、面談は記録できる。期日は新しく入れられず、入れる入口も出ない', function () {
    $lead = leadToInterview();
    Engineer::factory()->for($lead)->create();
    leadRecordLogin();
    $detail = route('agent.engineers.leads.show', $lead);

    sendLeadRecord($lead, '面談', ['interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => '2027-01-14T10:00'])->assertSessionHasNoErrors();
    expect(shownLeadRecord($lead, '初回面談'))->toBe([LEAD_CANDIDATES, '2027-01-14 10:00'])
        ->and(leadRecordTexts($detail, '//section[h2="次のアクション期日"]//p'))->toBe(['正式登録済みなので、期日は入れられません。'])
        ->and(leadRecordTexts($detail, '//section[h2="次のアクション期日"]//a'))->toBe([]);
    get(leadRecordUrl($lead, 'next-action'))->assertRedirect($detail);

    put(leadRecordUrl($lead, 'next-action'), ['opened_next_action' => 'none', 'next_action_on' => '2027-01-08'])->assertRedirect($detail);
    expect(leadRecordTexts($detail, '//*[@role="alert"]'))->toBe(['正式登録済みなので、次のアクション期日は、入れることも変えることもできません。前から入っている期日を空にすることはできます。今回の操作は反映していません。'])
        ->and(storedLeadRecord($lead)[2])->toBeNull();
});

test('[U2-5] 正式登録済みの見込みに前から入っている期日は、詳細に出て、別の日に変えられず、空にできる', function () {
    $lead = leadToInterview(['next_action_on' => '2027-01-20']);
    Engineer::factory()->for($lead)->create();
    leadRecordLogin();
    $screen = leadRecordUrl($lead, 'next-action');
    expect(shownLeadRecord($lead, '次のアクション期日'))->toBe(['2027-01-20'])
        ->and(leadRecordTexts(route('agent.engineers.leads.show', $lead), '//section[h2="次のアクション期日"]//a/@href'))->toBe([$screen])
        ->and(leadRecordTexts($screen, '//button'))->toBe(['期日を空にする'])
        ->and(leadRecordTexts($screen, '//input[@type="date"]'))->toBe([]);

    sendLeadRecord($lead, '期日', ['next_action_on' => '2027-01-21'])->assertSessionHasErrors('lead_next_action');
    expect(storedLeadRecord($lead)[2])->toBe('2027-01-20');

    // 画面のボタンが送る値のまま
    sendLeadRecord($lead, '期日', ['next_action_on' => leadRecordTexts($screen, '//input[@name="next_action_on"]/@value')[0]])->assertSessionHasNoErrors();
    expect(storedLeadRecord($lead)[2])->toBeNull();
});

test('[U2-5] 期日の画面を開いた後に正式登録されていても、期日は入らない', function () {
    $lead = leadToInterview();
    leadRecordLogin();
    get(leadRecordUrl($lead, 'next-action'))->assertOk();
    Engineer::factory()->for($lead)->create();

    put(leadRecordUrl($lead, 'next-action'), ['opened_next_action' => 'none', 'next_action_on' => '2027-01-08'])->assertSessionHasErrors('lead_next_action');
    expect(storedLeadRecord($lead)[2])->toBeNull();
});

test('[U2-6] 保存の途中で DB の例外が起きると、記録できたとは出ず、値は変わらず、ログ・例外の文・トレース・元の例外のどれにも入力が無い', function (string $record, array $input, array $secrets) {
    /** @var array<string, string> $input */
    /** @var list<string> $secrets */
    $lead = leadToInterview();
    leadRecordLogin();
    [$screen, $openedField] = LEAD_RECORDS[$record];
    $opened = leadRecordTexts(leadRecordUrl($lead, $screen), "//input[@name='{$openedField}']/@value")[0];
    // 本番と同じ、詳しい誤りを出さない画面で見る
    config(['app.debug' => false]);
    // 保存の問い合わせだけを、送った値の入った QueryException で失敗させる
    EngineerLead::resolveConnection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_starts_with($query, 'update `engineer_leads`')) {
            DB::update(str_replace('`engineer_leads`', '`missing_table`', $query), $bindings);
        }
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => put(leadRecordUrl($lead, $screen), [$openedField => $opened, ...$input]));

    $response->assertInternalServerError()->assertSessionMissing('notice');
    expect($log)->toContain('見込みエンジニアを保存できなかった（SQLSTATE: ')
        // トレースの引数が残る設定で見ていること（ほかの引数は出ている）
        ->toContain('Object(App\\Models\\EngineerLead)')
        ->and(storedLeadRecord($lead))->toBe([null, null, null]);
    foreach ($secrets as $secret) {
        expect($log)->not->toContain($secret)
            ->and((string) $response->getContent())->not->toContain($secret);
    }
})->with([
    // トレースの引数は先頭の15バイトまでなので、短い語にする
    '面談' => ['面談', ['interview_candidates' => 'Kouho 1/12', 'interview_scheduled_at' => '2031-03-14T10:00'], ['Kouho', '2031-03-14']],
    '期日' => ['期日', ['next_action_on' => '2031-03-15'], ['2031-03-15']],
]);

test('[U2-6] 操作が投げる例外は、元の例外を持たない', function () {
    $lead = leadToInterview();
    EngineerLead::resolveConnection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_starts_with($query, 'update `engineer_leads`')) {
            DB::update(str_replace('`engineer_leads`', '`missing_table`', $query), $bindings);
        }
    });

    foreach ([
        fn () => (new SaveInterviewSchedule)->handle($lead, SaveInterviewSchedule::openedKey($lead), 'Kouho', null),
        fn () => (new SaveNextActionDate)->handle($lead, 'none', CarbonImmutable::parse('2031-03-15')),
    ] as $save) {
        try {
            $save();
            $thrown = null;
        } catch (EngineerLeadNotSavedException $exception) {
            $thrown = $exception;
        }
        expect($thrown)->toBeInstanceOf(EngineerLeadNotSavedException::class)
            ->and($thrown?->getPrevious())->toBeNull();
    }
});

test('面談と期日は、見込みを配列や JSON にしても出ない', function () {
    $lead = leadToInterview(['interview_candidates' => 'Kouho', 'interview_scheduled_at' => '2031-03-14 10:00:00', 'next_action_on' => '2031-03-15'])->refresh();

    expect($lead->toJson())->toContain('hanako@example.com')
        ->and($lead->toJson())->not->toContain('Kouho')
        ->and($lead->toJson())->not->toContain('2031-03')
        ->and(array_intersect(['interview_candidates', 'interview_scheduled_at', 'next_action_on'], array_keys($lead->toArray())))->toBe([]);
});

test('[U2-7] タグと URL を含む候補日時が、詳細で文字として出て、リンクにならない', function () {
    $text = '<b>1/12</b> https://example.com/calendar';
    $lead = leadToInterview(['interview_candidates' => $text]);
    leadRecordLogin();
    $detail = route('agent.engineers.leads.show', $lead);

    get($detail)->assertSee($text)->assertDontSee('<b>', false);
    expect(shownLeadRecord($lead, '初回面談')[0])->toBe($text)
        ->and(leadRecordTexts($detail, '//section[h2="初回面談"]//a/@href'))->toBe([leadRecordUrl($lead, 'interview')])
        ->and(leadRecordTexts(leadRecordUrl($lead, 'interview'), '//textarea'))->toBe([$text]);
});

test('[U2-8] 画面を開いた後に、別のエージェントが同じ記録を変えていたら、上書きせず、今の値が出る', function (string $record, array $before, array $changed, array $input, array $shown) {
    /** @var array<string, mixed> $before */
    /** @var array<string, string> $changed */
    /** @var array<string, string> $input */
    $lead = leadToInterview($before);
    [$screen, $openedField, $heading] = LEAD_RECORDS[$record];
    $url = leadRecordUrl($lead, $screen);
    $sato = leadRecordLogin();
    $opened = leadRecordTexts($url, "//input[@name='{$openedField}']/@value")[0];

    leadRecordLogin();
    sendLeadRecord($lead, $record, $changed)->assertSessionHasNoErrors();
    $stored = storedLeadRecord($lead);

    actingAs($sato);
    $detail = route('agent.engineers.leads.show', $lead);
    put($url, [$openedField => $opened, ...$input])->assertRedirect($detail);
    expect(leadRecordTexts($detail, "//*[@role='alert'] | //main//section[h2='{$heading}']//dd"))
        ->toBe(["画面を開いた後に、「{$heading}」の記録が変わっています。今の値は、下の「{$heading}」に出ています。今回の操作は反映していません。", ...$shown])
        ->and(storedLeadRecord($lead))->toBe($stored);
})->with([
    '候補が入れられた' => ['面談', [], ['interview_candidates' => '1/20', 'interview_scheduled_at' => ''], ['interview_candidates' => '1/12', 'interview_scheduled_at' => ''], ['1/20', '記録なし']],
    '確定日時だけが変えられた' => ['面談', ['interview_candidates' => '1/20', 'interview_scheduled_at' => '2027-01-20 10:00:00'], ['interview_candidates' => '1/20', 'interview_scheduled_at' => '2027-01-20T11:00'], ['interview_candidates' => '', 'interview_scheduled_at' => ''], ['1/20', '2027-01-20 11:00']],
    '期日が入れられた' => ['期日', [], ['next_action_on' => '2027-01-20'], ['next_action_on' => '2027-01-08'], ['2027-01-20']],
    '期日が空にされた' => ['期日', ['next_action_on' => '2027-01-20'], ['next_action_on' => ''], ['next_action_on' => '2027-01-08'], ['記録なし']],
]);

test('[U2-8] 面談と期日と状態は、別の人が別のものを変えていても、互いに断らない', function () {
    $lead = leadToInterview();
    leadRecordLogin();
    $opened = leadRecordTexts(leadRecordUrl($lead, 'interview'), '//input[@name="opened_interview"]/@value')[0];
    sendLeadRecord($lead, '期日', ['next_action_on' => '2027-01-20'])->assertSessionHasNoErrors();
    EngineerLead::query()->whereKey($lead->id)->update(['status' => 'on_hold']);

    put(leadRecordUrl($lead, 'interview'), ['opened_interview' => $opened, 'interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => ''])->assertSessionHasNoErrors();
    expect(storedLeadRecord($lead))->toBe([LEAD_CANDIDATES, null, '2027-01-20'])
        ->and($lead->refresh()->status?->value)->toBe('on_hold');
});

test('[U2-8] 開いた時点の記録が送られないか、形が違えば、上書きしない', function (string $record, mixed $opened) {
    $lead = leadToInterview();
    leadRecordLogin();
    [$screen, $openedField, $heading, $error] = LEAD_RECORDS[$record];

    put(leadRecordUrl($lead, $screen), [$openedField => $opened, 'interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => '', 'next_action_on' => '2027-01-08'])
        ->assertSessionHasErrors([$error => "画面を開いた時点の記録が送られなかったので、変わっていないかを確かめられません。今の値は、下の「{$heading}」に出ています。今回の操作は反映していません。"]);
    expect(storedLeadRecord($lead))->toBe([null, null, null]);
})->with(['面談', '期日'])->with(['空' => [''], '配列' => [['none']]]);

test('[U2-8] 入力の誤りで開き直しても、開いた時点の記録は最初のまま送る', function (string $record, array $input) {
    /** @var array<string, string> $input */
    $lead = leadToInterview();
    leadRecordLogin();
    [$screen, $openedField] = LEAD_RECORDS[$record];
    $path = "//input[@name='{$openedField}']/@value";
    $opened = leadRecordTexts(leadRecordUrl($lead, $screen), $path);

    sendLeadRecord($lead, $record, $input)->assertRedirect(leadRecordUrl($lead, $screen));
    $lead->forceFill(['interview_candidates' => '1/20', 'next_action_on' => '2027-01-20'])->save();
    expect(leadRecordTexts(leadRecordUrl($lead, $screen), $path))->toBe($opened);
})->with([
    '面談' => ['面談', ['interview_candidates' => '', 'interview_scheduled_at' => 'x']],
    '期日' => ['期日', ['next_action_on' => 'x']],
]);

test('[U2-8] 操作は、渡された見込みでなく、ロックして読み直した今の行と比べる', function () {
    $stale = leadToInterview()->refresh();
    EngineerLead::query()->findOrFail($stale->id)->forceFill(['interview_candidates' => '1/20', 'next_action_on' => '2027-01-20'])->save();
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(fn () => (new SaveInterviewSchedule)->handle($stale, SaveInterviewSchedule::openedKey($stale), '1/12', null))->toThrow(EngineerLeadRecordChangedException::class)
        ->and(fn () => (new SaveNextActionDate)->handle($stale, SaveNextActionDate::openedKey($stale), CarbonImmutable::parse('2027-01-08')))->toThrow(EngineerLeadRecordChangedException::class)
        ->and($queries)->toHaveCount(2)
        ->and($queries[0])->toEndWith('for update')
        ->and($queries[1])->toEndWith('for update')
        ->and(storedLeadRecord($stale))->toBe(['1/20', null, '2027-01-20']);
});

test('入力の誤りで戻る前に、別の見込みの同じ画面を開いても、前の人の入力と誤りは出ず、その人の今の値で開く', function () {
    $failed = leadToInterview();
    $opened = leadToInterview(['interview_candidates' => 'その人の候補', 'next_action_on' => '2027-01-20']);
    leadRecordLogin();

    sendLeadRecord($failed, '面談', ['interview_candidates' => '前の人の候補', 'interview_scheduled_at' => 'x'])->assertRedirect(leadRecordUrl($failed, 'interview'));
    expect(leadRecordTexts(leadRecordUrl($opened, 'interview'), '//textarea | //main//input[@name="interview_scheduled_at" or @name="opened_interview"]/@value | //main//*[@role="alert"]'))
        ->toBe([SaveInterviewSchedule::openedKey($opened->refresh()), 'その人の候補', '']);

    sendLeadRecord($failed, '期日', ['next_action_on' => 'x'])->assertRedirect(leadRecordUrl($failed, 'next-action'));
    expect(leadRecordTexts(leadRecordUrl($opened, 'next-action'), '//input[@name="next_action_on" or @name="opened_next_action"]/@value | //main//*[@role="alert"]'))
        ->toBe(['2027-01-20', '2027-01-20']);
});

test('[U2-9] 面談と期日の画面と操作は、エンジニア（本人も）とクライアント担当者には id の有無によらず 403、未ログインは /login へ送り、変えない', function () {
    $lead = leadToInterview();
    Engineer::factory()->for($lead)->create();
    $urls = [];
    foreach (['interview', 'next-action'] as $screen) {
        array_push($urls, leadRecordUrl($lead, $screen), route("agent.engineers.leads.{$screen}.edit", $lead->id + 1000));
    }
    $input = ['opened_interview' => SaveInterviewSchedule::openedKey($lead->refresh()), 'opened_next_action' => 'none', 'interview_candidates' => LEAD_CANDIDATES, 'interview_scheduled_at' => '', 'next_action_on' => '2027-01-08'];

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
    expect(storedLeadRecord($lead))->toBe([null, null, null]);

    leadRecordLogin();
    foreach ([$urls[1], $urls[3]] as $missing) {
        get($missing)->assertNotFound();
        put($missing, $input)->assertNotFound();
    }
});

test('[U2-9] Policy の update が拒否すると、エージェントでも面談と期日の画面と操作は 403', function (string $screen) {
    $lead = leadToInterview();
    leadRecordLogin();
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'update' && ($arguments[0] ?? null) instanceof EngineerLead ? false : null);

    get(leadRecordUrl($lead, $screen))->assertForbidden();
    put(leadRecordUrl($lead, $screen), ['opened_next_action' => 'none', 'next_action_on' => '2027-01-08'])->assertForbidden();
    expect(storedLeadRecord($lead))->toBe([null, null, null]);
})->with(['interview', 'next-action']);

test('面談と期日は、一括代入できない', function (string $column) {
    expect(fn () => (new EngineerLead)->fill([$column => null]))->toThrow(MassAssignmentException::class);
})->with(['interview_candidates', 'interview_scheduled_at', 'next_action_on']);

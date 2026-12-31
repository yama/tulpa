<?php

use App\Actions\WriteInterviewNote;
use App\Enums\EngineerLeadStatus;
use App\Enums\FirstContactMethod;
use App\Enums\InterviewReminderMode;
use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\InterviewSupplement;
use App\Models\SkillSheet;
use App\Models\User;
use App\Services\OwnEngineerLead;
use App\View\EngineerLeadDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\InviteForm;
use Tests\Support\NarrowSelect;
use Tests\Support\PolicyProbe;
use Tests\Support\RegistrationForm;
use Tests\Support\SessionClient;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// 正式登録したエンジニアが、プロフィールで、自分が登録フォームで送った内容だけを読む（ExecPlan 034 U1。access-control-and-roles.md「6.16」、
// open-questions.md「2.21」）。テストの名前の先頭の [U1-n] は、受け入れ条件の [U1] の n 行目。本人の EngineerLead の view が 404 のままなことは EngineerPolicyTest

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo'));
    Storage::fake(EngineerLeadFile::DISK);
});

const SUBMITTED_HEADING = '登録フォームで送った内容';

/** 担当者の画面の、本人に見せていないことの文 */
const SUBMITTED_NOT_SHOWN = '登録フォームのメールアドレスと、正式登録した人のメールアドレスが違うので、登録内容は本人に見せていません。';

/** 本人の画面に出る項目（項目の名前 => 値） */
const SUBMITTED_ITEMS = [
    '氏名' => '山田 花子',
    'メールアドレス' => 'hanako@example.com',
    '居住地' => '東京都',
    '経験年数' => '8年',
    '登録時のスキル' => 'PHP、Laravel',
    '希望する働き方' => '週4日',
    '自由記述メモ' => '水曜は連絡が遅れます',
];

/** 本人に見せない値（値の名前 => 画面での書き方のどれか）。submittedLead() と submittedHidden() が作る */
const SUBMITTED_SECRETS = [
    '状態' => ['保留', 'on_hold'],
    '面談メモ' => ['設計の経験が長い', '面談メモ'],
    '面談の確定日時' => ['2027-01-14', '2027/01/14', '1月14日'],
    '面談の候補日時' => ['候補は火曜の午後'],
    'リマインダーの送り方' => ['リマインダー', '本人へ送る', '担当者へ知らせる', 'reminder'],
    'リマインダーの記録' => ['2027-01-13', '2027/01/13', '1月13日'],
    '次のアクション期日' => ['2027-02-10', '2027/02/10', '2月10日'],
    '担当者' => ['佐藤'],
    '初回連絡の日時' => ['2027-01-06', '2027/01/06', '1月6日', '初回連絡'],
    '初回連絡の手段' => ['電話'],
    '同意の日時' => ['2027-01-05', '2027/01/05', '1月5日'],
    '同意の文' => ['見本エージェント', '同意'],
    '重複の候補' => ['やまだ はなこ', '重複'],
    '添えられたファイルの名前' => ['職務経歴書.pdf'],
    '添えられたファイルの大きさ' => ['300KB', '300 KB', '0.3MB', '307200', '307,200'],
    '添えられたファイルの有無' => ['スキルシートか職務経歴書', '添えられた'],
];

/**
 * 例の見込み「山田 花子」。担当者の付けた値も、面談メモも、重複の候補も、添えられたファイル（職務経歴書.pdf。300KB）もすべて持つ
 *
 * @param  array<string, mixed>  $attributes
 */
function submittedLead(array $attributes = []): EngineerLead
{
    $agent = User::factory()->agent()->createOne(['name' => '佐藤']);
    $lead = EngineerLead::factory()->createOne([
        'name' => '山田 花子', 'email' => 'hanako@example.com', 'residence' => '東京都', 'years_of_experience' => 8,
        'skills' => 'PHP、Laravel', 'desired_work_style' => '週4日', 'profile_text' => '水曜は連絡が遅れます',
        'status' => EngineerLeadStatus::OnHold, 'interview_candidates' => '候補は火曜の午後', 'interview_scheduled_at' => '2027-01-14 10:00:00',
        'next_action_on' => '2027-02-10', 'assigned_agent_id' => $agent->id,
        'first_contacted_at' => '2027-01-06 11:00:00', 'first_contact_method' => FirstContactMethod::Phone,
        'consented_at' => '2027-01-05 09:00:00', 'consent_text' => RegistrationForm::PURPOSE_TEXT,
        ...$attributes,
    ]);
    $lead->forceFill(['reminder_mode' => InterviewReminderMode::Lead])->save();
    EngineerLeadMail::factory()->for($lead)->leadReminder('2027-01-14 10:00:00')->createOne(['recorded_at' => '2027-01-13 17:00:00', 'sent_by_user_id' => $agent->id]);
    app(WriteInterviewNote::class)->handle($agent, $lead, '設計の経験が長い');
    EngineerLeadFiles::attach($lead);
    EngineerLead::factory()->createOne(['name' => 'やまだ はなこ', 'email' => 'hanako@example.com', 'skills' => '2件目のスキル']);

    return $lead->refresh();
}

/**
 * 見込みから正式登録したエンジニアの User
 */
function submittedUser(?EngineerLead $lead, string $name = '山田 花子', string $email = 'hanako@example.com'): User
{
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => $name, 'email' => $email]);
    $engineer = Engineer::factory()->for($user);
    ($lead === null ? $engineer : $engineer->for($lead))->createOne();

    return $user->refresh();
}

/**
 * 「登録フォームで送った内容」の項目（項目の名前 => 値の文字）。見出しが無ければ null
 *
 * @return array<string, string>|null
 */
function submittedItems(string $html): ?array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    if ($xpath->evaluate('count(//main//section[h2="'.SUBMITTED_HEADING.'"])') !== 1.0) {
        expect($html)->not->toContain(SUBMITTED_HEADING);

        return null;
    }
    $items = [];
    foreach ($xpath->query('//main//section[h2="'.SUBMITTED_HEADING.'"]//dt') ?: [] as $term) {
        if ($term instanceof DOMElement) {
            $items[$term->textContent] = $term->nextElementSibling->textContent ?? '';
        }
    }

    return $items;
}

/**
 * 応答の全体（ヘッダーを含む）に出ている、本人に見せない値の名前
 *
 * @return list<string>
 */
function submittedLeaks(string $response): array
{
    $response = html_entity_decode($response, ENT_QUOTES);

    return array_keys(array_filter(SUBMITTED_SECRETS, function (array $forms) use ($response): bool {
        foreach ($forms as $form) {
            if (str_contains($response, $form)) {
                return true;
            }
        }

        return false;
    }));
}

/**
 * $texts のうち、$html に出ているもの
 *
 * @param  list<string>  $texts
 * @return list<string>
 */
function submittedFound(string $html, array $texts): array
{
    return array_values(array_filter($texts, fn (string $text): bool => str_contains($html, $text)));
}

/**
 * 見込みを読んだ問い合わせの、select から from までの列
 *
 * @param  Closure(): mixed  $send
 * @return list<string>
 */
function submittedLeadColumns(Closure $send): array
{
    $columns = [];
    DB::listen(function (QueryExecuted $query) use (&$columns): void {
        if (preg_match('/^select (.+?) from `engineer_leads`/', $query->sql, $matches) === 1) {
            $columns[] = $matches[1];
        }
    });
    $send();

    return $columns;
}

test('[U1-1] 正常系の通し: 見込みから招待されて登録した花子がプロフィールを開くと、送った7項目と案内だけが出て、直す操作は出ない', function () {
    $lead = submittedLead();
    $before = $lead->getAttributes();
    $agent = new SessionClient('10.0.0.1');
    $agent->post('/login', ['email' => User::factory()->agent()->createOne()->email, 'password' => 'password'])->assertRedirect('/');
    $invite = "/agent/engineer-leads/{$lead->id}/invitations/create";
    $issued = $agent->post($invite, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...InviteForm::key($agent->get($invite)->assertOk())])->assertOk();
    expect(preg_match('~>http[^<\s]*(/invitations/[^<\s]+)</p>~', (string) $issued->getContent(), $matches))->toBe(1);

    $hanako = new SessionClient('10.0.0.2');
    $hanako->post($matches[1] ?? '', ['name' => '山田 花子', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'])->assertRedirect('/login');
    $hanako->post('/login', ['email' => 'hanako@example.com', 'password' => 'himitsu-no-aikotoba'])->assertRedirect('/');
    $html = (string) $hanako->get('/engineer/profile')->assertOk()
        ->assertSee('読むだけで、ここでは直せません。覚えの無い内容があれば、担当者に伝えてください。')->getContent();

    expect(submittedItems($html))->toBe(SUBMITTED_ITEMS)
        ->and(submittedLeaks($html))->toBe([])
        ->and($lead->refresh()->getAttributes())->toBe($before);
    // 送った内容の節に、リンク・ボタン・入力欄が無い
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $controls = (new DOMXPath($document))->query('//section[h2="'.SUBMITTED_HEADING.'"]//*[self::a or self::button or self::form or self::input or self::textarea]');
    expect($controls === false ? null : $controls->length)->toBe(0);
});

test('[U1-2] 花子が開ける画面と応答のどれにも、担当者の付けた値と同意の記録が出ない', function (string $path) {
    $lead = submittedLead();
    InterviewSupplement::factory()->for($lead)->erased()->create();
    $supplement = InterviewSupplement::factory()->for($lead)->createOne(['content' => '本人が書いた補足']);
    actingAs(submittedUser($lead));

    $response = get(str_replace('{interviewSupplement}', (string) $supplement->id, $path))->assertOk();

    expect(submittedLeaks((string) $response->baseResponse))->toBe([])
        // 有無は、どんな書き方の文でも出さない（同意の文にも入る語なので、上の表には入れない）
        ->and(submittedFound((string) $response->getContent(), ['添付', 'ファイル']))->toBe([]);
})->with(['ホーム' => '/engineer', 'プロフィール' => '/engineer/profile', 'スキルシートの登録' => '/engineer/profile/skill-sheet/create', '面談の補足を書く' => '/engineer/profile/interview-supplements/create', '面談の補足の本文を消す' => '/engineer/profile/interview-supplements/{interviewSupplement}/erasure']);

/**
 * 漏れの検査を確かめる画面に足す値（SUBMITTED_SECRETS と同じ名前 => その値の、画面での書き方）
 *
 * @return array<string, Closure(EngineerLead): string>
 */
function submittedLeakSamples(): array
{
    return [
        '状態' => fn (EngineerLead $lead): string => EngineerLeadDisplay::stateLabel($lead),
        '面談メモ' => fn (EngineerLead $lead): string => (string) $lead->interviewNotes()->sole()->content,
        '面談の確定日時' => fn (EngineerLead $lead): string => EngineerLeadDisplay::dateTime($lead->interview_scheduled_at),
        '面談の候補日時' => fn (EngineerLead $lead): string => (string) $lead->interview_candidates,
        'リマインダーの送り方' => fn (EngineerLead $lead): string => $lead->reminder_mode->label(),
        'リマインダーの記録' => fn (EngineerLead $lead): string => EngineerLeadDisplay::dateTime($lead->mails()->sole()->recorded_at),
        '次のアクション期日' => fn (EngineerLead $lead): string => EngineerLeadDisplay::date($lead->next_action_on),
        '担当者' => fn (EngineerLead $lead): string => (string) $lead->assignedAgent()->sole()->name,
        '初回連絡の日時' => fn (EngineerLead $lead): string => EngineerLeadDisplay::dateTime($lead->first_contacted_at),
        '初回連絡の手段' => fn (EngineerLead $lead): string => (string) $lead->first_contact_method?->label(),
        '同意の日時' => fn (EngineerLead $lead): string => EngineerLeadDisplay::dateTime($lead->consented_at),
        '同意の文' => fn (EngineerLead $lead): string => (string) $lead->consent_text,
        '重複の候補' => fn (EngineerLead $lead): string => EngineerLead::query()->where('email', $lead->email)->whereKeyNot($lead->id)->sole()->name,
        '添えられたファイルの名前' => fn (EngineerLead $lead): string => $lead->file()->sole()->name,
        '添えられたファイルの大きさ' => fn (EngineerLead $lead): string => EngineerLeadDisplay::fileSize($lead->file()->sole()->size),
        '添えられたファイルの有無' => fn (): string => EngineerLeadDisplay::FILE,
    ];
}

// 上の検査が空振りしないこと。本人のプロフィールに、1つだけ値を足した画面を作る
test('[U1-2] 漏れの検査は、値を1つ足した画面で、その値だけを見つける', function (string $secret, Closure $value) {
    $lead = submittedLead();
    actingAs(submittedUser($lead));
    Route::middleware('web')->get('/leaking-profile', function () use ($lead, $value): string {
        /** @var Closure(EngineerLead): string $value */
        $html = view('engineer.profile.show', ['skillSheet' => null, 'submitted' => $lead, 'supplements' => $lead->interviewSupplements()->get(), 'pushSetting' => null])->render();

        return str_replace('</main>', '<p>'.e($value($lead)).'</p></main>', $html);
    });

    expect(submittedLeaks((string) get('/leaking-profile')->assertOk()->baseResponse))->toBe([$secret]);
})->with(fn (): array => array_map(fn (string $secret, Closure $value): array => [$secret, $value], array_keys(submittedLeakSamples()), submittedLeakSamples()));

test('[U1-2] 漏れの検査が見る値は、どれも、値を1つ足した画面で確かめている', function () {
    expect(array_keys(submittedLeakSamples()))->toBe(array_keys(SUBMITTED_SECRETS));
});

test('[U1-11] 花子が、自分の見込みに添えられたファイルの取り出しの URL を開くと 403 で、名前も中身も返らない', function () {
    $lead = submittedLead();
    $url = route('agent.engineers.leads.file', $lead);
    actingAs(User::factory()->agent()->createOne());
    get($url)->assertOk();

    actingAs(submittedUser($lead));
    $response = get($url)->assertForbidden();
    expect(submittedLeaks((string) $response->baseResponse))->toBe([])
        ->and((string) $response->getContent())->not->toContain('%PDF');
});

test('[U1-3] 花子の画面のための問い合わせは、見込みから id と7項目だけを取り出し、全列は読まない', function () {
    actingAs(submittedUser(submittedLead()));

    $columns = submittedLeadColumns(fn () => NarrowSelect::assertNarrow(fn () => get('/engineer/profile')->assertOk(), ['engineer_leads']));

    expect($columns)->toBe(['`id`, `name`, `email`, `residence`, `years_of_experience`, `skills`, `desired_work_style`, `profile_text`']);
});

test('[U1-3] ホームとスキルシートの登録は、見込みを読まないか、id と7項目だけを取り出す', function (string $path) {
    actingAs(submittedUser(submittedLead()));
    $allowed = array_map(fn (string $column): string => "`{$column}`", ['id', ...OwnEngineerLead::SUBMITTED_COLUMNS]);

    $columns = explode(', ', implode(', ', submittedLeadColumns(fn () => get($path)->assertOk())));

    expect(array_values(array_diff(array_filter($columns), $allowed)))->toBe([]);
})->with(['/engineer', '/engineer/profile/skill-sheet/create', '/engineer/profile/interview-supplements/create']);

test('[U1-4] 見込みのメールアドレスの大文字と小文字だけが違っても、本人に内容が出て、担当者の画面に、見せていないとは出ない', function () {
    $lead = submittedLead(['email' => 'Hanako@Example.com']);
    actingAs(submittedUser($lead));
    expect(submittedItems((string) get('/engineer/profile')->assertOk()->getContent()))->toBe([...SUBMITTED_ITEMS, 'メールアドレス' => 'Hanako@Example.com']);

    actingAs(User::factory()->agent()->createOne());
    get("/agent/engineer-leads/{$lead->id}")->assertOk()->assertSee('正式登録済みです。')->assertDontSee(SUBMITTED_NOT_SHOWN);
});

// 全角と末尾の空白は、DB の照合順序では同じになる
test('[U1-4] 見込みのメールアドレスが違えば、本人には見出しごと出ず、エージェントとオーナーの見込みの詳細に、見せていないことが出る', function (string $email) {
    $lead = submittedLead(['email' => $email]);
    actingAs($user = submittedUser($lead));
    $html = (string) get('/engineer/profile')->assertOk()->assertSee('スキルシートはまだ登録されていません。')->getContent();
    expect(submittedItems($html))->toBeNull()
        ->and(submittedFound($html, ['東京都', '水曜は連絡が遅れます', 'メールアドレスが違う']))->toBe([])
        ->and(PolicyProbe::status($user, 'viewSubmitted', $lead))->toBe(404);

    foreach ([UserRole::Agent, UserRole::Owner] as $role) {
        actingAs(User::factory()->createOne(['role' => $role]));
        get("/agent/engineer-leads/{$lead->id}")->assertOk()->assertSeeInOrder(['正式登録済みです。', SUBMITTED_NOT_SHOWN]);
    }
})->with(['別のドメイン' => 'hanako@example.net', '全角' => 'ｈanako@example.com', '末尾の空白' => 'hanako@example.com ']);

test('[U1-5] 見込みに結ばれていないエンジニアと、Engineer の無いエンジニアは、見出しが出ず、プロフィールは今までどおり開ける', function (bool $hasEngineer) {
    submittedLead();
    actingAs($hasEngineer ? submittedUser(null) : User::factory()->engineerRoleOnly()->createOne(['email' => 'hanako@example.com']));

    $html = (string) get('/engineer/profile')->assertOk()->assertSee('スキルシートはまだ登録されていません。')->assertSee('ホーム画面に追加')->getContent();

    expect(submittedItems($html))->toBeNull()->and(submittedFound($html, ['東京都']))->toBe([]);
})->with(['見込みに結ばれていない' => true, 'Engineer が無い' => false]);

test('[U1-6] ほかのエンジニアには花子の内容が出ず、URL や送る値に花子の見込みの id を足しても変わらない', function (bool $hasOwnLead) {
    $lead = submittedLead();
    submittedUser($lead);
    $own = EngineerLead::factory()->createOne(['name' => '鈴木 次郎', 'email' => 'jiro@example.com', 'residence' => '大阪府']);
    $jiro = submittedUser($hasOwnLead ? $own : null, '鈴木 次郎', 'jiro@example.com');
    actingAs($jiro);
    $keys = array_fill_keys(['id', 'lead', 'lead_id', 'engineer_lead', 'engineer_lead_id', 'engineerLead'], $lead->id);

    $assertOwn = function (string $path) use ($hasOwnLead): void {
        $html = (string) get($path)->assertOk()->getContent();
        expect(submittedItems($html)['居住地'] ?? null)->toBe($hasOwnLead ? '大阪府' : null)
            ->and(submittedFound($html, ['山田 花子', '東京都', '水曜は連絡が遅れます']))->toBe([]);
    };
    $assertOwn('/engineer/profile');
    $assertOwn('/engineer/profile?'.http_build_query($keys));
    post('/engineer/profile/skill-sheet', ['skills' => 'Go', 'ai_skills' => '', 'experience' => '', ...$keys])->assertRedirect('/engineer/profile');
    $assertOwn('/engineer/profile');

    expect($jiro->engineer()->sole()->engineer_lead_id)->toBe($hasOwnLead ? $own->id : null)
        ->and(SkillSheet::query()->sole()->engineer_id)->toBe($jiro->engineer()->sole()->id);
})->with(['自分の登録がある' => true, '見込みに結ばれていない' => false]);

test('[U1-7] 同じメールアドレスの見込みが2件あり、1件目から登録したとき、出るのは1件目の内容だけ', function () {
    $first = submittedLead();
    expect(EngineerLead::query()->where('email', $first->email)->count())->toBe(2);
    actingAs(submittedUser($first));

    $html = (string) get('/engineer/profile')->assertOk()->getContent();

    expect(submittedItems($html))->toBe(SUBMITTED_ITEMS)->and(submittedFound($html, ['2件目のスキル', 'やまだ はなこ']))->toBe([]);
});

test('[U1-8] 空の項目は「未登録」と出る。経験年数の0年は「0年」と出る', function () {
    $empty = array_fill_keys(['residence', 'years_of_experience', 'skills', 'desired_work_style', 'profile_text'], null);
    $lead = submittedLead($empty);
    actingAs(submittedUser($lead));

    expect(submittedItems((string) get('/engineer/profile')->assertOk()->getContent()))
        ->toBe([...array_fill_keys(array_keys(SUBMITTED_ITEMS), '未登録'), '氏名' => '山田 花子', 'メールアドレス' => 'hanako@example.com']);

    $lead->forceFill(['years_of_experience' => 0])->save();
    expect(submittedItems((string) get('/engineer/profile')->assertOk()->getContent())['経験年数'] ?? null)->toBe('0年');
});

test('[U1-8] <b> と URL を含む値は、文字のまま出てリンクにならず、改行は残る', function () {
    $raw = "<b>\"値\"</b> <a href=\"https://evil.example/\">https://evil.example/</a>\n2行目";
    $lead = submittedLead(array_fill_keys(['name', 'residence', 'skills', 'desired_work_style', 'profile_text'], $raw));
    actingAs(submittedUser($lead));

    $html = (string) get('/engineer/profile')->assertOk()->getContent();

    foreach (['氏名', '居住地', '登録時のスキル', '希望する働き方', '自由記述メモ'] as $term) {
        expect(submittedItems($html)[$term] ?? null)->toBe($raw);
    }
    // 改行を残すのは、複数行を書ける3つの欄
    expect(submittedFound($html, ['<b>', 'href="https://evil.example']))->toBe([])
        ->and(substr_count($html, 'whitespace-pre-line'))->toBe(3);
});

test('[U1-9] まだ正式登録していない見込みの詳細に、登録した人が登録内容を見られることと、送り先を確かめる案内が出る。正式登録の後は出ない', function () {
    $lead = submittedLead();
    actingAs(User::factory()->agent()->createOne());
    $path = "/agent/engineer-leads/{$lead->id}";
    $guide = ['招待から登録した人は、ログインした後、登録フォームに入力された内容', '招待を渡す前に、送り先が本人かを確かめてください。'];

    get($path)->assertOk()->assertSeeInOrder(['エンジニアとして招待する', ...$guide])->assertDontSee(SUBMITTED_NOT_SHOWN);
    post("{$path}/invitations/create", ['name' => '山田 花子', 'email' => 'hanako@example.com', ...InviteForm::key(get("{$path}/invitations/create"))])->assertOk();
    get($path)->assertOk()->assertSeeInOrder(['招待中です。', ...$guide])->assertDontSee(SUBMITTED_NOT_SHOWN);

    submittedUser($lead);
    get($path)->assertOk()->assertSee('正式登録済みです。')->assertDontSee($guide[0])->assertDontSee($guide[1])->assertDontSee(SUBMITTED_NOT_SHOWN);
});

test('[U1-10] プロフィールの登録内容は、オーナー・エージェント（担当者も）・クライアント担当者には 403、未ログインは /login へ送る', function () {
    $lead = submittedLead();
    submittedUser($lead);

    get('/engineer/profile')->assertRedirect('/login');
    foreach ([User::query()->where('name', '佐藤')->sole(), User::factory()->agent()->createOne(), User::factory()->owner()->createOne(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user)->get('/engineer/profile')->assertForbidden()->assertDontSee('東京都');
        expect(PolicyProbe::status($user, 'viewSubmitted', $lead))->toBe(403);
    }
});

test('[U1-10] 登録内容を本人の画面で読む判定（viewSubmitted）は、自分の登録だけを許し、ほかのエンジニアは 404。担当者の画面の判定（view）は本人にも 404 で、詳細は 403', function () {
    $lead = submittedLead();
    $hanako = submittedUser($lead);
    $jiro = submittedUser(null, '鈴木 次郎', 'jiro@example.com');

    expect(PolicyProbe::status($hanako, 'viewSubmitted', $lead))->toBe(200)
        ->and(PolicyProbe::status($hanako, 'view', $lead))->toBe(404)
        ->and(PolicyProbe::status($jiro, 'viewSubmitted', $lead))->toBe(404)
        // メールアドレスが同じでも、結ばれていない見込み
        ->and(PolicyProbe::status($hanako, 'viewSubmitted', EngineerLead::query()->where('name', 'やまだ はなこ')->sole()))->toBe(404)
        // 見込みに結ばれていない人と、保存していない見込みを、null どうしで一致させない
        ->and(PolicyProbe::status($jiro, 'viewSubmitted', new EngineerLead(['email' => 'jiro@example.com'])))->toBe(404);
    actingAs($hanako)->get("/agent/engineer-leads/{$lead->id}")->assertForbidden()->assertDontSee('東京都');
});

test('[U1-10] Policy が拒否すれば、本人のプロフィールにも内容を出さない', function () {
    actingAs(submittedUser(submittedLead()));
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'viewSubmitted' ? false : null);

    get('/engineer/profile')->assertForbidden()->assertDontSee('東京都');
});

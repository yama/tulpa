<?php

use App\Actions\DeleteEngineerLead;
use App\Actions\EraseInterviewSupplement;
use App\Actions\WriteInterviewSupplement;
use App\Enums\EngineerLeadStatus;
use App\Enums\UserRole;
use App\Exceptions\InterviewSupplementAlreadyErasedException;
use App\Exceptions\InterviewSupplementNotSavedException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\User;
use App\View\EngineerLeadDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;
use Tests\Support\RegistrationForm;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 正式登録した本人が書き、本文を消せる面談の補足（ExecPlan 034 U3・U4。access-control-and-roles.md「6.16」、open-questions.md「2.21」）。
// テストの名前の先頭の [U3-n]・[U4-n] は、受け入れ条件の [U3]・[U4] の n 行目。本人の画面に担当者の付けた値が出ないことは EngineerSubmittedContentTest、
// 別の画面の直前の入力の扱いの全部は OldInputScreenTest、行のある表でのマイグレーションは InterviewSupplementMigrationTest

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo')));

const SUPPLEMENT_TEXT = 'チームの設計を2年まとめた経験を話せませんでした';
const SUPPLEMENT_CREATE = '/engineer/profile/interview-supplements/create';
const SUPPLEMENT_STORE = '/engineer/profile/interview-supplements';
const SUPPLEMENT_NONE = '本人の補足はまだありません。';
const SUPPLEMENT_ERASED = 'この補足の本文は、もう消してあります。最初に消した日時は、下の「面談の補足」に出ています。';

/**
 * 見込みから正式登録した花子（まだログインしない）
 *
 * @param  array<string, mixed>  $attributes  見込みの値
 */
function supplementEngineer(array $attributes = []): Engineer
{
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'status' => EngineerLeadStatus::OnHold, ...$attributes]);
    $user = User::factory()->engineerRoleOnly()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);

    return Engineer::factory()->for($user)->for($lead)->createOne();
}

function supplementLogin(Engineer|UserRole $who): User
{
    $user = $who instanceof Engineer ? User::query()->findOrFail($who->user_id) : User::factory()->createOne(['role' => $who]);
    actingAs($user);

    return $user;
}

/**
 * 画面の、$heading の節の中の文字（段落・項目の値・リンク。空白をまとめる。並び順）。節が無ければ null
 *
 * @return list<string>|null
 */
function supplementSection(string $url, string $heading): ?array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    $xpath = new DOMXPath($document);
    if ($xpath->evaluate("count(//main//section[h2='{$heading}'])") !== 1.0) {
        return null;
    }
    $texts = [];
    foreach ($xpath->query("//main//section[h2='{$heading}']//*[self::p or self::dd or self::div[not(*)]]") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * 保存されている補足（全部の列。古い順）
 *
 * @return list<array<mixed>>
 */
function storedSupplements(): array
{
    return array_values(DB::table('interview_supplements')->orderBy('id')->get()->map(fn (object $row): array => get_object_vars($row))->all());
}

function supplementLeadUrl(Engineer $engineer): string
{
    return "/agent/engineer-leads/{$engineer->engineer_lead_id}";
}

test('[U3-1] 正常系の通し: 花子が書くと、本人のプロフィールと、佐藤の見込みの詳細の「本人の補足」に、本文と日時が出る。「面談メモ」には出ず、状態を変えても補足は変わらない', function () {
    $engineer = supplementEngineer();
    supplementLogin($engineer);
    get('/engineer/profile')->assertOk()->assertSee('href="'.url(SUPPLEMENT_CREATE).'"', false);
    PageHeading::assertOne((string) get(SUPPLEMENT_CREATE)->assertOk()->getContent(), '面談の補足を書く');

    post(SUPPLEMENT_STORE, ['content' => SUPPLEMENT_TEXT])->assertRedirect('/engineer/profile');
    get('/engineer/profile')->assertSee('面談の補足を保存しました。');
    expect(array_slice(supplementSection('/engineer/profile', '面談の補足') ?? [], 2))->toBe(['2027-02-01 10:00', SUPPLEMENT_TEXT]);
    $stored = storedSupplements();
    expect($stored)->toHaveCount(1)
        ->and(array_diff_key($stored[0], ['id' => true]))->toBe(['engineer_lead_id' => $engineer->engineer_lead_id, 'source' => 'engineer', 'content' => SUPPLEMENT_TEXT, 'logged_at' => '2027-02-01 10:00:00', 'erased_at' => null, 'erased_by_user_id' => null]);

    foreach ([UserRole::Agent, UserRole::Owner] as $role) {
        supplementLogin($role);
        expect(supplementSection(supplementLeadUrl($engineer), '本人の補足'))->toBe(['2027-02-01 10:00', SUPPLEMENT_TEXT])
            ->and(supplementSection(supplementLeadUrl($engineer), '面談メモ'))->toBe(['面談メモを書く', '面談メモはまだありません。']);
    }

    travelTo(CarbonImmutable::parse('2027-02-03 09:00:00', 'Asia/Tokyo'));
    put(supplementLeadUrl($engineer).'/state', ['opened_status' => 'on_hold', 'status' => 'follow_up'])->assertSessionHasNoErrors();
    expect(EngineerLead::query()->sole()->status)->toBe(EngineerLeadStatus::FollowUp)->and(storedSupplements())->toBe($stored);
});

test('[U3-2] 2件目を書くと新しい順に並び、エンジニアの詳細に件数・いちばん新しい日時・見込みの詳細へのリンクが出る。無ければ「まだありません」と出る', function () {
    $engineer = supplementEngineer();
    // ほかの見込みの補足は、花子のどれより新しくても、件数にも日時にも入らない
    InterviewSupplement::factory()->create(['logged_at' => '2027-02-05 09:00:00']);
    supplementLogin(UserRole::Agent);
    expect(supplementSection("/agent/engineers/{$engineer->id}", '本人の補足'))->toBe([SUPPLEMENT_NONE])
        ->and(supplementSection(supplementLeadUrl($engineer), '本人の補足'))->toBe([SUPPLEMENT_NONE]);

    supplementLogin($engineer);
    post(SUPPLEMENT_STORE, ['content' => '1件目']);
    // 同じ秒に書いたものは、後に入った順
    post(SUPPLEMENT_STORE, ['content' => '2件目']);
    travelTo(CarbonImmutable::parse('2027-02-02 15:30:00', 'Asia/Tokyo'));
    post(SUPPLEMENT_STORE, ['content' => '3件目']);
    $listed = ['2027-02-02 15:30', '3件目', '2027-02-01 10:00', '2件目', '2027-02-01 10:00', '1件目'];
    expect(array_slice(supplementSection('/engineer/profile', '面談の補足') ?? [], 2))->toBe($listed);

    supplementLogin(UserRole::Agent);
    expect(supplementSection(supplementLeadUrl($engineer), '本人の補足'))->toBe($listed)
        ->and(supplementSection("/agent/engineers/{$engineer->id}", '本人の補足'))->toBe(['本人の補足 3件（いちばん新しいもの: 2027-02-02 15:30）', '見込みエンジニアの詳細で読む']);
    get("/agent/engineers/{$engineer->id}")->assertSee('<a href="'.url(supplementLeadUrl($engineer)).'" class="link">見込みエンジニアの詳細で読む</a>', false)
        ->assertDontSee('3件目');
});

test('[U3-3] メールアドレスが違う人は、2つの詳細に、書けない理由が出て「まだありません」とは出ない', function () {
    $engineer = supplementEngineer(['email' => 'hanako@example.net']);
    supplementLogin(UserRole::Agent);

    foreach (["/agent/engineers/{$engineer->id}", supplementLeadUrl($engineer)] as $url) {
        expect(supplementSection($url, '本人の補足'))->toBe(['登録フォームのメールアドレスと、正式登録した人のメールアドレスが違うので、本人は補足を書けません。']);
    }
});

test('[U3-3] 見込みに結ばれていないエンジニアの詳細には見出しが出ず、正式登録していない見込みの詳細には、見出しと「まだありません」と、正式登録の後に書けることが出る', function () {
    // 補足を書くリンクを出す入口は、会社名などの設定がそろっているときだけ出る（ExecPlan 036 U2）
    RegistrationForm::config();
    $unlinked = Engineer::factory()->createOne();
    $lead = EngineerLead::factory()->createOne();
    supplementLogin(UserRole::Agent);

    expect(supplementSection("/agent/engineers/{$unlinked->id}", '本人の補足'))->toBeNull()
        ->and(supplementSection("/agent/engineer-leads/{$lead->id}", '本人の補足'))->toBe([SUPPLEMENT_NONE, '補足を書くリンクを出す画面へ進む'])
        ->and(implode(supplementSection("/agent/engineer-leads/{$lead->id}", '正式登録') ?? []))->toContain('招待から登録した人は、ログインした後、')->toContain('面談の補足を書けます。どちらも、招待のメールアドレスが下の「登録内容」と同じときだけです。');
    get("/agent/engineers/{$unlinked->id}")->assertDontSee('本人の補足');
});

test('[U3-4] 書く画面に、3つの観点・書かなくてよいこと・読む人・使い道・知らせが届かないこと・書かない情報の案内が出て、面談の結果が分かる語は出ない', function () {
    supplementLogin(supplementEngineer());

    $page = get(SUPPLEMENT_CREATE)->assertOk()->assertSeeInOrder([
        '書かなくてもかまいません。', 'うまく話せなかった点', '補足したい経験', '追加で伝えたい希望条件',
        '読むのは、エージェントとオーナーです。', '登録フォームで示した利用目的（案件の紹介、面談の日程の連絡、エンジニアとしての登録の手続き）の範囲で使います。',
        '担当者へ知らせは届きません。', '5000文字まで。', '健康状態、信条、家族のことなど、紹介の判断に要らない情報は書かないでください。',
    ]);
    foreach (['評価', '合否', '不採用', '見送り', '保留', '継続', '面談メモ', '結果'] as $word) {
        $page->assertDontSee($word);
    }
});

test('[U3-4] 書く画面が示す使い道は、登録フォームが示す利用目的の文の中の使い道と同じ', function () {
    RegistrationForm::config();
    expect(preg_match('/見本エージェントが、(.+?)のために使います。/u', html_entity_decode((string) get('/engineer-registration')->assertOk()->getContent()), $form))->toBe(1);
    supplementLogin(supplementEngineer());

    get(SUPPLEMENT_CREATE)->assertOk()->assertSee('登録フォームで示した利用目的（'.($form[1] ?? '').'）の範囲で使います。');
});

test('[U3-5] 面談の記録・面談メモ・状態がどうであっても、プロフィールと書く画面の応答は1字も変わらず、同じように書ける', function () {
    $engineer = supplementEngineer(['status' => null]);
    $lead = $engineer->engineerLead()->sole();
    $agent = User::factory()->agent()->createOne();
    supplementLogin($engineer);
    // 送信の印（CSRF）だけは、セッションごとに変わる
    $read = fn (): array => array_map(
        fn (string $url): string => (string) preg_replace('/(name="_token" value|name="csrf-token" content|data-csrf)="[^"]*"/', '$1=""', (string) get($url)->assertOk()->getContent()),
        [SUPPLEMENT_CREATE, '/engineer/profile'],
    );
    // Livewire は、部品の読み込みの行を、テストの中の最初の応答にだけ足す。1回目は比べない
    $read();
    $usual = $read();
    $records = [
        '確定日時が先の日付' => ['interview_scheduled_at' => '2027-03-01 10:00:00', 'interview_candidates' => '火曜の午後'],
        '確定日時が前の日付' => ['interview_scheduled_at' => '2027-01-14 10:00:00', 'next_action_on' => '2027-02-10', 'assigned_agent_id' => $agent->id, 'first_contacted_at' => '2027-01-06 11:00:00'],
        ...array_map(fn (EngineerLeadStatus $status): array => ['status' => $status], array_combine(array_column(EngineerLeadStatus::cases(), 'value'), EngineerLeadStatus::cases())),
    ];

    foreach ($records as $name => $values) {
        $lead->forceFill($values)->save();
        InterviewNote::factory()->for($lead)->for($agent, 'author')->create();
        expect($read() === $usual)->toBeTrue("{$name} で、画面の文が変わる");
    }
    foreach ([EngineerLeadStatus::NotPursued, null] as $index => $status) {
        $lead->forceFill(['status' => $status])->save();
        post(SUPPLEMENT_STORE, ['content' => SUPPLEMENT_TEXT])->assertRedirect('/engineer/profile');
        expect(storedSupplements())->toHaveCount($index + 1);
    }
});

test('[U3-6] 見込みの無い人・メールアドレスが違う人・Engineer の無い人には、入口が出ず、画面も送信も 404 で、行は増えない', function (string $case) {
    $engineer = supplementEngineer($case === 'メールアドレスが違う' ? ['email' => 'hanako@example.net'] : []);
    match ($case) {
        '見込みが無い' => $engineer->engineerLead()->dissociate()->save(),
        'Engineer が無い' => $engineer->delete(),
        default => null,
    };
    supplementLogin($engineer);

    expect(supplementSection('/engineer/profile', '面談の補足'))->toBeNull();
    get('/engineer/profile')->assertDontSee('interview-supplements');
    get(SUPPLEMENT_CREATE)->assertNotFound();
    // 入力の検査より先に断る
    post(SUPPLEMENT_STORE, ['content' => ''])->assertNotFound();
    post(SUPPLEMENT_STORE, ['content' => SUPPLEMENT_TEXT, 'engineer_lead_id' => EngineerLead::query()->sole()->id])->assertNotFound();
    expect(storedSupplements())->toBe([]);
})->with(['見込みが無い', 'メールアドレスが違う', 'Engineer が無い']);

test('[U3-6] ほかのエンジニアの補足は、花子のプロフィールにも、花子の見込みの詳細にも出ない', function () {
    $hanako = supplementEngineer();
    InterviewSupplement::factory()->for($hanako->engineerLead()->sole())->create(['content' => SUPPLEMENT_TEXT]);
    InterviewSupplement::factory()->create(['content' => '鈴木 次郎の補足']);

    supplementLogin($hanako);
    expect(array_slice(supplementSection('/engineer/profile', '面談の補足') ?? [], 2))->toBe(['2027-02-01 10:00', SUPPLEMENT_TEXT]);
    supplementLogin(UserRole::Agent);
    expect(supplementSection(supplementLeadUrl($hanako), '本人の補足'))->toBe(['2027-02-01 10:00', SUPPLEMENT_TEXT]);
});

test('[U3-6] オーナー・エージェント・クライアント担当者は書けず 403、未ログインは /login。担当者の詳細は、本人とクライアント担当者には 403', function () {
    $engineer = supplementEngineer();
    InterviewSupplement::factory()->for($engineer->engineerLead()->sole())->create(['content' => SUPPLEMENT_TEXT]);
    $stored = storedSupplements();
    $write = [fn (): TestResponse => get(SUPPLEMENT_CREATE), fn (): TestResponse => post(SUPPLEMENT_STORE, ['content' => '別の人の文'])];
    $read = [fn (): TestResponse => get(supplementLeadUrl($engineer)), fn (): TestResponse => get("/agent/engineers/{$engineer->id}")];

    foreach ([...$write, ...$read] as $send) {
        $send()->assertRedirect('/login');
    }
    foreach ([UserRole::Owner, UserRole::Agent, UserRole::ClientContact] as $role) {
        supplementLogin($role);
        foreach ($role === UserRole::ClientContact ? [...$write, ...$read] : $write as $send) {
            $send()->assertForbidden()->assertDontSee(SUPPLEMENT_TEXT);
        }
    }
    supplementLogin($engineer);
    foreach ($read as $send) {
        $send()->assertForbidden()->assertDontSee(SUPPLEMENT_TEXT);
    }
    expect(storedSupplements())->toBe($stored);
});

test('[U3-6][U4-2] 補足のルートは、本人が書く画面と送信、本文を消す確認と操作、リンクを受け取った人の3つと、担当者がリンクを出す・出し直す・取り消す5つと、リンクから届いた文の本文を消す確認と操作だけで、直すルートと、担当者が書くルートは無い', function () {
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (str_contains($route->uri().$route->getActionName(), 'supplement') || str_contains($route->getActionName(), 'Supplement')) {
            $routes[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }

    expect($routes)->toBe(['GET|HEAD interview-supplements/received', 'GET|HEAD interview-supplements/{token}', 'POST interview-supplements/{token}', 'GET|HEAD agent/engineer-leads/{engineerLead}/interview-supplements/{interviewSupplement}/erasure', 'DELETE agent/engineer-leads/{engineerLead}/interview-supplements/{interviewSupplement}/erasure', 'GET|HEAD agent/engineer-leads/{engineerLead}/supplement-link/create', 'POST agent/engineer-leads/{engineerLead}/supplement-link/create', 'GET|HEAD agent/engineer-leads/{engineerLead}/supplement-link/reissue', 'POST agent/engineer-leads/{engineerLead}/supplement-link/reissue', 'DELETE agent/engineer-leads/{engineerLead}/supplement-link', 'GET|HEAD engineer/profile/interview-supplements/create', 'POST engineer/profile/interview-supplements', 'GET|HEAD engineer/profile/interview-supplements/{interviewSupplement}/erasure', 'DELETE engineer/profile/interview-supplements/{interviewSupplement}/erasure']);
});

test('[U3-6] Policy: 自分の登録への読み書きだけを許し、ほかのエンジニアは 404、ほかのロールは 403。一覧はオーナーとエージェントだけ。直す・消す操作は無い', function () {
    $engineer = supplementEngineer();
    $lead = $engineer->engineerLead()->sole();
    $supplement = InterviewSupplement::factory()->for($lead)->createOne();
    $users = [
        '花子' => [User::query()->findOrFail($engineer->user_id), 200, 403],
        'ほかのエンジニア' => [User::factory()->engineer()->createOne(), 404, 403],
        'エージェント' => [User::factory()->agent()->createOne(), 403, 200],
        'オーナー' => [User::factory()->owner()->createOne(), 403, 200],
        'クライアント担当者' => [User::factory()->clientContact()->createOne(), 403, 403],
    ];

    foreach ($users as $name => [$user, $own, $viewAny]) {
        foreach (['viewOwn', 'create'] as $ability) {
            expect(PolicyProbe::status($user, $ability, [InterviewSupplement::class, $lead]))->toBe($own, "{$name} {$ability}");
        }
        expect(PolicyProbe::status($user, 'viewAny', InterviewSupplement::class))->toBe($viewAny, "{$name} viewAny");
        foreach (['update', 'delete'] as $ability) {
            expect(PolicyProbe::status($user, $ability, $supplement))->toBe(403, "{$name} {$ability}");
        }
    }
});

test('[U3-6] Policy が拒否すれば、書く画面・送信・プロフィールのどれも 403 で、増えない', function () {
    supplementLogin(supplementEngineer());
    Gate::before(fn (User $user, string $ability): ?bool => in_array($ability, ['create', 'viewOwn'], true) ? false : null);

    get(SUPPLEMENT_CREATE)->assertForbidden();
    post(SUPPLEMENT_STORE, ['content' => SUPPLEMENT_TEXT])->assertForbidden();
    get('/engineer/profile')->assertForbidden();
    expect(storedSupplements())->toBe([]);
});

test('[U3-7] 見込みの id・日時・消した日時を送っても、見込みはログインしている人のもの、日時はサーバーの時刻になる', function () {
    $engineer = supplementEngineer();
    $other = EngineerLead::factory()->createOne();
    supplementLogin($engineer);
    $forged = [
        ...array_fill_keys(['engineer_lead_id', 'engineerLead', 'lead', 'lead_id'], $other->id), 'id' => 999,
        ...array_fill_keys(['logged_at', 'erased_at', 'created_at'], '2020-01-01 00:00:00'),
    ];

    post(SUPPLEMENT_STORE.'?'.http_build_query($forged), ['content' => SUPPLEMENT_TEXT, ...$forged])->assertRedirect('/engineer/profile');

    $stored = storedSupplements();
    expect($stored)->toHaveCount(1)
        ->and($stored[0]['id'])->not->toBe(999)
        ->and(array_diff_key($stored[0], ['id' => true]))->toBe(['engineer_lead_id' => $engineer->engineer_lead_id, 'source' => 'engineer', 'content' => SUPPLEMENT_TEXT, 'logged_at' => '2027-02-01 10:00:00', 'erased_at' => null, 'erased_by_user_id' => null]);
});

test('[U3-8] 本文が空・空白だけ・長すぎる・文字でないなら、理由が出て増えず、入力は残る', function (array $input, string $message) {
    /** @var array<string, mixed> $input */
    supplementLogin(supplementEngineer());

    $page = from(SUPPLEMENT_CREATE)->followingRedirects()->post(SUPPLEMENT_STORE, $input)->assertOk()->assertSee($message);

    PageHeading::assertOne((string) $page->getContent(), '面談の補足を書く');
    $content = $input['content'] ?? null;
    if (is_string($content) && trim($content, " \n　") !== '') {
        $page->assertSee($content);
    }
    expect(storedSupplements())->toBe([]);
})->with([
    '欄が無い' => [[], '面談の補足を入力してください。'],
    '空' => [['content' => ''], '面談の補足を入力してください。'],
    '空白だけ' => [['content' => " \n　"], '面談の補足を入力してください。'],
    '長すぎる' => [['content' => str_repeat('あ', 5001)], '面談の補足は 5000 文字以内で入力してください。'],
    '文字でない' => [['content' => ['a']], '面談の補足は文字で入力してください。'],
]);

test('[U3-8] 上限ちょうどの4バイトの文字と、CRLF の改行（1文字に数える）を保存できる', function () {
    supplementLogin(supplementEngineer());
    $text = "1行目\n".str_repeat('😀', 4996);
    expect(mb_strlen($text))->toBe(5000);

    post(SUPPLEMENT_STORE, ['content' => str_replace("\n", "\r\n", $text)])->assertSessionHasNoErrors();

    expect(InterviewSupplement::query()->sole()->content === $text)->toBeTrue();
});

test('[U3-8] 入力の誤りで戻る前に、別のタブでほかの画面を開いても、その画面に補足の本文と誤りの文は出ない', function (string $other) {
    supplementLogin(supplementEngineer());
    $text = 'ほかの画面に出ない本文'.str_repeat('あ', 5000);
    from(SUPPLEMENT_CREATE)->post(SUPPLEMENT_STORE, ['content' => $text])->assertRedirect(SUPPLEMENT_CREATE);

    get($other)->assertOk()->assertDontSee('ほかの画面に出ない本文')->assertDontSee('5000 文字以内');
})->with(['/engineer/profile', '/engineer/profile/skill-sheet/create', '/engineer', '/engineer/work-records']);

test('[U3-8] 別の画面の直前の入力（面談メモと同じ名前の欄）は、書く画面に出ない', function () {
    supplementLogin(supplementEngineer());
    session()->flashInput(['content' => '別の画面の文']);

    get(SUPPLEMENT_CREATE)->assertOk()->assertDontSee('別の画面の文');
});

test('[U3-9] 保存の途中で DB の例外が起きると、書けたとは出ず、増えず、ログ・例外の文・トレース・元の例外・500 の画面のどれにも本文が無い', function () {
    $engineer = supplementEngineer();
    supplementLogin($engineer);
    // 本番と同じ、詳しい誤りを出さない画面で見る
    config(['app.debug' => false]);
    // 保存の問い合わせだけを、本文の入った QueryException で失敗させる
    InterviewSupplement::resolveConnection()->beforeExecuting(function (string $query, array $bindings): void {
        if (str_starts_with($query, 'insert into `interview_supplements`')) {
            DB::insert(str_replace('`interview_supplements`', '`missing_table`', $query), $bindings);
        }
    });

    // トレースの引数は先頭の15バイトまでなので、短い語にする
    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(SUPPLEMENT_STORE, ['content' => 'Naiyou']));
    $response->assertInternalServerError()->assertSessionMissing('notice');
    expect($log)->toContain('面談の補足を保存できなかった（SQLSTATE: ')
        // トレースの引数が残る設定で見ていること（ほかの引数は出ている）
        ->toContain('Object(App\\Models\\EngineerLead)');
    expect($log)->not->toContain('Naiyou');
    expect((string) $response->getContent())->not->toContain('Naiyou');
    expect(storedSupplements())->toBe([]);

    try {
        (new WriteInterviewSupplement)->handle($engineer->engineerLead()->sole(), 'Naiyou');
        $thrown = null;
    } catch (InterviewSupplementNotSavedException $exception) {
        $thrown = $exception;
    }
    expect($thrown)->toBeInstanceOf(InterviewSupplementNotSavedException::class)
        ->and($thrown?->getPrevious())->toBeNull();
});

test('補足の本文は、配列と JSON に出ず、一括代入もできない', function () {
    $supplement = InterviewSupplement::factory()->createOne(['content' => SUPPLEMENT_TEXT]);

    expect($supplement->toArray())->not->toHaveKey('content')->and((new InterviewSupplement)->getFillable())->toBe([]);
});

test('[U3-10] 補足があっても、面談メモの並びと消す入口は変わらず、花子の画面には面談メモの見出しも本文も出ない', function () {
    $engineer = supplementEngineer();
    $lead = $engineer->engineerLead()->sole();
    $sato = supplementLogin(UserRole::Agent);
    InterviewNote::factory()->for($lead)->for($sato, 'author')->create(['content' => '設計の経験が長い']);
    $notes = supplementSection(supplementLeadUrl($engineer), '面談メモ');
    expect($notes)->toBe(['面談メモを書く', $sato->name, '2027-02-01 10:00', '設計の経験が長い', '本文を消す画面へ進む']);

    InterviewSupplement::factory()->count(2)->for($lead)->create(['content' => SUPPLEMENT_TEXT]);

    expect(supplementSection(supplementLeadUrl($engineer), '面談メモ'))->toBe($notes)
        ->and(supplementSection(supplementLeadUrl($engineer), '本人の補足'))->toBe(['2027-02-01 10:00', SUPPLEMENT_TEXT, '2027-02-01 10:00', SUPPLEMENT_TEXT])
        ->and(InterviewNote::query()->count())->toBe(1);
    supplementLogin($engineer);
    foreach (['/engineer', '/engineer/profile', SUPPLEMENT_CREATE] as $url) {
        get($url)->assertOk()->assertDontSee('面談メモ')->assertDontSee('設計の経験が長い');
    }
});

test('[U3-11] 正式登録済みの見込みは、補足があっても今までの理由で消せず、何も消えない。正式登録の前の見込みは、補足と面談メモごと消える（ExecPlan 036 U1）', function () {
    $engineer = supplementEngineer();
    $registered = $engineer->engineerLead()->sole();
    InterviewSupplement::factory()->for($registered)->create();
    InterviewNote::factory()->for($registered)->create();
    $read = fn (): array => [storedSupplements(), DB::table('interview_notes')->get()->toJson(), DB::table('engineer_leads')->get()->toJson()];
    $stored = $read();
    $unregistered = EngineerLead::factory()->createOne();
    InterviewSupplement::factory()->for($unregistered)->create();
    InterviewNote::factory()->for($unregistered)->create();
    supplementLogin(UserRole::Agent);

    delete("/agent/engineer-leads/{$unregistered->id}/deletion")->assertRedirect('/agent/engineers')->assertSessionHasNoErrors();
    expect($read())->toBe($stored);
    delete("/agent/engineer-leads/{$registered->id}/deletion")->assertRedirect("/agent/engineer-leads/{$registered->id}")->assertSessionHasErrors(['lead_deletion' => DeleteEngineerLead::REGISTERED]);
    expect($read())->toBe($stored);
});

test('[U3-12] 補足が増えても、見込みの詳細・エンジニアの詳細・プロフィールの問い合わせの数は変わらない', function (string $screen) {
    $engineer = supplementEngineer();
    $lead = $engineer->engineerLead()->sole();
    $url = match ($screen) {
        '見込みの詳細' => supplementLeadUrl($engineer),
        'エンジニアの詳細' => "/agent/engineers/{$engineer->id}",
        default => '/engineer/profile',
    };
    $agent = User::factory()->agent()->createOne();
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 10] as $added) {
        InterviewSupplement::factory()->count($added)->for($lead)->create();
        // 前の回で読み込んだ関連を持ち越さない
        actingAs(User::query()->findOrFail($screen === 'プロフィール' ? $engineer->user_id : $agent->id));
        $count = 0;
        get($url)->assertOk();
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
})->with(['見込みの詳細', 'エンジニアの詳細', 'プロフィール']);

test('<b> と URL を含む本文は、本人と担当者のどちらの画面でも文字のまま出て、リンクにならず、改行は残る', function () {
    $raw = "<b>太字</b> </p> https://evil.example/\n2行目";
    $engineer = supplementEngineer();
    supplementLogin($engineer);
    post(SUPPLEMENT_STORE, ['content' => $raw])->assertSessionHasNoErrors();

    $check = fn (string $url): TestResponse => get($url)->assertOk()->assertSee('whitespace-pre-line">'.e($raw).'</dd>', false)
        ->assertDontSee('<b>', false)->assertDontSee('href="https://evil.example', false);
    $check('/engineer/profile');
    supplementLogin(UserRole::Agent);
    $check(supplementLeadUrl($engineer));
    expect(EngineerLeadDisplay::SUPPLEMENTS)->toBe('本人の補足');
});

function supplementErasure(InterviewSupplement|int $supplement): string
{
    return SUPPLEMENT_STORE.'/'.(is_int($supplement) ? $supplement : $supplement->id).'/erasure';
}

/**
 * 花子の補足（まだログインしない）
 */
function supplementOf(Engineer $engineer, string $content = SUPPLEMENT_TEXT): InterviewSupplement
{
    return InterviewSupplement::factory()->for($engineer->engineerLead()->sole())->createOne(['content' => $content]);
}

test('[U4-1] 正常系の通し: 花子が2件のうち1件を、本文の出る確認の画面を挟んで消すと、花子には書いた日時と消した日時、佐藤には本人が消したことと日時だけが残り、本文はどこにも無い', function () {
    $engineer = supplementEngineer();
    $erased = supplementOf($engineer);
    supplementOf($engineer, '残す補足');
    supplementLogin($engineer);
    get('/engineer/profile')->assertSee('href="'.url(supplementErasure($erased)).'"', false);
    travelTo(CarbonImmutable::parse('2027-02-01 15:00:00', 'Asia/Tokyo'));

    $confirm = get(supplementErasure($erased))->assertOk()->assertSee(SUPPLEMENT_TEXT)->assertSee('2027-02-01 10:00')->assertSee('元に戻せません')->assertDontSee('残す補足');
    PageHeading::assertOne((string) $confirm->getContent(), '面談の補足の本文の削除');
    // ログアウトの後に「戻る」で本文を出さない
    expect((string) $confirm->headers->get('Cache-Control'))->toContain('no-store');
    // 確認の画面を開いただけでは消えない
    expect(storedSupplements()[0]['content'])->toBe(SUPPLEMENT_TEXT);

    $response = delete(supplementErasure($erased))->assertRedirect('/engineer/profile')->assertSessionHas('notice', '面談の補足の本文を消しました。');
    expect((string) $response->baseResponse)->not->toContain(SUPPLEMENT_TEXT);
    expect(storedSupplements()[0])->toBe(['id' => $erased->id, 'engineer_lead_id' => $engineer->engineer_lead_id, 'source' => 'engineer', 'content' => null, 'logged_at' => '2027-02-01 10:00:00', 'erased_at' => '2027-02-01 15:00:00', 'erased_by_user_id' => null])
        ->and(storedSupplements()[1])->toMatchArray(['content' => '残す補足', 'erased_at' => null])
        ->and(json_encode(session()->all(), JSON_UNESCAPED_UNICODE))->not->toContain(SUPPLEMENT_TEXT);

    expect(array_slice(supplementSection('/engineer/profile', '面談の補足') ?? [], 2))->toBe(['2027-02-01 10:00', '残す補足', '2027-02-01 10:00', '2027-02-01 15:00']);
    // 消したものには、空の「本文」も、消す入口も出ない
    $profile = (string) get('/engineer/profile')->assertDontSee(SUPPLEMENT_TEXT)->assertDontSee(supplementErasure($erased))->getContent();
    expect(substr_count($profile, '本文を消した日時</dt>'))->toBe(1)->and(substr_count($profile, '本文</dt>'))->toBe(1);
    get(supplementErasure($erased))->assertDontSee(SUPPLEMENT_TEXT);

    foreach ([UserRole::Agent, UserRole::Owner] as $role) {
        supplementLogin($role);
        expect(supplementSection(supplementLeadUrl($engineer), '本人の補足'))->toBe(['2027-02-01 10:00', '残す補足', '本人が 2027-02-01 15:00 に消した']);
        foreach ([supplementLeadUrl($engineer), "/agent/engineers/{$engineer->id}"] as $url) {
            get($url)->assertDontSee(SUPPLEMENT_TEXT);
        }
    }
});

test('[U4-2] オーナー・エージェント・クライアント担当者は、消す確認も操作も、id の有無によらず 403、未ログインは /login。担当者の画面に消す入口は無い', function () {
    $engineer = supplementEngineer();
    $supplement = supplementOf($engineer);
    $stored = storedSupplements();
    $sends = [];
    foreach ([$supplement->id, $supplement->id + 1000] as $id) {
        $sends[] = fn (): TestResponse => get(supplementErasure($id));
        $sends[] = fn (): TestResponse => delete(supplementErasure($id));
    }

    foreach ($sends as $send) {
        $send()->assertRedirect('/login');
    }
    foreach ([UserRole::Agent, UserRole::Owner, UserRole::ClientContact] as $role) {
        supplementLogin($role);
        foreach ($sends as $send) {
            $send()->assertForbidden()->assertDontSee(SUPPLEMENT_TEXT);
        }
        if ($role !== UserRole::ClientContact) {
            expect(implode(supplementSection(supplementLeadUrl($engineer), '本人の補足') ?? []))->not->toContain('消す');
            foreach ([supplementLeadUrl($engineer), "/agent/engineers/{$engineer->id}"] as $url) {
                get($url)->assertOk()->assertDontSee('interview-supplements');
            }
        }
    }
    expect(storedSupplements())->toBe($stored);
});

test('[U4-2] 鈴木 次郎が花子の補足を消そうとすると、無い id と同じ 404 で、本文は残る。もう消してあるものでも、消してあるとは分からない', function (bool $erased) {
    $supplement = supplementOf(supplementEngineer());
    if ($erased) {
        (new EraseInterviewSupplement)->handle($supplement);
    }
    $stored = storedSupplements();
    // 次郎も、自分の登録のある人
    $lead = EngineerLead::factory()->createOne(['email' => 'jiro@example.com']);
    $jiro = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['email' => 'jiro@example.com']))->for($lead)->createOne();
    supplementLogin($jiro);

    foreach ([$supplement->id, $supplement->id + 1000] as $id) {
        get(supplementErasure($id))->assertNotFound()->assertDontSee(SUPPLEMENT_TEXT);
        delete(supplementErasure($id))->assertNotFound()->assertSessionMissing('errors');
    }
    expect(storedSupplements())->toBe($stored);
})->with(['本文がある' => [false], 'もう消してある' => [true]]);

test('[U4-2] 見込みとメールアドレスが違う人は、自分の見込みの補足でも消せず 404', function () {
    $engineer = supplementEngineer(['email' => 'hanako@example.net']);
    $supplement = supplementOf($engineer);
    $stored = storedSupplements();
    supplementLogin($engineer);

    get(supplementErasure($supplement))->assertNotFound();
    delete(supplementErasure($supplement))->assertNotFound();
    expect(storedSupplements())->toBe($stored);
});

test('[U4-2] Policy: 本文を消せるのは、自分の補足だけ。ほかのエンジニアは 404、ほかのロールは 403。Policy が拒否すれば、確認も操作も 403', function () {
    $engineer = supplementEngineer();
    $supplement = supplementOf($engineer);
    $hanako = User::query()->findOrFail($engineer->user_id);
    $status = fn (User $user): int => PolicyProbe::status($user, 'erase', $supplement);

    expect($status($hanako))->toBe(200)
        ->and($status(User::factory()->engineer()->createOne()))->toBe(404)
        ->and($status(User::factory()->agent()->createOne()))->toBe(403)
        ->and($status(User::factory()->owner()->createOne()))->toBe(403)
        ->and($status(User::factory()->clientContact()->createOne()))->toBe(403);

    actingAs($hanako);
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'erase' ? false : null);
    get(supplementErasure($supplement))->assertForbidden();
    delete(supplementErasure($supplement))->assertForbidden();
    expect(storedSupplements()[0]['content'])->toBe(SUPPLEMENT_TEXT);
});

test('[U4-3] もう消してある補足は、確認の画面も消す操作も、もう消してあることを出し、最初に消した日時は変わらない', function () {
    $engineer = supplementEngineer();
    $supplement = supplementOf($engineer);
    supplementLogin($engineer);
    delete(supplementErasure($supplement))->assertSessionHasNoErrors();
    $stored = storedSupplements();
    travelTo(CarbonImmutable::parse('2027-02-03 09:00:00', 'Asia/Tokyo'));

    foreach ([fn (): TestResponse => get(supplementErasure($supplement)), fn (): TestResponse => delete(supplementErasure($supplement))] as $send) {
        $send()->assertRedirect('/engineer/profile')->assertSessionHasErrors(['interview_supplement_erasure' => SUPPLEMENT_ERASED])->assertSessionMissing('notice');
        // assertSessionHasErrors の後では、JSON で持つセッションの誤りの文が次の画面に渡らないので、送り直してから開く
        $send();
        get('/engineer/profile')->assertOk()->assertSee(SUPPLEMENT_ERASED)->assertSee('2027-02-01 10:00');
    }
    expect(storedSupplements())->toBe($stored);
});

test('[U4-3] 2つの要求が同時に届いても、後のほうはロックして読み直した今の行を見て断り、最初に消した日時は変わらない', function () {
    // $stale は、もう一方の要求が消す前に読んだもの
    $stale = supplementOf(supplementEngineer());
    (new EraseInterviewSupplement)->handle($stale);
    $stored = storedSupplements();
    travelTo(CarbonImmutable::parse('2027-02-03 09:00:00', 'Asia/Tokyo'));
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(fn () => (new EraseInterviewSupplement)->handle($stale))->toThrow(InterviewSupplementAlreadyErasedException::class)
        ->and($queries)->toHaveCount(1)
        ->and($queries[0])->toContain('from `interview_supplements`')->toEndWith('for update')
        ->and(storedSupplements())->toBe($stored);
});

test('[U4-3] 要求が補足を読んだ直後に、もう一方の要求が消し終えても、500 にならず、もう消してあることを出す', function () {
    $engineer = supplementEngineer();
    $supplement = supplementOf($engineer);
    supplementLogin($engineer);
    $raced = false;
    // ルートが補足を読んだ直後に、もう一方の要求が消す
    InterviewSupplement::retrieved(function () use (&$raced, $supplement): void {
        if (! $raced) {
            $raced = true;
            DB::table('interview_supplements')->where('id', $supplement->id)->update(['content' => null, 'erased_at' => '2027-02-01 09:59:59']);
        }
    });

    delete(supplementErasure($supplement))->assertRedirect('/engineer/profile')->assertSessionHasErrors(['interview_supplement_erasure' => SUPPLEMENT_ERASED]);

    expect($raced)->toBeTrue()->and(storedSupplements()[0]['erased_at'])->toBe('2027-02-01 09:59:59');
});

test('[U4-3] 本文を空にして消した日時を入れるのは1つの更新で、本文が空なのに日時の無い行と、日時があるのに本文の残る行は、DB が拒否する', function () {
    $supplement = supplementOf(supplementEngineer());
    foreach ([['content' => null], ['erased_at' => '2027-02-01 10:00:00']] as $half) {
        expect(fn () => DB::table('interview_supplements')->where('id', $supplement->id)->update($half))->toThrow(QueryException::class, 'interview_supplements_erasure_check');
    }
    expect(fn () => InterviewSupplement::factory()->create(['content' => null]))->toThrow(QueryException::class, 'interview_supplements_erasure_check');

    (new EraseInterviewSupplement)->handle($supplement);
    expect(storedSupplements()[0]['content'])->toBeNull();
});

test('[U4-4] エンジニアの詳細の件数といちばん新しい日時は、本文のある補足だけのもの。全部消してあれば「まだありません」と出て、リンクも出ない', function () {
    $engineer = supplementEngineer();
    $older = supplementOf($engineer);
    travelTo(CarbonImmutable::parse('2027-02-02 15:30:00', 'Asia/Tokyo'));
    $newer = supplementOf($engineer, '2件目');
    supplementLogin(UserRole::Agent);
    $url = "/agent/engineers/{$engineer->id}";

    (new EraseInterviewSupplement)->handle($newer);
    expect(supplementSection($url, '本人の補足'))->toBe(['本人の補足 1件（いちばん新しいもの: 2027-02-01 10:00）', '見込みエンジニアの詳細で読む']);

    (new EraseInterviewSupplement)->handle($older);
    expect(supplementSection($url, '本人の補足'))->toBe([SUPPLEMENT_NONE])
        // 見込みの詳細には、消した跡が残る
        ->and(supplementSection(supplementLeadUrl($engineer), '本人の補足'))->toBe(['本人が 2027-02-02 15:30 に消した', '本人が 2027-02-02 15:30 に消した']);
});

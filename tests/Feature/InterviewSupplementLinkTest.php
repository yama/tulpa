<?php

use App\Actions\CancelInterviewSupplementLink;
use App\Actions\DeleteEngineerLead;
use App\Actions\InterviewSupplementLinkRules;
use App\Actions\IssueInterviewSupplementLink;
use App\Actions\ReissueInterviewSupplementLink;
use App\Actions\SendInterviewSupplement;
use App\Enums\EngineerLeadStatus;
use App\Enums\UserRole;
use App\Exceptions\InterviewSupplementNotSavedException;
use App\Http\Controllers\Agent\InterviewSupplementLinkController as AgentLinkController;
use App\Http\Requests\WriteInterviewSupplementRequest;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\Invitation;
use App\Models\User;
use App\Services\LinkIssuance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\PageHeading;
use Tests\Support\PolicyProbe;
use Tests\Support\RegistrationForm;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\from;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withSession;

// 正式登録の前の人に渡す、面談の補足を書くリンク（ExecPlan 036 U2・U3。access-control-and-roles.md「6.18」、open-questions.md「2.23」）。
// テストの名前の先頭の [Um-n] は、受け入れ条件の [Um] の n 行目。別のプロセスと本当に重ねるのは InterviewSupplementLinkRaceTest、
// 別の画面の直前の入力の扱いの全部は OldInputScreenTest

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-02-01 10:00:00', 'Asia/Tokyo'));
    RegistrationForm::config();
});

const LINK_TEXT = 'チームの設計を2年まとめた経験を話せませんでした';
const LINK_TOKEN = 'Hq7tokenHq7tokenHq7tokenHq7tokenHq7token';
const LINK_PATH = '/interview-supplements/'.LINK_TOKEN;
const LINK_UNKNOWN = '/interview-supplements/unknown';
const LINK_RECEIVED = '/interview-supplements/received';
const LINK_CSRF = 'supplement-link-csrf-token-supplement-li';

/**
 * 例の値の花子（正式登録の前。保留。担当者は佐藤で、面談メモがある）
 *
 * @param  array<string, mixed>  $attributes
 */
function linkLead(array $attributes = []): EngineerLead
{
    $sato = User::query()->where('name', '佐藤')->first() ?? User::factory()->agent()->createOne(['name' => '佐藤']);
    $lead = EngineerLead::factory()->createOne([
        'name' => '山田 花子', 'email' => 'hanako@example.com', 'residence' => '東京都', 'skills' => 'PHP、Laravel', 'status' => EngineerLeadStatus::OnHold,
        'interview_scheduled_at' => '2027-01-14 10:00:00', 'next_action_on' => '2027-02-10', 'assigned_agent_id' => $sato->id, ...$attributes,
    ]);
    InterviewNote::factory()->for($lead)->for($sato, 'author')->createOne(['content' => '設計の経験が長い']);

    return $lead;
}

/**
 * 花子に渡したリンク（値は LINK_TOKEN。期限は 2027-02-08 10:00）
 *
 * @param  array<string, mixed>  $attributes
 */
function linkFor(EngineerLead $lead, array $attributes = []): InterviewSupplementLink
{
    return InterviewSupplementLink::factory()->for($lead)->withToken(LINK_TOKEN)->createOne($attributes);
}

function linkIssuePath(EngineerLead $lead): string
{
    return "/agent/engineer-leads/{$lead->id}/supplement-link/create";
}

/**
 * 画面を開いて、リンクを出す
 *
 * @return TestResponse<Response>
 */
function linkIssue(SessionClient $client, EngineerLead $lead): TestResponse
{
    preg_match('/name="form_key" value="(\w+)"/', (string) $client->get(linkIssuePath($lead))->getContent(), $matches);

    return $client->post(linkIssuePath($lead), ['form_key' => $matches[1] ?? '']);
}

/**
 * ログインした利用者
 */
function linkAgent(UserRole $role = UserRole::Agent): SessionClient
{
    $user = User::factory()->createOne(['role' => $role]);
    $client = new SessionClient('10.0.0.9');
    $client->post('/login', ['email' => $user->email, 'password' => 'password'])->assertRedirect();

    return $client;
}

/**
 * 出したリンクの画面から、リンクの URL を読む
 *
 * @param  TestResponse<Response>  $issued
 */
function linkUrl(TestResponse $issued): string
{
    expect(preg_match_all('#https?://[^\s"<]+/interview-supplements/\w{40}#', (string) $issued->assertOk()->getContent(), $matches))->toBe(1);

    return $matches[0][0];
}

/**
 * 応答の本文から、送信の印とリンクの値だけを除いたもの
 *
 * @param  TestResponse<Response>  $response
 */
function linkBody(TestResponse $response): string
{
    $body = (string) preg_replace('/(name="_token" value|data-csrf)="[^"]*"/', '$1=""', (string) $response->getContent());

    return (string) preg_replace('#(/interview-supplements)/\w{40}#', '$1/', $body);
}

/**
 * 状態コード・本文・ヘッダー（日時・クッキー・回数の制限の残りを除く）
 *
 * @param  TestResponse<Response>  $response
 * @return array{int, string, array<string, mixed>}
 */
function linkAnswer(TestResponse $response): array
{
    $headers = array_diff_key($response->headers->all(), array_flip(['date', 'set-cookie', 'x-ratelimit-limit', 'x-ratelimit-remaining']));
    ksort($headers);

    return [$response->getStatusCode(), linkBody($response), $headers];
}

/**
 * JSON の \uXXXX の形の文字を、元の文字に戻したもの（入れ子の JSON の、バックスラッシュが重なった形も）。
 * セッションは JSON で保存されるので、戻さないと、日本語が残っていても見つからない
 */
function linkPlain(string $stored): string
{
    return (string) preg_replace_callback('/(?:\\\\+u[0-9a-f]{4})+/i', function (array $matches): string {
        $decoded = json_decode('"'.preg_replace('/\\\\+u/', '\\u', $matches[0]).'"');

        return is_string($decoded) ? $decoded : $matches[0];
    }, $stored);
}

/**
 * 受け取った人に出してはいけない値のうち、応答の本文かヘッダーに出ているもの
 *
 * @param  TestResponse<Response>  $response
 * @return list<string>
 */
function linkLeaks(TestResponse $response): array
{
    // 文字の実体参照・URL の符号・JSON の \uXXXX の形で出たものも、元の文字に戻して見る
    $all = linkPlain(rawurldecode(html_entity_decode($response->headers."\n".$response->getContent())));
    $found = array_filter(LINK_SECRETS, fn (string $pattern): bool => preg_match($pattern, $all) === 1);

    return array_keys($found);
}

/** 受け取った人に出してはいけない値（名前 => 当たる形） */
const LINK_SECRETS = [
    '氏名' => '/山田|花子/u', 'メールアドレス' => '/hanako/i', '居住地' => '/東京都/u', 'スキル' => '/Laravel/i', '状態' => '/保留|on_hold|継続フォロー|見送り|未判断/u',
    '面談の確定日時' => '/2027-01-14|1月14日/u', '期日' => '/2027-02-10|2月10日/u', '担当者' => '/佐藤/u', '面談メモ' => '/設計の経験が長い/u',
    '前に届いた補足' => '/前に届いた文/u', '残りの通数' => '/(残り|あと|まだ)[^。<]{0,10}[0-9０-９]+\s*通|[0-9０-９]+\s*通目/u', '期限' => '/2027-02-08|2月8日/u',
];

test('[U2-1] 正常系の通し: 佐藤がリンクを出すと、リンクと期限が1回だけ出る。ログアウトした別のブラウザで開いて送ると、届いたことが出て、詳細の「本人の補足」に、日時・本文・印が出る', function (UserRole $role) {
    $lead = linkLead();
    $agent = linkAgent($role);
    $detail = "/agent/engineer-leads/{$lead->id}";
    $agent->get($detail)->assertOk()->assertSee('href="'.url(linkIssuePath($lead)).'"', false);
    PageHeading::assertOne((string) $agent->get(linkIssuePath($lead))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent(), '補足を書くリンクを出す');

    $issued = linkIssue($agent, $lead)->assertHeader('Cache-Control', 'no-store, private');
    $url = linkUrl($issued);
    expect(substr_count((string) $issued->getContent(), '2027-02-08 10:00'))->toBe(1);
    // 1回だけ。詳細にも、出す画面を開き直しても、リンクは出ない
    $token = basename($url);
    $agent->get(linkIssuePath($lead))->assertRedirect($detail);
    $agent->get($detail)->assertOk()->assertDontSee($token)->assertSee('補足を書くリンクは、もう出してあります。')->assertDontSee(linkIssuePath($lead));

    $guest = new SessionClient('10.0.0.1');
    PageHeading::assertOne((string) $guest->get($url)->assertOk()->getContent(), '面談の補足');
    $guest->post($url, ['content' => LINK_TEXT])->assertRedirect(url(LINK_RECEIVED));
    PageHeading::assertOne((string) $guest->get(LINK_RECEIVED)->assertOk()->getContent(), '面談の補足が届きました');

    expect(InterviewSupplement::query()->sole()->engineer_lead_id)->toBe($lead->id);
    $agent->get($detail)->assertOk()->assertSeeInOrder(['面談メモ', '本人の補足', 'リンクから届いた文です。本人が書いたかは確かめていません。', '届いた日時', '2027-02-01 10:00', LINK_TEXT, '正式登録']);
})->with([UserRole::Agent, UserRole::Owner]);

test('[U2-2] 状態・面談の記録・招待中かによらずリンクを出せて書け、開いた画面の応答は1字も変わらない', function () {
    $agent = linkAgent();
    $guest = new SessionClient('10.0.0.1');
    $guest->get(LINK_UNKNOWN);
    $leads = [
        '未判断で、面談の記録が無い' => EngineerLead::factory()->createOne(),
        '招待中' => tap(linkLead(['email' => 'invited@example.com']), fn (EngineerLead $lead) => Invitation::factory()->createOne(['engineer_lead_id' => $lead->id])),
    ];
    foreach (EngineerLeadStatus::cases() as $status) {
        $leads[$status->value] = linkLead(['status' => $status]);
        $leads["{$status->value}で、面談の記録が無い"] = EngineerLead::factory()->createOne(['status' => $status]);
    }
    $answers = [];
    foreach ($leads as $name => $lead) {
        Cache::flush();
        $url = linkUrl(linkIssue($agent, $lead));
        $answers[$name] = linkAnswer($guest->get($url)->assertOk());
        $guest->post($url, ['content' => LINK_TEXT])->assertRedirect(url(LINK_RECEIVED));
        expect($lead->interviewSupplements()->count())->toBe(1, $name);
        // 1通届いた後も、同じ画面のまま（残りの通数と、前の補足を出さない）
        $answers["{$name}（1通の後）"] = linkAnswer($guest->get($url)->assertOk());
    }

    expect(count($leads))->toBe(2 + 2 * count(EngineerLeadStatus::cases()));
    foreach ($answers as $name => $answer) {
        expect($answer === $answers['未判断で、面談の記録が無い'])->toBeTrue("{$name} で、開いた画面が変わる");
    }
});

test('[U2-3] 開いた画面・入力の誤りで戻った画面・送った後の画面・使えないリンクの画面の本文とヘッダーに、花子の情報・担当者の付けた値・前の補足・残りの通数が、1つも出ない', function () {
    $lead = linkLead();
    linkFor($lead, ['received_count' => 1]);
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne(['content' => '前に届いた文']);
    $guest = new SessionClient('10.0.0.1');

    $screens = ['開いた画面' => $guest->get(LINK_PATH)->assertOk()];
    $guest->post(LINK_PATH, ['content' => ''])->assertRedirect(url(LINK_PATH));
    $screens['誤りで戻った画面'] = $guest->get(LINK_PATH)->assertOk()->assertSee('role="alert"', false);
    $screens['送った応答'] = $guest->post(LINK_PATH, ['content' => LINK_TEXT])->assertRedirect(url(LINK_RECEIVED));
    $screens['送った後の画面'] = $guest->get(LINK_RECEIVED)->assertOk();
    $screens['使えないリンク'] = $guest->get(LINK_UNKNOWN)->assertNotFound();

    foreach ($screens as $name => $response) {
        expect(linkLeaks($response))->toBe([], $name);
    }
});

test('[U2-3] 漏れの検査は、値を1つだけ出す画面を見つける', function (string $name, string $value) {
    linkFor(linkLead());
    // 画面に出る問い合わせ先に混ぜて、値を1つだけ出す
    RegistrationForm::config(['contact' => "contact@example.com {$value}"]);

    expect(linkLeaks(get(LINK_PATH)->assertOk()))->toBe([$name]);
})->with([
    ['氏名', '山田 花子'], ['メールアドレス', 'hanako@example.com'], ['居住地', '東京都'], ['スキル', 'PHP、Laravel'], ['状態', '保留'], ['面談の確定日時', '2027-01-14 10:00'],
    ['期日', '2027-02-10'], ['担当者', '佐藤'], ['面談メモ', '設計の経験が長い'], ['前に届いた補足', '前に届いた文'], ['残りの通数', 'あと2通送れます'], ['残りの通数', '残り 2 通'], ['期限', '2027-02-08 10:00'],
]);

test('[U2-3] 漏れの検査は、ヘッダーに出した値も見つける', function () {
    linkFor(linkLead());
    $response = get(LINK_PATH)->assertOk();
    $response->headers->set('X-Lead', 'hanako@example.com');

    expect(linkLeaks($response))->toBe(['メールアドレス']);
});

test('[U2-3] 漏れの検査は、URL の符号や JSON の形に変わった日本語も見つける', function (string $value) {
    linkFor(linkLead());
    $response = get(LINK_PATH)->assertOk();
    $response->headers->set('X-Lead', $value);

    expect(linkLeaks($response))->toBe(['氏名']);
})->with(['URL の符号' => rawurlencode('山田 花子'), 'JSON' => (string) json_encode(['name' => '山田 花子']), '入れ子の JSON' => (string) json_encode(['lead' => json_encode(['name' => '山田 花子'])])]);

test('[U2-3] 開いた画面に、会社名・登録フォームと同じ使い道・プライバシーポリシー・問い合わせ先・読む人・書かない情報の案内・確かめていないこと・3通までが出て、面談の結果が分かる語は出ない', function () {
    linkFor(linkLead());
    expect(preg_match('/見本エージェントが、(.+?)のために使います。/u', html_entity_decode((string) get('/engineer-registration')->assertOk()->getContent()), $form))->toBe(1);

    $page = get(LINK_PATH)->assertOk()->assertSeeInOrder([
        '見本エージェントへ送れます。書かなくてもかまいません。', '読むのは、見本エージェントのエージェントとオーナーです。', ($form[1] ?? '').'のために使います。',
        'href="https://example.com/privacy"', '問い合わせ先: contact@example.com', '本人が書いたかは確かめていません。', '1つのリンクで送れるのは、3通までです。',
        '5000文字まで。健康状態、信条、家族のことなど、紹介の判断に要らない情報は書かないでください。',
    ], false);
    foreach (['評価', '合否', '不採用', '見送り', '保留', '面談メモ', '結果', 'お早め', '期限'] as $word) {
        $page->assertDontSee($word);
    }
});

test('[U2-4] 送った後の画面に、届いたこと・直す消すときの連絡先・正式登録した後も自分の画面には出ないことが出る', function () {
    linkFor(linkLead());
    $guest = new SessionClient('10.0.0.1');
    $guest->post(LINK_PATH, ['content' => LINK_TEXT]);

    $guest->get(LINK_RECEIVED)->assertOk()->assertSeeInOrder(['見本エージェントに届きました。', '直したいとき、消したいときは、リンクを送った担当者か、問い合わせ先（contact@example.com）へ連絡してください。', '正式に登録した後も、送った文は、自分の画面には出ません。']);
});

test('[U2-5] 送った後の画面は、リンクの値も書いた文も出さず、読み込み直しても2通目は届かない。送っていない人が直に開くと、使えないリンクと同じ応答になる', function () {
    linkFor(linkLead());
    $guest = new SessionClient('10.0.0.1');
    // 入力の誤りで戻る前は、本文がセッションにある（下の「残らない」が、読める形で見ていること）
    $guest->post(LINK_PATH, ['content' => LINK_TEXT.str_repeat('長', 5000)]);
    expect(linkPlain($guest->storedSession()))->toContain(LINK_TEXT);
    $location = (string) $guest->post(LINK_PATH, ['content' => LINK_TEXT])->headers->get('Location');
    expect($location)->toBe(url(LINK_RECEIVED))->and($location)->not->toContain(LINK_TOKEN);

    // 送った直後（画面を開く前）も、画面を開いた後も、書いた文は、送った人のセッションに残らない
    expect(linkPlain($guest->storedSession()))->toContain('interview_supplement_received')->and(linkPlain($guest->storedSession()))->not->toContain('チームの設計');

    foreach (range(1, 3) as $ignored) {
        $guest->get(LINK_RECEIVED)->assertOk()->assertDontSee(LINK_TEXT)->assertDontSee(LINK_TOKEN);
    }
    expect(InterviewSupplement::query()->count())->toBe(1)
        ->and(linkPlain($guest->storedSession()))->not->toContain('チームの設計');

    $other = new SessionClient('10.0.0.2');
    $other->get(LINK_UNKNOWN);
    expect(linkAnswer($other->get(LINK_RECEIVED)))->toBe(linkAnswer($other->get(LINK_UNKNOWN)));
});

test('[U2-5][U2-6] 送った後に、会社名などの設定が足りなくなると、送った後の画面も、使えないリンクと同じ応答になる', function (string $key) {
    linkFor(linkLead());
    $guest = new SessionClient('10.0.0.1');
    $guest->get(LINK_UNKNOWN);
    $unknown = linkAnswer($guest->get(LINK_UNKNOWN));
    $guest->post(LINK_PATH, ['content' => LINK_TEXT])->assertRedirect(url(LINK_RECEIVED));
    RegistrationForm::config([$key => '']);

    expect(linkAnswer($guest->get(LINK_RECEIVED)))->toBe($unknown);
})->with(['company_name', 'privacy_policy_url', 'contact']);

/**
 * 使えないリンクの理由ごとの、その状態を作る操作
 *
 * @return array<string, Closure(EngineerLead, InterviewSupplementLink): mixed>
 */
function linkUnusableReasons(): array
{
    return [
        '期限ちょうど' => fn () => travelTo(CarbonImmutable::parse('2027-02-08 10:00:00', 'Asia/Tokyo')),
        '期限を過ぎた後' => fn () => travelTo(CarbonImmutable::parse('2027-02-09 10:00:00', 'Asia/Tokyo')),
        '3通届いた後' => fn (EngineerLead $lead, InterviewSupplementLink $link) => $link->forceFill(['received_count' => 3])->save(),
        '正式登録済み' => fn (EngineerLead $lead) => Engineer::factory()->for($lead)->createOne(),
        '見込みが消えた' => fn (EngineerLead $lead) => app(DeleteEngineerLead::class)->handle(User::factory()->agent()->createOne(), $lead),
        '会社名が無い' => fn () => RegistrationForm::config(['company_name' => '']),
        'プライバシーポリシーが無い' => fn () => RegistrationForm::config(['privacy_policy_url' => '']),
        '問い合わせ先が無い' => fn () => RegistrationForm::config(['contact' => null]),
        '別の値に替わった' => fn (EngineerLead $lead, InterviewSupplementLink $link) => $link->forceFill(['token_hash' => InterviewSupplementLinkRules::hash('other')])->save(),
    ];
}

test('[U2-6] 使えないリンクは、理由によらず、開いても、正しい入力でも空の入力でも送っても、状態コード・本文・ヘッダーが同じ 404 で、補足は増えず、ログにも何も書かない', function (string $reason) {
    $lead = linkLead();
    $link = linkFor($lead);
    // Livewire の、最初の応答にだけ足される行を先に出す
    get(LINK_UNKNOWN);
    $unknown = linkAnswer(get(LINK_UNKNOWN));
    expect($unknown[0])->toBe(404)->and($unknown[1])->toContain('このリンクは使えません');
    get(LINK_PATH)->assertOk();
    linkUnusableReasons()[$reason]($lead, $link);
    $before = DB::table('interview_supplements')->count();

    [$answers, $log] = TraceLog::capture(fn (): array => array_map(linkAnswer(...), [
        '開く' => get(LINK_PATH),
        '送る' => post(LINK_PATH, ['content' => LINK_TEXT]),
        '空で送る' => post(LINK_PATH, ['content' => '']),
        '欄なしで送る' => post(LINK_PATH),
        '長すぎる' => post(LINK_PATH, ['content' => str_repeat('長', 5001)]),
        '文字でない' => post(LINK_PATH, ['content' => ['a']]),
        'でたらめな値へ送る' => post(LINK_UNKNOWN, ['content' => '']),
        '記号の値を開く' => get('/interview-supplements/%3Cb%3E'),
        '長い値を開く' => get('/interview-supplements/'.str_repeat('a', 300)),
    ]));

    foreach ($answers as $name => $answer) {
        expect($answer)->toBe($unknown, "{$reason}: {$name}");
    }
    expect(DB::table('interview_supplements')->count())->toBe($before)
        ->and(trim($log))->toBe('')
        ->and(session()->has('_old_input'))->toBeFalse();
})->with(array_keys(linkUnusableReasons()));

/**
 * 環境と APP_URL を変える。CSRF の検査は環境が testing のときだけ外れるので、セッションに印を入れ、送信にも付ける
 */
function linkEnvironment(string $environment, string $url): void
{
    app()->detectEnvironment(fn (): string => $environment);
    config(['app.url' => $url]);
    withSession(['_token' => LINK_CSRF]);
}

test('[U2-6][U2-15] 本番の APP_URL が http:// なら、渡したリンクは、でたらめな値と同じ 404 で、補足は増えない。直すと、期限まで使える', function () {
    linkFor(linkLead());
    get(LINK_UNKNOWN);
    $unknown = linkAnswer(get(LINK_UNKNOWN));
    linkEnvironment('production', 'http://tulpa.example');
    foreach ([get(LINK_PATH), post(LINK_PATH, ['content' => LINK_TEXT, '_token' => LINK_CSRF]), post(LINK_PATH, ['content' => '', '_token' => LINK_CSRF])] as $response) {
        expect(linkAnswer($response))->toBe($unknown);
    }
    expect(InterviewSupplement::query()->count())->toBe(0);

    linkEnvironment('production', 'https://tulpa.example/');
    // 送り先と移る先は、開いた URL でなく APP_URL から作る
    get(LINK_PATH)->assertOk()->assertSee('action="https://tulpa.example'.LINK_PATH.'"', false);
    post(LINK_PATH, ['content' => '', '_token' => LINK_CSRF])->assertRedirect('https://tulpa.example'.LINK_PATH);
    post(LINK_PATH, ['content' => LINK_TEXT, '_token' => LINK_CSRF])->assertRedirect('https://tulpa.example'.LINK_RECEIVED);
    expect(InterviewSupplement::query()->count())->toBe(1);
});

test('[U2-6] 期限の1秒前なら、開けて書ける', function () {
    linkFor(linkLead());
    travelTo(CarbonImmutable::parse('2027-02-08 09:59:59', 'Asia/Tokyo'));

    get(LINK_PATH)->assertOk();
    post(LINK_PATH, ['content' => LINK_TEXT])->assertRedirect(url(LINK_RECEIVED));
    expect(InterviewSupplement::query()->count())->toBe(1);
});

test('[U2-7] 3通までは送れ、4通目は 404', function () {
    $link = linkFor(linkLead());
    foreach (range(1, 3) as $count) {
        post(LINK_PATH, ['content' => "{$count}通目"])->assertRedirect(url(LINK_RECEIVED));
        expect($link->refresh()->received_count)->toBe($count)->and(InterviewSupplement::query()->count())->toBe($count);
    }
    post(LINK_PATH, ['content' => '4通目'])->assertNotFound();
    get(LINK_PATH)->assertNotFound();
    expect(InterviewSupplement::query()->count())->toBe(3)->and($link->refresh()->received_count)->toBe(3);
});

test('[U2-7] 送信がリンクを確かめた後、ロックの前に、ほかの操作が済んでいたら、読み直して 404 にし、補足は増えない', function (string $reason) {
    $lead = linkLead();
    $link = linkFor($lead);
    $change = linkUnusableReasons()[$reason];
    $before = null;
    $checked = 0;
    // 使えるかの確かめは、入力の検査の前と、操作の中の2回。2回目が済んだ直後（トランザクションとロックの前）に割り込む
    DB::listen(function (QueryExecuted $query) use (&$checked, &$before, $change, $lead, $link): void {
        if (str_contains($query->sql, 'from `engineers`') && ++$checked === 2) {
            $change($lead, $link);
            $before = InterviewSupplement::query()->count();
        }
    });

    post(LINK_PATH, ['content' => LINK_TEXT])->assertNotFound()->assertSee('このリンクは使えません');
    expect($before)->toBe(0)->and(InterviewSupplement::query()->count())->toBe(0);
})->with(['期限ちょうど', '3通届いた後', '正式登録済み', '見込みが消えた', '別の値に替わった']);

test('[U2-7] 送信は、見込み → リンクの順にロックしてから、正式登録かを読み、補足を足し、通数を数える。外側にほかの読み取りを挟まない', function () {
    linkFor(linkLead());
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = (string) preg_replace('/^(select).*? from `(\w+)`.*?( for update)?$|^(insert) into `(\w+)`.*$|^(update) `(\w+)`.*$/', '$1$4$6 $2$5$7$3', $query->sql);
    });
    app(SendInterviewSupplement::class)->handle(LINK_TOKEN, LINK_TEXT);

    expect($queries)->toBe([
        'select interview_supplement_links', 'select engineers',
        'select engineer_leads for update', 'select interview_supplement_links for update', 'select engineers',
        'insert interview_supplements', 'update interview_supplement_links',
    ]);
});

test('[U2-8] 見込みの id・日時・どこから届いたか・消した日時を送っても、見込みはリンクのもの、日時はサーバーの時刻、どこから届いたかはリンクになる', function () {
    $lead = linkLead();
    linkFor($lead);
    $other = EngineerLead::factory()->createOne();
    post(LINK_PATH, [
        'content' => LINK_TEXT, 'id' => 999, 'engineer_lead_id' => $other->id, 'engineerLead' => $other->id, 'lead' => $other->id, 'source' => 'engineer',
        'logged_at' => '2020-01-01 00:00:00', 'erased_at' => '2020-01-01 00:00:00', 'received_count' => 0, 'expires_at' => '2030-01-01 00:00:00', 'token' => 'other',
    ])->assertRedirect(url(LINK_RECEIVED));

    $row = get_object_vars(DB::table('interview_supplements')->sole());
    expect($row['id'])->not->toBe(999)
        ->and(array_diff_key($row, ['id' => true]))->toBe(['engineer_lead_id' => $lead->id, 'source' => 'link', 'content' => LINK_TEXT, 'logged_at' => '2027-02-01 10:00:00', 'erased_at' => null])
        ->and(DB::table('interview_supplement_links')->sole())->toMatchObject(['received_count' => 1, 'expires_at' => '2027-02-08 10:00:00']);
});

test('[U2-9] 空・空白だけ・長すぎる・文字でない本文は、同じリンクの画面に理由が出て増えず、入力は残り、通数も減らない', function (mixed $content, string $message) {
    $link = linkFor(linkLead());

    // 直前に開いた画面でなく、送ったリンクの画面へ戻る
    from('/login')->post(LINK_PATH, ['content' => $content])->assertRedirect(url(LINK_PATH));
    $page = get(LINK_PATH)->assertOk()->assertSee($message);
    if (is_string($content) && mb_strlen($content) > 5000) {
        $page->assertSee($content);
    }
    expect(InterviewSupplement::query()->count())->toBe(0)->and($link->refresh()->received_count)->toBe(0);
})->with([
    '空' => ['', '面談の補足'],
    '空白だけ' => [" \n　", '面談の補足'],
    '長すぎる' => [str_repeat('長', WriteInterviewSupplementRequest::CONTENT_MAX + 1), '5000'],
    '文字でない' => [['a'], '面談の補足は文字で入力してください。'],
]);

test('[U2-9] 上限ちょうどの文は、改行を2文字で送っても届く', function () {
    linkFor(linkLead());
    post(LINK_PATH, ['content' => str_repeat("長\r\n", 2499).'長い'])->assertRedirect(url(LINK_RECEIVED));

    expect(mb_strlen((string) InterviewSupplement::query()->sole()->content))->toBe(5000);
});

test('[U2-9] 入力の誤りの後、戻る前に別の画面を開くと、その画面に本文も誤りの文も出ない', function (string $other) {
    linkFor(linkLead());
    InterviewSupplementLink::factory()->withToken('other')->createOne();
    post(LINK_PATH, ['content' => 'よその画面に出ない本文'.str_repeat('長', 5000)]);

    get($other)->assertOk()->assertDontSee('よその画面に出ない本文')->assertDontSee('5000 文字以内')->assertDontSee('5000文字以内');
})->with(['別の人のリンク' => '/interview-supplements/other', '登録フォーム' => '/engineer-registration', 'ログイン' => '/login', '再設定' => '/forgot-password']);

test('[U2-10] エンジニアとクライアント担当者は、リンクを出す画面も操作も、id の有無によらず 403。未ログインは /login。リンクはできない', function () {
    $lead = linkLead();
    $paths = [linkIssuePath($lead), '/agent/engineer-leads/999999/supplement-link/create'];
    foreach ($paths as $path) {
        get($path)->assertRedirect('/login');
        post($path)->assertRedirect('/login');
    }
    foreach ([User::factory()->engineer()->createOne(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        foreach ($paths as $path) {
            get($path)->assertForbidden();
            post($path)->assertForbidden();
        }
    }
    expect(InterviewSupplementLink::query()->count())->toBe(0);
});

test('[U2-10] ログイン中の人がリンクを開く・送る・送った後の画面を開くと、自分の入口へ送られ、補足は増えない', function (UserRole $role) {
    linkFor(linkLead());
    actingAs(User::factory()->createOne(['role' => $role]));

    foreach ([get(LINK_PATH), post(LINK_PATH, ['content' => LINK_TEXT]), get(LINK_UNKNOWN), get(LINK_RECEIVED)] as $response) {
        $response->assertRedirect(route('home'));
    }
    get('/')->assertRedirect(route($role->homeRouteName()));
    expect(InterviewSupplement::query()->count())->toBe(0);
})->with(UserRole::cases());

test('[U2-10] Policy: リンクを出せるのはエージェントとオーナーだけ。Policy が拒否すれば、画面も操作も 403', function () {
    $lead = linkLead();
    foreach (UserRole::cases() as $role) {
        $expected = in_array($role, [UserRole::Agent, UserRole::Owner], true) ? 200 : 403;
        expect(PolicyProbe::status(User::factory()->createOne(['role' => $role]), 'create', InterviewSupplementLink::class))->toBe($expected, $role->value);
    }
    actingAs(User::factory()->agent()->createOne());
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'create' && ($arguments[0] ?? null) === InterviewSupplementLink::class ? false : null);
    get(linkIssuePath($lead))->assertForbidden();
    post(linkIssuePath($lead))->assertForbidden();
});

test('[U2-11] 開く・送るを合わせて、同じ IP から1分に30回まで。31回目は、使えるリンクでも使えないリンクでも 429。その IP からも登録リンクは開け、登録リンクで使い切っても、こちらは開ける', function () {
    linkFor(linkLead());
    $invitation = '/invitations/'.str_repeat('i', 40);
    Invitation::factory()->withToken(str_repeat('i', 40))->createOne();
    $client = new SessionClient('10.0.0.1');
    foreach (range(1, 10) as $ignored) {
        $client->get(LINK_PATH)->assertOk();
        $client->get(LINK_UNKNOWN)->assertNotFound();
        $client->post(LINK_PATH, ['content' => ''])->assertRedirect(url(LINK_PATH));
    }
    $limited = [$client->get(LINK_PATH), $client->get(LINK_UNKNOWN), $client->post(LINK_PATH, ['content' => LINK_TEXT]), $client->post(LINK_UNKNOWN, ['content' => LINK_TEXT])];
    foreach ($limited as $response) {
        $response->assertTooManyRequests()->assertDontSee(LINK_TOKEN);
        expect(linkBody($response))->toBe(linkBody($limited[0]));
    }
    expect(InterviewSupplement::query()->count())->toBe(0);
    $client->get($invitation)->assertOk();
    (new SessionClient('10.0.0.2'))->get(LINK_PATH)->assertOk();

    $third = new SessionClient('10.0.0.3');
    foreach (range(1, 30) as $ignored) {
        $third->get($invitation);
    }
    $third->get($invitation)->assertTooManyRequests();
    $third->get(LINK_PATH)->assertOk();

    travelTo(now()->addSeconds(60));
    $client->get(LINK_PATH)->assertOk();
});

test('[U2-11] CSRF の印の無い送信は拒否され、補足は増えない', function () {
    linkFor(linkLead());
    linkEnvironment('local', 'http://localhost');

    post(LINK_PATH, ['content' => LINK_TEXT])->assertStatus(419);
    expect(InterviewSupplement::query()->count())->toBe(0);
    post(LINK_PATH, ['content' => LINK_TEXT, '_token' => LINK_CSRF])->assertRedirect(url(LINK_RECEIVED));
});

test('[U2-12] 開いた画面・使えないリンクの画面・送った後の画面に、残させない・外へ URL を渡さない・検索に載せない・埋め込ませない指定が付き、外のサイトのファイルを読み込まない', function () {
    linkFor(linkLead());
    $guest = new SessionClient('10.0.0.1');
    $screens = ['開いた画面' => $guest->get(LINK_PATH)->assertOk(), '使えないリンク' => $guest->get(LINK_UNKNOWN)->assertNotFound(), '使えないリンクへ送る' => $guest->post(LINK_UNKNOWN)->assertNotFound()];
    $guest->post(LINK_PATH, ['content' => LINK_TEXT]);
    $screens['送った後の画面'] = $guest->get(LINK_RECEIVED)->assertOk();

    foreach ($screens as $name => $response) {
        $headers = array_map(fn (string $header): array => $response->headers->all($header), ['cache-control', 'referrer-policy', 'x-robots-tag', 'x-frame-options', 'content-security-policy']);
        expect($headers)->toBe([['no-store, private'], ['same-origin'], ['noindex, nofollow'], ['DENY'], ["frame-ancestors 'none'"]], $name);
        // 画面が指す先のうち、自分のサーバでないもの。人が押すプライバシーポリシーへのリンクだけを許す
        preg_match_all('#(?:https?:)?\\\\?/\\\\?/[^\s"\'<>)]+#i', (string) $response->getContent(), $urls);
        $external = array_values(array_filter($urls[0], fn (string $url): bool => parse_url(stripslashes($url), PHP_URL_HOST) !== 'localhost'));
        expect($external)->toBe($name === '開いた画面' ? ['https://example.com/privacy'] : [], $name);
    }
    expect((string) $screens['開いた画面']->getContent())->toContain('<a href="https://example.com/privacy" class="link" target="_blank" rel="noopener">')
        // 履歴に残る題は、どの人のリンクでも同じ
        ->toContain('<title>面談の補足 - 見本エージェント</title>');
});

test('[U2-12] 何回開いても、通数は減らず、行は変わらない', function () {
    linkFor(linkLead());
    $before = DB::table('interview_supplement_links')->get()->toJson();
    foreach (range(1, 10) as $ignored) {
        get(LINK_PATH)->assertOk();
    }
    expect(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
});

test('[U2-13] 発行の後、リンクの元の値が、DB のどの表にも、佐藤のセッションにも、ログにも無い', function () {
    $lead = linkLead();
    $agent = linkAgent();
    [$issued, $log] = TraceLog::capture(fn (): TestResponse => linkIssue($agent, $lead));
    $token = basename(linkUrl($issued));
    $tables = array_map(fn (string $table): string => $table.DB::table($table)->get()->toJson(), Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false));

    $dump = implode("\n", $tables);
    $session = $agent->storedSession();

    expect($token)->toHaveLength(40)
        ->and($dump)->toContain(hash('sha256', $token))->and($dump)->not->toContain($token)
        ->and($session)->toContain('_token')->and($session)->not->toContain($token)
        ->and($log)->not->toContain($token)
        ->and((string) $issued->headers)->not->toContain($token);
    // 詳細を開いた後のセッションにも残らない
    $agent->get("/agent/engineer-leads/{$lead->id}");
    expect($agent->storedSession())->not->toContain($token);
    expect(InterviewSupplementLink::query()->sole()->toArray())->not->toHaveKey('token_hash');
});

test('[U2-13] 保存の途中で DB の例外が起きると、送れたとは出ず、増えず、通数も減らない。ログ・例外の文・トレース・元の例外・500 の画面に、本文とリンクの値が無い', function (string $failing) {
    $link = linkFor(linkLead());
    // 本番と同じ、詳しい誤りを出さない画面で見る
    config(['app.debug' => false]);
    $isFailed = false;
    // 補足を足す問い合わせか、その後の通数の更新を、値の入った QueryException で失敗させる
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($failing, &$isFailed): void {
        if (! $isFailed && str_starts_with($query, $failing)) {
            $isFailed = true;
            DB::insert('insert into `missing_table` (`a`) values (?)', ['Naiyou']);
        }
    });

    // トレースの引数は先頭の15バイトまでなので、値の先頭を見る
    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(LINK_PATH, ['content' => 'Naiyou']));
    $response->assertInternalServerError();
    expect($isFailed)->toBeTrue()
        ->and($log)->toContain('面談の補足を保存できなかった（SQLSTATE: ')
        // トレースの引数が残る設定で見ていること（ほかの引数は出ている）
        ->toContain('Object(App\\Http\\Requests\\SendInterviewSupplementRequest)')
        ->and($log)->not->toContain('Naiyou')->and($log)->not->toContain(substr(LINK_TOKEN, 0, 8))
        ->and($response->headers.$response->getContent())->not->toContain('Naiyou')->and($response->headers.$response->getContent())->not->toContain(substr(LINK_TOKEN, 0, 8))
        ->and(InterviewSupplement::query()->count())->toBe(0)
        ->and($link->refresh()->received_count)->toBe(0);
    get(LINK_RECEIVED)->assertNotFound();

    $isFailed = false;
    try {
        app(SendInterviewSupplement::class)->handle(LINK_TOKEN, 'Naiyou');
        $thrown = null;
    } catch (InterviewSupplementNotSavedException $exception) {
        $thrown = $exception;
    }
    expect($thrown)->toBeInstanceOf(InterviewSupplementNotSavedException::class)->and($thrown?->getPrevious())->toBeNull();
})->with(['補足' => ['insert into `interview_supplements`'], '通数' => ['update `interview_supplement_links`']]);

test('[U2-13] 開く途中・使えるかを調べる途中で例外が起きても、ログとトレースと 500 の画面に、リンクの値が無い', function (string $method, string $failing) {
    linkFor(linkLead());
    config(['app.debug' => false]);
    DB::connection()->beforeExecuting(function (string $query) use ($failing): void {
        if (str_contains($query, $failing)) {
            throw new RuntimeException('DB が落ちた');
        }
    });
    [$response, $log] = TraceLog::capture(fn (): TestResponse => $method === 'GET' ? get(LINK_PATH) : post(LINK_PATH, ['content' => 'Naiyou']));

    $response->assertInternalServerError();
    expect($log)->toContain('DB が落ちた')->toContain('Object(')
        ->and($log)->not->toContain(substr(LINK_TOKEN, 0, 8))->and($log)->not->toContain('Naiyou')
        ->and($response->headers.$response->getContent())->not->toContain(substr(LINK_TOKEN, 0, 8))->and($response->headers.$response->getContent())->not->toContain('Naiyou');
})->with([
    '開く' => ['GET', 'from `interview_supplement_links`'],
    '送る（検査の前）' => ['POST', 'from `interview_supplement_links`'],
    '送る（ロック）' => ['POST', 'for update'],
]);

test('[U2-13] 発行の保存で DB の例外が起きても、ログとトレースと 500 の画面とセッションに、リンクの値が無く、リンクはできない', function () {
    $lead = linkLead();
    $agent = linkAgent();
    preg_match('/name="form_key" value="(\w+)"/', (string) $agent->get(linkIssuePath($lead))->getContent(), $matches);
    config(['app.debug' => false]);
    $made = 0;
    Str::createRandomStringsUsing(function (int $length) use (&$made): string {
        $made++;

        return substr(str_repeat(LINK_TOKEN, 2), 0, $length);
    });
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_starts_with($query, 'insert into `interview_supplement_links`')) {
            throw new RuntimeException('DB が落ちた');
        }
    });
    try {
        [$response, $log] = TraceLog::capture(fn (): TestResponse => $agent->post(linkIssuePath($lead), ['form_key' => $matches[1] ?? '']));
    } finally {
        Str::createRandomStringsNormally();
    }

    $response->assertInternalServerError();
    $all = $log.$response->headers.$response->getContent().$agent->storedSession();
    expect($made)->toBeGreaterThan(0)
        ->and($log)->toContain('DB が落ちた')
        ->and($all)->not->toContain(substr(LINK_TOKEN, 0, 8))
        ->and(InterviewSupplementLink::query()->count())->toBe(0);
});

test('[U2-14] 発行の応答の画面を読み込み直しても、新しいリンクはできず、渡したばかりのリンクは使えるまま。リンクを消した後に読み込み直しても、できない', function () {
    $lead = linkLead();
    $agent = linkAgent();
    preg_match('/name="form_key" value="(\w+)"/', (string) $agent->get(linkIssuePath($lead))->getContent(), $matches);
    $send = fn (): TestResponse => $agent->post(linkIssuePath($lead), ['form_key' => $matches[1] ?? '']);
    $url = linkUrl($send());
    $before = DB::table('interview_supplement_links')->get()->toJson();

    $send()->assertRedirect("/agent/engineer-leads/{$lead->id}");
    $agent->get("/agent/engineer-leads/{$lead->id}")->assertSee(IssueInterviewSupplementLink::ISSUED);
    expect(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
    (new SessionClient('10.0.0.1'))->get($url)->assertOk();

    InterviewSupplementLink::query()->delete();
    $send()->assertRedirect("/agent/engineer-leads/{$lead->id}");
    $agent->get("/agent/engineer-leads/{$lead->id}")->assertSee(AgentLinkController::RESENT);
    // 印の無い送信も受け付けない
    $agent->post(linkIssuePath($lead))->assertRedirect();
    expect(InterviewSupplementLink::query()->count())->toBe(0);
});

test('[U2-14] 確かめた後に、ほかの人の発行・正式登録・削除が割り込んでも、500 にならず、リンクは増えない', function (Closure $interrupt, int $links, int $status) {
    $lead = linkLead();
    $agent = linkAgent();
    preg_match('/name="form_key" value="(\w+)"/', (string) $agent->get(linkIssuePath($lead))->getContent(), $matches);
    $isDone = false;
    // 送信の、ロックの前の確かめが済んだ直後
    DB::listen(function (QueryExecuted $query) use (&$isDone, $interrupt, $lead): void {
        if (! $isDone && str_starts_with($query->sql, 'select exists') && str_contains($query->sql, 'interview_supplement_links')) {
            $isDone = true;
            $interrupt($lead);
        }
    });
    $agent->post(linkIssuePath($lead), ['form_key' => $matches[1] ?? ''])->assertStatus($status);

    expect($isDone)->toBeTrue()->and(InterviewSupplementLink::query()->count())->toBe($links);
})->with([
    '発行' => [fn (EngineerLead $lead) => InterviewSupplementLink::factory()->for($lead)->createOne(), 1, 302],
    '正式登録' => [fn (EngineerLead $lead) => Engineer::factory()->for($lead)->createOne(), 0, 302],
    '削除' => [fn (EngineerLead $lead) => app(DeleteEngineerLead::class)->handle(User::factory()->agent()->createOne(), $lead), 0, 404],
]);

test('[U2-15] 会社名・プライバシーポリシーの URL・問い合わせ先のどれかが空か、本番の APP_URL が http:// なら、詳細に理由が出て、リンクを出せない', function (bool $isFormOpen, ?string $empty, ?string $url, string $reason) {
    $lead = linkLead();
    actingAs(User::factory()->agent()->createOne());
    withSession(['one_time_forms' => ['key']]);
    RegistrationForm::config(['enabled' => $isFormOpen, ...($empty === null ? [] : [$empty => ' '])]);
    if ($url !== null) {
        linkEnvironment('production', $url);
    }
    $detail = route('agent.engineers.leads.show', $lead);

    get($detail)->assertOk()->assertSee($reason)->assertDontSee('supplement-link/create');
    get(linkIssuePath($lead))->assertRedirect($detail);
    post(linkIssuePath($lead), ['form_key' => 'key', '_token' => LINK_CSRF])->assertRedirect($detail)->assertSessionHasErrors(['interview_supplement_link' => IssueInterviewSupplementLink::MISCONFIGURED]);
    expect(InterviewSupplementLink::query()->count())->toBe(0);
})->with([
    '会社名' => [true, 'company_name', null, '会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。'],
    'プライバシーポリシー' => [true, 'privacy_policy_url', null, 'プライバシーポリシーの URL（ENGINEER_REGISTRATION_PRIVACY_POLICY_URL）がありません。'],
    '問い合わせ先' => [true, 'contact', null, '問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。'],
    'フォームを閉じていて、会社名が無い' => [false, 'company_name', null, '会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。'],
    '本番の APP_URL' => [true, null, 'http://tulpa.example', LinkIssuance::REFUSAL],
]);

test('[U2-15] 登録フォームを閉じているだけか、切り替えの値が違うだけなら、出せて書ける。設定を直すと、前に渡したリンクも使える', function (mixed $enabled) {
    RegistrationForm::config(['enabled' => $enabled]);
    $lead = linkLead();
    $url = linkUrl(linkIssue(linkAgent(), $lead));
    $guest = new SessionClient('10.0.0.1');
    RegistrationForm::config(['enabled' => $enabled, 'contact' => '']);
    $guest->get($url)->assertNotFound();
    RegistrationForm::config(['enabled' => $enabled]);

    $guest->get($url)->assertOk();
    $guest->post($url, ['content' => LINK_TEXT])->assertRedirect(url(LINK_RECEIVED));
    $guest->get(LINK_RECEIVED)->assertOk();
    expect($lead->interviewSupplements()->count())->toBe(1);
})->with(['閉じている' => [false], '空' => [null], '違う値' => ['yes']]);

test('[U2-15] 本番のリンクは、要求の Host によらず APP_URL から作る', function () {
    $lead = linkLead();
    actingAs(User::factory()->agent()->createOne());
    linkEnvironment('production', 'https://tulpa.example/');
    withSession(['one_time_forms' => ['key']]);

    $html = (string) post('http://evil.example'.linkIssuePath($lead), ['form_key' => 'key', '_token' => LINK_CSRF])->assertOk()->getContent();
    expect($html)->toMatch('#>\s*https://tulpa\.example/interview-supplements/\w{40}\s*<#');
});

test('[U2-16] 正式登録済みの見込みの詳細には入口が出ず、直接送っても出せない', function () {
    $lead = linkLead();
    Engineer::factory()->for($lead)->createOne();
    actingAs(User::factory()->agent()->createOne());
    withSession(['one_time_forms' => ['key']]);
    $detail = route('agent.engineers.leads.show', $lead);

    get($detail)->assertOk()->assertSee('本人の補足')->assertDontSee('補足を書くリンク')->assertDontSee('supplement-link');
    get(linkIssuePath($lead))->assertRedirect($detail);
    post(linkIssuePath($lead), ['form_key' => 'key'])->assertRedirect($detail)->assertSessionHasErrors(['interview_supplement_link' => IssueInterviewSupplementLink::REGISTERED]);
    expect(InterviewSupplementLink::query()->count())->toBe(0);
});

test('[U2-16] リンクのある見込みを消すと、リンクの行も消え、ほかの見込みのリンクは残る', function () {
    $lead = linkLead();
    linkFor($lead);
    $kept = InterviewSupplementLink::factory()->createOne();
    actingAs(User::factory()->agent()->createOne());

    delete("/agent/engineer-leads/{$lead->id}/deletion")->assertRedirect('/agent/engineers')->assertSessionHasNoErrors();
    expect(InterviewSupplementLink::query()->sole()->id)->toBe($kept->id);
    // ログインしていない人が、消えた見込みのリンクを開く
    (new SessionClient('10.0.0.1'))->get(LINK_PATH)->assertNotFound();
});

test('リンクの表は、見込み1人に2行目と、同じ値のハッシュを、DB が拒否する', function () {
    $link = linkFor(linkLead());

    expect(fn () => InterviewSupplementLink::factory()->createOne(['engineer_lead_id' => $link->engineer_lead_id]))->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => InterviewSupplementLink::factory()->withToken(LINK_TOKEN)->createOne())->toThrow(UniqueConstraintViolationException::class);
});

// ここから U3（出し直しと取り消し）

function linkReissuePath(EngineerLead $lead): string
{
    return "/agent/engineer-leads/{$lead->id}/supplement-link/reissue";
}

/**
 * 詳細に埋まっている、出し直しの印（ボタンが無ければ null）
 */
function linkStamp(SessionClient $client, EngineerLead $lead): ?string
{
    $html = (string) $client->get("/agent/engineer-leads/{$lead->id}")->assertOk()->getContent();

    return preg_match('~action="[^"]*'.preg_quote(linkReissuePath($lead), '~').'">.*?name="stamp" value="(\w+)"~s', $html, $matches) === 1 ? $matches[1] : null;
}

/**
 * 詳細を開いて、出し直す
 *
 * @return TestResponse<Response>
 */
function linkReissue(SessionClient $client, EngineerLead $lead): TestResponse
{
    return $client->post(linkReissuePath($lead), ['stamp' => linkStamp($client, $lead)]);
}

/**
 * 取り消すボタンを押す
 *
 * @return TestResponse<Response>
 */
function linkCancel(SessionClient $client, EngineerLead $lead): TestResponse
{
    return $client->post("/agent/engineer-leads/{$lead->id}/supplement-link", ['_method' => 'DELETE']);
}

/**
 * 詳細の「本人の補足」の、リンクの今の欄（見出し => 値）
 *
 * @return array<string, string>
 */
function linkNow(string $html): array
{
    preg_match('~<h2[^>]*>\s*本人の補足\s*</h2>(.*?)</section>~s', $html, $section);
    preg_match_all('~<dt[^>]*>(.*?)</dt>\s*<dd[^>]*>(.*?)</dd>~s', $section[1] ?? '', $rows);

    return array_combine(array_map(trim(...), $rows[1]), array_map(fn (string $value): string => trim(strip_tags($value)), $rows[2]));
}

test('[U3-1] 正常系の通し: 1通届いた後に別の人が出し直すと、期限と通数を数え直した新しいリンクになり、前のリンクは 404 で、届いた1通は残る。取り消すと、確認を挟まずに 404 になり、また出せる', function () {
    $lead = linkLead();
    $detail = "/agent/engineer-leads/{$lead->id}";
    $first = linkUrl(linkIssue(linkAgent(), $lead));
    $guest = new SessionClient('10.0.0.1');
    $guest->post($first, ['content' => LINK_TEXT])->assertRedirect(url(LINK_RECEIVED));

    travelTo(CarbonImmutable::parse('2027-02-03 10:00:00', 'Asia/Tokyo'));
    $issued = linkReissue(linkAgent(), $lead)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('前に渡したリンクは、もう使えません。');
    PageHeading::assertOne((string) $issued->getContent(), '補足を書くリンクを出し直しました');
    $second = linkUrl($issued);
    expect($second)->not->toBe($first)->and(substr_count((string) $issued->getContent(), '2027-02-10 10:00'))->toBe(1);
    $guest->get($first)->assertNotFound();
    $guest->post($first, ['content' => '前のリンクから'])->assertNotFound();
    foreach (range(1, 3) as $count) {
        $guest->post($second, ['content' => "{$count}通目"])->assertRedirect(url(LINK_RECEIVED));
    }
    $guest->post($second, ['content' => '4通目'])->assertNotFound();
    expect(InterviewSupplement::query()->orderBy('id')->pluck('content')->all())->toBe([LINK_TEXT, '1通目', '2通目', '3通目']);

    $takahashi = linkAgent(UserRole::Owner);
    $third = linkUrl(linkReissue($takahashi, $lead));
    $guest->get($third)->assertOk();
    $takahashi->get($detail)->assertSee('リンクを取り消す');
    linkCancel($takahashi, $lead)->assertRedirect(url($detail));
    $takahashi->get($detail)->assertOk()->assertSee('補足を書くリンクを取り消しました。渡したリンクは、もう使えません。')->assertSee(linkIssuePath($lead))->assertSee(LINK_TEXT);
    $guest->get($third)->assertNotFound();
    expect(InterviewSupplementLink::query()->count())->toBe(0)->and(InterviewSupplement::query()->count())->toBe(4);

    $guest->get(linkUrl(linkIssue($takahashi, $lead)))->assertOk();
});

test('[U3-2] 詳細に、使える・期限切れ・3通届いた・設定が足りないが、見分けられる形で出て、元の値は出ない', function (string $now, int $count, string $expected, bool $isConfigured = true) {
    $lead = linkLead();
    linkFor($lead, ['received_count' => $count]);
    travelTo(CarbonImmutable::parse($now, 'Asia/Tokyo'));
    actingAs(User::factory()->agent()->createOne());
    if (! $isConfigured) {
        RegistrationForm::config(['contact' => '']);
    }

    $page = get("/agent/engineer-leads/{$lead->id}")->assertOk()->assertDontSee(LINK_TOKEN)->assertDontSee(hash('sha256', LINK_TOKEN))->assertDontSee(linkIssuePath($lead));
    expect(linkNow((string) $page->getContent()))->toBe(['リンクの今' => $expected, 'リンクの期限' => '2027-02-08 10:00', 'このリンクで届いた数' => "{$count}通（3通まで）"]);
    // 期限切れでも、3通届いていても出し直せる。設定が足りなければ、取り消すボタンだけが出る
    $isConfigured ? $page->assertSee('リンクを出し直す') : $page->assertDontSee('リンクを出し直す');
    $page->assertSee('リンクを取り消す');
})->with([
    '出したばかり' => ['2027-02-01 10:00:00', 0, '使えます'],
    '2通' => ['2027-02-01 10:00:00', 2, '使えます'],
    '期限の1秒前' => ['2027-02-08 09:59:59', 0, '使えます'],
    '期限ちょうど' => ['2027-02-08 10:00:00', 0, '期限切れで、使えません'],
    '3通' => ['2027-02-01 10:00:00', 3, '3通届いたので、もう使えません'],
    '3通で期限切れ' => ['2027-02-09 10:00:00', 3, '期限切れで、使えません'],
    '設定が足りない' => ['2027-02-01 10:00:00', 1, '設定を直すまで使えません', false],
]);

test('[U3-2] リンクが無ければ、出す入口だけが出て、出し直す・取り消すボタンは出ない', function () {
    $lead = linkLead();
    actingAs(User::factory()->agent()->createOne());
    $page = get("/agent/engineer-leads/{$lead->id}")->assertOk()->assertSee(linkIssuePath($lead))->assertDontSee('リンクを出し直す')->assertDontSee('リンクを取り消す');

    expect(linkNow((string) $page->getContent()))->toBe([]);
});

test('[U3-2] 期限切れでも3通届いた後でも、出し直すと、開けて書ける', function (string $now, int $count) {
    $lead = linkLead();
    linkFor($lead, ['received_count' => $count]);
    travelTo(CarbonImmutable::parse($now, 'Asia/Tokyo'));
    $url = linkUrl(linkReissue(linkAgent(), $lead));
    (new SessionClient('10.0.0.1'))->post($url, ['content' => LINK_TEXT])->assertRedirect(url(LINK_RECEIVED));

    expect(InterviewSupplementLink::query()->sole()->received_count)->toBe(1);
})->with(['期限切れ' => ['2027-02-08 10:00:00', 0], '3通' => ['2027-02-01 10:00:00', 3]]);

test('[U3-3] 出し直しの応答の画面を読み込み直しても、リンクは変わらず使えるまま。URL を開き直すと詳細へ移る', function () {
    $lead = linkLead();
    linkFor($lead);
    $agent = linkAgent();
    $stamp = linkStamp($agent, $lead);
    $url = linkUrl($agent->post(linkReissuePath($lead), ['stamp' => $stamp]));
    $before = DB::table('interview_supplement_links')->get()->toJson();

    $agent->post(linkReissuePath($lead), ['stamp' => $stamp])->assertRedirect(url("/agent/engineer-leads/{$lead->id}"));
    $agent->get("/agent/engineer-leads/{$lead->id}")->assertSee(ReissueInterviewSupplementLink::ALREADY_REISSUED);
    $agent->get(linkReissuePath($lead))->assertRedirect(url("/agent/engineer-leads/{$lead->id}"));
    expect(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
    (new SessionClient('10.0.0.1'))->get($url)->assertOk();
});

test('[U3-3] 古い画面から出し直しても、何も変わらず、理由が出る', function (Closure $change, string $message) {
    $lead = linkLead();
    linkFor($lead);
    $sato = linkAgent();
    $stamp = linkStamp($sato, $lead);
    $change(linkAgent(), $lead);
    $before = DB::table('interview_supplement_links')->get()->toJson();

    $sato->post(linkReissuePath($lead), ['stamp' => $stamp])->assertRedirect(url("/agent/engineer-leads/{$lead->id}"));
    $sato->get("/agent/engineer-leads/{$lead->id}")->assertOk()->assertSee($message);
    expect(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
})->with([
    '別の人が出し直した' => [fn (SessionClient $tanaka, EngineerLead $lead) => linkReissue($tanaka, $lead)->assertOk(), ReissueInterviewSupplementLink::ALREADY_REISSUED],
    '取り消した' => [fn (SessionClient $tanaka, EngineerLead $lead) => linkCancel($tanaka, $lead)->assertRedirect(), ReissueInterviewSupplementLink::GONE],
    '取り消して、新しく出した' => [function (SessionClient $tanaka, EngineerLead $lead): void {
        linkCancel($tanaka, $lead)->assertRedirect();
        linkIssue($tanaka, $lead)->assertOk();
    }, ReissueInterviewSupplementLink::ALREADY_REISSUED],
    '正式登録した' => [fn (SessionClient $tanaka, EngineerLead $lead) => Engineer::factory()->for($lead)->createOne(), IssueInterviewSupplementLink::REGISTERED],
]);

test('[U3-3] 印の無い・違う・文字でない送信では、出し直さない', function (mixed $stamp) {
    $lead = linkLead();
    linkFor($lead);
    $before = DB::table('interview_supplement_links')->get()->toJson();
    actingAs(User::factory()->agent()->createOne());

    post(linkReissuePath($lead), $stamp === null ? [] : ['stamp' => $stamp])->assertRedirect()->assertSessionHasErrors(['interview_supplement_link' => ReissueInterviewSupplementLink::ALREADY_REISSUED]);
    expect(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
})->with(['無い' => [null], '空' => [''], '違う' => ['abc'], '並び' => [['a']]]);

test('[U3-3] 出せない設定のときは、出し直しても行は変わらず、設定を直すと前のリンクが使える。取り消しは、出せない設定でもできる', function (string $key) {
    $lead = linkLead();
    linkFor($lead);
    $agent = linkAgent();
    $guest = new SessionClient('10.0.0.1');
    $stamp = linkStamp($agent, $lead);
    $before = DB::table('interview_supplement_links')->get()->toJson();
    RegistrationForm::config([$key => '']);
    $agent->post(linkReissuePath($lead), ['stamp' => $stamp])->assertRedirect();
    $agent->get("/agent/engineer-leads/{$lead->id}")->assertSee(IssueInterviewSupplementLink::MISCONFIGURED);
    expect(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
    RegistrationForm::config();
    $guest->get(LINK_PATH)->assertOk();

    RegistrationForm::config([$key => '']);
    linkCancel($agent, $lead)->assertRedirect();
    expect(InterviewSupplementLink::query()->count())->toBe(0);
    RegistrationForm::config();
    $guest->get(LINK_PATH)->assertNotFound();
})->with(['company_name', 'privacy_policy_url', 'contact']);

test('[U3-3] 本番の APP_URL が http:// のときも、出し直しは行を変えず、取り消しはできる', function () {
    $lead = linkLead();
    $link = linkFor($lead);
    $before = DB::table('interview_supplement_links')->get()->toJson();
    actingAs(User::factory()->agent()->createOne());
    linkEnvironment('production', 'http://tulpa.example');

    post(linkReissuePath($lead), ['stamp' => $link->stamp(), '_token' => LINK_CSRF])->assertRedirect()->assertSessionHasErrors(['interview_supplement_link' => IssueInterviewSupplementLink::MISCONFIGURED]);
    expect(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
    delete("/agent/engineer-leads/{$lead->id}/supplement-link", ['_token' => LINK_CSRF])->assertRedirect()->assertSessionHasNoErrors();
    expect(InterviewSupplementLink::query()->count())->toBe(0);
});

test('[U3-3] もう取り消されたリンクを取り消すと、そのことが出る。正式登録の後でも取り消せて、補足は残る', function () {
    $lead = linkLead();
    linkFor($lead);
    InterviewSupplement::factory()->for($lead)->fromLink()->createOne();
    Engineer::factory()->for($lead)->createOne();
    actingAs(User::factory()->agent()->createOne());
    $path = "/agent/engineer-leads/{$lead->id}/supplement-link";

    delete($path)->assertRedirect()->assertSessionHasNoErrors();
    expect(InterviewSupplementLink::query()->count())->toBe(0)->and(InterviewSupplement::query()->count())->toBe(1);
    delete($path)->assertRedirect()->assertSessionHasErrors(['interview_supplement_link' => AgentLinkController::ALREADY_CANCELLED]);
});

test('[U3-4] 見込みを読んだ後、ロックの前に見込みが消されると、出し直しも取り消しも 404 で、リンクはできない', function (string $method) {
    $lead = linkLead();
    $link = linkFor($lead);
    actingAs(User::factory()->agent()->createOne());
    $isDone = false;
    // 送信の URL の見込みを読んだ直後
    DB::listen(function (QueryExecuted $query) use (&$isDone, $lead): void {
        if (! $isDone && str_starts_with($query->sql, 'select * from `engineer_leads`')) {
            $isDone = true;
            app(DeleteEngineerLead::class)->handle(User::factory()->agent()->createOne(), $lead);
        }
    });
    $response = $method === 'reissue' ? post(linkReissuePath($lead), ['stamp' => $link->stamp()]) : delete("/agent/engineer-leads/{$lead->id}/supplement-link");

    $response->assertNotFound();
    expect($isDone)->toBeTrue()->and(InterviewSupplementLink::query()->count())->toBe(0);
})->with(['reissue', 'cancel']);

test('[U3-4] 出し直しも取り消しも、見込み → リンクの順にロックしてから、正式登録かを読み、書く', function () {
    $lead = linkLead();
    $link = linkFor($lead);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = (string) preg_replace('/^(select|update|delete)\b.*?`(engineers|engineer_leads|interview_supplement_links)`.*?( for update)?$/', '$1 $2$3', $query->sql);
    });
    app(ReissueInterviewSupplementLink::class)->handle($lead, $link->stamp());
    app(CancelInterviewSupplementLink::class)->handle($lead);

    expect($queries)->toBe([
        'select engineer_leads for update', 'select interview_supplement_links for update', 'select engineers', 'update interview_supplement_links',
        'select engineer_leads for update', 'select interview_supplement_links for update', 'delete interview_supplement_links',
    ]);
});

test('[U3-5] 出し直した・取り消した前のリンクは、開いても、どの入力で送っても、でたらめな値のリンクと同じ応答で、補足は増えず、ログにも書かない', function (string $action) {
    $lead = linkLead();
    linkFor($lead);
    $agent = linkAgent();
    $action === 'reissue' ? linkReissue($agent, $lead)->assertOk() : linkCancel($agent, $lead)->assertRedirect();
    $guest = new SessionClient('10.0.0.1');
    $guest->get(LINK_UNKNOWN);
    $unknown = linkAnswer($guest->get(LINK_UNKNOWN));

    [$answers, $log] = TraceLog::capture(fn (): array => array_map(linkAnswer(...), [
        '開く' => $guest->get(LINK_PATH),
        '送る' => $guest->post(LINK_PATH, ['content' => LINK_TEXT]),
        '空で送る' => $guest->post(LINK_PATH, ['content' => '']),
        '長すぎる' => $guest->post(LINK_PATH, ['content' => str_repeat('長', 5001)]),
    ]));
    foreach ($answers as $name => $answer) {
        expect($answer)->toBe($unknown, $name);
    }
    expect($unknown[0])->toBe(404)->and(trim($log))->toBe('')->and(InterviewSupplement::query()->count())->toBe(0);
})->with(['reissue', 'cancel']);

test('[U3-6] エンジニアとクライアント担当者は、出し直しも取り消しも、id の有無によらず 403。未ログインは /login。リンクは変わらない', function () {
    $lead = linkLead();
    $link = linkFor($lead);
    $before = DB::table('interview_supplement_links')->get()->toJson();
    $sends = [];
    foreach ([$lead->id, 999999] as $id) {
        $path = "/agent/engineer-leads/{$id}/supplement-link";
        $sends = [...$sends, fn (): TestResponse => get("{$path}/reissue"), fn (): TestResponse => post("{$path}/reissue", ['stamp' => $link->stamp()]), fn (): TestResponse => delete($path)];
    }
    foreach ($sends as $send) {
        $send()->assertRedirect('/login');
    }
    foreach ([User::factory()->engineer()->createOne(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        foreach ($sends as $send) {
            $send()->assertForbidden();
        }
    }
    expect(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
});

test('[U3-6] 担当者でないエージェントも、オーナーも、出し直しと取り消しができる', function (UserRole $role) {
    $lead = linkLead();
    linkFor($lead);
    $client = linkAgent($role);

    linkReissue($client, $lead)->assertOk();
    linkCancel($client, $lead)->assertRedirect();
    expect(InterviewSupplementLink::query()->count())->toBe(0);
})->with([UserRole::Agent, UserRole::Owner]);

test('[U3-6] Policy: 出し直しと取り消しができるのはエージェントとオーナーだけ。Policy が拒否すれば 403 で、リンクは変わらない', function (string $ability) {
    foreach (UserRole::cases() as $role) {
        $expected = in_array($role, [UserRole::Agent, UserRole::Owner], true) ? 200 : 403;
        expect(PolicyProbe::status(User::factory()->createOne(['role' => $role]), $ability, InterviewSupplementLink::class))->toBe($expected, $role->value);
    }
    $lead = linkLead();
    $link = linkFor($lead);
    actingAs(User::factory()->agent()->createOne());
    Gate::before(fn (User $user, string $asked, array $arguments): ?bool => $asked === $ability && ($arguments[0] ?? null) === InterviewSupplementLink::class ? false : null);
    $response = $ability === 'update' ? post(linkReissuePath($lead), ['stamp' => $link->stamp()]) : delete("/agent/engineer-leads/{$lead->id}/supplement-link");
    $response->assertForbidden();
    // 出し直しの応答の画面の URL を開き直したときも、同じ権限を見る
    get(linkReissuePath($lead))->assertStatus($ability === 'update' ? 403 : 302);
    expect(InterviewSupplementLink::query()->sole()->token_hash)->toBe($link->token_hash);
})->with(['update', 'delete']);

test('[U3-2][U3-3] 出し直しの後、新しいリンクの元の値が、DB・セッション・ログ・詳細に無く、詳細の印から値やハッシュは分からない', function () {
    $lead = linkLead();
    linkFor($lead);
    $agent = linkAgent();
    [$issued, $log] = TraceLog::capture(fn (): TestResponse => linkReissue($agent, $lead));
    $token = basename(linkUrl($issued));
    $session = linkPlain($agent->storedSession());
    $detail = (string) $agent->get("/agent/engineer-leads/{$lead->id}")->assertOk()->getContent();
    $rows = DB::table('interview_supplement_links')->get()->toJson();

    expect($session)->toContain('_token')->and($rows)->toContain(hash('sha256', $token))
        ->and($log.$session.$rows.$detail.linkPlain($agent->storedSession()))->not->toContain($token)
        ->and($detail)->not->toContain(hash('sha256', $token));
});

test('[U3-3] 出し直しの保存で DB の例外が起きても、前のリンクが使えるまま残り、ログ・トレース・500 の画面に、新しいリンクの値が無い', function () {
    $lead = linkLead();
    $link = linkFor($lead);
    $before = DB::table('interview_supplement_links')->get()->toJson();
    $agent = linkAgent();
    $agent->get("/agent/engineer-leads/{$lead->id}");
    config(['app.debug' => false]);
    $new = 'Zk9newtok';
    Str::createRandomStringsUsing(fn (int $length): string => substr(str_repeat($new, 10), 0, $length));
    DB::connection()->beforeExecuting(function (string $query): void {
        if (str_starts_with($query, 'update `interview_supplement_links`')) {
            throw new RuntimeException('DB が落ちた');
        }
    });
    try {
        [$response, $log] = TraceLog::capture(fn (): TestResponse => $agent->post(linkReissuePath($lead), ['stamp' => $link->stamp()]));
    } finally {
        Str::createRandomStringsNormally();
    }

    $response->assertInternalServerError();
    expect($log)->toContain('DB が落ちた')
        ->and($log)->not->toContain($new)
        ->and($response->headers.$response->getContent())->not->toContain($new)
        ->and($agent->storedSession())->not->toContain($new)
        ->and(DB::table('interview_supplement_links')->get()->toJson())->toBe($before);
});

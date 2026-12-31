<?php

use App\Actions\DeleteEngineerLead;
use App\Actions\ResendRegistrationAcknowledgement;
use App\Enums\EngineerLeadMailReason;
use App\Http\Controllers\Agent\EngineerLeadAcknowledgementController;
use App\Mail\RegistrationAcknowledgementMail;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\EngineerLeadMailFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;

// 受付完了メールを、エージェントとオーナーが見込みの詳細から送り直せる（ExecPlan 033 U3。access-control-and-roles.md「6.15」、open-questions.md「2.20」）。
// メールは Mail::fake()・array か、127.0.0.1 の偽の送信先だけへ渡す。テストの名前の先頭の [U3-n] は、受け入れ条件の [U3] の n 行目。
// ダッシュボードは RegistrationMailDashboardTest、同時の操作は RegistrationResendCommitTest

uses(RefreshDatabase::class);

const RESEND_BUTTON = '受付完了メールを送り直す</button>';

beforeEach(function () {
    resendAt('2027-01-05 10:00:00');
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('smtp', url: 'https://tulpa.example.com');
    withHeaders(['Sec-Fetch-Site' => 'same-origin']);
    Mail::fake();
});

function resendAt(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

function resendAgent(string $name = '佐藤'): User
{
    $agent = User::factory()->agent()->createOne(['name' => $name]);
    actingAs($agent);

    return $agent;
}

/**
 * 10:00 に登録した見込みと、送れなかった受付完了メールの記録
 */
function resendLead(): EngineerLead
{
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com', 'created_at' => '2027-01-05 10:00:00']);
    EngineerLeadMail::factory()->for($lead)->createOne(['recorded_at' => '2027-01-05 10:00:00']);
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed(EngineerLeadMailReason::Refused)->createOne(['recorded_at' => '2027-01-05 10:00:00']);

    return $lead;
}

function resendUrl(EngineerLead $lead): string
{
    return route('agent.engineers.leads.acknowledgement.store', $lead);
}

/**
 * 詳細を開き、送り直すボタンと一緒に送られる値を返す（ボタンが無ければ null）
 *
 * @return array<string, string>|null
 */
function resendOpened(EngineerLead $lead): ?array
{
    $html = (string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent();
    if (! str_contains($html, RESEND_BUTTON)) {
        return null;
    }

    return preg_match('/name="'.EngineerLeadAcknowledgementController::SEEN_FIELD.'" value="(\d+)"/', $html, $found) === 1
        ? [EngineerLeadAcknowledgementController::SEEN_FIELD => $found[1]] : throw new LogicException('開いたときの記録の id が無い');
}

/**
 * 詳細を開いて、送り直すボタンを押す
 *
 * @param  array<string, mixed>  $values  足す値
 * @return TestResponse<Response>
 */
function resendPress(EngineerLead $lead, array $values = []): TestResponse
{
    return post(resendUrl($lead), [...$values, ...(resendOpened($lead) ?? throw new LogicException('ボタンが無い'))]);
}

/**
 * @return list<array{string, string|null}>
 */
function resendResults(): array
{
    return RegistrationMails::results('registration_acknowledgement');
}

test('[U3-1] 送り直すと、登録した人に同じ文が1通届き、詳細に、送った人・日時・「送った」が、前の「送れなかった」の上に並ぶ', function () {
    $lead = resendLead();
    $before = DB::table('engineer_lead_mails')->orderBy('id')->get()->toJson();
    resendAgent();
    resendAt('2027-01-05 11:30:00');

    resendPress($lead)->assertRedirect(route('agent.engineers.leads.show', $lead))->assertSessionHasNoErrors();

    $mail = Mail::sent(RegistrationAcknowledgementMail::class)->sole();
    /** @var RegistrationAcknowledgementMail $mail */
    expect($mail->to)->toBe([['name' => null, 'address' => 'hanako@example.com']])
        // 日時は、送り直した時刻でなく、登録の時刻
        ->and($mail->render())->toContain('受け付けました（2027-01-05 10:00）。');
    Mail::assertSentCount(1);
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee('受付完了メールを送りました。');
    expect(RegistrationMails::cards($lead))->toBe([
        ['種類' => '受付完了メール', '日時' => '2027-01-05 11:30', '結果' => '送った', '送った人' => '佐藤'],
        ['種類' => '受付完了メール', '日時' => '2027-01-05 10:00', '結果' => '送れなかった（送信サーバーが断りました）'],
        ['種類' => '新規登録の通知', '日時' => '2027-01-05 10:00', '結果' => '送った'],
    ])->and(DB::table('engineer_lead_mails')->orderBy('id')->limit(2)->get()->toJson())->toBe($before);
});

test('自動で送った2通の記録には、送った人が入らない。手で送った分だけに入る', function () {
    // エージェントがログインしたまま登録フォームを送っても、自動の分は空
    $agent = resendAgent();
    post('/engineer-registration', RegistrationForm::input())->assertSessionHasNoErrors();
    expect(EngineerLeadMail::query()->pluck('sent_by_user_id')->all())->toBe([null, null]);

    resendPress(EngineerLead::query()->sole());

    expect(EngineerLeadMail::query()->orderBy('id')->pluck('sent_by_user_id')->all())->toBe([null, null, $agent->id]);
});

test('[U3-1] 送り直した人が無効になると、氏名にそのことが添えられる。<b> を含む氏名は、文字として出る', function () {
    $lead = resendLead();
    $agent = resendAgent('<b>佐藤</b>');
    resendPress($lead);
    $agent->forceFill(['is_active' => false])->save();
    resendAgent('鈴木');

    expect(RegistrationMails::cards($lead)[0]['送った人'])->toBe('<b>佐藤</b>（無効）');
    get(route('agent.engineers.leads.show', $lead))->assertDontSee('<b>佐藤', false);
});

test('[U3-3] 送り直せるのは、担当者でないエージェントとオーナーだけ。エンジニア（登録した本人も）とクライアント担当者は 403、未ログインは /login へ送る', function () {
    $lead = resendLead();
    $lead->forceFill(['assigned_agent_id' => User::factory()->agent()->createOne()->id])->save();
    $seen = [EngineerLeadAcknowledgementController::SEEN_FIELD => (string) $lead->latestAcknowledgement()->firstOrFail()->id];
    $registered = resendLead();
    $self = Engineer::factory()->for($registered)->for(User::factory()->engineerRoleOnly())->createOne()->user;

    post(resendUrl($lead), $seen)->assertRedirect(route('login'));
    foreach ([[$self, $registered], [User::factory()->engineer()->createOne(), $lead], [User::factory()->clientContact()->createOne(), $lead]] as [$user, $target]) {
        actingAs($user ?? throw new LogicException('本人が居ない'));
        post(resendUrl($target), $seen)->assertForbidden();
    }
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(4);

    foreach ([User::factory()->agent()->createOne(), User::factory()->owner()->createOne()] as $index => $user) {
        actingAs($user);
        resendPress($lead)->assertSessionHasNoErrors();
        Mail::assertSentCount($index + 1);
    }
});

test('[U3-4] 宛先・文・種類・別の見込みの id を足して送っても使われず、届くのは登録した人だけ', function () {
    $lead = resendLead();
    $other = EngineerLead::factory()->createOne(['email' => 'jiro@example.com']);
    EngineerLeadMail::factory()->for($other)->acknowledgement()->createOne();
    $agent = resendAgent();

    resendPress($lead, [
        'to' => 'evil@example.com', 'email' => 'evil@example.com', 'cc' => 'evil@example.com', 'subject' => '宣伝', 'body' => '宣伝', 'text' => '宣伝',
        'type' => 'registration_notice', 'engineer_lead_id' => (string) $other->id, 'engineerLead' => (string) $other->id, 'sent_by_user_id' => '1', 'recorded_at' => '2020-01-01', 'result' => 'failed',
    ])->assertRedirect(route('agent.engineers.leads.show', $lead));

    Mail::assertSentCount(1);
    $mail = Mail::sent(RegistrationAcknowledgementMail::class)->sole();
    /** @var RegistrationAcknowledgementMail $mail */
    expect([$mail->to, $mail->cc, $mail->bcc, $mail->replyTo])->toBe([[['name' => null, 'address' => 'hanako@example.com']], [], [], []])
        ->and($mail->envelope()->subject)->toBe(RegistrationMails::ACKNOWLEDGEMENT)
        ->and($mail->render())->not->toContain('宣伝')
        ->and($other->mails()->count())->toBe(1);
    $record = $lead->latestAcknowledgement()->firstOrFail();
    expect([$record->sent_by_user_id, $record->result->value, $record->recorded_at->format('Y-m-d H:i')])->toBe([$agent->id, 'sent', '2027-01-05 10:00']);
});

test('[U3-4] 別の見込みの記録の id か、id でない値を送ると、送らない', function (Closure $value) {
    $lead = resendLead();
    $other = resendLead();
    resendAgent();

    post(resendUrl($lead), [EngineerLeadAcknowledgementController::SEEN_FIELD => $value($other)])
        ->assertSessionHasErrors([EngineerLeadAcknowledgementController::ERROR => ResendRegistrationAcknowledgement::ALREADY_RESENT]);

    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(4);
})->with([
    '別の見込みの記録' => [fn (EngineerLead $other) => (string) $other->latestAcknowledgement()->firstOrFail()->id],
    '無い' => [fn () => null],
    '文字' => [fn () => 'abc'],
    '配列' => [fn () => ['1']],
    '桁あふれ' => [fn () => str_repeat('9', 40)],
]);

test('[U3-5] 前の結果が「送った」「送れなかった」「送らなかった」「送れたか分からない」のどれでも送り直せる', function (Closure $previous) {
    $lead = EngineerLead::factory()->createOne(['email' => 'hanako@example.com']);
    /** @var EngineerLeadMailFactory $factory */
    $factory = $previous(EngineerLeadMail::factory()->for($lead)->acknowledgement());
    $factory->createOne(['recorded_at' => '2027-01-05 09:49:59']);
    resendAgent();

    resendPress($lead)->assertSessionHasNoErrors();

    Mail::assertSentCount(1);
    expect(resendResults())->toHaveCount(2)->and(resendResults()[1])->toBe(['sent', null]);
})->with([
    '送った' => [fn (EngineerLeadMailFactory $factory) => $factory],
    '送れなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->failed()],
    '上限で送らなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->skipped(EngineerLeadMailReason::LimitReached)],
    '送れたか分からない' => [fn (EngineerLeadMailFactory $factory) => $factory->pending()],
]);

test('[U3-5] 「送信前」から10分ちょうどまでは送り直せず、理由が出る。1秒過ぎると送り直せる', function () {
    $lead = EngineerLead::factory()->createOne();
    $record = EngineerLeadMail::factory()->for($lead)->acknowledgement()->pending()->createOne(['recorded_at' => '2027-01-05 10:00:00']);
    resendAgent();
    resendAt('2027-01-05 10:10:00');

    expect(resendOpened($lead))->toBeNull();
    get(route('agent.engineers.leads.show', $lead))->assertSee(ResendRegistrationAcknowledgement::SENDING);
    post(resendUrl($lead), [EngineerLeadAcknowledgementController::SEEN_FIELD => (string) $record->id])
        ->assertSessionHasErrors([EngineerLeadAcknowledgementController::ERROR => ResendRegistrationAcknowledgement::SENDING]);
    Mail::assertNothingSent();

    resendAt('2027-01-05 10:10:01');
    resendPress($lead)->assertSessionHasNoErrors();
    Mail::assertSentCount(1);
});

test('[U3-5] 送り直しは24時間の2通に数えず、上限に達した後でも送れる', function () {
    $register = fn () => post('/engineer-registration', RegistrationForm::input())->assertSessionHasNoErrors();
    $register();
    $lead = EngineerLead::query()->sole();
    resendAgent();
    foreach ([1, 2, 3] as $_) {
        resendPress($lead)->assertSessionHasNoErrors();
    }

    // 送り直しの後も、登録の2件目は届き、3件目は上限になる
    $register();
    $register();
    $last = EngineerLead::query()->orderByDesc('id')->firstOrFail();
    expect(array_column(resendResults(), 1))->toBe([null, null, null, null, null, 'limit_reached']);

    resendPress($last)->assertSessionHasNoErrors();
    expect(resendResults()[6])->toBe(['sent', null]);
    Mail::assertSent(RegistrationAcknowledgementMail::class, 6);
});

test('[U3-6] 同じ画面から2回送っても、別の人が前に開いた画面から送っても、届くのは1通で、先に送り直されたことが出る。開き直すと、また送れる', function () {
    $lead = resendLead();
    $suzuki = resendAgent('鈴木');
    $opened = resendOpened($lead) ?? [];
    resendAgent('佐藤');
    post(resendUrl($lead), $opened)->assertSessionHasNoErrors();

    foreach ([null, $suzuki] as $user) {
        if ($user !== null) {
            actingAs($user);
        }
        post(resendUrl($lead), $opened)->assertRedirect(route('agent.engineers.leads.show', $lead));
        get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee(ResendRegistrationAcknowledgement::ALREADY_RESENT);
    }
    // 移った先の画面を読み込み直しても増えない
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertDontSee(ResendRegistrationAcknowledgement::ALREADY_RESENT);
    Mail::assertSentCount(1);
    expect(resendResults())->toHaveCount(2);

    resendPress($lead)->assertSessionHasNoErrors();
    Mail::assertSentCount(2);
});

test('[U3-7] 送り直しに失敗すると、500 でなく、送れなかったことと理由がその場に出て、記録が残る。ログに宛先と応答の文は無い', function (string $mode, string $reason, string $label) {
    $lead = resendLead();
    resendAgent();
    RegistrationMails::useRealMailer();
    $server = $mode === 'closed' ? null : ($mode === 'plain' ? FakeSmtpServer::start('accept', 'none') : FakeSmtpServer::start('reject'));
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server === null ? FakeSmtpServer::closedPort() : $server->port);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => resendPress($lead));

    $response->assertRedirect(route('agent.engineers.leads.show', $lead));
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee("受付完了メールを送り直せませんでした。結果: 送れなかった（{$label}）");
    expect(resendResults()[1])->toBe(['failed', $reason])
        ->and($log)->toContain('"type":"registration_acknowledgement","reason":"'.$reason.'"}');
    // 応答の番号だけを探すと、ログの id（通し番号）にたまたま当たるので、応答の文ごと探す
    foreach (['hanako', '山田', 'unknown', '550 5.1.1'] as $secret) {
        expect(strtolower($log))->not->toContain($secret);
    }
})->with([
    'つながらない' => ['closed', 'undelivered', '送信サーバーへ渡せませんでした'],
    '宛先を断る' => ['reject', 'refused', '送信サーバーが断りました'],
    '暗号化に対応していない' => ['plain', 'unencrypted', '送信サーバーと、暗号化した通信を始められませんでした'],
]);

test('[U3-7] 送った後に結果を書けなくても 500 にせず、送れたか分からないことが出る', function () {
    $lead = resendLead();
    resendAgent();
    $opened = resendOpened($lead) ?? [];
    DB::beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'update `engineer_lead_mails`')) {
            throw new RuntimeException('書けない');
        }
    });

    post(resendUrl($lead), $opened)->assertSessionHasErrors([EngineerLeadAcknowledgementController::ERROR => '受付完了メールを送れたか分かりません。結果を記録できませんでした。']);
    Mail::assertSentCount(1);
});

test('[U3-7] 送れない設定では、ボタンの代わりに理由が出て、直接送っても送られず、記録も増えない', function (Closure $break, string $problem) {
    $lead = resendLead();
    resendAgent();
    $opened = resendOpened($lead) ?? [];
    $break();

    expect(resendOpened($lead))->toBeNull();
    get(route('agent.engineers.leads.show', $lead))->assertSee(ResendRegistrationAcknowledgement::UNSENDABLE)->assertSee($problem);
    post(resendUrl($lead), $opened)->assertSessionHasErrors([EngineerLeadAcknowledgementController::ERROR => ResendRegistrationAcknowledgement::UNSENDABLE]);
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(2);
})->with([
    'メールの設定' => [fn () => MailConfig::use('log', url: 'https://tulpa.example.com'), 'メーラー log は、メールを外へ送りません'],
    '会社名が無い' => [fn () => RegistrationForm::config(['enabled' => false, 'company_name' => null]), '会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。'],
    '問い合わせ先が無い' => [fn () => RegistrationForm::config(['enabled' => false, 'contact' => ' ']), '問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。'],
]);

test('[U3-7] 登録フォームを閉じていても、設定がそろっていれば送り直せる', function () {
    $lead = resendLead();
    RegistrationForm::config(['enabled' => false]);
    resendAgent();

    resendPress($lead)->assertSessionHasNoErrors();
    Mail::assertSentCount(1);
});

test('[U3-8] 正式登録済みの見込みと、受付完了メールの記録の無い見込みでは、ボタンも理由も出ず、直接送っても送られない', function (Closure $prepare, string $message) {
    /** @var EngineerLead $lead */
    $lead = $prepare();
    resendAgent();

    expect(resendOpened($lead))->toBeNull();
    get(route('agent.engineers.leads.show', $lead))->assertDontSee('送り直');
    $id = (string) ($lead->mails()->orderByDesc('id')->first()->id ?? 1);
    post(resendUrl($lead), [EngineerLeadAcknowledgementController::SEEN_FIELD => $id])->assertSessionHasErrors([EngineerLeadAcknowledgementController::ERROR => $message]);
    Mail::assertNothingSent();
    expect($lead->mails()->whereNotNull('sent_by_user_id')->count())->toBe(0);
})->with([
    '正式登録済み' => [function () {
        $lead = resendLead();
        Engineer::factory()->for($lead)->createOne();

        return $lead;
    }, ResendRegistrationAcknowledgement::REGISTERED],
    '記録が無い' => [fn () => EngineerLead::factory()->createOne(), ResendRegistrationAcknowledgement::NOT_RECORDED],
    '通知の記録だけ' => [fn () => EngineerLeadMail::factory()->createOne()->engineerLead()->firstOrFail(), ResendRegistrationAcknowledgement::NOT_RECORDED],
]);

test('[U3-8][U3-9] 消した見込みへの送り直しは 404 で、送られない', function () {
    $lead = resendLead();
    resendAgent();
    $opened = resendOpened($lead) ?? [];
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();

    post(resendUrl($lead), $opened)->assertNotFound();
    Mail::assertNothingSent();
});

test('[U3-9] 送っている間に見込みが消されたら、送った人には見込みがもう無いことが出て、記録は残らない', function (bool $isAccepted) {
    $lead = resendLead();
    $agent = resendAgent();
    RegistrationMails::useRealMailer();
    $server = FakeSmtpServer::start($isAccepted ? 'accept' : 'reject');
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);
    Event::listen(MessageSending::class, fn () => app(DeleteEngineerLead::class)->handle($agent, $lead));

    resendPress($lead)->assertRedirect(route('agent.engineers.index'));

    get(route('agent.engineers.index'))->assertOk()->assertSee('受付完了メールを送っている間に、この見込みエンジニアは消されました。');
    expect(EngineerLeadMail::query()->count())->toBe(0)
        ->and($server->received())->toContain('RCPT TO:<hanako@example.com>');
})->with(['送れた' => [true], '送れなかった' => [false]]);

test('[U3-11] 詳細の問い合わせの数は、送り直した回数と人数が増えても変わらない', function () {
    $lead = resendLead();
    $reader = resendAgent();
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->createOne(['sent_by_user_id' => $reader->id]);
    $count = 0;
    DB::listen(function (QueryExecuted $query) use (&$count): void {
        $count++;
    });
    $counts = [];
    foreach ([0, 10] as $added) {
        for ($i = 0; $i < $added; $i++) {
            EngineerLeadMail::factory()->for($lead)->acknowledgement()->createOne(['sent_by_user_id' => User::factory()->agent()->createOne()->id]);
        }
        $count = 0;
        get(route('agent.engineers.leads.show', $lead))->assertOk();
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
});

test('[U4] 受付完了メールを送り直した人の利用者の行は、DB が消させず、誰が送ったかが残る', function () {
    $lead = resendLead();
    $agent = resendAgent();
    resendPress($lead);

    expect(fn () => DB::table('users')->where('id', $agent->id)->delete())->toThrow(QueryException::class, 'sent_by_user_id');
    expect(User::query()->whereKey($agent->id)->exists())->toBeTrue()
        ->and(EngineerLeadMail::query()->latest('id')->firstOrFail()->sent_by_user_id)->toBe($agent->id);
});

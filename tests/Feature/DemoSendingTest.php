<?php

use App\Actions\RegisterEngineerLead;
use App\Actions\ResetDemo;
use App\Actions\SendRegistrationNotice;
use App\Actions\WorkReportRules;
use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailResult;
use App\Enums\InterviewReminderMode;
use App\Enums\WorkReportStatus;
use App\Exceptions\OutboundMailBlockedException;
use App\Http\Controllers\Agent\EngineerLeadAcknowledgementController;
use App\Models\Contract;
use App\Models\DemoRun;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\Invitation;
use App\Models\PushSubscription;
use App\Models\User;
use App\Models\WorkReport;
use App\Services\DemoMode;
use App\Services\InterviewReminderRules;
use App\Services\MailSettings;
use App\Services\OutboundMailer;
use App\Services\WebPushSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\DemoData;
use Tests\Support\FakePushServer;
use Tests\Support\FakeSmtpServer;
use Tests\Support\InterviewReminders;
use Tests\Support\InviteForm;
use Tests\Support\MailConfig;
use Tests\Support\PushDevices;
use Tests\Support\PushReceiver;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\RegistrationUploads;
use Tests\Support\ResetLink;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withServerVariables;

// デモの間は、メールも通知も外へ出ず、登録フォームが閉じること（ExecPlan 040 U2。access-control-and-roles.md「6.21」）。
// 送信先は、127.0.0.1 の偽の SMTP サーバーと偽の配信先だけ。デモの画面の3人は DemoModeTest、フォームの送信と始める処理の競合は DemoRaceTest

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
    Storage::fake(EngineerLeadFile::DISK);
});

/**
 * 本番の設定で、偽の送信サーバーへつなぐ
 *
 * @param  (Closure(int): array<string, array<string, mixed>>)|null  $mailers  ほかのメーラーの定義
 */
function demoMailServer(string $mailer = 'smtp', ?Closure $mailers = null): FakeSmtpServer
{
    $server = FakeSmtpServer::start();
    MailConfig::use($mailer, $mailers === null ? [] : $mailers($server->port), port: $server->port);
    RegistrationForm::config(['notification_address' => 'kyoyu@tulpa.example.net']);
    PushDevices::configure();
    // 本番の環境では、CSRF の検査も働く。同じサイトからの送信とする
    withServerVariables(['HTTP_SEC_FETCH_SITE' => 'same-origin']);

    return $server;
}

/** 見込みの詳細の画面 */
function demoLeadPage(EngineerLead $lead): string
{
    return (string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent();
}

/** 今日の 15:00 に面談のある見込み */
function demoInterviewLead(): EngineerLead
{
    return InterviewReminders::lead(User::query()->where('email', 'sato@example.com')->first() ?? InterviewReminders::sato(), ['interview_scheduled_at' => '2027-03-10 15:00:00']);
}

const DEMO_SKIPPED = '送らなかった（メールを送れない設定です）';

/**
 * メールを送る操作（名前 => [操作, 送れるときに届く宛先, デモの間に出る理由]）。操作は、使う行も作り、理由の出る画面か出力を返す
 *
 * @return array<string, array{Closure(): string, string, string}>
 */
function demoMailActions(): array
{
    return [
        '招待' => [function (): string {
            $screen = '/agent/engineers/invitations/create';
            $page = get($screen)->assertOk();
            post($screen, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...InviteForm::key($page)])->assertOk();

            return (string) $page->getContent();
        }, 'hanako@example.com', DemoMode::SENDING_REFUSAL],
        '招待の再発行' => [function (): string {
            $invitation = Invitation::factory()->createOne(['email' => 'jiro@example.com']);
            $page = (string) get('/agent/engineers')->assertOk()->getContent();
            post(route('agent.engineers.invitations.reissue.store', $invitation->uuid), ['version' => 1])->assertOk();

            return $page;
        }, 'jiro@example.com', DemoMode::SENDING_REFUSAL],
        '受付完了メールの送り直し' => [function (): string {
            $lead = EngineerLead::factory()->createOne(['email' => 'hanako@example.com']);
            $mail = EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed(EngineerLeadMailReason::Refused)->createOne();
            $page = demoLeadPage($lead);
            post(route('agent.engineers.leads.acknowledgement.store', $lead), [EngineerLeadAcknowledgementController::SEEN_FIELD => (string) $mail->id])->assertRedirect();

            return $page;
        }, 'hanako@example.com', DemoMode::SENDING_REFUSAL],
        '新規登録の通知' => [function (): string {
            $mail = EngineerLeadMail::factory()->for($lead = EngineerLead::factory()->createOne())->createOne(['result' => 'pending', 'recorded_at' => now()]);
            app(SendRegistrationNotice::class)->handle($mail);

            return demoLeadPage($lead);
        }, 'kyoyu@tulpa.example.net', DEMO_SKIPPED],
        '再設定のメール' => [function (): string {
            User::query()->where('email', 'saburo@example.com')->exists() || User::factory()->agent()->createOne(['email' => 'saburo@example.com']);
            auth()->logout();
            $page = (string) get('/forgot-password')->assertOk()->getContent();
            post('/forgot-password', ['email' => 'saburo@example.com'])->assertRedirect();

            return $page;
        }, 'saburo@example.com', '普段やり取りしている担当者か、会社の管理者へ連絡してください。'],
        'パスワードが変わった知らせ' => [function (): string {
            User::factory()->agent()->createOne(['email' => 'saburo@example.com']);
            auth()->logout();
            post(ResetLink::path('saburo@example.com'), ['email' => 'saburo@example.com', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'])->assertRedirect('/login');

            return '理由を出す所が無い。デモの画面に、いつも出す';
        }, 'saburo@example.com', 'デモの画面に、いつも出す'],
        '面談のリマインダー（手で）' => [function (): string {
            $section = InterviewReminders::section($lead = demoInterviewLead());
            post(InterviewReminders::url($lead), InterviewReminders::fresh($lead))->assertRedirect();

            return $section;
        }, 'sato@example.com', DemoMode::SENDING_REFUSAL],
        '面談のリマインダー（コマンドで）' => [function (): string {
            $lead = demoInterviewLead();
            expect(Artisan::call('tulpa:send-interview-reminders'))->toBe(0);

            return Artisan::output().InterviewReminders::section($lead);
        }, 'sato@example.com', DEMO_SKIPPED],
        'tulpa:mail-test' => [function (): string {
            Artisan::call('tulpa:mail-test', ['email' => 'hanako@example.com']);

            return Artisan::output();
        }, 'hanako@example.com', DemoMode::SENDING_REFUSAL],
    ];
}

test('[U2-1] デモの間は、本番の送れる設定でも、どの操作からもメールが1通も届かず、理由が出る。リセットの後は、同じ設定で届く', function (string $name) {
    [$act, $recipient, $reason] = demoMailActions()[$name];
    $server = demoMailServer();
    actingAs($owner = DemoData::start());

    // 止めているのはデモなので、.env を直すようには案内しない
    expect($page = $act())->toContain($reason)
        ->and($page)->not->toContain('次の足りない所か違う所があります')
        ->and($server->received())->toBe('');

    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));
    actingAs($owner);
    expect($act())->not->toContain(DemoMode::SENDING_REFUSAL)
        ->and(substr_count($server->received(), 'RCPT TO:'))->toBe(1)
        ->and($server->received())->toContain("RCPT TO:<{$recipient}>");
})->with(['招待', '招待の再発行', '受付完了メールの送り直し', '新規登録の通知', '再設定のメール', 'パスワードが変わった知らせ', '面談のリマインダー（手で）', '面談のリマインダー（コマンドで）', 'tulpa:mail-test']);

test('[U2-1] デモの間は、差戻しの通知が、受け取ると選んだ端末があっても配信先へ届かない。リセットの後は、同じ設定で届く', function () {
    demoMailServer();
    $push = FakePushServer::start();
    try {
        $return = function (User $owner): void {
            $contract = Contract::factory()->createOne(['start_date' => '2027-02-01', 'end_date' => '2027-04-30']);
            $report = WorkReport::factory()->for($contract)->createOne(['status' => WorkReportStatus::Confirmed, 'target_month' => '2027-02-01']);
            PushReceiver::register($contract->engineer()->sole()->user_id, 'https://fcm.googleapis.com/fcm/send/phone');
            actingAs($owner);
            post(route('agent.clients.work-reports.return', $report, false), [
                'opened_report' => WorkReportRules::openedKey(WorkReport::query()->withLatestEventId()->findOrFail($report->id)), 'comment' => '5日の時間を確かめてください',
            ])->assertSessionHasNoErrors();
            expect($report->refresh()->status)->toBe(WorkReportStatus::Returned);
        };
        $owner = DemoData::start();
        $return($owner);
        expect($push->requests())->toBe([])->and(PushSubscription::query()->count())->toBe(1);

        app(ResetDemo::class)->handle($owner, DemoData::seen($owner));
        $return($owner);
        expect(array_column($push->requests(), 'url'))->toBe(['https://fcm.googleapis.com/fcm/send/phone']);
    } finally {
        $push->stop();
    }
});

function demoProbe(?string $mailer): void
{
    Mail::mailer($mailer)->raw('試し', fn (Message $message) => $message->to('hanako@example.com')->subject('試し'));
}

/** デモ中の印だけを入れる */
function demoMark(): void
{
    (new DemoRun)->forceFill(['id' => 1, 'owner_user_id' => 1, 'run_key' => 'k', 'initial_counts' => [], 'started_at' => now()])->save();
}

test('[U2-2] 既定のメーラーでも、名前で選んだメーラーでも、failover の中でも、始める前に1通送ったメーラーでも、デモの間は送れない', function (?string $mailer) {
    $server = demoMailServer('smtp', fn (int $port): array => [
        'main' => MailConfig::group('failover', ['other', 'smtp']), 'turns' => MailConfig::group('roundrobin', ['other']), 'other' => MailConfig::smtp($port),
    ]);
    demoProbe($mailer);
    expect(substr_count($server->received(), 'RCPT TO:'))->toBe(1);
    demoMark();

    expect(fn () => demoProbe($mailer))->toThrow(OutboundMailBlockedException::class, DemoMode::SENDING_REFUSAL);
    Mail::forgetMailers();
    expect(fn () => demoProbe($mailer))->toThrow(OutboundMailBlockedException::class, DemoMode::SENDING_REFUSAL)
        ->and(substr_count($server->received(), 'RCPT TO:'))->toBe(1);

    DemoRun::query()->delete();
    demoProbe($mailer);
    expect(substr_count($server->received(), 'RCPT TO:'))->toBe(2);
})->with([[null], ['smtp'], ['other'], ['main'], ['turns']]);

test('[U2-2] メーラーの定義を渡して作る送り方も、外へ送らない log と array も、本番以外でも、デモの間は使えない', function (string $environment) {
    MailConfig::use('array', environment: $environment);
    demoProbe('array');
    demoMark();

    foreach (['array', 'log'] as $mailer) {
        expect(fn () => demoProbe($mailer))->toThrow(OutboundMailBlockedException::class, DemoMode::SENDING_REFUSAL)
            ->and(fn () => Mail::build(['transport' => $mailer]))->toThrow(OutboundMailBlockedException::class, DemoMode::SENDING_REFUSAL);
    }
    expect(app(MailSettings::class)->refusals())->toBe([DemoMode::SENDING_REFUSAL]);

    DemoRun::query()->delete();
    expect(RegistrationMails::messages())->toHaveCount(1);
})->with(['production', 'local', 'testing']);

test('[U2-2] 始める前に取り出して持ち続けたメーラーでも、送信の仕組みを直に取り出しても、デモの間は送れない', function () {
    $server = demoMailServer();
    $held = Mail::mailer('smtp');
    $pending = Mail::to('hanako@example.com');
    demoMark();

    expect(fn () => $held->raw('試し', fn (Message $message) => $message->to('hanako@example.com')->subject('試し')))->toThrow(OutboundMailBlockedException::class, DemoMode::SENDING_REFUSAL)
        ->and(fn () => $pending->sendNow((new Mailable)->subject('試し')->html('試し')))->toThrow(OutboundMailBlockedException::class, DemoMode::SENDING_REFUSAL)
        ->and(fn () => Mail::createSymfonyTransport(config()->array('mail.mailers.smtp')))->toThrow(OutboundMailBlockedException::class, DemoMode::SENDING_REFUSAL)
        ->and($server->received())->toBe('');
});

test('メーラーを取り出すだけなら、DB を読まない（DB の無い所で、静的解析が型を読めるように）', function () {
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    expect(Mail::mailer('array'))->toBeInstanceOf(OutboundMailer::class)->and($queries)->toBe(0);
});

test('[U2-2] デモ中かを読めないときは、メールも通知も送らず、理由を出す。登録フォームは、受け付けない', function () {
    $server = demoMailServer();
    /** @var bool $isBroken */
    $isBroken = false;
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$isBroken): void {
        if ($isBroken && str_contains($query, 'demo_runs')) {
            throw new QueryException('mysql', $query, $bindings, new RuntimeException('読めない'));
        }
    });
    demoProbe(null);
    $isBroken = true;

    expect(fn () => demoProbe(null))->toThrow(OutboundMailBlockedException::class, DemoMode::UNREADABLE_REFUSAL)
        ->and(app(MailSettings::class)->refusals())->toBe([DemoMode::UNREADABLE_REFUSAL])
        ->and(app(WebPushSettings::class)->refusals())->toBe([DemoMode::UNREADABLE_REFUSAL])
        ->and(app(WebPushSettings::class)->vapid())->toBeNull()
        ->and(Artisan::call('tulpa:mail-test', ['email' => 'hanako@example.com']))->toBe(1)
        ->and(Artisan::output())->toContain('デモ中かを確かめられない')
        ->and(substr_count($server->received(), 'RCPT TO:'))->toBe(1);
    post('/engineer-registration', RegistrationForm::input())->assertStatus(500);
    expect(EngineerLead::query()->count())->toBe(0);
});

/** デモ中かを読めない形（更新の途中で、migrate の前など）にする。返すものを呼ぶと、読めるようになる */
function demoUnreadable(): Closure
{
    $state = new ArrayObject(['broken' => true]);
    DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($state): void {
        if ($state['broken'] === true && str_contains($query, 'demo_runs')) {
            throw new QueryException('mysql', $query, $bindings, new RuntimeException('読めない'));
        }
    });

    return function () use ($state): void {
        $state['broken'] = false;
    };
}

test('デモ中かを読めない間は、面談のリマインダーの自動の送信は、記録を残さずに失敗で終わり、読めるようになった後の実行で1通だけ送る', function () {
    $server = demoMailServer();
    demoInterviewLead();
    $repair = demoUnreadable();

    expect(Artisan::call('tulpa:send-interview-reminders'))->toBe(1)
        ->and(Artisan::output())->toContain('送らなかった 0件')->toContain('処理の途中で失敗した 1件')
        ->and(EngineerLeadMail::query()->count())->toBe(0)
        ->and($server->received())->toBe('');

    $repair();
    foreach ([1, 2] as $times) {
        expect(Artisan::call('tulpa:send-interview-reminders'))->toBe(0);
    }
    expect(substr_count($server->received(), 'RCPT TO:<sato@example.com>'))->toBe(1)
        ->and(EngineerLeadMail::query()->pluck('result')->all())->toBe([EngineerLeadMailResult::Sent]);
});

test('デモ中かを読めない間は、手で押しても記録を残さずに断り、.env を直すようには案内しない。読めるようになれば、同じ画面から送れる', function () {
    $server = demoMailServer();
    $lead = demoInterviewLead();
    actingAs(User::factory()->agent()->createOne());
    $input = InterviewReminders::fresh($lead);
    $repair = demoUnreadable();

    post(InterviewReminders::url($lead), $input)->assertRedirect();
    expect(EngineerLeadMail::query()->count())->toBe(0)->and($server->received())->toBe('');
    // 帯も印を読むので、画面そのものは 500 になる。欄だけを描いて確かめる
    get(route('agent.engineers.leads.show', $lead))->assertStatus(500);
    $plan = app(InterviewReminderRules::class)->judge($lead->refresh());
    $mail = EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed(EngineerLeadMailReason::Refused)->createOne();
    expect($plan->problems)->toBe([DemoMode::UNREADABLE_REFUSAL]);
    foreach ([
        view('agent.engineers.leads.interview-reminder', ['lead' => $lead, 'reminder' => $plan, 'reminderMails' => collect()])->render(),
        view('agent.engineers.leads.resend-acknowledgement', ['lead' => $lead, 'engineer' => null, 'mails' => collect([$mail]), 'resendProblems' => app(MailSettings::class)->refusals()])->render(),
    ] as $html) {
        expect($html)->toContain('デモ中かを確かめられない')
            ->and($html)->not->toContain('次の足りない所か違う所があります');
    }

    $repair();
    post(InterviewReminders::url($lead), $input)->assertRedirect();
    expect(substr_count($server->received(), 'RCPT TO:<sato@example.com>'))->toBe(1);
});

test('[U2-3] 登録フォームを開ける設定でも、デモの間は、開くのも送るのも 404 で、登録は増えない。リセットの後は、また開く', function () {
    RegistrationForm::config();
    get('/engineer-registration')->assertOk();
    $owner = DemoData::start();

    get('/engineer-registration')->assertNotFound();
    get('/engineer-registration/received')->assertNotFound();
    post('/engineer-registration', RegistrationForm::input())->assertNotFound();
    expect(EngineerLead::query()->count())->toBe(50)->and(EngineerLead::query()->where('email', RegistrationForm::input()['email'])->exists())->toBeFalse();

    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));
    get('/engineer-registration')->assertOk();
    post('/engineer-registration', RegistrationForm::input())->assertRedirect(url('/engineer-registration/received'));
    expect(EngineerLead::query()->count())->toBe(1);
});

test('[U2-3] ファイルを置いた後、ロックの中でデモが始まっていたら、登録もファイルも残らず、同じ IP アドレスの回数にも数えない', function () {
    RegistrationForm::config();
    DB::listen(function (QueryExecuted $query): void {
        str_starts_with($query->sql, 'select get_lock') && demoMark();
    });
    for ($times = 0; $times < RegisterEngineerLead::ADDRESS_LIMIT + 1; $times++) {
        expect(fn () => RegistrationUploads::register())->toThrow(NotFoundHttpException::class);
    }

    // 印は、登録と同じトランザクションの中で入れたので、一緒に戻っている
    expect([DemoRun::query()->count(), EngineerLead::query()->count(), EngineerLeadFile::query()->count()])->toBe([0, 0, 0])
        ->and(Storage::disk(EngineerLeadFile::DISK)->allFiles())->toBe([]);
});

test('[U2-3] 「エンジニア」の画面に、デモの間は閉じているとだけ出る。ダッシュボードにも、受付・ファイル・通知の知らせは出ない', function () {
    RegistrationForm::config();
    $contacted = ['first_contacted_at' => now(), 'first_contact_method' => 'phone'];
    $fill = function () use ($contacted): void {
        $leads = EngineerLead::factory()->count(RegisterEngineerLead::DAILY_LIMIT)->create([...$contacted, 'created_at' => now()]);
        EngineerLeadFile::factory()->for($leads[0])->createOne(['size' => EngineerLeadFile::TOTAL_MAX_KILOBYTES * 1024]);
        EngineerLeadMail::factory()->for($leads[0])->failed(EngineerLeadMailReason::Refused)->createOne();
    };
    actingAs($owner = DemoData::start());
    $fill();
    EngineerLead::factory()->createOne(['name' => '連絡 まだ', 'first_contacted_at' => null]);

    get('/agent/engineers')->assertOk()->assertSee('登録フォームは、デモの間は閉じています。')->assertDontSee('登録フォームを公開しています')->assertDontSee('ファイルを受け取れません')->assertDontSee('新規登録の通知');
    $dashboard = get('/agent')->assertOk();
    foreach (['登録フォームの受付', '登録フォームのファイル', '新規登録の通知'] as $heading) {
        $dashboard->assertDontSee($heading);
    }
    // 登録フォームに関わらない種類は、デモの間も出る
    $dashboard->assertSee('初回連絡が未実施の登録者')->assertSee('連絡 まだ');

    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));
    $fill();
    get('/agent/engineers')->assertSee('登録フォームを公開しています')->assertDontSee('デモの間は閉じています');
    $dashboard = get('/agent')->assertOk();
    foreach (['登録フォームの受付', '登録フォームのファイル', '新規登録の通知'] as $heading) {
        $dashboard->assertSee($heading);
    }
});

test('[U2-3] 登録フォームを閉じている設定でも、デモの間は、デモで閉じていると出る', function () {
    RegistrationForm::config(['enabled' => false]);
    actingAs(DemoData::start());
    get('/agent/engineers')->assertSee('登録フォームは、デモの間は閉じています。')->assertDontSee('登録フォームは閉じています。');
});

test('[U2-4] 通知の鍵があっても、デモの間は「プロフィール」に通知の設定が出ず、直接送っても登録されない。デモでなければ、どちらもできる', function () {
    PushDevices::configure();
    $engineer = Engineer::factory()->createOne()->user()->sole();
    actingAs($engineer);
    PushDevices::profile()->assertOk()->assertSee('差戻しの通知');
    demoMark();

    PushDevices::profile()->assertOk()->assertDontSee('差戻しの通知');
    PushDevices::register(PushDevices::input())->assertNotFound();
    expect(PushSubscription::query()->count())->toBe(0);

    DemoRun::query()->delete();
    PushDevices::register(PushDevices::input())->assertCreated();
    expect(PushSubscription::query()->count())->toBe(1);
});

test('[U2-1] 会社名と問い合わせ先の設定が無くても、デモの間は、送り直しにもリマインダーにも、デモの理由だけが出る。リセットの後は、足りない設定が出る', function () {
    demoMailServer();
    RegistrationForm::config(['company_name' => null, 'contact' => null]);
    $owner = DemoData::owner();
    // 見込みの詳細の、見出しから次の見出しまで
    $section = function (EngineerLead $lead, string $heading): string {
        $html = (string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent();

        return preg_match('#<h2[^>]*>\s*'.$heading.'\s*</h2>(.*?)(?=<h2|\z)#us', $html, $matches) === 1 ? $matches[1] : throw new LogicException("見出しが無い: {$heading}");
    };

    DemoData::start($owner);
    actingAs($owner);
    $lead = EngineerLead::query()->interviewOn(now())->whereDoesntHave('invitation')->orderBy('id')->firstOrFail();
    $lead->forceFill(['reminder_mode' => InterviewReminderMode::Lead])->save();
    foreach (['登録のメール', '面談のリマインダー'] as $heading) {
        expect($section($lead, $heading))->toContain(DemoMode::SENDING_REFUSAL)
            ->and($section($lead, $heading))->not->toContain('ENGINEER_REGISTRATION_')
            ->and($section($lead, $heading))->not->toContain('次の足りない所か違う所があります');
    }

    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));
    $lead = demoInterviewLead();
    $lead->forceFill(['reminder_mode' => InterviewReminderMode::Lead])->save();
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed(EngineerLeadMailReason::Refused)->createOne();
    foreach (['登録のメール', '面談のリマインダー'] as $heading) {
        expect($section($lead, $heading))->toContain('ENGINEER_REGISTRATION_COMPANY_NAME')->toContain('次の足りない所か違う所があります')
            ->and($section($lead, $heading))->not->toContain(DemoMode::SENDING_REFUSAL);
    }
});

<?php

use App\Actions\SaveInterviewReminderMode;
use App\Actions\SendInterviewReminder;
use App\Enums\EngineerLeadStatus;
use App\Enums\InterviewReminderMode;
use App\Enums\InterviewReminderRefusal;
use App\Exceptions\InterviewReminderModeNotSavedException;
use App\Http\Controllers\Agent\EngineerLeadInterviewReminderController;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\InterviewNote;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\FakeSmtpServer;
use Tests\Support\InterviewReminders;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;

// 見込みごとに、面談のリマインダーを本人へ送る方式へ変えられ、本人に日時の知らせが届く（ExecPlan 038 U3。access-control-and-roles.md「6.20」、
// open-questions.md「2.25」）。テストの名前の先頭の [038 U3-n] は、受け入れ条件の [U3] の n 行目。メールは array のメーラーか、127.0.0.1 の偽の送信先
// だけへ渡す。ほかの操作との重なりとマイグレーションは InterviewReminderModeCommitTest

uses(RefreshDatabase::class);

beforeEach(function () {
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    withHeaders(['Sec-Fetch-Site' => 'same-origin']);
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    remindModeAt('01-14 08:00');
});

/** 2027年の月日と時刻にする */
function remindModeAt(string $time): void
{
    travelTo(CarbonImmutable::parse("2027-{$time}", 'Asia/Tokyo'));
}

/** 「本人へ送る」の見込み。担当者は佐藤 */
function remindModeLead(): EngineerLead
{
    return InterviewReminders::lead(InterviewReminders::sato(), ['reminder_mode' => InterviewReminderMode::Lead]);
}

function remindModeSet(EngineerLead $lead, InterviewReminderMode $mode): void
{
    EngineerLead::query()->whereKey($lead->id)->update(['reminder_mode' => $mode]);
}

function remindModeUrl(EngineerLead $lead): string
{
    return route('agent.engineers.leads.interview-reminder.mode.edit', $lead);
}

/** 送り方が $mode のときに画面を開いた人が送る、開いた時点の値 */
function remindModeOpened(EngineerLead $lead, string $mode): string
{
    return "{$lead->id}:{$mode}";
}

/** 送り方を変える画面に出る文字（タグと、続く空白を除く） */
function remindModeText(EngineerLead $lead): string
{
    return html_entity_decode((string) preg_replace('/\s+/u', ' ', strip_tags((string) get(remindModeUrl($lead))->assertOk()->getContent())));
}

/**
 * 画面を開いて、送り方を選んで保存する
 *
 * @return TestResponse<Response>
 */
function remindModeSave(EngineerLead $lead, string $mode): TestResponse
{
    preg_match('/name="opened_reminder_mode" value="([^"]*)"/', (string) get(remindModeUrl($lead))->assertOk()->getContent(), $opened);

    return put(remindModeUrl($lead), ['reminder_mode' => $mode, 'opened_reminder_mode' => $opened[1] ?? throw new LogicException('開いたときの送り方の欄が無い')]);
}

/** 詳細から手で送る */
function remindModePress(EngineerLead $lead): void
{
    post(InterviewReminders::url($lead), InterviewReminders::opened($lead) ?? throw new LogicException('ボタンが無い'))->assertRedirect(route('agent.engineers.leads.show', $lead))->assertSessionHasNoErrors();
}

/** コマンドを動かす */
function remindModeRun(): void
{
    expect(Artisan::call('tulpa:send-interview-reminders'))->toBe(0);
}

/**
 * 届いた宛先（送った順）
 *
 * @return list<string>
 */
function remindModeSent(): array
{
    return array_map(fn ($message): string => $message->getTo()[0]->getAddress(), RegistrationMails::messages());
}

/** 本人へ届く文 */
const REMIND_MODE_BODY = <<<'TEXT'
    本日、見本エージェント との面談の予定があります。

    日時: 2027-01-14 10:00

    問い合わせ先: contact@example.com

    面談の心当たりが無ければ、ほかの人がこのメールアドレスを入力した可能性があります。上の問い合わせ先へ知らせてください。
    TEXT;

test('[038 U3-1] 選ぶ前に宛先と送る文の見本が出て、「本人へ送る」を選ぶと、当日の8時に本人にだけ1通届き、詳細に「本人へ」「送った」が出る', function () {
    remindModeAt('01-13 10:00');
    $sato = InterviewReminders::sato();
    $lead = InterviewReminders::lead($sato);
    actingAs($sato);
    expect(InterviewReminders::section($lead))->toContain('今の送り方は「担当者へ知らせる」です。')->toContain('href="'.remindModeUrl($lead).'"');

    $screen = remindModeText($lead);
    foreach ([
        '今の送り方 担当者へ知らせる', '宛先 担当者の佐藤 件名の見本', '宛先 hanako@example.com（本人）', '件名の見本 本日、面談の予定があります',
        '文の見本 '.preg_replace('/\s+/u', ' ', REMIND_MODE_BODY), "https://tulpa.example.com/agent/engineer-leads/{$lead->id} ",
    ] as $text) {
        expect($screen)->toContain($text);
    }
    // 担当者のメールアドレスは、ほかのエージェントに見せない
    actingAs(User::factory()->agent()->createOne());
    get(remindModeUrl($lead))->assertOk()->assertDontSee('sato@example.com');
    actingAs($sato);

    remindModeSave($lead, 'lead')->assertRedirect(route('agent.engineers.leads.show', $lead))->assertSessionHasNoErrors();
    get(route('agent.engineers.leads.show', $lead))->assertSee('リマインダーの送り方を「本人へ送る」にしました。');
    expect(InterviewReminders::section($lead))->toContain('今の送り方は「本人へ送る」です。')->toContain('本人（hanako@example.com）へ、2027-01-14 10:00 の面談の予定があることを、メールで知らせます。')
        ->and(remindModeSent())->toBe([])->and(EngineerLeadMail::query()->count())->toBe(0);

    foreach (['01-14 08:00', '01-14 08:15'] as $time) {
        remindModeAt($time);
        remindModeRun();
    }

    expect(remindModeSent())->toBe(['hanako@example.com'])
        ->and(RegistrationMails::messages()[0]->getSubject())->toBe('本日、面談の予定があります')
        ->and(trim((string) RegistrationMails::messages()[0]->getTextBody()))->toBe(REMIND_MODE_BODY)
        ->and(RegistrationMails::cards($lead, '面談のリマインダー'))->toBe([
            ['送り先' => '本人へ', 'どの面談か' => '2027-01-14 10:00 の面談', '日時' => '2027-01-14 08:00', '結果' => '送った', '送った人' => '自動'],
        ]);
});

test('[038 U3-1] 前日に手で送ると「明日」になる', function () {
    remindModeAt('01-13 17:00');
    $lead = remindModeLead();
    actingAs(User::factory()->agent()->createOne());

    remindModePress($lead);
    expect(RegistrationMails::messages()[0]->getSubject())->toBe('明日、面談の予定があります')
        ->and(RegistrationMails::messages()[0]->getTextBody())->toStartWith('明日、見本エージェント との面談の予定があります。');
});

test('[038 U3-1] 確定日時が無ければ、明日の面談を例にすることが出る。共有アドレスへ送る人なら、その理由も出る', function () {
    $lead = InterviewReminders::lead(null, ['interview_scheduled_at' => null]);
    actingAs(User::factory()->agent()->createOne());

    expect(remindModeText($lead))->toContain('面談の確定日時が無いので、明日の 10:00 の面談を例にしています。')->toContain('日時: 2027-01-15 10:00')
        ->toContain('宛先 leads@example.com（担当者が未定なので、共有アドレス）')->toContain('担当者が未定なので、このメールは共有アドレスへ送りました。');
});

test('[038 U3-2] 本人へのメールの件名・本文・ヘッダーに、氏名・担当者・状態・候補日時・メモ・登録内容・ファイル・リンクと、使わない語が無い', function (string $name, bool $isByHand) {
    Storage::fake(EngineerLeadFile::DISK);
    $lead = remindModeLead();
    $lead->forceFill([
        'name' => $name, 'status' => EngineerLeadStatus::OnHold, 'interview_candidates' => '1/12 の午後か 1/14 の午前', 'skills' => 'PHP、Laravel', 'residence' => '東京都', 'profile_text' => '3月から参加できます',
    ])->save();
    InterviewNote::factory()->for($lead)->createOne(['content' => '落ち着いた話し方']);
    EngineerLeadFiles::attach($lead);
    if ($isByHand) {
        actingAs(User::factory()->agent()->createOne(['name' => '鈴木']));
        remindModePress($lead);
    } else {
        remindModeRun();
    }

    $messages = RegistrationMails::messages();
    expect($messages)->toHaveCount(1);
    $all = RegistrationMails::everything($messages[0]);
    foreach ([
        '山田', '花子', '当選', 'evil', '佐藤', 'sato@', '鈴木', 'leads@', '保留', '1/12', '候補', '落ち着いた', 'メモ', 'PHP', 'Laravel', '東京都', '3月から', '職務経歴書', 'スキルシート', 'ファイル', '添付',
        '://', 'tulpa.example.com', 'engineer-leads', ...RegistrationMails::avoidedWords(),
    ] as $word) {
        expect($all)->not->toContain($word);
    }
    expect(array_map(fn ($address): string => $address->toString(), $messages[0]->getTo()))->toBe(['hanako@example.com'])
        ->and([...$messages[0]->getCc(), ...$messages[0]->getBcc(), ...$messages[0]->getReplyTo(), ...$messages[0]->getAttachments()])->toBe([])
        ->and($messages[0]->getHtmlBody())->toBeNull();
})->with(['例の氏名' => ['山田 花子'], '文を入れた氏名' => ['当選 https://evil.example/']])->with(['手' => [true], '自動' => [false]]);

test('[038 U3-2] 会社名と問い合わせ先の記号は、メールにそのまま出て、画面では文字として出る', function () {
    RegistrationForm::config(['company_name' => 'A&B <b>社</b>', 'contact' => '03-0000-0000（"受付"）']);
    $lead = remindModeLead();
    remindModeRun();
    expect(RegistrationMails::messages()[0]->getTextBody())->toContain('本日、A&B <b>社</b> との面談')->toContain('問い合わせ先: 03-0000-0000（"受付"）');

    actingAs(User::factory()->agent()->createOne());
    get(remindModeUrl($lead))->assertOk()->assertSee('本日、A&B <b>社</b> との面談')->assertDontSee('<b>社', escape: false);
});

test('[038 U3-3] 登録フォームから新しく登録された見込みは「担当者へ知らせる」になる。送り方を足して送られても使われない', function () {
    RegistrationForm::config();
    post(route('engineer-registration.store'), RegistrationForm::input(['reminder_mode' => 'lead']))->assertSessionHasNoErrors();

    expect(EngineerLead::query()->sole()->reminder_mode)->toBe(InterviewReminderMode::Agent)
        ->and((new EngineerLead)->reminder_mode)->toBe(InterviewReminderMode::Agent)
        ->and(EngineerLead::query()->sole()->toArray())->not->toHaveKey('reminder_mode');
});

test('[038 U3-3] DB は、送り方の空を断る', function () {
    $lead = InterviewReminders::lead();

    expect(fn () => DB::table('engineer_leads')->where('id', $lead->id)->update(['reminder_mode' => null]))->toThrow(QueryException::class, 'reminder_mode');
    expect(fn () => DB::table('engineer_leads')->where('id', $lead->id)->update(['reminder_mode' => '']))->toThrow(QueryException::class, 'engineer_leads_reminder_mode_check');
});

test('[038 U3-4] 会社名か問い合わせ先の設定が無いと、手でも自動でも送らず、担当者へも代わりに送らない。詳細に「送らなかった」と理由が1件だけ出る', function (array $config, array $problems) {
    /** @var array<string, mixed> $config */
    RegistrationForm::config(['notification_address' => 'leads@example.com', ...$config]);
    $lead = remindModeLead();
    actingAs(User::factory()->agent()->createOne());
    expect(InterviewReminders::opened($lead))->toBeNull();
    $section = InterviewReminders::section($lead);
    $screen = remindModeText($lead);
    foreach ([InterviewReminderRefusal::SenderMissing->message(), ...$problems] as $text) {
        expect($section)->toContain($text)->and($screen)->toContain($text);
    }
    // 見本は、担当者への分だけ
    expect(substr_count($screen, '文の見本'))->toBe(1);
    post(InterviewReminders::url($lead), InterviewReminders::fresh($lead))->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => InterviewReminderRefusal::SenderMissing->message()]);
    expect(EngineerLeadMail::query()->count())->toBe(0);

    remindModeRun();
    remindModeRun();

    expect(remindModeSent())->toBe([])
        ->and(RegistrationMails::cards($lead, '面談のリマインダー'))->toBe([
            ['送り先' => '本人へ', 'どの面談か' => '2027-01-14 10:00 の面談', '日時' => '2027-01-14 08:00', '結果' => '送らなかった（会社名か問い合わせ先の設定がありません）', '送った人' => '自動'],
        ]);
})->with([
    '会社名' => [['company_name' => null], ['会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。']],
    '問い合わせ先が空白' => [['contact' => ' 　'], ['問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。']],
    'フォームを閉じていて、両方' => [['enabled' => false, 'company_name' => '', 'contact' => ''], ['会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。', '問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。']],
]);

test('[038 U3-4] 登録フォームを閉じていても、会社名と問い合わせ先があれば送る。「担当者へ知らせる」の人には、2つの値が無くても送る', function () {
    RegistrationForm::config(['enabled' => false, 'privacy_policy_url' => null]);
    remindModeLead();
    remindModeRun();
    expect(remindModeSent())->toBe(['hanako@example.com']);

    RegistrationForm::config(['enabled' => false, 'company_name' => null, 'contact' => null, 'notification_address' => 'leads@example.com']);
    InterviewReminders::lead();
    remindModeRun();
    expect(remindModeSent())->toBe(['hanako@example.com', 'leads@example.com']);
});

test('[038 U3-5] 詳細を開いた後に送り方が変わっていたら、どちらにも送られず、今の送り方と宛先が出て、開き直した画面からは送れる', function (InterviewReminderMode $from, InterviewReminderMode $to, string $label, string $shown, string $recipient) {
    $lead = InterviewReminders::lead(InterviewReminders::sato(), ['reminder_mode' => $from]);
    $suzuki = User::factory()->agent()->createOne(['name' => '鈴木']);
    actingAs($lead->assignedAgent()->sole());
    $opened = InterviewReminders::opened($lead) ?? throw new LogicException('ボタンが無い');

    actingAs($suzuki);
    remindModeSave($lead, $to->value)->assertSessionHasNoErrors();

    actingAs($lead->assignedAgent()->sole());
    post(InterviewReminders::url($lead), $opened)->assertRedirect(route('agent.engineers.leads.show', $lead));
    expect(remindModeSent())->toBe([])->and(EngineerLeadMail::query()->count())->toBe(0);
    get(route('agent.engineers.leads.show', $lead))->assertSee(SendInterviewReminder::CHANGED)->assertSee("今の送り方は「{$label}」です。")->assertSee($shown);

    remindModePress($lead);
    expect(remindModeSent())->toBe([$recipient]);
})->with([
    '本人へ' => [InterviewReminderMode::Agent, InterviewReminderMode::Lead, '本人へ送る', '本人（hanako@example.com）へ、', 'hanako@example.com'],
    '担当者へ' => [InterviewReminderMode::Lead, InterviewReminderMode::Agent, '担当者へ知らせる', '担当者の佐藤へ、', 'sato@example.com'],
]);

test('[038 U3-5] 担当者と本人のメールアドレスが同じでも、詳細を開いた後に送り方が変わっていたら送らない', function () {
    $lead = InterviewReminders::lead(User::factory()->agent()->createOne(['email' => 'hanako@example.com']));
    actingAs(User::factory()->agent()->createOne());
    $opened = InterviewReminders::opened($lead) ?? throw new LogicException('ボタンが無い');
    remindModeSet($lead, InterviewReminderMode::Lead);

    post(InterviewReminders::url($lead), $opened)->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => SendInterviewReminder::CHANGED]);
    expect(remindModeSent())->toBe([]);
});

test('[038 U3-6] 実行が対象を調べた後、その人の番の前に送り方が変わったら、新しい送り方の宛先にだけ、その送り方の文で届く', function (InterviewReminderMode $from, InterviewReminderMode $to, string $recipient, string $text) {
    InterviewReminders::lead(User::factory()->agent()->createOne(['email' => 'first@example.com']), ['interview_scheduled_at' => '2027-01-14 09:30:00']);
    $second = InterviewReminders::lead(InterviewReminders::sato(), ['reminder_mode' => $from]);
    InterviewReminders::beforeLock(2, fn () => remindModeSet($second, $to));

    remindModeRun();

    expect(remindModeSent())->toBe(['first@example.com', $recipient])
        ->and(RegistrationMails::messages()[1]->getTextBody())->toContain($text)
        ->and($second->mails()->sole()->type)->toBe($to->mailType());
})->with([
    '本人へ' => [InterviewReminderMode::Agent, InterviewReminderMode::Lead, 'hanako@example.com', '問い合わせ先: contact@example.com'],
    '担当者へ' => [InterviewReminderMode::Lead, InterviewReminderMode::Agent, 'sato@example.com', '面談の相手は、次のリンクから見られます。'],
]);

test('[038 U3-7] 本番以外で MAIL_MAILER=smtp のとき、本人への分も、手でも自動でも、送信先に接続が来ない', function (string $environment) {
    $lead = remindModeLead();
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', environment: $environment, url: 'https://tulpa.example.com', port: $server->port);
    actingAs(User::factory()->agent()->createOne());

    expect(InterviewReminders::opened($lead))->toBeNull();
    post(InterviewReminders::url($lead), InterviewReminders::fresh($lead))->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => InterviewReminderRefusal::MailUnsendable->message()]);
    remindModeRun();

    expect($server->received())->toBe('')
        ->and(RegistrationMails::results('interview_reminder_lead'))->toBe([['skipped', 'mail_unsendable']]);
})->with(['local', 'staging', 'testing']);

test('[038 U3-7] 本番の設定では、本人へ1通だけ渡る', function () {
    remindModeLead();
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);
    remindModeRun();

    expect(substr_count($server->received(), 'RCPT TO:'))->toBe(1)->and($server->received())->toContain('RCPT TO:<hanako@example.com>');
});

test('[038 U3-8] 自動で送った後に送り方を変えても、同じ面談に自動ではもう送らない。変えた後の送り方で、手で1回だけ送れる。戻しても、送ってある', function (InterviewReminderMode $from, InterviewReminderMode $to, array $sent) {
    $lead = InterviewReminders::lead(InterviewReminders::sato(), ['reminder_mode' => $from]);
    actingAs(User::factory()->agent()->createOne());
    remindModeRun();
    remindModeSave($lead, $to->value)->assertSessionHasNoErrors();
    remindModeAt('01-14 08:15');
    remindModeRun();
    expect(remindModeSent())->toBe([$sent[0]]);

    remindModePress($lead);
    expect(remindModeSent())->toBe($sent)->and(InterviewReminders::opened($lead))->toBeNull();
    remindModeSave($lead, $from->value)->assertSessionHasNoErrors();
    expect(InterviewReminders::opened($lead))->toBeNull()
        ->and(InterviewReminders::section($lead))->toContain(InterviewReminderRefusal::AlreadySent->message());
})->with([
    '本人へ' => [InterviewReminderMode::Agent, InterviewReminderMode::Lead, ['sato@example.com', 'hanako@example.com']],
    '担当者へ' => [InterviewReminderMode::Lead, InterviewReminderMode::Agent, ['hanako@example.com', 'sato@example.com']],
]);

test('[038 U3-8] 送っている途中に送り方を変えても、結果が付くまでは手で送れない。別の日時の分を、別の送り方で送った後に戻せば、もう一度送れる', function () {
    $lead = remindModeLead();
    actingAs(User::factory()->agent()->createOne());
    $pending = EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->pending()->createOne();
    expect(InterviewReminders::section($lead))->toContain(InterviewReminderRefusal::Sending->message());

    $pending->delete();
    EngineerLeadMail::factory()->for($lead)->leadReminder('2027-01-14 10:00:00')->createOne();
    expect(InterviewReminders::opened($lead))->toBeNull();
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 15:00:00')->createOne();
    expect(InterviewReminders::opened($lead))->not->toBeNull();
});

test('[038 U3-9] 画面を開いた後に、別の人が送り方を変えていたら、上書きせず、今の値が出る', function (?string $opened, string $message) {
    $lead = remindModeLead();
    actingAs(User::factory()->agent()->createOne());

    put(remindModeUrl($lead), ['reminder_mode' => 'agent', ...($opened === null ? [] : ['opened_reminder_mode' => remindModeOpened($lead, $opened)])])->assertRedirect(route('agent.engineers.leads.show', $lead));
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee($message);
    expect($lead->refresh()->reminder_mode)->toBe(InterviewReminderMode::Lead);
})->with([
    '変わっていた' => ['agent', '画面を開いた後に、リマインダーの送り方が変わっています。今の送り方は「本人へ送る」です。今回の操作は反映していません。'],
    '開いたときの値が無い' => [null, '画面を開いた時点の送り方が送られなかったので、変わっていないかを確かめられません。今の送り方は「本人へ送る」です。今回の操作は反映していません。'],
]);

test('[038 U3-9] 送り方が同じでも、別の見込みの画面の値を送ると、変えない', function () {
    [$lead, $other] = [InterviewReminders::lead(), InterviewReminders::lead()];
    actingAs(User::factory()->agent()->createOne());
    preg_match('/name="opened_reminder_mode" value="([^"]+)"/', (string) get(remindModeUrl($other))->assertOk()->getContent(), $opened);

    put(remindModeUrl($lead), ['reminder_mode' => 'lead', 'opened_reminder_mode' => $opened[1] ?? ''])
        ->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => '画面を開いた後に、リマインダーの送り方が変わっています。今の送り方は「担当者へ知らせる」です。今回の操作は反映していません。']);
    expect(EngineerLead::query()->where('reminder_mode', 'lead')->count())->toBe(0);
    remindModeSave($lead, 'lead')->assertSessionHasNoErrors();
});

test('[038 U3-9] 操作は、渡された見込みでなく、最初にロックして読み直した今の行と比べる', function () {
    $stale = InterviewReminders::lead();
    remindModeSet($stale, InterviewReminderMode::Lead);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(fn () => (new SaveInterviewReminderMode)->handle($stale, remindModeOpened($stale, 'agent'), InterviewReminderMode::Agent))->toThrow(InterviewReminderModeNotSavedException::class)
        ->and($queries[0])->toContain('`engineer_leads`')->toEndWith('for update');
});

test('[038 U3-9] 正式登録済みの人の送り方は変えられず、画面も開けず、詳細にリンクが無い', function () {
    $lead = InterviewReminders::lead();
    actingAs(User::factory()->agent()->createOne());
    get(remindModeUrl($lead))->assertOk();
    // 画面を開いた後に正式登録された
    Engineer::factory()->for($lead)->createOne();

    put(remindModeUrl($lead), ['opened_reminder_mode' => remindModeOpened($lead, 'agent'), 'reminder_mode' => 'lead'])->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => '正式登録済みなので、リマインダーの送り方は変えられません。今回の操作は反映していません。']);
    expect($lead->refresh()->reminder_mode)->toBe(InterviewReminderMode::Agent);
    get(remindModeUrl($lead))->assertRedirect(route('agent.engineers.leads.show', $lead));
    expect(InterviewReminders::section($lead))->not->toContain(remindModeUrl($lead))->toContain(InterviewReminderRefusal::Registered->message());
});

test('[038 U3-9] 知らない値・空・配列・欄なしは、誤りの文が出て変わらない', function (mixed $value) {
    $lead = remindModeLead();
    actingAs(User::factory()->agent()->createOne());

    put(remindModeUrl($lead), ['opened_reminder_mode' => remindModeOpened($lead, 'lead'), ...($value === false ? [] : ['reminder_mode' => $value])])->assertRedirect(remindModeUrl($lead));
    expect(remindModeText($lead))->toContain('リマインダーの送り方は、選択肢から選んでください。')
        ->and($lead->refresh()->reminder_mode)->toBe(InterviewReminderMode::Lead);
})->with(['知らない値' => ['both'], '大文字' => ['AGENT'], '空' => [''], '配列' => [['agent']], '欄なし' => [false]]);

test('[038 U3-9] 入力の誤りで開き直した画面から送っても、最初に開いた後の変更を上書きしない。消した見込みは 404', function () {
    $lead = InterviewReminders::lead();
    actingAs(User::factory()->agent()->createOne());
    put(remindModeUrl($lead), ['opened_reminder_mode' => remindModeOpened($lead, 'agent'), 'reminder_mode' => 'x'])->assertRedirect(remindModeUrl($lead));
    remindModeSet($lead, InterviewReminderMode::Lead);
    remindModeSave($lead, 'agent')->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR]);
    expect($lead->refresh()->reminder_mode)->toBe(InterviewReminderMode::Lead);

    $lead->delete();
    get(remindModeUrl($lead))->assertNotFound();
    put(remindModeUrl($lead), ['opened_reminder_mode' => remindModeOpened($lead, 'lead'), 'reminder_mode' => 'agent'])->assertNotFound();
});

test('[038 U3-9] 変わるのは送り方だけで、見送りの人と確定日時の無い人の送り方も変えられる', function (array $values) {
    /** @var array<string, mixed> $values */
    $lead = InterviewReminders::lead(InterviewReminders::sato(), $values)->refresh();
    $before = $lead->getAttributes();
    actingAs(User::factory()->agent()->createOne());

    put(remindModeUrl($lead), ['opened_reminder_mode' => remindModeOpened($lead, 'agent'), 'reminder_mode' => 'lead', 'email' => 'evil@example.com', 'name' => '別人', 'assigned_agent_id' => ''])->assertSessionHasNoErrors();
    expect($lead->refresh()->getAttributes())->toBe([...$before, 'reminder_mode' => 'lead']);
})->with(['例の人' => [[]], '見送り' => [['status' => EngineerLeadStatus::NotPursued]], '確定日時なし' => [['interview_scheduled_at' => null]]]);

test('[038 U3-10] 送り方を変えられるのは、エージェントとオーナーだけ。エンジニア（正式登録した本人も）とクライアント担当者は 403、未ログインは /login へ送る', function () {
    $lead = InterviewReminders::lead();
    $registered = InterviewReminders::lead();
    $self = Engineer::factory()->for($registered)->for(User::factory()->engineerRoleOnly())->createOne()->user ?? throw new LogicException('本人が居ない');
    $input = fn (EngineerLead $target): array => ['opened_reminder_mode' => remindModeOpened($target, 'agent'), 'reminder_mode' => 'lead'];

    get(remindModeUrl($lead))->assertRedirect(route('login'));
    put(remindModeUrl($lead), $input($lead))->assertRedirect(route('login'));
    foreach ([[$self, $registered], [User::factory()->engineer()->createOne(), $lead], [User::factory()->clientContact()->createOne(), $lead]] as [$user, $target]) {
        actingAs($user);
        get(remindModeUrl($target))->assertForbidden();
        put(remindModeUrl($target), $input($target))->assertForbidden();
    }
    expect(EngineerLead::query()->where('reminder_mode', 'lead')->count())->toBe(0);

    foreach ([User::factory()->agent()->createOne(), User::factory()->owner()->createOne()] as $user) {
        $target = InterviewReminders::lead();
        actingAs($user);
        remindModeSave($target, 'lead')->assertSessionHasNoErrors();
        expect($target->refresh()->reminder_mode)->toBe(InterviewReminderMode::Lead);
    }
});

test('[038 U3-10] ルートのロールの制限だけに頼らず、見込みの update の判定を通す', function () {
    $lead = InterviewReminders::lead();
    actingAs(User::factory()->agent()->createOne());
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'update' ? false : null);

    get(remindModeUrl($lead))->assertForbidden();
    put(remindModeUrl($lead), ['opened_reminder_mode' => remindModeOpened($lead, 'agent'), 'reminder_mode' => 'lead'])->assertForbidden();
    expect($lead->refresh()->reminder_mode)->toBe(InterviewReminderMode::Agent);
});

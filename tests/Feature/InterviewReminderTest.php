<?php

use App\Actions\DeleteEngineerLead;
use App\Actions\SendInterviewReminder;
use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailType;
use App\Enums\EngineerLeadStatus;
use App\Enums\InterviewReminderRefusal;
use App\Enums\UserRole;
use App\Http\Controllers\Agent\EngineerLeadInterviewReminderController;
use App\Mail\InterviewReminderAgentMail;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\InterviewNote;
use App\Models\Invitation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\EngineerLeadMailFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\FakeSmtpServer;
use Tests\Support\InterviewReminders;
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

// 面談のリマインダーを、見込みの詳細から担当者へ手で送れ、結果が残る（ExecPlan 038 U1。access-control-and-roles.md「6.20」、open-questions.md「2.25」）。
// メールは Mail::fake()・array か、127.0.0.1 の偽の送信先だけへ渡す。テストの名前の先頭の [038 U1-n] は、受け入れ条件の [U1] の n 行目。
// 同時の操作・ロック・マイグレーションは InterviewReminderCommitTest

uses(RefreshDatabase::class);

beforeEach(function () {
    remindAt('2027-01-14 08:30:00');
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('smtp', url: 'https://tulpa.example.com');
    withHeaders(['Sec-Fetch-Site' => 'same-origin']);
    Mail::fake();
});

function remindAt(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/** 担当者でない、別のエージェントの鈴木でログインする */
function remindSuzuki(): User
{
    $agent = User::factory()->agent()->createOne(['name' => '鈴木']);
    actingAs($agent);

    return $agent;
}

/**
 * 詳細を開いて、送るボタンを押す
 *
 * @param  array<string, mixed>  $values  足す値
 * @return TestResponse<Response>
 */
function remindPress(EngineerLead $lead, array $values = []): TestResponse
{
    return post(InterviewReminders::url($lead), [...$values, ...(InterviewReminders::opened($lead) ?? throw new LogicException('ボタンが無い'))]);
}

/**
 * 届いたリマインダー（送った順）
 *
 * @return list<InterviewReminderAgentMail>
 */
function remindSent(): array
{
    $sent = [];
    foreach (Mail::sent(InterviewReminderAgentMail::class) as $mail) {
        $sent[] = $mail instanceof InterviewReminderAgentMail ? $mail : throw new LogicException('リマインダーでない');
    }

    return $sent;
}

/**
 * 届いたリマインダーの宛先（送った順）
 *
 * @return list<string>
 */
function remindRecipients(): array
{
    $recipients = [];
    foreach (remindSent() as $mail) {
        foreach ($mail->to as $to) {
            $recipients[] = is_array($to) && is_string($to['address'] ?? null) ? $to['address'] : throw new LogicException('宛先が読めない');
        }
    }

    return $recipients;
}

/** 画面にボタンが無く、理由が出ること */
function remindExpectNoButton(EngineerLead $lead, InterviewReminderRefusal $refusal): void
{
    expect(InterviewReminders::opened($lead))->toBeNull()
        ->and(InterviewReminders::section($lead))->toContain($refusal->message());
}

/**
 * 画面にボタンが無く理由が出て、直接送っても、送られず、記録も増えず、同じ理由が出ること
 */
function remindExpectRefused(EngineerLead $lead, InterviewReminderRefusal $refusal): void
{
    $count = EngineerLeadMail::query()->count();
    $sent = count(remindRecipients());

    remindExpectNoButton($lead, $refusal);
    post(InterviewReminders::url($lead), InterviewReminders::fresh($lead))->assertRedirect(route('agent.engineers.leads.show', $lead))
        ->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => $refusal->message()]);
    expect(remindRecipients())->toHaveCount($sent)
        ->and(EngineerLeadMail::query()->count())->toBe($count);
}

test('[038 U1-1] 担当者でないエージェントが送ると、担当者に1通だけ届き、詳細に、送り先・日時・どの面談か・「送った」・送った人が出る', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato(), ['id' => 12]);
    remindSuzuki();
    expect(InterviewReminders::section($lead))->toContain('担当者の佐藤へ、2027-01-14 10:00 の面談の予定があることを、メールで知らせます。')->toContain('記録なし');

    remindPress($lead)->assertRedirect(route('agent.engineers.leads.show', $lead))->assertSessionHasNoErrors();

    $mail = Mail::sent(InterviewReminderAgentMail::class)->sole();
    /** @var InterviewReminderAgentMail $mail */
    Mail::assertSentCount(1);
    expect($mail->to)->toBe([['name' => null, 'address' => 'sato@example.com']])
        ->and($mail->envelope()->subject)->toBe('本日、面談の予定があります')
        ->and($mail->render())->toBe(<<<'TEXT'
            本日、エンジニアとの面談の予定があります。

            日時: 2027-01-14 10:00

            面談の相手は、次のリンクから見られます。エージェントかオーナーのログインが要ります。

            https://tulpa.example.com/agent/engineer-leads/12

            ログインの後に別の画面が出たときは、もう一度このリンクを開いてください。

            TEXT);
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee('面談のリマインダーを送りました。');
    expect(RegistrationMails::cards($lead, '面談のリマインダー'))->toBe([
        ['送り先' => '担当者へ', 'どの面談か' => '2027-01-14 10:00 の面談', '日時' => '2027-01-14 08:30', '結果' => '送った', '送った人' => '鈴木'],
    ]);
});

test('[038 U1-2] 担当者へのメールの件名・本文・ヘッダーに、面談の相手のことと担当者の氏名が無く、Cc・Bcc・添付と、使わない語も無い', function (bool $isAssigned) {
    RegistrationMails::useRealMailer();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    Storage::fake(EngineerLeadFile::DISK);
    $lead = InterviewReminders::lead($isAssigned ? InterviewReminders::sato() : null, [
        'status' => EngineerLeadStatus::OnHold, 'interview_candidates' => '1/12 の午後か 1/14 の午前', 'skills' => 'PHP、Laravel', 'residence' => '東京都', 'profile_text' => '3月から参加できます',
    ]);
    InterviewNote::factory()->for($lead)->createOne(['content' => '落ち着いた話し方']);
    EngineerLeadFiles::attach($lead);
    remindSuzuki();

    remindPress($lead)->assertSessionHasNoErrors();

    $messages = RegistrationMails::messages();
    expect($messages)->toHaveCount(1);
    $all = RegistrationMails::everything($messages[0]);
    foreach ([
        '山田', '花子', 'hanako', '保留', '1/12', '候補', '落ち着いた', 'メモ', 'PHP', 'Laravel', '東京都', '3月から', '職務経歴書', 'スキルシート', 'ファイル', '添付',
        '佐藤', '鈴木', ...RegistrationMails::avoidedWords(),
    ] as $word) {
        expect($all)->not->toContain($word);
    }
    expect($all)->toContain('本日')->toContain('2027-01-14 10:00')
        ->and(array_map(fn ($address): string => $address->toString(), $messages[0]->getTo()))->toBe([$isAssigned ? 'sato@example.com' : 'leads@example.com'])
        ->and([...$messages[0]->getCc(), ...$messages[0]->getBcc(), ...$messages[0]->getReplyTo(), ...$messages[0]->getAttachments()])->toBe([])
        ->and($messages[0]->getHtmlBody())->toBeNull();
})->with(['担当者へ' => [true], '共有アドレスへ' => [false]]);

test('[038 U1-3] 前日の0:00から面談の時刻の前まで送れ、前日の文は「明日」になる', function (string $now, string $day) {
    remindAt($now);
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();

    remindPress($lead)->assertSessionHasNoErrors();

    $mail = Mail::sent(InterviewReminderAgentMail::class)->sole();
    /** @var InterviewReminderAgentMail $mail */
    expect($mail->envelope()->subject)->toBe("{$day}、面談の予定があります")
        ->and($mail->render())->toStartWith("{$day}、エンジニアとの面談の予定があります。")->toContain('日時: 2027-01-14 10:00');
})->with([
    '前日の最初' => ['2027-01-13 00:00:00', '明日'],
    '前日の最後' => ['2027-01-13 23:59:59', '明日'],
    '当日の最初' => ['2027-01-14 00:00:00', '本日'],
    '面談の1秒前' => ['2027-01-14 09:59:59', '本日'],
]);

test('[038 U1-3] 前々日までと、面談の時刻からは、ボタンが無く理由が出て、直接送っても送られない', function (string $now, InterviewReminderRefusal $refusal) {
    remindAt($now);
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();

    remindExpectRefused($lead, $refusal);
})->with([
    '前々日の最後' => ['2027-01-12 23:59:59', InterviewReminderRefusal::TooEarly],
    '面談の時刻' => ['2027-01-14 10:00:00', InterviewReminderRefusal::Started],
    '翌日' => ['2027-01-15 08:00:00', InterviewReminderRefusal::Started],
]);

test('[038 U1-3] 面談の前に開いた画面から、面談の時刻に押しても送られない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    remindAt('2027-01-14 09:59:59');
    $opened = InterviewReminders::opened($lead) ?? [];
    remindAt('2027-01-14 10:00:00');

    post(InterviewReminders::url($lead), $opened)->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => InterviewReminderRefusal::Started->message()]);
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(0);
});

test('[038 U1-4] 担当者がオーナーなら、オーナーに届く', function () {
    $lead = InterviewReminders::lead(User::factory()->owner()->createOne(['name' => '高橋', 'email' => 'takahashi@example.com']));
    remindSuzuki();

    remindPress($lead)->assertSessionHasNoErrors();

    expect(remindRecipients())->toBe(['takahashi@example.com']);
});

test('[038 U1-4] 担当者が未定・無効・担当者にできないロールなら、その人でなく共有アドレスに届き、押す前の画面とメールに理由が出る', function (Closure $assignee, string $because) {
    /** @var User|null $user */
    $user = $assignee();
    $lead = InterviewReminders::lead($user);
    remindSuzuki();
    $section = InterviewReminders::section($lead);
    expect($section)->toContain("{$because}、共有アドレスへ、2027-01-14 10:00 の面談の予定があることを、メールで知らせます。");

    remindPress($lead)->assertSessionHasNoErrors();

    expect(remindRecipients())->toBe(['leads@example.com']);
    $mail = Mail::sent(InterviewReminderAgentMail::class)->sole();
    /** @var InterviewReminderAgentMail $mail */
    expect($mail->render())->toEndWith("\n\n{$because}、このメールは共有アドレスへ送りました。\n")
        ->and(RegistrationMails::cards($lead, '面談のリマインダー')[0]['送り先'])->toBe('担当者へ');
})->with([
    '未定' => [fn () => null, '担当者が未定なので'],
    '無効' => [fn () => User::factory()->deactivatedAgent()->createOne(['name' => '佐藤', 'email' => 'sato@example.com']), '担当者が無効になっているので'],
    'エンジニアになった' => [fn () => User::factory()->engineer()->createOne(['email' => 'sato@example.com']), '担当者がエージェントでもオーナーでもなくなっているので'],
    'クライアント担当者になった' => [fn () => User::factory()->clientContact()->createOne(['email' => 'sato@example.com']), '担当者がエージェントでもオーナーでもなくなっているので'],
]);

test('[038 U1-4] 無効の担当者を有効に戻すと、担当者に届く', function () {
    $sato = InterviewReminders::sato();
    $sato->forceFill(['is_active' => false])->save();
    $lead = InterviewReminders::lead($sato);
    remindSuzuki();
    expect(InterviewReminders::section($lead))->toContain('共有アドレスへ');

    $sato->forceFill(['is_active' => true])->save();
    remindPress($lead)->assertSessionHasNoErrors();

    expect(remindRecipients())->toBe(['sato@example.com']);
});

test('[038 U1-5] 担当者に送れず、共有アドレスも空か形が違うと、知らせる相手が居ないことと直し方が出て、直接送っても送られない', function (?string $address, string $problem) {
    RegistrationForm::config(['notification_address' => $address]);
    $lead = InterviewReminders::lead();
    remindSuzuki();

    remindExpectRefused($lead, InterviewReminderRefusal::RecipientMissing);
    expect(InterviewReminders::section($lead))->toContain($problem);

    // 担当者が居れば、共有アドレスが無くても送れる
    $lead->forceFill(['assigned_agent_id' => InterviewReminders::sato()->id])->save();
    remindPress($lead)->assertSessionHasNoErrors();
    expect(remindRecipients())->toBe(['sato@example.com']);
})->with([
    '無い' => [null, '共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）がありません。'],
    '空白だけ' => ['  ', '共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）がありません。'],
    '形が違う' => ['leads', '共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）の形が違います。'],
    '2つ並べた' => ['leads@example.com,takahashi@example.com', '共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）の形が違います。'],
]);

test('[038 U1-5] 送れない設定では、設定が足りないことが出て、直接送っても送られない。前に開いた画面から押しても同じ', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];
    MailConfig::use('log', url: 'https://tulpa.example.com');

    remindExpectRefused($lead, InterviewReminderRefusal::MailUnsendable);
    expect(InterviewReminders::section($lead))->toContain('メーラー log は、メールを外へ送りません');
    post(InterviewReminders::url($lead), $opened)->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => InterviewReminderRefusal::MailUnsendable->message()]);
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(0);
});

test('[038 U1-6] 確定日時が空・見送り・正式登録済みなら、ボタンが無く理由が出て、直接送っても送られない', function (Closure $change, InterviewReminderRefusal $refusal) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];
    $change($lead);

    remindExpectRefused($lead, $refusal);
    // 変わる前に開いた画面からでも同じ
    post(InterviewReminders::url($lead), $opened)->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => $refusal->message()]);
    Mail::assertNothingSent();
})->with([
    '確定日時が空' => [fn (EngineerLead $lead) => $lead->forceFill(['interview_scheduled_at' => null])->save(), InterviewReminderRefusal::NotScheduled],
    '見送り' => [fn (EngineerLead $lead) => $lead->forceFill(['status' => EngineerLeadStatus::NotPursued])->save(), InterviewReminderRefusal::NotPursued],
    '正式登録済み' => [fn (EngineerLead $lead) => Engineer::factory()->for($lead)->createOne(), InterviewReminderRefusal::Registered],
]);

test('[038 U1-6] 保留と招待中の人は送れる', function (Closure $change) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $change($lead);
    remindSuzuki();

    remindPress($lead)->assertSessionHasNoErrors();
    expect(remindRecipients())->toBe(['sato@example.com']);
})->with([
    '保留' => [fn (EngineerLead $lead) => $lead->forceFill(['status' => EngineerLeadStatus::OnHold])->save()],
    '招待中' => [fn (EngineerLead $lead) => Invitation::factory()->createOne(['engineer_lead_id' => $lead->id])],
]);

test('[038 U1-6] 消した見込みへは 404 で、送られない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();

    post(InterviewReminders::url($lead), $opened)->assertNotFound();
    Mail::assertNothingSent();
});

test('[038 U1-7] 「送った」後は、同じ日時には送れず、日時が変わるとまた送れる。別の日時の分を送ってから戻してもまた送れ、送らずに戻すと送れない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $move = fn (string $time) => $lead->forceFill(['interview_scheduled_at' => "2027-01-14 {$time}:00"])->save();
    remindPress($lead)->assertSessionHasNoErrors();
    remindExpectRefused($lead, InterviewReminderRefusal::AlreadySent);

    // 送らずに戻す
    $move('11:00');
    expect(InterviewReminders::opened($lead))->not->toBeNull();
    $move('10:00');
    remindExpectRefused($lead, InterviewReminderRefusal::AlreadySent);

    // 11:00 の分を送ってから戻す。どの記録も同じ秒に並ぶ
    $move('11:00');
    remindPress($lead)->assertSessionHasNoErrors();
    remindExpectRefused($lead, InterviewReminderRefusal::AlreadySent);
    $move('10:00');
    remindPress($lead)->assertSessionHasNoErrors();
    remindExpectRefused($lead, InterviewReminderRefusal::AlreadySent);

    $texts = array_map(fn (InterviewReminderAgentMail $mail): string => (string) preg_replace('/.*日時: (\S+ \S+)\n.*/s', '$1', $mail->render()), remindSent());
    expect($texts)->toBe(['2027-01-14 10:00', '2027-01-14 11:00', '2027-01-14 10:00'])
        ->and(array_column(RegistrationMails::cards($lead, '面談のリマインダー'), 'どの面談か'))->toBe(['2027-01-14 10:00 の面談', '2027-01-14 11:00 の面談', '2027-01-14 10:00 の面談']);
});

test('[038 U1-7] 別の日時の分が「送れたか分からない」なら、戻した日時でもう一度送れる。「送れなかった」「送らなかった」なら送れない', function (Closure $other, bool $isSendable) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $factory = EngineerLeadMail::factory()->for($lead);
    $factory->agentReminder('2027-01-14 10:00:00')->createOne(['recorded_at' => '2027-01-14 08:00:00']);
    /** @var EngineerLeadMailFactory $changed */
    $changed = $other($factory->agentReminder('2027-01-14 11:00:00'));
    $changed->createOne(['recorded_at' => '2027-01-14 08:00:00']);
    remindSuzuki();

    expect(InterviewReminders::opened($lead) !== null)->toBe($isSendable);
})->with([
    '送った' => [fn (EngineerLeadMailFactory $factory) => $factory, true],
    '送れたか分からない' => [fn (EngineerLeadMailFactory $factory) => $factory->pending(), true],
    '送れなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->failed(), false],
    '送らなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->skipped(), false],
]);

test('[038 U1-7] 「送れなかった」「送らなかった」「送れたか分からない」の後は、もう一度送れる', function (Closure $previous) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    /** @var EngineerLeadMailFactory $factory */
    $factory = $previous(EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00'));
    $factory->createOne(['recorded_at' => '2027-01-14 08:19:59']);
    remindSuzuki();

    remindPress($lead)->assertSessionHasNoErrors();

    expect(remindRecipients())->toBe(['sato@example.com'])
        ->and(RegistrationMails::results(InterviewReminders::TYPE)[1])->toBe(['sent', null]);
})->with([
    '送れなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->failed()],
    '送らなかった' => [fn (EngineerLeadMailFactory $factory) => $factory->skipped(EngineerLeadMailReason::RecipientMissing)],
    '送れたか分からない' => [fn (EngineerLeadMailFactory $factory) => $factory->pending()],
]);

test('[038 U1-7] 「送信前」から10分ちょうどまでは送れず、1秒過ぎると、送れたか分からないことが出て送れる', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->pending()->createOne(['recorded_at' => '2027-01-14 08:20:00']);
    remindSuzuki();

    remindExpectRefused($lead, InterviewReminderRefusal::Sending);

    remindAt('2027-01-14 08:30:01');
    expect(RegistrationMails::cards($lead, '面談のリマインダー')[0]['結果'])->toBe('送れたか分からない（10分たっても結果が付いていません）');
    remindPress($lead)->assertSessionHasNoErrors();
    expect(remindRecipients())->toBe(['sato@example.com']);
});

test('[038 U1-8] 画面を開いた後に、判定に使う値が変わっていたら、送られず、今の値が出る。開き直すと送れる', function (Closure $change, string $shown, string $recipient) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];
    $change($lead);
    $count = EngineerLeadMail::query()->count();

    post(InterviewReminders::url($lead), $opened)->assertRedirect(route('agent.engineers.leads.show', $lead));

    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee(SendInterviewReminder::CHANGED)->assertSee($shown);
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe($count);
    remindPress($lead)->assertSessionHasNoErrors();
    expect(remindRecipients())->toBe([$recipient]);
})->with([
    '日時' => [fn (EngineerLead $lead) => $lead->forceFill(['interview_scheduled_at' => '2027-01-14 11:00:00'])->save(), '2027-01-14 11:00 の面談の予定', 'sato@example.com'],
    '担当者' => [fn (EngineerLead $lead) => $lead->forceFill(['assigned_agent_id' => User::factory()->agent()->createOne(['name' => '田中', 'email' => 'tanaka@example.com'])->id])->save(), '担当者の田中へ', 'tanaka@example.com'],
    '担当者を外した' => [fn (EngineerLead $lead) => $lead->forceFill(['assigned_agent_id' => null])->save(), '担当者が未定なので、共有アドレスへ', 'leads@example.com'],
    '担当者の無効化' => [fn (EngineerLead $lead) => User::query()->whereKey($lead->assigned_agent_id)->update(['is_active' => false]), '担当者が無効になっているので、共有アドレスへ', 'leads@example.com'],
    '担当者のメールアドレス' => [fn (EngineerLead $lead) => User::query()->whereKey($lead->assigned_agent_id)->update(['email' => 'sato-new@example.com']), '担当者の佐藤へ', 'sato-new@example.com'],
    '状態' => [fn (EngineerLead $lead) => $lead->forceFill(['status' => EngineerLeadStatus::OnHold])->save(), '保留', 'sato@example.com'],
    '別の人が送って送れなかった' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->failed()->createOne(), '送れなかった（送信サーバーへ渡せませんでした）', 'sato@example.com'],
]);

test('[038 U1-8] 同じ画面から2回送っても、別の人が前に開いた画面から送っても、届くのは1通で、送ってあることが出る', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $tanaka = User::factory()->agent()->createOne(['name' => '田中']);
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];
    post(InterviewReminders::url($lead), $opened)->assertSessionHasNoErrors();

    foreach ([null, $tanaka] as $user) {
        if ($user !== null) {
            actingAs($user);
        }
        post(InterviewReminders::url($lead), $opened)->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => InterviewReminderRefusal::AlreadySent->message()]);
    }
    expect(remindRecipients())->toBe(['sato@example.com'])
        ->and(RegistrationMails::cards($lead, '面談のリマインダー'))->toHaveCount(1);
});

test('[038 U1-8] 画面を開いたときの内容の欄が無いか、形が違えば送らない', function (mixed $value) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();

    post(InterviewReminders::url($lead), [EngineerLeadInterviewReminderController::OPENED_FIELD => $value])
        ->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => SendInterviewReminder::CHANGED]);
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(0);
})->with(['無い' => [null], '空' => [''], '別の文字' => ['abc'], '配列' => [['abc']]]);

test('[038 U1-9] 本番以外で MAIL_MAILER=smtp のとき、手で送ろうとしても、送信先に接続が来ない', function (string $environment) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];
    RegistrationMails::useRealMailer();
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', environment: $environment, url: 'https://tulpa.example.com', port: $server->port);

    remindExpectNoButton($lead, InterviewReminderRefusal::MailUnsendable);
    post(InterviewReminders::url($lead), $opened)->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => InterviewReminderRefusal::MailUnsendable->message()]);

    expect($server->received())->toBe('')
        ->and(EngineerLeadMail::query()->count())->toBe(0);
})->with(['local', 'staging', 'testing']);

test('[038 U1-10] 宛先・文・種類・日時・別の見込みの id を足して送っても使われない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $other = InterviewReminders::lead(User::factory()->agent()->createOne(['email' => 'tanaka@example.com']));
    $suzuki = remindSuzuki();

    remindPress($lead, [
        'to' => 'evil@example.com', 'email' => 'evil@example.com', 'cc' => 'evil@example.com', 'address' => 'evil@example.com', 'subject' => '宣伝', 'body' => '宣伝', 'text' => '宣伝',
        'type' => 'registration_notice', 'engineer_lead_id' => (string) $other->id, 'engineerLead' => (string) $other->id, 'lead' => (string) $other->id, 'sent_by_user_id' => '1',
        'recorded_at' => '2020-01-01', 'interview_scheduled_at' => '2020-01-01 09:00', 'assigned_agent_id' => '1', 'result' => 'failed',
    ])->assertRedirect(route('agent.engineers.leads.show', $lead))->assertSessionHasNoErrors();

    Mail::assertSentCount(1);
    $mail = Mail::sent(InterviewReminderAgentMail::class)->sole();
    /** @var InterviewReminderAgentMail $mail */
    expect([$mail->to, $mail->cc, $mail->bcc, $mail->replyTo])->toBe([[['name' => null, 'address' => 'sato@example.com']], [], [], []])
        ->and($mail->envelope()->subject.$mail->render())->not->toContain('宣伝')
        ->and($mail->render())->not->toContain('2020-01-01')
        ->and($mail->render())->toContain("https://tulpa.example.com/agent/engineer-leads/{$lead->id}\n")
        ->and($other->mails()->count())->toBe(0);
    $record = $lead->mails()->sole();
    expect([$record->type, $record->sent_by_user_id, $record->result->value, $record->recorded_at->format('Y-m-d H:i:s'), $record->interview_scheduled_at?->format('Y-m-d H:i:s')])
        ->toBe([EngineerLeadMailType::InterviewReminderAgent, $suzuki->id, 'sent', '2027-01-14 08:30:00', '2027-01-14 10:00:00']);
});

test('[038 U1-10] 別の見込みの画面の値を送っても、送らない。日時・担当者・状態・送り方がどれも同じ見込みでも同じ', function (string $scheduledAt) {
    $sato = InterviewReminders::sato();
    $lead = InterviewReminders::lead($sato);
    $other = InterviewReminders::lead($sato, ['interview_scheduled_at' => $scheduledAt]);
    remindSuzuki();

    post(InterviewReminders::url($lead), InterviewReminders::opened($other) ?? throw new LogicException('ボタンが無い'))->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => SendInterviewReminder::CHANGED]);
    Mail::assertNothingSent();
})->with(['日時が違う' => ['2027-01-14 11:00:00'], 'どれも同じ' => ['2027-01-14 10:00:00']]);

test('[038 U1-10] 要求の Host が違っても、メールのリンクは APP_URL で始まる', function (string $mailer, string $environment) {
    MailConfig::use($mailer, environment: $environment, url: 'https://tulpa.example.com');
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];

    post('http://evil.example'.route('agent.engineers.leads.interview-reminder.store', $lead, absolute: false), $opened)->assertSessionHasNoErrors();

    $mail = Mail::sent(InterviewReminderAgentMail::class)->sole();
    /** @var InterviewReminderAgentMail $mail */
    preg_match_all('#https?://\S+#', $mail->render(), $found);
    expect($found[0])->toBe(["https://tulpa.example.com/agent/engineer-leads/{$lead->id}"]);
})->with(['本番' => ['smtp', 'production'], '本番以外' => ['array', 'testing']]);

test('[038 U1-11][038 U1-13] 送れなくても 500 にならず、「送れなかった」と理由の種類が詳細に出て、見込みと面談メモの行は変わらない。ログに宛先・氏名・面談の日時・応答の文は無い', function (string $mode, string $reason, string $label) {
    $lead = InterviewReminders::lead(InterviewReminders::sato(), ['status' => EngineerLeadStatus::FollowUp]);
    InterviewNote::factory()->for($lead)->createOne(['content' => '落ち着いた話し方']);
    $rows = fn (): string => DB::table('engineer_leads')->get()->toJson().DB::table('interview_notes')->get()->toJson();
    $before = $rows();
    remindSuzuki();
    RegistrationMails::useRealMailer();
    $server = match ($mode) {
        'closed' => null,
        'plain' => FakeSmtpServer::start('accept', 'none'),
        'reject' => FakeSmtpServer::start('reject'),
        default => FakeSmtpServer::start('silent'),
    };
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server === null ? FakeSmtpServer::closedPort() : $server->port);
    // 応答しない送信先を、短く諦める
    config(['mail.mailers.smtp.timeout' => 2]);

    [$response, $log] = TraceLog::capture(fn (): TestResponse => remindPress($lead));

    $response->assertRedirect(route('agent.engineers.leads.show', $lead));
    get(route('agent.engineers.leads.show', $lead))->assertOk()->assertSee("面談のリマインダーを送れませんでした。結果: 送れなかった（{$label}）");
    $record = $lead->mails()->sole();
    expect(RegistrationMails::cards($lead, '面談のリマインダー')[0]['結果'])->toBe("送れなかった（{$label}）")
        ->and(RegistrationMails::results(InterviewReminders::TYPE))->toBe([['failed', $reason]])
        ->and($rows())->toBe($before)
        ->and(trim($log))->toEndWith('面談のリマインダーを送れなかった {"engineer_lead_id":'.$lead->id.',"engineer_lead_mail_id":'.$record->id.',"type":"interview_reminder_agent","reason":"'.$reason.'"}')
        ->and(substr_count(trim($log), "\n"))->toBe(0);
    // ログの行の先頭には、今の日時が付く。面談の時刻は 10:00 なので、時刻まで含めて探す
    foreach (['sato', 'example.com', '山田', '花子', '佐藤', '鈴木', '10:00', '550 5.1.1', 'unknown', '127.0.0.1', 'himitsu'] as $secret) {
        expect(strtolower($log))->not->toContain($secret);
    }
})->with([
    'つながらない' => ['closed', 'undelivered', '送信サーバーへ渡せませんでした'],
    '宛先を断る' => ['reject', 'refused', '送信サーバーが断りました'],
    '応答しない' => ['silent', 'undelivered', '送信サーバーへ渡せませんでした'],
    '暗号化を始められない' => ['plain', 'unencrypted', '送信サーバーと、暗号化した通信を始められませんでした'],
]);

test('[038 U1-11][038 U1-13] 送った後に結果を書けなくても 500 にせず、送れたか分からないことが出て、ログには種類だけが残る', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];
    DB::beforeExecuting(function (string $sql): void {
        if (str_starts_with($sql, 'update `engineer_lead_mails`')) {
            throw new RuntimeException('書けない sato@example.com 山田 花子');
        }
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => post(InterviewReminders::url($lead), $opened));

    $response->assertSessionHasErrors([EngineerLeadInterviewReminderController::ERROR => '面談のリマインダーを送れたか分かりません。結果を記録できませんでした。']);
    expect(remindRecipients())->toBe(['sato@example.com'])
        ->and($log)->toContain('面談のリマインダーの処理に失敗した {"engineer_lead_id":')->toContain('"exception_type":"RuntimeException"')
        ->and($log)->not->toContain('sato')
        ->and($log)->not->toContain('山田')
        ->and($log)->not->toContain('10:00');
    remindExpectNoButton($lead, InterviewReminderRefusal::Sending);
});

test('[038 U1-12] 送っている間に見込みが消されたら、送った人には見込みがもう無いことが出て、記録は作り直されない', function (bool $isAccepted) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $suzuki = remindSuzuki();
    RegistrationMails::useRealMailer();
    $server = FakeSmtpServer::start($isAccepted ? 'accept' : 'reject');
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);
    Event::listen(MessageSending::class, fn () => app(DeleteEngineerLead::class)->handle($suzuki, $lead));

    remindPress($lead)->assertRedirect(route('agent.engineers.index'));

    get(route('agent.engineers.index'))->assertOk()->assertSee('面談のリマインダーを送っている間に、この見込みエンジニアは消されました。');
    expect(EngineerLeadMail::query()->count())->toBe(0)
        ->and($server->received())->toContain('RCPT TO:<sato@example.com>');
})->with(['送れた' => [true], '送れなかった' => [false]]);

test('[038 U1-14] 「登録のメール」には登録の2種類だけ、「面談のリマインダー」にはリマインダーだけが、新しい順に出る', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $factory = EngineerLeadMail::factory()->for($lead);
    $factory->createOne(['recorded_at' => '2027-01-05 10:00:00']);
    $factory->agentReminder('2027-01-14 10:00:00')->failed(EngineerLeadMailReason::Refused)->createOne(['recorded_at' => '2027-01-13 09:00:00']);
    $factory->acknowledgement()->createOne(['recorded_at' => '2027-01-05 10:00:00']);
    $factory->agentReminder('2027-01-14 10:00:00')->createOne(['recorded_at' => '2027-01-14 08:00:00']);
    $factory->agentReminder('2027-01-14 10:00:00')->skipped(EngineerLeadMailReason::RecipientMissing)->createOne(['recorded_at' => '2027-01-13 08:00:00']);
    remindSuzuki();

    expect(RegistrationMails::shown($lead))->toBe(['受付完了メール' => '送った', '新規登録の通知' => '送った'])
        ->and(array_column(RegistrationMails::cards($lead, '面談のリマインダー'), '結果'))
        ->toBe(['送った', '送れなかった（送信サーバーが断りました）', '送らなかった（知らせる相手が居ません（担当者にも共有アドレスにも送れません））']);
});

test('[038 U1-14] リマインダーが失敗しても、ダッシュボードの通知と受付のメールの表示は変わらない', function (Closure $registration) {
    // 面談は明日。今日なら「今日の面談」に結果が出る（TodayInterviewsTest）
    $lead = InterviewReminders::lead(InterviewReminders::sato(), ['interview_scheduled_at' => '2027-01-15 10:00:00']);
    $registration(EngineerLeadMail::factory()->for($lead));
    remindSuzuki();
    $main = fn (): string => (string) preg_replace('#^.*<main|</main>.*$#s', '', (string) get('/agent')->assertOk()->getContent());
    $before = $main();

    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-15 10:00:00')->failed()->createOne();
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-15 10:00:00')->pending()->createOne(['recorded_at' => '2027-01-14 08:00:00']);

    expect($main())->toBe($before);
})->with([
    '通知も受付も送れた' => [fn (EngineerLeadMailFactory $factory) => [$factory->createOne(), $factory->acknowledgement()->createOne()]],
    '通知も受付も送れなかった' => [fn (EngineerLeadMailFactory $factory) => [$factory->failed()->createOne(), $factory->acknowledgement()->failed()->createOne()]],
]);

test('[038 U1-14] 見込みを消すと、リマインダーの記録も消え、ほかの見込みの記録は残る。消す前の画面に、そのことが出る', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->createOne();
    $kept = EngineerLeadMail::factory()->for(InterviewReminders::lead())->agentReminder('2027-01-14 10:00:00')->createOne();
    remindSuzuki();

    get(route('agent.engineers.leads.deletion.show', $lead))->assertOk()->assertSee('登録のメールと面談のリマインダーの記録を消します。');
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();

    expect(EngineerLeadMail::query()->pluck('id')->all())->toBe([$kept->id]);
});

test('[038 U1-15] 送れるのは、エージェントとオーナーだけ。エンジニア（正式登録した本人も）とクライアント担当者は 403、未ログインは /login へ送る', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $opened = InterviewReminders::fresh($lead);
    $registered = InterviewReminders::lead();
    $self = Engineer::factory()->for($registered)->for(User::factory()->engineerRoleOnly())->createOne()->user ?? throw new LogicException('本人が居ない');

    post(InterviewReminders::url($lead), $opened)->assertRedirect(route('login'));
    get(route('agent.engineers.leads.show', $lead))->assertRedirect(route('login'));
    foreach ([[$self, $registered], [User::factory()->engineer()->createOne(), $lead], [User::factory()->clientContact()->createOne(), $lead]] as [$user, $target]) {
        actingAs($user);
        post(InterviewReminders::url($target), $opened)->assertForbidden();
        get(route('agent.engineers.leads.show', $target))->assertForbidden();
    }
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(0);

    foreach ([UserRole::Agent, UserRole::Owner] as $index => $role) {
        $target = InterviewReminders::lead();
        actingAs($role === UserRole::Agent ? User::factory()->agent()->createOne() : User::factory()->owner()->createOne());
        remindPress($target)->assertSessionHasNoErrors();
        Mail::assertSentCount($index + 1);
    }
});

test('[038 U1-15] ルートのロールの制限だけに頼らず、見込みの update の判定を通す。断られたら送らない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindSuzuki();
    $opened = InterviewReminders::opened($lead) ?? [];
    Gate::before(fn (User $user, string $ability): ?bool => $ability === 'update' ? false : null);

    post(InterviewReminders::url($lead), $opened)->assertForbidden();
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(0);
});

test('送った人が無効になると、氏名にそのことが添えられる。<b> を含む氏名は、文字として出る', function () {
    $lead = InterviewReminders::lead(User::factory()->agent()->createOne(['name' => '<b>佐藤</b>']));
    $suzuki = remindSuzuki();
    expect(InterviewReminders::section($lead))->toContain('&lt;b&gt;佐藤')
        ->and(InterviewReminders::section($lead))->not->toContain('<b>');
    remindPress($lead);
    $suzuki->forceFill(['name' => '<b>鈴木</b>', 'is_active' => false])->save();
    actingAs(User::factory()->owner()->createOne());

    expect(RegistrationMails::cards($lead, '面談のリマインダー')[0]['送った人'])->toBe('<b>鈴木</b>（無効）')
        ->and(InterviewReminders::section($lead))->not->toContain('<b>');
});

test('面談の日時は、記録の配列と JSON に出ない', function () {
    $mail = EngineerLeadMail::factory()->agentReminder('2027-01-14 10:00:00')->createOne()->refresh();

    expect($mail->interview_scheduled_at?->format('Y-m-d H:i'))->toBe('2027-01-14 10:00')
        ->and($mail->toArray())->not->toHaveKey('interview_scheduled_at');
});

test('詳細の問い合わせの数は、リマインダーを送った回数と人数が増えても変わらない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $suzuki = remindSuzuki();
    $send = fn (User $by) => EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->failed()->createOne(['sent_by_user_id' => $by->id]);
    $send($suzuki);
    $count = 0;
    DB::listen(function (QueryExecuted $query) use (&$count): void {
        $count++;
    });
    $counts = [];
    foreach ([0, 10] as $added) {
        for ($i = 0; $i < $added; $i++) {
            $send(User::factory()->agent()->createOne());
        }
        $count = 0;
        get(route('agent.engineers.leads.show', $lead))->assertOk();
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
});

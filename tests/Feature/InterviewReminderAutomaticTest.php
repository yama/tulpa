<?php

use App\Console\Commands\SendInterviewRemindersCommand;
use App\Enums\EngineerLeadStatus;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\FakeSmtpServer;
use Tests\Support\InterviewReminders;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\TraceLog;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;

// 面談の当日に、担当者へ自動で届く（ExecPlan 038 U2。access-control-and-roles.md「6.20」、open-questions.md「2.25」）。テストの名前の先頭の
// [038 U2-n] は、受け入れ条件の [U2] の n 行目。メールは array のメーラーか、127.0.0.1 の偽の送信先だけへ渡す。同時の実行は InterviewReminderAutomaticCommitTest

uses(RefreshDatabase::class);

beforeEach(function () {
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    withHeaders(['Sec-Fetch-Site' => 'same-origin']);
    // 動いている開発環境を止めないよう、メンテナンス中の印をファイルでなくメモリに置く（ErrorScreenTest と同じ）
    config(['app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'array']);
    remindAutoAt('01-14 08:00');
});

/** 2027年の月日と時刻にする */
function remindAutoAt(string $time): void
{
    travelTo(CarbonImmutable::parse("2027-{$time}", 'Asia/Tokyo'));
}

/**
 * コマンドを動かし、終了コードと端末の出力を返す
 *
 * @return array{int, string}
 */
function remindAutoRun(?string $time = null): array
{
    if ($time !== null) {
        remindAutoAt($time);
    }

    return [Artisan::call('tulpa:send-interview-reminders'), Artisan::output()];
}

/** 端末に出る件数の行 */
function remindAutoCounts(int $sent = 0, int $failed = 0, int $skipped = 0): string
{
    return "面談のリマインダー: 送った {$sent}件、送れなかった {$failed}件、送らなかった {$skipped}件\n";
}

/**
 * 届いたリマインダーの、宛先と面談の日時（送った順）
 *
 * @return list<string>
 */
function remindAutoSent(): array
{
    return array_map(fn ($message): string => $message->getTo()[0]->getAddress().' '.preg_replace('/.*日時: (\S+ \S+)\n.*/s', '$1', (string) $message->getTextBody()), RegistrationMails::messages());
}

/**
 * リマインダーの記録の、面談の時刻・結果・理由・手で送ったか（作った順）
 *
 * @return list<string>
 */
function remindAutoRecords(): array
{
    return array_values(EngineerLeadMail::query()->where('type', InterviewReminders::TYPE)->orderBy('id')->get()
        ->map(fn (EngineerLeadMail $mail): string => implode(' ', array_filter([$mail->interview_scheduled_at?->format('m-d H:i'), $mail->result->value, $mail->reason?->value, $mail->sent_by_user_id === null ? '自動' : '手'])))->all());
}

function remindAutoMove(EngineerLead $lead, ?string $time): void
{
    EngineerLead::query()->whereKey($lead->id)->update(['interview_scheduled_at' => $time === null ? null : "2027-{$time}:00"]);
}

/** 送信サーバーが断る（指定した宛先だけ。渡さなければ全部） */
function remindAutoRefuse(?string $address = null): void
{
    Event::listen(MessageSending::class, function (MessageSending $event) use ($address): void {
        if ($address === null || $event->message->getTo()[0]->getAddress() === $address) {
            throw new TransportException('断る');
        }
    });
}

/** 詳細を開いて手で送る */
function remindAutoByHand(EngineerLead $lead): void
{
    actingAs(User::factory()->agent()->createOne(['name' => '鈴木']));
    post(InterviewReminders::url($lead), InterviewReminders::opened($lead) ?? throw new LogicException('ボタンが無い'))->assertRedirect(route('agent.engineers.leads.show', $lead));
}

/** 詳細に、手で送るボタンがあるか */
function remindAutoHasButton(EngineerLead $lead): bool
{
    actingAs(User::factory()->agent()->createOne());

    return InterviewReminders::opened($lead) !== null;
}

/**
 * 担当者の違う3人（9:30・10:00・11:00）。2人目の担当者は tanaka@example.com
 *
 * @return list<EngineerLead>
 */
function remindAutoThree(): array
{
    return [
        InterviewReminders::lead(InterviewReminders::sato(), ['interview_scheduled_at' => '2027-01-14 09:30:00']),
        InterviewReminders::lead(User::factory()->agent()->createOne(['name' => '田中', 'email' => 'tanaka@example.com'])),
        InterviewReminders::lead(User::factory()->owner()->createOne(['name' => '高橋', 'email' => 'takahashi@example.com']), ['interview_scheduled_at' => '2027-01-14 11:00:00']),
    ];
}

/** 番号の回目の、見込みの行のロックの直前に、1回だけ割り込む */
function remindAutoBeforeLock(int $turn, Closure $interrupt): void
{
    $locks = 0;
    DB::beforeExecuting(function (string $sql) use (&$locks, $turn, $interrupt): void {
        if (str_contains($sql, '`engineer_leads`') && str_ends_with($sql, 'for update') && ++$locks === $turn) {
            $interrupt();
        }
    });
}

test('[038 U2-1] 当日の8時の実行で担当者に1通届き、詳細に「自動」と「送った」が出る。続けて実行しても増えない。端末に出るのは件数だけ', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());

    expect(remindAutoRun('01-14 08:00'))->toBe([0, remindAutoCounts(sent: 1)])
        ->and(remindAutoSent())->toBe(['sato@example.com 2027-01-14 10:00'])
        ->and(RegistrationMails::messages()[0]->getSubject())->toBe('本日、面談の予定があります')
        ->and(RegistrationMails::messages()[0]->getTextBody())->toContain("https://tulpa.example.com/agent/engineer-leads/{$lead->id}\n");
    foreach (['01-14 08:15', '01-14 08:30'] as $time) {
        expect(remindAutoRun($time))->toBe([0, remindAutoCounts()]);
    }

    expect(remindAutoSent())->toHaveCount(1);
    actingAs(User::factory()->agent()->createOne());
    expect(RegistrationMails::cards($lead, '面談のリマインダー'))->toBe([
        ['送り先' => '担当者へ', 'どの面談か' => '2027-01-14 10:00 の面談', '日時' => '2027-01-14 08:00', '結果' => '送った', '送った人' => '自動'],
    ]);
});

test('[038 U2-2] 当日の8時から面談の時刻の前までの、最初の実行だけで送る', function (string $now, string $interview, bool $isSent) {
    InterviewReminders::lead(InterviewReminders::sato(), ['interview_scheduled_at' => "2027-{$interview}:00"]);

    expect(remindAutoRun($now))->toBe([0, remindAutoCounts(sent: $isSent ? 1 : 0)])
        ->and(remindAutoSent())->toBe($isSent ? ["sato@example.com 2027-{$interview}"] : [])
        ->and(remindAutoRecords())->toBe($isSent ? ["{$interview} sent 自動"] : []);
})->with([
    '7:59' => ['01-14 07:59:59', '01-14 10:00', false],
    '8:00' => ['01-14 08:00:00', '01-14 10:00', true],
    '前日の8:00' => ['01-13 08:00', '01-14 10:00', false],
    '前日の最後' => ['01-13 23:59:59', '01-14 10:00', false],
    '止まっていて、最初の実行が 9:45' => ['01-14 09:45', '01-14 10:00', true],
    '面談の1秒前' => ['01-14 09:59:59', '01-14 10:00', true],
    '面談の時刻' => ['01-14 10:00:00', '01-14 10:00', false],
    '翌日' => ['01-15 08:00', '01-14 10:00', false],
    '面談が 8:00' => ['01-14 08:00', '01-14 08:00', false],
    '面談が 7:30 で、前の実行' => ['01-14 07:15', '01-14 07:30', false],
    '面談が 7:30 で、後の実行' => ['01-14 08:00', '01-14 07:30', false],
    '面談が 8:01' => ['01-14 08:00', '01-14 08:01', true],
    '面談が 23:59' => ['01-14 08:00', '01-14 23:59', true],
    '面談が翌日の 0:00' => ['01-14 08:00', '01-15 00:00', false],
]);

test('[038 U2-3] 前日に手で送って「送った」か送れたか分からない記録があれば、当日は自動で送らない', function (bool $isUnknown) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindAutoAt('01-13 17:00');
    if ($isUnknown) {
        EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->pending()->createOne(['sent_by_user_id' => User::factory()->agent()->createOne()->id]);
    } else {
        remindAutoByHand($lead);
    }
    $before = remindAutoRecords();
    $sent = remindAutoSent();

    expect(remindAutoRun('01-14 08:00'))->toBe([0, remindAutoCounts()])
        ->and(remindAutoRecords())->toBe($before)->toHaveCount(1)
        ->and(remindAutoSent())->toBe($sent);
})->with(['送った' => [false], '送れたか分からない' => [true]]);

test('[038 U2-4] 前日に手で送れなかった分は数えず、当日に自動で1回送る。それも送れなければ、次の実行では送らない', function (bool $isFixed) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    // 前日は断る。当日は、直っていれば届く
    Event::listen(MessageSending::class, function () use ($isFixed): void {
        if (! $isFixed || now()->day === 13) {
            throw new TransportException('断る');
        }
    });
    remindAutoAt('01-13 17:00');
    remindAutoByHand($lead);
    expect(remindAutoRecords())->toBe(['01-14 10:00 failed undelivered 手']);

    expect(remindAutoRun('01-14 08:00'))->toBe([0, $isFixed ? remindAutoCounts(sent: 1) : remindAutoCounts(failed: 1)])
        ->and(remindAutoRun('01-14 08:15'))->toBe([0, remindAutoCounts()])
        ->and(remindAutoRecords())->toBe(['01-14 10:00 failed undelivered 手', $isFixed ? '01-14 10:00 sent 自動' : '01-14 10:00 failed undelivered 自動']);
})->with(['直っていた' => [true], '直っていない' => [false]]);

test('[038 U2-5] 2つの日時の記録が同じ秒に並んでも、後に作られたほうを後とみなす', function (string $first, string $second, bool $isSent) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    foreach ([$first, $second] as $scheduledAt) {
        EngineerLeadMail::factory()->for($lead)->agentReminder($scheduledAt)->createOne(['recorded_at' => '2027-01-14 08:00:00']);
    }

    remindAutoRun('01-14 08:15');

    expect(remindAutoSent())->toBe($isSent ? ['sato@example.com 2027-01-14 10:00'] : []);
})->with(['後が 15:00' => ['2027-01-14 10:00:00', '2027-01-14 15:00:00', true], '後が 10:00' => ['2027-01-14 15:00:00', '2027-01-14 10:00:00', false]]);

test('[038 U2-6] メンテナンス中は、送らず、記録も作らず、終了コード 0 で、そのことを端末に出す。終わった後の実行で、面談の前なら届く', function () {
    InterviewReminders::lead(InterviewReminders::sato());
    app()->maintenanceMode()->activate([]);

    expect(remindAutoRun('01-14 08:00'))->toBe([0, SendInterviewRemindersCommand::MAINTENANCE."\n"])
        ->and(remindAutoSent())->toBe([])->and(remindAutoRecords())->toBe([]);

    app()->maintenanceMode()->deactivate();
    expect(remindAutoRun('01-14 08:15'))->toBe([0, remindAutoCounts(sent: 1)])
        ->and(remindAutoSent())->toHaveCount(1);
});

test('[038 U2-6] 1人目を送った後にメンテナンスに入れば、2人目からは送らず、終わった後の実行で、面談の前の残りの人に届く', function () {
    remindAutoThree();
    $isFirst = true;
    Event::listen(MessageSending::class, function () use (&$isFirst): void {
        if ($isFirst) {
            $isFirst = false;
            app()->maintenanceMode()->activate([]);
        }
    });

    expect(remindAutoRun('01-14 08:00'))->toBe([0, SendInterviewRemindersCommand::STOPPED."\n".remindAutoCounts(sent: 1)])
        ->and(remindAutoSent())->toBe(['sato@example.com 2027-01-14 09:30'])
        ->and(remindAutoRecords())->toHaveCount(1);

    app()->maintenanceMode()->deactivate();
    // 10:00 の人は、面談の時刻になったので届かない
    remindAutoRun('01-14 10:00');
    expect(remindAutoSent())->toBe(['sato@example.com 2027-01-14 09:30', 'takahashi@example.com 2027-01-14 11:00']);
});

test('[038 U2-7] 本番以外で MAIL_MAILER=smtp のとき、実行しても、送信先に接続が来ない', function (string $environment) {
    InterviewReminders::lead(InterviewReminders::sato());
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', environment: $environment, url: 'https://tulpa.example.com', port: $server->port);

    expect(remindAutoRun('01-14 08:00'))->toBe([0, remindAutoCounts(skipped: 1)])
        ->and($server->received())->toBe('')
        ->and(remindAutoRecords())->toBe(['01-14 10:00 skipped mail_unsendable 自動']);
})->with(['local', 'staging', 'testing']);

test('[038 U2-1] 本番の設定で、送信サーバーへ1通渡る', function () {
    InterviewReminders::lead(InterviewReminders::sato());
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);

    expect(remindAutoRun('01-14 08:00')[1])->toBe(remindAutoCounts(sent: 1))
        ->and(substr_count($server->received(), 'RCPT TO:'))->toBe(1)
        ->and($server->received())->toContain('RCPT TO:<sato@example.com>');
});

test('[038 U2-8] 日時が変わると新しい日時で届き、戻すと元の日時でもう一度届く', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindAutoRun('01-14 08:00');
    remindAutoMove($lead, '01-14 15:00');
    remindAutoRun('01-14 08:15');
    remindAutoMove($lead, '01-14 10:00');
    foreach (['08:30', '08:45'] as $time) {
        remindAutoRun("01-14 {$time}");
    }

    expect(remindAutoSent())->toBe(['sato@example.com 2027-01-14 10:00', 'sato@example.com 2027-01-14 15:00', 'sato@example.com 2027-01-14 10:00']);
});

test('[038 U2-9] 別の日時の分を送らずに戻したら、何も届かない', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindAutoRun('01-14 08:00');
    remindAutoMove($lead, '01-14 15:00');
    remindAutoMove($lead, '01-14 10:00');

    expect(remindAutoRun('01-14 08:15'))->toBe([0, remindAutoCounts()])->and(remindAutoSent())->toHaveCount(1);
});

test('[038 U2-9] 別の日時の分が「送れなかった」か「送らなかった」後に戻しても、自動では届かない。両方とも「送れなかった」なら、手では送れる', function (bool $isFirstSent, string $second) {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    $isBroken = ! $isFirstSent;
    Event::listen(MessageSending::class, function () use (&$isBroken): void {
        $isBroken && throw new TransportException('断る');
    });
    remindAutoRun('01-14 08:00');
    remindAutoMove($lead, '01-14 15:00');
    $isBroken = true;
    MailConfig::use($second === 'skipped mail_unsendable' ? 'smtp' : 'array', environment: 'testing', url: 'https://tulpa.example.com');
    remindAutoRun('01-14 08:15');
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    $isBroken = false;
    remindAutoMove($lead, '01-14 10:00');

    expect(remindAutoRun('01-14 08:30'))->toBe([0, remindAutoCounts()])
        ->and(remindAutoRecords())->toBe(['01-14 10:00 '.($isFirstSent ? 'sent' : 'failed undelivered').' 自動', "01-14 15:00 {$second} 自動"])
        ->and(remindAutoHasButton($lead))->toBe(! $isFirstSent);
    if (! $isFirstSent) {
        remindAutoByHand($lead);
        expect(remindAutoSent())->toBe(['sato@example.com 2027-01-14 10:00']);
    }
})->with([
    '送った・送れなかった' => [true, 'failed undelivered'],
    '送った・送らなかった' => [true, 'skipped mail_unsendable'],
    'どちらも送れなかった' => [false, 'failed undelivered'],
]);

test('[038 U2-10] 対象の人が1人も居ない日は、何も送らず、記録も作らず、終了コード 0 で終わる', function () {
    InterviewReminders::lead(InterviewReminders::sato(), ['interview_scheduled_at' => null]);

    expect(remindAutoRun('01-14 08:00'))->toBe([0, remindAutoCounts()])
        ->and(remindAutoSent())->toBe([])->and(EngineerLeadMail::query()->count())->toBe(0);
});

test('[038 U2-11] 別の日へ変えると、当日にはもう届かず、その日の8時に届く', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    remindAutoRun('01-14 08:00');
    remindAutoMove($lead, '01-21 10:00');
    foreach (['01-14 08:15', '01-20 08:00', '01-21 07:45'] as $time) {
        remindAutoRun($time);
    }
    expect(remindAutoSent())->toHaveCount(1);

    remindAutoRun('01-21 08:00');
    expect(remindAutoSent())->toBe(['sato@example.com 2027-01-14 10:00', 'sato@example.com 2027-01-21 10:00']);
});

test('[038 U2-12] 当日に、確定日時を初めて入れても、次の実行で届く', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato(), ['interview_scheduled_at' => null]);
    remindAutoRun('01-14 08:00');
    remindAutoAt('01-14 13:00');
    remindAutoMove($lead, '01-14 15:00');

    remindAutoRun('01-14 13:15');
    expect(remindAutoSent())->toBe(['sato@example.com 2027-01-14 15:00']);
});

test('[038 U2-13] 確定日時を空にした・見送りにした・消した・正式登録が済んだ人には送られず、記録も作られない。実行の前でも、対象を調べた後でも同じ', function (Closure $change, bool $isInterrupting) {
    [$first, $second, $third] = remindAutoThree();
    if ($isInterrupting) {
        remindAutoBeforeLock(2, fn () => $change($second));
    } else {
        $change($second);
    }

    expect(remindAutoRun('01-14 08:00'))->toBe([0, remindAutoCounts(sent: 2)])
        ->and(remindAutoSent())->toBe(['sato@example.com 2027-01-14 09:30', 'takahashi@example.com 2027-01-14 11:00'])
        ->and(EngineerLeadMail::query()->orderBy('id')->pluck('engineer_lead_id')->all())->toBe([$first->id, $third->id]);
})->with([
    '確定日時を空に' => [fn (EngineerLead $lead) => remindAutoMove($lead, null)],
    '見送り' => [fn (EngineerLead $lead) => $lead->forceFill(['status' => EngineerLeadStatus::NotPursued])->save()],
    '削除' => [fn (EngineerLead $lead) => $lead->delete()],
    '正式登録' => [fn (EngineerLead $lead) => Engineer::factory()->for($lead)->createOne()],
])->with(['実行の前' => [false], '対象を調べた後' => [true]]);

test('[038 U2-13] 対象を調べた後、その人の番の前の変更は、新しい値で判定する', function (Closure $change, array $sent, int $sentCount) {
    [, $second] = remindAutoThree();
    remindAutoBeforeLock(2, fn () => $change($second));

    expect(remindAutoRun('01-14 08:00'))->toBe([0, remindAutoCounts(sent: $sentCount)])
        ->and(remindAutoSent())->toBe(['sato@example.com 2027-01-14 09:30', ...$sent, 'takahashi@example.com 2027-01-14 11:00']);
})->with([
    '同じ日の別の時刻' => [fn (EngineerLead $lead) => remindAutoMove($lead, '01-14 15:00'), ['tanaka@example.com 2027-01-14 15:00'], 3],
    '翌日（手でなら送れる日）' => [fn (EngineerLead $lead) => remindAutoMove($lead, '01-15 10:00'), [], 2],
    '過ぎた時刻' => [fn (EngineerLead $lead) => remindAutoMove($lead, '01-14 07:30'), [], 2],
    '担当者の変更' => [fn (EngineerLead $lead) => $lead->forceFill(['assigned_agent_id' => User::factory()->agent()->createOne(['email' => 'kato@example.com'])->id])->save(), ['kato@example.com 2027-01-14 10:00'], 3],
    '担当者の無効化' => [fn (EngineerLead $lead) => User::query()->whereKey($lead->assigned_agent_id)->update(['is_active' => false]), ['leads@example.com 2027-01-14 10:00'], 3],
    '手で送った' => [fn (EngineerLead $lead) => EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->createOne(['sent_by_user_id' => $lead->assigned_agent_id]), [], 2],
]);

test('[038 U2-15] 「送信前」を残して落ちた後の実行では、その面談に自動で送らない。10分を過ぎると、送れたか分からないことが出て、手で送れる', function () {
    $lead = InterviewReminders::lead(InterviewReminders::sato());
    EngineerLeadMail::factory()->for($lead)->agentReminder('2027-01-14 10:00:00')->pending()->createOne(['recorded_at' => '2027-01-14 08:00:00']);

    remindAutoAt('01-14 08:10');
    expect(remindAutoHasButton($lead))->toBeFalse();
    foreach (['08:15', '08:30'] as $time) {
        expect(remindAutoRun("01-14 {$time}"))->toBe([0, remindAutoCounts()]);
    }
    expect(remindAutoSent())->toBe([]);

    remindAutoByHand($lead);
    expect(remindAutoSent())->toBe(['sato@example.com 2027-01-14 10:00'])
        ->and(array_column(RegistrationMails::cards($lead, '面談のリマインダー'), '結果'))->toBe(['送った', '送れたか分からない（10分たっても結果が付いていません）']);
});

test('[038 U2-16] 知らせる相手が居ないか、送れない設定なら、「送らなかった」と理由が1件だけ残る。直した後も自動では送らず、手で送れる', function (Closure $break, Closure $fix, string $reason, string $label) {
    $lead = InterviewReminders::lead();
    $break();
    expect(remindAutoRun('01-14 08:00'))->toBe([0, remindAutoCounts(skipped: 1)])
        ->and(remindAutoRun('01-14 08:15'))->toBe([0, remindAutoCounts()]);

    $fix($lead);
    expect(remindAutoRun('01-14 08:30'))->toBe([0, remindAutoCounts()])
        ->and(remindAutoRecords())->toBe(["01-14 10:00 skipped {$reason} 自動"])
        ->and(remindAutoSent())->toBe([]);

    remindAutoByHand($lead);
    expect(remindAutoRecords()[1])->toBe('01-14 10:00 sent 手')
        ->and(array_column(RegistrationMails::cards($lead, '面談のリマインダー'), '結果'))->toBe(['送った', "送らなかった（{$label}）"]);
})->with([
    '相手が居ない' => [
        fn () => RegistrationForm::config(), fn (EngineerLead $lead) => $lead->forceFill(['assigned_agent_id' => InterviewReminders::sato()->id])->save(),
        'recipient_missing', '知らせる相手が居ません（担当者にも共有アドレスにも送れません）',
    ],
    '送れない設定' => [
        fn () => MailConfig::use('smtp', environment: 'testing', url: 'https://tulpa.example.com'), fn () => MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com'),
        'mail_unsendable', 'メールを送れない設定です',
    ],
]);

test('[038 U2-17] 2人目の送信が失敗しても、3人目に届き、終了コードは 0。ログに宛先・氏名・面談の時刻は無い', function () {
    remindAutoThree();
    remindAutoRefuse('tanaka@example.com');

    [$result, $log] = TraceLog::capture(fn (): array => remindAutoRun('01-14 08:00'));

    expect($result)->toBe([0, remindAutoCounts(sent: 2, failed: 1)])
        ->and(remindAutoSent())->toBe(['sato@example.com 2027-01-14 09:30', 'takahashi@example.com 2027-01-14 11:00'])
        ->and($log)->toContain('面談のリマインダーを送れなかった {"engineer_lead_id":');
    foreach (['example.com', '山田', '田中', '10:00'] as $secret) {
        expect($log)->not->toContain($secret);
    }
});

test('[038 U2-17] 2人目で思わぬ例外が出ても、3人目に届き、終了コードだけが 0 でなくなる。端末とログに値は出ず、次の実行で2通目を送らない', function (string $start, int $turn, string $message, array $second, int $nextSent) {
    remindAutoThree();
    $count = 0;
    DB::beforeExecuting(function (string $sql) use (&$count, $start, $turn): void {
        if (str_starts_with($sql, $start) && (str_starts_with($sql, 'update') || str_ends_with($sql, 'for update')) && ++$count === $turn) {
            throw new RuntimeException('書けない tanaka@example.com 山田 花子 2027-01-14 10:00');
        }
    });

    [[$code, $output], $log] = TraceLog::capture(fn (): array => remindAutoRun('01-14 08:00'));

    expect($code)->toBe(1)
        ->and($output)->toBe(remindAutoCounts(sent: 2)."処理の途中で失敗した 1件。ログ（storage/logs）を見てください。\n")
        ->and(remindAutoSent())->toBe(['sato@example.com 2027-01-14 09:30', ...$second, 'takahashi@example.com 2027-01-14 11:00'])
        ->and($log)->toContain("{$message} {\"engineer_lead_id\":")->toContain('"exception_type":"RuntimeException"');
    foreach (['example.com', '山田', '田中', '10:00', '書けない'] as $secret) {
        expect($log)->not->toContain($secret);
    }

    // 記録を残す前の失敗なら次の実行で送り、送った後の失敗なら送らない。どちらも終了コードは 0
    expect(remindAutoRun('01-14 08:15'))->toBe([0, remindAutoCounts(sent: $nextSent)])
        ->and(array_count_values(remindAutoSent())['tanaka@example.com 2027-01-14 10:00'])->toBe(1);
})->with([
    '確保できない' => ['select `id`, `status`', 2, '面談のリマインダーを自動で送る処理に失敗した', [], 1],
    '送った後に結果を書けない' => ['update `engineer_lead_mails`', 2, '面談のリマインダーの処理に失敗した', ['tanaka@example.com 2027-01-14 10:00'], 0],
]);

test('送っている間に見込みが消されたら、残りの人に届き、消されたことが件数で出て、記録は作り直されない', function () {
    [, $second] = remindAutoThree();
    Event::listen(MessageSending::class, function (MessageSending $event) use ($second): void {
        if ($event->message->getTo()[0]->getAddress() === 'tanaka@example.com') {
            EngineerLeadMail::query()->where('engineer_lead_id', $second->id)->delete();
            $second->delete();
        }
    });

    expect(remindAutoRun('01-14 08:00'))->toBe([0, remindAutoCounts(sent: 2)."送っている間に見込みエンジニアが消され、結果を残せなかった 1件\n"])
        ->and(remindAutoRecords())->toHaveCount(2);
});

test('[038 U2-18] 15分ごとに登録され、重なりの防止は30分で切れ、メンテナンス中は動かない', function () {
    expect(Artisan::call('schedule:list'))->toBe(0)
        ->and(Artisan::output())->toMatch('#\*/15 +\* +\* +\* +\* .*tulpa:send-interview-reminders#');

    $events = array_values(array_filter(app(Schedule::class)->events(), fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'tulpa:send-interview-reminders')));
    expect($events)->toHaveCount(1)
        ->and([$events[0]->expression, $events[0]->withoutOverlapping, $events[0]->expiresAt, $events[0]->runsInMaintenanceMode(), $events[0]->onOneServer, $events[0]->runInBackground])
        ->toBe(['*/15 * * * *', true, 30, false, false, false]);
});

test('その日の面談に入るのは、0:00 から 23:59:59 までで、正式登録済みと見送りは入らない', function () {
    $of = fn (?string $time, ?EngineerLeadStatus $status = null): EngineerLead => InterviewReminders::lead(null, ['interview_scheduled_at' => $time, 'status' => $status]);
    $of('2027-01-13 23:59:59');
    $first = $of('2027-01-14 00:00:00');
    $last = $of('2027-01-14 23:59:59');
    $of('2027-01-15 00:00:00');
    $of(null);
    $of('2027-01-14 10:00:00', EngineerLeadStatus::NotPursued);
    Engineer::factory()->for($of('2027-01-14 10:00:00'))->createOne();

    expect(EngineerLead::query()->interviewOn(now())->orderBy('id')->pluck('id')->all())->toBe([$first->id, $last->id]);
});

test('対象を調べる問い合わせの数は、人数が増えても、対象でない人の分は増えない', function () {
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    $counts = [];
    foreach ([1, 20] as $added) {
        EngineerLead::factory()->count($added)->create(['interview_scheduled_at' => '2027-01-15 10:00:00']);
        $count = 0;
        remindAutoRun('01-14 08:00');
        $counts[] = $count;
    }

    expect($counts)->toBe([1, 1]);
});

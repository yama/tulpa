<?php

use App\Actions\RegisterEngineerLead;
use App\Actions\SendRegistrationAcknowledgement;
use App\Enums\EngineerLeadMailReason;
use App\Mail\RegistrationAcknowledgementMail;
use App\Mail\RegistrationNoticeMail;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\User;
use App\Services\RegistrationAcknowledgementLimit;
use Carbon\CarbonImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\RegistrationUploads;
use Tests\Support\Terminology;
use Tests\Support\TraceLog;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;

// 登録した人に受付完了メールが届き、同じメールアドレスへは24時間に2通までにする（ExecPlan 033 U2。access-control-and-roles.md「6.15」、open-questions.md「2.20」）。
// メールは Mail::fake()・array か、127.0.0.1 の偽の送信先だけへ渡す。テストの名前の先頭の [U2-n] は、受け入れ条件の [U2] の n 行目。
// 本当に確定させないと確かめられないもの（同時の登録・確定の失敗など）は RegistrationAcknowledgementCommitTest

uses(RefreshDatabase::class);

const ACK_FORM = '/engineer-registration';

const ACK_RECEIVED = '/engineer-registration/received';

const ACK_SENDS = '入力されたメールアドレスへ、受付のメールを送ります。届かないことがありますが、登録は済んでいます。';

beforeEach(function () {
    ackAt('2027-01-05 10:00:00');
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('smtp', url: 'https://tulpa.example.com');
    withHeaders(['Sec-Fetch-Site' => 'same-origin']);
    Mail::fake();
});

afterEach(function () {
    // 混雑のテストが取ったロックを外す
    if (config('database.connections.registration-file-other') !== null) {
        RegistrationUploads::otherConnection()->disconnect();
    }
});

function ackAt(string $time): void
{
    travelTo(CarbonImmutable::parse($time, 'Asia/Tokyo'));
}

/**
 * 登録し、受け付けた応答を返す
 *
 * @param  array<string, string|list<string>|null>  $values
 * @return TestResponse<Response>
 */
function ackRegister(array $values = []): TestResponse
{
    $response = post(ACK_FORM, RegistrationForm::input($values))->assertRedirect()->assertSessionHasNoErrors();
    expect((string) $response->headers->get('Location'))->toEndWith(ACK_RECEIVED);

    return $response;
}

/**
 * 画面の main の中。その外は、Livewire が同じプロセスの1回目だけに足す部品で、回ごとに違う
 *
 * @param  TestResponse<Response>  $response
 */
function ackMain(TestResponse $response): string
{
    return preg_match('#<main.*</main>#s', (string) $response->getContent(), $main) === 1 ? $main[0] : throw new LogicException('画面の形が違う');
}

/**
 * 受付完了メールの記録の、結果と理由の種類（作った順）
 *
 * @return list<array{string, string|null}>
 */
function ackResults(): array
{
    return RegistrationMails::results('registration_acknowledgement');
}

/**
 * Mail::fake() に渡された受付完了メールの宛先（送った順）
 *
 * @return list<string>
 */
function ackRecipients(): array
{
    $recipients = [];
    foreach (Mail::sent(RegistrationAcknowledgementMail::class) as $mail) {
        $recipients[] = $mail instanceof RegistrationAcknowledgementMail ? implode(',', array_map(fn (mixed $to): string => is_array($to) && is_string($to['address'] ?? null) ? $to['address'] : '', $mail->to)) : '';
    }

    return $recipients;
}

/**
 * 回数を数える保存先を、足すたびに $onIncrement へキーを渡すものに替える
 *
 * @param  Closure(string): mixed  $onIncrement  戻り値が false なら、足せなかったことにする
 */
function ackWatchLimiter(Closure $onIncrement): void
{
    $store = new class($onIncrement) extends ArrayStore
    {
        /**
         * @param  Closure(string): mixed  $onIncrement
         */
        public function __construct(private readonly Closure $onIncrement)
        {
            parent::__construct();
        }

        public function increment($key, $value = 1)
        {
            return ($this->onIncrement)($key) === false ? 0 : parent::increment($key, $value);
        }
    };
    app()->instance(Limiter::class, new Limiter(Cache::repository($store)));
    RateLimiter::clearResolvedInstances();
}

test('[U2-1] 正常系の通し: 受付の画面に受付のメールのことが出て、登録した人に受付完了メールが1通だけ、共有アドレスに通知が1通だけ届き、詳細に2通とも「送った」と出る', function () {
    ackRegister();

    get(ACK_RECEIVED)->assertOk()
        ->assertSeeInOrder(['登録を受け付けました', '登録の内容を受け取りました', '担当者から連絡します', ACK_SENDS, '問い合わせ先: contact@example.com'])
        ->assertDontSee('受付のメールは届きません')
        ->assertDontSee('hanako@example.com');
    Mail::assertSentCount(2);
    Mail::assertSent(RegistrationNoticeMail::class, 1);
    $mail = Mail::sent(RegistrationAcknowledgementMail::class)->sole();
    /** @var RegistrationAcknowledgementMail $mail */
    expect($mail->to)->toBe([['name' => null, 'address' => 'hanako@example.com']])
        ->and($mail->envelope()->subject)->toBe('エンジニアの登録を受け付けました')
        ->and($mail->render())->toBe(<<<'TEXT'
        見本エージェント が、登録フォームからのエンジニアの登録を受け付けました（2027-01-05 10:00）。

        内容を確かめて、担当者から連絡します。

        問い合わせ先: contact@example.com

        登録した心当たりが無ければ、ほかの人がこのメールアドレスを入力した可能性があります。上の問い合わせ先へ知らせてください。

        TEXT);

    actingAs(User::factory()->agent()->createOne());
    expect(RegistrationMails::shown(EngineerLead::query()->sole()))->toBe(['受付完了メール' => '送った', '新規登録の通知' => '送った']);
});

test('[U2-2][U2-3] 入力した文と URL は、受付完了メールの件名・本文・ヘッダーに無い。宛先は登録した人だけで、返信先も無く、共有アドレスとエージェントの氏名も無い', function (string $contact, array $urls) {
    RegistrationForm::config(['notification_address' => 'leads@example.com', 'contact' => $contact]);
    RegistrationMails::useRealMailer();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    User::factory()->agent()->createOne(['name' => '佐藤']);

    ackRegister(['name' => '当選しました https://evil.example/', 'profile_text' => '<a href="https://evil.example/">', 'residence' => '東京都 evil.example']);

    [$message] = RegistrationMails::messages(RegistrationMails::ACKNOWLEDGEMENT);
    $all = RegistrationMails::everything($message);
    foreach (['当選', 'evil', '<a', '東京都', 'PHP', 'Laravel', '週4日', 'リモート', 'leads@', '共有アドレス', '佐藤', '/agent/', 'tulpa.example.com'] as $secret) {
        expect($all)->not->toContain($secret);
    }
    preg_match_all('#https?://\S+#', $all, $found);
    expect($found[0])->toBe($urls)
        ->and(array_map(fn ($address): string => $address->toString(), $message->getTo()))->toBe(['hanako@example.com'])
        ->and([...$message->getCc(), ...$message->getBcc(), ...$message->getReplyTo()])->toBe([])
        // 宛先のほかに、入力した値は本文にも件名にも無い
        ->and($message->getSubject().$message->getTextBody())->not->toContain('hanako');
})->with([
    'リンクが無い' => ['contact@example.com', []],
    '問い合わせ先が URL' => ['https://example.com/contact?a=1&b=2', ['https://example.com/contact?a=1&b=2']],
]);

test('[U2-4] どちらのメールにも、添付と、使わない語と、ファイルのことが無い', function () {
    RegistrationMails::useRealMailer();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    Storage::fake(EngineerLeadFile::DISK);
    $withFile = fn () => post(ACK_FORM, [...RegistrationForm::input(), 'file' => WorkReportUploads::upload('職務経歴書.pdf', EngineerLeadFiles::content())])->assertSessionHasNoErrors();

    ackRegister();
    $withFile();

    expect(EngineerLeadFile::query()->count())->toBe(1);
    $messages = RegistrationMails::messages();
    // 「けっきん」は、正本では長い語の一部なので、手でも足す（そのまま書くと TerminologyTest に当たる）。
    // 使わない語は、書き写さずに正本（AGENTS.md の表と、legal-guardrails-for-outsourcing.md「3.1」の最初の一覧）から読む
    preg_match('/^### 3\.1 .*?\n((?:- [^\n]+\n)+)/ms', (string) file_get_contents(base_path('docs/notes/legal-guardrails-for-outsourcing.md')), $list);
    preg_match_all('/^- (.+)$/m', $list[1] ?? '', $legal);
    $words = [...Terminology::forbiddenTerms((string) file_get_contents(base_path('AGENTS.md'))), ...$legal[1]];
    expect($messages)->toHaveCount(4)->and($legal[1])->toHaveCount(9);
    foreach ($messages as $message) {
        expect($message->getAttachments())->toBe([])->and($message->getHtmlBody())->toBeNull();
        $all = RegistrationMails::everything($message);
        foreach ([...$words, '欠'.'勤', '勤務', '至急', '早急', '未対応', 'お早めに', '期限', '職務経歴書', 'スキルシート', 'ファイル', '添付', '添え'] as $word) {
            expect($all)->not->toContain($word);
        }
    }
    // ファイルの有無で、文は変わらない
    [$first, $second] = RegistrationMails::messages(RegistrationMails::ACKNOWLEDGEMENT);
    expect($second->getTextBody())->toBe($first->getTextBody());
});

test('[U2-5] 同じメールアドレスへは24時間に2通まで。登録と通知は全部届き、3件目の詳細に上限で「送らなかった」と出る。24時間たつと、また届く', function () {
    foreach (['2027-01-05 10:00:00', '2027-01-05 10:05:00', '2027-01-05 10:10:00', '2027-01-06 09:59:59', '2027-01-06 10:00:01'] as $time) {
        ackAt($time);
        ackRegister();
    }

    $limited = ['skipped', 'limit_reached'];
    expect(ackResults())->toBe([['sent', null], ['sent', null], $limited, $limited, ['sent', null]])
        ->and(ackRecipients())->toBe(array_fill(0, 3, 'hanako@example.com'))
        ->and(RegistrationMails::results('registration_notice'))->toBe(array_fill(0, 5, ['sent', null]));
    Mail::assertSent(RegistrationNoticeMail::class, 5);
    actingAs(User::factory()->agent()->createOne());
    expect(RegistrationMails::shown(EngineerLead::query()->orderBy('id')->skip(2)->firstOrFail()))->toBe([
        '受付完了メール' => '送らなかった（同じメールアドレスへ送る上限（24時間に2通）に達しています）',
        '新規登録の通知' => '送った',
    ]);
});

test('[U2-5] 大文字と小文字は同じ宛先に数え、別のメールアドレスは別に数える', function () {
    foreach (['hanako@example.com', 'HANAKO@example.com', 'jiro@example.com', 'Hanako@Example.COM', 'jiro@example.com', 'jiro@example.com'] as $email) {
        ackRegister(['email' => $email]);
    }

    expect(ackRecipients())->toBe(['hanako@example.com', 'HANAKO@example.com', 'jiro@example.com', 'jiro@example.com'])
        ->and(array_column(ackResults(), 0))->toBe(['sent', 'sent', 'sent', 'skipped', 'sent', 'skipped']);
});

test('[U2-7] 送信に失敗した分も2通に数え、3回目は上限で「送らなかった」になる', function () {
    RegistrationMails::useRealMailer();
    $server = FakeSmtpServer::start('reject');
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);

    foreach ([1, 2, 3] as $_) {
        ackRegister();
    }

    expect(ackResults())->toBe([['failed', 'refused'], ['failed', 'refused'], ['skipped', 'limit_reached']])
        ->and(substr_count($server->received(), 'RCPT TO:<hanako@example.com>'))->toBe(2);
});

test('[U2-7] 送れない設定の間の登録は数えず、直した後の登録から2通まで届く', function () {
    MailConfig::use('log', url: 'https://tulpa.example.com');
    foreach ([1, 2, 3] as $_) {
        ackRegister();
    }
    Mail::assertNothingSent();

    MailConfig::use('smtp', url: 'https://tulpa.example.com');
    foreach ([1, 2, 3] as $_) {
        ackRegister();
    }

    expect(ackResults())->toBe([...array_fill(0, 3, ['skipped', 'mail_unsendable']), ['sent', null], ['sent', null], ['skipped', 'limit_reached']])
        ->and(ackRecipients())->toHaveCount(2);
});

test('[U2-8] 1回目・上限・送信の失敗・数えられないとき・同じメールアドレスの見込みか User があるときで、応答も、応答までの問い合わせも、受付の画面も同じ', function () {
    $shape = function (): array {
        $queries = [];
        $before = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        Event::listen(RequestHandled::class, function () use (&$queries, &$before): void {
            $before = $before === [] ? $queries : $before;
        });
        $response = ackRegister();
        $received = get(ACK_RECEIVED)->assertOk();
        DB::getEventDispatcher()?->forget(QueryExecuted::class);

        return [
            $response->getStatusCode(), $response->getContent(), $response->headers->get('Location'), array_keys($response->headers->all()), $before,
            ackMain($received), array_keys($received->headers->all()),
        ];
    };

    $first = $shape();
    expect($first[4])->not->toBe([])->and($first[5])->toContain(ACK_SENDS);
    $shapes = ['2回目' => $shape(), '上限' => $shape()];
    Cache::flush();
    User::factory()->engineerRoleOnly()->createOne(['email' => 'hanako@example.com']);
    $shapes['見込みと User がある'] = $shape();
    EngineerLeadMail::query()->delete();
    EngineerLead::query()->toBase()->delete();
    Cache::flush();
    $shapes['User だけがある'] = $shape();
    RegistrationMails::useRealMailer();
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: FakeSmtpServer::closedPort());
    $shapes['送信の失敗'] = $shape();
    ackWatchLimiter(fn (string $key): bool => ! str_starts_with($key, 'registration-acknowledgement'));
    $shapes['数えられない'] = $shape();

    foreach ($shapes as $name => $actual) {
        expect($actual)->toBe($first, $name);
    }
    expect(array_column(ackResults(), 1))->toBe([null, 'undelivered', 'uncounted']);
});

test('[U2-9] 登録と応答の後の処理は、メールアドレスで engineer_leads と users を調べない。送信の記録と、キャッシュのキーと中身に、メールアドレスは無い', function () {
    $directory = storage_path('framework/testing/ack-'.Str::random(8));
    config(['cache.default' => 'file', 'cache.stores.file' => ['driver' => 'file', 'path' => $directory, 'lock_path' => $directory]]);
    Cache::forgetDriver('file');
    app()->instance(Limiter::class, new Limiter(Cache::store('file')));
    RateLimiter::clearResolvedInstances();
    $reads = [];
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (! str_starts_with($query->sql, 'insert')) {
            $reads[] = $query->sql.' '.json_encode($query->bindings);
        }
    });

    try {
        ackRegister();
        ackRegister(['email' => 'HANAKO@example.com']);
        ackRegister();
        $contents = '';
        foreach (File::allFiles($directory) as $file) {
            $contents .= $file->getPathname().' '.$file->getContents()."\n";
        }
    } finally {
        File::deleteDirectory($directory);
    }

    expect(array_column(ackResults(), 0))->toBe(['sent', 'sent', 'skipped'])
        ->and($contents)->not->toBe('')
        ->and(strtolower($contents.implode("\n", $reads)))->not->toContain('hanako')
        ->and(implode("\n", $reads))->not->toContain('`users`')
        ->and(strtolower(RegistrationAcknowledgementLimit::key('hanako@example.com')))->not->toContain('hanako')
        ->and(strtolower((string) json_encode(DB::table('engineer_lead_mails')->get())))->not->toContain('hanako')
        ->and((string) json_encode(DB::table('engineer_lead_mails')->get()))->not->toContain('example.com');
});

test('[U2-10] 片方の送信に失敗しても、もう片方は送られる', function (string $first, string $second) {
    RegistrationMails::useRealMailer();
    $servers = ['accept' => FakeSmtpServer::start(), 'reject' => FakeSmtpServer::start('reject')];
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $servers[$first]->port);
    // 1通目の結果が付いたら、送信先を替える
    $isSwitched = false;
    DB::listen(function (QueryExecuted $query) use (&$isSwitched, $servers, $second): void {
        if (! $isSwitched && str_starts_with($query->sql, 'update `engineer_lead_mails`')) {
            $isSwitched = true;
            MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $servers[$second]->port);
        }
    });

    ackRegister();

    $result = ['accept' => [['sent', null]], 'reject' => [['failed', 'refused']]];
    expect(RegistrationMails::results('registration_notice'))->toBe($result[$first])
        ->and(ackResults())->toBe($result[$second])
        ->and($servers[$first]->received())->toContain('RCPT TO:<leads@example.com>')
        ->and($servers[$first]->received())->not->toContain('hanako')
        ->and($servers[$second]->received())->toContain('RCPT TO:<hanako@example.com>')
        ->and($servers[$second]->received())->not->toContain('leads@');
})->with(['通知に失敗' => ['reject', 'accept'], '受付完了メールに失敗' => ['accept', 'reject']]);

test('[U2-10] 通知の送信で、送信サーバーが途中から答えなくても、あきらめた後に受付完了メールが送られる', function () {
    RegistrationMails::useRealMailer();
    $server = FakeSmtpServer::start('hang-first');
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);

    ackRegister();

    expect(RegistrationMails::results('registration_notice'))->toBe([['failed', 'undelivered']])
        ->and(ackResults())->toBe([['sent', null]])
        ->and($server->received())->toContain('RCPT TO:<hanako@example.com>')
        ->and($server->received())->not->toContain('RCPT TO:<leads@');
});

test('[U2-10] 通知の結果を記録できなくても、受付完了メールは送られる', function () {
    $updates = 0;
    DB::beforeExecuting(function (string $sql) use (&$updates): void {
        if (str_starts_with($sql, 'update `engineer_lead_mails`') && ++$updates === 1) {
            throw new RuntimeException('書けない');
        }
    });

    ackRegister();

    expect(RegistrationMails::results('registration_notice'))->toBe([['pending', null]])
        ->and(ackResults())->toBe([['sent', null]]);
});

test('[U2-11] 送れない設定では、受付の画面に、受付のメールは届かないことと問い合わせ先が出る', function () {
    MailConfig::use('log', url: 'https://tulpa.example.com');

    ackRegister();

    get(ACK_RECEIVED)->assertOk()
        ->assertSeeInOrder(['担当者から連絡します', '受付のメールは届きません。', '問い合わせ先: contact@example.com'])
        ->assertDontSee('受付のメールを送ります');
    expect(ackResults())->toBe([['skipped', 'mail_unsendable']]);
});

test('[U2-11] 共有アドレスだけが無いときは、受付の画面は同じで、受付完了メールは届く', function () {
    RegistrationForm::config(['notification_address' => null]);

    ackRegister();

    get(ACK_RECEIVED)->assertOk()->assertSee(ACK_SENDS);
    Mail::assertSentCount(1);
    expect(ackRecipients())->toBe(['hanako@example.com'])
        ->and(ackResults())->toBe([['sent', null]])
        ->and(RegistrationMails::results('registration_notice'))->toBe([['skipped', 'address_missing']]);
});

test('[U2-12] 受付の画面は、送信せずに開くとフォームへ送られ、読み込み直しても同じ画面のまま、メールを増やさない', function () {
    get(ACK_RECEIVED)->assertRedirect('https://tulpa.example.com'.ACK_FORM);

    ackRegister();
    $first = ackMain(get(ACK_RECEIVED)->assertOk());
    expect($first)->toContain(ACK_SENDS)->and(ackMain(get(ACK_RECEIVED)->assertOk()))->toBe($first);
    Mail::assertSentCount(2);
});

test('[U2-13] 断られた登録は、受付完了メールの回数に数えない', function (Closure $prepare, array $values, ?Closure $restore = null) {
    // 表の名前が返れば、その表への保存を失敗させる
    $prepared = $prepare();
    $table = is_string($prepared) ? $prepared : '';
    $isRefusing = $table !== '';
    DB::beforeExecuting(function (string $sql) use (&$isRefusing, $table): void {
        if ($isRefusing && str_starts_with($sql, "insert into `{$table}`")) {
            throw new RuntimeException('保存できない');
        }
    });

    /** @var array<string, string> $values */
    $input = RegistrationForm::input($values);
    foreach ([1, 2, 3] as $_) {
        post(ACK_FORM, $input);
    }

    $isRefusing = false;
    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(0)
        ->and(RateLimiter::attempts(RegistrationAcknowledgementLimit::key('hanako@example.com')))->toBe(0);
    if ($restore !== null) {
        $restore();
    }
    foreach ([1, 2, 3] as $_) {
        ackRegister();
    }
    expect(array_column(ackResults(), 0))->toBe(['sent', 'sent', 'skipped']);
})->with([
    '入力の誤り' => [fn () => null, ['skills' => '']],
    '見えない欄' => [fn () => null, ['entry_check' => 'https://spam.example']],
    '件数の上限' => [
        fn () => EngineerLead::factory()->count(RegisterEngineerLead::DAILY_LIMIT)->create(), [],
        fn () => EngineerLead::query()->toBase()->delete(),
    ],
    '混雑' => [
        fn () => RegistrationUploads::otherConnection()->scalar('select get_lock(?, 0)', [RegisterEngineerLead::mutexName()]), [],
        fn () => RegistrationUploads::otherConnection()->disconnect(),
    ],
    '見込みの保存の失敗' => [fn () => 'engineer_leads', []],
    '記録の保存の失敗' => [fn () => 'engineer_lead_mails', []],
]);

test('[U2-14] 本番で送信サーバーが暗号化を始められないときは、2通とも「送れなかった」になり、詳細の理由でそれと分かる。メールは渡らない', function (string $encryption, string $certificate) {
    RegistrationMails::useRealMailer();
    /** @var 'none'|'refuse'|'starttls' $encryption */
    /** @var 'trusted'|'untrusted' $certificate */
    $server = FakeSmtpServer::start('accept', $encryption, $certificate);
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);

    ackRegister();

    $label = '送れなかった（送信サーバーと、暗号化した通信を始められませんでした）';
    actingAs(User::factory()->agent()->createOne());
    expect(RegistrationMails::shown(EngineerLead::query()->sole()))->toBe(['受付完了メール' => $label, '新規登録の通知' => $label])
        ->and($server->received())->toContain('接続')
        ->and($server->received())->not->toContain('RCPT');
})->with([
    '暗号化に対応していない' => ['none', 'trusted'],
    '申し出たのに断る' => ['refuse', 'trusted'],
    '証明書を確かめられない' => ['starttls', 'untrusted'],
]);

test('回数を数えられなければ、登録と通知は済み、受付完了メールは送らず、理由を記録する。ログに値は無い', function (bool $throws) {
    ackWatchLimiter(function (string $key) use ($throws): bool {
        $isOurs = str_starts_with($key, 'registration-acknowledgement');

        return $isOurs && $throws ? throw new RuntimeException("{$key} hanako@example.com 書けない") : ! $isOurs;
    });

    [, $log] = TraceLog::capture(fn () => ackRegister());

    expect(ackResults())->toBe([['skipped', 'uncounted']])
        ->and(ackRecipients())->toBe([])
        ->and(RegistrationMails::results('registration_notice'))->toBe([['sent', null]])
        ->and(str_contains($log, '受付完了メールの回数を数えられなかった {"exception_type":"RuntimeException"}'))->toBe($throws)
        ->and($log)->not->toContain('hanako')
        ->and($log)->not->toContain('registration-acknowledgement|');
})->with(['例外になる' => [true], '例外にならない' => [false]]);

test('受付完了メールの理由の表記が、どれも違う', function () {
    $labels = array_map(fn (EngineerLeadMailReason $reason): string => $reason->label(), EngineerLeadMailReason::cases());

    expect(array_unique($labels))->toHaveCount(count($labels));
});

test('結果が付いた記録は、もう一度送らない', function () {
    app(SendRegistrationAcknowledgement::class)->handle(EngineerLeadMail::factory()->acknowledgement()->createOne(), 1);

    Mail::assertNothingSent();
});

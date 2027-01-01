<?php

use App\Actions\DeleteEngineerLead;
use App\Actions\RegisterEngineerLead;
use App\Actions\SendRegistrationNotice;
use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use App\Enums\MailFailureKind;
use App\Enums\UserRole;
use App\Exceptions\MailSendFailedException;
use App\Mail\RegistrationNoticeMail;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\User;
use App\Services\MailSettings;
use Carbon\CarbonImmutable;
use Dotenv\Dotenv;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Header\HeaderInterface;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\FakeSmtpServer;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\RegistrationUploads;
use Tests\Support\TraceLog;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withHeaders;

// 登録があると、共有アドレスに通知が届き、その結果を見込みの詳細で見られる（ExecPlan 033 U1。access-control-and-roles.md「6.15」、open-questions.md「2.20」）。
// メールは Mail::fake()・array か、127.0.0.1 の偽の送信先だけへ渡す。テストの名前の先頭の [U1-n] は、受け入れ条件の [U1] の n 行目。
// 登録した人への受付完了メール（U2）も一緒に送られるので、ここでは通知の分だけを取り出して見る（受付完了メールは RegistrationAcknowledgementTest）。
// 本当に確定させないと確かめられないもの（ロック・トランザクション・確定の失敗）は RegistrationNoticeCommitTest

uses(RefreshDatabase::class);

const NOTICE_FORM = '/engineer-registration';

const NOTICE_ADDRESS = 'leads@example.com';

/** 登録で送る値のうち、通知・ログ・記録のどこにも出てはいけないもの（1語ずつ見る） */
const NOTICE_SECRETS = ['山田', '花子', 'hanako', '東京都', 'PHP', 'Laravel', '週4日', 'リモート', '3月から', '職務経歴書'];

beforeEach(function () {
    noticeAt('10:00:00');
    RegistrationForm::config(['notification_address' => NOTICE_ADDRESS]);
    // 本番の送れる設定。Mail::fake() の間は、どこへも接続しない
    MailConfig::use('smtp', url: 'https://tulpa.example.com');
    // 本番では CSRF の検査が働くので、同じサイトの画面からの送信に付くヘッダーを付ける
    withHeaders(['Sec-Fetch-Site' => 'same-origin']);
    Mail::fake();
});

function noticeAt(string $time): void
{
    travelTo(CarbonImmutable::parse("2027-01-05 {$time}", 'Asia/Tokyo'));
}

/**
 * 登録し、受け付けた応答を返す
 *
 * @param  array<string, string|list<string>|null>  $values
 * @return TestResponse<Response>
 */
function noticeRegister(array $values = []): TestResponse
{
    return post(NOTICE_FORM, RegistrationForm::input($values))->assertRedirect(app()->isProduction() ? 'https://tulpa.example.com/engineer-registration/received' : url('/engineer-registration/received'));
}

/**
 * 詳細の「登録のメール」の節の、記録の文字（空白をまとめる）。受付完了メールの記録と、記録の後の送り直すボタンは除く
 */
function noticeSection(EngineerLead $lead): string
{
    $cards = RegistrationMails::cards($lead);
    if ($cards === []) {
        return noticeText((string) get(route('agent.engineers.leads.show', $lead))->assertOk()->getContent(), '//main//section[h2="登録のメール"]');
    }

    $texts = [];
    foreach ($cards as $cells) {
        if (($cells['種類'] ?? '') !== '受付完了メール') {
            $texts[] = implode(' ', array_map(fn (string $term, string $value): string => "{$term} {$value}", array_keys($cells), $cells));
        }
    }

    return implode(' ', ['登録のメール', ...$texts]);
}

function noticeText(string $html, string $path): string
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);

    return trim((string) preg_replace('/\s+/u', ' ', (string) ((new DOMXPath($document))->query($path) ?: throw new LogicException('XPath の形が違う'))->item(0)?->nodeValue));
}

function noticeAgent(string $name = '佐藤'): User
{
    $agent = User::factory()->agent()->createOne(['name' => $name]);
    actingAs($agent);

    return $agent;
}

/**
 * 通知の記録の、結果と理由の種類（作った順）
 *
 * @return list<array{string, string|null}>
 */
function noticeResults(): array
{
    return RegistrationMails::results('registration_notice');
}

test('[U1-1] 正常系の通し: 登録すると受付の画面が出て、共有アドレスに通知が1通だけ届き、そのリンクの詳細に、日時と「送った」が出る', function () {
    noticeRegister();
    get('/engineer-registration/received')->assertOk()
        ->assertSeeInOrder(['登録を受け付けました', '担当者から連絡します', '受付のメールを送ります。届かないことがありますが、登録は済んでいます。', '問い合わせ先: contact@example.com']);

    $lead = EngineerLead::query()->sole();
    Mail::assertSent(RegistrationNoticeMail::class, 1);
    $mail = Mail::sent(RegistrationNoticeMail::class)->sole();
    $link = "https://tulpa.example.com/agent/engineer-leads/{$lead->id}";
    expect($mail)->toBeInstanceOf(RegistrationNoticeMail::class);
    /** @var RegistrationNoticeMail $mail */
    expect($mail->to)->toBe([['name' => null, 'address' => NOTICE_ADDRESS]])
        ->and($mail->envelope()->subject)->toBe('エンジニアの新しい登録がありました')
        ->and($mail->render())->toContain('エンジニアの新しい登録がありました（2027-01-05 10:00）')
        ->and(explode("\n", $mail->render()))->toContain($link)
        ->and($mail->render())->not->toContain('&');

    get($link)->assertRedirect();
    noticeAgent();
    $html = (string) get($link)->assertOk()->getContent();
    expect(noticeText($html, '//main//section[h2="登録のメール"]'))->toBe('登録のメール 種類 受付完了メール 日時 2027-01-05 10:00 結果 送った 種類 新規登録の通知 日時 2027-01-05 10:00 結果 送った 登録フォームに入力されたメールアドレスへ、登録したときと同じ文を送ります。 受付完了メールを送り直す');
});

test('[U1-2] 通知の件名・本文・ヘッダーに入力した値が無く、添付も無い。同じメールアドレスの登録かファイルがあっても、日時とリンクのほかは同じ', function () {
    RegistrationMails::useRealMailer();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    Storage::fake(EngineerLeadFile::DISK);

    noticeRegister();
    User::factory()->engineerRoleOnly()->createOne(['email' => 'hanako@example.com']);
    noticeAt('11:30:00');
    noticeRegister();
    post(NOTICE_FORM, [...RegistrationForm::input(), 'file' => WorkReportUploads::upload('職務経歴書.pdf', EngineerLeadFiles::content())])->assertSessionHasNoErrors();

    $leads = EngineerLead::query()->orderBy('id')->get(['id'])->map(fn (EngineerLead $lead): string => (string) $lead->id)->all();
    $messages = RegistrationMails::messages(RegistrationMails::NOTICE);
    expect($messages)->toHaveCount(3)->and(EngineerLeadFile::query()->count())->toBe(1);
    $shapes = [];
    foreach ($messages as $index => $message) {
        $text = (string) $message->getTextBody();
        $headers = [];
        $all = $message->getSubject()."\n".$text;
        foreach ($message->getHeaders()->all() as $header) {
            if (! $header instanceof HeaderInterface) {
                throw new LogicException('ヘッダーでない');
            }
            $headers[$header->getName()] = $header->getBodyAsString();
            // 組み立てられた形と、読める形の両方を見る
            $all .= "\n".$header->toString()."\n".iconv_mime_decode($header->getBodyAsString(), 0, 'UTF-8');
        }
        foreach ([...NOTICE_SECRETS, 'ファイル', '重複', '添付'] as $secret) {
            expect($all)->not->toContain($secret);
        }
        expect($message->getAttachments())->toBe([])
            ->and($message->getHtmlBody())->toBeNull()
            ->and(array_map(fn ($address): string => $address->getAddress(), $message->getTo()))->toBe([NOTICE_ADDRESS])
            ->and([...$message->getCc(), ...$message->getBcc(), ...$message->getReplyTo()])->toBe([])
            ->and($text)->toContain($index === 0 ? '2027-01-05 10:00' : '2027-01-05 11:30')
            ->and($text)->toContain("/agent/engineer-leads/{$leads[$index]}\n");
        $shapes[] = [$message->getSubject(), str_replace(["/{$leads[$index]}\n", '（2027-01-05 10:00）', '（2027-01-05 11:30）'], '-', $text), array_diff_key($headers, ['Date' => 0, 'Message-ID' => 0])];
    }
    expect($shapes[1])->toBe($shapes[0])->and($shapes[2])->toBe($shapes[0]);
});

test('[U1-3] 要求の Host と X-Forwarded-Host を変えても、リンクは APP_URL から作られる。本番以外でも同じ', function (string $environment) {
    MailConfig::use($environment === 'production' ? 'smtp' : 'array', environment: $environment, url: 'https://tulpa.example.com');

    post('http://evil.example'.NOTICE_FORM, RegistrationForm::input(), ['Host' => 'evil.example', 'X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'http'])->assertRedirect();

    $mail = Mail::sent(RegistrationNoticeMail::class)->sole();
    $text = $mail instanceof RegistrationNoticeMail ? $mail->render() : '';
    expect($text)->toContain("\nhttps://tulpa.example.com/agent/engineer-leads/".EngineerLead::query()->sole()->id."\n")
        ->and($text)->not->toContain('evil');
})->with(['production', 'testing']);

test('[U1-4] 共有アドレスが無い・空・形が違う・2つ以上なら、フォームは開いて登録でき、どこへも送られず、詳細に「送らなかった」と理由が出る', function (mixed $address, string $reason, string $label) {
    RegistrationForm::config(['notification_address' => $address]);

    get(NOTICE_FORM)->assertOk();
    noticeRegister();

    Mail::assertNotSent(RegistrationNoticeMail::class);
    expect(noticeResults())->toBe([['skipped', $reason]]);
    noticeAgent();
    expect(noticeSection(EngineerLead::query()->sole()))->toBe("登録のメール 種類 新規登録の通知 日時 2027-01-05 10:00 結果 送らなかった（{$label}）");
})->with([
    '無い' => [null, 'address_missing', '共有アドレスの設定がありません'],
    '空' => ['', 'address_missing', '共有アドレスの設定がありません'],
    '空白だけ' => [' 　', 'address_missing', '共有アドレスの設定がありません'],
    '形が違う' => ['leads', 'address_invalid', '共有アドレスの形が違います'],
    '名前が付いている' => ['見本 <leads@example.com>', 'address_invalid', '共有アドレスの形が違います'],
    '全角を含む' => ['ｌeads@example.com', 'address_invalid', '共有アドレスの形が違います'],
    '読点で2つ' => ['leads@example.com,other@example.com', 'address_invalid', '共有アドレスの形が違います'],
    'セミコロンで2つ' => ['leads@example.com;other@example.com', 'address_invalid', '共有アドレスの形が違います'],
    '空白で2つ' => ['leads@example.com other@example.com', 'address_invalid', '共有アドレスの形が違います'],
    '改行で2つ' => ["leads@example.com\nother@example.com", 'address_invalid', '共有アドレスの形が違います'],
    '改行とヘッダー' => ["leads@example.com\r\nBcc: other@example.com", 'address_invalid', '共有アドレスの形が違います'],
]);

test('[U1-4] 共有アドレスの前後の空白と改行は除いて送る', function (string $address) {
    RegistrationForm::config(['notification_address' => $address]);

    noticeRegister();

    Mail::assertSent(RegistrationNoticeMail::class, fn (RegistrationNoticeMail $mail): bool => $mail->to === [['name' => null, 'address' => NOTICE_ADDRESS]]);
    expect(noticeResults())->toBe([['sent', null]]);
})->with([' leads@example.com ', "leads@example.com\n"]);

test('[U1-4] .env の ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS が共有アドレスになる', function (?string $value, array $expected) {
    RegistrationForm::env([...array_combine(RegistrationForm::ENV, ['true', '見本エージェント', 'https://example.com/privacy', 'contact@example.com']), RegistrationForm::NOTICE_ENV => $value]);

    noticeRegister();

    expect(noticeResults())->toBe([$expected]);
})->with([
    '値がある' => [NOTICE_ADDRESS, ['sent', null]],
    '空' => ['', ['skipped', 'address_missing']],
    'キーが無い' => [null, ['skipped', 'address_missing']],
]);

test('[U1-5] メールを送れない設定では、登録でき、何も送られず、詳細に「送らなかった」と理由が出る', function (string $mailer, string $from) {
    MailConfig::use($mailer, url: 'https://tulpa.example.com', from: $from);
    expect(app(MailSettings::class)->isSendable())->toBeFalse();

    noticeRegister();

    Mail::assertNothingSent();
    expect(noticeResults())->toBe([['skipped', 'mail_unsendable']]);
    noticeAgent();
    expect(noticeSection(EngineerLead::query()->sole()))->toContain('送らなかった（メールを送れない設定です）');
})->with([
    'log の本番' => ['log', 'noreply@tulpa.example.net'],
    '送信元が見本の本番' => ['smtp', 'hello@example.com'],
]);

test('[U1-5] http:// の本番では、フォームが閉じる前に受けた登録でも、送らない', function () {
    // http:// の本番ではフォームも開かないので、登録の操作から通す
    MailConfig::use('smtp', url: 'http://tulpa.example.com');

    app(SendRegistrationNotice::class)->handle(app(RegisterEngineerLead::class)->handle(RegistrationUploads::content(), '192.0.2.1')->notice);

    Mail::assertNothingSent();
    expect(noticeResults())->toBe([['skipped', 'mail_unsendable']]);
});

test('[U1-5] 本番以外で MAIL_MAILER=smtp のとき、送信先に接続が来ない', function () {
    RegistrationMails::useRealMailer();
    $server = FakeSmtpServer::start();
    MailConfig::use('smtp', environment: 'local', url: 'https://tulpa.example.com', port: $server->port);

    noticeRegister();

    expect($server->received())->toBe('')
        ->and(noticeResults())->toBe([['skipped', 'mail_unsendable']]);
});

/**
 * エンジニアの一覧の、新規登録の通知の状態（出ていなければ空）
 */
function noticeFormState(): string
{
    return noticeText((string) get(route('agent.engineers.index'))->assertOk()->getContent(), '//main//section[h2="見込みエンジニア"]//dt[.="新規登録の通知"]/following-sibling::dd');
}

test('[U1-6] フォームを開けていて送れるなら、一覧に通知の宛先が出る。フォームと受付の画面には出ない', function () {
    noticeRegister();
    foreach ([NOTICE_FORM, NOTICE_FORM.'/received'] as $url) {
        get($url)->assertDontSee(NOTICE_ADDRESS)->assertDontSee('共有アドレス');
    }

    noticeAgent();
    expect(noticeFormState())->toBe('leads@example.com へメールで送ります。');
});

test('[U1-6] 共有アドレスかメールの設定が足りないか違えば、一覧に、宛先の代わりに、送らないことと理由が出る', function (?string $address, string $mailer, array $reasons) {
    RegistrationForm::config(['notification_address' => $address]);
    MailConfig::use($mailer, url: 'https://tulpa.example.com');
    noticeAgent();

    $state = noticeFormState();

    expect($state)->toStartWith('新しい登録があっても、通知のメールを送りません。')
        ->and($state)->not->toContain('へメールで送ります')
        ->and($state)->not->toContain('leads');
    foreach (['共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）がありません。', '共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）の形が違います。', 'メーラー log は、メールを外へ送りません'] as $reason) {
        expect(str_contains($state, $reason))->toBe(in_array($reason, $reasons, true), $reason);
    }
})->with([
    '共有アドレスが無い' => [null, 'smtp', ['共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）がありません。']],
    '共有アドレスの形が違う' => ['leads', 'smtp', ['共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）の形が違います。']],
    '送れない設定' => [NOTICE_ADDRESS, 'log', ['メーラー log は、メールを外へ送りません']],
    '両方' => [null, 'log', ['共有アドレス（ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS）がありません。', 'メーラー log は、メールを外へ送りません']],
]);

test('[U1-6] フォームが閉じていれば、宛先も、送らない理由も出ない', function (array $values) {
    /** @var array<string, mixed> $values */
    RegistrationForm::config(['notification_address' => NOTICE_ADDRESS, ...$values]);
    noticeAgent();

    expect(noticeFormState())->toBe('');
    get(route('agent.engineers.index'))->assertDontSee('新規登録の通知')->assertDontSee(NOTICE_ADDRESS)->assertDontSee('共有アドレス');
})->with([
    '閉じている・宛先あり' => [['enabled' => false]],
    '閉じている・宛先なし' => [['enabled' => false, 'notification_address' => null]],
    '設定が足りずに閉じている' => [['contact' => null]],
]);

test('[U1-7] 応答を作り終えるまでに、送信も、送るかの判断も起きない。登録の記録は「送信前」で、もう入っている', function () {
    $early = [];
    Event::listen(RequestHandled::class, function () use (&$early): void {
        $early[] = [Mail::sent(RegistrationNoticeMail::class)->count(), noticeResults()];
    });

    noticeRegister();

    expect($early)->toBe([[0, [['pending', null]]]])
        ->and(noticeResults())->toBe([['sent', null]]);
    Mail::assertSent(RegistrationNoticeMail::class, 1);
});

test('[U1-7] キューの設定によらず、溜めずにその場で送る', function () {
    RegistrationMails::useRealMailer();
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
    config(['queue.default' => 'database']);
    Queue::fake();

    noticeRegister();

    Queue::assertNothingPushed();
    expect(RegistrationMails::messages(RegistrationMails::NOTICE))->toHaveCount(1);
});

test('[U1-8][U1-11] 送信先が、つながらない・宛先を断る・認証を断る・応答しない・暗号化に対応していないとき、登録は残り、応答は変わらず、詳細に「送れなかった」と理由が出る。ログは id と種類だけで、宛先・入力・応答の文はどこにも残らない', function (string $mode, string $reason, string $label) {
    $sent = noticeRegister();
    $shape = fn (TestResponse $response): array => [$response->getStatusCode(), $response->getContent(), $response->headers->get('Location'), array_keys($response->headers->all())];
    RegistrationMails::useRealMailer();
    $server = $mode === 'closed' || $mode === 'broken' ? null : match ($mode) {
        'auth', 'silent' => FakeSmtpServer::start($mode),
        'plain' => FakeSmtpServer::start('accept', 'none'),
        default => FakeSmtpServer::start('reject'),
    };
    MailConfig::use('smtp', $mode === 'broken' ? ['smtp' => ['transport' => 'nashi']] : [], url: 'https://tulpa.example.com', port: $server === null ? FakeSmtpServer::closedPort() : $server->port);
    // 1通ごとの時間（始めから、記録に結果が付くまで）
    $marks = [hrtime(true)];
    DB::listen(function (QueryExecuted $query) use (&$marks): void {
        if (str_starts_with($query->sql, 'update `engineer_lead_mails`')) {
            $marks[] = hrtime(true);
        }
    });

    [$response, $log] = TraceLog::capture(fn (): TestResponse => noticeRegister());

    // 1通目は通知、2通目は受付完了メール。どちらも15秒までで諦める
    expect($marks)->toHaveCount(3)
        ->and(($marks[1] - $marks[0]) / 1e9)->toBeLessThan(15.0)
        ->and(($marks[2] - $marks[1]) / 1e9)->toBeLessThan(15.0)
        ->and($shape($response))->toBe($shape($sent))
        ->and(noticeResults())->toBe([['sent', null], ['failed', $reason]])
        ->and(EngineerLead::query()->count())->toBe(2);
    if ($server !== null) {
        expect($server->received())->toContain('接続');
    }
    $record = EngineerLeadMail::query()->where('type', EngineerLeadMailType::RegistrationNotice)->orderByDesc('id')->firstOrFail();
    expect($log)->toContain('登録のメールを送れなかった {"engineer_lead_id":'.$record->engineer_lead_id.',"engineer_lead_mail_id":'.$record->id.',"type":"registration_notice","reason":"'.$reason.'"}')
        ->and(substr_count($log, '"type":"registration_notice"'))->toBe(1)
        // もう1行は、受付完了メールの分
        ->and(substr_count(trim($log), "\n"))->toBe(1);
    $row = json_encode(DB::table('engineer_lead_mails')->get(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    // 応答の番号だけを探すと、行とログの id（通し番号）にたまたま当たるので、応答の文ごと探す
    foreach ([...NOTICE_SECRETS, 'leads@', 'example.com', '550 5.1.1', 'unknown', '535 denied', 'denied', '127.0.0.1', 'himitsu'] as $secret) {
        expect(strtolower($log))->not->toContain(strtolower($secret))
            ->and(strtolower($row))->not->toContain(strtolower($secret));
    }
    noticeAgent();
    expect(noticeSection(EngineerLead::query()->findOrFail($record->engineer_lead_id)))->toContain("結果 送れなかった（{$label}）");
})->with([
    'つながらない' => ['closed', 'undelivered', '送信サーバーへ渡せませんでした'],
    '宛先を断る' => ['reject', 'refused', '送信サーバーが断りました'],
    '認証を断る' => ['auth', 'refused', '送信サーバーが断りました'],
    '応答しない' => ['silent', 'undelivered', '送信サーバーへ渡せませんでした'],
    '暗号化に対応していない' => ['plain', 'unencrypted', '送信サーバーと、暗号化した通信を始められませんでした'],
    '送る仕組みを作れない' => ['broken', 'error', 'メールを作れないなど、ほかの理由です'],
]);

test('[U1-11] 送信の例外の文とトレースにも、宛先と入力した値は無い', function () {
    RegistrationMails::useRealMailer();
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: ($server = FakeSmtpServer::start('reject'))->port);
    [$exception] = TraceLog::capture(function (): ?MailSendFailedException {
        try {
            MailSendFailedException::guard(fn () => Mail::mailer()->to(NOTICE_ADDRESS)->sendNow(new RegistrationNoticeMail(now(), 'https://tulpa.example.com/agent/engineer-leads/12')));
        } catch (MailSendFailedException $exception) {
            return $exception;
        }

        return null;
    });

    expect($server->received())->toContain('RCPT TO:<leads@example.com>')
        ->and($exception?->kind)->toBe(MailFailureKind::Refused);
    foreach (['leads@', 'unknown', 'himitsu'] as $secret) {
        expect(strtolower((string) $exception))->not->toContain($secret);
    }
});

test('[U1-8][U1-11] 結果を書けないか、記録を読めなくても、応答は変わらず、例外は外へ出ず、記録は「送信前」のまま残り、ログに値が無い', function (string $sql, int $sent) {
    DB::beforeExecuting(function (string $query, array $bindings) use ($sql): void {
        str_starts_with($query, $sql) && throw new RuntimeException($query.json_encode($bindings).' 山田 花子 hanako@example.com leads@example.com');
    });

    [, $log] = TraceLog::capture(function (): void {
        noticeRegister();
        // 応答の後の仕組みに頼らず、操作そのものが例外を外へ投げない
        app(SendRegistrationNotice::class)->handle(EngineerLeadMail::factory()->pending()->createOne());
    });

    Mail::assertSent(RegistrationNoticeMail::class, $sent);
    expect(noticeResults())->toBe([['pending', null], ['pending', null]])
        ->and(substr_count($log, '登録のメールの処理に失敗した {"engineer_lead_id":'))->toBe(3)
        ->and(substr_count($log, '"type":"registration_notice"'))->toBe(2)
        ->and($log)->toContain('"exception_type":"RuntimeException"');
    foreach ([...NOTICE_SECRETS, 'leads@'] as $secret) {
        expect($log)->not->toContain($secret);
    }
})->with([
    '送る前に読めない' => ['select exists(select * from `engineer_lead_mails`', 0],
    '送った後に書けない' => ['update `engineer_lead_mails`', 2],
]);

test('[U1-9] 送信の処理が動かなかったら、10分ちょうどまでは「送信前」、1秒過ぎると、送れたか分からないと出る', function () {
    // 応答を作り終えた後に、プロセスが止まったのと同じ状態にする
    Event::listen(RequestHandled::class, fn () => app()->forgetInstance(DeferredCallbackCollection::class));
    noticeRegister();
    Mail::assertNothingSent();
    $lead = EngineerLead::query()->sole();
    noticeAgent();

    foreach (['10:00:00', '10:10:00'] as $time) {
        noticeAt($time);
        expect(noticeSection($lead))->toEndWith('結果 送信前');
    }
    noticeAt('10:10:01');
    expect(noticeSection($lead))->toEndWith('結果 送れたか分からない（10分たっても結果が付いていません）');
});

test('[U1-10] 断られた送信では、通知は送られず、記録も増えない', function (Closure $prepare, array $values) {
    $prepare();
    $before = EngineerLead::query()->count();

    /** @var array<string, string> $values */
    post(NOTICE_FORM, RegistrationForm::input($values));

    Mail::assertNothingSent();
    expect(EngineerLead::query()->count())->toBe($before)
        ->and(EngineerLeadMail::query()->count())->toBe(0);
})->with([
    '入力の誤り' => [fn () => null, ['email' => 'hanako']],
    '見えない欄' => [fn () => null, ['entry_check' => 'https://spam.example']],
    '件数の上限' => [fn () => EngineerLead::factory()->count(RegisterEngineerLead::DAILY_LIMIT)->create(), []],
    '混雑' => [fn () => RegistrationUploads::otherConnection()->scalar('select get_lock(?, 0)', [RegisterEngineerLead::mutexName()]), []],
    '見込みの保存の失敗' => [fn () => DB::beforeExecuting(fn (string $sql) => str_starts_with($sql, 'insert into `engineer_leads`') ? throw new RuntimeException('保存できない') : null), []],
    '記録の保存の失敗' => [fn () => DB::beforeExecuting(fn (string $sql) => str_starts_with($sql, 'insert into `engineer_lead_mails`') ? throw new RuntimeException('保存できない') : null), []],
]);

afterEach(function () {
    // 混雑のテストが取ったロックを外す
    if (config('database.connections.registration-file-other') !== null) {
        RegistrationUploads::otherConnection()->disconnect();
    }
});

test('[U1-12] 記録を見られるのは、担当者でないエージェントとオーナーだけ。エンジニア（登録した本人も）とクライアント担当者は 403、未ログインは /login へ送る', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadMail::factory()->for($lead)->failed(EngineerLeadMailReason::Refused)->createOne();
    $self = Engineer::factory()->for($lead)->for(User::factory()->engineerRoleOnly())->createOne()->user;
    $url = route('agent.engineers.leads.show', $lead);

    get($url)->assertRedirect(route('login'));
    foreach ([$self, User::factory()->engineer()->createOne(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user ?? throw new LogicException('本人が居ない'));
        get($url)->assertForbidden()->assertDontSee('送れなかった');
    }
    foreach ([UserRole::Agent, UserRole::Owner] as $role) {
        actingAs(User::factory()->createOne(['role' => $role]));
        expect(noticeSection($lead))->toContain('送れなかった（送信サーバーが断りました）');
    }
});

test('[U1-12] 記録の無い見込みの詳細には「記録なし」と出る。記録は新しい順に並ぶ', function () {
    $lead = EngineerLead::factory()->createOne();
    noticeAgent();
    expect(noticeSection($lead))->toBe('登録のメール 記録なし');

    EngineerLeadMail::factory()->for($lead)->createOne(['recorded_at' => '2027-01-05 09:00:00']);
    EngineerLeadMail::factory()->for($lead)->failed()->createOne(['recorded_at' => '2027-01-05 09:00:00']);
    EngineerLeadMail::factory()->for($lead)->skipped()->createOne(['recorded_at' => '2027-01-04 09:00:00']);
    expect(noticeSection($lead))->toMatch('/送れなかった（.*送った 種類.*送らなかった（/u');
});

test('[U1-12] <b> を含む値を設定に入れても、一覧と詳細に文字として出る', function (string $address, string $mailer, string $expected) {
    RegistrationForm::config(['notification_address' => $address]);
    MailConfig::use($mailer, url: 'https://tulpa.example.com');
    noticeRegister();
    noticeAgent();

    foreach ([route('agent.engineers.index'), route('agent.engineers.leads.show', EngineerLead::query()->sole())] as $url) {
        get($url)->assertOk()->assertDontSee('<b>', false);
    }
    expect(noticeFormState())->toContain($expected);
})->with([
    '共有アドレス' => ['"<b>x</b>"@example.com', 'smtp', '"<b>x</b>"@example.com'],
    '形の違う共有アドレス' => ['<b>x</b>', 'smtp', '形が違います'],
    'メーラーの名前' => [NOTICE_ADDRESS, '<b>x</b>', 'メーラー <b>x</b> の定義がありません'],
]);

test('[U1-13] 見込みを消すと、その見込みの記録だけが消え、ほかの見込みの記録は残る', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadMail::factory()->for($lead)->count(2)->create();
    EngineerLeadMail::factory()->for($lead)->pending()->createOne();
    $kept = EngineerLeadMail::factory()->createOne();
    noticeAgent();

    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();

    expect(EngineerLeadMail::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(EngineerLead::query()->pluck('id')->all())->toBe([$kept->engineer_lead_id]);
});

test('[U1-13] 面談メモ → 補足 → 補足のリンク → メールの記録 → 添付の行 → 見込みの行 の順に消す', function () {
    Storage::fake(EngineerLeadFile::DISK);
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadMail::factory()->for($lead)->createOne();
    EngineerLeadFiles::attach($lead);
    $deleted = [];
    DB::listen(function (QueryExecuted $query) use (&$deleted): void {
        if (preg_match('/^delete from `(\w+)`/', $query->sql, $table) === 1) {
            $deleted[] = $table[1];
        }
    });

    app(DeleteEngineerLead::class)->handle(noticeAgent(), $lead);

    expect($deleted)->toBe(['interview_notes', 'interview_supplements', 'interview_supplement_links', 'engineer_lead_mails', 'engineer_lead_files', 'engineer_leads']);
});

test('[U1-13] 応答の後の処理が動く前に見込みが消されていたら、送らず、例外にもログにもならず、記録も作られない', function (?string $address) {
    RegistrationForm::config(['notification_address' => $address]);
    Event::listen(RequestHandled::class, fn () => app(DeleteEngineerLead::class)->handle(User::factory()->agent()->createOne(), EngineerLead::query()->sole()));

    [, $log] = TraceLog::capture(fn () => noticeRegister());

    Mail::assertNothingSent();
    expect(EngineerLeadMail::query()->count())->toBe(0)
        ->and(EngineerLead::query()->count())->toBe(0)
        ->and($log)->not->toContain('登録のメール')
        ->and($log)->not->toContain('ERROR');
})->with(['送るとき' => [NOTICE_ADDRESS], '送らないとき' => [null]]);

test('[U1-13] 送信サーバーと通信している間に見込みが消されても、送れても送れなくても、例外にならず、記録は作り直されない', function (bool $isAccepted) {
    RegistrationMails::useRealMailer();
    $server = FakeSmtpServer::start($isAccepted ? 'accept' : 'reject');
    MailConfig::use('smtp', url: 'https://tulpa.example.com', port: $server->port);
    $isDeleted = false;
    Event::listen(MessageSending::class, function () use (&$isDeleted): void {
        app(DeleteEngineerLead::class)->handle(User::factory()->agent()->createOne(), EngineerLead::query()->sole());
        $isDeleted = true;
    });

    [, $log] = TraceLog::capture(fn () => noticeRegister());

    expect($isDeleted)->toBeTrue()
        ->and($server->received())->toContain('RCPT TO:<leads@example.com>')
        ->and(EngineerLeadMail::query()->count())->toBe(0)
        ->and($log)->not->toContain('登録のメールの処理に失敗した')
        ->and(str_contains($log, '登録のメールを送れなかった'))->toBe(! $isAccepted);
})->with(['送れた' => [true], '送れなかった' => [false]]);

test('結果は1回だけ付く。付いた後の結果では上書きしない', function () {
    $mail = EngineerLeadMail::factory()->pending()->createOne();

    $mail->finish(EngineerLeadMailResult::Sent);
    $mail->finish(EngineerLeadMailResult::Failed, EngineerLeadMailReason::Error);
    app(SendRegistrationNotice::class)->handle($mail);

    expect(noticeResults())->toBe([['sent', null]]);
    Mail::assertNothingSent();
});

test('登録と応答の後の処理は、メールアドレスで engineer_leads と users を調べる問い合わせを出さない', function () {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    noticeRegister();

    Mail::assertSentCount(2);
    expect(array_values(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select'))))->toBe([
        // デモ中か（ExecPlan 040 U2）は、フォームを受け付ける前・ロックの中・メールを送れる設定かを見るときに読む
        'select exists(select * from `demo_runs`) as `exists`',
        'select get_lock(?, ?)',
        'select exists(select * from `demo_runs`) as `exists`',
        'select count(*) as `aggregate` from `engineer_leads` where `created_at` > ?',
        'select exists(select * from `demo_runs`) as `exists`',
        'select release_lock(?)',
        'select exists(select * from `demo_runs`) as `exists`',
        'select exists(select * from `engineer_lead_mails` where `engineer_lead_mails`.`id` = ? and `result` = ?) as `exists`',
        'select exists(select * from `demo_runs`) as `exists`',
        'select exists(select * from `engineer_lead_mails` where `engineer_lead_mails`.`id` = ? and `result` = ?) as `exists`',
        'select `email` from `engineer_leads` where `engineer_leads`.`id` = ? limit 1',
    ]);
});

test('[U1-15] .env.example に、共有アドレスのキーが空で入っている', function () {
    $env = Dotenv::parse((string) file_get_contents(base_path('.env.example')));

    expect($env)->toHaveKey(RegistrationForm::NOTICE_ENV)
        ->and($env[RegistrationForm::NOTICE_ENV])->toBe('');
});

<?php

use App\Enums\EngineerLeadMailReason;
use App\Enums\InvitationMailReason;
use App\Enums\InvitationMailResult;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\Invitation;
use App\Models\User;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Pest\Browser\Api\PendingAwaitablePage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\BrowserUploads;
use Tests\Support\MailConfig;
use Tests\Support\NarrowJourney;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\seed;

// 登録から、通知のメールのリンク、詳細の結果、受付完了メールの送り直しまでを、狭い画面で通す（ExecPlan 033 U4）。
// 空白の無い長い値で横にはみ出さないことも、ここで見る。場合分けは tests/Feature の Registration*Test と RegistrationNoticeTest

uses(RefreshDatabase::class);

test('[033 U4-2] 狭い画面で、未ログインの人が登録し、届いた通知のリンクをエージェントが開き、詳細で2通の結果を見て、受付完了メールを送り直す', function (bool $dark) {
    BrowserUploads::accept();
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    RegistrationMails::useRealMailer();
    seed(DevelopmentUserSeeder::class);
    $agentName = User::query()->where('email', 'agent@tulpa.test')->sole()->name;
    $to = fn (Email $message): array => array_map(fn (Address $address): string => $address->getAddress(), $message->getTo());

    // 登録する人
    $page = NarrowJourney::open('/engineer-registration', $dark, 375);
    NarrowJourney::assertScreen($page, '/engineer-registration', 'エンジニアの登録', 375);
    // メールの中のリンクを、そのまま開けるようにする
    $origin = $page->script('location.origin');
    expect($origin)->toBeString()->toStartWith('http://');
    MailConfig::use('array', environment: 'testing', url: is_string($origin) ? $origin : '');
    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => 'hanako@example.com', 'skills' => 'PHP']);
    $page->assertVisible('[name="consent"]')->check('consent');
    NarrowJourney::press($page, '登録する', tabs: false);
    NarrowJourney::assertScreen($page, '/engineer-registration/received', '登録を受け付けました', 375);
    $page->assertSee('入力されたメールアドレスへ、受付のメールを送ります。');

    $lead = EngineerLead::query()->sole();
    $detail = "/agent/engineer-leads/{$lead->id}";
    [$notice] = $notices = RegistrationMails::messages(RegistrationMails::NOTICE);
    [$acknowledgement] = $acknowledgements = RegistrationMails::messages(RegistrationMails::ACKNOWLEDGEMENT);
    expect($notices)->toHaveCount(1)
        ->and($to($notice))->toBe(['leads@example.com'])
        ->and($acknowledgements)->toHaveCount(1)
        ->and($to($acknowledgement))->toBe(['hanako@example.com'])
        ->and(preg_match_all('#https?://\S+#', (string) $notice->getTextBody(), $links))->toBe(1);
    $link = $links[0][0] ?? '';

    // エージェント。ログインしていないと、ログインの後はダッシュボードに着くので、もう一度リンクを開く（通知の文のとおり）
    BrowserMemory::forget();
    $page->navigate($link);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa', 375);
    BrowserActions::enter($page, ['email' => 'agent@tulpa.test', 'password' => DevelopmentUserSeeder::PASSWORD]);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    NarrowJourney::assertScreen($page, '/agent', 'ダッシュボード', 375);
    NarrowJourney::assertAction($page, 'main a', '山田 花子', tabs: true);
    $page->assertDontSee('送れませんでした');

    BrowserMemory::forget();
    $page->navigate($link);
    NarrowJourney::assertScreen($page, $detail, '山田 花子', 375);
    $rows = <<<'JS'
        [...document.querySelectorAll('main section')].filter((section) => section.querySelector('h2')?.textContent.trim() === '登録のメール')
            .flatMap((section) => [...section.querySelectorAll('dl')])
            .map((list) => [...list.querySelectorAll('dt')].map((term, index) => [term.textContent.trim(), list.querySelectorAll('dd')[index].textContent.trim()])
                .filter(([term]) => term !== '日時').map(([, value]) => value))
        JS;
    $sent = [['受付完了メール', '送った'], ['新規登録の通知', '送った']];
    $page->assertScript($rows, $sent);

    NarrowJourney::press($page, '受付完了メールを送り直す', tabs: true);
    $page->assertSee('受付完了メールを送りました。')->assertScript($rows, [['受付完了メール', '送った', $agentName], ...$sent]);
    NarrowJourney::assertScreen($page, $detail, '山田 花子', 375);
    // 送り直した後も、もう一度送れる
    NarrowJourney::assertAction($page, 'main button', '受付完了メールを送り直す', tabs: true);
    $acknowledgements = RegistrationMails::messages(RegistrationMails::ACKNOWLEDGEMENT);
    expect($acknowledgements)->toHaveCount(2)
        ->and($to($acknowledgements[1]))->toBe(['hanako@example.com'])
        ->and($acknowledgements[1]->getTextBody())->toBe($acknowledgement->getTextBody())
        ->and(RegistrationMails::messages(RegistrationMails::NOTICE))->toHaveCount(1);
})->with(['明るい表示' => [false], '暗い表示' => [true]]);

test('[033 U4-3] 一覧に、招待のメールの結果と、新規登録の通知の宛先か送らない理由が一緒に出ても、狭い画面で横にはみ出さず、招待中が先に並ぶ', function (int $width, bool $isSendable) {
    $address = str_repeat('a', 64).'@'.str_repeat('b', 60).'.example.com';
    RegistrationForm::config(['notification_address' => $address]);
    MailConfig::use($isSendable ? 'array' : 'smtp', environment: $isSendable ? 'testing' : 'local');
    Invitation::factory()->mailed(InvitationMailResult::Failed, InvitationMailReason::Unencrypted)->createOne(['name' => str_repeat('e', 180), 'email' => str_repeat('f', 60).'@example.com']);
    actingAs(User::factory()->agent()->createOne());

    $page = visit('/agent/engineers');
    $page->resize($width, 844)
        ->assertSee('。送信サーバーと、暗号化した通信を始められませんでした。')
        ->assertSee($isSendable ? "{$address} へメールで送ります。" : '新しい登録があっても、通知のメールを送りません。')
        ->assertScript('[...document.querySelectorAll("main h2")].map((heading) => heading.textContent.trim())', ['招待中', 'エンジニア', '見込みエンジニア']);
    NarrowJourney::assertScreen($page, '/agent/engineers', 'エンジニア', $width);
})->with(['幅375px' => [375], '幅390px' => [390]])->with(['送れる設定' => [true], '送れない設定' => [false]]);

/**
 * 横に送る表が、どれも画面の幅に収まる枠の中にあるか。$scrolls は、中の表が枠より広い（横に送る）か
 */
function assertTablesFramed(PendingAwaitablePage $page, bool $scrolls): void
{
    $page->assertScript(<<<'JS'
        [...document.querySelectorAll('main table')].map((table) => table.parentElement).map((frame) => [
            frame.getBoundingClientRect().right <= innerWidth && ['auto', 'scroll'].includes(getComputedStyle(frame).overflowX),
            frame.scrollWidth > frame.clientWidth,
        ])
        JS, [[true, $scrolls]]);
}

test('[033 U4-3] 空白の無い長い共有アドレス・氏名と、理由の文があっても、一覧・詳細・ダッシュボードは、狭い画面で横にはみ出さない', function (int $width, EngineerLeadMailReason $reason) {
    $address = str_repeat('a', 64).'@'.str_repeat('b', 60).'.'.str_repeat('c', 60).'.example.com';
    RegistrationForm::config(['notification_address' => $address]);
    MailConfig::use('array', environment: 'testing');
    $agent = User::factory()->agent()->createOne(['name' => str_repeat('d', 180)]);
    $name = str_repeat('e', 180);
    $lead = EngineerLead::factory()->createOne(['name' => $name, 'email' => str_repeat('f', 60).'@example.com']);
    EngineerLeadMail::factory()->for($lead)->failed($reason)->createOne();
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed($reason)->createOne(['sent_by_user_id' => $agent->id]);
    actingAs($agent);

    $open = function (string $path, string $heading, string $text, bool $scrolls) use ($width): void {
        $page = visit($path);
        $page->resize($width, 844)->assertSee($text);
        // assertScreen は、読みやすさの検査のために表の送りを外して画面を広げるので、先に見る
        $scrolls && assertTablesFramed($page, true);
        NarrowJourney::assertScreen($page, $path, $heading, $width);
    };
    $open('/agent', 'ダッシュボード', "結果: 送れなかった（{$reason->label()}）", true);
    $open("/agent/engineer-leads/{$lead->id}", $name, "送れなかった（{$reason->label()}）", false);
    // 一覧の表は2つ（エンジニアは空で、表が無い）
    $open('/agent/engineers', 'エンジニア', "{$address} へメールで送ります。", true);
})->with(['幅375px' => [375], '幅390px' => [390]])->with([
    '暗号化できない' => [EngineerLeadMailReason::Unencrypted],
    'ほかの理由' => [EngineerLeadMailReason::Error],
]);

test('[033 U4-3] 受付のメールの文が出ても、ダッシュボードの登録者の表は、横に送らずに登録日時と担当者まで見える', function (int $width, bool $isUnknown) {
    RegistrationForm::config();
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    $mail = EngineerLeadMail::factory()->for($lead)->acknowledgement();
    $isUnknown
        ? $mail->createOne(['result' => 'pending', 'recorded_at' => now()->subMinutes(EngineerLeadMail::UNKNOWN_AFTER_MINUTES + 1)])
        : $mail->failed()->createOne();
    actingAs(User::factory()->agent()->createOne());

    $page = visit('/agent');
    $page->resize($width, 844)->assertSee($isUnknown ? '受付のメールを送れたか分かりません' : '受付のメールを送れませんでした')->assertScript('innerWidth', $width);
    assertTablesFramed($page, false);
})->with(['幅375px' => [375], '幅390px' => [390]])->with(['送れなかった' => [false], '分からない' => [true]]);

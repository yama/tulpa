<?php

use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\InviteForm;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

// 登録リンクのメールのうち、本当に確定させないと確かめられないもの（ExecPlan 035 U1・U2）。RefreshDatabase を使わない
// （EngineerRegistrationFileCommitTest と同じ）。途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
});

afterEach(function () {
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

/**
 * 担当者の招待は、担当者の行の保存と同じトランザクションで作られる。エンジニアの招待は、1回の保存だけで作られる
 */
function invitationMailCommitScreen(string $kind): string
{
    actingAs(User::factory()->agent()->createOne());

    return $kind === 'engineer' ? '/agent/engineers/invitations/create' : '/agent/clients/'.Client::factory()->createOne()->id.'/contacts/invitations/create';
}

test('送信サーバーと通信する間、トランザクションは開いておらず、招待は確定していて、別の接続から読めて、行のロックも取れる', function (string $kind) {
    $seen = [];
    Event::listen(MessageSending::class, function () use (&$seen): void {
        $other = RegistrationUploads::otherConnection();
        $seen[] = [
            DB::transactionLevel(),
            $other->table('invitations')->pluck('email')->all(),
            // ロックが残っていれば、待たずに例外になる
            $other->transaction(fn (): int => count($other->table('invitations')->lock('for update nowait')->get()->all())),
        ];
    });
    $screen = invitationMailCommitScreen($kind);

    post($screen, ['name' => '山田 花子', 'email' => 'hanako@example.com', ...InviteForm::key(get($screen))])
        ->assertOk()->assertSee('登録リンクのメールを、本人へ送りました。');

    expect($seen)->toBe([[0, ['hanako@example.com'], 1]]);
})->with(['engineer', 'contact']);

test('確定に失敗した発行では、何も送られず、招待も残らない', function () {
    $screen = invitationMailCommitScreen('contact');
    $key = InviteForm::key(get($screen));
    $sending = 0;
    Event::listen(MessageSending::class, function () use (&$sending): void {
        $sending++;
    });
    $isBroken = false;
    Event::listen(TransactionCommitting::class, function () use (&$isBroken): void {
        $isBroken = true;
        throw new RuntimeException('確定できない');
    });

    post($screen, ['name' => '鈴木 一郎', 'email' => 'ichiro@example.com', ...$key])->assertInternalServerError();
    // 確定できなかった接続が切れると、DB は変更を捨てる
    DB::connection()->getPdo()->rollBack();

    expect($isBroken)->toBeTrue()
        ->and($sending)->toBe(0)
        ->and(Invitation::query()->count())->toBe(0);
});

/**
 * 招待を1件作り、再発行の送り先を返す
 */
function invitationMailCommitReissue(string $kind): string
{
    $agent = User::factory()->agent()->createOne();
    actingAs($agent);
    $invitation = $kind === 'engineer'
        ? Invitation::factory()->createOne(['email' => 'hanako@example.com'])
        : Invitation::factory()->forContact(ClientContact::factory()->createOne(['user_id' => null]))->createOne(['email' => 'hanako@example.com']);

    return $kind === 'engineer'
        ? "/agent/engineers/invitations/{$invitation->uuid}/reissue"
        : "/agent/client-contacts/{$invitation->client_contact_id}/invitations/{$invitation->uuid}/reissue";
}

test('[U2] 再発行でも、送信サーバーと通信する間、トランザクションは開いておらず、新しいリンクは確定していて、招待と担当者の行のロックも取れる', function (string $kind) {
    $path = invitationMailCommitReissue($kind);
    $seen = [];
    Event::listen(MessageSending::class, function () use (&$seen): void {
        $other = RegistrationUploads::otherConnection();
        $seen[] = [
            DB::transactionLevel(),
            $other->table('invitations')->pluck('version')->all(),
            $other->transaction(fn (): int => count($other->table('invitations')->lock('for update nowait')->get()->all())),
            $other->transaction(fn (): int => count($other->table('client_contacts')->lock('for update nowait')->get()->all())),
        ];
    });

    post($path, ['version' => 1])->assertOk()->assertSee('登録リンクのメールを、本人へ送りました。');

    expect($seen)->toBe([[0, [2], 1, $kind === 'engineer' ? 0 : 1]]);
})->with(['engineer', 'contact']);

test('[U2] 確定に失敗した再発行では、何も送られず、前のリンクのまま残る', function () {
    $path = invitationMailCommitReissue('engineer');
    $before = DB::table('invitations')->get()->toJson();
    $sending = 0;
    Event::listen(MessageSending::class, function () use (&$sending): void {
        $sending++;
    });
    Event::listen(TransactionCommitting::class, fn () => throw new RuntimeException('確定できない'));

    post($path, ['version' => 1])->assertInternalServerError();
    // 確定できなかった接続が切れると、DB は変更を捨てる
    DB::connection()->getPdo()->rollBack();

    expect($sending)->toBe(0)
        ->and(DB::table('invitations')->get()->toJson())->toBe($before);
});

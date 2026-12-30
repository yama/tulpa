<?php

use App\Actions\DeleteEngineerLead;
use App\Actions\InterviewSupplementLinkRules;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\RegistrationForm;
use Tests\Support\SupplementLinkProcess;

// 面談の補足を書くリンクの操作が、ほかの操作と本当に重なったとき（ExecPlan 036 U2）。別のプロセスから要求を送り、行のロックを待たせる。
// 別の接続から見えるよう、行を確定させるので、RefreshDatabase を使わない。
// 次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす（EngineerRegistrationFileCommitTest と同じ）

const LINK_RACE_TOKEN = 'raceTokenraceTokenraceTokenraceTokenrace';

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    RegistrationForm::config();
});

afterEach(function () {
    // テストが途中で落ちても、ロックを残さない
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
    RefreshDatabaseState::$migrated = false;
});

function linkRaceLink(int $receivedCount = 0): InterviewSupplementLink
{
    return InterviewSupplementLink::factory()->withToken(LINK_RACE_TOKEN)->createOne(['received_count' => $receivedCount]);
}

test('[U2-7] 残り1通のところへ2つの送信が同時に届いても、届くのは1通だけで、もう片方は 404', function () {
    $link = linkRaceLink(InterviewSupplementLinkRules::MAX_SUPPLEMENTS - 1);
    DB::beginTransaction();
    EngineerLead::query()->whereKey($link->engineer_lead_id)->lockForUpdate()->sole();
    $sends = array_map(fn (string $content): SupplementLinkProcess => SupplementLinkProcess::start('send', ['token' => LINK_RACE_TOKEN, 'content' => $content]), ['1つ目', '2つ目']);
    // どちらも、使えるリンクと確かめた後で、ロックを待っている
    expect(array_map(fn (SupplementLinkProcess $send): bool => $send->isBlocked(), $sends))->toBe([true, true]);
    DB::commit();

    expect(array_map(fn (SupplementLinkProcess $send): string => $send->result(), $sends))->toEqualCanonicalizing(['302', '404'])
        ->and(InterviewSupplement::query()->count())->toBe(1)
        ->and($link->refresh()->received_count)->toBe(InterviewSupplementLinkRules::MAX_SUPPLEMENTS);
});

test('[U2-7] 送信の途中に正式登録が割り込むと、登録の確定を待ってから 404 になり、補足は増えない', function () {
    $link = linkRaceLink();
    $user = User::factory()->engineerRoleOnly()->createOne();
    // 正式登録の操作と同じく、見込みを明示してロックせずに engineers へ足し、まだ確定しない
    DB::beginTransaction();
    DB::table('engineers')->insert(['user_id' => $user->id, 'engineer_lead_id' => $link->engineer_lead_id, 'created_at' => now(), 'updated_at' => now()]);
    $send = SupplementLinkProcess::start('send', ['token' => LINK_RACE_TOKEN, 'content' => '文']);
    expect($send->isBlocked())->toBeTrue('外部キーの検査が見込みの行をロックせず、送信が正式登録を待たない');
    DB::commit();

    expect($send->result())->toBe('404')
        ->and(InterviewSupplement::query()->count())->toBe(0)
        ->and($link->refresh()->received_count)->toBe(0);
});

test('[U2-7] 送信の途中に見込みの削除が割り込むと、404 になり、補足は増えない', function () {
    $link = linkRaceLink();
    $lead = $link->engineerLead()->sole();
    $send = null;
    $isBlocked = null;
    // 削除の操作が見込みの行をロックした直後に、送信を割り込ませる
    DB::listen(function ($query) use (&$send, &$isBlocked): void {
        if ($send === null && str_ends_with($query->sql, 'for update')) {
            $send = SupplementLinkProcess::start('send', ['token' => LINK_RACE_TOKEN, 'content' => '文']);
            $isBlocked = $send->isBlocked();
        }
    });
    (new DeleteEngineerLead)->handle(User::factory()->agent()->createOne(), $lead);

    expect($isBlocked)->toBeTrue()
        ->and($send?->result())->toBe('404')
        ->and(InterviewSupplement::query()->count())->toBe(0)
        ->and(InterviewSupplementLink::query()->count())->toBe(0)
        ->and(EngineerLead::query()->count())->toBe(0);
});

test('[U2-14] 2人が同時に発行しても、出るのは1つで、もう片方は断られる', function () {
    $lead = EngineerLead::factory()->createOne();
    DB::beginTransaction();
    EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->sole();
    $issues = [SupplementLinkProcess::start('issue', ['lead' => $lead->id]), SupplementLinkProcess::start('issue', ['lead' => $lead->id])];
    expect(array_map(fn (SupplementLinkProcess $issue): bool => $issue->isBlocked(), $issues))->toBe([true, true]);
    DB::commit();

    expect(array_map(fn (SupplementLinkProcess $issue): string => $issue->result(), $issues))->toEqualCanonicalizing(['issued', 'refused'])
        ->and(InterviewSupplementLink::query()->count())->toBe(1);
});

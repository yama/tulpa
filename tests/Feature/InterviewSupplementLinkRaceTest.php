<?php

use App\Actions\CancelInterviewSupplementLink;
use App\Actions\DeleteEngineerLead;
use App\Actions\EraseInterviewSupplement;
use App\Actions\EraseLinkedInterviewSupplement;
use App\Actions\InterviewSupplementLinkRules;
use App\Actions\ReissueInterviewSupplementLink;
use App\Actions\SendInterviewSupplement;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\RegistrationForm;
use Tests\Support\SupplementLinkProcess;

// 面談の補足を書くリンクの操作が、ほかの操作と本当に重なったとき（ExecPlan 036 U2〜U4）。別のプロセスから要求を送り、行のロックを待たせる。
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

    $results = array_map(fn (SupplementLinkProcess $issue): string => $issue->result(), $issues);
    expect(array_map(strlen(...), $results))->toEqualCanonicalizing([40, strlen('refused')])
        ->and($results)->toContain('refused')
        ->and(InterviewSupplementLink::query()->count())->toBe(1);
});

/**
 * 見込みの行をロックして2つの操作を待たせ、ロックを放して同時に進ませた結果
 *
 * @param  array{string, array{token?: string, content?: string, lead?: int, stamp?: string, supplement?: int, actor?: int}}  $first
 * @param  array{string, array{token?: string, content?: string, lead?: int, stamp?: string, supplement?: int, actor?: int}}  $second
 * @return array{string, string}
 */
function linkRaceTogether(int $leadId, array $first, array $second): array
{
    DB::beginTransaction();
    EngineerLead::query()->whereKey($leadId)->lockForUpdate()->sole();
    $one = SupplementLinkProcess::start(...$first);
    expect($one->isBlocked())->toBeTrue();
    $two = SupplementLinkProcess::start(...$second);
    expect($two->isBlocked())->toBeTrue();
    DB::commit();

    return [$one->result(), $two->result()];
}

test('[U3-4] 送信と、取り消しか出し直しが同時に届くと、先に済んだほうが効き、どちらの順でも食い違わない', function (string $action, bool $isSendFirst) {
    $link = linkRaceLink();
    $send = ['send', ['token' => LINK_RACE_TOKEN, 'content' => '文']];
    $change = [$action, ['lead' => $link->engineer_lead_id, 'stamp' => $link->stamp()]];
    $results = $isSendFirst ? linkRaceTogether($link->engineer_lead_id, $send, $change) : array_reverse(linkRaceTogether($link->engineer_lead_id, $change, $send));
    [$sent, $changed] = $results;

    // 送信は、届いた（302）か、使えないリンク（404）のどちらかで、補足の数と合う。500 にならない
    expect($sent)->toBeIn(['302', '404'])
        ->and(InterviewSupplement::query()->count())->toBe($sent === '302' ? 1 : 0);
    if ($action === 'cancel') {
        expect($changed)->toBe('cancelled')->and(InterviewSupplementLink::query()->count())->toBe(0);
    } else {
        // 出し直しの後の通数は、前のリンクの送信を数えない
        expect(InterviewSupplementLink::query()->sole()->only(['token_hash', 'received_count']))->toBe(['token_hash' => InterviewSupplementLinkRules::hash($changed), 'received_count' => 0]);
    }
    // 済んだ後に、前のリンクでは増えない
    $count = InterviewSupplement::query()->count();
    expect(SupplementLinkProcess::start('send', ['token' => LINK_RACE_TOKEN, 'content' => '後の文'])->result())->toBe('404')
        ->and(InterviewSupplement::query()->count())->toBe($count);
})->with(['取り消し' => ['cancel'], '出し直し' => ['reissue']])->with(['送信が先に待つ' => [true], '送信が後に待つ' => [false]]);

test('[U3-4] 取り消しか出し直しの途中に送信が割り込むと、確定を待ってから 404 になり、補足は増えず、新しいリンクの通数も減らない', function (string $action) {
    $link = linkRaceLink();
    $lead = $link->engineerLead()->sole();
    $send = null;
    $isBlocked = null;
    // 操作が見込みの行をロックした直後に、送信を割り込ませる
    DB::listen(function ($query) use (&$send, &$isBlocked): void {
        if ($send === null && str_ends_with($query->sql, 'for update')) {
            $send = SupplementLinkProcess::start('send', ['token' => LINK_RACE_TOKEN, 'content' => '文']);
            $isBlocked = $send->isBlocked();
        }
    });
    if ($action === 'cancel') {
        app(CancelInterviewSupplementLink::class)->handle($lead);
    } else {
        app(ReissueInterviewSupplementLink::class)->handle($lead, $link->stamp());
    }

    expect($isBlocked)->toBeTrue()
        ->and($send?->result())->toBe('404')
        ->and(InterviewSupplement::query()->count())->toBe(0)
        ->and(InterviewSupplementLink::query()->pluck('received_count')->all())->toBe($action === 'cancel' ? [] : [0]);
})->with(['cancel', 'reissue']);

test('[U3-4] 送信の途中に取り消しか出し直しが割り込むと、送信の確定を待ち、届いた1通は残る', function (string $action) {
    $link = linkRaceLink();
    $change = null;
    $isBlocked = null;
    DB::listen(function ($query) use (&$change, &$isBlocked, $action, $link): void {
        if ($change === null && str_ends_with($query->sql, 'for update')) {
            $change = SupplementLinkProcess::start($action, ['lead' => $link->engineer_lead_id, 'stamp' => $link->stamp()]);
            $isBlocked = $change->isBlocked();
        }
    });
    app(SendInterviewSupplement::class)->handle(LINK_RACE_TOKEN, '文');

    expect($isBlocked)->toBeTrue();
    $result = (string) $change?->result();
    expect(InterviewSupplement::query()->count())->toBe(1);
    if ($action === 'cancel') {
        expect($result)->toBe('cancelled')->and(InterviewSupplementLink::query()->count())->toBe(0);
    } else {
        expect(InterviewSupplementLink::query()->sole()->only(['token_hash', 'received_count']))->toBe(['token_hash' => InterviewSupplementLinkRules::hash($result), 'received_count' => 0]);
    }
})->with(['cancel', 'reissue']);

test('[U3-3] 同じ画面から2人が同時に出し直しても、新しくなるのは1回だけで、出た1つのリンクは使える', function () {
    $link = linkRaceLink();
    $reissue = ['reissue', ['lead' => $link->engineer_lead_id, 'stamp' => $link->stamp()]];
    $results = linkRaceTogether($link->engineer_lead_id, $reissue, $reissue);
    $tokens = array_values(array_diff($results, ['refused']));

    expect($results)->toContain('refused')->and($tokens)->toHaveCount(1)
        ->and(InterviewSupplementLink::query()->sole()->token_hash)->toBe(InterviewSupplementLinkRules::hash($tokens[0] ?? ''));
});

test('[U3-4] 取り消しと出し直しが同時に届いても、500 にならず、取り消した後にリンクは残らない', function (string $first, string $second) {
    $link = linkRaceLink();
    $input = ['lead' => $link->engineer_lead_id, 'stamp' => $link->stamp()];
    $results = linkRaceTogether($link->engineer_lead_id, [$first, $input], [$second, $input]);

    expect($results)->toContain('cancelled')
        ->and(array_filter($results, fn (string $result): bool => str_starts_with($result, '結果なし')))->toBe([])
        ->and(InterviewSupplementLink::query()->count())->toBe(0);
})->with([['cancel', 'reissue'], ['reissue', 'cancel']]);

/**
 * 本文の消去と競わせる、リンクから届いた文と、消す人
 *
 * @return array{InterviewSupplement, User}
 */
function linkRaceErasable(): array
{
    $supplement = InterviewSupplement::factory()->for(linkRaceLink(1)->engineerLead()->sole())->fromLink()->createOne(['content' => '届いた文']);

    return [$supplement, User::factory()->agent()->createOne()];
}

/**
 * 今のプロセスで操作を始め、最初の行のロックを取った直後に、別のプロセスの操作を割り込ませる
 *
 * @param  array{supplement?: int, actor?: int, lead?: int, token?: string, content?: string}  $input
 * @param  Closure(): mixed  $handle
 * @return array{bool, string} 割り込んだ操作が待たされたかと、その結果
 */
function linkRaceInterrupt(string $action, array $input, Closure $handle): array
{
    $process = null;
    $isBlocked = false;
    DB::listen(function ($query) use (&$process, &$isBlocked, $action, $input): void {
        if ($process === null && str_ends_with($query->sql, 'for update')) {
            $process = SupplementLinkProcess::start($action, $input);
            $isBlocked = $process->isBlocked();
        }
    });
    $handle();

    return [$isBlocked, $process?->result() ?? '割り込んでいない'];
}

test('[U4-3] 本文を消す途中に正式登録が割り込むと、登録は消し終わるのを待つ。先に登録が済めば、消せず、本文は残る', function () {
    [$supplement, $actor] = linkRaceErasable();
    $kept = InterviewSupplement::factory()->for($supplement->engineerLead()->sole())->fromLink()->createOne(['content' => '残る文']);
    $user = User::factory()->engineerRoleOnly()->createOne();

    // 登録がまだ確定していない間に消しにいくと、確定を待つ
    DB::beginTransaction();
    DB::table('engineers')->insert(['user_id' => $user->id, 'engineer_lead_id' => $supplement->engineer_lead_id, 'created_at' => now(), 'updated_at' => now()]);
    $erase = SupplementLinkProcess::start('erase', ['lead' => $supplement->engineer_lead_id, 'supplement' => $kept->id, 'actor' => $actor->id]);
    expect($erase->isBlocked())->toBeTrue();
    DB::commit();
    expect($erase->result())->toBe('registered')->and($kept->refresh()->content)->toBe('残る文');
    DB::table('engineers')->delete();

    $result = linkRaceInterrupt('register', ['lead' => $supplement->engineer_lead_id, 'actor' => $user->id], fn () => (new EraseLinkedInterviewSupplement)->handle($actor, $supplement));
    expect($result)->toBe([true, 'registered'])->and($supplement->refresh()->isErased())->toBeTrue()->and($supplement->erased_by_user_id)->toBe($actor->id);
});

test('[U4-4] 2人が同時に消すと、片方だけが消し、消した人と日時は最初の人のまま', function () {
    [$supplement, $first] = linkRaceErasable();
    $actors = [$first->id, User::factory()->owner()->createOne()->id];
    $input = fn (int $actor): array => ['erase', ['lead' => $supplement->engineer_lead_id, 'supplement' => $supplement->id, 'actor' => $actor]];
    $results = linkRaceTogether($supplement->engineer_lead_id, $input($actors[0]), $input($actors[1]));

    expect($results)->toEqualCanonicalizing(['erased', 'already'])
        ->and($supplement->refresh()->erased_by_user_id)->toBe($actors[(int) array_search('erased', $results, true)])
        ->and($supplement->content)->toBeNull();
});

test('[U4-4] 本文の消去と見込みの削除が重なっても、500 にならず、後のほうが今の行を見る', function () {
    [$supplement, $actor] = linkRaceErasable();
    $input = ['lead' => $supplement->engineer_lead_id, 'supplement' => $supplement->id, 'actor' => $actor->id];
    // 削除の途中に消去が割り込む
    expect(linkRaceInterrupt('erase', $input, fn () => (new DeleteEngineerLead)->handle($actor, $supplement->engineerLead()->sole())))->toBe([true, 'missing'])
        ->and(InterviewSupplement::query()->count())->toBe(0);
});

test('[U4-4] 本文の消去の途中に見込みの削除が割り込むと、削除は待ってから、消した跡ごと消す', function () {
    [$supplement, $actor] = linkRaceErasable();
    $result = linkRaceInterrupt('delete', ['lead' => $supplement->engineer_lead_id, 'actor' => $actor->id], fn () => (new EraseLinkedInterviewSupplement)->handle($actor, $supplement));

    expect($result)->toBe([true, 'deleted'])->and(InterviewSupplement::query()->count())->toBe(0)->and(EngineerLead::query()->count())->toBe(0);
});

test('[U4-4] 本文の消去と送信が同時に届いても、どちらの順でも両方が済み、通数は戻らない', function (bool $isSendFirst) {
    [$supplement, $actor] = linkRaceErasable();
    $erase = ['erase', ['lead' => $supplement->engineer_lead_id, 'supplement' => $supplement->id, 'actor' => $actor->id]];
    $send = ['send', ['token' => LINK_RACE_TOKEN, 'content' => '新しい文']];
    $results = $isSendFirst ? linkRaceTogether($supplement->engineer_lead_id, $send, $erase) : linkRaceTogether($supplement->engineer_lead_id, $erase, $send);

    expect($results)->toEqualCanonicalizing(['302', 'erased'])
        ->and(InterviewSupplement::query()->orderBy('id')->pluck('content')->all())->toBe([null, '新しい文'])
        ->and(InterviewSupplementLink::query()->sole()->received_count)->toBe(2);
})->with([true, false]);

test('[U4-2] 本人が自分の補足を消す途中に、担当者がその番号を消しにいっても、本人の消した跡だけが残り、消した人は入らない', function () {
    [$linked, $actor] = linkRaceErasable();
    Engineer::factory()->createOne(['engineer_lead_id' => $linked->engineer_lead_id]);
    $own = InterviewSupplement::factory()->for($linked->engineerLead()->sole())->createOne();
    [, $result] = linkRaceInterrupt('erase', ['lead' => $own->engineer_lead_id, 'supplement' => $own->id, 'actor' => $actor->id], fn () => (new EraseInterviewSupplement)->handle($own));

    expect($result)->toBe('missing')
        ->and($own->refresh()->isErased())->toBeTrue()->and($own->erased_by_user_id)->toBeNull()
        ->and($linked->refresh()->content)->toBe('届いた文');
});

<?php

use App\Actions\InterviewSupplementLinkRules;
use App\Actions\InvitationRules;
use App\Actions\RegisterEngineerLead;
use App\Enums\EngineerLeadFileType;
use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use App\Enums\EngineerLeadStatus;
use App\Enums\InterviewReminderMode;
use App\Enums\InterviewSupplementSource;
use App\Enums\InvitationMailResult;
use App\Enums\InvitationType;
use App\Enums\PasswordResetEventType;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\Invitation;
use App\Models\PasswordResetEvent;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use App\Services\Demo\DemoSample;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\DemoData;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// デモのサンプルの、見込みエンジニアから招待まで（ExecPlan 040 U4）。件数と、操作（app/Actions）で作れる形になっていること

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
    Storage::fake(WorkReportFile::DISK);
});

/** 始める日。DemoSampleTest と同じ選び方（月初・月末・1月・うるう日・年末年始・祝日の一覧に無い年・深夜） */
const DEMO_LEAD_START_DAYS = [
    '例の値' => '2027-03-10 10:00:00', '元日' => '2027-01-01 00:00:00', '1月の末日' => '2027-01-31 23:59:59', '2月の末日' => '2027-02-28 12:00:00', 'うるう日' => '2028-02-29 09:00:00',
    '31日' => '2027-05-31 08:00:00', '月初' => '2027-07-01 00:00:01', '年末' => '2027-12-31 23:59:59', '祝日の一覧に無い年' => '2036-08-31 10:00:00',
    '日曜の月初の深夜' => '2027-08-01 23:59:59', '祝日' => '2027-05-03 00:00:00',
];

function demoLead(string $name): EngineerLead
{
    return EngineerLead::query()->where('name', $name)->sole();
}

test('[U4-1] いつ始めても、見込みエンジニア・面談・招待・記録の件数と内訳が、決めたとおりになる', function (string $now) {
    travelTo($now = CarbonImmutable::parse($now, 'Asia/Tokyo'));
    DemoData::start();
    $open = EngineerLead::query()->whereDoesntHave('engineer');
    $free = (clone $open)->whereDoesntHave('invitation');
    $mails = fn (EngineerLeadMailType $type, EngineerLeadMailResult $result): int => EngineerLeadMail::query()->where('type', $type)->where('result', $result)->count();

    expect([
        '見込み' => EngineerLead::query()->count(),
        '正式登録済み' => EngineerLead::query()->has('engineer')->count(),
        '初回連絡が未実施' => EngineerLead::query()->awaitingFirstContact()->count(),
        '初回連絡の日時が無い' => EngineerLead::query()->whereNull('first_contacted_at')->count(),
        '招待中' => (clone $open)->has('invitation')->count(),
        '今日の面談' => EngineerLead::query()->interviewOn($now)->count(),
        '継続フォロー' => (clone $free)->where('status', EngineerLeadStatus::FollowUp)->count(),
        '案件紹介可' => (clone $free)->where('status', EngineerLeadStatus::ReadyToIntroduce)->count(),
        '保留' => (clone $free)->where('status', EngineerLeadStatus::OnHold)->count(),
        '見送り' => (clone $free)->where('status', EngineerLeadStatus::NotPursued)->count(),
        '案内するエージェントの担当' => EngineerLead::query()->whereRelation('assignedAgent', 'email', DemoSample::email('agent', 1))->count(),
        '面談メモ' => InterviewNote::query()->count(),
        '本文を消した面談メモ' => InterviewNote::query()->whereNull('content')->whereNotNull('erased_at')->whereNotNull('erased_by_user_id')->count(),
        '片方だけ消した面談メモ' => InterviewNote::query()->whereRaw('(content is null) != (erased_at is not null) or (erased_at is null) != (erased_by_user_id is null)')->count(),
        '補足' => InterviewSupplement::query()->count(),
        'リンクからの補足' => InterviewSupplement::query()->where('source', InterviewSupplementSource::Link)->count(),
        '本文を消した補足' => InterviewSupplement::query()->whereNotNull('erased_at')->count(),
        '補足のリンク' => InterviewSupplementLink::query()->count(),
        'ファイル' => EngineerLeadFile::query()->count(),
        'エンジニアの招待' => Invitation::query()->where('type', InvitationType::Engineer)->count(),
        '担当者の招待' => Invitation::query()->where('type', InvitationType::ClientContact)->count(),
        'エージェントの招待' => Invitation::query()->where('type', InvitationType::Agent)->count(),
        '期限切れの招待' => Invitation::query()->where('expires_at', '<=', $now)->count(),
        '送った招待' => Invitation::query()->where('mail_result', InvitationMailResult::Sent)->count(),
        '送れなかった招待' => Invitation::query()->where('mail_result', InvitationMailResult::Failed)->count(),
        '記録の無い招待' => Invitation::query()->whereNull('mail_result')->whereNull('mail_recorded_at')->count(),
        'メールの記録' => EngineerLeadMail::query()->count(),
        '通知' => [$mails(EngineerLeadMailType::RegistrationNotice, EngineerLeadMailResult::Sent), $mails(EngineerLeadMailType::RegistrationNotice, EngineerLeadMailResult::Failed)],
        '受付完了' => [$mails(EngineerLeadMailType::RegistrationAcknowledgement, EngineerLeadMailResult::Sent), $mails(EngineerLeadMailType::RegistrationAcknowledgement, EngineerLeadMailResult::Failed)],
        'リマインダー' => [$mails(EngineerLeadMailType::InterviewReminderAgent, EngineerLeadMailResult::Sent), $mails(EngineerLeadMailType::InterviewReminderLead, EngineerLeadMailResult::Sent)],
        'いちばん新しい通知' => EngineerLeadMail::latestNotice()?->result,
        '再設定の記録' => PasswordResetEvent::query()->get()->countBy('user_id')->sortDesc()->values()->all(),
    ])->toBe([
        '見込み' => 50, '正式登録済み' => 24, '初回連絡が未実施' => 8, '初回連絡の日時が無い' => 8, '招待中' => 3, '今日の面談' => 2, '継続フォロー' => 5, '案件紹介可' => 4, '保留' => 2, '見送り' => 2, '案内するエージェントの担当' => 5,
        '面談メモ' => 25, '本文を消した面談メモ' => 1, '片方だけ消した面談メモ' => 0, '補足' => 12, 'リンクからの補足' => 4, '本文を消した補足' => 1, '補足のリンク' => 2, 'ファイル' => 6,
        'エンジニアの招待' => 5, '担当者の招待' => 2, 'エージェントの招待' => 1, '期限切れの招待' => 1, '送った招待' => 6, '送れなかった招待' => 1, '記録の無い招待' => 1,
        'メールの記録' => 104, '通知' => [49, 1], '受付完了' => [49, 1], 'リマインダー' => [3, 1], 'いちばん新しい通知' => EngineerLeadMailResult::Sent, '再設定の記録' => [4, 2],
    ]);
})->with(DEMO_LEAD_START_DAYS);

test('[U4-1] いつ始めても、見込みは、登録から正式登録までの順に進み、記録は、操作で作れる形になっている', function (string $now) {
    travelTo($now = CarbonImmutable::parse($now, 'Asia/Tokyo'));
    DemoData::start();
    $agents = User::query()->where('role', UserRole::Agent)->get()->keyBy('id');
    // 日時の並びを確かめる。同じか後に進み、今より後にならない
    $isInOrder = function (string $what, mixed ...$times) use ($now): void {
        $times = array_map(fn (mixed $time): string => $time instanceof DateTimeInterface ? $time->format('Y-m-d H:i:s') : throw new LogicException("日時が無い: {$what}"), [...$times, $now]);
        $sorted = $times;
        sort($sorted);
        expect($times)->toBe($sorted, $what);
    };

    $leads = EngineerLead::query()->with(['engineer.user', 'invitation', 'interviewNotes', 'interviewSupplements', 'interviewSupplementLink', 'mails'])->orderBy('id')->get();
    expect($leads->pluck('created_at')->all())->toEqual($leads->sortBy('created_at')->pluck('created_at')->all());
    foreach ($leads as $lead) {
        $agent = $lead->assigned_agent_id === null ? null : $agents->get($lead->assigned_agent_id);
        $isInOrder("{$lead->name} 登録", $lead->created_at, $lead->updated_at);
        expect($lead->consented_at?->toDateTimeString())->toBe($lead->created_at?->toDateTimeString())
            ->and($lead->consent_text)->not->toBe('')
            ->and($lead->first_contacted_at === null)->toBe($lead->first_contact_method === null);
        if ($agent !== null) {
            $isInOrder("{$lead->name} 担当", $agent->created_at, $lead->created_at);
        }
        if ($lead->first_contacted_at !== null) {
            $isInOrder("{$lead->name} 初回連絡", $lead->created_at, $lead->first_contacted_at);
            expect($lead->interview_scheduled_at?->gt($lead->first_contacted_at))->toBeTrue();
        }
        if ($lead->status !== null) {
            $isInOrder("{$lead->name} 判断", $lead->interview_scheduled_at, $lead->updated_at);
        }
        foreach ($lead->interviewNotes as $note) {
            $isInOrder("{$lead->name} メモ", $lead->interview_scheduled_at, $note->logged_at, $note->erased_at ?? $note->logged_at);
            expect($agents->has($note->author_user_id))->toBeTrue();
        }
        if ($lead->engineer !== null) {
            $isInOrder("{$lead->name} 正式登録", $lead->interview_scheduled_at, $lead->engineer->created_at);
            // 本人が、登録内容を見られ、補足を書ける条件
            expect([$lead->engineer->user?->name, $lead->engineer->user?->email])->toBe([$lead->name, $lead->email]);
        } else {
            expect($agent?->isDeactivated() ?? false)->toBeFalse();
        }
        foreach ($lead->interviewSupplements as $supplement) {
            $isLink = $supplement->isFromLink();
            expect($isLink)->toBe($lead->engineer === null);
            $isInOrder("{$lead->name} 補足", $isLink ? $lead->interviewSupplementLink?->created_at : $lead->engineer?->created_at, $supplement->logged_at, $supplement->erased_at ?? $supplement->logged_at);
            expect($supplement->erased_by_user_id !== null)->toBe($isLink && $supplement->isErased());
        }
        if (($link = $lead->interviewSupplementLink) !== null) {
            expect($link->received_count)->toBe($lead->interviewSupplements->count())
                ->and($link->expires_at->toDateTimeString())->toBe($link->created_at?->addDays(InterviewSupplementLinkRules::VALID_DAYS)->toDateTimeString())
                ->and($lead->interviewSupplements->max('logged_at'))->toBeLessThan($link->expires_at);
        }

        $types = $lead->mails->groupBy(fn (EngineerLeadMail $mail): string => $mail->type->value);
        foreach ([EngineerLeadMailType::RegistrationNotice, EngineerLeadMailType::RegistrationAcknowledgement] as $type) {
            $mail = $types->get($type->value)?->sole();
            expect([$mail?->recorded_at->toDateTimeString(), $mail?->sent_by_user_id, $mail?->interview_scheduled_at])->toBe([$lead->created_at?->toDateTimeString(), null, null]);
        }
        foreach ($lead->mails as $mail) {
            expect($mail->reason === null)->toBe($mail->result === EngineerLeadMailResult::Sent);
            if (! in_array($mail->type, EngineerLeadMailType::interviewReminders(), true)) {
                continue;
            }
            $scheduledAt = $lead->interview_scheduled_at ?? throw new LogicException('面談の無いリマインダー');
            $isInOrder("{$lead->name} リマインダー", $lead->first_contacted_at, $mail->recorded_at);
            expect($mail->interview_scheduled_at?->toDateTimeString())->toBe($scheduledAt->toDateTimeString())
                ->and($mail->type)->toBe($lead->reminder_mode->mailType());
            if ($scheduledAt->isSameDay($now)) {
                // 前日に、担当者が手で、担当者へ
                expect([$mail->recorded_at->toDateString(), $mail->sent_by_user_id, $mail->type])->toBe([$now->subDay()->toDateString(), $lead->assigned_agent_id, EngineerLeadMailType::InterviewReminderAgent]);
            } else {
                // 当日の朝に、自動で
                expect([$mail->recorded_at->format('Y-m-d H:i'), $mail->sent_by_user_id])->toBe([$scheduledAt->format('Y-m-d').' 08:00', null])->and($scheduledAt->lt($now))->toBeTrue();
            }
        }
    }
    expect($leads->where('reminder_mode', InterviewReminderMode::Lead)->count())->toBe(1);

    $mails = EngineerLeadMail::query()->orderBy('id')->pluck('recorded_at');
    expect($mails->all())->toEqual($mails->sort()->values()->all());
    $takenEmails = User::query()->pluck('email')->all();
    foreach (Invitation::query()->with(['engineerLead', 'clientContact'])->get() as $invitation) {
        $isInOrder("招待 {$invitation->name}", $invitation->engineerLead->updated_at ?? $invitation->clientContact->created_at ?? $invitation->created_at, $invitation->created_at, $invitation->mail_recorded_at ?? $invitation->created_at);
        $source = $invitation->engineerLead ?? $invitation->clientContact;
        expect($invitation->expires_at->toDateTimeString())->toBe($invitation->created_at?->addDays(InvitationRules::VALID_DAYS)->toDateTimeString())
            ->and(in_array($invitation->email, $takenEmails, true))->toBeFalse()
            ->and([$invitation->name, $invitation->email])->toBe([$source->name ?? $invitation->name, $source->email ?? $invitation->email])
            ->and($source === null && EngineerLead::query()->where('email', $invitation->email)->exists())->toBeFalse();
    }
    expect(Invitation::query()->whereHas('clientContact', fn ($contacts) => $contacts->whereNull('user_id')->where('is_active', true))->count())->toBe(2)
        ->and(ClientContact::query()->whereNull('user_id')->count())->toBe(7);

    foreach (PasswordResetEvent::query()->orderBy('id')->get()->groupBy('user_id') as $userId => $events) {
        $isInOrder('再設定', User::query()->findOrFail($userId)->created_at, ...$events->pluck('occurred_at')->all());
        expect($events->pluck('type')->all())->toBe($events->count() === 4
            ? [PasswordResetEventType::LinkRequested, PasswordResetEventType::LinkMailSent, PasswordResetEventType::Completed, PasswordResetEventType::NoticeMailSent]
            : [PasswordResetEventType::LinkIssued, PasswordResetEventType::Completed]);
    }
    // 1日の登録の上限（実際の登録で超えない数）にも当たらない
    expect(RegisterEngineerLead::hasReachedDailyLimit())->toBeFalse();
})->with(DEMO_LEAD_START_DAYS);

test('[U4-1] ダッシュボードに、初回連絡が未実施8人と今日の面談2人が出る。見込みの詳細に、送った内容・状態・メモ・補足・メールの記録・ファイルが出る', function () {
    DemoData::start();
    actingAs(User::query()->where('email', DemoSample::email('agent', 1))->sole());
    get('/agent')->assertOk()->assertSee('今日の面談')->assertSee('秋山 涼')->assertSee('永井 文乃')->assertSee('受付のメールを送れませんでした')
        ->assertViewHas('tasks', fn (array $tasks): bool => array_column($tasks, 'count', 'key') === ['today-interviews' => '2人', 'waiting-reports' => '8件', 'first-contacts' => '8人']);

    $lead = demoLead('川口 玲奈');
    get(route('agent.engineers.leads.show', $lead))->assertOk()
        ->assertSee($lead->email)->assertSee((string) $lead->skills)->assertSee((string) $lead->consent_text)->assertSee('継続フォロー')
        ->assertSee('運用の経験をもう少し聞きたい。')->assertSee('作ったシステムの運用も3年ほど')->assertSee('リンクから届いた文です。')->assertSee('送れなかった');
    get(route('agent.engineers.leads.show', demoLead('秋山 涼')))->assertOk()->assertSee('職務経歴書_秋山.pdf')->assertSee('面談のリマインダー');
    $file = get(route('agent.engineers.leads.file', demoLead('秋山 涼')))->assertOk();
    expect($file->streamedContent())->toStartWith('%PDF-1.4')->toContain('sample data');
    foreach (EngineerLeadFile::query()->get() as $stored) {
        $content = (string) Storage::disk(EngineerLeadFile::DISK)->get($stored->path);
        expect([strlen($content), $stored->type])->toBe([$stored->size, EngineerLeadFileType::Pdf])
            ->and((new finfo(FILEINFO_MIME_TYPE))->buffer($content))->toBe($stored->type->mimeType());
    }

    // 本人は、自分の登録内容と補足を見られる
    session()->invalidate();
    actingAs(User::query()->where('email', DemoSample::email('engineer', 1))->sole());
    get(route('engineer.profile.index'))->assertOk()->assertSee('面談で話した配送のシステムでは、画面の設計も担当していました。');
});

test('[U4-1][U4-2] 招待中の人は、画面から再発行と取り消しができる。再発行したリンクから登録した人も、リセットで消える', function () {
    Mail::fake();
    $owner = DemoData::owner();
    $before = DemoData::snapshot();
    DemoData::start($owner);
    actingAs($owner);
    $html = (string) get('/agent/engineers')->assertOk()->assertSee('（期限切れ）')->getContent();
    $expired = demoLead('大塚 隼人')->invitation ?? throw new LogicException('招待が無い');
    expect($html)->toContain(route('agent.engineers.invitations.reissue.store', $expired->uuid));

    $issued = (string) post(route('agent.engineers.invitations.reissue.store', $expired->uuid), ['version' => $expired->version])->assertOk()->getContent();
    $token = preg_match('#/invitations/([A-Za-z0-9]{40})#', $issued, $matches) === 1 ? $matches[1] : throw new LogicException('登録リンクが無い');
    $cancelled = demoLead('飯田 亜美')->invitation ?? throw new LogicException('招待が無い');
    delete(route('agent.engineers.invitations.destroy', $cancelled->uuid), ['version' => $cancelled->version])->assertSessionHasNoErrors();
    expect(Invitation::query()->whereKey($cancelled->id)->exists())->toBeFalse();

    session()->invalidate();
    Auth::forgetGuards();
    get("/invitations/{$token}")->assertOk();
    post("/invitations/{$token}", ['name' => '大塚 隼人', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'])->assertSessionHasNoErrors()->assertRedirect();
    expect(demoLead('大塚 隼人')->engineer()->exists())->toBeTrue();

    session()->invalidate();
    actingAs($owner);
    delete('/owner/demo', ['confirmed' => '1', 'seen' => DemoData::seen($owner)])->assertRedirect('/agent');
    expect(DemoData::snapshot())->toBe($before)->and(Storage::disk(EngineerLeadFile::DISK)->allFiles())->toBe([]);
    Mail::assertNothingOutgoing();
});

test('[U4-2] サンプルの招待と補足のリンクの元の値は、DB・ログ・画面のどこにも無い', function () {
    $owner = DemoData::owner();
    $made = [];
    Str::createRandomStringsUsing(function (int $length) use (&$made): string {
        return $made[] = substr(bin2hex(random_bytes(max(1, $length))), 0, $length);
    });
    $seen = '';
    Log::listen(function (MessageLogged $log) use (&$seen): void {
        $seen .= json_encode([$log->message, $log->context], JSON_THROW_ON_ERROR);
    });
    try {
        actingAs($owner);
        $seen .= post('/owner/demo')->assertRedirect('/owner/demo')->getContent();
    } finally {
        Str::createRandomStringsNormally();
    }

    $hashes = [...Invitation::query()->get()->map(fn (Invitation $invitation): string => $invitation->token_hash), ...InterviewSupplementLink::query()->get()->map(fn (InterviewSupplementLink $link): string => $link->token_hash)];
    $tokens = array_values(array_filter($made, fn (string $value): bool => in_array(hash('sha256', $value), $hashes, true)));
    $seen .= json_encode(DemoData::snapshot(), JSON_THROW_ON_ERROR);
    $urls = ['/owner/demo', '/agent', '/agent/engineers', '/owner/agents', ...EngineerLead::query()->has('invitation')->orHas('interviewSupplementLink')->get()->map(fn (EngineerLead $lead): string => route('agent.engineers.leads.show', $lead)),
        ...ClientContact::query()->has('invitation')->get()->map(fn (ClientContact $contact): string => route('agent.clients.show', $contact->client_id))];
    foreach ($urls as $url) {
        $seen .= get($url)->assertOk()->getContent();
    }

    // 失敗したときの出力に値を出さないよう、数だけを比べる
    expect(count($tokens))->toBe(10)
        ->and(count(array_unique($hashes)))->toBe(10)
        ->and(count(array_filter($tokens, fn (string $token): bool => str_contains($seen, $token))))->toBe(0);
});

test('[U4-3] サンプルの全部のエンジニア・見込み・クライアント・案件・契約・稼働報告の詳細が、見てよいロールで開く', function () {
    DemoData::start();
    $url = fn (string $route, Builder $query): array => $query->get(['id'])->map(fn (Model $row): string => route($route, $row))->values()->all();
    $opened = function (array $urls): int {
        foreach ($urls as $each) {
            get(is_string($each) ? $each : throw new LogicException('URL でない'))->assertOk();
        }

        return count($urls);
    };
    $month = fn (WorkReport $report): array => ['contract' => $report->contract_id, 'month' => $report->target_month->format('Y-m')];

    actingAs(User::query()->where('email', DemoSample::email('agent', 1))->sole());
    expect([
        $opened($url('agent.engineers.show', Engineer::query())), $opened($url('agent.engineers.leads.show', EngineerLead::query())), $opened($url('agent.clients.show', Client::query())),
        $opened($url('agent.clients.projects.show', Project::query())), $opened($url('agent.clients.contracts.show', Contract::query())),
        $opened(WorkReport::query()->get()->map(fn (WorkReport $report): string => route('agent.clients.contracts.work-reports.show', $month($report)))->all()),
    ])->toBe([40, 50, 18, 40, 64, 262]);

    session()->invalidate();
    actingAs($user = User::query()->where('email', DemoSample::email('engineer', 1))->sole());
    $own = Contract::query()->whereRelation('engineer', 'user_id', $user->id)->whereNot('contract_party_type', 'agent_client');
    expect($opened($url('engineer.contracts.show', clone $own)))->toBeGreaterThanOrEqual(2)
        ->and($opened(WorkReport::query()->whereIn('contract_id', (clone $own)->select('id'))->get()->map(fn (WorkReport $report): string => route('engineer.contracts.work-reports.show', $month($report)))->all()))->toBeGreaterThanOrEqual(12);

    session()->invalidate();
    actingAs($user = User::query()->where('email', DemoSample::email('client', 1))->sole());
    $clientId = ClientContact::query()->whereBelongsTo($user)->sole()->client_id;
    expect($opened(WorkReport::query()->whereRelation('contract.project', 'client_id', $clientId)->get()->map(fn (WorkReport $report): string => route('client.work-reports.show', $report))->all()))->toBeGreaterThanOrEqual(14);
});

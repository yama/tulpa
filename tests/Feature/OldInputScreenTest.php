<?php

use App\Actions\CorrectWorkRecord;
use App\Actions\InviteEngineer;
use App\Exceptions\UnusableResetLinkException;
use App\Http\Controllers\Agent\EngineerInvitationController;
use App\Http\Requests\EngineerRegistrationRequest;
use App\Http\Requests\IssuePasswordResetLinkRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\ReissueInvitationRequest;
use App\Http\Requests\ReviewWorkReportRequest;
use App\Http\Requests\SkillSheetRequest;
use App\Http\Requests\WorkReportFileRequest;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewNote;
use App\Models\InterviewSupplement;
use App\Models\InterviewSupplementLink;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\View\ReturnsToOwnScreen;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\FirstOwnerFile;
use Tests\Support\InviteForm;
use Tests\Support\OldInputScreens;
use Tests\Support\OpenedRows;
use Tests\Support\RegistrationForm;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\flushSession;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;
use function Pest\Laravel\withSession;

// 入力の誤りで戻る前に、別のタブで別の人・契約・月の画面を開いても、前の入力がそこに出ないこと（App\View\OldInputScreen）。
// 見込みエンジニアの担当者と初回連絡の画面は EngineerLeadContactTest、招待の画面は EngineerLeadInvitationTest

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-10 20:00:00', 'Asia/Tokyo')));

/** 操作が規則に反すると断る入力でも、検査は通る形の契約の条件 */
const OLD_INPUT_TERMS = ['rate' => '510000', 'settlement_min' => '', 'settlement_max' => '', 'payment_terms_days' => '10'];

test('契約の誤りで戻る前に別の契約の画面を開いても、前の入力と誤りの文は出ず、元の画面には残る', function (Closure $arrange) {
    /** @var Closure(): array{string, string, string, array<string, string>, string, list<string>} $arrange */
    actingAs(User::factory()->agent()->createOne());
    OldInputScreens::assertKeptOnlyOn(...$arrange());
})->with([
    '条件の変更、入力の検査' => [fn (): array => oldInputTerms(['start_date' => '2027-03-01', 'rate' => ''], '単価を入力してください。')],
    '条件の変更、操作の拒否' => [fn (): array => oldInputTerms(['start_date' => '2027-03-02'], '条件を変える日（新しい条件の開始日）は、毎月1日にしてください。')],
    '途中終了、入力の検査' => [fn (): array => oldInputEarlyEnd('2027/06/30', '途中終了の日は日付（例: 2027-04-01）で入力してください。')],
    '途中終了、操作の拒否' => [fn (): array => oldInputEarlyEnd('2027-12-31', '途中終了の日は、今の終了日より前の日にしてください。')],
    '登録、入力の検査' => [fn (): array => oldInputNewContract(['rate' => ''], '単価を入力してください。')],
    '登録、操作の拒否' => [fn (): array => oldInputNewContract(['end_date' => '2027-01-31'], '終了日が開始日より前です。終了日は開始日以降の日にしてください。')],
    '開始前の修正、入力の検査' => [fn (): array => oldInputCorrection(['rate' => ''], '単価を入力してください。')],
    '開始前の修正、操作の拒否' => [fn (): array => oldInputCorrection(['end_date' => '2027-01-31'], '終了日が開始日より前です。終了日は開始日以降の日にしてください。')],
]);

/**
 * @param  array<string, string>  $input
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputTerms(array $input, string $message): array
{
    [$contract, $other] = Contract::factory()->count(2)->create();
    $url = "/agent/contracts/{$contract->id}/terms";

    return [$url, 'PUT', $url, [...OLD_INPUT_TERMS, 'end_date' => '2027-06-30', ...$input], $message, [
        "/agent/contracts/{$other->id}/terms", "/agent/contracts/{$other->id}/early-end", "/agent/contracts/{$contract->id}/early-end",
    ]];
}

/**
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputEarlyEnd(string $endDate, string $message): array
{
    [$contract, $other] = Contract::factory()->count(2)->create();
    $url = "/agent/contracts/{$contract->id}/early-end";

    return [$url, 'PUT', $url, ['end_date' => $endDate, ...OpenedRows::field($contract)], $message, [
        "/agent/contracts/{$other->id}/early-end", "/agent/contracts/{$other->id}/terms", "/agent/contracts/{$contract->id}/terms",
    ]];
}

/**
 * @param  array<string, string>  $input
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputNewContract(array $input, string $message): array
{
    [$project, $other] = Project::factory()->count(2)->create();
    $future = Contract::factory()->createOne(['start_date' => '2027-05-01']);

    return ["/agent/projects/{$project->id}/contracts/create", 'POST', "/agent/projects/{$project->id}/contracts", [
        ...OLD_INPUT_TERMS, 'engineer_id' => (string) $future->engineer_id, 'contract_party_type' => 'agent_client',
        'start_date' => '2027-04-01', 'end_date' => '2027-06-30', ...$input,
    ], $message, ["/agent/projects/{$other->id}/contracts/create", "/agent/contracts/{$future->id}/edit"]];
}

/**
 * @param  array<string, string>  $input
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputCorrection(array $input, string $message): array
{
    [$contract, $other] = Contract::factory()->count(2)->create(['start_date' => '2027-05-01']);

    return ["/agent/contracts/{$contract->id}/edit", 'PUT', "/agent/contracts/{$contract->id}", [
        ...OLD_INPUT_TERMS, 'project_id' => (string) $contract->project_id, 'engineer_id' => (string) $contract->engineer_id,
        'contract_party_type' => 'agent_client', 'start_date' => '2027-04-01', 'end_date' => '2027-06-30', ...$input,
    ], $message, ["/agent/contracts/{$other->id}/edit", "/agent/projects/{$contract->project_id}/contracts/create"]];
}

// ---- reports

test('差戻しの誤りで戻る前に別の稼働報告を開いても、前のコメントと誤りの文は出ず、元の画面には残る', function (bool $isAgent, array $input, string $message) {
    /** @var array<string, string> $input */
    $client = Client::factory()->createOne();
    [$report, $other] = WorkReport::factory()->count(2)
        ->create(['contract_id' => fn (): int => Contract::factory()->for(Project::factory()->for($client))->createOne()->id]);
    $user = $isAgent ? User::factory()->agent()->createOne() : User::factory()->clientContact()->createOne();
    $isAgent || ClientContact::factory()->for($client)->for($user)->createOne();
    actingAs($user);
    $screen = fn (WorkReport $report): string => $isAgent
        ? "/agent/contracts/{$report->contract_id}/work-reports/2027-01"
        : "/client/work-reports/{$report->id}";

    OldInputScreens::assertKeptOnlyOn($screen($report), 'POST', ($isAgent ? '/agent' : '/client')."/work-reports/{$report->id}/return", $input, $message, [$screen($other)]);
})->with(['エージェント' => [true], 'クライアント担当者' => [false]])->with([
    '入力の検査' => [['comment' => str_repeat('長', 16001)], '差戻しのコメントは 16000 文字以内で入力してください。'],
    '操作の拒否' => [['comment' => '前のコメント', ReviewWorkReportRequest::OPENED_KEY => 'old'], '画面を開いた後に、この稼働報告が変わっています。今の内容を確かめて、もう一度操作してください。'],
]);

test('ファイルでの提出の誤りで戻る前に別の契約や月の画面を開いても、前の合計と誤りの文は出ず、元の画面には残る', function (bool $isRefusedByAction, string $message) {
    travelTo(CarbonImmutable::parse('2027-03-10 20:00:00', 'Asia/Tokyo'));
    $engineer = Engineer::factory()->createOne();
    [$contract, $other] = Contract::factory()->for($engineer)->count(2)->create();
    actingAs($engineer->user()->sole());
    $url = "/engineer/contracts/{$contract->id}/work-report-files/2027-01";

    OldInputScreens::assertKeptOnlyOn($url, 'POST', $url, [
        'hours' => '111', 'minutes' => $isRefusedByAction ? '5' : '99', WorkReportFileRequest::OPENED_KEY => 'old',
        'file' => WorkReportUploads::upload('1月.pdf', WorkReportUploads::pdf()),
    ], $message, ["/engineer/contracts/{$other->id}/work-report-files/2027-01", "/engineer/contracts/{$contract->id}/work-report-files/2027-02"]);
})->with([
    '入力の検査' => [false, '報告の合計（分）は 59 以下で入力してください。'],
    '操作の拒否' => [true, '画面を開いた後に、この月の稼働記録が変わっています。今の内容を確かめて、もう一度提出してください。'],
]);

// ---- clients

test('クライアントと案件の誤りで戻る前に別のクライアントや案件の画面を開いても、前の入力と誤りの文は出ず、元の画面には残る', function (Closure $arrange) {
    /** @var Closure(): array{string, string, string, array<string, string>, string, list<string>} $arrange */
    actingAs(User::factory()->agent()->createOne());
    OldInputScreens::assertKeptOnlyOn(...$arrange());
})->with([
    'クライアントの登録' => [fn (): array => oldInputClient(null)],
    'クライアントの編集' => [fn (): array => oldInputClient(Client::factory()->createOne())],
    '案件の登録' => [fn (): array => oldInputProject(false)],
    '案件の編集' => [fn (): array => oldInputProject(true)],
]);

/**
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputClient(?Client $client): array
{
    $other = Client::factory()->createOne();
    $input = ['name' => '', 'address' => '前の住所', 'notes' => '前のメモ'];

    return $client === null
        ? ['/agent/clients/create', 'POST', '/agent/clients', $input, 'クライアント名を入力してください。', ["/agent/clients/{$other->id}/edit"]]
        : ["/agent/clients/{$client->id}/edit", 'PUT', "/agent/clients/{$client->id}", $input, 'クライアント名を入力してください。', ["/agent/clients/{$other->id}/edit", '/agent/clients/create']];
}

/**
 * @return array{string, string, string, array<string, string>, string, list<string>}
 */
function oldInputProject(bool $isEdit): array
{
    [$project, $other] = Project::factory()->count(2)->create();
    $input = ['title' => '', 'description' => '前の概要', 'skills' => '', 'rate_min' => '1', 'rate_max' => '2', 'location' => '前の勤務地', 'utilization_rate' => '', 'commercial_flow' => '前の商流', 'status' => ''];
    [$screen, $method, $action] = $isEdit
        ? ["/agent/projects/{$project->id}/edit", 'PUT', "/agent/projects/{$project->id}"]
        : ["/agent/clients/{$project->client_id}/projects/create", 'POST', "/agent/clients/{$project->client_id}/projects"];

    return [$screen, $method, $action, $input, '案件名を入力してください。', ["/agent/projects/{$other->id}/edit", "/agent/clients/{$other->client_id}/projects/create"]];
}

// ---- records

test('稼働記録の誤りで戻る前に別の記録の画面を開いても、前の入力と誤りの文は出ず、元の画面には残る', function (string $from, array $input, string $message) {
    /** @var array<string, string> $input */
    $engineer = Engineer::factory()->createOne();
    $contracts = Contract::factory()->for($engineer)->count(2)->create();
    $record = fn (int $contract, string $date): WorkRecord => WorkRecord::factory()->createOne(['contract_id' => $contracts[$contract]->id, 'work_date' => $date]);
    $open = fn (int $contract): WorkRecord => WorkRecord::factory()->inProgress()->createOne(['contract_id' => $contracts[$contract]->id, 'work_date' => '2027-02-10', 'start_time' => '13:00:00']);
    [$edited, $otherEdited, $closed, $otherClosed] = [$record(0, '2027-02-01'), $record(1, '2027-02-02'), $open(0), $open(1)];
    actingAs($engineer->user()->sole());
    $screens = [
        'create' => ['/engineer/work-records/create', 'POST', '/engineer/work-records'],
        'edit' => ["/engineer/work-records/{$edited->id}/edit", 'PUT', "/engineer/work-records/{$edited->id}"],
        'close' => ["/engineer/work-records/{$closed->id}/close", 'PUT', "/engineer/work-records/{$closed->id}/close"],
    ];
    $others = array_diff(['/engineer/work-records/create', "/engineer/work-records/{$otherEdited->id}/edit", "/engineer/work-records/{$otherClosed->id}/close"], [$screens[$from][0]]);
    if ($from !== 'close') {
        $input = ['contract_id' => (string) $contracts[0]->id, ...$input];
    }
    if ($from === 'edit') {
        $input['opened_values'] = OldInputScreens::shown($screens['edit'][0])[0]['opened_values'];
    }

    OldInputScreens::assertKeptOnlyOn(...[...$screens[$from], $input, $message, array_values($others)]);
})->with([
    '足す、入力の検査' => ['create', ['work_date' => '2027-02-03', 'start_time' => '9時', 'end_time' => '11:00'], '作業開始は時刻（例: 09:00）で入力してください。'],
    '足す、操作の拒否' => ['create', ['work_date' => '2027-02-03', 'start_time' => '09:00', 'end_time' => '08:00'], '作業終了が作業開始より前です。作業開始と同じか、それより後の時刻にしてください。'],
    '直す、入力の検査' => ['edit', ['work_date' => '2027-02-01', 'start_time' => '09:00', 'end_time' => '11:00', 'reason' => ''], CorrectWorkRecord::REASON_REQUIRED],
    '直す、操作の拒否' => ['edit', ['work_date' => '2027-02-01', 'start_time' => '09:00', 'end_time' => '08:00', 'reason' => '前の理由'], '作業終了が作業開始より前です。作業開始と同じか、それより後の時刻にしてください。'],
    '作業終了、入力の検査' => ['close', ['end_time' => '15時'], '作業終了は時刻（例: 09:00）で入力してください。'],
    '作業終了、操作の拒否' => ['close', ['end_time' => '12:00'], '作業終了が作業開始より前です。作業開始と同じか、それより後の時刻にしてください。'],
]);

test('登録の誤りで戻る前に別の登録リンクを開いても、前の人の氏名と誤りの文は出ず、元の画面には残る', function () {
    [$invited, $other] = [str_repeat('a', 43), str_repeat('b', 43)];
    Invitation::factory()->withToken($invited)->createOne(['name' => '佐藤 次郎']);
    Invitation::factory()->withToken($other)->createOne(['name' => '鈴木 三郎']);

    OldInputScreens::assertKeptOnlyOn("/invitations/{$invited}", 'POST', "/invitations/{$invited}", ['name' => '直した 氏名'], 'パスワードを入力してください。', ["/invitations/{$other}"]);
});

test('パスワードの決め直しの誤りで戻る前に別の再設定リンクを開いても、前のメールアドレスと誤りの文は出ず、元の画面には残る', function () {
    [$link, $other] = [str_repeat('a', 64), str_repeat('b', 64)];

    OldInputScreens::assertKeptOnlyOn("/reset-password/{$link}", 'POST', "/reset-password/{$link}", ['email' => 'hanako@example.com'], '新しいパスワードを入力してください。', ["/reset-password/{$other}"]);

    // 操作の拒否。パスワードの欄は、送った画面にも戻さない
    $usual = OldInputScreens::shown("/reset-password/{$other}");
    $submit = fn () => post("/reset-password/{$link}", ['email' => 'hanako@example.com', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'])->assertRedirect("/reset-password/{$link}");
    $submit();
    expect(OldInputScreens::shown("/reset-password/{$other}"))->toBe($usual);
    $submit();
    expect(OldInputScreens::shown("/reset-password/{$link}"))
        ->toBe([['email' => 'hanako@example.com', 'password' => '', 'password_confirmation' => ''], [UnusableResetLinkException::MESSAGE]]);
});

test('最初のオーナーを作る画面と登録リンクの画面は、一方の誤りで戻る前に他方を開いても、前の入力と誤りの文が出ず、元の画面には残る', function (bool $isFirstOwner) {
    FirstOwnerFile::put();
    Invitation::factory()->withToken($invited = str_repeat('a', 43))->createOne(['name' => '佐藤 次郎']);
    $link = "/invitations/{$invited}";

    $isFirstOwner
        ? OldInputScreens::assertKeptOnlyOn('/first-owner', 'POST', '/first-owner', ['name' => '高橋 花子', 'email' => 'takahashi@example.net', 'passphrase' => FirstOwnerFile::VALUE], 'パスワードを入力してください。', [$link], ['passphrase'])
        : OldInputScreens::assertKeptOnlyOn($link, 'POST', $link, ['name' => '直した 氏名'], 'パスワードを入力してください。', ['/first-owner']);
})->with(['最初のオーナーを作る画面の誤り' => [true], '登録リンクの画面の誤り' => [false]]);

// ---- contacts

test('担当者の招待の誤りで戻る前に別の担当者や別の会社の招待の画面を開いても、前の入力と誤りの文は出ず、元の画面には残る', function (bool $isExisting, string $email, string $message) {
    actingAs(User::factory()->agent()->createOne());
    Invitation::factory()->createOne(['email' => 'invited@example.com']);
    [$contact, $other] = ClientContact::factory()->count(2)->create();
    $colleague = ClientContact::factory()->createOne(['client_id' => $contact->client_id]);
    $new = fn (ClientContact $contact): string => "/agent/clients/{$contact->client_id}/contacts/invitations/create";
    $existing = fn (ClientContact $contact): string => "/agent/client-contacts/{$contact->id}/invitations/create";
    $screen = $isExisting ? $existing($contact) : $new($contact);

    OldInputScreens::assertKeptOnlyOn($screen, 'POST', $screen, ['name' => '前の 入力', 'email' => $email, ...InviteForm::key(get($screen)->assertOk())], $message, [
        $existing($other), $existing($colleague), $new($other), $isExisting ? $new($contact) : $existing($contact),
    ]);
})->with(['新しい担当者' => [false], '既にいる担当者' => [true]])->with([
    '入力の検査' => ['not-an-address', 'メールアドレスの形が正しくありません。'],
    '操作の拒否' => ['invited@example.com', InviteEngineer::INVITED],
]);

// ---- agents

test('エージェントの招待の誤りで戻る前に別の招待の画面を開いても、前の入力と誤りの文は出ず、元の画面には残る', function (string $email, string $message) {
    actingAs(User::factory()->owner()->createOne());
    Invitation::factory()->createOne(['email' => 'invited@example.com']);
    $screen = '/owner/agents/invitations/create';
    $contact = ClientContact::factory()->createOne();

    OldInputScreens::assertKeptOnlyOn($screen, 'POST', $screen, ['name' => '前の 入力', 'email' => $email, ...InviteForm::key(get($screen)->assertOk())], $message, [
        '/agent/engineers/invitations/create', "/agent/clients/{$contact->client_id}/contacts/invitations/create", "/agent/client-contacts/{$contact->id}/invitations/create",
    ]);
})->with([
    '入力の検査' => ['not-an-address', 'メールアドレスの形が正しくありません。'],
    '操作の拒否' => ['invited@example.com', InviteEngineer::INVITED],
]);

test('ほかの招待の誤りで戻る前にエージェントの招待の画面を開いても、前の入力と誤りの文は出ず、元の画面には残る', function (string $email, string $message) {
    actingAs(User::factory()->owner()->createOne());
    Invitation::factory()->createOne(['email' => 'invited@example.com']);
    $screen = '/agent/engineers/invitations/create';

    OldInputScreens::assertKeptOnlyOn($screen, 'POST', $screen, ['name' => '前の 入力', 'email' => $email, ...InviteForm::key(get($screen)->assertOk())], $message, ['/owner/agents/invitations/create']);
})->with([
    '入力の検査' => ['not-an-address', 'メールアドレスの形が正しくありません。'],
    '操作の拒否' => ['invited@example.com', InviteEngineer::INVITED],
]);

test('エージェントの登録の誤りで戻る前に別の登録リンクを開いても、前の人の氏名と誤りの文は出ず、元の画面には残る', function () {
    [$agent, $otherAgent, $engineer] = [str_repeat('a', 43), str_repeat('b', 43), str_repeat('c', 43)];
    Invitation::factory()->forAgent()->withToken($agent)->createOne(['name' => '佐藤 次郎']);
    Invitation::factory()->forAgent()->withToken($otherAgent)->createOne(['name' => '鈴木 三郎']);
    Invitation::factory()->withToken($engineer)->createOne(['name' => '田中 四郎']);

    OldInputScreens::assertKeptOnlyOn("/invitations/{$agent}", 'POST', "/invitations/{$agent}", ['name' => '直した 氏名'], 'パスワードを入力してください。', ["/invitations/{$otherAgent}", "/invitations/{$engineer}"]);
});

// ---- engineer leads

test('見込みエンジニアの面談・期日・面談メモの誤りで戻る前に別の見込みや別の画面を開いても、前の入力と誤りの文は出ず、元の画面には残る', function (string $screen, string $method, array $input, string $message) {
    /** @var array<string, string> $input */
    actingAs(User::factory()->agent()->createOne());
    [$url, $others] = oldInputLeadScreens($screen);

    OldInputScreens::assertKeptOnlyOn($url, $method, str_replace('/create', '', $url), $input, $message, $others);
})->with([
    '面談' => ['interview', 'PUT', ['opened_interview' => 'old', 'interview_candidates' => '前の人の候補', 'interview_scheduled_at' => 'x'], '面談の確定日時は日付と時刻（例: 2027-04-01 09:00）で入力してください。'],
    '期日' => ['next-action', 'PUT', ['opened_next_action' => 'old', 'next_action_on' => 'x'], '次のアクション期日は日付（例: 2027-04-01）で入力してください。'],
    '面談メモ' => ['interview-notes/create', 'POST', ['content' => str_repeat('長', 5001)], '面談メモは 5000 文字以内で入力してください。'],
]);

// 誤りになる状態と送り方は選択肢に無く、欄に戻せない（今の状態で開く）ので、上の「入力が残る」の代わりに、誤りの文だけを見る
test('見込みエンジニアの状態・リマインダーの送り方の誤りで戻る前に別の見込みや別の画面を開いても、誤りの文は出ず、元の画面には残る', function (string $screen, array $input, string $message) {
    actingAs(User::factory()->agent()->createOne());
    [$url, $others] = oldInputLeadScreens($screen);

    foreach ($others as $other) {
        $usual = OldInputScreens::shown($other);
        put($url, $input)->assertRedirect($url);
        expect(OldInputScreens::shown($other))->toBe($usual, $other);
    }
    put($url, $input)->assertRedirect($url);
    expect(OldInputScreens::shown($url)[1])->toBe([$message]);
})->with([
    '状態' => ['state', ['opened_status' => 'old', 'status' => 'x'], '状態は、選択肢から選んでください。'],
    'リマインダーの送り方' => ['interview-reminder/mode', ['opened_reminder_mode' => 'old', 'reminder_mode' => 'x'], 'リマインダーの送り方は、選択肢から選んでください。'],
]);

/**
 * 見込みエンジニアの1つの画面と、その間に開く画面（別の見込みの同じ画面を含む全部と、同じ見込みのほかの画面）
 *
 * @return array{string, list<string>}
 */
function oldInputLeadScreens(string $screen): array
{
    [$lead, $other] = EngineerLead::factory()->count(2)->create();
    $others = [];
    foreach (['', '/state', '/interview', '/interview-reminder/mode', '/next-action', '/interview-notes/create', '/first-contact', '/invitations/create'] as $name) {
        $others[] = "/agent/engineer-leads/{$other->id}{$name}";
        if ($name !== "/{$screen}") {
            $others[] = "/agent/engineer-leads/{$lead->id}{$name}";
        }
    }

    return ["/agent/engineer-leads/{$lead->id}/{$screen}", $others];
}

// ---- without input

test('何も無い送信の誤りで戻る前に別の契約の画面を開いても、誤りの文は出ず、元の画面には残る', function () {
    actingAs(User::factory()->agent()->createOne());
    [$screen, $other] = Contract::factory()->count(2)->create()->map(fn (Contract $contract): string => "/agent/contracts/{$contract->id}/early-end")->all();
    $usual = OldInputScreens::shown($other);

    put($screen)->assertRedirect($screen);
    expect(OldInputScreens::shown($other))->toBe($usual);

    put($screen)->assertRedirect($screen);
    expect(OldInputScreens::shown($screen)[1])->toBe(['途中終了の日を入力してください。']);
});

test('入力を伴わない誤りの文は、送った画面と違う画面へ戻っても出る', function () {
    actingAs(User::factory()->agent()->createOne());
    $lead = '/agent/engineer-leads/'.EngineerLead::factory()->createOne()->id;

    post("{$lead}/invitations/create", ['name' => '佐藤 次郎', 'email' => 'jiro@example.com', 'form_key' => 'used'])->assertRedirect($lead);
    expect(OldInputScreens::shown($lead)[1])->toBe([EngineerInvitationController::RESENT]);
});

// ---- guard

/** 別の画面の入力を捨てなくてよいか、欄の無い画面と、その理由 */
const OLD_INPUT_EXEMPT_ROUTES = [
    'login' => '本人が打つ、ログインの欄だけ',
    'first-owner.create' => 'オーナーがいない間だけ開ける。下のテストはオーナーのいる DB で見るので、専用のテストで見る',
    'engineer-registration.create' => '登録する相手を選ばない1つの画面。欄の値は、送る前に本人が見る',
    'engineer.profile.create' => '本人の1件だけの画面。ほかの画面の入力は、自分の印で見分けて捨てる（ProfileController）',
    'engineer.profile.edit' => '本人の1件だけの画面。ほかの画面の入力は、自分の印で見分けて捨てる（ProfileController）',
    'engineer.work-records.start.create' => '契約を選ぶボタンだけで、打つ欄が無い',
    'engineer.work-records.end.create' => '記録を選ぶボタンだけで、打つ欄が無い',
    'home' => '入口へ送るだけ',
    'engineer-registration.received' => '欄が無く、送った直後だけ開ける',
    'interview-supplement-links.received' => '同上',
    'agent.clients.contracts.work-reports.files.show' => 'ファイルの取り出し',
    'agent.engineers.leads.file' => 'ファイルの取り出し',
    'engineer.contracts.work-reports.file' => 'ファイルの取り出し',
    'client.work-reports.file' => 'ファイルの取り出し',
    'manifest' => '画面でない',
    'up' => '画面でない（動いているかの確認）',
];

/** 開いても、打つ欄も選ぶ欄も無い画面と、その理由。欄を足したら、ここから外す */
const OLD_INPUT_SCREENS_WITHOUT_FIELDS = [
    'agent.dashboard' => '見るだけ',
    'agent.clients.index' => '見るだけ',
    'agent.clients.show' => 'リンクと、担当者の操作のボタンだけ。招待中の担当者がいると出る隠した版は、いつも今の値',
    'agent.clients.projects.show' => '見るだけ',
    'agent.clients.contracts.show' => '見るだけ',
    'agent.engineers.show' => '見るだけ',
    'agent.engineers.leads.deletion.show' => '確かめて消すボタンだけ',
    'agent.engineers.leads.interview-supplements.erasure.show' => '確かめて本文を消すボタンだけ',
    'agent.engineers.leads.supplement-link.create' => '確かめて補足を書くリンクを出すボタンだけ',
    'agent.engineers.leads.interview-notes.erasure.show' => '確かめて面談メモの本文を消すボタンだけ',
    'engineer.profile.interview-supplements.erasure.show' => '確かめて補足の本文を消すボタンだけ',
    'client.dashboard' => '見るだけ',
    'engineer.dashboard' => '作業開始と作業終了のボタンだけ',
    'engineer.contracts.index' => '見るだけ',
    'engineer.contracts.show' => '見るだけ',
    'engineer.contracts.work-report-files.index' => '月を選ぶリンクだけ',
    'engineer.contracts.work-reports.show' => 'ボタンだけ。一緒に送る隠した印は、いつも今の値',
    'engineer.profile.index' => '見るだけ',
    'engineer.work-records.index' => '見るだけ',
    'engineer.work-records.calendar' => '見るだけ',
    'engineer.work-records.show' => '見るだけ',
    'owner.exports.index' => '種類ごとの書き出すボタンだけ',
];

/** 戻る先の画面を覚えなくてよい入力と、その理由。上の画面と対 */
const OLD_INPUT_EXEMPT_REQUESTS = [
    LoginRequest::class => 'login', EngineerRegistrationRequest::class => 'engineer-registration.create', SkillSheetRequest::class => 'engineer.profile.edit',
    ReissueInvitationRequest::class => '欄を検査せず、入力を持って戻すことが無い', IssuePasswordResetLinkRequest::class => '同上',
];

test('欄のあるどの画面も、別の画面の直前の入力と誤りの文を出さない', function () {
    $agent = User::factory()->agent()->createOne();
    $owner = User::factory()->owner()->createOne();
    // 面談の補足は、自分の登録（招待で結ばれ、メールアドレスが同じ見込み）のある人だけが書ける
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['email' => 'hanako@example.com']))->for(EngineerLead::factory()->state(['email' => 'hanako@example.com']))->createOne();
    $contract = Contract::factory()->for($engineer)->createOne();
    $record = WorkRecord::factory()->for($contract)->createOne(['work_date' => '2027-02-01']);
    $report = WorkReport::factory()->for($contract)->createOne();
    $client = $contract->project()->sole()->client()->sole();
    $contact = User::factory()->clientContact()->createOne();
    ClientContact::factory()->for($client)->for($contact)->createOne();
    $invitation = Invitation::factory()->withToken($token = str_repeat('a', 43))->createOne();
    // エージェントの一覧に、招待中の人の欄（隠した版）を出す
    $agentInvitation = Invitation::factory()->forAgent()->createOne();
    // ルートの変数の値。ルートごとに違う値が要るものは、下に名前で書く
    $lead = EngineerLead::factory()->createOne();
    $values = [
        'client' => $client->id, 'clientContact' => ClientContact::factory()->for($client)->createOne()->id, 'project' => $contract->project_id, 'contract' => $contract->id, 'engineer' => $engineer->id, 'month' => '2027-01',
        'engineerLead' => $lead->id, 'interviewNote' => InterviewNote::factory()->for($lead)->for($agent, 'author')->createOne()->id, 'interviewSupplement' => InterviewSupplement::factory()->for($engineer->engineerLead()->sole())->createOne()->id, 'invitation' => $invitation->uuid, 'token' => $token, 'user' => $agent->id, 'workRecord' => $record->id, 'workReport' => $report->id,
    ];
    // 面談の補足を書くリンクは、会社名などの設定がそろっているときだけ開ける
    RegistrationForm::config();
    InterviewSupplementLink::factory()->withToken($supplementToken = str_repeat('b', 40))->createOne();
    $special = [
        'interview-supplement-links.show' => ['token' => $supplementToken],
        'agent.engineers.leads.interview-supplements.erasure.show' => ['interviewSupplement' => InterviewSupplement::factory()->for($lead)->fromLink()->createOne()->id],
        'owner.agents.invitations.reissue.show' => ['invitation' => $agentInvitation->uuid],
        'agent.clients.contracts.edit' => ['contract' => Contract::factory()->createOne(['start_date' => '2027-05-01'])->id],
        'engineer.work-records.close.edit' => ['workRecord' => WorkRecord::factory()->for($contract)->inProgress()->createOne(['work_date' => '2027-02-10'])->id],
        'engineer.contracts.work-report-files.create' => ['contract' => Contract::factory()->for($engineer)->createOne()->id],
    ];

    $checked = $redirected = $withoutFields = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        // 名前の無いルートも、黙って外さない。外すのは Livewire の部品だけ
        $name = $route->getName() ?? $route->uri();
        if (! in_array('GET', $route->methods(), true) || str_starts_with($route->uri(), 'livewire-') || array_key_exists($name, OLD_INPUT_EXEMPT_ROUTES)) {
            continue;
        }
        expect($route->getName())->not->toBeNull("{$name} に名前を付けるか、理由を書いて除く");
        /** @var list<string> $names */
        $names = $route->parameterNames();
        $parameters = array_intersect_key([...$values, ...$special[$name] ?? []], array_flip($names));
        expect(array_keys($parameters))->toEqualCanonicalizing($names, "{$name} の変数の値を、このテストに足す");
        // 前の画面で入れた入力と誤りの文を、次の画面のふつうの表示に残さない
        flushSession();
        app('auth')->forgetGuards();
        match (explode('/', $route->uri())[0]) {
            'agent' => actingAs($agent),
            'engineer' => actingAs($engineer->user()->sole()),
            'client' => actingAs($contact),
            'owner' => actingAs($owner),
            default => null,
        };

        $url = route($name, $parameters);
        $page = get($url);
        if ($page->isRedirect()) {
            $redirected[] = $name;

            continue;
        }
        $html = (string) $page->assertOk()->getContent();
        $usual = OldInputScreens::read($html);
        if ($usual[0] === []) {
            $withoutFields[] = $name;

            continue;
        }
        $errors = (new ViewErrorBag)->put('default', new MessageBag(array_fill_keys(array_keys($usual[0]), '別の画面の誤り')));
        withSession(['_old_input' => OldInputScreens::foreignInput($html, $usual[0], '別の画面の入力'), 'errors' => $errors]);
        expect(OldInputScreens::shown($url))->toBe($usual, "{$name} が、別の画面の入力を出す。OldInputScreen::keepOnlyFor() を呼ぶ");
        $checked[] = $name;
    }

    // 欄の無かった画面。欄のある画面がここに入ったら、欄が出る値を上の $special に足す
    expect($withoutFields)->toEqualCanonicalizing(array_keys(OLD_INPUT_SCREENS_WITHOUT_FIELDS));
    // 開くとほかの画面へ送るもの（デモの画面は、デモ中だけ開ける。DemoModeTest が見る）。欄のある画面がここに入ったら、開ける値を上の $special に足す
    expect($redirected)->toEqualCanonicalizing(['agent.engineers.invitations.reissue.show', 'agent.engineers.leads.supplement-link.reissue.show', 'agent.clients.contacts.invitations.reissue.show', 'owner.agents.invitations.reissue.show', 'owner.password-resets.show', 'owner.demo.show']);
    expect($checked)->toContain('agent.clients.contracts.terms.edit')->toContain('client.work-reports.show')->toContain('engineer.work-records.close.edit')->toContain('invitations.show')->toContain('password.reset')->toContain('owner.agents.index')->toContain('owner.agents.invitations.create')->toContain('owner.password-resets.index')->toContain('engineer.profile.interview-supplements.create')->toContain('interview-supplement-links.show');
});

test('どの入力も、戻る先の画面を覚える', function () {
    foreach (glob(app_path('Http/Requests/*.php')) ?: [] as $file) {
        $class = 'App\\Http\\Requests\\'.basename($file, '.php');
        if (! class_exists($class) || (new ReflectionClass($class))->isAbstract() || array_key_exists($class, OLD_INPUT_EXEMPT_REQUESTS)) {
            continue;
        }
        expect(in_array(ReturnsToOwnScreen::class, class_uses_recursive($class), true))->toBeTrue("{$class} に use ReturnsToOwnScreen; を足す");
    }
});

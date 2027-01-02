<?php

use App\Actions\ConfirmWorkReport;
use App\Actions\ContractRules;
use App\Actions\ContractTerms;
use App\Actions\ResetDemo;
use App\Actions\SubmitWorkReport;
use App\Actions\WorkRecordRules;
use App\Enums\ContractPartyType;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLeadFile;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkRecordRevision;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Models\WorkReportFile;
use App\Services\Demo\DemoSample;
use App\Services\Demo\SampleWriter;
use App\Services\JapaneseHolidays;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DemoData;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// デモのサンプルのデータ（ExecPlan 040 U1）。件数と、業務の規則（project-contract-lifecycle.md「4.3」「4.4」）に合うこと

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
    Storage::fake(WorkReportFile::DISK);
});

/** 始める日。月初・月末・1月・うるう日・年末年始・祝日の一覧に無い年 */
const DEMO_START_DAYS = [
    '例の値' => '2027-03-10 10:00:00', '元日' => '2027-01-01 00:00:00', '1月の末日' => '2027-01-31 23:59:59', '2月の末日' => '2027-02-28 12:00:00', 'うるう日' => '2028-02-29 09:00:00',
    '31日' => '2027-05-31 08:00:00', '月初' => '2027-07-01 00:00:01', '年末' => '2027-12-31 23:59:59', '祝日の一覧に無い年' => '2036-08-31 10:00:00',
    '日曜の月初の深夜' => '2027-08-01 23:59:59', '祝日' => '2027-05-03 00:00:00',
];

/** サンプルを入れる表と、作った（行った）日時の列 */
const DEMO_SAMPLE_TABLES = [
    'users' => 'created_at', 'clients' => 'created_at', 'client_contacts' => 'created_at', 'projects' => 'created_at', 'engineers' => 'created_at', 'skill_sheets' => 'created_at', 'contracts' => 'created_at',
    'work_records' => 'created_at', 'work_record_revisions' => 'created_at', 'work_reports' => 'created_at', 'work_report_files' => 'created_at', 'work_report_events' => 'occurred_at',
    'engineer_leads' => 'created_at', 'engineer_lead_mails' => 'recorded_at', 'interview_notes' => 'logged_at', 'interview_supplements' => 'logged_at', 'interview_supplement_links' => 'created_at',
    'invitations' => 'created_at', 'password_reset_events' => 'occurred_at',
];

/** 今日を含むエンジニア側の契約 */
function demoActive(CarbonImmutable $today): Closure
{
    return fn (Builder $contracts) => $contracts->whereIn('contract_party_type', ContractPartyType::engineerParties())
        ->where('start_date', '<=', $today->toDateString())->where('end_date', '>=', $today->toDateString());
}

test('[U1-14] いつ始めても、契約はどれも、期間・重なり・同じ暦月・条件の変更・精算幅の規則に合う', function (string $now) {
    travelTo(CarbonImmutable::parse($now, 'Asia/Tokyo'));
    DemoData::start();

    $contracts = Contract::query()->orderBy('start_date')->get();
    expect($contracts)->toHaveCount(64);
    foreach ($contracts as $contract) {
        // 操作が使うものと同じ検査。規則に反すれば例外になる
        $start = ContractRules::date($contract->start_date);
        $end = ContractRules::date($contract->end_date);
        ContractRules::assertPeriod($start, $end);
        ContractRules::applyTerms(new Contract, new ContractTerms($contract->rate, $contract->settlement_min, $contract->settlement_max, $contract->payment_terms_days));
        ContractRules::assertNoConflict($contract->project_id, $contract->engineer_id, $contract->contract_party_type, $start, $end, $contract->id);
    }

    // 30日以内に終わる4件のほかは、月の末日に終わる。月の途中の20日に終わった1件だけが別（始まりが月の途中のものもある）
    $today = CarbonImmutable::parse($now)->startOfDay();
    $midMonth = $contracts->reject(fn (Contract $contract): bool => $contract->end_date->isLastOfMonth() || $contract->end_date->between($today, $today->addDays(30)));
    expect($midMonth->map(fn (Contract $contract): int => $contract->end_date->day)->values()->all())->toBe([20]);

    // 同じ組み合わせの2件目は、条件の変更。前の契約の翌日の、月の1日から始まり、条件が違う
    $histories = $contracts->groupBy(fn (Contract $contract): string => "{$contract->project_id}-{$contract->engineer_id}-{$contract->contract_party_type->value}")->filter(fn ($group): bool => $group->count() > 1);
    expect($histories)->toHaveCount(6);
    $confirmations = 0;
    foreach ($histories as $history) {
        [$old, $new] = $history->values()->all();
        expect($history)->toHaveCount(2)
            ->and($new->start_date->day)->toBe(1)
            ->and($new->start_date->toDateString())->toBe($old->nextRenewalDate()->toDateString())
            ->and($new->rate)->not->toBe($old->rate);
        // 変える日から後の月が確認済みなら、条件は変えられない（ContractRules::assertNoConfirmedMonthAfter）。新しい契約を作ったのは、その月のどの確認よりも前
        $confirmedAt = WorkReportEvent::query()->where('type', WorkReportEventType::Confirmed)
            ->whereHas('workReport', fn ($reports) => $reports->where('contract_id', $new->id)->where('target_month', '>=', $new->start_date->toDateString()))
            ->orderBy('occurred_at')->get()->map(fn (WorkReportEvent $event): string => $event->occurred_at->toDateTimeString());
        $confirmations += $confirmedAt->count();
        expect($confirmedAt->every(fn (string $at): bool => $at > (string) $new->created_at?->toDateTimeString()))->toBeTrue();
    }
    // エンジニア側の履歴には、確認済みの月がある（比べるものが無いまま通らない）
    expect($confirmations)->toBeGreaterThan(0);
})->with(DEMO_START_DAYS);

test('[U1-14] いつ始めても、件数と内訳は同じで、作った日時は今より後にならない', function (string $now) {
    travelTo($today = CarbonImmutable::parse($now, 'Asia/Tokyo'));
    DemoData::start();
    $today = $today->startOfDay();
    $engineerSide = Contract::query()->whereIn('contract_party_type', ContractPartyType::engineerParties());

    expect([
        'エージェント' => User::query()->where('role', UserRole::Agent)->count(),
        '無効のエージェント' => User::query()->where('role', UserRole::Agent)->where('is_active', false)->count(),
        'クライアント' => Client::query()->count(),
        '案件の無いクライアント' => Client::query()->doesntHave('projects')->count(),
        '案件が5件のクライアント' => Client::query()->has('projects', '=', 5)->count(),
        '担当者' => ClientContact::query()->count(),
        '登録済みの担当者' => ClientContact::query()->whereNotNull('user_id')->where('is_active', true)->count(),
        '無効の担当者' => ClientContact::query()->whereNotNull('user_id')->where('is_active', false)->count(),
        '未登録の担当者' => ClientContact::query()->whereNull('user_id')->count(),
        '稼働中の案件' => Project::query()->where('status', ProjectStatus::Active)->count(),
        '稼働前の案件' => Project::query()->where('status', ProjectStatus::BeforeStart)->count(),
        '終了の案件' => Project::query()->where('status', ProjectStatus::Ended)->count(),
        'エンジニア' => Engineer::query()->count(),
        '稼働中のエンジニア' => Engineer::query()->whereHas('contracts', demoActive($today))->count(),
        '来月からのエンジニア' => Engineer::query()->whereHas('contracts')->whereDoesntHave('contracts', fn ($contracts) => $contracts->where('start_date', '<=', $today->toDateString()))->count(),
        '終了したエンジニア' => Engineer::query()->whereHas('contracts')->whereDoesntHave('contracts', fn ($contracts) => $contracts->where('end_date', '>=', $today->toDateString()))->count(),
        '契約の無いエンジニア' => Engineer::query()->doesntHave('contracts')->count(),
        'スキルシート' => SkillSheet::query()->count(),
        'スキルシートも契約も無いエンジニア' => Engineer::query()->doesntHave('contracts')->doesntHave('skillSheet')->count(),
        'エンジニア側の契約' => (clone $engineerSide)->count(),
        '直接契約' => Contract::query()->where('contract_party_type', ContractPartyType::ClientEngineerDirect)->count(),
        'クライアント側の契約' => Contract::query()->where('contract_party_type', ContractPartyType::AgentClient)->count(),
        '30日以内に終わる契約' => Contract::query()->whereBetween('end_date', [$today->toDateString(), $today->addDays(30)->toDateString()])->count(),
        '精算幅の無い契約' => Contract::query()->whereNull('settlement_min')->count(),
        // 稼働記録を直近12か月にだけ入れるので、それより前に始まる契約を作らない
        '13か月前より前に始まる契約' => Contract::query()->where('start_date', '<', $today->startOfMonth()->subMonthsNoOverflow(12)->toDateString())->count(),
    ])->toBe([
        'エージェント' => 4, '無効のエージェント' => 1, 'クライアント' => 18, '案件の無いクライアント' => 1, '案件が5件のクライアント' => 1, '担当者' => 30, '登録済みの担当者' => 22, '無効の担当者' => 1, '未登録の担当者' => 7,
        '稼働中の案件' => 28, '稼働前の案件' => 4, '終了の案件' => 8, 'エンジニア' => 40, '稼働中のエンジニア' => 26, '来月からのエンジニア' => 2, '終了したエンジニア' => 4, '契約の無いエンジニア' => 8,
        'スキルシート' => 36, 'スキルシートも契約も無いエンジニア' => 4, 'エンジニア側の契約' => 42, '直接契約' => 4, 'クライアント側の契約' => 22, '30日以内に終わる契約' => 4, '精算幅の無い契約' => 3, '13か月前より前に始まる契約' => 0,
    ]);

    foreach (DEMO_SAMPLE_TABLES as $table => $at) {
        expect(DB::table($table)->where($at, '>', now()->toDateTimeString())->orWhereNull($at)->count())->toBe(0, $table);
    }
    // 指す先より前に作ったことになっている行が無い
    expect(DB::table('contracts')->join('projects', 'projects.id', 'contracts.project_id')->whereColumn('contracts.created_at', '<', 'projects.created_at')->count())->toBe(0)
        ->and(DB::table('contracts')->join('engineers', 'engineers.id', 'contracts.engineer_id')->whereColumn('contracts.created_at', '<', 'engineers.created_at')->count())->toBe(0)
        ->and(DB::table('projects')->join('clients', 'clients.id', 'projects.client_id')->whereColumn('projects.created_at', '<', 'clients.created_at')->count())->toBe(0)
        ->and(DB::table('work_records')->join('contracts', 'contracts.id', 'work_records.contract_id')->whereColumn('work_records.created_at', '<', 'contracts.created_at')->count())->toBe(0);
})->with(DEMO_START_DAYS);

test('[U1-14] 会社名は「（見本）」で始まり、メールアドレスはどれも @demo.example.com で、案件の単価と稼働率は決めた範囲に入る', function () {
    $owner = DemoData::start();

    expect(Client::query()->where('name', 'not like', '（見本）%')->count())->toBe(0)
        ->and(User::query()->whereKeyNot($owner->id)->where('email', 'like', '%@demo.example.com')->count())->toBe(67)
        ->and(User::query()->where('email', 'not like', '%@demo.example.com')->pluck('email')->all())->toBe([$owner->email])
        ->and(ClientContact::query()->where('email', 'like', '%@demo.example.com')->count())->toBe(30)
        ->and(User::query()->distinct()->count('name'))->toBe(68)
        ->and(Project::query()->where(fn ($projects) => $projects->where('rate_min', '<', 450000)->orWhere('rate_max', '>', 1200000)->orWhereColumn('rate_min', '>', 'rate_max'))->count())->toBe(0)
        ->and(Project::query()->min('utilization_rate'))->toBe(40)
        ->and(Project::query()->max('utilization_rate'))->toBe(100)
        // 担当者と、そのユーザーの氏名とメールアドレスは同じ
        ->and(ClientContact::query()->join('users', 'users.id', 'client_contacts.user_id')->whereColumn('users.email', 'client_contacts.email')->whereColumn('users.name', 'client_contacts.name')->count())->toBe(23);
});

test('案内する3人が、オーナーのすぐ後に並ぶ。エンジニアは今の契約が2件で、担当者の会社には今の契約が5件ある', function () {
    $owner = DemoData::start();
    $guides = User::query()->where('id', '>', $owner->id)->orderBy('id')->limit(3)->get();
    $engineer = Engineer::query()->whereBelongsTo($guides[0])->sole();
    $client = ClientContact::query()->whereBelongsTo($guides[1])->sole()->client()->sole();
    $today = CarbonImmutable::parse(DemoData::NOW);

    expect($guides->pluck('email')->all())->toBe([DemoSample::email('engineer', 1), DemoSample::email('client', 1), DemoSample::email('agent', 1)])
        ->and($guides->pluck('role')->all())->toBe([UserRole::Engineer, UserRole::ClientContact, UserRole::Agent])
        ->and($engineer->contracts()->where(demoActive($today))->count())->toBe(2)
        ->and($client->contracts()->where(demoActive($today))->count())->toBe(5)
        ->and($client->projects()->count())->toBe(5);
});

test('同じ日に始めれば、早朝でも深夜でも、パスワードのほかは同じ中身になり、作った日時は今より後にならない', function (string $time) {
    $contents = function (): array {
        // 番号は DB が決め、ファイルの名前と、リンクの値・番号は乱数なので比べない。オーナーは、サンプルではない
        $isIgnored = fn (string $column): bool => $column === 'id' || str_ends_with($column, '_id') || in_array($column, ['password', 'path', 'token_hash', 'uuid'], true);
        $rows = [];
        foreach (DEMO_SAMPLE_TABLES as $table => $at) {
            $rows[$table] = DB::table($table)->when($table === 'users', fn ($users) => $users->where('role', '!=', 'owner'))->orderBy('id')
                ->get(array_values(array_filter(Schema::getColumnListing($table), fn (string $column): bool => ! $isIgnored($column))))->toJson();
            expect(DB::table($table)->when($table === 'users', fn ($users) => $users->where('role', '!=', 'owner'))->where($at, '>', now()->toDateTimeString())->count())->toBe(0, $table);
        }

        return [$rows, User::query()->where('email', DemoSample::email('agent', 1))->value('password')];
    };
    $owner = DemoData::start();
    [$first, $firstPassword] = $contents();
    app(ResetDemo::class)->handle($owner, DemoData::seen($owner));
    travelTo(CarbonImmutable::parse("2027-03-10 {$time}", 'Asia/Tokyo'));
    DemoData::start($owner);
    [$second, $secondPassword] = $contents();

    expect($second)->toBe($first)->and($secondPassword)->not->toBe($firstPassword);
})->with(['早朝' => ['00:00:00'], '深夜' => ['23:59:59']]);

/** 記録の日付。件数が多いので、日付の値を作らずに読む */
function demoRecordDay(WorkRecord $record): string
{
    $day = $record->getRawOriginal('work_date');

    return is_string($day) ? substr($day, 0, 10) : throw new LogicException('日付の無い記録');
}

/** 記録の終わりの時刻（作業終了の無い区間は、開始の時刻） */
function demoRecordEnd(WorkRecord $record): string
{
    return demoRecordDay($record).' '.($record->end_time ?? $record->start_time);
}

test('[U3-1][U3-3] いつ始めても、稼働記録・修正履歴・報告・履歴・ファイルの件数と内訳が、決めた範囲に入る', function (string $now) {
    travelTo($today = CarbonImmutable::parse($now, 'Asia/Tokyo'));
    DemoData::start();
    $lastMonth = $today->startOfMonth()->subMonthNoOverflow();
    $engineerSide = Contract::query()->whereIn('contract_party_type', ContractPartyType::engineerParties());
    $worked = WorkRecord::query()->get(['contract_id', 'work_date', 'start_time', 'end_time']);
    $holidays = new JapaneseHolidays;

    expect($worked->count())->toBeGreaterThanOrEqual(6000)->toBeLessThanOrEqual(9000)
        ->and([
            '作業終了の無い記録' => WorkRecord::query()->inProgress()->get()->map(fn (WorkRecord $record): string => $record->work_date->toDateString())->all(),
            '修正履歴' => WorkRecordRevision::query()->count(),
            '報告' => WorkReport::query()->count(),
            '確認待ち' => WorkReport::query()->where('status', WorkReportStatus::Submitted)->count(),
            '差戻し' => WorkReport::query()->where('status', WorkReportStatus::Returned)->count(),
            '下書き' => WorkReport::query()->where('status', WorkReportStatus::Draft)->count(),
            '先月が未提出の契約' => (clone $engineerSide)->where('start_date', '<=', $lastMonth->endOfMonth()->toDateString())->where('end_date', '>=', $lastMonth->toDateString())
                ->whereDoesntHave('workReports', fn ($reports) => $reports->where('target_month', $lastMonth->toDateString()))->count(),
            '今月の報告' => WorkReport::query()->where('target_month', '>', $lastMonth->toDateString())->count(),
            '履歴' => WorkReportEvent::query()->count(),
            '差戻しの後に確認された月' => WorkReport::query()->where('status', WorkReportStatus::Confirmed)->whereHas('events', fn ($events) => $events->where('type', WorkReportEventType::Returned))->count(),
            'ファイル' => WorkReportFile::query()->count(),
        ])->toBe([
            '作業終了の無い記録' => [$today->subDay()->toDateString()], '修正履歴' => 30, '報告' => 262, '確認待ち' => 8, '差戻し' => 3, '下書き' => 0, '先月が未提出の契約' => 4, '今月の報告' => 0,
            '履歴' => 552, '差戻しの後に確認された月' => 18, 'ファイル' => 10,
        ]);

    // 1日は1〜3区間。休みの日の記録は少しだけ。平日はどの月にもある
    $perDay = $worked->countBy(fn (WorkRecord $record): string => $record->contract_id.' '.demoRecordDay($record));
    $onHolidays = $worked->filter(fn (WorkRecord $record): bool => $record->work_date->isWeekend() || $holidays->nameOn($record->work_date) !== null)->count();
    expect([$perDay->min(), $perDay->max()])->toBe([1, 3])
        ->and($onHolidays)->toBeGreaterThan(20)->toBeLessThan(200)
        ->and($worked->where('work_date', '>=', $today->startOfDay())->count())->toBe(0);
    // 案内するエンジニアの年間カレンダーは、直近12か月のどの月も空でない
    $engineer = Engineer::query()->whereRelation('user', 'email', DemoSample::email('engineer', 1))->sole();
    $marked = collect([$today->year - 1, $today->year])->flatMap(fn (int $year) => WorkRecord::query()->markedOnAnnualCalendar($engineer, $year)->get()->map(fn (WorkRecord $record): string => $record->work_date->format('Y-m')))->unique()->all();
    foreach (range(1, 12) as $ago) {
        expect($marked)->toContain($today->startOfMonth()->subMonthsNoOverflow($ago)->format('Y-m'));
    }
})->with(DEMO_START_DAYS);

test('[U3-2][U3-3] いつ始めても、稼働記録と報告は、画面の操作で作れる形になっている', function (string $now) {
    travelTo($now = CarbonImmutable::parse($now, 'Asia/Tokyo'));
    DemoData::start();
    $contracts = Contract::query()->with(['engineer.user', 'project'])->get()->keyBy('id');
    $months = WorkRecord::query()->with('revisions')->orderBy('work_date')->inStartOrder()->get()->groupBy(fn (WorkRecord $record): string => $record->contract_id.' '.substr(demoRecordDay($record), 0, 7));
    $contactClients = ClientContact::query()->where('is_active', true)->whereNotNull('user_id')->pluck('client_id', 'user_id');

    $days = [];
    foreach ($months as $records) {
        $contract = $contracts->get($records->firstOrFail()->contract_id) ?? throw new LogicException('契約が無い');
        expect($contract->contract_party_type->hasEngineerAsParty())->toBeTrue();
        foreach ($records->groupBy(demoRecordDay(...)) as $day) {
            if (WorkRecordRules::overlapping($day->toBase())->isNotEmpty()) {
                throw new LogicException('重なる記録: '.$day->pluck('id')->implode('、'));
            }
        }
        foreach ($records as $record) {
            $days[$contract->engineer_id.' '.demoRecordDay($record)][] = $record;
            WorkRecordRules::assertFinishedSegment($record->work_date, $record->start_time, $record->end_time ?? $record->start_time, $now);
            if (! $contract->coversDay(ContractRules::date($record->work_date)) || $record->minutes() === 0) {
                throw new LogicException("契約の期間の外か、0分の記録: {$record->id}");
            }
        }
    }

    // 契約が2件の人も、同じ時間に2つの契約で働いていない
    foreach ($days as $key => $day) {
        if (WorkRecordRules::overlapping(new Collection($day))->isNotEmpty()) {
            throw new LogicException("2つの契約で重なる記録（エンジニアと日付）: {$key}");
        }
    }

    foreach (WorkReport::query()->with(['file', 'events' => fn ($events) => $events->with('actedBy')->orderBy('id')])->get() as $report) {
        $contract = $contracts->get($report->contract_id) ?? throw new LogicException('契約が無い');
        $records = $months->get($report->contract_id.' '.$report->target_month->format('Y-m')) ?? throw new LogicException('記録の無い月の報告');
        // その時点の記録の和（後で直した分は、直す前の値に戻して数える）
        $minutesAt = fn (string $at): int => $records->sum(function (WorkRecord $record) use ($at): int {
            $later = $record->revisions->sortBy('id')->first(fn (WorkRecordRevision $revision): bool => $revision->created_at > $at);

            return $later === null ? (int) $record->minutes() : (int) (new WorkRecord)->forceFill(['start_time' => $later->previous_start_time, 'end_time' => $later->previous_end_time])->minutes();
        });
        expect(ConfirmWorkReport::isOutOfPeriod($contract, $report->target_month))->toBeFalse();
        // 提出の判定。重なるのは同じ日の中だけなので、1日ずつ確かめる（月の全部の組を比べると遅い）
        foreach ($records->groupBy(demoRecordDay(...)) as $day) {
            SubmitWorkReport::recordsRejection($day->toBase()) === null || throw new LogicException("提出できない記録のある報告: {$report->id}");
        }

        $status = null;
        $previousAt = demoRecordEnd($records->sortBy(demoRecordEnd(...))->last() ?? throw new LogicException('記録が無い'));
        foreach ($report->events as $event) {
            $actor = $event->actedBy ?? throw new LogicException('行った人が居ない');
            $at = $event->occurred_at->toDateTimeString();
            // 前の出来事（最初は、その月の最後の作業）より後で、今より前
            expect($at)->toBeGreaterThan($previousAt)->toBeLessThanOrEqual($now->toDateTimeString())
                ->and($at)->toBeGreaterThan((string) $actor->created_at?->toDateTimeString());
            $previousAt = $at;
            if ($event->type === WorkReportEventType::Submitted) {
                expect($status)->toBeIn([null, WorkReportStatus::Returned])
                    ->and($actor->id)->toBe($contract->engineer?->user_id)
                    ->and($event->comment)->toBeNull();
                if ($event->work_report_file_id === null) {
                    expect($event->total_minutes)->toBe($minutesAt($at));
                } else {
                    expect($event->total_minutes)->toBeGreaterThan(0);
                }
                $status = WorkReportStatus::Submitted;
                expect($report->submitted_at->toDateTimeString())->toBeGreaterThanOrEqual($at);
                $last = [$at, $event->total_minutes, $event->work_report_file_id];
            } else {
                expect($status)->toBe(WorkReportStatus::Submitted)
                    ->and($actor->role === UserRole::Agent ? $actor->is_active : $contactClients->get($actor->id) === $contract->project?->client_id)->toBeTrue()
                    ->and($event->total_minutes)->toBe($last[1] ?? null)
                    ->and($event->comment !== null)->toBe($event->type === WorkReportEventType::Returned);
                $status = $event->type === WorkReportEventType::Returned ? WorkReportStatus::Returned : WorkReportStatus::Confirmed;
            }
        }
        // 報告の行は、最後の提出と、最後の出来事のとおり
        expect([$report->status, $report->submitted_at->toDateTimeString(), $report->total_minutes, $report->work_report_file_id])->toBe([$status, ...$last ?? []]);
    }

    foreach (WorkRecordRevision::query()->with('workRecord')->get() as $revision) {
        $record = $revision->workRecord ?? throw new LogicException('記録が無い');
        $events = WorkReportEvent::query()->whereHas('workReport', fn ($reports) => $reports->where('contract_id', $record->contract_id)->where('target_month', $record->work_date->startOfMonth()->toDateString()))
            ->where('occurred_at', '<=', $revision->created_at)->orderByDesc('id')->first();
        expect($revision->created_at->toDateTimeString())->toBeGreaterThan(demoRecordEnd($record))->toBeLessThanOrEqual($now->toDateTimeString())
            // 提出済みと確認済みの月の記録は直せない
            ->and($events?->type)->toBeIn([null, WorkReportEventType::Returned])
            ->and($revision->changed_by_user_id)->toBe($contracts->get($record->contract_id)?->engineer?->user_id)
            ->and([$revision->new_contract_id, $revision->new_work_date->toDateString(), $revision->new_start_time, $revision->new_end_time])->toBe([$record->contract_id, $record->work_date->toDateString(), $record->start_time, $record->end_time])
            ->and([$revision->previous_start_time, $revision->previous_end_time])->not->toBe([$revision->new_start_time, $revision->new_end_time])
            ->and($revision->reason)->not->toBe('')
            // 記録は、直したときに更新されている
            ->and($record->updated_at?->toDateTimeString())->toBe($revision->created_at->toDateTimeString());
    }
    // 直していない記録は、作業の終わりに更新したまま（作業中なら、始めたとき）
    expect(DB::table('work_records')->whereNotIn('id', DB::table('work_record_revisions')->select('work_record_id'))->whereRaw('updated_at <> timestamp(work_date, coalesce(end_time, start_time))')->count())->toBe(0);
})->with(DEMO_START_DAYS);

test('[U3-1] エージェントのダッシュボードに確認待ち8件、案内するエンジニアのホームに差戻し1件、担当者の一覧に確認待ち3件と差戻し1件が出る。今日の記録は無い', function () {
    DemoData::start();
    $guide = fn (string $kind): User => User::query()->where('email', DemoSample::email($kind, 1))->sole();

    actingAs($guide('agent'));
    get('/agent')->assertOk()->assertSee('確認待ちの稼働報告')->assertSeeText('8件')->assertViewHas('tasks', fn (array $tasks): bool => array_column($tasks, 'count', 'key')['waiting-reports'] === '8件');

    session()->invalidate();
    actingAs($guide('engineer'));
    get('/engineer')->assertOk()->assertSee('配送管理システムの刷新')->assertViewHas('returnedReports', fn (Countable $reports): bool => count($reports) === 1)->assertSee('作業開始');
    expect(WorkRecord::query()->onDay(CarbonImmutable::today())->count())->toBe(0);

    session()->invalidate();
    actingAs($guide('client'));
    get('/client')->assertOk()->assertViewHas('waiting', fn (Countable $reports): bool => count($reports) === 3)
        ->assertViewHas('others', fn (Collection $reports): bool => $reports->where('status', WorkReportStatus::Returned)->count() === 1 && $reports->where('status', WorkReportStatus::Confirmed)->count() >= 10);
});

test('[U3-2] 差し戻された月は、記録を直して再提出し、担当者が確認するところまで進められる', function () {
    DemoData::start();
    $report = WorkReport::query()->where('status', WorkReportStatus::Returned)->whereRelation('contract.engineer.user', 'email', DemoSample::email('engineer', 1))->sole();
    $month = ['contract' => $report->contract_id, 'month' => $report->target_month->format('Y-m')];
    $record = WorkRecord::query()->where('contract_id', $report->contract_id)->inMonth(ContractRules::date($report->target_month))->orderBy('id')->firstOrFail();
    $before = $report->total_minutes;

    actingAs(User::query()->where('email', DemoSample::email('engineer', 1))->sole());
    $opened = get(route('engineer.work-records.edit', $record))->assertOk()->viewData('openedKey');
    put(route('engineer.work-records.update', $record), [
        'opened_values' => $opened, 'contract_id' => $record->contract_id, 'work_date' => $record->work_date->toDateString(),
        'start_time' => substr($record->start_time, 0, 5), 'end_time' => '22:30', 'reason' => '打ち合わせの分を足した',
    ])->assertSessionHasNoErrors()->assertRedirect();
    $opened = get(route('engineer.contracts.work-reports.show', $month))->assertOk()->viewData('openedKey');
    post(route('engineer.contracts.work-reports.store', $month), ['opened_records' => $opened])->assertSessionHasNoErrors()->assertRedirect();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Submitted)->and($report->total_minutes)->toBeGreaterThan($before);

    session()->invalidate();
    actingAs(User::query()->where('email', DemoSample::email('client', 1))->sole());
    $html = (string) get(route('client.work-reports.show', $report))->assertOk()->getContent();
    preg_match('/name="opened_report" value="([^"]+)"/', $html, $matches);
    post(route('client.work-reports.confirm', $report), ['opened_report' => $matches[1] ?? ''])->assertSessionHasNoErrors()->assertRedirect();
    expect($report->refresh()->status)->toBe(WorkReportStatus::Confirmed);
});

test('[U3-4] 現場指定のファイルを、担当者が自社の分だけ PDF として取り出せる。ファイルは合わせて 1MB より小さい', function () {
    DemoData::start();
    $disk = Storage::disk(WorkReportFile::DISK);
    $files = WorkReportFile::query()->get();
    expect($disk->allFiles(WorkReportFile::DIRECTORY))->toEqualCanonicalizing($files->pluck('path')->all())
        // ディスクにあるのは、行が指すものだけ。見込みの添付ファイルも合わせて数える
        ->and($disk->allFiles())->toEqualCanonicalizing([...$files->pluck('path')->all(), ...EngineerLeadFile::query()->pluck('path')->all()])
        ->and(array_sum(array_map($disk->size(...), $disk->allFiles())))->toBeLessThan(1024 * 1024);
    foreach ($files as $file) {
        expect($disk->size($file->path))->toBe($file->size)
            ->and((new finfo(FILEINFO_MIME_TYPE))->buffer((string) $disk->get($file->path)))->toBe('application/pdf');
    }

    actingAs(User::query()->where('email', DemoSample::email('client', 1))->sole());
    $reports = WorkReport::query()->whereNotNull('work_report_file_id')->with(['contract.project', 'file'])->get();
    $clientId = ClientContact::query()->where('email', DemoSample::email('client', 1))->sole()->client_id;
    [$own, $others] = $reports->partition(fn (WorkReport $report): bool => $report->contract?->project?->client_id === $clientId);
    expect([$own->count(), $others->count()])->toBe([5, 5]);
    $response = get(route('client.work-reports.file', $own->firstOrFail()))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect($response->streamedContent())->toStartWith('%PDF-1.4')->toContain('sample data');
    get(route('client.work-reports.file', $others->firstOrFail()))->assertNotFound();
});

/**
 * 実行した INSERT の、1つごとの大きさ（文と値の長さ）と、埋め込んだ値の数
 *
 * @return list<array{int, int}>
 */
function demoInsertSizes(Closure $run): array
{
    $sizes = [];
    DB::listen(function (QueryExecuted $query) use (&$sizes): void {
        if (str_starts_with($query->sql, 'insert')) {
            $sizes[] = [strlen($query->sql) + array_sum(array_map(fn (mixed $value): int => strlen(is_scalar($value) ? (string) $value : ''), $query->bindings)), count($query->bindings)];
        }
    });
    $run();

    return $sizes;
}

test('[U1-12] 始めるときの1つの INSERT は 256KB 以下で、埋め込む値は 65,535 個より少ない', function () {
    $owner = DemoData::owner();
    $sizes = demoInsertSizes(fn () => DemoData::start($owner));

    expect($sizes)->not->toBe([])
        ->and(max([0, ...array_column($sizes, 0)]))->toBeLessThanOrEqual(256 * 1024)
        ->and(max([0, ...array_column($sizes, 1)]))->toBeLessThan(65535);
});

test('[U1-12] 行が多いときも、長いときも、1つの INSERT を上限の中に分け、全部の行を並びのとおりに入れる', function (int $count, int $length) {
    $writer = new SampleWriter;
    $rows = array_map(fn (int $number): array => ['name' => sprintf('%05d', $number), 'notes' => str_repeat('あ', $length)], range(1, $count));
    $sizes = demoInsertSizes(fn () => $writer->insert('clients', $rows));

    expect(count($sizes))->toBeGreaterThan(1)
        ->and(max([0, ...array_column($sizes, 0)]))->toBeLessThanOrEqual(256 * 1024)
        ->and(max([0, ...array_column($sizes, 1)]))->toBeLessThan(65535)
        ->and(Client::query()->orderBy('id')->pluck('name')->all())->toBe(array_column($rows, 'name'))
        ->and($writer->counts())->toBe(['clients' => $count]);
})->with(['多い' => [1201, 1], '長い' => [12, 15000]]);

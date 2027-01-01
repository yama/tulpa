<?php

use App\Actions\ContractRules;
use App\Actions\ContractTerms;
use App\Actions\ResetDemo;
use App\Enums\ContractPartyType;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use App\Services\Demo\DemoSample;
use App\Services\Demo\SampleWriter;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\DemoData;

use function Pest\Laravel\travelTo;

// デモのサンプルのデータ（ExecPlan 040 U1）。件数と、業務の規則（project-contract-lifecycle.md「4.3」「4.4」）に合うこと

uses(RefreshDatabase::class);

beforeEach(function () {
    travelTo(CarbonImmutable::parse(DemoData::NOW, 'Asia/Tokyo'));
});

/** 始める日。月初・月末・1月・うるう日・年末年始・祝日の一覧に無い年 */
const DEMO_START_DAYS = [
    '例の値' => '2027-03-10 10:00:00', '元日' => '2027-01-01 00:00:00', '1月の末日' => '2027-01-31 23:59:59', '2月の末日' => '2027-02-28 12:00:00', 'うるう日' => '2028-02-29 09:00:00',
    '31日' => '2027-05-31 08:00:00', '月初' => '2027-07-01 00:00:01', '年末' => '2027-12-31 23:59:59', '祝日の一覧に無い年' => '2036-08-31 10:00:00',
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
    foreach ($histories as $history) {
        [$old, $new] = $history->values()->all();
        expect($history)->toHaveCount(2)
            ->and($new->start_date->day)->toBe(1)
            ->and($new->start_date->toDateString())->toBe($old->nextRenewalDate()->toDateString())
            ->and($new->rate)->not->toBe($old->rate);
    }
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

    foreach (['users', 'clients', 'client_contacts', 'projects', 'engineers', 'skill_sheets', 'contracts'] as $table) {
        expect(DB::table($table)->where('created_at', '>', now()->toDateTimeString())->orWhereNull('created_at')->count())->toBe(0, $table);
    }
    // 指す先より前に作ったことになっている行が無い
    expect(DB::table('contracts')->join('projects', 'projects.id', 'contracts.project_id')->whereColumn('contracts.created_at', '<', 'projects.created_at')->count())->toBe(0)
        ->and(DB::table('contracts')->join('engineers', 'engineers.id', 'contracts.engineer_id')->whereColumn('contracts.created_at', '<', 'engineers.created_at')->count())->toBe(0)
        ->and(DB::table('projects')->join('clients', 'clients.id', 'projects.client_id')->whereColumn('projects.created_at', '<', 'clients.created_at')->count())->toBe(0);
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
        // 番号は DB が決めるので比べない。オーナーは、サンプルではない
        $ignored = ['id', 'password', 'user_id', 'client_id', 'project_id', 'engineer_id'];
        $rows = [];
        foreach (['users', 'clients', 'client_contacts', 'projects', 'engineers', 'skill_sheets', 'contracts'] as $table) {
            $rows[$table] = DB::table($table)->when($table === 'users', fn ($users) => $users->where('role', '!=', 'owner'))->orderBy('id')
                ->get(array_values(array_diff(Schema::getColumnListing($table), $ignored)))->toJson();
            expect(DB::table($table)->when($table === 'users', fn ($users) => $users->where('role', '!=', 'owner'))->where('created_at', '>', now()->toDateTimeString())->count())->toBe(0, $table);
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

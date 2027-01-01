<?php

use App\Actions\ContractTerms;
use App\Actions\CorrectContract;
use App\Actions\EndContractEarly;
use App\Actions\RegisterContract;
use App\Enums\ContractPartyType;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentClientSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\OpenedRows;

use function Pest\Laravel\travelTo;

// 開発・テスト用のクライアント・クライアント担当者・案件・契約（ExecPlan 010 U5）

uses(RefreshDatabase::class);

/**
 * @return array<string, int> テーブルごとの件数
 */
function developmentClientDataCounts(): array
{
    return [
        'users' => User::query()->count(),
        'engineer_leads' => EngineerLead::query()->count(),
        'engineers' => Engineer::query()->count(),
        'skill_sheets' => SkillSheet::query()->count(),
        'clients' => Client::query()->count(),
        'client_contacts' => ClientContact::query()->count(),
        'projects' => Project::query()->count(),
        'contracts' => Contract::query()->count(),
    ];
}

test('DatabaseSeeder を2回実行しても件数が変わらず、担当者の行が開発用のユーザーに結ばれ、エンジニアに条件を一度変えた agent_engineer の契約2件と agent_client の契約がある', function () {
    $seed = fn (): int => Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]);

    expect($seed())->toBe(0);
    $counts = developmentClientDataCounts();
    $contracts = Contract::query()->orderBy('id')->get()->toArray();
    expect($seed())->toBe(0)
        ->and(developmentClientDataCounts())->toBe($counts)
        ->and(Contract::query()->orderBy('id')->get()->toArray())->toBe($contracts)
        ->and($counts)->toMatchArray([
            'clients' => 1,
            'client_contacts' => 1,
            'projects' => 1,
            'contracts' => 3,
        ]);

    $contactUser = User::query()->where('email', DevelopmentClientSeeder::CLIENT_CONTACT_EMAIL)->sole();
    $contact = ClientContact::query()->where('user_id', $contactUser->id)->sole();
    $project = Project::query()->sole();
    expect($contact->client_id)->toBe($project->client_id);

    $engineer = User::query()->where('email', DevelopmentEngineerSeeder::ENGINEER_EMAIL)->sole()->engineer;
    expect($engineer)->not->toBeNull();

    $ofType = fn (ContractPartyType $type) => Contract::query()
        ->where('engineer_id', $engineer?->id)
        ->where('project_id', $project->id)
        ->where('contract_party_type', $type)
        ->orderBy('start_date')
        ->get();

    $agentEngineer = $ofType(ContractPartyType::AgentEngineer);
    expect($agentEngineer)->toHaveCount(2);
    [$before, $after] = [$agentEngineer[0], $agentEngineer[1]];
    // 条件を変えた履歴: 旧契約は新しい条件の開始日の前日で閉じ、新しい条件は月の1日から始まり、単価が違う
    expect($before->end_date->copy()->addDay()->toDateString())->toBe($after->start_date->toDateString())
        ->and($after->start_date->day)->toBe(1)
        ->and($after->rate)->not->toBe($before->rate);

    $agentClient = $ofType(ContractPartyType::AgentClient);
    expect($agentClient)->toHaveCount(1)
        ->and($agentClient[0]->start_date->toDateString())->toBe($before->start_date->toDateString())
        ->and($agentClient[0]->end_date->toDateString())->toBe($after->end_date->toDateString())
        ->and($ofType(ContractPartyType::ClientEngineerDirect))->toBeEmpty();
});

test('1回目のシードの後に月をまたいでから再実行しても、件数と契約の行が変わらない', function (string $firstDay, string $laterDay) {
    $seed = fn (): int => Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]);

    travelTo(CarbonImmutable::parse($firstDay));
    expect($seed())->toBe(0);
    $counts = developmentClientDataCounts();
    $contracts = Contract::query()->orderBy('id')->get()->toArray();

    travelTo(CarbonImmutable::parse($laterDay));
    expect($seed())->toBe(0)
        ->and(developmentClientDataCounts())->toBe($counts)
        ->and(Contract::query()->orderBy('id')->get()->toArray())->toBe($contracts);
})->with([
    '翌月' => ['2026-05-20', '2026-06-03'],
    '数か月後' => ['2026-04-10', '2026-09-10'],
    '年をまたぐ' => ['2026-12-31', '2027-01-01'],
]);

test('agent_engineer の契約が1件だけのときに月を進めて再実行すると、その契約の開始日から決めた日に条件を一度変えた2件になる', function (string $firstDay, string $laterDay) {
    $seed = fn (): int => Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]);

    travelTo(CarbonImmutable::parse($firstDay));
    expect($seed())->toBe(0);

    // 条件の変更で足された契約を消し、旧契約の終了日を元に戻して、agent_engineer の契約が1件だけの状態にする
    $agentEngineer = fn () => Contract::query()
        ->where('contract_party_type', ContractPartyType::AgentEngineer)
        ->orderBy('start_date')
        ->get();
    [$before, $after] = [$agentEngineer()[0], $agentEngineer()[1]];
    $originalStart = $before->start_date->toDateString();
    $originalEnd = $after->end_date->toDateString();
    $after->delete();
    $before->end_date = $after->end_date;
    $before->save();
    expect($agentEngineer())->toHaveCount(1)
        ->and($agentEngineer()[0]->end_date->toDateString())->toBe($originalEnd);

    travelTo(CarbonImmutable::parse($laterDay));
    expect($seed())->toBe(0);

    $contracts = $agentEngineer();
    expect($contracts)->toHaveCount(2);
    [$old, $new] = [$contracts[0], $contracts[1]];
    // 変える日は今日ではなく、残っていた契約の開始日の3か月後（月の1日）
    $changeDay = CarbonImmutable::parse($originalStart)->addMonths(3)->toDateString();
    expect($old->id)->toBe($before->id)
        ->and($old->start_date->toDateString())->toBe($originalStart)
        ->and($new->start_date->toDateString())->toBe($changeDay)
        ->and($old->end_date->copy()->addDay()->toDateString())->toBe($changeDay)
        ->and($new->end_date->toDateString())->toBe($originalEnd)
        ->and($new->rate)->not->toBe($old->rate);
})->with([
    '翌月' => ['2026-05-20', '2026-06-03'],
    '年をまたぐ' => ['2026-12-31', '2027-02-01'],
]);

test('agent_client の契約だけを作って止まった後に月を進めて再実行すると、agent_engineer の契約も同じ期間で作られる', function () {
    $seed = fn (): int => Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]);

    travelTo(CarbonImmutable::parse('2026-05-20'));
    expect($seed())->toBe(0);

    // agent_engineer の契約を消し、agent_client の契約だけを作って止まった状態にする
    $agentClient = Contract::query()->where('contract_party_type', ContractPartyType::AgentClient)->sole();
    Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->get()->each->delete();

    travelTo(CarbonImmutable::parse('2026-06-03'));
    expect($seed())->toBe(0);

    $agentEngineer = Contract::query()
        ->where('contract_party_type', ContractPartyType::AgentEngineer)
        ->orderBy('start_date')
        ->get();
    // 起点は今日から求め直した月（2026-03-01）ではなく、残っていた agent_client の開始日
    expect($agentEngineer)->toHaveCount(2)
        ->and($agentEngineer[0]->start_date->toDateString())->toBe($agentClient->start_date->toDateString())
        ->and($agentEngineer[1]->end_date->toDateString())->toBe($agentClient->end_date->toDateString());
});

test('[U6-5] 開発用のエンジニアの agent_engineer の最初の契約を途中終了した後に実行すると、終了コード 0 で、契約は変わらず、触らなかった旨の行が出る', function () {
    travelTo(CarbonImmutable::parse('2026-05-20'));
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain(DevelopmentClientSeeder::CONTRACTS_UNTOUCHED);

    // 最初の agent_engineer の契約（2026年2月1日〜4月30日）を、3月15日で途中終了する
    $first = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->orderBy('start_date')->firstOrFail();
    app(EndContractEarly::class)->handle($first, OpenedRows::key($first), CarbonImmutable::parse('2026-03-15'));
    $counts = developmentClientDataCounts();
    $contracts = Contract::query()->orderBy('id')->get()->toArray();

    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain(DevelopmentClientSeeder::CONTRACTS_UNTOUCHED)
        ->and(developmentClientDataCounts())->toBe($counts)
        ->and(Contract::query()->orderBy('id')->get()->toArray())->toBe($contracts);
});

test('[U6-5] agent_client の契約を開始前に直した後に実行すると、終了コード 0 で、契約は変わらず、触らなかった旨の行が出る', function (array $correction) {
    /** @var array{string, string, ContractPartyType} $correction */
    // 2026年5月20日に作ると、起点は2026年2月1日。今日を起点より前の1月15日に戻してから、開始前の agent_client を直す
    travelTo(CarbonImmutable::parse('2026-05-20'));
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0);
    travelTo(CarbonImmutable::parse('2026-01-15'));
    $agentClient = Contract::query()->where('contract_party_type', ContractPartyType::AgentClient)->sole();
    [$start, $end, $partyType] = $correction;
    app(CorrectContract::class)->handle(
        $agentClient,
        OpenedRows::key($agentClient),
        $agentClient->project()->sole(),
        $agentClient->engineer()->sole(),
        $partyType,
        CarbonImmutable::parse($start),
        CarbonImmutable::parse($end),
        new ContractTerms(rate: 820000, settlementMin: 140, settlementMax: 180, paymentTermsDays: 30),
    );
    $counts = developmentClientDataCounts();
    $contracts = Contract::query()->orderBy('id')->get()->toArray();

    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain(DevelopmentClientSeeder::CONTRACTS_UNTOUCHED)
        ->and(developmentClientDataCounts())->toBe($counts)
        ->and(Contract::query()->orderBy('id')->get()->toArray())->toBe($contracts);
})->with([
    '期間を3月1日からに直した' => [['2026-03-01', '2027-01-31', ContractPartyType::AgentClient]],
    '組み合わせを直接契約に直した' => [['2026-02-01', '2027-01-31', ContractPartyType::ClientEngineerDirect]],
]);

test('Seeder の作る並びの途中か作り終えた形と、組み合わせ・件数・期間のどれかが違えば、契約に触らず、その旨の行が出る', function (Closure $alter) {
    travelTo(CarbonImmutable::parse('2026-05-20'));
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0);
    $alter();
    $contracts = Contract::query()->orderBy('id')->get()->toArray();

    travelTo(CarbonImmutable::parse('2026-06-03'));
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->toContain(DevelopmentClientSeeder::CONTRACTS_UNTOUCHED)
        ->and(Contract::query()->orderBy('id')->get()->toArray())->toBe($contracts);
})->with([
    // agent_client だけで止まった形に見えるが、その終了日を前倒ししてある
    'agent_client だけで、その期間が違う' => [function (): void {
        Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->get()->each->delete();
        app(EndContractEarly::class)->handle(Contract::query()->where('contract_party_type', ContractPartyType::AgentClient)->sole(), OpenedRows::key(Contract::query()->where('contract_party_type', ContractPartyType::AgentClient)->sole()), CarbonImmutable::parse('2026-12-31'));
    }],
    // agent_client だけで止まった形に見え、期間も1年だが、起点が月の途中（Seeder の起点は月の1日）
    'agent_client だけで、起点が月の途中' => [function (): void {
        Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->get()->each->delete();
        travelTo(CarbonImmutable::parse('2026-01-15'));
        $agentClient = Contract::query()->where('contract_party_type', ContractPartyType::AgentClient)->sole();
        app(CorrectContract::class)->handle(
            $agentClient,
            OpenedRows::key($agentClient),
            $agentClient->project()->sole(),
            $agentClient->engineer()->sole(),
            ContractPartyType::AgentClient,
            CarbonImmutable::parse('2026-02-15'),
            CarbonImmutable::parse('2027-02-14'),
            new ContractTerms(rate: 800000, settlementMin: 140, settlementMax: 180, paymentTermsDays: 30),
        );
    }],
    // 作り終えた形に、同じエンジニアと案件の直接契約を足してある
    '作り終えた形に直接契約を足した' => [function (): void {
        $first = Contract::query()->where('contract_party_type', ContractPartyType::AgentClient)->sole();
        app(RegisterContract::class)->handle(
            $first->engineer()->sole(),
            $first->project()->sole(),
            ContractPartyType::ClientEngineerDirect,
            CarbonImmutable::parse('2026-03-01'),
            CarbonImmutable::parse('2026-08-31'),
            new ContractTerms(rate: 700000, settlementMin: null, settlementMax: null, paymentTermsDays: 30),
        );
    }],
]);

test('Seeder の作る形のうち条件の値だけを直した契約は、そのまま作り終えた形とみなし、触らなかった旨の行も出ない', function () {
    travelTo(CarbonImmutable::parse('2026-05-20'));
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0);
    travelTo(CarbonImmutable::parse('2026-01-15'));
    $agentClient = Contract::query()->where('contract_party_type', ContractPartyType::AgentClient)->sole();
    app(CorrectContract::class)->handle(
        $agentClient,
        OpenedRows::key($agentClient),
        $agentClient->project()->sole(),
        $agentClient->engineer()->sole(),
        ContractPartyType::AgentClient,
        CarbonImmutable::parse('2026-02-01'),
        CarbonImmutable::parse('2027-01-31'),
        new ContractTerms(rate: 820000, settlementMin: null, settlementMax: null, paymentTermsDays: 45),
    );
    $contracts = Contract::query()->orderBy('id')->get()->toArray();

    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain(DevelopmentClientSeeder::CONTRACTS_UNTOUCHED)
        ->and(Contract::query()->orderBy('id')->get()->toArray())->toBe($contracts);
});

test('環境が local・testing 以外なら、直に実行しても例外になり、どのテーブルにも行が増えない', function (string $environment) {
    // 開発用のユーザーとエンジニアがいて、環境の制限だけが止める状態にする
    Artisan::call('db:seed', ['--class' => DevelopmentUserSeeder::class, '--no-interaction' => true]);
    Artisan::call('db:seed', ['--class' => DevelopmentEngineerSeeder::class, '--no-interaction' => true]);
    $counts = developmentClientDataCounts();

    $original = app()->environment();
    app()->detectEnvironment(fn (): string => $environment);
    try {
        expect(fn () => Artisan::call('db:seed', ['--class' => DevelopmentClientSeeder::class, '--force' => true]))
            ->toThrow(RuntimeException::class, '開発用のクライアント・案件・契約は、APP_ENV が local か testing のときだけ作る');
    } finally {
        app()->detectEnvironment(fn (): string => $original);
    }

    expect(developmentClientDataCounts())->toBe($counts);
})->with(['production', 'staging', '空文字' => '']);

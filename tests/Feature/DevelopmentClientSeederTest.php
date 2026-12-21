<?php

use App\Enums\ContractPartyType;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentClientSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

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

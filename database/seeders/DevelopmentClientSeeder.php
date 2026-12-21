<?php

namespace Database\Seeders;

use App\Actions\ChangeContractTerms;
use App\Actions\ContractTerms;
use App\Actions\RegisterContract;
use App\Enums\ContractPartyType;
use App\Enums\ProjectStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * 開発・テスト用に、クライアント・クライアント担当者・案件と、開発用のエンジニアの契約を作る（ExecPlan 010 U5）。
 *
 * DevelopmentUserSeeder・DevelopmentEngineerSeeder の後に実行する（開発用のクライアント担当者のユーザーと、
 * 開発用のエンジニアがいなければ例外になる）。local・testing 以外の環境では、何も作る前に例外で止まる。
 * 何度実行しても増えない（クライアントは名前、担当者はユーザー、案件はクライアントと件名で探し、あれば上書きする。
 * 契約は操作（app/Actions）で作るので、既にあれば作らない）。
 *
 * 契約は、エージェント - エンジニア間の契約を一度条件を変えた2件と、エージェント - クライアント間の契約1件。
 * 期間は最初に実行した月を基準にする（開発用のデータが、いつ作っても稼働中の契約を含むように）。
 * 操作は外側のトランザクションで包まない（ExecPlan 010 の Decision Log）
 */
class DevelopmentClientSeeder extends DevelopmentSeeder
{
    /**
     * クライアント担当者のユーザー（DevelopmentUserSeeder::USERS のクライアント担当者）のメールアドレス
     */
    public const CLIENT_CONTACT_EMAIL = 'client@tulpa.test';

    /**
     * 開発用のクライアントの名前（クライアントを探す鍵）
     */
    public const CLIENT_NAME = '開発用のクライアント株式会社';

    /**
     * 開発用の案件の件名（クライアントの中で案件を探す鍵）
     */
    public const PROJECT_TITLE = '販売管理システムの刷新';

    /**
     * クライアント・担当者・案件・契約を作る
     */
    public function run(): void
    {
        $this->ensureDevelopmentEnvironment('開発用のクライアント・案件・契約');

        $contactUser = User::query()->where('email', self::CLIENT_CONTACT_EMAIL)->firstOrFail();
        $engineer = User::query()->where('email', DevelopmentEngineerSeeder::ENGINEER_EMAIL)->firstOrFail()
            ->engineer()->firstOrFail();

        $client = Client::query()->updateOrCreate(['name' => self::CLIENT_NAME], [
            'address' => '東京都千代田区丸の内1-1-1',
            'notes' => '開発用のデータ',
        ]);

        // 持ち主と参照の列は一括代入の対象にしないので、関連から入れる
        $contact = ClientContact::query()->where('user_id', $contactUser->id)->first() ?? new ClientContact;
        $contact->client()->associate($client);
        $contact->user()->associate($contactUser);
        $contact->name = $contactUser->name;
        $contact->email = $contactUser->email;
        $contact->save();

        $project = $client->projects()->updateOrCreate(['title' => self::PROJECT_TITLE], [
            'description' => '販売管理システムを、Laravel で作り直す。要件定義の後の設計から担当する。',
            'skills' => 'PHP、Laravel、MySQL',
            'rate_min' => 600000,
            'rate_max' => 800000,
            'location' => '東京都千代田区（週2日の出社）',
            'utilization_rate' => 100,
            'status' => ProjectStatus::Active,
        ]);

        $this->seedContracts($engineer, $project);
    }

    /**
     * 契約を作る。組み合わせごとに、既にあれば作らない（操作の重なりの規則で落ちないように）
     */
    private function seedContracts(Engineer $engineer, Project $project): void
    {
        // 期間の起点は、どれかの契約が既にあればその最初の開始日（途中で止まった後の再実行でも、最初に実行した月に揃える）。
        // 無ければ、今月の3か月前の1日
        $earliest = Contract::query()
            ->where('project_id', $project->id)
            ->where('engineer_id', $engineer->id)
            ->orderBy('start_date')
            ->first();
        $start = $earliest !== null
            ? CarbonImmutable::parse($earliest->start_date->toDateString())
            : CarbonImmutable::today()->startOfMonth()->subMonths(3);
        $end = $start->addYear()->subDay();

        $existing = fn (ContractPartyType $type) => Contract::query()
            ->where('project_id', $project->id)
            ->where('engineer_id', $engineer->id)
            ->where('contract_party_type', $type)
            ->orderBy('start_date')
            ->get();

        if ($existing(ContractPartyType::AgentClient)->isEmpty()) {
            app(RegisterContract::class)->handle(
                $engineer,
                $project,
                ContractPartyType::AgentClient,
                $start,
                $end,
                new ContractTerms(rate: 800000, settlementMin: 140, settlementMax: 180, paymentTermsDays: 30),
            );
        }

        $agentEngineer = $existing(ContractPartyType::AgentEngineer);
        $first = $agentEngineer->first() ?? app(RegisterContract::class)->handle(
            $engineer,
            $project,
            ContractPartyType::AgentEngineer,
            $start,
            $end,
            new ContractTerms(rate: 600000, settlementMin: 140, settlementMax: 180, paymentTermsDays: 30),
        );

        // 条件を変えるのは、まだ変えていない（契約が1件の）ときだけ。変える日は最初の契約の開始日から決める
        if ($agentEngineer->count() <= 1) {
            $firstStart = CarbonImmutable::parse($first->start_date->toDateString());
            app(ChangeContractTerms::class)->handle(
                $first,
                $firstStart->addMonths(3),
                CarbonImmutable::parse($first->end_date->toDateString()),
                new ContractTerms(rate: 650000, settlementMin: 140, settlementMax: 180, paymentTermsDays: 30),
            );
        }
    }
}

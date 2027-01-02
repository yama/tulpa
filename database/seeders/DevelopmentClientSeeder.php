<?php

namespace Database\Seeders;

use App\Actions\ChangeContractTerms;
use App\Actions\ContractTerms;
use App\Actions\OpenedRow;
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
use Illuminate\Database\Eloquent\Collection;

/**
 * 開発・テスト用に、クライアント・クライアント担当者・案件と、開発用のエンジニアの契約を作る（ExecPlan 010 U5）。
 *
 * DevelopmentUserSeeder・DevelopmentEngineerSeeder の後に実行する（開発用のクライアント担当者のユーザーと、
 * 開発用のエンジニアがいなければ例外になる）。local・testing 以外の環境では、何も作る前に例外で止まる。
 * 何度実行しても増えない（クライアントは名前、担当者はユーザー、案件はクライアントと件名で探し、あれば上書きする。
 * 契約は操作（app/Actions）で作るので、既にあれば作らない。Seeder の作る形と違えば契約に触らない。ExecPlan 011 U6）。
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
     * 開発用のエンジニアと案件の契約が Seeder の作る形と違うので、契約に触らなかったときに出力する行
     */
    public const CONTRACTS_UNTOUCHED = '開発用のエンジニアと案件の契約が、Seeder の作る形と違う（画面で作り変えたなど）ので、契約には触りません。';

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
            'commercial_flow' => '元請けの会社 → 自社',
            'status' => ProjectStatus::Active,
        ]);

        $this->seedContracts($engineer, $project);
    }

    /**
     * 契約を作る。開発用のエンジニアと案件の契約が無いか、Seeder が作る並び（agent_client 1件 → agent_engineer 1件 →
     * その条件の変更）の途中までと、組み合わせ・件数・期間まで一致するときだけ、残りを作る。ほかの形（画面で途中終了した・
     * 開始前に直した・契約を足した、など）なら契約に触らず、その旨を1行出力する（ExecPlan 011 の Decision Log）。
     * 規則に反する契約を作ろうとして止まらないように、また手で作り変えたデータを変えないように
     */
    private function seedContracts(Engineer $engineer, Project $project): void
    {
        $contracts = Contract::query()
            ->where('project_id', $project->id)
            ->where('engineer_id', $engineer->id)
            ->orderBy('start_date')
            ->orderBy('id')
            ->get();

        // 期間の起点は、契約があれば Seeder の並びの最初の契約（agent_client）の開始日（途中で止まった後の再実行でも、
        // 最初に実行した月に揃える）。無ければ、今月の3か月前の1日
        $start = $contracts->isEmpty()
            ? CarbonImmutable::today()->startOfMonth()->subMonths(3)
            : $this->seededStart($contracts);

        if ($start === null) {
            $this->command?->warn(self::CONTRACTS_UNTOUCHED);

            return;
        }

        $end = $start->addYear()->subDay();

        if ($contracts->isEmpty()) {
            app(RegisterContract::class)->handle(
                $engineer,
                $project,
                ContractPartyType::AgentClient,
                $start,
                $end,
                new ContractTerms(rate: 800000, settlementMin: 140, settlementMax: 180, paymentTermsDays: 30),
            );
        }

        $agentEngineer = $contracts->where('contract_party_type', ContractPartyType::AgentEngineer)->values();
        if ($agentEngineer->count() === 2) {
            return;
        }

        $first = $agentEngineer->first() ?? app(RegisterContract::class)->handle(
            $engineer,
            $project,
            ContractPartyType::AgentEngineer,
            $start,
            $end,
            new ContractTerms(rate: 600000, settlementMin: 140, settlementMax: 180, paymentTermsDays: 30),
        );

        // 条件を変える日は、起点から決める（今日からは決めない）
        app(ChangeContractTerms::class)->handle(
            $first,
            OpenedRow::key($first),
            $start->addMonths(3),
            $end,
            new ContractTerms(rate: 650000, settlementMin: 140, settlementMax: 180, paymentTermsDays: 30),
        );
    }

    /**
     * 契約（開始日の順）が Seeder の作る並びの途中までと一致すれば、その起点（agent_client の開始日）。一致しなければ null。
     *
     * 一致とみなすのは次の3つ（起点 S は月の1日、E は S の1年後の前日）。条件の値は比べない
     * - agent_client の S〜E だけ
     * - それに agent_engineer の S〜E
     * - それに代えて agent_engineer の S〜（S の3か月後の前日）と（S の3か月後）〜E（条件を一度変えた後。作り終えた形）
     *
     * @param  Collection<int, Contract>  $contracts
     */
    private function seededStart(Collection $contracts): ?CarbonImmutable
    {
        $period = fn (Contract $contract): array => [$contract->start_date->toDateString(), $contract->end_date->toDateString()];

        $agentClient = $contracts->where('contract_party_type', ContractPartyType::AgentClient)->values();
        $agentEngineer = $contracts->where('contract_party_type', ContractPartyType::AgentEngineer)->values();
        if ($agentClient->count() !== 1 || $agentClient->count() + $agentEngineer->count() !== $contracts->count()) {
            return null;
        }

        $start = CarbonImmutable::parse($agentClient[0]->start_date->toDateString());
        $end = $start->addYear()->subDay();
        $change = $start->addMonths(3);
        if ($start->day !== 1 || $period($agentClient[0]) !== [$start->toDateString(), $end->toDateString()]) {
            return null;
        }

        $expected = match ($agentEngineer->count()) {
            0 => [],
            1 => [[$start->toDateString(), $end->toDateString()]],
            2 => [[$start->toDateString(), $change->subDay()->toDateString()], [$change->toDateString(), $end->toDateString()]],
            default => null,
        };

        return $expected !== null && $agentEngineer->map($period)->all() === $expected ? $start : null;
    }
}

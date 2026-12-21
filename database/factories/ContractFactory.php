<?php

namespace Database\Factories;

use App\Enums\ContractPartyType;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 操作（app/Actions）を通さずに行を作るテスト用の道具。契約の規則（期間の重なり・暦月・値の範囲）は確かめない
 *
 * @extends Factory<Contract>
 */
class ContractFactory extends Factory
{
    /**
     * モデルの既定の状態。組み合わせと期間は固定する（ほかが要るテストは引数で渡す）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'engineer_id' => Engineer::factory(),
            'contract_party_type' => ContractPartyType::AgentEngineer,
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'rate' => fake()->numberBetween(50, 90) * 10000,
            'settlement_min' => 140,
            'settlement_max' => 180,
            'payment_terms_days' => 30,
        ];
    }
}

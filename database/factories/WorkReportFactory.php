<?php

namespace Database\Factories;

use App\Enums\WorkReportStatus;
use App\Models\Contract;
use App\Models\WorkReport;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 操作（app/Actions）を通さずに行を作るテスト用の道具。報告の規則（記録の有無・合計が記録の和か）は確かめない
 *
 * @extends Factory<WorkReport>
 */
class WorkReportFactory extends Factory
{
    /**
     * モデルの既定の状態。提出済みで、対象月・合計・提出日時は固定する（ほかが要るテストは引数で渡す）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contract_id' => Contract::factory(),
            'target_month' => '2027-01-01',
            'status' => WorkReportStatus::Submitted,
            'total_minutes' => 180,
            'submitted_at' => '2027-02-01 09:00:00',
        ];
    }
}

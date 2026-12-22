<?php

namespace Database\Factories;

use App\Models\Contract;
use App\Models\WorkRecord;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 操作（app/Actions）を通さずに行を作るテスト用の道具。記録の規則（契約の期間・作業中の重なり・秒の切り捨て）は確かめない
 *
 * @extends Factory<WorkRecord>
 */
class WorkRecordFactory extends Factory
{
    /**
     * モデルの既定の状態。終わった区間で、日付と時刻は固定する（ほかが要るテストは引数で渡す）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'contract_id' => Contract::factory(),
            'work_date' => '2027-01-15',
            'start_time' => '09:00:00',
            'end_time' => '12:00:00',
        ];
    }

    /**
     * 作業中（作業終了の時刻が無い）の区間
     */
    public function inProgress(): static
    {
        return $this->state(['end_time' => null]);
    }
}

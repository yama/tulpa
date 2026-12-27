<?php

namespace Database\Factories;

use App\Enums\WorkReportEventType;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 操作（app/Actions）を通さずに行を作るテスト用の道具。報告の状態・合計と合うかは確かめない
 *
 * @extends Factory<WorkReportEvent>
 */
class WorkReportEventFactory extends Factory
{
    /**
     * モデルの既定の状態。提出の履歴で、合計と日時は WorkReportFactory の既定に合わせる（ほかが要るテストは引数で渡す）
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'work_report_id' => WorkReport::factory(),
            'type' => WorkReportEventType::Submitted,
            'acted_by_user_id' => User::factory()->engineerRoleOnly(),
            'total_minutes' => 180,
            'comment' => null,
            'occurred_at' => '2027-02-01 09:00:00',
        ];
    }
}

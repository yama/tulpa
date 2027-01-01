<?php

namespace App\View;

use App\Models\EngineerLead;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * ダッシュボードの「今日の面談」に出す人（ExecPlan 038 U4。access-control-and-roles.md「6.20」、ui-and-screen-design.md「3.2」）。出すのは
 * agent/dashboard/today-interviews。メールの設定と定期の実行によらない。面談の時刻を過ぎても、その日の終わりまで出す
 */
final readonly class TodayInterviews
{
    /** 並べる人数の上限（残りの人数は、全員の数で分かる） */
    public const SHOWN = 20;

    /**
     * @param  Collection<int, EngineerLead>  $leads  面談の時刻の早い順
     * @param  int  $count  全員の数
     */
    private function __construct(public Collection $leads, public int $count) {}

    public static function on(CarbonInterface $day): self
    {
        $leads = EngineerLead::query()->interviewOn($day)
            ->with([
                'assignedAgent' => fn ($query) => $query->select(AgentDisplay::NAME_COLUMNS),
                'interviewReminders' => fn ($query) => $query->select(['id', 'engineer_lead_id', 'result', 'reason', 'recorded_at', 'interview_scheduled_at']),
            ])
            ->orderBy('interview_scheduled_at')->orderBy('id')
            ->limit(self::SHOWN)
            ->get(['id', 'name', 'interview_scheduled_at', 'assigned_agent_id']);

        // 並べる人を読んだ後に面談が動いても、出ている行の数を下回らないようにする
        return new self($leads, max($leads->count(), EngineerLead::query()->interviewOn($day)->count()));
    }

    public function isEmpty(): bool
    {
        return $this->leads->isEmpty();
    }
}

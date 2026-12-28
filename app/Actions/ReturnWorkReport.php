<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\User;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 稼働報告をコメント付きで差し戻して、履歴を1件残す（ExecPlan 017 U1。work-record-and-report-design.md「5.3」「5.5」、open-questions.md「2.3」）。
 * 行ってよい人かは、呼ぶ側が先に確かめる（WorkReportPolicy::review）
 *
 * 判定の順（どれかに当たれば、何も変えずに WorkRecordRuleViolationException を投げる）:
 * 1. 行う人のロールが差し戻せる状態でない（isReturnable()）
 * 2. 画面を開いた時点の報告（WorkReportRules::openedKey()）と違う
 * 3. コメントが空か空白だけ
 *
 * ロックの扱いは WorkReportRules
 */
final class ReturnWorkReport
{
    /**
     * コメントが空か空白だけのときの文
     */
    public const COMMENT_REQUIRED = '差戻しのコメントを入力してください。';

    /**
     * @param  WorkReport  $report  契約を読んだもの（読み直すので、渡された値は古くてもよい）
     * @param  string  $openedKey  画面を開いた時点の報告（WorkReportRules::openedKey()）
     * @param  CarbonImmutable  $now  呼ぶ側が受け付けた時点で1回だけ求めた今の時刻
     *
     * @throws WorkRecordRuleViolationException 規則に反した
     */
    public function handle(User $actor, WorkReport $report, string $openedKey, string $comment, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($actor, $report, $openedKey, $comment, $now): void {
            $current = WorkReportRules::lockAndReload($report);

            if (! self::isReturnable($actor->role, $current->status)) {
                throw new WorkRecordRuleViolationException("この稼働報告は{$current->status->label()}なので、差し戻せません。今の状態を確かめてください。");
            }

            WorkReportRules::assertOpened($current, $openedKey);
            $comment = Str::trim($comment);

            if ($comment === '') {
                throw new WorkRecordRuleViolationException(self::COMMENT_REQUIRED);
            }

            WorkReportRules::transition($current, WorkReportStatus::Returned, WorkReportEventType::Returned, $actor, $comment, $now);
        });
    }

    /**
     * そのロールが差し戻せる状態か。確認済みを戻せるのは、エージェントとオーナーだけ（requirements.md「4.8.3」）。
     * 画面が差戻しの欄を出すかも、これで決める
     */
    public static function isReturnable(UserRole $role, WorkReportStatus $status): bool
    {
        return match ($status) {
            WorkReportStatus::Submitted => true,
            WorkReportStatus::Confirmed => in_array($role, [UserRole::Agent, UserRole::Owner], true),
            WorkReportStatus::Draft, WorkReportStatus::Returned => false,
        };
    }
}

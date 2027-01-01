<?php

namespace App\View;

use App\Actions\RegisterEngineerLead;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\WorkReport;
use App\Services\DemoMode;
use App\Services\EngineerRegistrationSettings;
use Carbon\CarbonInterface;

/**
 * エージェントとオーナーのダッシュボードに出す、対応の種類の一覧（ExecPlan 039 U1。ui-and-screen-design.md「3.2」、open-questions.md「2.26」）。
 * まとめ・中身・「今日は対応不要です」は、どれもここが返すものだけで決まる。種類を足すときは、HEADINGS・content() と、同じ名前の中身のビュー
 * （agent/dashboard/ の下）を足す
 *
 * - 停止と失敗の知らせは、登録フォームを開けている間だけ出す（ExecPlan 028 U3、031 U4、033 U3）。デモの間は、設定によらず閉じているので出さない（ExecPlan 040 U2）
 * - 今日の面談は TodayInterviews（ExecPlan 038 U4。Cron の無い環境で面談に気づく手段なので、外さない）
 * - 確認待ちの稼働報告は件数で切らない。全件を見る一覧が、ほかに無いため（ExecPlan 017 U3）
 * - 初回連絡が未実施の人は LEADS_SHOWN 人までで、件数は全員の数（ExecPlan 028 U3）
 */
final readonly class DashboardTasks
{
    /** 種類の名前と見出し（出す順） */
    public const HEADINGS = [
        'registration-full' => '登録フォームの受付',
        'registration-file-full' => '登録フォームのファイル',
        'undelivered-notice' => '新規登録の通知',
        'today-interviews' => EngineerLeadDisplay::TODAY_INTERVIEWS,
        'waiting-reports' => '確認待ちの稼働報告',
        'first-contacts' => '初回連絡が未実施の登録者',
    ];

    /** 初回連絡が未実施の人を並べる上限（残りの人数は、全員の数で分かる） */
    public const LEADS_SHOWN = 20;

    /** 登録フォームについての種類 */
    private const REGISTRATION = ['registration-full', 'registration-file-full', 'undelivered-notice'];

    public function __construct(private EngineerRegistrationSettings $registration, private DemoMode $demo) {}

    /**
     * 今、対応のある種類だけ（出す順）
     *
     * @return list<DashboardTask>
     */
    public function on(CarbonInterface $now): array
    {
        $isOpen = $this->registration->isOpen();
        $isDemo = null;
        $tasks = [];
        foreach (self::HEADINGS as $key => $heading) {
            $content = self::content($key, $isOpen, $now);
            if ($content === null) {
                continue;
            }
            // デモ中かは、登録フォームについて出すものがあるときだけ、1回読む
            if (! in_array($key, self::REGISTRATION, true) || ! ($isDemo ??= $this->demo->isActive())) {
                $tasks[] = new DashboardTask($key, $heading, $content[0], $content[1]);
            }
        }

        return $tasks;
    }

    /**
     * 種類の、単位の付いた件数と、中身のビューへ渡す値（対応が無ければ null）
     *
     * @param  key-of<self::HEADINGS>  $key
     * @return array{?string, array<string, mixed>}|null
     */
    private static function content(string $key, bool $isOpen, CarbonInterface $now): ?array
    {
        return match ($key) {
            'registration-full' => $isOpen && RegisterEngineerLead::hasReachedDailyLimit() ? [null, []] : null,
            'registration-file-full' => $isOpen && RegisterEngineerLead::hasReachedFileTotalLimit() ? [null, []] : null,
            'undelivered-notice' => $isOpen ? self::undeliveredNotice() : null,
            'today-interviews' => self::todayInterviews($now),
            'waiting-reports' => self::waitingReports(),
            'first-contacts' => self::firstContacts(),
        };
    }

    /**
     * いちばん新しい新規登録の通知を、送れなかったこと（open-questions.md「2.20」）
     *
     * @return array{null, array<string, mixed>}|null
     */
    private static function undeliveredNotice(): ?array
    {
        $notice = EngineerLeadMail::latestNotice();

        return $notice?->isUndelivered() === true ? [null, ['notice' => $notice]] : null;
    }

    /**
     * @return array{string, array<string, mixed>}|null
     */
    private static function todayInterviews(CarbonInterface $now): ?array
    {
        $today = TodayInterviews::on($now);

        return $today->isEmpty() ? null : ["{$today->count}人", ['today' => $today]];
    }

    /**
     * @return array{string, array<string, mixed>}|null
     */
    private static function waitingReports(): ?array
    {
        $reports = WorkReport::query()->waitingOnAgentDashboard()->get();

        return $reports->isEmpty() ? null : ["{$reports->count()}件", ['reports' => $reports]];
    }

    /**
     * @return array{string, array<string, mixed>}|null
     */
    private static function firstContacts(): ?array
    {
        $leads = EngineerLead::query()->awaitingFirstContact()
            ->with(['assignedAgent' => fn ($query) => $query->select(AgentDisplay::NAME_COLUMNS), 'latestAcknowledgement'])
            ->orderBy('created_at')->orderBy('id')
            ->limit(self::LEADS_SHOWN)
            ->get(['id', 'name', 'created_at', 'assigned_agent_id']);
        // 並べる人を読んだ後に記録されても、出ている行の数を下回らないようにする
        $count = max($leads->count(), EngineerLead::query()->awaitingFirstContact()->count());

        return $leads->isEmpty() ? null : ["{$count}人", ['leads' => $leads, 'count' => $count]];
    }
}

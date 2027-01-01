<?php

namespace Tests\Support;

use App\Actions\RegisterEngineerLead;
use App\Models\Client;
use App\Models\Contract;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\Project;
use App\Models\WorkReport;
use Carbon\CarbonImmutable;
use Closure;

/**
 * ダッシュボードの対応の種類を、1つずつだけある状態にする（ExecPlan 039 U1 の受け入れ条件の「例の値」）。今は 2027-02-12 10:00
 */
final class DashboardStates
{
    public const NOW = '2027-02-12 10:00:00';

    /** 初回連絡を記録済みにして、「初回連絡が未実施の登録者」に出さないための値 */
    public const CONTACTED = ['first_contacted_at' => '2027-02-10 12:00:00', 'first_contact_method' => 'phone'];

    /**
     * 種類の名前（DashboardTasks::HEADINGS の鍵）ごとの、その種類だけがある状態の作り方。種類を足したら、ここにも足す
     *
     * @return array<string, Closure(): mixed>
     */
    public static function only(): array
    {
        return [
            'registration-full' => fn () => EngineerLead::factory()->count(RegisterEngineerLead::DAILY_LIMIT)->create([...self::CONTACTED, 'created_at' => '2027-02-12 09:00:00']),
            'registration-file-full' => fn () => EngineerLeadFile::factory()->for(self::contacted())->createOne(['size' => EngineerLeadFile::TOTAL_MAX_KILOBYTES * 1024]),
            'undelivered-notice' => fn () => EngineerLeadMail::factory()->for(self::contacted())->failed()->createOne(['recorded_at' => '2027-02-12 09:00:00']),
            'today-interviews' => fn () => self::interviews(1),
            'waiting-reports' => fn () => self::reports(1),
            'first-contacts' => fn () => self::leads(1),
        ];
    }

    /** 初回連絡が済み、ほかに対応の無い見込み */
    public static function contacted(): EngineerLead
    {
        return EngineerLead::factory()->createOne(self::CONTACTED);
    }

    /** 面談が今日の 15:00 で、初回連絡の済んだ見込み */
    public static function interviews(int $count): void
    {
        EngineerLead::factory()->count($count)->create([...self::CONTACTED, 'interview_scheduled_at' => '2027-02-12 15:00:00']);
    }

    /** 初回連絡が未実施の「鈴木 次郎」（登録 2027-02-10 09:15） */
    public static function leads(int $count): void
    {
        EngineerLead::factory()->count($count)->create(['name' => '鈴木 次郎', 'created_at' => '2027-02-10 09:15:00']);
    }

    /** 株式会社見本の、確認待ちの稼働報告。提出は、作った順と逆に古くする */
    public static function reports(int $count): void
    {
        $client = Client::factory()->createOne(['name' => '株式会社見本']);
        foreach (range(1, $count) as $number) {
            WorkReport::factory()->createOne([
                'contract_id' => Contract::factory()->for(Project::factory()->for($client)->createOne(['title' => "案件{$number}"])),
                'target_month' => '2027-01-01',
                'submitted_at' => CarbonImmutable::parse('2027-02-10 09:00:00')->subHours($number),
            ]);
        }
    }
}

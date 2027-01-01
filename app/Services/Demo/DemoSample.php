<?php

namespace App\Services\Demo;

use Carbon\CarbonImmutable;

/**
 * デモのサンプルのデータを、全部入れる（ExecPlan 040。open-questions.md「2.27」）。架空のエージェント会社の1年分。
 *
 * - 乱数を使わず、同じ日に始めれば同じ中身になる。日付はどれも、始めた日から決める
 * - 操作（app/Actions）を通さず、行を直に入れる。業務の規則に合うことは、テスト（DemoSampleTest）が確かめる
 * - 本番で動くので、開発用の依存（Faker と Factory）を使わない
 * - StartDemo のトランザクションの中だけで呼ぶ。表が空であることが前提
 *
 * 表を足すときは、入れるクラスをここから呼ぶ。入れた件数は SampleWriter が数え、StartDemo が確かめる
 */
final class DemoSample
{
    /** サンプルの人のメールアドレスのドメイン。example.com の下なので、どこにも届かない */
    public const MAIL_DOMAIN = 'demo.example.com';

    /**
     * @return array<string, int> 表ごとの、入れた件数
     */
    public function insert(CarbonImmutable $now): array
    {
        $writer = new SampleWriter;
        $calendar = new SampleCalendar($now);
        $plan = SampleContracts::plan($calendar);

        $userIds = SamplePeople::insert($writer, $calendar, $plan);
        $projectIds = SampleClients::insert($writer, $calendar, $plan, $userIds);
        SampleContracts::insert($writer, $plan, SamplePeople::engineerIds($writer, $userIds), $projectIds);

        return $writer->counts();
    }

    /**
     * サンプルの人のメールアドレス（例: engineer-01@demo.example.com）
     */
    public static function email(string $kind, int $number): string
    {
        return sprintf('%s-%02d@%s', $kind, $number, self::MAIL_DOMAIN);
    }
}

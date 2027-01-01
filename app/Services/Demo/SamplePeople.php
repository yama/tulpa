<?php

namespace App\Services\Demo;

use App\Enums\UserRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * サンプルのエージェント・エンジニア・クライアント担当者のユーザーと、エンジニアの記録・スキルシート（ExecPlan 040 U1）。
 *
 * - パスワードは、始めるたびに乱数で決めて捨てる。誰も知らないので、再設定リンクで決め直すまで、誰もログインできない
 * - 画面で案内する3人（それぞれの1番）を最初に入れる。再設定リンクの一覧は作った順なので、オーナーのすぐ後に並ぶ
 */
final class SamplePeople
{
    private const AGENTS = ['木村 由美', '石井 拓也', '前田 さくら', '小川 大輔'];

    /** 無効にしたエージェントの番号 */
    private const INACTIVE_AGENT = 4;

    private const ENGINEERS = [
        '佐々木 翔太', '中村 彩', '山口 健太', '松本 美咲', '井上 直樹', '林 千尋', '清水 隆', '森 陽子', '池田 航', '橋本 恵',
        '阿部 亮', '石川 奈々', '山下 修平', '藤田 愛', '岡田 誠', '長谷川 舞', '村上 圭', '近藤 沙織', '坂本 慎也', '遠藤 結衣',
        '青木 拓海', '藤井 香織', '西村 悠斗', '福田 理恵', '太田 剛', '三浦 楓', '岡本 駿', '松田 麻衣', '中川 聡', '原田 美穂',
        '竹内 陸', '金子 亜希', '和田 雄介', '中山 真由', '石田 光', '上田 里奈', '森田 克也', '柴田 詩織', '酒井 大地', '工藤 瞳',
    ];

    /** スキルシートをまだ登録していないエンジニアの番号の始まり（どれも契約の無い人） */
    private const FIRST_WITHOUT_SKILL_SHEET = 37;

    /** 得意な技術の組。番号の順に繰り返して使う */
    private const STACKS = [
        'PHP、Laravel、MySQL、AWS', 'TypeScript、React、Next.js、Node.js', 'Java、Spring Boot、PostgreSQL', 'Python、Django、PostgreSQL、Docker',
        'Go、gRPC、Kubernetes、Google Cloud', 'Ruby、Ruby on Rails、MySQL', 'Swift、SwiftUI、Firebase', 'Kotlin、Jetpack Compose、Android SDK',
        'AWS、Terraform、Docker、GitHub Actions', 'Vue.js、Nuxt、TypeScript、Figma', 'C#、.NET、Azure、SQL Server',
    ];

    /** AI の使い方。null は未入力 */
    private const AI_SKILLS = [
        'コーディングエージェントで、テストの作成とリファクタリングを進めています。', '生成 AI で設計の案を比べ、レビューの前に見落としを探しています。', null,
        '社内の文書を検索する仕組み（RAG）を、要件の整理から運用まで担当しました。', 'GitHub Copilot を、日々の実装で使っています。',
    ];

    private const INDUSTRIES = ['小売', '物流', '金融', '医療', '教育', '製造', '不動産'];

    private const EXPERIENCES = [
        '%sの会社の業務システムで、要件の整理から設計・実装・運用まで担当しました。5人のチームで、コードレビューも受け持ちました。',
        '%s向けのサービスの立ち上げに、最初の1人として参加しました。画面と API の両方を実装し、公開の後の改善も続けました。',
        '%sの会社の、古いシステムの入れ替えを担当しました。止めずに少しずつ移す計画を立て、2年で終えました。',
        '%s向けの SaaS で、性能の改善と監視の整備を担当しました。遅い画面の応答の時間を、3分の1に縮めました。',
    ];

    /**
     * ユーザーを入れる
     *
     * @param  list<SampleContract>  $plan
     * @return array<int|string, int> メールアドレス => users の id
     */
    public static function insertUsers(SampleWriter $writer, SampleCalendar $calendar, array $plan): array
    {
        $agents = $engineers = $contacts = [];
        foreach (self::AGENTS as $index => $name) {
            $agents[] = [$name, DemoSample::email('agent', $index + 1), UserRole::Agent, $index + 1 !== self::INACTIVE_AGENT, $calendar->recordedAt($calendar->firstDay(-14), 9, daysAgo: 1)];
        }
        foreach (self::ENGINEERS as $index => $name) {
            $engineers[] = [$name, DemoSample::email('engineer', $index + 1), UserRole::Engineer, true, self::engineerCreatedAt($calendar, $plan, $index + 1)];
        }
        foreach (SampleClients::registeredContacts($calendar) as [$name, $email, $createdAt]) {
            $contacts[] = [$name, $email, UserRole::ClientContact, true, $createdAt];
        }

        $guides = [array_shift($engineers), array_shift($contacts), array_shift($agents)];
        // 1つの値を、全員で共有する。決め直した人の値だけが変わる
        $password = Hash::make(Str::random(40));
        $writer->insert('users', array_map(fn (array $person): array => [
            'name' => $person[0],
            'email' => $person[1],
            'role' => $person[2]->value,
            'is_active' => (int) $person[3],
            'password' => $password,
            'created_at' => $person[4],
            'updated_at' => $person[4],
        ], [...array_filter($guides), ...$agents, ...$engineers, ...$contacts]));

        return $writer->ids('users', 'email');
    }

    /**
     * エンジニアの記録とスキルシートを入れる
     *
     * @param  list<SampleContract>  $plan
     * @param  array<int|string, int>  $userIds  メールアドレス => users の id
     * @param  array<int, int>  $leadIds  エンジニアの番号 => 元の見込みの id（登録フォームから入った人だけ）
     */
    public static function insertEngineers(SampleWriter $writer, SampleCalendar $calendar, array $plan, array $userIds, array $leadIds): void
    {
        $writer->insert('engineers', array_map(function (int $number) use ($userIds, $leadIds, $calendar, $plan): array {
            $createdAt = self::engineerCreatedAt($calendar, $plan, $number);

            return ['user_id' => $userIds[DemoSample::email('engineer', $number)], 'engineer_lead_id' => $leadIds[$number] ?? null, 'created_at' => $createdAt, 'updated_at' => $createdAt];
        }, range(1, count(self::ENGINEERS))));
        self::insertSkillSheets($writer, $calendar, $plan, self::engineerIds($writer, $userIds));
    }

    /** 得意な技術 */
    public static function stack(int $number): string
    {
        return self::STACKS[($number - 1) % count(self::STACKS)];
    }

    public static function engineerName(int $number): string
    {
        return self::ENGINEERS[$number - 1];
    }

    /**
     * @param  array<int|string, int>  $userIds  メールアドレス => users の id
     * @return array<int, int> エンジニアの番号 => engineers の id
     */
    public static function engineerIds(SampleWriter $writer, array $userIds): array
    {
        $byUser = $writer->ids('engineers', 'user_id');
        $ids = [];
        foreach (range(1, count(self::ENGINEERS)) as $number) {
            $ids[$number] = $byUser[$userIds[DemoSample::email('engineer', $number)]];
        }

        return $ids;
    }

    /**
     * @param  list<SampleContract>  $plan
     * @param  array<int, int>  $engineerIds
     */
    private static function insertSkillSheets(SampleWriter $writer, SampleCalendar $calendar, array $plan, array $engineerIds): void
    {
        $rows = [];
        foreach (range(1, self::FIRST_WITHOUT_SKILL_SHEET - 1) as $number) {
            $createdAt = CarbonImmutable::parse(self::engineerCreatedAt($calendar, $plan, $number))->addDays(2)->toDateTimeString();
            $rows[] = [
                'engineer_id' => $engineerIds[$number],
                'skills' => self::stack($number),
                'ai_skills' => self::AI_SKILLS[($number - 1) % count(self::AI_SKILLS)],
                'experience' => sprintf(self::EXPERIENCES[($number - 1) % count(self::EXPERIENCES)], self::INDUSTRIES[($number - 1) % count(self::INDUSTRIES)]),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ];
        }
        $writer->insert('skill_sheets', $rows);
    }

    /**
     * 登録した日時。最初の契約の2週間前。契約の無い人は、ここ数か月に散らす
     *
     * @param  list<SampleContract>  $plan
     */
    public static function engineerCreatedAt(SampleCalendar $calendar, array $plan, int $number): string
    {
        $start = SampleContracts::firstStart($plan, engineer: $number);

        return $start === null
            ? $calendar->recordedAt($calendar->today->subDays(10 + 15 * (count(self::ENGINEERS) - $number)), 10, daysAgo: 5)
            : $calendar->recordedAt($start->subDays(14), 10, daysAgo: 5);
    }
}

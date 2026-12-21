<?php

namespace Database\Seeders;

use App\Models\EngineerLead;
use App\Models\User;

/**
 * 開発・テスト用に、開発用のエンジニアのプロフィールと、見込みエンジニアを作る（ExecPlan 009 U2）。
 *
 * DevelopmentUserSeeder の後に実行する（開発用のエンジニアのユーザーがいなければ例外になる）。
 * local・testing 以外の環境では、何も作る前に例外で止まる。
 * 何度実行しても増えない（見込みはメールアドレスで探し、あれば上書きする）。
 */
class DevelopmentEngineerSeeder extends DevelopmentSeeder
{
    /**
     * 正式登録するエンジニア（DevelopmentUserSeeder::USERS のエンジニア）のメールアドレス
     */
    public const ENGINEER_EMAIL = 'engineer@tulpa.test';

    /**
     * まだ正式登録していない見込みエンジニア（鍵はメールアドレス）
     */
    public const UNREGISTERED_LEADS = [
        'lead-sato@tulpa.test' => [
            'name' => '佐藤 花子',
            'profile_text' => 'フロントエンドの開発が5年あります。週3日からのリモートの案件を探しています。',
            'skills' => 'TypeScript、React、Figma',
        ],
        'lead-suzuki@tulpa.test' => [
            'name' => '鈴木 一郎',
            'profile_text' => null,
            'skills' => 'Java、Spring Boot、AWS',
        ],
    ];

    /**
     * エンジニア・スキルシート・見込みエンジニアを作る
     */
    public function run(): void
    {
        $this->ensureDevelopmentEnvironment('開発用のエンジニア');

        $user = User::query()->where('email', self::ENGINEER_EMAIL)->firstOrFail();

        $lead = EngineerLead::query()->updateOrCreate(['email' => self::ENGINEER_EMAIL], [
            'name' => $user->name,
            'profile_text' => '業務システムの開発が10年あります。要件定義から運用まで担当できます。',
            'skills' => 'PHP、Laravel、MySQL',
        ]);

        // 持ち主と参照の列は一括代入の対象にしないので、関連から入れる
        $engineer = $user->engineer()->firstOrNew();
        $engineer->engineerLead()->associate($lead);
        $engineer->save();

        $engineer->skillSheet()->updateOrCreate([], [
            'skills' => 'PHP（10年）、Laravel（6年）、MySQL（10年）、Docker（4年）',
            'ai_skills' => '生成AIを使った設計の壁打ち、コードレビュー、テストの作成',
            'experience' => "販売管理システムの刷新（2年、5人のチームのリーダー）\n予約サイトの新規開発（1年、バックエンド担当）",
        ]);

        foreach (self::UNREGISTERED_LEADS as $email => $values) {
            EngineerLead::query()->updateOrCreate(['email' => $email], $values);
        }
    }
}

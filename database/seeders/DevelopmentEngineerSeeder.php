<?php

namespace Database\Seeders;

use App\Enums\EngineerLeadFileType;
use App\Enums\InterviewSupplementSource;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\InterviewSupplement;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * 開発・テスト用に、開発用のエンジニアのプロフィールと、見込みエンジニアを作る（ExecPlan 009 U2）。
 *
 * DevelopmentUserSeeder の後に実行する（開発用のエンジニアのユーザーがいなければ例外になる）。
 * local・testing 以外の環境では、何も作る前に例外で止まる。
 * 何度実行しても増えない（見込みはメールアドレスで探し、あれば上書きする）。
 * 見込みの1人には、登録フォームで添えたことにするファイルも作る（ExecPlan 031 U1）。
 * 見込みの1人には、リンクから届いたことにする面談の補足も作る（ExecPlan 036 U1）。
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
     * 登録フォームでファイルを添えたことにする見込みエンジニアのメールアドレス
     */
    public const LEAD_WITH_FILE_EMAIL = 'lead-sato@tulpa.test';

    /**
     * リンクから面談の補足が届いたことにする、正式登録の前の見込みエンジニアのメールアドレス
     */
    public const LEAD_WITH_SUPPLEMENT_EMAIL = 'lead-sato@tulpa.test';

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

        $this->attachFile(EngineerLead::query()->where('email', self::LEAD_WITH_FILE_EMAIL)->firstOrFail());
        $this->addSupplementFromLink(EngineerLead::query()->where('email', self::LEAD_WITH_SUPPLEMENT_EMAIL)->firstOrFail());
    }

    /**
     * リンクから届いた補足を1通足す。リンクから届いたものがもうあれば、足さず、変えない
     */
    private function addSupplementFromLink(EngineerLead $lead): void
    {
        if ($lead->interviewSupplements()->where('source', InterviewSupplementSource::Link)->exists()) {
            return;
        }

        (new InterviewSupplement)->forceFill([
            'engineer_lead_id' => $lead->id,
            'source' => InterviewSupplementSource::Link,
            'content' => 'チームの設計を2年まとめた経験を、面談ではうまく話せませんでした。',
            'logged_at' => now(),
        ])->save();
    }

    /**
     * 架空の職務経歴書を、非公開のディスクに置いて添える。場所は、実行するたびに増えないよう固定にし、テストが開発用のファイルを
     * 上書きしたり消したりしないよう、環境ごとに分ける
     */
    private function attachFile(EngineerLead $lead): void
    {
        $content = self::pdf();
        $file = $lead->file()->firstOrNew();
        $file->engineerLead()->associate($lead);
        $file->name = '職務経歴書.pdf';
        $file->path = EngineerLeadFile::DIRECTORY.'/development-'.app()->environment().'.pdf';
        $file->type = EngineerLeadFileType::Pdf;
        $file->size = strlen($content);

        if (! Storage::disk(EngineerLeadFile::DISK)->put($file->path, $content)) {
            throw new RuntimeException('開発用の見込みエンジニアのファイルを置けない');
        }
        $file->save();
    }

    /**
     * 1ページの PDF。開くと、開発用の見本であることが英語で出る（日本語はフォントの埋め込みが要る）
     */
    private static function pdf(): string
    {
        $text = 'BT /F1 18 Tf 60 760 Td (Resume - sample data for development) Tj ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($text)." >>\nstream\n{$text}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $body = "%PDF-1.4\n";
        $table = "0000000000 65535 f \n";
        foreach ($objects as $index => $object) {
            $table .= sprintf("%010d 00000 n \n", strlen($body));
            $body .= ($index + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $count = count($objects) + 1;

        return "{$body}xref\n0 {$count}\n{$table}trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n".strlen($body)."\n%%EOF\n";
    }
}

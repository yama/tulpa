<?php

use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// MySQL・MariaDB では DDL がトランザクションを確定させるので、RefreshDatabase を使わない（MigrationRollbackTest と同じ）。
// 途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

test('[028 U1-5][028 U3][029 U1-8][029 U2-9][029 U3][031 U1] 前からある見込みは、登録フォーム・初回連絡・状態・面談・期日の列を足しても戻しても値が変わらず、足した後は一覧と詳細が開けて「記録なし」、状態が「未判断」と出る', function () {
    // 列の並びを揃えて、値と型を比べる
    $sorted = function (array $values): array {
        ksort($values);

        return $values;
    };
    $row = fn (): array => $sorted((array) DB::table('engineer_leads')->sole());

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        // ExecPlan 028・029・031・033・038 で engineer_leads を変えたか、engineer_leads を指す表を足したもの（古い順）
        $migrations = array_map(function (string $name): Migration {
            $migration = require database_path("migrations/{$name}.php");

            return $migration instanceof Migration ? $migration : throw new UnexpectedValueException("{$name} が Migration を返さない");
        }, [
            '2026_12_29_000100_add_registration_columns_to_engineer_leads_table',
            '2026_12_29_000200_add_first_contact_columns_to_engineer_leads_table',
            '2026_12_29_000201_add_first_contact_method_check_to_engineer_leads_table',
            '2026_12_30_000100_add_status_to_engineer_leads_table',
            '2026_12_30_000101_add_status_check_to_engineer_leads_table',
            '2026_12_30_000200_add_interview_columns_to_engineer_leads_table',
            '2026_12_30_000300_create_interview_notes_table',
            '2026_12_30_000301_add_audience_check_to_interview_notes_table',
            '2026_12_30_000500_create_engineer_lead_files_table',
            '2026_12_30_000501_add_type_check_to_engineer_lead_files_table',
            '2026_12_31_000100_create_engineer_lead_mails_table',
            '2026_12_31_000101_add_type_check_to_engineer_lead_mails_table',
            '2026_12_31_000102_add_result_check_to_engineer_lead_mails_table',
            '2026_12_31_000103_add_reason_check_to_engineer_lead_mails_table',
            '2026_12_31_000104_add_sent_by_user_id_to_engineer_lead_mails_table',
            '2026_12_31_000900_add_interview_scheduled_at_to_engineer_lead_mails_table',
            '2026_12_31_000901_allow_recipient_missing_in_reason_check_on_engineer_lead_mails_table',
            '2026_12_31_000902_allow_interview_reminder_agent_in_type_check_on_engineer_lead_mails_table',
            '2026_12_31_000903_add_reminder_mode_to_engineer_leads_table',
            '2026_12_31_000904_add_reminder_mode_check_to_engineer_leads_table',
            '2026_12_31_000905_allow_sender_missing_in_reason_check_on_engineer_lead_mails_table',
            '2026_12_31_000906_allow_interview_reminder_lead_in_type_check_on_engineer_lead_mails_table',
        ]);
        $run = function (Migration $migration, string $direction): void {
            $step = [$migration, $direction];
            is_callable($step) ? $step() : throw new UnexpectedValueException("マイグレーションに {$direction} が無い");
        };
        $up = fn () => array_map(fn (Migration $migration) => $run($migration, 'up'), $migrations);
        $down = fn () => array_map(fn (Migration $migration) => $run($migration, 'down'), array_reverse($migrations));

        // この計画より前の表と行にする
        $down();
        $before = ['id' => 1, 'name' => '前からの 太郎', 'email' => 'before@example.com', 'profile_text' => '紹介', 'skills' => 'PHP', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-02 09:00:00'];
        expect(Schema::getColumnListing('engineer_leads'))->toEqualCanonicalizing(array_keys($before));
        DB::table('engineer_leads')->insert($before);

        $up();
        $added = ['residence' => null, 'years_of_experience' => null, 'desired_work_style' => null, 'consented_at' => null, 'consent_text' => null, 'assigned_agent_id' => null, 'first_contacted_at' => null, 'first_contact_method' => null, 'status' => null, 'interview_candidates' => null, 'interview_scheduled_at' => null, 'next_action_on' => null, 'reminder_mode' => 'agent'];
        expect($row())->toBe($sorted([...$before, ...$added]));

        actingAs(User::factory()->agent()->createOne());
        get(route('agent.engineers.index'))->assertOk()->assertSeeInOrder(['前からの 太郎', '未判断', '2026-12-01 09:00']);
        get(route('agent.engineers.leads.show', EngineerLead::query()->sole()))->assertOk()
            ->assertSeeInOrder(['初回連絡', '未実施', '今の状態', '未判断', '面談の候補日時', '記録なし', '面談の確定日時', '記録なし', '今の期日', '記録なし', '居住地', '未登録', 'スキルシートか職務経歴書', 'なし', '同意の日時', '記録なし', '同意のときに示した文', '記録なし']);

        // 足した列に値がある行があっても戻せる
        DB::table('engineer_leads')->update(['residence' => '東京都', 'years_of_experience' => 8, 'desired_work_style' => '週4日', 'consented_at' => '2027-01-05 10:00:00', 'consent_text' => '文', 'assigned_agent_id' => User::query()->value('id'), 'first_contacted_at' => '2027-01-05 15:30:00', 'first_contact_method' => 'email', 'status' => 'not_pursued', 'interview_candidates' => '1/12 午後', 'interview_scheduled_at' => '2027-01-14 10:00:00', 'next_action_on' => '2027-01-08', 'reminder_mode' => 'lead']);
        DB::table('interview_notes')->insert(['engineer_lead_id' => 1, 'author_user_id' => User::query()->value('id'), 'audience' => 'internal', 'content' => '本文', 'logged_at' => '2027-01-08 10:00:00']);
        DB::table('engineer_lead_files')->insert(['engineer_lead_id' => 1, 'name' => '職務経歴書.docx', 'path' => 'engineer-lead-files/a.docx', 'type' => 'docx', 'size' => 1]);
        $down();
        expect($row())->toBe($sorted($before))
            ->and(Schema::hasTable('interview_notes'))->toBeFalse()
            ->and(Schema::hasTable('engineer_lead_files'))->toBeFalse();
        $up();
        expect($row())->toBe($sorted([...$before, ...$added]));
    } finally {
        RefreshDatabaseState::$migrated = false;
    }
});

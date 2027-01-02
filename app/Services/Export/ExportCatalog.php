<?php

namespace App\Services\Export;

use App\Actions\WorkReportRules;
use App\Enums\ContractPartyType;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use Illuminate\Database\Query\Builder;

/**
 * 書き出す CSV の種類と列の、ただ1つの一覧（ExecPlan 042。access-control-and-roles.md「6.23」）。
 *
 * - 出すのは、オーナーが今の画面で見られるものだけ。列は1つずつ並べる
 * - 出さない表と列も、理由を付けて並べる。表か列を足したら、どちらかに足す。足さないとテスト（ExportCatalogTest）が落ちる
 */
final class ExportCatalog
{
    private const LEAD = '見込みエンジニアと面談の情報（open-questions.md「7.37」）';

    private const SECRET = '秘密の値';

    private const NOT_SHOWN = 'オーナーの今の画面に無い';

    private const LINK_ONLY = '表をつなぐためだけの番号。相手は氏名か名前で出す';

    private const ROW_NUMBER = '行の番号。今の画面に無い';

    private const TIMESTAMPS = '行を作った日時と直した日時。今の画面に無い';

    /** 表ごと出さないもの => 理由 */
    public const WITHHELD_TABLES = [
        'engineer_leads' => self::LEAD,
        'engineer_lead_files' => self::LEAD,
        'engineer_lead_mails' => self::LEAD,
        'interview_notes' => self::LEAD,
        'interview_supplements' => self::LEAD,
        'interview_supplement_links' => self::LEAD,
        'password_reset_tokens' => self::SECRET,
        'sessions' => self::SECRET,
        'push_subscriptions' => self::SECRET,
        'invitations' => '済むと消える途中の情報。登録リンクのハッシュも持つ',
        'work_record_revisions' => 'オーナーに見せない（WorkRecordPolicy）',
        'password_reset_events' => '業務の控えに要らない',
    ];

    /** 出す表の中の、出さない列 => 理由 */
    public const WITHHELD_COLUMNS = [
        'users.password' => self::SECRET,
        'users.remember_token' => self::SECRET,
        'users.email_verified_at' => self::NOT_SHOWN,
        'users.created_at' => self::TIMESTAMPS,
        'users.updated_at' => self::TIMESTAMPS,
        'clients.created_at' => self::TIMESTAMPS,
        'clients.updated_at' => self::TIMESTAMPS,
        'client_contacts.created_at' => self::TIMESTAMPS,
        'client_contacts.updated_at' => self::TIMESTAMPS,
        'projects.created_at' => self::TIMESTAMPS,
        'projects.updated_at' => self::TIMESTAMPS,
        'engineers.user_id' => self::LINK_ONLY,
        'engineers.engineer_lead_id' => self::LEAD,
        'engineers.created_at' => self::TIMESTAMPS,
        'engineers.updated_at' => self::TIMESTAMPS,
        'skill_sheets.id' => self::ROW_NUMBER,
        'skill_sheets.engineer_id' => self::LINK_ONLY,
        'skill_sheets.created_at' => self::TIMESTAMPS,
        'skill_sheets.updated_at' => self::TIMESTAMPS,
        'contracts.created_at' => self::TIMESTAMPS,
        'contracts.updated_at' => self::TIMESTAMPS,
        'work_records.id' => self::ROW_NUMBER,
        'work_records.created_at' => self::TIMESTAMPS,
        'work_records.updated_at' => self::TIMESTAMPS,
        'work_reports.created_at' => self::TIMESTAMPS,
        'work_reports.updated_at' => self::TIMESTAMPS,
        'work_report_events.id' => self::ROW_NUMBER,
        'work_report_events.acted_by_user_id' => self::LINK_ONLY,
        'work_report_events.work_report_file_id' => self::LINK_ONLY,
        'work_report_files.id' => self::ROW_NUMBER,
        'work_report_files.path' => 'サーバーの中の置き場所',
        'work_report_files.type' => self::NOT_SHOWN,
        'work_report_files.size' => self::NOT_SHOWN,
        'work_report_files.created_at' => self::TIMESTAMPS,
        'work_report_files.updated_at' => self::TIMESTAMPS,
    ];

    /**
     * @return non-empty-list<ExportSheet> 画面に並べる順
     */
    public static function all(): array
    {
        return [
            self::users(),
            self::clients(),
            self::clientContacts(),
            self::projects(),
            self::engineers(),
            self::contracts(),
            self::workRecords(),
            self::workReports(),
            self::workReportEvents(),
        ];
    }

    public static function find(string $type): ?ExportSheet
    {
        foreach (self::all() as $sheet) {
            if ($sheet->type === $type) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * 出すか出さないかが決まっていない（どちらにも無いか、両方にある）「表.列」（無ければ空）。テストが、業務の表の全部の列を渡す
     *
     * @param  array<string, list<string>>  $tables  表の名前 => 列の名前
     * @return list<string>
     */
    public static function undecided(array $tables): array
    {
        $exported = array_merge(...array_map(fn (ExportSheet $sheet): array => $sheet->sources(), self::all()));
        $undecided = [];
        foreach ($tables as $table => $columns) {
            foreach ($columns as $column) {
                $name = "{$table}.{$column}";
                if (in_array($name, $exported, true) === (isset(self::WITHHELD_TABLES[$table]) || isset(self::WITHHELD_COLUMNS[$name]))) {
                    $undecided[] = $name;
                }
            }
        }

        return $undecided;
    }

    private static function users(): ExportSheet
    {
        return new ExportSheet('users', 'ユーザー', 'users', [
            ExportColumn::number('ユーザーの番号', 'users.id'),
            ExportColumn::text('氏名', 'users.name'),
            ExportColumn::text('メールアドレス', 'users.email'),
            ExportColumn::word('ロール', ['users.role'], fn (array $row): string => UserRole::from((string) $row['users.role'])->label()),
            // ほかのロールでは、この列で無効かは決まらない（User::isDeactivated()）
            ExportColumn::word('有効か（エージェントだけ）', ['users.is_active', 'users.role'], fn (array $row): ?string => $row['users.role'] === UserRole::Agent->value ? self::yesOrNo($row['users.is_active'] === '1') : null),
        ]);
    }

    private static function clients(): ExportSheet
    {
        return new ExportSheet('clients', 'クライアント', 'clients', [
            ExportColumn::number('クライアントの番号', 'clients.id'),
            ExportColumn::text('クライアント名', 'clients.name'),
            ExportColumn::text('住所', 'clients.address'),
            ExportColumn::text('社内用メモ', 'clients.notes'),
        ]);
    }

    private static function clientContacts(): ExportSheet
    {
        return new ExportSheet('client-contacts', 'クライアント担当者', 'client_contacts', [
            ExportColumn::number('クライアント担当者の番号', 'client_contacts.id'),
            ExportColumn::number('クライアントの番号', 'client_contacts.client_id'),
            ExportColumn::text('クライアント名', 'clients.name'),
            ExportColumn::text('氏名', 'client_contacts.name'),
            ExportColumn::text('メールアドレス', 'client_contacts.email'),
            ExportColumn::word('有効か', ['client_contacts.is_active'], fn (array $row): string => self::yesOrNo($row['client_contacts.is_active'] === '1')),
            ExportColumn::word('登録済みか', ['client_contacts.user_id'], fn (array $row): string => self::yesOrNo($row['client_contacts.user_id'] !== null)),
        ], fn (Builder $query): Builder => $query->leftJoin('clients', 'clients.id', '=', 'client_contacts.client_id'));
    }

    private static function projects(): ExportSheet
    {
        return new ExportSheet('projects', '案件', 'projects', [
            ExportColumn::number('案件の番号', 'projects.id'),
            ExportColumn::number('クライアントの番号', 'projects.client_id'),
            ExportColumn::text('クライアント名', 'clients.name'),
            ExportColumn::text('案件名', 'projects.title'),
            ExportColumn::word('状態', ['projects.status'], fn (array $row): string => ProjectStatus::from((string) $row['projects.status'])->label()),
            ExportColumn::text('概要', 'projects.description'),
            ExportColumn::text('必要スキル', 'projects.skills'),
            ExportColumn::number('単価レンジの下限（月額・税抜・円）', 'projects.rate_min'),
            ExportColumn::number('単価レンジの上限（月額・税抜・円）', 'projects.rate_max'),
            ExportColumn::text('勤務地', 'projects.location'),
            ExportColumn::number('稼働率（%）', 'projects.utilization_rate'),
            ExportColumn::text('商流', 'projects.commercial_flow'),
        ], fn (Builder $query): Builder => $query->leftJoin('clients', 'clients.id', '=', 'projects.client_id'));
    }

    private static function engineers(): ExportSheet
    {
        return new ExportSheet('engineers', 'エンジニア', 'engineers', [
            ExportColumn::number('エンジニアの番号', 'engineers.id'),
            ExportColumn::text('氏名', 'users.name'),
            ExportColumn::text('メールアドレス', 'users.email'),
            ExportColumn::text('スキル', 'skill_sheets.skills'),
            ExportColumn::text('AIスキル', 'skill_sheets.ai_skills'),
            ExportColumn::text('経験', 'skill_sheets.experience'),
        ], fn (Builder $query): Builder => $query
            ->leftJoin('users', 'users.id', '=', 'engineers.user_id')
            ->leftJoin('skill_sheets', 'skill_sheets.engineer_id', '=', 'engineers.id'));
    }

    private static function contracts(): ExportSheet
    {
        return new ExportSheet('contracts', '契約', 'contracts', [
            ExportColumn::number('契約の番号', 'contracts.id'),
            ExportColumn::number('クライアントの番号', 'projects.client_id'),
            ExportColumn::text('クライアント名', 'clients.name'),
            ExportColumn::number('案件の番号', 'contracts.project_id'),
            ExportColumn::text('案件名', 'projects.title'),
            ExportColumn::number('エンジニアの番号', 'contracts.engineer_id'),
            ExportColumn::text('エンジニアの氏名', 'users.name'),
            ExportColumn::word('当事者の組み合わせ', ['contracts.contract_party_type'], fn (array $row): string => ContractPartyType::from((string) $row['contracts.contract_party_type'])->label()),
            ExportColumn::date('開始日', 'contracts.start_date'),
            ExportColumn::date('終了日', 'contracts.end_date'),
            ExportColumn::number('単価（月額・税抜・円）', 'contracts.rate'),
            ExportColumn::number('精算幅の下限（時間）', 'contracts.settlement_min'),
            ExportColumn::number('精算幅の上限（時間）', 'contracts.settlement_max'),
            ExportColumn::number('支払いサイト（月末締めの日数）', 'contracts.payment_terms_days'),
        ], fn (Builder $query): Builder => self::joinContractNames($query)->leftJoin('clients', 'clients.id', '=', 'projects.client_id'));
    }

    private static function workRecords(): ExportSheet
    {
        return new ExportSheet('work-records', '稼働記録', 'work_records', [
            ExportColumn::number('契約の番号', 'work_records.contract_id'),
            ExportColumn::text('案件名', 'projects.title'),
            ExportColumn::text('エンジニアの氏名', 'users.name'),
            ExportColumn::date('日付', 'work_records.work_date'),
            ExportColumn::time('作業開始', 'work_records.start_time'),
            ExportColumn::time('作業終了', 'work_records.end_time'),
        ], fn (Builder $query): Builder => self::joinContractNames($query->leftJoin('contracts', 'contracts.id', '=', 'work_records.contract_id')));
    }

    private static function workReports(): ExportSheet
    {
        return new ExportSheet('work-reports', '稼働報告', 'work_reports', [
            ExportColumn::number('稼働報告の番号', 'work_reports.id'),
            ExportColumn::number('契約の番号', 'work_reports.contract_id'),
            ExportColumn::text('案件名', 'projects.title'),
            ExportColumn::text('エンジニアの氏名', 'users.name'),
            ExportColumn::month('対象月', 'work_reports.target_month'),
            ExportColumn::word('状態', ['work_reports.status'], fn (array $row): string => WorkReportStatus::from((string) $row['work_reports.status'])->label()),
            // 画面が提出の合計を出さない報告（差戻しの間で、ファイルの無いもの）では、画面と違う値になるので空にする
            ExportColumn::number('合計（分）', 'work_reports.total_minutes', ['work_reports.status', 'work_reports.work_report_file_id'],
                fn (array $row): bool => WorkReportRules::showsSubmittedTotal(WorkReportStatus::from((string) $row['work_reports.status']), $row['work_reports.work_report_file_id'] !== null)),
            ExportColumn::date('提出日時', 'work_reports.submitted_at'),
            ExportColumn::text('現場指定のファイル', 'work_report_files.name'),
        ], fn (Builder $query): Builder => self::joinContractNames($query->leftJoin('contracts', 'contracts.id', '=', 'work_reports.contract_id'))
            ->leftJoin('work_report_files', 'work_report_files.id', '=', 'work_reports.work_report_file_id'));
    }

    private static function workReportEvents(): ExportSheet
    {
        return new ExportSheet('work-report-events', '稼働報告の履歴', 'work_report_events', [
            ExportColumn::number('稼働報告の番号', 'work_report_events.work_report_id'),
            ExportColumn::word('操作', ['work_report_events.type'], fn (array $row): string => WorkReportEventType::from((string) $row['work_report_events.type'])->label()),
            ExportColumn::date('日時', 'work_report_events.occurred_at'),
            ExportColumn::text('行った人', 'users.name'),
            ExportColumn::number('合計（分）', 'work_report_events.total_minutes'),
            ExportColumn::text('現場指定のファイル', 'work_report_files.name'),
            ExportColumn::text('コメント', 'work_report_events.comment'),
        ], fn (Builder $query): Builder => $query
            ->leftJoin('users', 'users.id', '=', 'work_report_events.acted_by_user_id')
            ->leftJoin('work_report_files', 'work_report_files.id', '=', 'work_report_events.work_report_file_id'));
    }

    /**
     * 契約の案件と、エンジニアのユーザーをつなぐ
     */
    private static function joinContractNames(Builder $query): Builder
    {
        return $query
            ->leftJoin('projects', 'projects.id', '=', 'contracts.project_id')
            ->leftJoin('engineers', 'engineers.id', '=', 'contracts.engineer_id')
            ->leftJoin('users', 'users.id', '=', 'engineers.user_id');
    }

    private static function yesOrNo(bool $value): string
    {
        return $value ? 'はい' : 'いいえ';
    }
}

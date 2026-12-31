<?php

use App\Enums\ContractPartyType;
use App\Enums\EngineerLeadMailReason;
use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use App\Enums\InterviewReminderMode;
use App\Enums\InvitationMailReason;
use App\Enums\InvitationMailResult;
use App\Enums\PasswordResetEventType;
use App\Enums\ProjectStatus;
use App\Enums\UserRole;
use App\Enums\WorkReportEventType;
use App\Enums\WorkReportFileType;
use App\Enums\WorkReportStatus;
use App\Models\Contract;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\Invitation;
use App\Models\PasswordResetEvent;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Models\WorkReportFile;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

// Enum の列の CHECK 制約が、アプリを通らない書き込み（DB::table()）を拒否する（ExecPlan 014 U1、data-model.md「7.1」）。
// 拒否は、CHECK 違反のエラー番号（MySQL 3819・MariaDB 4025）と、文に制約名を含む QueryException で判定する。
// 行のほかの列は正しい値で作るので、NOT NULL・一意・外部キーの例外では通らない。
// 制約の張り替え（外すと張るを1つの文で）は DDL なので、RefreshDatabase を使わない EnumCheckConstraintSwapTest で確かめる

uses(RefreshDatabase::class);

// 正しい値だけの行を1件作り、その id を返す
$createRow = fn (string $table): int => match ($table) {
    'users' => User::factory()->owner()->createOne()->id,
    'projects' => Project::factory()->createOne()->id,
    'contracts' => Contract::factory()->createOne()->id,
    'work_reports' => WorkReport::factory()->createOne()->id,
    'work_report_events' => WorkReportEvent::factory()->createOne()->id,
    'work_report_files' => WorkReportFile::factory()->createOne()->id,
    'password_reset_events' => PasswordResetEvent::factory()->createOne()->id,
    'engineer_lead_mails' => EngineerLeadMail::factory()->createOne()->id,
    'invitations' => Invitation::factory()->createOne()->id,
    'engineer_leads' => EngineerLead::factory()->createOne()->id,
    default => throw new InvalidArgumentException("行の作り方を知らない表: {$table}"),
};

// 文字列の BackedEnum のすべての値
$enumValues = function (string $enum): array {
    if (! is_subclass_of($enum, BackedEnum::class)) {
        throw new InvalidArgumentException("BackedEnum でない: {$enum}");
    }

    return array_map(fn (BackedEnum $case): string => (string) $case->value, $enum::cases());
};

// 正しい行を作って消し、同じ値（列だけ $value に替える）を DB::table() で挿入する。消すのは一意の列（email など）を空けるため
$insertCopy = function (string $table, string $column, string $value) use ($createRow): void {
    $id = $createRow($table);
    $row = (array) DB::table($table)->where('id', $id)->first();
    DB::table($table)->where('id', $id)->delete();
    DB::table($table)->insert([...$row, $column => $value]);
};

$expectCheckViolation = function (callable $write, string $constraint, string $value): void {
    try {
        $write();
    } catch (QueryException $e) {
        expect($e->errorInfo[1] ?? null)->toBeIn([3819, 4025], "CHECK 違反でない例外（値: '{$value}'）: {$e->getMessage()}")
            ->and($e->getMessage())->toContain($constraint);

        return;
    }

    throw new RuntimeException("Enum に無い値 '{$value}' の書き込みが {$constraint} に拒否されなかった");
};

dataset('enum check columns', [
    'users.role' => ['users', 'role', UserRole::class],
    'projects.status' => ['projects', 'status', ProjectStatus::class],
    'contracts.contract_party_type' => ['contracts', 'contract_party_type', ContractPartyType::class],
    'work_reports.status' => ['work_reports', 'status', WorkReportStatus::class],
    'work_report_events.type' => ['work_report_events', 'type', WorkReportEventType::class],
    'work_report_files.type' => ['work_report_files', 'type', WorkReportFileType::class],
    'password_reset_events.type' => ['password_reset_events', 'type', PasswordResetEventType::class],
    'engineer_lead_mails.type' => ['engineer_lead_mails', 'type', EngineerLeadMailType::class],
    'engineer_lead_mails.result' => ['engineer_lead_mails', 'result', EngineerLeadMailResult::class],
    'engineer_lead_mails.reason' => ['engineer_lead_mails', 'reason', EngineerLeadMailReason::class],
    'engineer_leads.reminder_mode' => ['engineer_leads', 'reminder_mode', InterviewReminderMode::class],
    'invitations.mail_result' => ['invitations', 'mail_result', InvitationMailResult::class],
    'invitations.mail_reason' => ['invitations', 'mail_reason', InvitationMailReason::class],
]);

test('Enum の外の値の更新と挿入を拒否する', function (string $table, string $column, string $enum) use ($createRow, $insertCopy, $expectCheckViolation, $enumValues) {
    $constraint = "{$table}_{$column}_check";
    $values = $enumValues($enum);
    $invalid = [
        'not_in_enum',
        ...array_map(fn (string $value): string => strtoupper($value), $values),
        ...array_map(fn (string $value): string => $value.' ', $values),
    ];

    foreach ($invalid as $value) {
        $id = $createRow($table);
        $expectCheckViolation(fn () => DB::table($table)->where('id', $id)->update([$column => $value]), $constraint, $value);
        $expectCheckViolation(fn () => $insertCopy($table, $column, $value), $constraint, $value);
    }
})->with('enum check columns');

test('Enum の値の更新と挿入は通る', function (string $table, string $column, string $enum) use ($createRow, $insertCopy, $enumValues) {
    $values = $enumValues($enum);
    expect($values)->not->toBeEmpty();

    foreach ($values as $value) {
        $id = $createRow($table);
        DB::table($table)->where('id', $id)->update([$column => $value]);
        expect(DB::table($table)->where('id', $id)->value($column))->toBe($value);

        $insertCopy($table, $column, $value);
    }

    // 挿入した行は、更新した行と同じ数だけ値ごとに残る
    $stored = DB::table($table)->pluck($column)->countBy()->all();
    expect($stored)->toBe(array_fill_keys($values, 2));
})->with('enum check columns');

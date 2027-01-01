<?php

namespace Tests\Support;

use App\Actions\StartDemo;
use App\Models\DemoRun;
use App\Models\User;
use App\Services\DemoTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * デモモード（ExecPlan 040）のテストの道具。今は 2027-03-10 10:00 で、オーナーは「高橋 一郎」
 */
final class DemoData
{
    public const NOW = '2027-03-10 10:00:00';

    /** 前後で変わってよい表（キャッシュとセッション） */
    private const VOLATILE = ['cache', 'cache_locks', 'sessions'];

    /** 1行を作るときに、CHECK 制約に合わせて決める値 */
    private const VALUES = [
        'work_report_events' => ['type' => 'submitted'],
        'work_reports' => ['status' => 'submitted'],
        'work_report_files' => ['type' => 'pdf'],
        'contracts' => ['contract_party_type' => 'agent_engineer'],
        'invitations' => ['type' => 'engineer'],
        'interview_notes' => ['audience' => 'internal'],
        'interview_supplements' => ['source' => 'engineer', 'content' => '文'],
        'interview_supplement_links' => ['received_count' => 0],
        'engineer_lead_files' => ['type' => 'pdf'],
        'engineer_lead_mails' => ['type' => 'registration_notice', 'result' => 'sent'],
        'projects' => ['status' => 'active'],
        'users' => ['role' => 'agent'],
        'password_reset_events' => ['type' => 'completed'],
    ];

    public static function owner(): User
    {
        return User::factory()->owner()->createOne(['name' => '高橋 一郎', 'email' => 'owner@tulpa.test']);
    }

    /** オーナー1人だけの環境で、デモを始める */
    public static function start(?User $owner = null): User
    {
        $owner ??= self::owner();
        app(StartDemo::class)->handle($owner);

        return $owner;
    }

    /** 今の画面に出る件数の目印 */
    public static function seen(User $owner): string
    {
        return DemoRun::query()->sole()->seenKey(DemoTables::counts($owner->id));
    }

    /**
     * DB の全部の表の名前
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        return array_column(Schema::getTables(DB::connection()->getDatabaseName()), 'name');
    }

    /**
     * キャッシュとセッションのほかの、全部の表の中身（表の名前 => 行の並び）
     *
     * @return array<string, list<string>>
     */
    public static function snapshot(): array
    {
        $contents = [];
        foreach (array_diff(self::tables(), self::VOLATILE) as $table) {
            $rows = DB::table($table)->get()->map(fn (object $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->all();
            sort($rows);
            $contents[$table] = $rows;
        }

        return $contents;
    }

    /**
     * 導入の手順書（docs/setup/installation.md）に書いた SQL のうち、$start で始まる、ただ1つの文
     */
    public static function guideSql(string $start): string
    {
        preg_match_all('/```sql\n(.+?)```/s', (string) file_get_contents(base_path('docs/setup/installation.md')), $matches);
        $found = array_values(array_filter(array_map(trim(...), $matches[1]), fn (string $sql): bool => str_starts_with($sql, $start)));

        return count($found) === 1 ? $found[0] : throw new RuntimeException("手順書に、{$start} の SQL が1つだけでない");
    }

    /**
     * 指す先の行を作らずに、その表にだけ1行を入れる（外部キーの検査を、入れる間だけ止める）
     *
     * @param  array<string, int|string>  $values
     */
    public static function insertAlone(string $table, array $values = []): void
    {
        $row = [...self::VALUES[$table] ?? [], ...$values];
        foreach (Schema::getColumns($table) as $column) {
            if (isset($row[$column['name']]) || $column['auto_increment'] || $column['nullable'] || $column['default'] !== null) {
                continue;
            }
            $row[$column['name']] = match ($column['type_name']) {
                'date', 'datetime', 'timestamp' => '2027-03-01',
                'time' => '10:00:00',
                'bigint', 'int', 'smallint', 'tinyint' => 999,
                default => 'x',
            };
        }
        Schema::withoutForeignKeyConstraints(fn () => DB::table($table)->insert($row));
    }
}

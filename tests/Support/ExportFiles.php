<?php

namespace Tests\Support;

use App\Enums\WorkReportEventType;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\SkillSheet;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Models\WorkReportFile;
use App\Services\DemoTables;
use App\Services\Export\ExportCatalog;
use App\Services\Export\ExportSheet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

/**
 * データの書き出し（ExecPlan 042）のテストの道具。今は 2027-02-12 10:00 で、オーナーは高橋、エンジニアは山田 花子、クライアントは株式会社見本、案件は案件A
 */
final class ExportFiles
{
    public const NOW = '2027-02-12 10:00:00';

    public const BOM = "\xEF\xBB\xBF";

    /**
     * 例の値の一式
     *
     * @return array{owner: User, client: Client, contact: ClientContact, project: Project, engineer: Engineer, contract: Contract, record: WorkRecord, report: WorkReport}
     */
    public static function example(): array
    {
        $owner = User::factory()->owner()->createOne(['name' => '高橋 一郎', 'email' => 'takahashi@example.com']);
        $client = Client::factory()->createOne(['name' => '株式会社見本', 'address' => '東京都見本区1-2-3', 'notes' => '請求書は月初に送る']);
        $contact = ClientContact::factory()->for($client)->createOne(['name' => '見本 太郎', 'email' => 'taro@example.com']);
        $project = Project::factory()->for($client)->createOne([
            'title' => '案件A', 'description' => '概要の文', 'skills' => 'PHP', 'rate_min' => 600000, 'rate_max' => 800000, 'location' => '見本駅', 'utilization_rate' => 100, 'commercial_flow' => '元請けの見本 → 自社', 'status' => 'active',
        ]);
        $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly()->state(['name' => '山田 花子', 'email' => 'hanako@example.com']))->createOne();
        SkillSheet::factory()->for($engineer)->create(['skills' => 'Laravel', 'ai_skills' => 'Claude', 'experience' => '10年']);
        $contract = Contract::factory()->for($project)->for($engineer)->createOne(['start_date' => '2027-01-01', 'end_date' => '2027-04-30', 'rate' => 700000]);
        $record = WorkRecord::factory()->for($contract)->createOne();
        $file = WorkReportFile::factory()->createOne(['name' => '1月の報告.pdf']);
        $report = WorkReport::factory()->for($contract)->createOne(['total_minutes' => 9600, 'work_report_file_id' => $file->id]);
        WorkReportEvent::factory()->for($report)->create([
            'type' => WorkReportEventType::Submitted, 'acted_by_user_id' => $engineer->user_id, 'total_minutes' => 9600, 'work_report_file_id' => $file->id,
        ]);

        return compact('owner', 'client', 'contact', 'project', 'engineer', 'contract', 'record', 'report');
    }

    /**
     * @return list<string> 9つの種類（URL に入れる名前）
     */
    public static function types(): array
    {
        return array_map(fn (ExportSheet $sheet): string => $sheet->type, ExportCatalog::all());
    }

    /**
     * オーナーが CSV を受け取る
     *
     * @return TestResponse<Response>
     */
    public static function request(User $owner, string $type): TestResponse
    {
        actingAs($owner);

        return post("/owner/exports/{$type}");
    }

    /**
     * 受け取ったバイト列
     */
    public static function bytes(User $owner, string $type): string
    {
        return self::request($owner, $type)->assertOk()->streamedContent();
    }

    /**
     * 全部の種類の CSV をつなげたもの（出ないことを見るため）
     */
    public static function everything(User $owner): string
    {
        return implode("\n", array_map(fn (string $type): string => self::bytes($owner, $type), self::types()));
    }

    /**
     * 受け取った CSV の行（見出し => 値）
     *
     * @return list<array<string, string>>
     */
    public static function rows(User $owner, string $type): array
    {
        return self::parse(self::bytes($owner, $type));
    }

    /**
     * 受け取った CSV の、$heading の列の値
     *
     * @return list<string>
     */
    public static function column(User $owner, string $type, string $heading): array
    {
        return array_map(fn (array $row): string => $row[$heading], self::rows($owner, $type));
    }

    /**
     * @return list<array<string, string>>
     */
    public static function parse(string $bytes): array
    {
        [$headings, $lines] = self::table($bytes);

        return array_map(fn (array $line): array => array_combine($headings, $line), $lines);
    }

    /**
     * バイト列を CSV として読み直す。BOM が無いか、行の長さが見出しと違えば例外にする
     *
     * @return array{list<string>, list<list<string>>} 見出しと行
     */
    public static function table(string $bytes): array
    {
        if (! str_starts_with($bytes, self::BOM)) {
            throw new RuntimeException('BOM で始まっていない');
        }
        $stream = fopen('php://temp', 'w+') ?: throw new RuntimeException('一時の置き場所を作れない');
        fwrite($stream, substr($bytes, strlen(self::BOM)));
        rewind($stream);
        $lines = [];
        while (($line = fgetcsv($stream, escape: '')) !== false) {
            $lines[] = array_map(strval(...), $line);
        }
        fclose($stream);
        $headings = array_shift($lines) ?? throw new RuntimeException('見出しが無い');
        foreach ($lines as $line) {
            count($line) === count($headings) || throw new RuntimeException('列の数が見出しと違う: '.implode(',', $line));
        }

        return [$headings, $lines];
    }

    /**
     * 稼働記録を $count 件まとめて足す
     */
    public static function addWorkRecords(Contract $contract, int $count): void
    {
        $first = CarbonImmutable::parse('2027-01-01');
        foreach (array_chunk(range(0, $count - 1), 1000) as $numbers) {
            DB::table('work_records')->insert(array_map(fn (int $number): array => [
                'contract_id' => $contract->id, 'work_date' => $first->addDays($number % 120)->toDateString(), 'start_time' => '09:00:00', 'end_time' => '18:00:00',
            ], $numbers));
        }
    }

    /**
     * 書き出しで出すか出さないかを決める表（DemoTables の、業務の表と人の表）と、DB にあるその全部の列
     *
     * @return array<string, list<string>>
     */
    public static function tables(): array
    {
        $tables = [];
        foreach ([...array_keys(DemoTables::EMPTIED), ...DemoTables::SELECTED] as $table) {
            $tables[$table] = Schema::getColumnListing($table);
        }

        return $tables;
    }
}

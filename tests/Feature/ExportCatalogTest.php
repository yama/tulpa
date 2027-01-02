<?php

use App\Services\DemoTables;
use App\Services\Export\CsvWriter;
use App\Services\Export\ExportCatalog;
use App\Services\Export\ExportColumn;
use App\Services\Export\ExportSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ExportFiles;

// 書き出しの列の一覧（ExecPlan 042。access-control-and-roles.md「6.23」）。表か列を足したのに、出すか出さないかを決めていなければ、ここで落ちる

uses(RefreshDatabase::class);

test('[U1] 業務の表と人の表の全部の列が、出すか、理由を付けて出さないかの、どちらか1つに決まっている', function () {
    $tables = ExportFiles::tables();

    expect(array_keys($tables))->toHaveCount(count(DemoTables::EMPTIED) + count(DemoTables::SELECTED))
        ->and(ExportCatalog::undecided($tables))->toBe([], 'app/Services/Export/ExportCatalog.php の、出す列か WITHHELD_COLUMNS・WITHHELD_TABLES に足す');
});

test('[U1] 一覧に、もう無い表と列を残さない。出す表を、表ごと出さない方にも書かない', function () {
    $tables = ExportFiles::tables();
    $columns = array_merge(...array_map(fn (string $table): array => array_map(fn (string $column): string => "{$table}.{$column}", $tables[$table]), array_keys($tables)));
    $exported = array_merge(...array_map(fn (ExportSheet $sheet): array => $sheet->sources(), ExportCatalog::all()));

    expect(array_diff(array_keys(ExportCatalog::WITHHELD_TABLES), array_keys($tables)))->toBe([])
        ->and(array_diff(array_keys(ExportCatalog::WITHHELD_COLUMNS), $columns))->toBe([])
        ->and(array_diff($exported, $columns))->toBe([])
        ->and(array_filter(array_keys(ExportCatalog::WITHHELD_COLUMNS), fn (string $name): bool => isset(ExportCatalog::WITHHELD_TABLES[explode('.', $name)[0]])))->toBe([]);
});

test('[U1] どちらの一覧にも無い列か表を足すと、その列の名前が出る', function (string $table, array $columns, array $expected) {
    /** @var list<string> $columns */
    $tables = ExportFiles::tables();
    $tables[$table] = [...$tables[$table] ?? [], ...$columns];

    expect(ExportCatalog::undecided($tables))->toBe($expected);
})->with([
    '今ある表の、新しい列' => ['projects', ['commercial_memo'], ['projects.commercial_memo']],
    '新しい表' => ['payslips', ['id', 'amount'], ['payslips.id', 'payslips.amount']],
]);

test('[U1] 見込みと面談の表・秘密の値・ファイルの置き場所を、どの CSV も読まない', function () {
    $exported = array_merge(...array_map(fn (ExportSheet $sheet): array => $sheet->sources(), ExportCatalog::all()));
    $tables = array_values(array_unique(array_map(fn (string $name): string => explode('.', $name)[0], $exported)));

    expect($tables)->toEqualCanonicalizing([
        'users', 'clients', 'client_contacts', 'projects', 'engineers', 'skill_sheets', 'contracts', 'work_records', 'work_reports', 'work_report_events', 'work_report_files',
    ])->and(array_intersect(['users.password', 'users.remember_token', 'engineers.engineer_lead_id', 'work_report_files.path'], $exported))->toBe([]);
});

test('[U1] 式の守りを外した列の元は、文字の入らない型の列か、決まった語の列だけ', function () {
    $types = [];
    foreach (array_keys(ExportFiles::tables()) as $table) {
        foreach (Schema::getColumns($table) as $column) {
            $types["{$table}.{$column['name']}"] = $column['type_name'];
        }
    }
    $words = [];
    foreach (ExportCatalog::all() as $sheet) {
        foreach ($sheet->columns as $column) {
            $isText = in_array($types[$column->sources[0]], ['varchar', 'char', 'text', 'longtext'], true);
            if ($column->isFormulaSafe && $isText) {
                $words[] = $column->sources[0];
            }
            // 反対に、文字の列でないのに守っている列も無い
            expect($column->isFormulaSafe || $isText)->toBeTrue("{$sheet->label} の {$column->heading}");
        }
    }

    // どれも Enum の語に変えて出す（知らない値なら例外になる）
    expect($words)->toEqualCanonicalizing(['users.role', 'projects.status', 'contracts.contract_party_type', 'work_reports.status', 'work_report_events.type']);
});

test('[U1] 守りを外す印の無い列を足すと、何も書かなくても守られる', function () {
    DB::table('clients')->insert(['name' => '=1+1']);
    $stream = fopen('php://memory', 'w+') ?: throw new RuntimeException('一時の置き場所を作れない');

    $count = CsvWriter::write($stream, new ExportSheet('fixture', '見本', 'clients', [new ExportColumn('足した列', ['clients.name'])]));
    rewind($stream);

    expect($count)->toBe(1)->and(stream_get_contents($stream))->toBe(ExportFiles::BOM."足した列\r\n'=1+1\r\n");
});

test('一時ファイルに書けないと、例外になる', function () {
    DB::table('clients')->insert(['name' => '株式会社見本']);
    // 空きの無いディスクと同じに、いつも書き込みを断る
    $stream = fopen('/dev/full', 'w') ?: throw new RuntimeException('/dev/full を開けない');

    expect(fn () => CsvWriter::write($stream, ExportCatalog::find('clients') ?? throw new LogicException('種類が無い')))->toThrow(ErrorException::class, 'No space left on device');
});

test('整数の列に整数でない値が入っていたら、守らずに出さず、例外にする', function () {
    DB::table('clients')->insert(['name' => '=1+1']);
    $stream = fopen('php://memory', 'w+') ?: throw new RuntimeException('一時の置き場所を作れない');

    expect(fn () => CsvWriter::write($stream, new ExportSheet('fixture', '見本', 'clients', [ExportColumn::number('数', 'clients.name')])))->toThrow(LogicException::class, 'clients.name');
});

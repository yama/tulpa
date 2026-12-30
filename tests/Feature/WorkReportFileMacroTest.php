<?php

use App\Actions\SubmitWorkReport;
use App\Actions\WorkReportFileLimit;
use App\Actions\ZipPartNames;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkReportFileMacroException;
use App\Http\Requests\WorkReportFileRequest;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\User;
use App\Models\WorkReport;
use App\Models\WorkReportFile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\travelTo;

// 名前を .xlsx に変えたマクロ付きの Excel を、提出のときに拒否する（ExecPlan 025 U3。work-record-and-report-design.md「7」）。
// テストの名前の先頭の [U3-n] は、ExecPlan の受け入れ条件の [U3] の n 行目（3行目は WorkReportFileSubmissionTest が見る）。
// 部品は名前だけが本物で、中身は本物のマクロでない。「今」は2027年2月10日（水）10時0分（日本時間）。契約の1月に記録は無い

uses(RefreshDatabase::class);

const MACRO_XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

beforeEach(function () {
    Storage::fake(WorkReportFile::DISK);
    // 上限は PHP の設定で変わるので、動かす場所によらず Tulpa の上限で見る
    app()->instance(WorkReportFileLimit::class, new WorkReportFileLimit('100M', '100M'));
    travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo'));
});

function macroContract(): Contract
{
    $contract = Contract::factory()->for(Engineer::factory()->for(User::factory()->engineerRoleOnly()))
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30']);
    actingAs($contract->engineer()->sole()->user()->sole());

    return $contract;
}

/** E が1月を、$name のファイルと 40時間15分で提出し、移り先の HTML を返す */
function macroSubmit(Contract $contract, string $name, string $content): string
{
    $month = CarbonImmutable::parse('2027-01-01');

    return (string) followingRedirects()->post(route('engineer.contracts.work-report-files.store', [$contract, '2027-01']), [
        'opened_records' => SubmitWorkReport::openedKey(SubmitWorkReport::records($contract->id, $month), SubmitWorkReport::report($contract->id, $month)),
        'file' => WorkReportUploads::upload($name, $content),
        'hours' => '40',
        'minutes' => '15',
    ])->assertOk()->getContent();
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字
 *
 * @return list<string>
 */
function macroTexts(string $html, string $xpath): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query('//main'.$xpath) ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * 報告・履歴・ファイルの行・保存されたファイルの数
 *
 * @return list<int>
 */
function macroCounts(): array
{
    return [DB::table('work_reports')->count(), DB::table('work_report_events')->count(), DB::table('work_report_files')->count(), count(Storage::disk(WorkReportFile::DISK)->allFiles())];
}

/**
 * ファイルに書いて、部品の名前を読む
 *
 * @return list<string>|null
 */
function macroPartNames(string $content): ?array
{
    return ZipPartNames::read(WorkReportUploads::upload('x.xlsx', $content)->getPathname());
}

/** zip の終わりの記録（コメントなし）の長さと、その中の、目次の件数・長さ・場所の欄が始まる位置 */
const MACRO_ZIP_END_LENGTH = 22;
const MACRO_ZIP_END_COUNT_AT = 10;

/** 終わりの記録に書く、ZIP64 の記録を見よ、の印（2バイトと4バイトの欄の上限の値） */
const MACRO_ZIP64_USE_LARGE_SHORT = 0xFFFF;
const MACRO_ZIP64_USE_LARGE_LONG = 0xFFFFFFFF;

/** ZIP64 の記録に書く「残りの長さ」（先頭の12バイトを数えない）と、ZIP64 を読める zip の版（4.5） */
const MACRO_ZIP64_REST_LENGTH = 44;
const MACRO_ZIP64_VERSION = 45;

/** ZIP64 の zip の末尾から数えた、記録の場所の欄（終わりの記録の前にある、20バイトの部分の8バイト目）と、その欄の長さ */
const MACRO_ZIP64_RECORD_OFFSET_AT = -(MACRO_ZIP_END_LENGTH + 20 - 8);
const MACRO_ZIP64_RECORD_OFFSET_LENGTH = 8;

/**
 * zip の終わりの記録（コメントなし）を外し、ZIP64 の記録と、上限の値を書いた終わりの記録に替える。$count は ZIP64 の側に書く件数、$small は終わりの記録に書く件数
 */
function macroZip64(string $zip, ?int $count = null, int $small = MACRO_ZIP64_USE_LARGE_SHORT): string
{
    $end = unpack('vcount/Vsize/Voffset', $zip, strlen($zip) - MACRO_ZIP_END_LENGTH + MACRO_ZIP_END_COUNT_AT) ?: throw new RuntimeException('終わりの記録が無い');
    $count ??= $end['count'];
    $body = substr($zip, 0, -MACRO_ZIP_END_LENGTH);

    return $body
        ."PK\x06\x06".pack('PvvVVPPPP', MACRO_ZIP64_REST_LENGTH, MACRO_ZIP64_VERSION, MACRO_ZIP64_VERSION, 0, 0, $count, $count, $end['size'], $end['offset'])
        ."PK\x06\x07".pack('VPV', 0, strlen($body), 1)
        ."PK\x05\x06".pack('vvvvVVv', 0, 0, $small, $small, MACRO_ZIP64_USE_LARGE_LONG, MACRO_ZIP64_USE_LARGE_LONG, 0);
}

test('[U3-1] マクロの部品がある Excel は、名前が .xlsx でも拒否し、保存し直し方を伝える。何も増えず、合計は入力欄に残る', function (string $part, bool $compress, bool $isTypesLast) {
    $contract = macroContract();
    $content = WorkReportUploads::xlsx($isTypesLast ? WorkReportUploads::TYPES_LAST : WorkReportUploads::TYPES_FIRST, [$part => 'マクロの代わり'], $compress);
    // 022 の種類の検査は通る（拒否したのが、マクロの検査であること）
    expect(WorkReportUploads::upload('報告.xlsx', $content)->getMimeType())->toBe(MACRO_XLSX_MIME);

    $html = macroSubmit($contract, '報告.xlsx', $content);

    expect(macroTexts($html, '//*[@role="alert"]'))->toBe([WorkReportFileMacroException::MESSAGE])
        ->and(WorkReportFileMacroException::MESSAGE)->toContain('マクロの無い「Excel ブック（.xlsx）」として保存し直して')
        ->and(macroTexts($html, '//input[@name="hours"]/@value | //main//input[@name="minutes"]/@value'))->toBe(['40', '15'])
        ->and(macroTexts($html, '//input[@name="file"]/@aria-invalid'))->toBe(['true'])
        ->and(macroCounts())->toBe([0, 0, 0, 0]);
})->with([
    'VBA' => ['xl/vbaProject.bin'],
    'Excel 4.0 のマクロのシート' => ['xl/macrosheets/sheet1.xml'],
    '大文字と小文字の違い' => ['XL/VBAPROJECT.BIN'],
    '区切りが \\' => ['xl\\macrosheets\\sheet1.xml'],
    '先頭に区切り' => ['/xl/vbaProject.bin'],
])->with(['無圧縮' => [false], '圧縮' => [true]])->with(['種類が先頭' => [false], '種類が末尾' => [true]]);

test('[U3-1] ZIP64 の形式や、コメントの付いた zip でも、マクロの部品があれば、マクロの文で拒否する', function (string $part, bool $isZip64, string $comment) {
    $content = WorkReportUploads::xlsx(extra: [$part => 'x']);
    $content = $isZip64 ? macroZip64($content) : $content;
    // 終わりの記録の最後の2バイトが、コメントの長さ
    $content = substr($content, 0, -2).pack('v', strlen($comment)).$comment;
    expect(WorkReportUploads::upload('報告.xlsx', $content)->getMimeType())->toBe(MACRO_XLSX_MIME);

    $html = macroSubmit(macroContract(), '報告.xlsx', $content);

    expect(macroTexts($html, '//*[@role="alert"]'))->toBe([WorkReportFileMacroException::MESSAGE])
        ->and(macroCounts())->toBe([0, 0, 0, 0]);
})->with(['VBA' => ['xl/vbaProject.bin'], 'Excel 4.0 のマクロのシート' => ['xl/macrosheets/sheet1.xml']])->with([
    'ZIP64' => [true, ''],
    'コメント付き' => [false, '稼働報告'],
    'ZIP64 でコメント付き' => [true, '稼働報告'],
]);

test('[U3-1] 差し戻された月の差し替えでも拒否し、前の提出のファイルと合計が残る', function () {
    $contract = macroContract();
    macroSubmit($contract, '前.pdf', WorkReportUploads::pdf());
    $report = WorkReport::query()->sole();
    $report->forceFill(['status' => WorkReportStatus::Returned, 'total_minutes' => 600])->save();
    $before = [$report->refresh()->getAttributes(), macroCounts()];

    $html = macroSubmit($contract, '報告.xlsx', WorkReportUploads::xlsx(extra: ['xl/vbaProject.bin' => 'x']));

    expect(macroTexts($html, '//*[@role="alert"]'))->toBe([WorkReportFileMacroException::MESSAGE])
        ->and([$report->refresh()->getAttributes(), macroCounts()])->toBe($before);
});

test('[U3-2] マクロの部品が無いファイルは、本文やセルに部品の名前が書いてあっても受け付け、送ったまま保存する', function (string $name, string $content) {
    $html = macroSubmit(macroContract(), $name, $content);

    expect(macroTexts($html, '//*[@role="alert"]'))->toBe([])
        ->and(macroCounts())->toBe([1, 1, 1, 1])
        ->and(Storage::disk(WorkReportFile::DISK)->get(WorkReportFile::query()->sole()->path))->toBe($content);
})->with(function (): array {
    $cell = fn (string $text): array => ['xl/worksheets/sheet1.xml' => "<worksheet><sheetData><row><c t=\"inlineStr\"><is><t>{$text}</t></is></c></row></sheetData></worksheet>"];
    $first = WorkReportUploads::TYPES_FIRST;

    return [
        '種類が先頭' => ['報告.xlsx', WorkReportUploads::xlsx()],
        '種類が末尾' => ['報告.xlsx', WorkReportUploads::xlsx(WorkReportUploads::TYPES_LAST)],
        '圧縮した .xlsx' => ['報告.xlsx', WorkReportUploads::xlsx(compress: true)],
        '本文に名前を書いた PDF' => ['報告.pdf', WorkReportUploads::pdf()."% vbaProject.bin xl/vbaProject.bin xl/macrosheets/sheet1.xml\n"],
        'セルに名前（無圧縮）' => ['報告.xlsx', WorkReportUploads::xlsx($first, $cell('vbaProject.bin'))],
        'セルに名前（圧縮）' => ['報告.xlsx', WorkReportUploads::xlsx($first, $cell('vbaProject.bin'), true)],
        'セルにパス付きの名前（無圧縮）' => ['報告.xlsx', WorkReportUploads::xlsx($first, $cell('xl/vbaProject.bin xl/macrosheets/sheet1.xml'))],
        '似た名前の部品と、空のディレクトリ' => ['報告.xlsx', WorkReportUploads::xlsx($first, ['xl/vbaProject.bin.xml' => 'x', 'docs/xl/vbaProject.bin' => 'x', 'xl/macrosheets.xml' => 'x', 'xl/macrosheets/' => ''])],
        'ZIP64 の .xlsx' => ['報告.xlsx', macroZip64(WorkReportUploads::xlsx())],
    ];
});

test('中の部品を確かめられない Excel は、受け付けない種類として拒否し、何も残さない', function (string $content) {
    // 022 の種類の検査は通る
    expect(WorkReportUploads::upload('報告.xlsx', $content)->getMimeType())->toBe(MACRO_XLSX_MIME)
        ->and(macroPartNames($content))->toBeNull();

    $html = macroSubmit(macroContract(), '報告.xlsx', $content);

    expect(macroTexts($html, '//*[@role="alert"]'))->toBe([WorkReportFileRequest::UNSUPPORTED])
        ->and(macroTexts($html, '//input[@name="hours"]/@value'))->toBe(['40'])
        ->and(macroCounts())->toBe([0, 0, 0, 0]);
})->with(function (): array {
    $zip = WorkReportUploads::xlsx();
    $entry = "PK\x01\x02".pack('vv', 20, 20);
    $end = strlen($zip) - MACRO_ZIP_END_LENGTH;
    $parts = 5;
    $replaceEnd = fn (int $at, string $bytes): string => substr_replace($zip, $bytes, $end + $at, strlen($bytes));

    return [
        '目次の終わりの記録が無い' => [substr($zip, 0, $end)],
        '終わりの記録が途中で切れている' => [substr($zip, 0, -1)],
        '後ろに余分なものがある' => [$zip.'x'],
        '目次の場所が違う' => [$replaceEnd(16, pack('V', 1))],
        '件数が少ない（部品を隠す）' => [$replaceEnd(8, pack('vv', $parts - 1, $parts - 1))],
        '件数が多い' => [$replaceEnd(8, pack('vv', $parts + 1, $parts + 1))],
        '分割した zip' => [$replaceEnd(4, pack('v', 1))],
        '目次の1件の印が違う' => [substr_replace($zip, "PK\x01\x03", (int) strrpos($zip, "PK\x01\x02"), 4)],
        '目次の1件の長さが目次を超える' => [substr_replace($zip, pack('v', 0xFFFF), (int) strrpos($zip, "PK\x01\x02") + 28, 2)],
        '部品が暗号化されている' => [str_replace($entry.pack('v', 0), $entry.pack('v', 0x1), $zip)],
        '目次が暗号化されている' => [str_replace($entry.pack('v', 0), $entry.pack('v', 0x2000), $zip)],
        'コメントの中に別の終わりの記録がある' => [$replaceEnd(20, pack('v', MACRO_ZIP_END_LENGTH)).substr($zip, $end)],
        'ZIP64 の件数と食い違う' => [macroZip64($zip, small: $parts - 1)],
        'ZIP64 の件数が目次と違う' => [macroZip64($zip, $parts + 1)],
        'ZIP64 の記録の場所が違う' => [substr_replace(macroZip64($zip), pack('P', 0), MACRO_ZIP64_RECORD_OFFSET_AT, MACRO_ZIP64_RECORD_OFFSET_LENGTH)],
        'ZIP64 の場所が負の数' => [substr_replace(macroZip64($zip), pack('P', -1), MACRO_ZIP64_RECORD_OFFSET_AT, MACRO_ZIP64_RECORD_OFFSET_LENGTH)],
    ];
});

test('部品の名前は、目次に書かれたまま、並び順に読む。コメントのある zip も読める', function () {
    $zip = WorkReportUploads::zip(['a.txt' => 'x', 'b\\日本語.txt' => '', 'C/' => '']);

    expect(macroPartNames($zip))->toBe(['a.txt', 'b\\日本語.txt', 'C/'])
        ->and(macroPartNames(substr_replace($zip, pack('v', 3), -2, 2).'メ'))->toBe(['a.txt', 'b\\日本語.txt', 'C/'])
        ->and(macroPartNames(macroZip64($zip)))->toBe(['a.txt', 'b\\日本語.txt', 'C/'])
        ->and(macroPartNames(macroZip64($zip, small: 3)))->toBe(['a.txt', 'b\\日本語.txt', 'C/'])
        ->and(macroPartNames(''))->toBeNull()
        ->and(macroPartNames('PK'))->toBeNull();
});

test('部品がとても多い Excel でも、いちばん後ろにあるマクロの部品を見つける', function () {
    $extra = [];
    for ($i = 0; $i < 30000; $i++) {
        $extra["xl/m/{$i}.xml"] = '';
    }
    $content = WorkReportUploads::xlsx(extra: [...$extra, 'xl/vbaProject.bin' => 'x']);
    expect(strlen($content))->toBeLessThan(WorkReportFile::MAX_KILOBYTES * 1024);

    expect(macroTexts(macroSubmit(macroContract(), '報告.xlsx', $content), '//*[@role="alert"]'))->toBe([WorkReportFileMacroException::MESSAGE])
        ->and(macroCounts())->toBe([0, 0, 0, 0]);
});

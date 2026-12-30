<?php

use App\Actions\WorkReportUpload;
use App\Enums\WorkReportFileType;
use App\Exceptions\WorkReportFileMacroException;
use Tests\Support\WorkReportUploads;

// 現場指定のファイルの .xlsx を、中の部品の名前で見分ける（App\Actions\OfficePackage）。PHP の fileinfo は、部品の並びによって、正しい Excel でも
// 種類が分からないと答える。並びは、公開されている見本のうち、fileinfo が見分けられなかったものと同じ。
// 送ったときの画面と、何も残さないことは WorkReportFileSubmissionTest・WorkReportFileMacroTest

/**
 * 部品を渡した順に並べた zip。中身は、fileinfo の読む場所が短い中身でずれないよう、実物と同じくらいの長さにする
 *
 * @param  list<string>  $names
 */
function detectionZip(array $names): string
{
    return WorkReportUploads::zip(array_combine($names, array_map(fn (string $name): string => str_ends_with($name, '/') ? '' : str_pad('<x/>', 600), $names)));
}

const DETECTION_SHEETS = ['xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/worksheets/sheet1.xml', 'xl/styles.xml'];

dataset('見分けにくい並び', [
    '独自のプロパティ' => [['[Content_Types].xml', 'docProps/app.xml', 'docProps/custom.xml', 'docProps/core.xml', '_rels/.rels', ...DETECTION_SHEETS]],
    '独自のリボン' => [['[Content_Types].xml', 'docProps/app.xml', 'docProps/core.xml', 'customUI/customUI14.xml', 'customUI/customUI.xml', '_rels/.rels', ...DETECTION_SHEETS]],
    '独自の XML' => [['[Content_Types].xml', '_rels/.rels', 'customXml/_rels/item1.xml.rels', 'customXml/_rels/item2.xml.rels', 'customXml/item1.xml', 'customXml/item2.xml', ...DETECTION_SHEETS]],
    'ディレクトリの項目' => [['[Content_Types].xml', '_rels/', '_rels/.rels', 'docProps/', 'docProps/app.xml', 'docProps/core.xml', 'xl/', ...DETECTION_SHEETS]],
]);

test('独自のプロパティやディレクトリの項目が先に並ぶ、正しい .xlsx を受け付ける', function (array $names) {
    /** @var list<string> $names */
    $upload = WorkReportUpload::check(WorkReportUploads::upload('報告.xlsx', detectionZip($names)));

    expect($upload?->type)->toBe(WorkReportFileType::Xlsx)
        ->and($upload?->name)->toBe('報告.xlsx');
})->with('見分けにくい並び');

test('部品の名前が小文字で、区切りが逆の .xlsx も受け付ける', function () {
    $names = ['[content_types].xml', 'xl\\styles.xml', 'xl\\_rels\\workbook.xml.rels', 'xl\\worksheets\\sheet1.xml', 'xl\\workbook.xml', '_rels\\.rels'];

    expect(WorkReportUpload::check(WorkReportUploads::upload('報告.XLSX', detectionZip($names)))?->type)->toBe(WorkReportFileType::Xlsx);
});

test('部品の名前の先頭に区切りのある .xlsx も受け付ける', function () {
    $names = ['/[Content_Types].xml', '/_rels/.rels', '/xl/workbook.xml', '/xl/worksheets/sheet1.xml'];

    expect(WorkReportUpload::check(WorkReportUploads::upload('報告.xlsx', detectionZip($names)))?->type)->toBe(WorkReportFileType::Xlsx);
});

test('見分けにくい並びでも、マクロの部品があれば、マクロの誤りになる', function (array $names, string $macro) {
    /** @var list<string> $names */
    expect(fn () => WorkReportUpload::check(WorkReportUploads::upload('報告.xlsx', detectionZip([...$names, $macro]))))->toThrow(WorkReportFileMacroException::class);
})->with('見分けにくい並び')->with(['xl/vbaProject.bin', 'xl/macrosheets/sheet1.xml']);

test('Excel のブックでない zip は、名前が .xlsx でも受け付けない', function (string $content) {
    expect(WorkReportUpload::check(WorkReportUploads::upload('報告.xlsx', $content)))->toBeNull();
})->with([
    'ただの zip' => fn (): string => detectionZip(['a.txt', 'b.txt']),
    '部品の種類の一覧が無い' => fn (): string => detectionZip(['_rels/.rels', ...DETECTION_SHEETS]),
    'ブックの本体が無い' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', 'xl/worksheets/sheet1.xml', 'xl/styles.xml']),
    'ブックの本体の名前が、ディレクトリの項目' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml/', 'xl/styles.xml']),
    'バイナリ形式の Excel（.xlsb）' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', 'xl/workbook.bin', 'xl/worksheets/sheet1.bin']),
    '中に Excel を埋め込んだ Word' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', 'word/document.xml', 'word/embeddings/xl/workbook.xml']),
    'ブックの本体と、バイナリ形式の Excel の本体が両方ある' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', ...DETECTION_SHEETS, 'XL\\workbook.bin']),
    'ブックの本体と、Word の本体が両方ある' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', ...DETECTION_SHEETS, 'word/document.xml']),
    'ブックの本体と、PowerPoint の本体が両方ある' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', ...DETECTION_SHEETS, 'ppt/presentation.xml']),
    'ブックの本体と、本体の名前を変えたマクロ付きの Word が両方ある' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', ...DETECTION_SHEETS, 'word/document2.xml', 'word/vbaProject.bin']),
    'ブックの本体と、区切りを重ねた Word の本体が両方ある' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', ...DETECTION_SHEETS, 'word//document.xml']),
    'ブックの本体と、本体の名前を変えた PowerPoint が両方ある' => fn (): string => detectionZip(['[Content_Types].xml', '_rels/.rels', ...DETECTION_SHEETS, 'ppt/presentation2.xml']),
    'zip の前に別の中身がある' => fn (): string => '<html></html>'.detectionZip(['[Content_Types].xml', ...DETECTION_SHEETS]),
    'zip の前に別の中身があり、目次の場所はずれに合わせてある' => function (): string {
        $zip = detectionZip(['[Content_Types].xml', ...DETECTION_SHEETS]);
        // 終わりの記録（22バイト）の、目次の場所（後ろから6バイト目までの4バイト）
        $offset = unpack('V', $zip, strlen($zip) - 6)[1] ?? 0;

        return '<html></html>'.substr($zip, 0, -6).pack('V', (is_int($offset) ? $offset : 0) + strlen('<html></html>')).substr($zip, -2);
    },
    '目次が切れている' => fn (): string => substr(detectionZip(['[Content_Types].xml', ...DETECTION_SHEETS]), 0, -30),
]);

test('中身が正しい Excel でも、名前が .xlsx でなければ受け付けない', function (string $name) {
    expect(WorkReportUpload::check(WorkReportUploads::upload($name, WorkReportUploads::xlsx())))->toBeNull();
})->with(['報告.xlsm', '報告.pdf', '報告.zip', '報告']);

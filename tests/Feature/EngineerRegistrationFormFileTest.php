<?php

use App\Actions\EngineerLeadFileLimit;
use App\Actions\RegisterEngineerLead;
use App\Enums\EngineerLeadFileType;
use App\Http\Requests\ClientRequest;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationUploads;
use Tests\Support\SessionClient;
use Tests\Support\TraceLog;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;

// 登録フォームから、スキルシートか職務経歴書を1つ添えて登録する（ExecPlan 031 U3。access-control-and-roles.md「6.13」、open-questions.md「2.18」、
// hosting-and-operations-constraints.md「3.3」）。テストの名前の先頭の [U3-n] は、受け入れ条件の [U3] の n 行目。
// 登録の操作の中（ロック・合計・後始末）は EngineerRegistrationFileTest、フォームのほかの項目は EngineerRegistrationTest

uses(RefreshDatabase::class);

const FORM_FILE_URL = '/engineer-registration';
const FORM_FILE_RECEIVED = '/engineer-registration/received';
const FORM_FILE_SUMMARY = 'まだ登録していません。入力の誤りを直して、もう一度送ってください。';
const FORM_FILE_UNSUPPORTED = '受け取れるのは、PDF（.pdf）・Excel（.xlsx）・Word（.docx）だけです。パスワードは外してください。これらのファイルなのに受け取れないときは、開いて保存し直すか、PDF にしてください。';
const FORM_FILE_MACRO = 'このファイルにはマクロが入っているので、受け取れません。マクロの無い形（.xlsx か .docx）で保存し直すか、PDF にしてから、もう一度選んでください。';
const FORM_FILE_RESELECT = '選んだファイルは残っていません。もう一度選んでください。';
const FORM_FILE_UNAVAILABLE = 'いまはファイルを受け取れません。ファイルを付けずに登録できます。';
const FORM_FILE_ONE = '1つ 5MB までのファイルを1つ選んでください。';

beforeEach(function () {
    RegistrationForm::config();
    Storage::fake(EngineerLeadFile::DISK);
    // 動いている PHP の設定に左右されないよう固定する
    formFileLimit();
});

function formFileLimit(string $upload = '5M', string $post = '8M', string $fileUploads = '1', string $maxFileUploads = '20'): void
{
    app()->instance(EngineerLeadFileLimit::class, new EngineerLeadFileLimit($upload, $post, $fileUploads, $maxFileUploads));
}

/**
 * 例の値に、ファイルとほかの値を足した送信
 *
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function formFileInput(mixed $file = null, array $values = []): array
{
    return [...RegistrationForm::input(), 'file' => $file ?? WorkReportUploads::upload('職務経歴書.pdf', EngineerLeadFiles::content()), ...$values];
}

/**
 * 送り、着いた画面の HTML
 *
 * @param  array<string, mixed>  $input
 */
function formFileSend(array $input, string $to = FORM_FILE_URL, SessionClient $client = new SessionClient): string
{
    $client->post(FORM_FILE_URL, $input)->assertRedirect(url($to));

    return (string) $client->get($to)->assertOk()->getContent();
}

/**
 * 画面の本文の枠の中で、XPath に当たる要素の文字
 *
 * @return list<string>
 */
function formFileTexts(string $html, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

/**
 * @return list<string>
 */
function formFileErrors(string $html): array
{
    return formFileTexts($html, '//*[@role="alert"]');
}

/**
 * 欄の説明（欄が無ければ空の並び）
 *
 * @return list<string>
 */
function formFileHint(string $html): array
{
    return formFileTexts($html, '//*[@id="hint-file"][../label/input[@type="file"][@name="file"]]');
}

/**
 * 登録されずに、ほかの入力が残ったことを確かめる
 */
function assertFormFileKept(string $html): void
{
    expect(formFileCounts())->toBe([0, 0, 0])
        ->and(formFileTexts($html, '//input[@name="name" or @name="email" or @name="residence" or @name="years_of_experience"]/@value'))->toBe(['山田 花子', 'hanako@example.com', '東京都', '8'])
        ->and(formFileTexts($html, '//textarea'))->toBe(['PHP、Laravel', '週4日・リモート', '3月から参加できます']);
}

/**
 * 見込み・添付の行・置き場所のファイルの数
 *
 * @return array{int, int, int}
 */
function formFileCounts(): array
{
    return [EngineerLead::query()->count(), EngineerLeadFile::query()->count(), count(Storage::disk(EngineerLeadFile::DISK)->allFiles())];
}

/**
 * Word の中身。$parts は足すか差し替える部品
 *
 * @param  array<string, string>  $parts
 */
function formFileWord(array $parts = [], bool $isTypesLast = false): string
{
    $types = ['[Content_Types].xml' => '<?xml version="1.0"?><Types/>'];
    $others = ['_rels/.rels' => '<Relationships/>', 'word/document.xml' => '<document/>', ...$parts];

    return WorkReportUploads::zip($isTypesLast ? [...$others, ...$types] : [...$types, ...$others]);
}

test('[U3-1] ファイルを添えて登録すると、受け取ったことが出て、エージェントが取り出すと同じになる。名前は受付の画面に出ない', function () {
    $html = formFileSend(formFileInput(), FORM_FILE_RECEIVED);

    expect(formFileTexts($html, '//p')[0])->toBe('登録の内容と、スキルシートか職務経歴書のファイルを受け取りました。')
        ->and($html)->not->toContain('職務経歴書.pdf')
        ->and($html)->not->toContain('添えられていません')
        ->and(formFileCounts())->toBe([1, 1, 1]);
    $lead = EngineerLead::query()->sole();
    expect($lead->file()->sole()->only(['name', 'type', 'size']))->toBe(['name' => '職務経歴書.pdf', 'type' => EngineerLeadFileType::Pdf, 'size' => 300 * 1024]);

    actingAs(User::factory()->agent()->createOne());
    expect(get(route('agent.engineers.leads.file', $lead))->assertOk()->streamedContent())->toBe(EngineerLeadFiles::content());
});

test('[U3-2] ファイルを選ばなければ、置き場所に書けないときでも登録でき、添えられていないことが出る', function (bool $isBroken) {
    if ($isBroken) {
        WorkReportUploads::breakDisk();
    }
    // ブラウザが、何も選んでいない欄について送る形
    $empty = ['name' => '', 'type' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];
    call('POST', FORM_FILE_URL, RegistrationForm::input(), [], ['file' => $empty])->assertRedirect(url(FORM_FILE_RECEIVED));

    expect(formFileTexts((string) get(FORM_FILE_RECEIVED)->assertOk()->getContent(), '//p')[0])->toBe('登録の内容を受け取りました。ファイルは添えられていません。')
        ->and([EngineerLead::query()->count(), EngineerLeadFile::query()->count()])->toBe([1, 0]);
})->with(['書ける' => [false], '書けない' => [true]]);

test('[U3-3] 示す文と残す文は正本と同じで、ファイルの有無で変わらない。欄のそばに、種類・大きさ・消してから添えるものが出る', function () {
    $html = (string) get(FORM_FILE_URL)->assertOk()->getContent();
    expect(formFileTexts($html, '//form//*'))->toContain(RegistrationForm::PURPOSE_TEXT)
        ->and(formFileHint($html))->toBe(['PDF（.pdf）・Excel（.xlsx）・Word（.docx）のどれか1つ。5MB まで。両方あるときは、1つにまとめてください。'])
        ->and(formFileTexts($html, '//*[@id="hint-file"]/../following-sibling::*[1]'))->toBe(['番地までの住所・生年月日・顔写真・健康状態・マイナンバーと、取引先の秘密は、消してから添えてください。'])
        ->and(formFileTexts($html, '//input[@type="file"]/@accept'))->toBe(['.pdf,.xlsx,.docx'])
        ->and(formFileTexts($html, '//form/@enctype'))->toBe(['multipart/form-data'])
        // ファイルの欄は1つだけ（EngineerRegistrationTest は、欄の値の比べからファイルの欄を除いている）
        ->and(formFileTexts($html, '//input[@type="file"]/@name'))->toBe(['file'])
        // 必須の欄に見えない
        ->and(formFileTexts($html, '//input[@type="file"]/@required'))->toBe([]);

    formFileSend(formFileInput(), FORM_FILE_RECEIVED);
    formFileSend(RegistrationForm::input(), FORM_FILE_RECEIVED);
    expect(EngineerLead::query()->pluck('consent_text')->all())->toBe([RegistrationForm::PURPOSE_TEXT, RegistrationForm::PURPOSE_TEXT]);
});

test('[U3-4] PDF・Excel・Word を受ける。拡張子の大文字、部品の並びの違い、文字としての vbaProject.bin も受ける', function (string $name, Closure $content, EngineerLeadFileType $type) {
    /** @var string $bytes */
    $bytes = $content();
    formFileSend(formFileInput(WorkReportUploads::upload($name, $bytes)), FORM_FILE_RECEIVED);

    $file = EngineerLeadFile::query()->sole();
    expect($file->only(['name', 'type']))->toBe(['name' => $name, 'type' => $type])
        ->and($file->path)->toEndWith('.'.$type->value)
        ->and(Storage::disk(EngineerLeadFile::DISK)->get($file->path))->toBe($bytes);
})->with([
    'PDF' => ['a.pdf', fn () => WorkReportUploads::pdf(), EngineerLeadFileType::Pdf],
    '大文字の PDF' => ['A.PDF', fn () => WorkReportUploads::pdf(), EngineerLeadFileType::Pdf],
    '本文に名前を書いた PDF' => ['a.pdf', fn () => WorkReportUploads::pdf()."% word/vbaProject.bin\n", EngineerLeadFileType::Pdf],
    'Excel' => ['a.xlsx', fn () => WorkReportUploads::xlsx(), EngineerLeadFileType::Xlsx],
    '種類が末尾の Excel' => ['a.XLSX', fn () => WorkReportUploads::xlsx(WorkReportUploads::TYPES_LAST), EngineerLeadFileType::Xlsx],
    'セルに名前を書いた Excel' => ['a.xlsx', fn () => WorkReportUploads::xlsx(extra: ['xl/worksheets/sheet1.xml' => '<t>xl/vbaProject.bin</t>']), EngineerLeadFileType::Xlsx],
    'Word' => ['a.docx', fn () => formFileWord(), EngineerLeadFileType::Docx],
    '種類が末尾の Word' => ['a.DOCX', fn () => formFileWord(isTypesLast: true), EngineerLeadFileType::Docx],
    '本文に名前を書いた Word' => ['a.docx', fn () => formFileWord(['word/document.xml' => '<t>word/vbaProject.bin</t>']), EngineerLeadFileType::Docx],
    '本体に番号の付いた Word' => ['a.docx', fn () => WorkReportUploads::zip(['[Content_Types].xml' => '<Types/>', 'word/document2.xml' => '<document/>']), EngineerLeadFileType::Docx],
    'Excel を埋め込んだ Word' => ['a.docx', fn () => formFileWord(['word/embeddings/Microsoft_Excel_Sheet1.xlsx' => 'x']), EngineerLeadFileType::Docx],
]);

test('[U3-5][U3-6] 確かめられない種類は断り、理由が出て、何も増えず、ほかの入力は残る', function (string $name, Closure $content, string $message = FORM_FILE_UNSUPPORTED) {
    /** @var string $bytes */
    $bytes = $content();
    // 申告された種類は信じない
    $html = formFileSend(formFileInput(WorkReportUploads::upload($name, $bytes, 'application/pdf')));

    expect(formFileErrors($html))->toBe([FORM_FILE_SUMMARY, $message])
        ->and($html)->not->toContain($name);
    assertFormFileKept($html);
})->with([
    '.doc' => ['x-mejirushi.doc', fn () => WorkReportUploads::ole()],
    '.xls' => ['x-mejirushi.xls', fn () => WorkReportUploads::ole()],
    '.docm' => ['x-mejirushi.docm', fn () => formFileWord()],
    '.xlsm' => ['x-mejirushi.xlsm', fn () => WorkReportUploads::xlsx()],
    '.dotx' => ['x-mejirushi.dotx', fn () => formFileWord()],
    '.zip' => ['x-mejirushi.zip', fn () => WorkReportUploads::zip(['a.txt' => 'x'])],
    '.html' => ['x-mejirushi.html', fn () => '<html></html>'],
    '.png' => ['x-mejirushi.png', fn () => "\x89PNG\r\n\x1a\n"],
    '.txt の PDF' => ['x-mejirushi.txt', fn () => WorkReportUploads::pdf()],
    '拡張子なし' => ['x-mejirushi', fn () => WorkReportUploads::pdf()],
    '中身が HTML の .pdf' => ['x-mejirushi.pdf', fn () => '<html><body>x</body></html>'],
    '中身が Word の .pdf' => ['x-mejirushi.pdf', fn () => formFileWord()],
    '中身が PDF の .docx' => ['x-mejirushi.docx', fn () => WorkReportUploads::pdf()],
    '中身が Excel の .docx' => ['x-mejirushi.docx', fn () => WorkReportUploads::xlsx()],
    '中身が Word の .xlsx' => ['x-mejirushi.xlsx', fn () => formFileWord()],
    'Excel と Word の両方の部品' => ['x-mejirushi.docx', fn () => formFileWord(['xl/workbook.xml' => 'x'])],
    'PowerPoint の部品もある .docx' => ['x-mejirushi.docx', fn () => formFileWord(['ppt/presentation.xml' => 'x'])],
    'ただの zip の .docx' => ['x-mejirushi.docx', fn () => WorkReportUploads::zip(['a.txt' => 'x'])],
    '種類の一覧の無い .docx' => ['x-mejirushi.docx', fn () => WorkReportUploads::zip(['word/document.xml' => 'x'])],
    '種類の一覧はあるが、本体の無い .docx' => ['x-mejirushi.docx', fn () => WorkReportUploads::zip(['[Content_Types].xml' => '<Types/>', 'word/styles.xml' => 'x'])],
    'パスワード付きの Excel' => ['x-mejirushi.xlsx', fn () => WorkReportUploads::ole()],
    'パスワード付きの Word' => ['x-mejirushi.docx', fn () => WorkReportUploads::ole()],
    '目次の壊れた .docx' => ['x-mejirushi.docx', fn () => substr(formFileWord(), 0, -1)],
    '0バイトの .pdf' => ['x-mejirushi.pdf', fn () => '', '中身が空のファイルは受け取れません。もう一度選んでください。'],
    '0バイトの .docx' => ['x-mejirushi.docx', fn () => '', '中身が空のファイルは受け取れません。もう一度選んでください。'],
]);

test('[U3-6] 大きさを読めないファイルも、空と同じに断る', function () {
    $file = new class(WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf())->getPathname(), 'a.pdf', null, null, true) extends UploadedFile
    {
        public function getSize(): int|false
        {
            return false;
        }
    };

    expect(formFileErrors(formFileSend(formFileInput($file))))->toBe([FORM_FILE_SUMMARY, '中身が空のファイルは受け取れません。もう一度選んでください。'])
        ->and(formFileCounts())->toBe([0, 0, 0]);
});

test('[U3-4][U3-6] テンプレートと、マクロの無い .docm・.xlsm は、名前を .docx・.xlsx に変えれば受け、元の拡張子のままなら断る', function (string $original, string $renamed, string $part, string $contentType) {
    // 中身の種類を、本物と同じく [Content_Types].xml に書く
    $types = '<?xml version="1.0"?><Types><Override PartName="/'.$part.'" ContentType="application/vnd.'.$contentType.'.main+xml"/></Types>';
    $bytes = WorkReportUploads::zip(['[Content_Types].xml' => $types, '_rels/.rels' => '<Relationships/>', $part => '<x/>']);

    expect(formFileErrors(formFileSend(formFileInput(WorkReportUploads::upload('a.'.$original, $bytes)))))->toBe([FORM_FILE_SUMMARY, FORM_FILE_UNSUPPORTED])
        ->and(formFileCounts())->toBe([0, 0, 0]);

    formFileSend(formFileInput(WorkReportUploads::upload('a.'.$renamed, $bytes)), FORM_FILE_RECEIVED);
    expect(EngineerLeadFile::query()->sole()->type->value)->toBe($renamed);
})->with([
    'Word のテンプレート' => ['dotx', 'docx', 'word/document.xml', 'openxmlformats-officedocument.wordprocessingml.template'],
    'マクロの無い .docm' => ['docm', 'docx', 'word/document.xml', 'ms-word.document.macroEnabled'],
    'Excel のテンプレート' => ['xltx', 'xlsx', 'xl/workbook.xml', 'openxmlformats-officedocument.spreadsheetml.template'],
    'マクロの無い .xlsm' => ['xlsm', 'xlsx', 'xl/workbook.xml', 'ms-excel.sheet.macroEnabled'],
]);

test('[U3-7] マクロの部品があるファイルは、名前を変えても断り、保存し直すか PDF にするよう伝える', function (string $name, Closure $content) {
    /** @var string $bytes */
    $bytes = $content();
    $html = formFileSend(formFileInput(WorkReportUploads::upload($name, $bytes)));

    expect(formFileErrors($html))->toBe([FORM_FILE_SUMMARY, FORM_FILE_MACRO]);
    assertFormFileKept($html);
})->with([
    'Word の VBA' => ['a.docx', fn () => formFileWord(['word/vbaProject.bin' => 'x'])],
    'Word の VBA（表記の違い）' => ['a.docx', fn () => formFileWord(['\\WORD\\VBAPROJECT.BIN' => 'x'])],
    'Word の VBA の情報だけ' => ['a.docx', fn () => formFileWord(['word/vbaData.xml' => 'x'])],
    'Excel の VBA' => ['a.xlsx', fn () => WorkReportUploads::xlsx(extra: ['xl/vbaProject.bin' => 'x'])],
    'Excel 4.0 のマクロ' => ['a.xlsx', fn () => WorkReportUploads::xlsx(extra: ['xl/macrosheets/sheet1.xml' => 'x'])],
]);

test('[U3-8] 5MB ちょうどは受け、1バイト超えれば断る。PHP の上限が 2M なら、説明・検査・文がどれも 2MB になる', function (string $upload, int $bytes, string $label) {
    formFileLimit($upload);
    $html = formFileSend(formFileInput(WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf($bytes + 1))));
    expect(formFileErrors($html))->toBe([FORM_FILE_SUMMARY, "ファイルが大きすぎます。1つ {$label} までのファイルを1つ選んでください。"])
        ->and(formFileHint($html)[0] ?? '')->toContain("1つ。{$label} まで。");
    assertFormFileKept($html);

    formFileSend(formFileInput(WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf($bytes))), FORM_FILE_RECEIVED);
    expect(EngineerLeadFile::query()->sole()->size)->toBe($bytes);
})->with(['5M' => ['5M', 5 * 1024 * 1024, '5MB'], '2M' => ['2M', 2 * 1024 * 1024, '2MB']]);

test('[U3-8] 上限は、5MB・upload_max_filesize・post_max_size からほかの欄を全部埋めた分を引いた値のうち、いちばん小さいもの', function (string $upload, string $post, int $kilobytes, string $label) {
    $limit = new EngineerLeadFileLimit($upload, $post, '1', '20');

    expect([$limit->kilobytes, $limit->label()])->toBe([$kilobytes, $label]);
})->with([
    'PHP の既定' => ['2M', '8M', 2048, '2MB'],
    'どちらも大きい' => ['100M', '100M', 5120, '5MB'],
    'どちらも無制限' => ['0', '0', 5120, '5MB'],
    'post_max_size が 5M' => ['5M', '5M', 5120 - 199, '4.8MB'],
    'ほかの欄の分しか無い' => ['5M', '199K', 0, '0KB'],
]);

test('[U3-8] ほかの欄の分を求める文字数は、入力の検査の上限と同じ', function () {
    expect([EngineerLeadFileLimit::TEXT_CHARACTERS, EngineerLeadFileLimit::LINE_CHARACTERS])->toBe([ClientRequest::TEXT_MAX, ClientRequest::STRING_MAX]);
});

test('[U3-8] post_max_size が 5M で、全部の欄を上限まで埋め、画面に出た上限ちょうどのファイルを付けても、413 にならず登録できる', function (string $character) {
    formFileLimit('5M', '5M');
    // 動いている PHP の設定の代わりに 5M で、送信の全体の大きさを見る
    app()->instance(ValidatePostSize::class, new class extends ValidatePostSize
    {
        protected function getPostMaxSize(): int
        {
            return 5 * 1024 * 1024;
        }
    });
    preg_match('/([\d.]+)MB まで/u', formFileHint((string) get(FORM_FILE_URL)->getContent())[0] ?? '', $shown);
    $content = WorkReportUploads::pdf((int) ((float) ($shown[1] ?? 0) * 1024 * 1024));
    $name = str_repeat('長', 251).'.pdf';
    $input = RegistrationForm::input([
        'name' => str_repeat($character, 255), 'residence' => str_repeat($character, 255), 'years_of_experience' => '60',
        'skills' => str_repeat($character, 16000), 'desired_work_style' => str_repeat($character, 16000), 'profile_text' => str_repeat($character, 16000),
    ]);
    // ブラウザが送る本文（multipart/form-data）の長さ
    $boundary = '------WebKitFormBoundary'.str_repeat('x', 16);
    $length = strlen("{$boundary}--\r\n");
    foreach (['_token' => str_repeat('t', 40), ...$input] as $field => $value) {
        $length += strlen("{$boundary}\r\nContent-Disposition: form-data; name=\"{$field}\"\r\n\r\n".(is_string($value) ? $value : '')."\r\n");
    }
    $length += strlen("{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{$name}\"\r\nContent-Type: application/pdf\r\n\r\n\r\n") + strlen($content);
    expect($length)->toBeGreaterThan(4.9 * 1024 * 1024 - (4 - strlen($character)) * 50000);

    $server = ['CONTENT_LENGTH' => (string) $length];
    call('POST', FORM_FILE_URL, $input, [], ['file' => WorkReportUploads::upload($name, $content)], $server)->assertRedirect(url(FORM_FILE_RECEIVED));
    expect(formFileCounts())->toBe([1, 1, 1]);
    // 差し替えた検査が働いている
    call('POST', FORM_FILE_URL, $input, [], [], ['CONTENT_LENGTH' => (string) (5 * 1024 * 1024 + 1)])->assertStatus(413);
})->with(['日本語' => ['あ'], '絵文字' => ['😀']]);

test('[U3-8] 2つ以上のファイルと、別の名前の欄に付けたファイルは、黙って捨てずに断る', function (Closure $files) {
    /** @var array<string, mixed> $values */
    $values = $files();
    $html = formFileSend([...RegistrationForm::input(), ...$values]);

    expect(formFileErrors($html))->toBe([FORM_FILE_SUMMARY, FORM_FILE_ONE])
        ->and(formFileHint($html)[0] ?? '')->toStartWith(FORM_FILE_RESELECT);
    assertFormFileKept($html);
})->with([
    '同じ欄に2つ' => [fn () => ['file' => [WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf()), WorkReportUploads::upload('b.pdf', WorkReportUploads::pdf())]]],
    '同じ欄に、並びの形で1つ' => [fn () => ['file' => [WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf())]]],
    '別の欄にも1つ' => [fn () => ['file' => WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf()), 'other' => WorkReportUploads::upload('b.pdf', WorkReportUploads::pdf())]],
    '別の欄だけ' => [fn () => ['attachment' => WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf())]],
    '別の欄の、深い所' => [fn () => ['other' => ['x' => ['y' => WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf())]]]],
    'ファイルの代わりに文字' => [fn () => ['file' => 'a.pdf', 'other' => WorkReportUploads::upload('a.pdf', WorkReportUploads::pdf())]],
]);

test('[U3-9] ほかの項目の誤りで戻ると、選んだ人にだけ、選び直すことが欄のそばに出る。置き場所にファイルは増えず、入力の残りに名前が無い', function (array $values) {
    /** @var array<string, string> $values */
    $client = new SessionClient;
    expect(formFileHint((string) $client->get(FORM_FILE_URL)->getContent())[0] ?? '')->not->toContain(FORM_FILE_RESELECT);

    $file = WorkReportUploads::upload('mejirushi.pdf', WorkReportUploads::pdf());
    $client->post(FORM_FILE_URL, formFileInput($file, $values))->assertRedirect(url(FORM_FILE_URL));
    expect($client->storedSession())->toContain('hanako@example.com')
        ->and($client->storedSession())->not->toContain('mejirushi')
        // セッションの JSON では / が \/ になるので、場所の全体でなく、最後の名前で探す
        ->and($client->storedSession())->not->toContain(basename($file->getPathname()));
    expect(formFileHint((string) $client->get(FORM_FILE_URL)->getContent())[0] ?? '')->toStartWith(FORM_FILE_RESELECT)
        ->and(formFileCounts())->toBe([0, 0, 0]);

    // 選ばずに送ったら、出ない。印の名前を送っても出ない
    $html = formFileSend([...RegistrationForm::input($values), 'engineer_registration_file_chosen' => '1'], client: $client);
    expect(formFileHint($html)[0] ?? '')->toStartWith('PDF（.pdf）');
})->with([
    '項目の誤り' => [['name' => '']],
    '利用目的の文が変わった' => [['purpose_key' => 'old']],
    '見えない欄が埋まった' => [['entry_check' => 'x']],
]);

test('[U3-9][U3-12] 件数の上限と混雑で断られた送信は、ファイルを付けていても 028 と同じ 429 で、選び直すことが出て、ファイルは増えない', function (Closure $reach) {
    $reach();
    $before = formFileCounts();
    $client = new SessionClient('192.0.2.1');
    $refused = ['いまは登録を受け付けられません。入力した内容は登録していません。時間をおいてからもう一度送るか、問い合わせ先（contact@example.com）へ連絡してください。'];

    $html = (string) $client->post(FORM_FILE_URL, formFileInput())->assertTooManyRequests()->assertHeader('Cache-Control', 'no-store, private')->getContent();
    expect(formFileErrors($html))->toBe($refused)
        ->and(formFileHint($html)[0] ?? '')->toStartWith(FORM_FILE_RESELECT)
        ->and($html)->not->toContain('職務経歴書.pdf')
        ->and($client->storedSession())->not->toContain('hanako')
        ->and(formFileCounts())->toBe($before);

    $html = (string) $client->post(FORM_FILE_URL, RegistrationForm::input())->assertTooManyRequests()->getContent();
    expect(formFileErrors($html))->toBe($refused)
        ->and(formFileHint($html)[0] ?? '')->not->toContain(FORM_FILE_RESELECT);
    RegistrationUploads::otherConnection()->disconnect();
})->with([
    '同じ IP' => [fn () => RateLimiter::increment('engineer-registration|'.hash('sha256', '192.0.2.1'), 3600, 10)],
    '全体' => [fn () => EngineerLead::factory()->count(50)->create()],
    '混雑' => [fn () => RegistrationUploads::otherConnection()->scalar('select get_lock(?, 0)', [RegisterEngineerLead::mutexName()])],
]);

test('[U3-10] 合計が 1019MB を超えると、欄の代わりにファイルなしで登録できることが出て、登録は通る。1件消すと、また欄が出る', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFile::factory()->for($lead)->createOne(['size' => 1]);
    EngineerLeadFile::factory()->createOne(['size' => 1019 * 1024 * 1024]);

    $html = (string) get(FORM_FILE_URL)->assertOk()->getContent();
    expect(formFileHint($html))->toBe([])
        ->and(formFileTexts($html, '//input[@type="file"]'))->toBe([])
        ->and(formFileTexts($html, '//form//p'))->toContain('スキルシートか職務経歴書: '.FORM_FILE_UNAVAILABLE)
        ->and($html)->not->toContain('消してから添えてください')
        ->and(formFileErrors($html))->toBe([]);
    formFileSend(RegistrationForm::input(), FORM_FILE_RECEIVED);
    expect(EngineerLead::query()->count())->toBe(3);

    actingAs(User::factory()->agent()->createOne());
    delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertSessionHasNoErrors();
    $html = (string) get(FORM_FILE_URL)->assertOk()->getContent();
    expect(formFileHint($html))->toHaveCount(1)
        ->and($html)->not->toContain(FORM_FILE_UNAVAILABLE);
});

test('[U3-11] 欄が出ているうちに開いた画面から、上限に達した後に送ると、登録されず、入力が残り、ファイルなしなら登録できると出る', function () {
    $client = new SessionClient;
    expect(formFileHint((string) $client->get(FORM_FILE_URL)->getContent()))->toHaveCount(1);
    $full = EngineerLeadFile::factory()->createOne(['size' => 1020 * 1024 * 1024]);

    $html = formFileSend(formFileInput(), client: $client);
    expect(formFileErrors($html))->toBe([FORM_FILE_SUMMARY, '登録していません。'.FORM_FILE_UNAVAILABLE])
        ->and(formFileHint($html))->toBe([]);
    $lead = $full->engineerLead()->sole();
    $full->delete();
    $lead->delete();
    assertFormFileKept($html);

    formFileSend(RegistrationForm::input(), FORM_FILE_RECEIVED, $client);
    expect(formFileCounts())->toBe([1, 0, 0]);
});

test('[U3-13] ファイルを保存できないと、500 でなく、入力を残したフォームに、保存できなかったことと、ファイルなしで登録できることが出る', function () {
    WorkReportUploads::breakDisk();
    $html = formFileSend(formFileInput());

    expect(formFileErrors($html))->toBe([FORM_FILE_SUMMARY, 'ファイルを保存できなかったので、登録していません。もう一度ファイルを選んで送るか、ファイルを付けずに登録してください。'])
        ->and(formFileHint($html)[0] ?? '')->toStartWith(FORM_FILE_RESELECT)
        ->and($html)->toContain('3月から参加できます')
        ->and([EngineerLead::query()->count(), EngineerLeadFile::query()->count()])->toBe([0, 0]);
});

test('[U3-14] 行の保存で DB の例外が起きるか、確定の所で失敗すると、受け付けたと出ず、画面とログに、名前と送られた値が無い', function (string $where) {
    config(['app.debug' => false]);
    if ($where === '確定') {
        // テストのトランザクションの中では COMMIT が走らないので、確定の直後に失敗させる（操作から見れば、同じ所で例外が出る）
        Event::listen(TransactionCommitted::class, fn () => throw new RuntimeException('確定できない'));
    } else {
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use ($where): void {
            if (str_starts_with($query, "insert into `{$where}`")) {
                DB::insert(str_replace("`{$where}`", '`missing_table`', $query), $bindings);
            }
        });
    }
    $client = new SessionClient;
    $input = formFileInput(WorkReportUploads::upload('mejirushi.pdf', WorkReportUploads::pdf()), ['name' => 'Hanako']);

    /** @var TestResponse<Response> $response */
    [$response, $log] = TraceLog::capture(fn (): TestResponse => $client->post(FORM_FILE_URL, $input));
    $response->assertInternalServerError()->assertDontSee('受け付けました')->assertDontSee('mejirushi')->assertDontSee('Hanako');
    foreach (['mejirushi', 'Hanako', 'hanako'] as $value) {
        expect($log)->not->toContain($value);
    }
    expect($log)->toContain($where === '確定' ? '確定できない' : 'SQLSTATE');
    $client->get(FORM_FILE_RECEIVED)->assertRedirect(url(FORM_FILE_URL));
})->with(['engineer_leads', 'engineer_lead_files', '確定']);

test('[U3-15] 場所・種類・大きさ・別の見込みの id を足しても使われず、公開の URL から開けない', function () {
    Storage::fake('public');
    config(['filesystems.default' => 'public']);
    $other = EngineerLead::factory()->createOne();
    $public = count(File::allFiles(public_path()));
    formFileSend(formFileInput(values: ['path' => 'x/mejirushi.pdf', 'type' => 'docx', 'size' => '1', 'engineer_lead_id' => (string) $other->id, 'upload' => 'x']), FORM_FILE_RECEIVED);

    $file = EngineerLeadFile::query()->sole();
    expect($file->engineer_lead_id)->not->toBe($other->id)
        ->and($file->only(['type', 'size']))->toBe(['type' => EngineerLeadFileType::Pdf, 'size' => 300 * 1024])
        ->and($file->path)->toMatch('#\Aengineer-lead-files/[A-Za-z0-9]{40}\.pdf\z#')
        ->and(Storage::disk('public')->allFiles())->toBe([])
        ->and(count(File::allFiles(public_path())))->toBe($public);
    get('/storage/'.$file->path)->assertNotFound();
});

test('[U3-15] 改行・制御文字・文字の向きを変える記号は名前に残らず、長い名前は拡張子を残して縮める', function (string $name, string $shown) {
    formFileSend(formFileInput(WorkReportUploads::upload($name, WorkReportUploads::pdf())), FORM_FILE_RECEIVED);

    expect(EngineerLeadFile::query()->sole()->name)->toBe($shown);
})->with([
    '見えない文字' => ["職務\r\n経\u{202E}歴\u{0007}\u{2028}書.pdf\u{200F}", '職務経歴書.pdf'],
    '拡張子を隠す記号' => ["経歴\u{202E}fdp.pdf", '経歴fdp.pdf'],
    '300文字' => [str_repeat('長', 296).'.pdf', str_repeat('長', 251).'.pdf'],
    '記号' => ['経歴／書%"最終".pdf', '経歴／書%"最終".pdf'],
]);

test('[U3-16] PHP がファイルを受け取れない設定なら、欄を出さず、ファイルなしで登録できる。付けて送られたら、黙って捨てずに断る', function (string $upload, string $post, string $fileUploads, string $maxFileUploads) {
    formFileLimit($upload, $post, $fileUploads, $maxFileUploads);
    $html = (string) get(FORM_FILE_URL)->assertOk()->getContent();
    expect(formFileHint($html))->toBe([])
        ->and(formFileTexts($html, '//form//p'))->toContain('スキルシートか職務経歴書: '.FORM_FILE_UNAVAILABLE);

    foreach ([null, new UploadedFile('', 'a.pdf', null, UPLOAD_ERR_INI_SIZE, true)] as $file) {
        $errors = formFileErrors(formFileSend(formFileInput($file)));
        expect($errors)->toBe([FORM_FILE_SUMMARY, FORM_FILE_UNAVAILABLE])
            ->and(formFileCounts())->toBe([0, 0, 0]);
    }
    formFileSend(RegistrationForm::input(), FORM_FILE_RECEIVED);
    expect(formFileCounts())->toBe([1, 0, 0]);
})->with([
    'file_uploads が無効' => ['5M', '8M', '0', '20'],
    'file_uploads が Off' => ['5M', '8M', 'Off', '20'],
    'file_uploads が空' => ['5M', '8M', '', '20'],
    'max_file_uploads が 0' => ['5M', '8M', '1', '0'],
    '送れる大きさが 0' => ['5M', '100K', '1', '20'],
]);

test('[U3-16] 渡さなければ、動いている PHP の設定で決める', function () {
    $current = array_map(fn (string $name): string => (string) ini_get($name), ['upload_max_filesize', 'post_max_size', 'file_uploads', 'max_file_uploads']);

    expect((new EngineerLeadFileLimit)->kilobytes)->toBe((new EngineerLeadFileLimit(...$current))->kilobytes);
});

test('[U3-17] PHP が受け取りきれなかったファイルは、選ばなかったことにせずに断り、選び直すかファイルなしで登録するよう伝える', function (int $error, ?string $message, bool $isLogged) {
    $logs = [];
    Log::listen(function (MessageLogged $log) use (&$logs): void {
        $logs[] = [$log->level, $log->context];
    });
    $html = formFileSend(formFileInput(new UploadedFile('', 'mejirushi.pdf', null, $error, true)));

    expect(formFileErrors($html))->toBe([FORM_FILE_SUMMARY, $message ?? 'ファイルを受け取りきれなかったので、登録していません。もう一度ファイルを選んで送るか、ファイルを付けずに登録してください。'])
        ->and(formFileHint($html)[0] ?? '')->toStartWith(FORM_FILE_RESELECT)
        ->and($logs)->toBe($isLogged ? [['error', ['upload_error' => $error]]] : []);
    assertFormFileKept($html);
})->with([
    '途中で切れた' => [UPLOAD_ERR_PARTIAL, null, false],
    '一時の置き場所が無い' => [UPLOAD_ERR_NO_TMP_DIR, null, true],
    '書けない' => [UPLOAD_ERR_CANT_WRITE, null, true],
    '拡張機能が止めた' => [UPLOAD_ERR_EXTENSION, null, true],
    'PHP の上限を超えた' => [UPLOAD_ERR_INI_SIZE, 'ファイルが大きすぎます。'.FORM_FILE_ONE, false],
]);

test('[U3-18] フォームが閉じている間は、ファイルを付けた送信も 404 で、何も増えない', function () {
    RegistrationForm::config(['enabled' => false]);
    $client = new SessionClient;
    $client->post(FORM_FILE_URL, formFileInput())->assertNotFound();
    // 誤りのあるファイルでも同じ
    $client->post(FORM_FILE_URL, formFileInput(WorkReportUploads::upload('a.txt', 'x')))->assertNotFound();

    expect(formFileCounts())->toBe([0, 0, 0]);
});

test('[U3-19] 前から同じメールアドレスの見込みがあっても無くても、ファイルを付けた送信の応答は同じで、前のファイルは変わらない', function () {
    $send = function (): array {
        $client = new SessionClient;
        $response = $client->post(FORM_FILE_URL, formFileInput());

        return [$response->getStatusCode(), $response->headers->get('Location'), $response->getContent(), formFileTexts((string) $client->get(FORM_FILE_RECEIVED)->assertOk()->getContent(), '')];
    };
    $first = $send();
    EngineerLeadFile::query()->delete();
    // メールの記録（ExecPlan 033）は見込みを指すので、先に消す
    EngineerLeadMail::query()->delete();
    EngineerLead::query()->delete();
    $file = EngineerLeadFiles::attach(EngineerLead::factory()->createOne(['email' => 'hanako@example.com']), content: '前のファイル');
    $before = $file->refresh()->getAttributes();

    expect($send())->toBe($first)
        ->and($file->refresh()->getAttributes())->toBe($before)
        ->and(Storage::disk(EngineerLeadFile::DISK)->get($file->path))->toBe('前のファイル')
        ->and(EngineerLeadFile::query()->count())->toBe(2);
});

<?php

use App\Actions\DeleteEngineerLead;
use App\Enums\EngineerLeadFileType;
use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\InterviewNote;
use App\Models\Invitation;
use App\Models\User;
use App\Models\WorkReportFile;
use App\View\EngineerLeadDisplay;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\EngineerLeadFiles;
use Tests\Support\NarrowSelect;
use Tests\Support\TraceLog;
use Tests\Support\WorkReportUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;

// 見込みエンジニアに添えられたファイルの表示・取り出し・削除（ExecPlan 031 U1。access-control-and-roles.md「6.13」、
// hosting-and-operations-constraints.md「3.3」）。テストの名前の先頭の [U1-n] は、受け入れ条件の [U1] の n 行目。
// 知らない外部キーに拒まれたときと、確定に失敗したときは EngineerLeadForeignKeyTest、行のある状態でのマイグレーションは EngineerLeadMigrationTest

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake(EngineerLeadFile::DISK));

const LEAD_FILE_SCAN_NOTICE = '登録フォームから送られたファイルです。ウイルスの検査はしていません。';
const LEAD_FILE_DELETION_NOTICE = '添えられたスキルシートか職務経歴書のファイルも消えます。';

function leadFileLogin(UserRole $role = UserRole::Agent): User
{
    $user = User::factory()->createOne(['role' => $role]);
    actingAs($user);

    return $user;
}

/**
 * 画面の本文の枠の中で、XPath に当たる要素の文字（空白をまとめる）
 *
 * @return list<string>
 */
function leadFileTexts(string $url, string $path): array
{
    $document = new DOMDocument;
    $document->loadHTML('<?xml encoding="UTF-8">'.get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    $texts = [];
    foreach ((new DOMXPath($document))->query("//main{$path}") ?: [] as $node) {
        $texts[] = trim((string) preg_replace('/\s+/u', ' ', (string) $node->nodeValue));
    }

    return $texts;
}

function leadFileUrl(EngineerLead|int $lead): string
{
    return route('agent.engineers.leads.file', $lead);
}

function leadFileDeletionUrl(EngineerLead $lead): string
{
    return route('agent.engineers.leads.deletion.show', $lead);
}

/**
 * 詳細の「登録内容」の、ファイルの項目の値
 *
 * @return list<string>
 */
function leadFileItem(EngineerLead $lead, string $inside = ''): array
{
    return leadFileTexts(route('agent.engineers.leads.show', $lead), '//section[h2="登録内容"]//dt[.="スキルシートか職務経歴書"]/following-sibling::dd[1]'.$inside);
}

/**
 * 見込み・添付・面談メモの行と、ディスクのファイル
 *
 * @return array{list<mixed>, list<mixed>, list<mixed>, array<int, string>}
 */
function leadFileStored(): array
{
    $rows = fn (string $table): array => array_values(DB::table($table)->orderBy('id')->get()->map(fn (stdClass $row): array => (array) $row)->all());

    return [$rows('engineer_leads'), $rows('engineer_lead_files'), $rows('interview_notes'), Storage::disk(EngineerLeadFile::DISK)->allFiles()];
}

/**
 * 応答のたびに記録されるログの、重さ・文・中身
 *
 * @return ArrayObject<int, array{string, string, array<mixed>}>
 */
function leadFileLogs(): ArrayObject
{
    /** @var ArrayObject<int, array{string, string, array<mixed>}> $logs */
    $logs = new ArrayObject;
    Log::listen(function (MessageLogged $log) use ($logs): void {
        $logs->append([$log->level, $log->message, $log->context]);
    });

    return $logs;
}

/**
 * 置き場所のディレクトリの権限を $mode にして $run を実行し、元に戻す。権限の効かない利用者（root）で実行すると失敗にする
 */
function leadFileWithDirectoryMode(int $mode, Closure $run): void
{
    $directory = Storage::disk(EngineerLeadFile::DISK)->path(EngineerLeadFile::DIRECTORY);
    chmod($directory, $mode);
    clearstatcache();
    try {
        expect(is_writable($directory))->toBeFalse('権限の効く利用者で実行する（-u sail）');
        $run();
    } finally {
        chmod($directory, 0755);
        clearstatcache();
    }
}

test('[U1-1][U1-5] 詳細に名前・大きさ・ウイルスの検査をしていないことが出て、取り出すと元と同じになり、消すと見込み・添付の行・ファイルが無くなる', function (UserRole $role) {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'email' => 'hanako@example.com']);
    $file = EngineerLeadFiles::attach($lead);
    leadFileLogin($role);

    expect(leadFileItem($lead))->toBe(['職務経歴書.pdf （300KB） '.LEAD_FILE_SCAN_NOTICE])
        ->and(leadFileItem($lead, '//a/@href'))->toBe([leadFileUrl($lead)])
        ->and(get(leadFileUrl($lead))->assertOk()->streamedContent())->toBe(EngineerLeadFiles::content())
        ->and(leadFileTexts(leadFileDeletionUrl($lead), '//p'))->toContain(LEAD_FILE_DELETION_NOTICE);

    delete(leadFileDeletionUrl($lead))->assertRedirect(route('agent.engineers.index'));
    get('/agent/engineers')->assertSee('見込みエンジニアを消しました。');
    expect(leadFileStored())->toBe([[], [], [], []])
        ->and(Storage::disk(EngineerLeadFile::DISK)->exists($file->path))->toBeFalse();
})->with(['エージェント' => [UserRole::Agent], 'オーナー' => [UserRole::Owner]]);

test('[U1-5] 確認の画面に、面談メモの件数とファイルの両方が出る。無ければどちらも出ない', function () {
    $lead = EngineerLead::factory()->createOne();
    leadFileLogin();
    $texts = leadFileTexts(leadFileDeletionUrl($lead), '//p');
    expect(implode($texts))->not->toContain('面談メモ')
        ->and(implode($texts))->not->toContain('ファイル');

    EngineerLeadFiles::attach($lead);
    InterviewNote::factory()->for($lead)->count(2)->create();
    expect(leadFileTexts(leadFileDeletionUrl($lead), '//p'))
        ->toContain('面談メモ2件も消えます。本文を消したものと、ほかの人が書いたものも含みます。', LEAD_FILE_DELETION_NOTICE);
});

test('[U1-2] 担当者でないエージェントもオーナーも取り出せて、正式登録済みと招待中でも変わらない。添付の無い見込みと無い見込みは 404', function (UserRole $role, Closure $refer) {
    $lead = EngineerLead::factory()->createOne(['assigned_agent_id' => User::factory()->agent()->createOne()->id]);
    $refer($lead);
    EngineerLeadFiles::attach($lead);
    $without = EngineerLead::factory()->createOne();
    leadFileLogin($role);

    expect(get(leadFileUrl($lead))->assertOk()->streamedContent())->toBe(EngineerLeadFiles::content());
    get(leadFileUrl($without))->assertNotFound();
    get(leadFileUrl($without->id + 1000))->assertNotFound();
})->with(['エージェント' => [UserRole::Agent], 'オーナー' => [UserRole::Owner]])->with([
    'どちらでもない' => [fn (EngineerLead $lead) => null],
    '正式登録済み' => [fn (EngineerLead $lead) => Engineer::factory()->for($lead)->create()],
    '招待中' => [fn (EngineerLead $lead) => Invitation::factory()->createOne(['engineer_lead_id' => $lead->id])],
]);

test('[U1-2] エンジニア（正式登録された本人も）とクライアント担当者は、添付・見込みの有無によらず 403、未ログインは /login へ送る', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFiles::attach($lead);
    $own = Engineer::factory()->for($lead)->createOne()->user()->sole();
    $without = EngineerLead::factory()->createOne();
    $urls = [leadFileUrl($lead), leadFileUrl($without), leadFileUrl($without->id + 1000)];

    foreach ([$own, User::factory()->engineer()->createOne(), User::factory()->clientContact()->createOne()] as $user) {
        actingAs($user);
        foreach ($urls as $url) {
            get($url)->assertForbidden();
        }
    }
    Auth::logout();
    foreach ($urls as $url) {
        get($url)->assertRedirect('/login');
    }
});

test('[U1-2] Policy の view が拒否すると、エージェントでも、添付の有無によらず 403', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFiles::attach($lead);
    $without = EngineerLead::factory()->createOne();
    leadFileLogin();
    Gate::before(fn (User $user, string $ability, array $arguments): ?bool => $ability === 'view' && ($arguments[0] ?? null) instanceof EngineerLead ? false : null);

    get(leadFileUrl($lead))->assertForbidden();
    get(leadFileUrl($without))->assertForbidden();
});

test('[U1-3] 応答は、確かめた種類で、送られた名前で保存させ、種類を推測させず、残させない', function (string $name, EngineerLeadFileType $type, string $mimeType, string $content) {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFiles::attach($lead, ['name' => $name, 'type' => $type], $content);
    leadFileLogin();
    expect(leadFileItem($lead, '//a'))->toBe([$name]);

    $response = get(leadFileUrl($lead))->assertOk();
    expect($response->streamedContent())->toBe($content)
        ->and($response->headers->get('Content-Type'))->toBe($mimeType)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Disposition'))->toBe("attachment; filename=engineer-lead-{$lead->id}.{$type->value}; filename*=utf-8''".rawurlencode($name))
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->hasCacheControlDirective('public'))->toBeFalse();
})->with([
    'PDF' => ['職務経歴書.pdf', EngineerLeadFileType::Pdf, 'application/pdf', EngineerLeadFiles::content()],
    '記号のある名前' => ['経歴／書%"最終".pdf', EngineerLeadFileType::Pdf, 'application/pdf', EngineerLeadFiles::content()],
    'Excel' => ['スキルシート.xlsx', EngineerLeadFileType::Xlsx, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', WorkReportUploads::xlsx()],
    'Word' => ['職務経歴書.docx', EngineerLeadFileType::Docx, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', WorkReportUploads::docx()],
]);

test('[U1-4] 添付の無い見込みの詳細には「なし」と出て、取り出すリンクが無い', function () {
    $lead = EngineerLead::factory()->createOne();
    // ほかの見込みのファイルが出ない
    EngineerLeadFiles::attach(EngineerLead::factory()->createOne());
    leadFileLogin();

    expect(leadFileItem($lead))->toBe(['なし'])
        ->and(leadFileTexts(route('agent.engineers.leads.show', $lead), '//a[contains(@href, "/file")]'))->toBe([]);
});

test('[U1-4] エンジニアの一覧とダッシュボードには、ファイルの名前も有無も出ず、ファイルの表を読まない', function (string $url) {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子', 'created_at' => '2027-01-05 10:00:00']);
    leadFileLogin();
    // 画面ごとに変わる値（CSRF のトークンなど）を除いて、本文の枠を比べる
    $main = fn (): array => leadFileTexts($url, '');
    $before = $main();
    EngineerLeadFiles::attach($lead);
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect($main())->toBe($before)
        ->and(implode($before))->toContain('山田 花子')
        ->and($queries)->not->toBeEmpty()
        ->and(implode("\n", $queries))->not->toContain('engineer_lead_files');
})->with(['一覧' => ['/agent/engineers'], 'ダッシュボード' => ['/agent']]);

test('[U1-4] 一覧と詳細の問い合わせの数は、添付のある見込みが増えても変わらず、全列で読まない', function (bool $isList) {
    $agent = leadFileLogin();
    $lead = EngineerLead::factory()->createOne(['email' => 'same@example.com']);
    EngineerLeadFiles::attach($lead);
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([1, 10] as $added) {
        EngineerLead::factory()->count($added)->create(['email' => 'same@example.com'])->each(fn (EngineerLead $other) => EngineerLeadFiles::attach($other, content: 'x'));
        actingAs(User::query()->findOrFail($agent->id));
        $count = 0;
        NarrowSelect::assertNarrow(fn () => get($isList ? '/agent/engineers' : route('agent.engineers.leads.show', $lead))->assertOk(), ['users']);
        $counts[] = $count;
    }

    expect($counts[1])->toBe($counts[0]);
})->with(['一覧' => [true], '詳細' => [false]]);

test('[U1-5] 正式登録済みか招待中の見込みは、消そうとしても理由が出て、添付の行もファイルも残る', function (Closure $refer, string $reason) {
    $lead = EngineerLead::factory()->createOne();
    $refer($lead);
    EngineerLeadFiles::attach($lead);
    InterviewNote::factory()->for($lead)->createOne();
    leadFileLogin();
    $before = leadFileStored();

    get(leadFileDeletionUrl($lead))->assertRedirect(route('agent.engineers.leads.show', $lead));
    delete(leadFileDeletionUrl($lead))->assertRedirect(route('agent.engineers.leads.show', $lead));
    expect(leadFileTexts(route('agent.engineers.leads.show', $lead), '//*[@id="error-lead_deletion"]'))->toBe([$reason])
        ->and(leadFileStored())->toBe($before);
})->with([
    '正式登録済み' => [fn (EngineerLead $lead) => Engineer::factory()->for($lead)->create(), DeleteEngineerLead::REGISTERED],
    '招待中' => [fn (EngineerLead $lead) => Invitation::factory()->createOne(['engineer_lead_id' => $lead->id]), DeleteEngineerLead::INVITED],
]);

test('[U1-6] ファイルを消せないと、見込み・添付・面談メモ（本文を消したものも）の行が残って理由が出る。場所だけがログに残り、直すと消せる', function (int $mode) {
    $lead = EngineerLead::factory()->createOne(['name' => '山田 花子']);
    $file = EngineerLeadFiles::attach($lead);
    InterviewNote::factory()->for($lead)->createOne();
    InterviewNote::factory()->for($lead)->erased()->createOne();
    leadFileLogin();
    $before = leadFileStored();
    $logs = leadFileLogs();
    $url = leadFileDeletionUrl($lead);

    leadFileWithDirectoryMode($mode, function () use ($lead, $url): void {
        delete($url)->assertRedirect(route('agent.engineers.leads.show', $lead));
        // 権限が無い間も、詳細は開ける
        expect(leadFileTexts(route('agent.engineers.leads.show', $lead), '//*[@id="error-lead_deletion"]'))
            ->toBe(['添えられたファイルを消せなかったので、この見込みエンジニアの登録も消していません。もう一度消しても同じときは、Tulpa を設置した人に、ファイルの置き場所の権限を確かめてもらってください。']);
    });
    expect(leadFileStored())->toBe($before)
        ->and($logs->getArrayCopy())->toBe([['error', '見込みエンジニアに添えられたファイルを消せなかった', ['path' => $file->path]]]);

    delete($url)->assertRedirect(route('agent.engineers.index'))->assertSessionHasNoErrors();
    expect(leadFileStored())->toBe([[], [], [], []]);
})->with(['書けない' => [0555], '入れない' => [0000], '一覧は見えるが入れない' => [0444]]);

test('[U1-6] 置き場所のルートを用意できないときも、500 でなく、消していないことが出る', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFiles::attach($lead);
    leadFileLogin();
    WorkReportUploads::breakDisk();

    delete(leadFileDeletionUrl($lead))->assertSessionHasErrors(['lead_deletion' => DeleteEngineerLead::FILE_NOT_DELETED]);
    expect(EngineerLead::query()->count())->toBe(1)
        ->and(EngineerLeadFile::query()->count())->toBe(1);
});

test('[U1-7] 行はあるのに元のファイルを読めない見込みは、詳細が開け、取り出しは 500 で、見込みと添付の id だけがログに残り、見込みは消せる', function (Closure $break) {
    config(['app.debug' => false]);
    $lead = EngineerLead::factory()->createOne();
    $file = EngineerLeadFiles::attach($lead, ['name' => '氏名の目印.pdf']);
    $break($file);
    leadFileLogin();
    expect(leadFileItem($lead, '//a'))->toBe(['氏名の目印.pdf']);
    $logs = leadFileLogs();

    $response = get(leadFileUrl($lead))->assertStatus(500);
    expect($response->headers->get('Content-Disposition'))->toBeNull()
        ->and((string) $response->getContent())->not->toContain('氏名の目印')
        ->and((string) $response->getContent())->not->toContain($file->path)
        ->and($logs->getArrayCopy())->toBe([['error', '見込みエンジニアのファイルを、保存した場所から元のまま読めない', ['engineer_lead_id' => $lead->id, 'engineer_lead_file_id' => $file->id]]]);

    delete(leadFileDeletionUrl($lead))->assertRedirect(route('agent.engineers.index'))->assertSessionHasNoErrors();
    expect(leadFileStored())->toBe([[], [], [], []]);
})->with([
    'ファイルが無い' => [fn (EngineerLeadFile $file) => Storage::disk(EngineerLeadFile::DISK)->delete($file->path)],
    'ディレクトリごと無い' => [fn (EngineerLeadFile $file) => Storage::disk(EngineerLeadFile::DISK)->deleteDirectory(EngineerLeadFile::DIRECTORY)],
    '途中で切れている' => [fn (EngineerLeadFile $file) => Storage::disk(EngineerLeadFile::DISK)->put($file->path, '%PDF-')],
]);

test('[U1-7] 置き場所のルートを用意できないときも、取り出しは 500 で、見込みと添付の id だけがログに残る', function () {
    $lead = EngineerLead::factory()->createOne();
    $file = EngineerLeadFiles::attach($lead);
    leadFileLogin();
    WorkReportUploads::breakDisk();
    $logs = leadFileLogs();

    get(leadFileUrl($lead))->assertStatus(500);
    expect($logs->getArrayCopy())->toBe([['error', '見込みエンジニアのファイルを、保存した場所から元のまま読めない', ['engineer_lead_id' => $lead->id, 'engineer_lead_file_id' => $file->id]]]);
});

test('[U1-7] ファイルを消した後に、消した記録のログが失敗すると、行は残り、もう一度消せる', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFiles::attach($lead);
    InterviewNote::factory()->for($lead)->createOne();
    leadFileLogin();
    [$leads, $files, $notes] = leadFileStored();
    $isBroken = true;
    Log::listen(function (MessageLogged $log) use (&$isBroken): void {
        if ($isBroken && $log->message === '見込みエンジニアを消した') {
            $isBroken = false;
            throw new RuntimeException('ログに書けない');
        }
    });

    delete(leadFileDeletionUrl($lead))->assertStatus(500);
    expect(leadFileStored())->toBe([$leads, $files, $notes, []]);
    expect(leadFileItem($lead, '//a'))->toBe(['職務経歴書.pdf']);
    delete(leadFileDeletionUrl($lead))->assertRedirect(route('agent.engineers.index'));
    expect(leadFileStored())->toBe([[], [], [], []]);
});

test('[U1-8] 見込みを消しても、ほかの見込みの行とファイル、稼働報告のファイルは減らない', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFiles::attach($lead);
    $other = EngineerLeadFiles::attach(EngineerLead::factory()->createOne(), content: 'ほかの見込み');
    $report = WorkReportFile::factory()->createOne();
    $disk = Storage::disk(EngineerLeadFile::DISK);
    $disk->put($report->path, '稼働報告');
    leadFileLogin();

    delete(leadFileDeletionUrl($lead))->assertSessionHasNoErrors();
    expect(EngineerLeadFile::query()->pluck('id')->all())->toBe([$other->id])
        ->and(WorkReportFile::query()->count())->toBe(1)
        ->and($disk->get($other->path))->toBe('ほかの見込み')
        ->and($disk->get($report->path))->toBe('稼働報告')
        ->and($disk->allFiles())->toHaveCount(2);
});

test('[029 U3][031 U1] 消す順は、面談メモの行・補足の行・補足のリンクの行・メールの記録の行・添付の行・見込みの行・ファイル・消した記録のログ', function () {
    $lead = EngineerLead::factory()->createOne();
    $file = EngineerLeadFiles::attach($lead);
    InterviewNote::factory()->for($lead)->createOne();
    $agent = leadFileLogin();
    $steps = [];
    DB::listen(function (QueryExecuted $query) use (&$steps, $file): void {
        if (preg_match('/^delete from `(\w+)`/', $query->sql, $matches) === 1) {
            $steps[] = [$matches[1], Storage::disk(EngineerLeadFile::DISK)->exists($file->path)];
        }
    });
    Log::listen(function (MessageLogged $log) use (&$steps, $file): void {
        $steps[] = [$log->context, Storage::disk(EngineerLeadFile::DISK)->exists($file->path)];
    });

    delete(leadFileDeletionUrl($lead))->assertSessionHasNoErrors();
    expect($steps)->toBe([
        ['interview_notes', true],
        ['interview_supplements', true],
        ['interview_supplement_links', true],
        ['engineer_lead_mails', true],
        ['engineer_lead_files', true],
        ['engineer_leads', true],
        [['user_id' => $agent->id, 'engineer_lead_id' => $lead->id, 'interview_note_count' => 1, 'interview_supplement_count' => 0], false],
    ]);
});

test('[U1-6][U1-7] 名前と場所は、ログ・例外のトレース・URL に出ない（消せなかったときの場所だけは残す）', function () {
    $lead = EngineerLead::factory()->createOne();
    // トレースは文字列の先頭の15バイトまでを残すので、先頭に目印を置く
    $file = EngineerLeadFiles::attach($lead, ['name' => 'NAMEMARK.pdf', 'path' => 'PATHMARK.pdf'], WorkReportUploads::pdf());
    leadFileLogin();
    expect(leadFileUrl($lead))->toEndWith("/agent/engineer-leads/{$lead->id}/file");

    // 読めないとき
    $file->forceFill(['size' => 1])->save();
    [$response, $log] = TraceLog::capture(fn (): TestResponse => get(leadFileUrl($lead)));
    $response->assertStatus(500);
    expect($log)->toContain('元のまま読めない')
        ->and($log)->not->toContain('NAMEMARK')
        ->and($log)->not->toContain('PATHMARK');

    // 消した後の例外
    Log::listen(function (MessageLogged $message): void {
        if ($message->message === '見込みエンジニアを消した') {
            throw new RuntimeException('ログに書けない');
        }
    });
    [$response, $log] = TraceLog::capture(fn (): TestResponse => delete(leadFileDeletionUrl($lead)));
    $response->assertStatus(500);
    expect($log)->toContain('ログに書けない')
        ->and($log)->not->toContain('NAMEMARK')
        ->and($log)->not->toContain('PATHMARK')
        ->and(array_keys(EngineerLeadFile::query()->sole()->toArray()))->toBe(['id', 'engineer_lead_id', 'type', 'size']);
});

test('[U1-3] 取り出しの応答を作る途中で例外になっても、名前と場所は、例外のトレースに出ない', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFiles::attach($lead, ['name' => 'NAMEMARK.pdf', 'path' => 'PATHMARK.pdf'], 'x');
    leadFileLogin();
    // 例外は呼ばれた所で作る（トレースは、作った所のもの）
    Storage::shouldReceive('disk')->andReturnUsing(fn () => throw new RuntimeException('ディスクの設定が無い'));

    [$response, $log] = TraceLog::capture(fn (): TestResponse => get(leadFileUrl($lead)));
    $response->assertStatus(500);
    expect($log)->toContain('ディスクの設定が無い', 'StoredFileDownload')
        ->and($log)->not->toContain('NAMEMARK')
        ->and($log)->not->toContain('PATHMARK');
});

test('[U1-9] 添付の行は1つの見込みに1件までで、知らない種類は DB が拒否する', function () {
    $file = EngineerLeadFile::factory()->createOne();

    expect(fn () => EngineerLeadFile::factory()->createOne(['engineer_lead_id' => $file->engineer_lead_id]))->toThrow(QueryException::class)
        ->and(fn () => DB::table('engineer_lead_files')->where('id', $file->id)->update(['type' => 'PDF']))->toThrow(QueryException::class)
        ->and(EngineerLeadFile::query()->count())->toBe(1);
});

test('大きさは、1MB 未満を KB、それ以上を小数第1位までの MB で出し、端数は切り上げる', function (int $bytes, string $shown) {
    expect(EngineerLeadDisplay::fileSize($bytes))->toBe($shown);
})->with([[1, '1KB'], [300 * 1024, '300KB'], [300 * 1024 + 1, '301KB'], [1023 * 1024 + 1, '1MB'], [1536 * 1024, '1.5MB'], [5 * 1024 * 1024, '5MB']]);

test('DB が数を文字列で返す設定でも、ファイルを取り出せる', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadFiles::attach($lead);
    leadFileLogin();
    DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    try {
        get(leadFileUrl($lead))->assertOk();
    } finally {
        DB::connection()->getPdo()->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }
});

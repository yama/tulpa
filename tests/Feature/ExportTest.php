<?php

use App\Enums\WorkReportEventType;
use App\Enums\WorkReportStatus;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\Models\WorkReportFile;
use App\Services\Export\ExportCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Tests\Support\DemoData;
use Tests\Support\ExportFiles;
use Tests\Support\ProductionBoot;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\travelTo;

// オーナーが、業務のデータを種類ごとの CSV で取り出す（ExecPlan 042。access-control-and-roles.md「6.23」、open-questions.md「2.30」）。
// 列の一覧の検査は ExportCatalogTest、読んでいる間の更新と DB の失敗は ExportRaceTest

uses(RefreshDatabase::class);

const EXPORTS = '/owner/exports';

const EXPORT_LOG = 'データを書き出した';

beforeEach(fn () => travelTo(CarbonImmutable::parse(ExportFiles::NOW, 'Asia/Tokyo')));

/**
 * この後にログへ書かれる、書き出しの行
 *
 * @return ArrayObject<int, array{string, array<mixed>}> レベルと中身
 */
function exportLogs(): ArrayObject
{
    /** @var ArrayObject<int, array{string, array<mixed>}> $lines */
    $lines = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($lines): void {
        if ($event->message === EXPORT_LOG) {
            $lines[] = [$event->level, $event->context];
        }
    });

    return $lines;
}

/** ログを、一時のファイルへ本物の書式で書く。ファイルの場所を返す */
function exportLogFile(string $level): string
{
    $path = tempnam(sys_get_temp_dir(), 'tulpa-export-') ?: throw new RuntimeException('ログの一時ファイルを作れない');
    config(['logging.default' => 'export_test', 'logging.channels.export_test' => [...config()->array('logging.channels.daily'), 'driver' => 'single', 'path' => $path, 'level' => $level]]);
    Log::forgetChannel('export_test');

    return $path;
}

test('[U1] 9つの種類が、決まった見出しと値で取り出せる', function () {
    ['owner' => $owner, 'client' => $client, 'contact' => $contact, 'project' => $project, 'engineer' => $engineer, 'contract' => $contract, 'report' => $report] = ExportFiles::example();
    $agent = User::factory()->deactivatedAgent()->createOne(['name' => '佐藤 次郎', 'email' => 'sato@example.com']);
    $ids = fn (int ...$numbers): array => array_map(strval(...), $numbers);

    expect(ExportFiles::rows($owner, 'users'))->toBe([
        ['ユーザーの番号' => (string) $owner->id, '氏名' => '高橋 一郎', 'メールアドレス' => 'takahashi@example.com', 'ロール' => 'オーナー', '有効か（エージェントだけ）' => ''],
        ['ユーザーの番号' => (string) $engineer->user_id, '氏名' => '山田 花子', 'メールアドレス' => 'hanako@example.com', 'ロール' => 'エンジニア', '有効か（エージェントだけ）' => ''],
        ['ユーザーの番号' => (string) $agent->id, '氏名' => '佐藤 次郎', 'メールアドレス' => 'sato@example.com', 'ロール' => 'エージェント', '有効か（エージェントだけ）' => 'いいえ'],
    ])->and(ExportFiles::rows($owner, 'clients'))->toBe([
        ['クライアントの番号' => (string) $client->id, 'クライアント名' => '株式会社見本', '住所' => '東京都見本区1-2-3', '社内用メモ' => '請求書は月初に送る'],
    ])->and(ExportFiles::rows($owner, 'client-contacts'))->toBe([
        ['クライアント担当者の番号' => (string) $contact->id, 'クライアントの番号' => (string) $client->id, 'クライアント名' => '株式会社見本', '氏名' => '見本 太郎', 'メールアドレス' => 'taro@example.com', '有効か' => 'はい', '登録済みか' => 'いいえ'],
    ])->and(ExportFiles::table(ExportFiles::bytes($owner, 'projects')))->toBe([
        ['案件の番号', 'クライアントの番号', 'クライアント名', '案件名', '状態', '概要', '必要スキル', '単価レンジの下限（月額・税抜・円）', '単価レンジの上限（月額・税抜・円）', '勤務地', '稼働率（%）', '商流'],
        [[...$ids($project->id, $client->id), '株式会社見本', '案件A', '稼働中', '概要の文', 'PHP', '600000', '800000', '見本駅', '100', '元請けの見本 → 自社']],
    ])->and(ExportFiles::rows($owner, 'engineers'))->toBe([
        ['エンジニアの番号' => (string) $engineer->id, '氏名' => '山田 花子', 'メールアドレス' => 'hanako@example.com', 'スキル' => 'Laravel', 'AIスキル' => 'Claude', '経験' => '10年'],
    ])->and(ExportFiles::table(ExportFiles::bytes($owner, 'contracts')))->toBe([
        ['契約の番号', 'クライアントの番号', 'クライアント名', '案件の番号', '案件名', 'エンジニアの番号', 'エンジニアの氏名', '当事者の組み合わせ', '開始日', '終了日', '単価（月額・税抜・円）', '精算幅の下限（時間）', '精算幅の上限（時間）', '支払いサイト（月末締めの日数）'],
        [[...$ids($contract->id, $client->id), '株式会社見本', (string) $project->id, '案件A', (string) $engineer->id, '山田 花子', 'エージェント-エンジニア間の契約条件', '2027-01-01', '2027-04-30', '700000', '140', '180', '30']],
    ])->and(ExportFiles::rows($owner, 'work-records'))->toBe([
        ['契約の番号' => (string) $contract->id, '案件名' => '案件A', 'エンジニアの氏名' => '山田 花子', '日付' => '2027-01-15', '作業開始' => '09:00', '作業終了' => '12:00'],
    ])->and(ExportFiles::rows($owner, 'work-reports'))->toBe([
        ['稼働報告の番号' => (string) $report->id, '契約の番号' => (string) $contract->id, '案件名' => '案件A', 'エンジニアの氏名' => '山田 花子', '対象月' => '2027-01', '状態' => '提出済み', '合計（分）' => '9600', '提出日時' => '2027-02-01 09:00:00', '現場指定のファイル' => '1月の報告.pdf'],
    ])->and(ExportFiles::rows($owner, 'work-report-events'))->toBe([
        ['稼働報告の番号' => (string) $report->id, '操作' => '提出', '日時' => '2027-02-01 09:00:00', '行った人' => '山田 花子', '合計（分）' => '9600', '現場指定のファイル' => '1月の報告.pdf', 'コメント' => ''],
    ]);
});

test('[U1] デモの間も9個を取り出せ、件数が画面と合い、番号でクライアントから稼働報告の履歴までつながる', function () {
    Storage::fake(WorkReportFile::DISK);
    $owner = DemoData::start();
    $page = actingAs($owner)->get(EXPORTS)->assertOk();

    $numbers = [];
    foreach (ExportCatalog::all() as $sheet) {
        $response = ExportFiles::request($owner, $sheet->type)->assertOk();
        $rows = ExportFiles::parse($response->streamedContent());
        $page->assertSeeInOrder(["<p>{$sheet->label}</p>", '<p>'.number_format(count($rows)).'件</p>', "/owner/exports/{$sheet->type}\""], false);
        expect(rawurldecode((string) $response->headers->get('Content-Disposition')))->toContain("Tulpa_デモ_{$sheet->label}_2027-02-12.csv")
            ->and($rows)->not->toBe([]);
        foreach ($rows[0] as $heading => $value) {
            if (str_ends_with($heading, 'の番号')) {
                $numbers[$sheet->type][$heading] = array_values(array_unique(array_column($rows, $heading)));
            }
        }
    }

    // 商流は、書いてある案件だけに出て、ほかは空の欄
    $flows = ExportFiles::column($owner, 'projects', '商流');
    expect($flows)->toContain('（見本）株式会社あさぎり情報 → （見本）みちしお開発株式会社 → 自社')->toContain('')
        ->and(array_filter($flows))->toHaveCount(7);

    // 指す側の番号が、どれも指される側の CSV にある
    foreach ([
        ['client-contacts', 'クライアントの番号', 'clients'], ['projects', 'クライアントの番号', 'clients'], ['contracts', '案件の番号', 'projects'],
        ['contracts', 'エンジニアの番号', 'engineers'], ['contracts', 'クライアントの番号', 'clients'], ['work-records', '契約の番号', 'contracts'],
        ['work-reports', '契約の番号', 'contracts'], ['work-report-events', '稼働報告の番号', 'work-reports'],
    ] as [$from, $heading, $to]) {
        expect($numbers[$from][$heading])->not->toBe([])->and(array_diff($numbers[$from][$heading], $numbers[$to][$heading]))->toBe([], "{$from} の {$heading}");
    }
});

test('[U1] 応答は、保存させる CSV で、残させず、圧縮させず、大きさが本文と合う', function () {
    ['owner' => $owner] = ExportFiles::example();
    $response = ExportFiles::request($owner, 'contracts')->assertOk();
    $disposition = (string) $response->headers->get('Content-Disposition');

    expect($response->headers->get('Content-Type'))->toBe('text/csv; charset=UTF-8')
        ->and($disposition)->toStartWith('attachment;')->toContain('filename=tulpa_contracts_2027-02-12.csv')
        ->and(rawurldecode($disposition))->toContain('Tulpa_契約_2027-02-12.csv')
        ->and($response->headers->getCacheControlDirective('no-store'))->toBeTrue()
        ->and($response->headers->getCacheControlDirective('private'))->toBeTrue()
        ->and($response->headers->getCacheControlDirective('no-transform'))->toBeTrue()
        ->and($response->headers->get('Content-Length'))->toBe((string) strlen($response->streamedContent()));
});

test('[U1] BOM と CRLF で書き、読みにくい文字も、読み直すと元の値と同じになる', function () {
    ['owner' => $owner] = ExportFiles::example();
    $values = ['name' => '髙橋 﨑', 'address' => '末尾が\\', 'notes' => "1行目\n2行目,カンマ \"引用符\" \\\"円記号と引用符\\\" 😀\r\n末尾の\\"];
    Client::query()->update($values);

    $bytes = ExportFiles::bytes($owner, 'clients');
    $row = ExportFiles::parse($bytes)[0];

    expect($bytes)->toStartWith(ExportFiles::BOM."クライアントの番号,クライアント名,住所,社内用メモ\r\n")->toEndWith("\"\r\n")
        ->and([$row['クライアント名'], $row['住所'], $row['社内用メモ']])->toBe(array_values($values));
});

test('[U1] 式になりうる値の頭に \' が付く', function (string $value) {
    ['owner' => $owner, 'engineer' => $engineer, 'report' => $report] = ExportFiles::example();
    Client::query()->update(['name' => $value]);
    Project::query()->update(['commercial_flow' => $value]);
    $engineer->skillSheet()->update(['skills' => $value]);
    WorkReportFile::query()->update(['name' => $value]);
    WorkReportEvent::factory()->for($report)->create(['type' => WorkReportEventType::Returned, 'acted_by_user_id' => $owner->id, 'comment' => $value]);

    expect(ExportFiles::column($owner, 'clients', 'クライアント名'))->toBe(["'{$value}"])
        ->and(ExportFiles::column($owner, 'contracts', 'クライアント名'))->toBe(["'{$value}"])
        ->and(ExportFiles::column($owner, 'projects', '商流'))->toBe(["'{$value}"])
        ->and(ExportFiles::column($owner, 'engineers', 'スキル'))->toBe(["'{$value}"])
        ->and(ExportFiles::column($owner, 'work-report-events', 'コメント'))->toBe(['', "'{$value}"])
        ->and(ExportFiles::column($owner, 'work-report-events', '現場指定のファイル'))->toBe(["'{$value}", ''])
        ->and(ExportFiles::column($owner, 'work-reports', '現場指定のファイル'))->toBe(["'{$value}"]);
})->with([
    '=' => '=1+1', '+' => '+81', '-' => '-1', '@' => '@SUM(A1)', '全角の＝' => '＝1+1', '全角の＋' => '＋81', '全角の－' => '－1', '全角の＠' => '＠SUM(A1)',
    '空白の後' => ' =1+1', '全角の空白の後' => '　=1+1', 'タブ' => "\t見本", '改行' => "\n見本", '復帰' => "\r見本", '見えない文字の後' => "\u{200B}=1+1",
]);

test('[U1] メールアドレスも守り、式にならない値と、数・日付・状態の列には付かない', function () {
    ['owner' => $owner, 'engineer' => $engineer] = ExportFiles::example();
    Client::query()->update(['name' => '見本=1', 'address' => "'見本", 'notes' => '1-2']);
    ClientContact::query()->update(['email' => '+hanako@example.com']);
    User::query()->whereKey($engineer->user_id)->update(['email' => '-hanako@example.com']);

    expect(ExportFiles::column($owner, 'client-contacts', 'メールアドレス'))->toBe(["'+hanako@example.com"])
        ->and(ExportFiles::column($owner, 'engineers', 'メールアドレス'))->toBe(["'-hanako@example.com"])
        ->and(ExportFiles::column($owner, 'users', 'メールアドレス'))->toBe(['takahashi@example.com', "'-hanako@example.com"])
        ->and(array_slice(array_values(ExportFiles::rows($owner, 'clients')[0]), 1))->toBe(['見本=1', "'見本", '1-2'])
        ->and(array_slice(array_values(ExportFiles::rows($owner, 'contracts')[0]), 7))->toBe(['エージェント-エンジニア間の契約条件', '2027-01-01', '2027-04-30', '700000', '140', '180', '30']);
});

test('[U1] オーナーのほかは、画面も CSV も 403 で、ログに残らない。エージェントの画面に入口は出ない', function (string $role) {
    ExportFiles::example();
    $user = match ($role) {
        'エージェント' => User::factory()->agent()->createOne(),
        'エンジニア' => User::query()->where('name', '山田 花子')->sole(),
        default => User::factory()->clientContact()->createOne(),
    };
    $logs = exportLogs();
    actingAs($user);

    get(EXPORTS)->assertForbidden();
    foreach ([...ExportFiles::types(), 'unknown'] as $type) {
        post(EXPORTS."/{$type}")->assertForbidden();
    }
    if ($role === 'エージェント') {
        get('/agent')->assertOk()->assertDontSee('書き出し')->assertDontSee(EXPORTS);
        get('/owner/agents')->assertForbidden();
    }

    expect($logs)->toHaveCount(0)->and(Gate::forUser($user)->allows('exportData', User::class))->toBeFalse();
})->with(['エージェント', 'エンジニア', 'クライアント担当者']);

test('[U1] 未ログインは /login へ送り、知らない種類は 404、GET は 405、CSRF の値が無ければ 419 で、どれもログに残らない', function () {
    ['owner' => $owner] = ExportFiles::example();
    $logs = exportLogs();
    get(EXPORTS)->assertRedirect('/login');
    post(EXPORTS.'/contracts')->assertRedirect('/login');

    ExportFiles::request($owner, 'invitations')->assertNotFound();
    ExportFiles::request($owner, 'engineer-leads')->assertNotFound();
    get(EXPORTS.'/contracts')->assertStatus(405);
    // CSRF の検査は、テストの環境では働かない
    ProductionBoot::run(fn () => post(EXPORTS.'/contracts'))->assertStatus(419);

    expect($logs)->toHaveCount(0);
});

test('[U1] エージェントの一覧に入口があり、画面に、入るもの・入らないもの・取り出した後の扱いが出る', function () {
    ['owner' => $owner] = ExportFiles::example();
    actingAs($owner)->get('/owner/agents')->assertOk()->assertSee('href="'.route('owner.exports.index').'"', false)->assertSee('データの書き出し');

    $page = get(EXPORTS)->assertOk();
    foreach ([
        '氏名やメールアドレスなどの個人情報と、契約の単価が入ります', '見込みエンジニアと面談の情報は入りません', '取り出した後は Tulpa の外にあるので、自分で守り、要らなくなったら消してください',
        'バックアップの代わりにはなりません', '頭に「\'」が付くことがあります',
    ] as $text) {
        $page->assertSeeText($text, false);
    }
    foreach (ExportCatalog::all() as $sheet) {
        $page->assertSee("書き出す（{$sheet->label}）");
    }
    // 送っている間にボタンを押せなくする部品は、保存では画面が移らず、押せないまま残る
    $page->assertDontSee('x-data', false);
});

test('[U1] 見込みと面談の情報は、正式登録した人の分も出ず、本人のスキルシートは出る', function () {
    ['owner' => $owner, 'engineer' => $engineer] = ExportFiles::example();
    $mark = '見込みの目印';
    DemoData::insertAlone('engineer_leads', [
        'id' => 987654, 'name' => $mark, 'email' => 'lead-mark@example.com', 'residence' => $mark, 'profile_text' => $mark, 'skills' => $mark, 'desired_work_style' => $mark,
        'consent_text' => $mark, 'interview_candidates' => $mark,
    ]);
    Engineer::query()->whereKey($engineer->id)->update(['engineer_lead_id' => 987654]);
    DemoData::insertAlone('engineer_leads', ['id' => 987655, 'name' => '登録前 一子', 'email' => 'lead-mark-2@example.com', 'profile_text' => $mark]);
    DemoData::insertAlone('interview_notes', ['engineer_lead_id' => 987654, 'content' => $mark]);
    DemoData::insertAlone('interview_supplements', ['engineer_lead_id' => 987654, 'content' => $mark]);
    DemoData::insertAlone('engineer_lead_files', ['engineer_lead_id' => 987654, 'name' => "{$mark}.pdf"]);

    $contents = ExportFiles::everything($owner);
    foreach ([$mark, 'lead-mark', '登録前 一子', '987654', '987655', '見込み'] as $hidden) {
        expect($contents)->not->toContain($hidden);
    }
    expect($contents)->toContain('Laravel')->toContain('Claude')->toContain('10年');
});

test('[U1] 秘密の値と、ファイルの置き場所は、どの CSV にも出ない', function () {
    ['owner' => $owner, 'engineer' => $engineer] = ExportFiles::example();
    $mark = 'himitsu-no-mejirushi';
    DB::table('users')->update(['password' => $mark, 'remember_token' => $mark]);
    DemoData::insertAlone('invitations', ['uuid' => "{$mark}-uuid", 'token_hash' => $mark, 'name' => '招待中', 'email' => 'invited@example.com']);
    DemoData::insertAlone('interview_supplement_links', ['token_hash' => $mark]);
    DemoData::insertAlone('password_reset_tokens', ['email' => 'hanako@example.com', 'token' => $mark]);
    DemoData::insertAlone('sessions', ['id' => $mark, 'user_id' => $engineer->user_id, 'payload' => $mark, 'ip_address' => $mark, 'user_agent' => $mark]);
    DemoData::insertAlone('push_subscriptions', ['user_id' => $engineer->user_id, 'endpoint' => $mark, 'endpoint_hash' => $mark, 'p256dh' => $mark, 'auth' => $mark, 'server_key_hash' => $mark, 'device_hash' => $mark]);
    WorkReportFile::query()->update(['path' => WorkReportFile::DIRECTORY."/{$mark}.pdf"]);

    $contents = ExportFiles::everything($owner);
    expect($contents)->toContain('hanako@example.com')
        ->and($contents)->not->toContain($mark)
        ->and($contents)->not->toContain(WorkReportFile::DIRECTORY);
});

test('[U1] 稼働記録の修正履歴と、招待の表にだけ居る人は出ない。登録がまだの担当者は「登録済みか」がいいえで出る', function () {
    ['owner' => $owner, 'contact' => $contact, 'record' => $record] = ExportFiles::example();
    DemoData::insertAlone('work_record_revisions', ['work_record_id' => $record->id, 'previous_start_time' => '07:07:00', 'previous_end_time' => '08:08:00', 'reason' => '押し忘れの目印']);
    DemoData::insertAlone('invitations', ['type' => 'engineer', 'uuid' => (string) Str::uuid(), 'name' => '招待中 エン', 'email' => 'invited-engineer@example.com', 'token_hash' => 'a', 'expires_at' => '2031-03-03 03:03:03']);
    DemoData::insertAlone('invitations', ['type' => 'agent', 'uuid' => (string) Str::uuid(), 'name' => '招待中 エー', 'email' => 'invited-agent@example.com', 'token_hash' => 'b', 'expires_at' => '2031-03-03 03:03:03']);
    DemoData::insertAlone('invitations', ['type' => 'client_contact', 'uuid' => (string) Str::uuid(), 'name' => '見本 太郎', 'email' => 'taro@example.com', 'client_contact_id' => $contact->id, 'token_hash' => 'c', 'expires_at' => '2031-03-03 03:03:03']);
    ClientContact::factory()->deactivated()->for(User::factory()->clientContact())->create(['name' => '登録 済美']);

    $contents = ExportFiles::everything($owner);
    foreach (['07:07', '08:08', '押し忘れの目印', '招待中', 'invited-', '2031-03-03'] as $hidden) {
        expect($contents)->not->toContain($hidden);
    }
    expect(array_map(fn (array $row): array => [$row['氏名'], $row['有効か'], $row['登録済みか']], ExportFiles::rows($owner, 'client-contacts')))
        ->toBe([['見本 太郎', 'はい', 'いいえ'], ['登録 済美', 'いいえ', 'はい']]);
});

test('[U1] 提出の履歴が無い報告の合計も画面と合い、履歴には行が無い。差戻しの間の合計は、ファイルがあるときだけ出る', function () {
    ['owner' => $owner, 'contract' => $contract, 'report' => $withFile] = ExportFiles::example();
    $old = WorkReport::factory()->for($contract)->createOne(['target_month' => '2027-02-01', 'total_minutes' => 9600]);
    $returned = WorkReport::factory()->for($contract)->createOne(['target_month' => '2027-03-01', 'total_minutes' => 60, 'status' => WorkReportStatus::Returned]);
    $confirmed = WorkReport::factory()->for($contract)->createOne(['target_month' => '2027-04-01', 'total_minutes' => 120, 'status' => WorkReportStatus::Confirmed]);
    WorkReport::query()->whereKey($withFile->id)->update(['status' => WorkReportStatus::Returned, 'total_minutes' => 480]);

    expect(array_column(ExportFiles::rows($owner, 'work-reports'), '合計（分）', '稼働報告の番号'))->toBe([
        $withFile->id => '480', $old->id => '9600', $returned->id => '', $confirmed->id => '120',
    ])->and(ExportFiles::column($owner, 'work-report-events', '稼働報告の番号'))->toBe([(string) $withFile->id]);

    get("/agent/contracts/{$contract->id}/work-reports/2027-02")->assertOk()->assertSeeInOrder(['月の合計', '160時間0分']);
    get("/agent/contracts/{$contract->id}/work-reports/2027-01")->assertOk()->assertSeeInOrder(['報告の合計', '8時間0分']);
    get("/agent/contracts/{$contract->id}/work-reports/2027-03")->assertOk()->assertSeeInOrder(['月の合計', '0時間0分']);
});

test('[U1] 0件の種類も見出しだけで取れ、無い値は空の欄で出る', function () {
    $owner = User::factory()->owner()->createOne();
    foreach (array_diff(ExportFiles::types(), ['users']) as $type) {
        [$headings, $lines] = ExportFiles::table(ExportFiles::bytes($owner, $type));
        expect($headings)->not->toBe([])->and($lines)->toBe([]);
    }

    $engineer = User::factory()->engineer()->createOne();
    WorkRecord::factory()->inProgress()->create();
    Client::factory()->createOne(['address' => null, 'notes' => null]);
    Project::query()->update(['commercial_flow' => null]);
    expect(array_slice(array_values(ExportFiles::rows($owner, 'engineers')[0]), 2))->toBe([$engineer->email, '', '', ''])
        ->and(ExportFiles::column($owner, 'work-records', '作業終了'))->toBe([''])
        ->and(ExportFiles::column($owner, 'projects', '商流'))->toBe([''])
        ->and(array_slice(array_values(ExportFiles::rows($owner, 'clients')[1]), 2))->toBe(['', '']);
});

test('[U1] 稼働記録を20倍にしても、使うメモリはほぼ変わらず、1件ごとの問い合わせも出ない', function () {
    ['owner' => $owner, 'contract' => $contract] = ExportFiles::example();
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries++;
    });
    $measure = function () use ($owner, &$queries): array {
        $queries = 0;
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $response = ExportFiles::request($owner, 'work-records')->assertOk();
        $peak = memory_get_peak_usage() - $before;

        return [$peak, $queries, substr_count($response->streamedContent(), "\r\n") - 1];
    };
    ExportFiles::addWorkRecords($contract, 999);
    // 初めの1回は、クラスの読み込みの分が混ざる
    $measure();
    [$small, $smallQueries, $smallRows] = $measure();
    ExportFiles::addWorkRecords($contract, 19_000);
    [$large, $largeQueries, $largeRows] = $measure();

    expect([$smallRows, $largeRows])->toBe([1000, 20_000])
        ->and($large - $small)->toBeLessThanOrEqual(10 * 1024 * 1024)
        // まとめて読む1回ごとに、番号の範囲と中身の2つ
        ->and($largeQueries - $smallQueries)->toBeLessThanOrEqual(20);
});

test('[U1] 取り出すと、番号・種類・件数だけがログに1行残る', function () {
    ['owner' => $owner] = ExportFiles::example();
    $logs = exportLogs();
    $path = exportLogFile('debug');

    foreach (['contracts' => 1, 'users' => 2] as $type => $count) {
        ExportFiles::bytes($owner, $type);
        expect($logs[count($logs) - 1])->toBe(['warning', ['user_id' => $owner->id, 'type' => $type, 'row_count' => $count]]);
    }
    $written = (string) file_get_contents($path);
    unlink($path);

    expect($logs)->toHaveCount(2)->and(substr_count($written, EXPORT_LOG))->toBe(2);
    foreach (['高橋', '山田', 'example.com', '株式会社見本', '700000', '案件A'] as $hidden) {
        expect($written)->not->toContain($hidden);
    }
});

test('[U1] ログに書けなければ 500 になり、CSV は渡らない', function () {
    ['owner' => $owner] = ExportFiles::example();
    // 500 の画面を出すときの error の行は書けて、書き出しの行だけが書けない送り先
    $handler = new class extends AbstractProcessingHandler
    {
        protected function write(LogRecord $record): void
        {
            $record->level !== Level::Warning || throw new UnexpectedValueException('ログのファイルを開けない');
        }
    };
    config(['app.debug' => false, 'logging.default' => 'export_broken', 'logging.channels.export_broken' => ['driver' => 'custom', 'via' => fn (): Logger => new Logger('export_broken', [$handler])]]);

    $response = ExportFiles::request($owner, 'contracts');

    $response->assertStatus(500)->assertDontSee('株式会社見本')->assertHeaderMissing('Content-Disposition');
});

test('[U1] LOG_LEVEL が warning なら行が残り、error なら残らずに渡る', function (string $level, int $lines) {
    ['owner' => $owner] = ExportFiles::example();
    $path = exportLogFile($level);

    $rows = ExportFiles::rows($owner, 'contracts');
    $written = (string) file_get_contents($path);
    unlink($path);

    expect($rows)->toHaveCount(1)->and(substr_count($written, EXPORT_LOG))->toBe($lines);
})->with([['warning', 1], ['error', 0]]);

<?php

use App\Actions\AddWorkRecord;
use App\Actions\CloseWorkRecord;
use App\Actions\CorrectWorkRecord;
use App\Actions\EndWork;
use App\Actions\StartWork;
use App\Actions\SubmitWorkReport;
use App\Actions\WorkRecordRules;
use App\Actions\WorkRecordValues;
use App\Enums\ContractPartyType;
use App\Enums\UserRole;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordOverlapException;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\Models\WorkReportEvent;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\NarrowSelect;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// 同じ契約の同じ日に、時間の重なる区間を作れないこと（ExecPlan 021 U1。work-record-and-report-design.md「3.7」、open-questions.md「2.6」）。
// 前から残る重なりのある月を提出できないこと（同 U2。同「5.4」）。
// 記録を直す画面の再読み込みで、別の画面の修正を上書きしないこと（同 U3。画面を開いてからの通しは WorkRecordJourneyTest）。
// テストの名前の先頭の [U1-n]〜[U3-n] は、ExecPlan の受け入れ条件の [U1]〜[U3] の n 行目。
// 「今」は2027年2月10日（水）10時0分（日本時間）。契約 A と B は、本人の別の案件の agent_engineer で1月1日〜4月30日

uses(RefreshDatabase::class);

beforeEach(fn () => travelTo(CarbonImmutable::parse('2027-02-10 10:00:00', 'Asia/Tokyo')));

function overlapLogin(): Engineer
{
    $engineer = Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne();
    actingAs($engineer->user()->sole());

    return $engineer;
}

function overlapContract(Engineer $engineer, string $title = '案件A'): Contract
{
    return Contract::factory()
        ->for(Project::factory()->for(Client::factory()->state(['name' => $title.'の会社']))->state(['title' => $title]))
        ->for($engineer)
        ->createOne(['contract_party_type' => ContractPartyType::AgentEngineer, 'start_date' => '2027-01-01', 'end_date' => '2027-04-30']);
}

/**
 * 操作を通さずに区間を置く（$end が null なら作業終了の無い区間）
 */
function overlapRecord(Contract $contract, string $date, string $start, ?string $end): WorkRecord
{
    return WorkRecord::factory()->for($contract)->createOne(['work_date' => $date, 'start_time' => $start.':00', 'end_time' => $end === null ? null : $end.':00']);
}

/**
 * 重なりの拒否の文
 *
 * @param  string  $segments  日付と、重なる区間
 * @param  bool  $open  重なる区間に、作業終了の無いものがある
 */
function overlapMessage(string $segments, bool $open = false): string
{
    return "同じ契約の{$segments} の稼働記録と時間が重なります。".($open ? '作業終了の無い記録には、先に作業終了を入れてください。' : '日付と時刻を確かめてください。');
}

/**
 * 本文の枠の中で、XPath に当たる要素の文字（空白の並びは1つにまとめる）
 *
 * @return list<string>
 */
function overlapTexts(string $html, string $xpath): array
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
 * DB の記録と修正履歴の全部の列
 *
 * @return array{string, string}
 */
function overlapRows(): array
{
    return [
        DB::table('work_records')->orderBy('id')->get()->toJson(),
        DB::table('work_record_revisions')->orderBy('id')->get()->toJson(),
    ];
}

/**
 * 画面から送り、$error の文だけが出て何も変わらないこと（$error が null なら、誤りが無く通知が1件出ること）を確かめ、移り先の HTML を返す
 *
 * @param  array<string, string>  $input
 */
function overlapSend(string $method, string $url, array $input, ?string $error): string
{
    $before = overlapRows();
    $html = (string) followingRedirects()->call($method, $url, $input)->assertOk()->getContent();

    expect(overlapTexts($html, '//*[@role="alert"]'))->toBe($error === null ? [] : [$error])
        ->and(overlapTexts($html, '//*[@role="'.Notice::ROLE.'"]'))->toHaveCount($error === null ? 1 : 0);
    $error === null ? expect(overlapRows())->not->toBe($before) : expect(overlapRows())->toBe($before);

    return $html;
}

/**
 * 手動入力。拒否されたら、入れた値が画面に残ることも確かめる
 */
function overlapAdd(Contract $contract, string $date, string $start, string $end, ?string $error = null): string
{
    $html = overlapSend('POST', route('engineer.work-records.store'), ['contract_id' => (string) $contract->id, 'work_date' => $date, 'start_time' => $start, 'end_time' => $end], $error);
    if ($error !== null) {
        expect(overlapTexts($html, '//select/option[@selected]/@value'))->toBe([(string) $contract->id])
            ->and(overlapTexts($html, '//input[@type!="hidden"]/@value'))->toBe([$date, $start, $end]);
    }

    return $html;
}

/**
 * 作業終了だけを入れて閉じる
 */
function overlapClose(WorkRecord $record, string $end, ?string $error = null): void
{
    $html = overlapSend('PUT', route('engineer.work-records.close.update', $record), ['end_time' => $end], $error);
    if ($error !== null) {
        expect(overlapTexts($html, '//input[@name="end_time"]/@value'))->toBe([$end]);
    }
}

/**
 * 直す画面を開き、出ている値に $changes を重ねて送る。拒否されたら、入れた値が画面に残ることも確かめる
 *
 * @param  array<string, string>  $changes
 * @param  bool  $returnsToForm  拒否の移り先が直す画面か（古い画面からの送信は、記録の画面へ移る）
 */
function overlapCorrect(WorkRecord $record, array $changes, ?string $error = null, bool $returnsToForm = true): string
{
    $form = (string) get(route('engineer.work-records.edit', $record))->assertOk()->getContent();
    $input = ['contract_id' => overlapTexts($form, '//select/option[@selected]/@value')[0] ?? '', 'reason' => '入力の誤り'];
    foreach (['opened_values', 'work_date', 'start_time', 'end_time'] as $name) {
        $input[$name] = overlapTexts($form, "//input[@name=\"{$name}\"]/@value")[0] ?? '';
    }
    $input = [...$input, ...$changes];
    $html = overlapSend('PUT', route('engineer.work-records.update', $record), $input, $error);
    if ($error !== null && $returnsToForm) {
        expect(overlapTexts($html, '//select/option[@selected]/@value'))->toBe([$input['contract_id']])
            ->and(overlapTexts($html, '//textarea'))->toBe([$input['reason']]);
        foreach (['work_date', 'start_time', 'end_time'] as $name) {
            expect(overlapTexts($html, "//input[@name=\"{$name}\"]/@value"))->toBe([$input[$name]]);
        }
    }

    return $html;
}

/**
 * 作業開始・作業終了のボタン
 */
function overlapPress(Contract $contract, string $button, ?string $error = null): void
{
    overlapSend('POST', route("engineer.work-records.{$button}.store", $contract), [], $error);
}

/**
 * 契約の区間（日付と開始の順。例: 02-09 09:00-12:00）
 *
 * @return list<string>
 */
function overlapSegments(Contract $contract): array
{
    return array_values($contract->workRecords()->orderBy('work_date')->inStartOrder()->get()
        ->map(fn (WorkRecord $record): string => $record->work_date->format('m-d').' '.substr($record->start_time, 0, 5).'-'.substr((string) $record->end_time, 0, 5))
        ->all());
}

test('[U1-1] 端の時刻が同じ区間を前後に足せて合計が 5時間0分になり、12:00〜13:00 を 13:00〜18:00 に直すと 9時間0分、履歴が1件になる', function () {
    $a = overlapContract(overlapLogin());

    overlapAdd($a, '2027-02-09', '09:00', '12:00');
    overlapAdd($a, '2027-02-09', '12:00', '13:00');
    $html = overlapAdd($a, '2027-02-09', '08:00', '09:00');
    expect(overlapTexts($html, '//dl[2]/div/*'))->toBe(['2月9日（火）', '8:00〜9:00 9:00〜12:00 12:00〜13:00 合計 5時間0分']);

    overlapCorrect($a->workRecords()->where('start_time', '12:00:00')->sole(), ['start_time' => '13:00', 'end_time' => '18:00']);
    expect(overlapTexts((string) get(route('engineer.work-records.index'))->getContent(), '//dl[2]/div/*'))->toBe(['2月9日（火）', '8:00〜9:00 9:00〜12:00 13:00〜18:00 合計 9時間0分'])
        ->and(DB::table('work_record_revisions')->count())->toBe(1);
});

test('[U1-2] 9:00〜12:00 と重なる手動入力は、日付と相手の時刻の入った文で拒否され、入れた値が残り、記録は増えない', function (string $start, string $end) {
    $a = overlapContract(overlapLogin());
    overlapRecord($a, '2027-02-09', '09:00', '12:00');

    overlapAdd($a, '2027-02-09', $start, $end, overlapMessage('2月9日（火） 9:00〜12:00'));
})->with([['11:59', '13:00'], ['08:00', '09:01'], ['10:00', '11:00'], ['08:00', '13:00'], ['09:00', '11:00'], ['10:00', '12:00']]);

test('[U1-2] まったく同じ区間は 015 の文のまま拒否され、いくつもの区間と重なれば、重なる区間だけをすべて示す', function () {
    $a = overlapContract(overlapLogin());
    overlapRecord($a, '2027-02-09', '13:00', '14:00');
    overlapRecord($a, '2027-02-09', '09:00', '12:00');
    overlapRecord($a, '2027-02-09', '15:00', '16:00');

    overlapAdd($a, '2027-02-09', '09:00', '12:00', AddWorkRecord::DUPLICATE);
    overlapAdd($a, '2027-02-09', '11:00', '15:00', overlapMessage('2月9日（火） 9:00〜12:00、13:00〜14:00'));
});

test('[U1-3] 同じ時刻の区間を、別の契約の同じ日と、同じ契約の別の日には足せて、応答にも「稼働」の画面にも重なりに触れる文が出ない', function () {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    $b = overlapContract($engineer, '案件B');
    overlapRecord($a, '2027-02-09', '09:00', '12:00');

    foreach ([overlapAdd($b, '2027-02-09', '09:00', '12:00'), overlapAdd($a, '2027-02-08', '09:00', '12:00'), (string) get(route('engineer.work-records.index'))->assertOk()->getContent()] as $html) {
        expect($html)->not->toContain('重な');
    }
    expect(overlapSegments($a))->toBe(['02-08 09:00-12:00', '02-09 09:00-12:00'])
        ->and(overlapSegments($b))->toBe(['02-09 09:00-12:00']);
});

test('[U1-4] 0 分の区間は、ほかの区間の途中の時刻でも足せて、その時刻をまたぐ区間も足せる', function () {
    $a = overlapContract(overlapLogin());

    overlapAdd($a, '2027-02-09', '10:00', '10:00');
    overlapAdd($a, '2027-02-09', '09:00', '12:00');
    foreach (['09:00', '11:00', '12:00'] as $time) {
        overlapAdd($a, '2027-02-09', $time, $time);
    }
    expect(overlapSegments($a))->toHaveCount(5);
});

test('[U1-4] 誤って足した 13:00〜14:00 を、ほかの区間の途中の 10:00〜10:00 に直せる', function () {
    $a = overlapContract(overlapLogin());
    overlapRecord($a, '2027-02-09', '09:00', '12:00');

    overlapCorrect(overlapRecord($a, '2027-02-09', '13:00', '14:00'), ['start_time' => '10:00', 'end_time' => '10:00']);
    expect(overlapSegments($a))->toBe(['02-09 09:00-12:00', '02-09 10:00-10:00']);
});

test('[U1-5] 作業終了の無い区間より後ろと重なる手動入力は、先に作業終了を入れるよう伝える文で拒否され、前には足せる。閉じれば後ろにも足せる', function () {
    $a = overlapContract(overlapLogin());
    $open = overlapRecord($a, '2027-02-09', '09:00', null);
    $error = overlapMessage('2月9日（火） 9:00〜（作業終了なし）', open: true);

    overlapAdd($a, '2027-02-09', '13:00', '18:00', $error);
    overlapAdd($a, '2027-02-09', '09:00', '10:00', $error);
    overlapAdd($a, '2027-02-09', '08:00', '09:00');
    overlapClose($open, '12:00');
    overlapAdd($a, '2027-02-09', '13:00', '18:00');
    expect(overlapSegments($a))->toBe(['02-09 08:00-09:00', '02-09 09:00-12:00', '02-09 13:00-18:00']);
});

test('[U1-5] 作業終了の無い区間が 23:59 からでも、その後ろと重なる区間は無く、23:59 で閉じられる', function () {
    $a = overlapContract(overlapLogin());
    $open = overlapRecord($a, '2027-02-09', '23:59', null);

    overlapAdd($a, '2027-02-09', '23:00', '23:59');
    overlapClose($open, '23:59');
    expect(overlapSegments($a))->toBe(['02-09 23:00-23:59', '02-09 23:59-23:59']);
});

test('[U1-6] 今日の作業中の区間があるとき、その後ろの区間は同じ契約に足せず、別の契約には足せる。前の区間は同じ契約にも足せる', function () {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    $b = overlapContract($engineer, '案件B');
    overlapRecord($a, '2027-02-10', '09:00', null);

    overlapAdd($a, '2027-02-10', '09:30', '09:45', overlapMessage('2月10日（水） 9:00〜作業中', open: true));
    expect(overlapAdd($b, '2027-02-10', '09:30', '09:45'))->not->toContain('重な');
    overlapAdd($a, '2027-02-10', '08:00', '09:00');
});

test('[U1-7] 編集は、時刻だけ・日付だけ・契約だけのどれを変えても、変えた後の契約と日の区間と重なれば拒否され、記録も履歴も変わらない', function (string $changed) {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    $b = overlapContract($engineer, '案件B');
    overlapRecord($a, '2027-02-09', '09:00', '12:00');
    [$record, $changes] = match ($changed) {
        '時刻' => [overlapRecord($a, '2027-02-09', '13:00', '14:00'), ['start_time' => '11:30']],
        '日付' => [overlapRecord($a, '2027-02-08', '11:00', '14:00'), ['work_date' => '2027-02-09']],
        default => [overlapRecord($b, '2027-02-09', '11:00', '14:00'), ['contract_id' => (string) $a->id]],
    };

    overlapCorrect($record, $changes, overlapMessage('2月9日（火） 9:00〜12:00'));
})->with(['時刻', '日付', '契約']);

test('[U1-7] 編集は、直す区間の変える前の時刻と、変える前の契約と日の区間とは比べない', function () {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    $b = overlapContract($engineer, '案件B');
    $record = overlapRecord($a, '2027-02-09', '09:00', '12:00');

    overlapCorrect($record, ['start_time' => '10:00', 'end_time' => '13:00']);
    expect(overlapSegments($a))->toBe(['02-09 10:00-13:00']);

    overlapRecord($a, '2027-02-09', '13:00', '15:00');
    overlapCorrect($record, ['contract_id' => (string) $b->id, 'end_time' => '14:00']);
    expect(overlapSegments($b))->toBe(['02-09 10:00-14:00']);
});

test('[U1-8] 前から重なっている作業終了の無い区間は、後ろの区間と重なる作業終了なら拒否され、後ろの区間の作業開始までなら閉じられる', function () {
    $a = overlapContract(overlapLogin());
    $open = overlapRecord($a, '2027-02-09', '09:00', null);
    overlapRecord($a, '2027-02-09', '10:00', '12:00');

    overlapClose($open, '11:00', overlapMessage('2月9日（火） 10:00〜12:00'));
    overlapClose($open, '10:00');
    expect(overlapSegments($a))->toBe(['02-09 09:00-10:00', '02-09 10:00-12:00']);
});

test('[U1-9] 作業終了のボタンは、前から残る区間と重なっても閉じる。同じデータで、画面から作業終了を入れる操作は拒否される', function () {
    $a = overlapContract(overlapLogin());
    $open = overlapRecord($a, '2027-02-10', '09:00', null);
    overlapRecord($a, '2027-02-10', '09:30', '09:45');

    overlapClose($open, '10:00', overlapMessage('2月10日（水） 9:30〜9:45'));
    overlapPress($a, 'end');
    expect(overlapSegments($a))->toBe(['02-10 09:00-10:00', '02-10 09:30-09:45']);
});

test('[U1-10] 前の日の作業終了の無い区間は、今日の手動入力も作業開始も止めない', function () {
    $a = overlapContract(overlapLogin());
    overlapRecord($a, '2027-02-09', '08:00', null);

    overlapAdd($a, '2027-02-10', '09:00', '09:30');
    overlapPress($a, 'start');
    expect(overlapSegments($a))->toBe(['02-09 08:00-', '02-10 09:00-09:30', '02-10 10:00-']);
});

test('[U1-11] 前から重なっている3つの区間は、どの2つから直し始めても、画面の操作だけで重なりの無い状態に直せる', function (int $first, int $second) {
    $a = overlapContract(overlapLogin());
    $records = [overlapRecord($a, '2027-02-09', '09:00', '12:00'), overlapRecord($a, '2027-02-09', '10:00', '13:00'), overlapRecord($a, '2027-02-09', '11:00', '14:00')];

    // 重なったままの時刻へは直せないが、0 分へはいつでも直せて、そこから空いた時刻へ直せる
    foreach ([$first, $second] as $index) {
        overlapCorrect($records[$index], ['end_time' => substr($records[$index]->start_time, 0, 5)]);
    }
    overlapCorrect($records[$first], ['start_time' => '14:00', 'end_time' => '15:00']);
    overlapCorrect($records[$second], ['start_time' => '15:00', 'end_time' => '16:00']);

    $kept = 3 - $first - $second;
    expect(overlapSegments($a))->toBe([['02-09 09:00-12:00', '02-09 10:00-13:00', '02-09 11:00-14:00'][$kept], '02-09 14:00-15:00', '02-09 15:00-16:00']);
})->with([[0, 1], [1, 0], [0, 2], [2, 0], [1, 2], [2, 1]]);

test('[U1-12] 今より後に終わる今日の区間があると作業開始は拒否され、今ちょうどに終わる区間なら作業開始できる', function () {
    $a = overlapContract(overlapLogin());
    $record = overlapRecord($a, '2027-02-10', '09:00', '10:01');

    // ボタンに入力欄は無いので、入れた値でなく記録を確かめるよう伝える
    overlapPress($a, 'start', '同じ契約の2月10日（水） 9:00〜10:01 の稼働記録と時間が重なります。「稼働」の画面で、その記録の時刻を確かめてください。');
    $record->forceFill(['end_time' => '10:00:00'])->save();
    overlapPress($a, 'start');
    expect(overlapSegments($a))->toBe(['02-10 09:00-10:00', '02-10 10:00-']);
});

/**
 * 記録を書き換える操作を、$record を直す・閉じる区間として呼ぶ関数。作業開始は今日の 10:00 から、手動入力と編集は今日の 9:00〜10:00、
 * 閉じる操作は $record の作業開始から 10:00 まで
 */
function overlapOperation(string $operation, Engineer $engineer, Contract $contract, WorkRecord $record): Closure
{
    $now = CarbonImmutable::now();
    $day = CarbonImmutable::today();
    $openedKey = $operation === '編集' ? CorrectWorkRecord::openedKey($record) : '';

    return match ($operation) {
        '作業開始' => fn () => app(StartWork::class)->handle($engineer, $contract, $now),
        '手動入力' => fn () => app(AddWorkRecord::class)->handle($engineer, $contract->id, $day, '09:00:00', '10:00:00', $now),
        '閉じる' => fn () => app(CloseWorkRecord::class)->handle($engineer, $record, '10:00:00', $now),
        '編集' => fn () => app(CorrectWorkRecord::class)->handle($engineer, $record, $openedKey, new WorkRecordValues($contract->id, $day, '09:00:00', '10:00:00'), '入力の誤り', $now),
        '作業終了' => fn () => app(EndWork::class)->handle($engineer, $contract, $now),
        default => throw new LogicException("知らない操作: {$operation}"),
    };
}

/**
 * overlapOperation に渡す区間。閉じる・作業終了には今日の 8:30 からの作業中の区間、ほかには今日の 7:00〜8:00
 */
function overlapTarget(string $operation, Contract $contract): WorkRecord
{
    return in_array($operation, ['閉じる', '作業終了'], true) ? overlapRecord($contract, '2027-02-10', '08:30', null) : overlapRecord($contract, '2027-02-10', '07:00', '08:00');
}

test('[U1-13] 作業開始・手動入力・閉じる・編集は、エンジニアの行のロックを待つ間に保存された区間との重なりも拒否し、記録も履歴も変わらない', function (string $operation) {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    $run = overlapOperation($operation, $engineer, $a, overlapTarget($operation, $a));
    // 別の画面の操作が、ロックを待つ間に済んだとみなす（ロックの問い合わせの直後に区間を置く。置いた区間は、拒否で操作と一緒に戻る）
    $placed = false;
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$placed, &$writes, $a): void {
        if (! $placed && str_contains($query->sql, 'for update')) {
            $placed = true;
            overlapRecord($a, '2027-02-10', '09:15', '10:30');
        } elseif (! str_starts_with($query->sql, 'select')) {
            $writes[] = $query->sql;
        }
    });
    $before = overlapRows();

    $overlapping = [];
    try {
        $run();
    } catch (WorkRecordOverlapException $exception) {
        $overlapping = $exception->records->map(fn (WorkRecord $record): array => [$record->start_time, $record->end_time])->all();
    }

    expect($overlapping)->toBe([['09:15:00', '10:30:00']])
        // 書いたのは、置いた区間の1件だけ
        ->and($writes)->toHaveCount(1)
        ->and(overlapRows())->toBe($before);
})->with(['作業開始', '手動入力', '閉じる', '編集']);

test('[U1-13] 5つの操作は、エンジニアの行のロックを、稼働記録の読み取りより先に出す', function (string $operation) {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    $run = overlapOperation($operation, $engineer, $a, overlapTarget($operation, $a));
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $run();

    $locks = array_keys(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'for update')));
    $reads = array_keys(array_filter($queries, fn (string $sql): bool => str_starts_with($sql, 'select') && str_contains($sql, 'from `work_records`')));
    expect($locks)->toHaveCount(1)
        ->and($queries[$locks[0] ?? -1] ?? '')->toContain('from `engineers`')
        ->and($reads)->not->toBe([])
        ->and($reads[0] ?? -1)->toBeGreaterThan($locks[0] ?? PHP_INT_MAX);
})->with(['作業開始', '手動入力', '閉じる', '編集', '作業終了']);

test('[U1-14] 重なる入力でも、固まった月・期間外・他人の契約なら、これまでと同じ文で拒否される', function () {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    overlapRecord($a, '2027-02-09', '09:00', '12:00');
    $record = overlapRecord($a, '2027-02-09', '13:00', '14:00');
    $others = overlapContract(Engineer::factory()->createOne(), '他人の案件');
    overlapRecord($others, '2027-02-09', '09:00', '12:00');
    overlapRecord($a, '2026-12-31', '09:00', '12:00');

    overlapSend('POST', route('engineer.work-records.store'), ['contract_id' => (string) $others->id, 'work_date' => '2027-02-09', 'start_time' => '10:00', 'end_time' => '11:00'], WorkRecordRules::NOT_OWN);
    overlapAdd($a, '2026-12-31', '10:00', '11:00', AddWorkRecord::OUT_OF_PERIOD);
    overlapCorrect($record, ['work_date' => '2026-12-31', 'start_time' => '10:00'], AddWorkRecord::OUT_OF_PERIOD);

    $run = overlapOperation('編集', $engineer, $a, $record);
    $report = WorkReport::factory()->for($a)->createOne(['target_month' => '2027-02-01', 'status' => WorkReportStatus::Submitted]);
    $reason = WorkRecordRules::fixedReason($report);
    overlapAdd($a, '2027-02-09', '10:00', '11:00', $reason);
    expect($run)->toThrow(WorkRecordRuleViolationException::class, $reason);
});

test('[U1-14] 作業開始と作業終了だけを入れる操作も、固まった月と重なりが同時に当たれば、固まった月の文で拒否される', function (WorkReportStatus $status) {
    $a = overlapContract(overlapLogin());
    overlapRecord($a, '2027-02-10', '09:00', '10:01');
    $open = overlapRecord($a, '2027-02-09', '09:00', null);
    overlapRecord($a, '2027-02-09', '10:00', '12:00');
    $reason = WorkRecordRules::fixedReason(WorkReport::factory()->for($a)->createOne(['target_month' => '2027-02-01', 'status' => $status]));

    overlapPress($a, 'start', $reason);
    // 固まった月の画面には入力欄が無いので、入れた値が残るかは見ない（overlapClose を使わない）
    overlapSend('PUT', route('engineer.work-records.close.update', $open), ['end_time' => '11:00'], $reason);
})->with([WorkReportStatus::Submitted, WorkReportStatus::Confirmed]);

function overlapReportUrl(Contract $contract, string $month = '2027-01'): string
{
    return route('engineer.contracts.work-reports.show', [$contract, $month]);
}

/**
 * 報告の画面の HTML。どの画面でも、催促・警告の語（016 のテストと同じ）が出ないことを一緒に確かめる
 */
function overlapReportHtml(Contract $contract, string $month = '2027-01'): string
{
    $html = (string) get(overlapReportUrl($contract, $month))->assertOk()->getContent();
    foreach (['遅刻', '早退', '残業', '未記録', '未入力', '押し忘れ'] as $word) {
        expect($html)->not->toContain($word);
    }

    return $html;
}

/**
 * 報告の画面に提出のボタンが無く、理由と、$records の日付・時刻・直す画面へのリンクだけが出ることを確かめる
 *
 * @param  array<string, WorkRecord>  $records  画面の表記 => 記録（出る順）
 */
function expectOverlapReportBlocked(Contract $contract, string $month, array $records): void
{
    $html = overlapReportHtml($contract, $month);

    expect(overlapTexts($html, '//form'))->toBe([])
        ->and(overlapTexts($html, '//p[.="'.SubmitWorkReport::OVERLAPPING.'"]'))->toHaveCount(1)
        ->and(overlapTexts($html, '//p[a[.="記録を直す"]]'))->toBe(array_map(fn (string $label): string => $label.' 記録を直す', array_keys($records)))
        ->and(overlapTexts($html, '//a[.="記録を直す"]/@href'))->toBe(array_values(array_map(fn (WorkRecord $record): string => route('engineer.work-records.edit', $record), $records)));
}

/**
 * 報告の画面を開いて提出し、合計の分が $minutes の提出済みの報告になることを確かめる
 */
function expectOverlapReportSubmitted(Contract $contract, string $month, int $minutes): void
{
    $html = overlapReportHtml($contract, $month);
    expect(overlapTexts($html, '//form//button'))->toBe(['提出する'])
        ->and($html)->not->toContain('重な');

    $submitted = (string) followingRedirects()->post(overlapReportUrl($contract, $month), ['opened_records' => overlapTexts($html, '//form//input[@name="opened_records"]/@value')[0] ?? ''])->assertOk()->getContent();
    $report = WorkReport::query()->where('contract_id', $contract->id)->where('target_month', $month.'-01')->sole();
    expect(overlapTexts($submitted, '//*[@role="alert"]'))->toBe([])
        ->and($report->status)->toBe(WorkReportStatus::Submitted)
        ->and($report->total_minutes)->toBe($minutes);
}

/**
 * DB の報告と履歴の全部の列
 *
 * @return array{string, string}
 */
function overlapReportRows(): array
{
    return [
        DB::table('work_reports')->orderBy('id')->get()->toJson(),
        DB::table('work_report_events')->orderBy('id')->get()->toJson(),
    ];
}

test('[U2-1] 重なりの残る月の報告の画面には、提出のボタンの代わりに理由と重なる2件が出て、直すと提出できて合計が 4時間0分になる', function () {
    $a = overlapContract(overlapLogin());
    $first = overlapRecord($a, '2027-01-29', '09:00', '12:00');
    $second = overlapRecord($a, '2027-01-29', '10:00', '13:00');
    // 重ならない記録は示さない
    overlapRecord($a, '2027-01-29', '13:00', '13:00');
    overlapRecord($a, '2027-01-28', '10:00', '10:00');

    expectOverlapReportBlocked($a, '2027-01', ['1月29日（金） 9:00〜12:00' => $first, '1月29日（金） 10:00〜13:00' => $second]);
    overlapCorrect($second, ['start_time' => '12:00']);
    expectOverlapReportSubmitted($a, '2027-01', 240);
});

test('[U2-2] 重なりのある月に提出を直接送ると、初めの提出も差し戻された月の再提出も拒否され、報告も履歴も変わらない', function (bool $returned) {
    $a = overlapContract(overlapLogin());
    $records = ['1月29日（金） 9:00〜12:00' => overlapRecord($a, '2027-01-29', '09:00', '12:00'), '1月29日（金） 10:00〜13:00' => overlapRecord($a, '2027-01-29', '10:00', '13:00')];
    if ($returned) {
        WorkReportEvent::factory()->for(WorkReport::factory()->for($a)->createOne(['status' => WorkReportStatus::Returned]))->createOne();
    }
    $before = overlapReportRows();
    $month = CarbonImmutable::parse('2027-01-01');
    // 画面を開いた時点の値は今と同じにする（拒否の理由が「古い画面」にならないように）
    $openedKey = SubmitWorkReport::openedKey(SubmitWorkReport::records($a->id, $month), SubmitWorkReport::report($a->id, $month));

    $html = (string) followingRedirects()->post(overlapReportUrl($a), ['opened_records' => $openedKey])->assertOk()->getContent();
    expect(overlapTexts($html, '//*[@role="alert"]'))->toBe([SubmitWorkReport::OVERLAPPING])
        ->and(overlapReportRows())->toBe($before);
    expectOverlapReportBlocked($a, '2027-01', $records);
})->with(['初めの提出' => [false], '再提出' => [true]]);

test('[U2-3] 作業終了のボタンで残った重なりも提出を止め、9:30〜9:45 を 0 分に直すと合計 1時間0分で提出できる', function () {
    $a = overlapContract(overlapLogin());
    $open = overlapRecord($a, '2027-02-10', '09:00', null);
    $inside = overlapRecord($a, '2027-02-10', '09:30', '09:45');
    overlapPress($a, 'end');

    expectOverlapReportBlocked($a, '2027-02', ['2月10日（水） 9:00〜10:00' => $open, '2月10日（水） 9:30〜9:45' => $inside]);
    overlapCorrect($inside, ['end_time' => '09:30']);
    expectOverlapReportSubmitted($a, '2027-02', 60);
});

test('[U2-4] 作業終了の無い記録と重なりの両方がある月は、作業終了の無い記録の理由だけが出て、閉じると重なりの理由が出る', function () {
    $a = overlapContract(overlapLogin());
    $first = overlapRecord($a, '2027-01-29', '09:00', '12:00');
    $second = overlapRecord($a, '2027-01-29', '10:00', '13:00');
    $open = overlapRecord($a, '2027-01-29', '14:00', null);

    $html = overlapReportHtml($a);
    expect(overlapTexts($html, '//p[.="'.SubmitWorkReport::NOT_ENDED.'"]'))->toHaveCount(1)
        ->and($html)->not->toContain('重な')
        ->and(overlapTexts($html, '//a[.="記録を直す"]'))->toBe([]);

    overlapClose($open, '15:00');
    expectOverlapReportBlocked($a, '2027-01', ['1月29日（金） 9:00〜12:00' => $first, '1月29日（金） 10:00〜13:00' => $second]);
});

test('[U2-4] 端の時刻が同じ区間・0 分の区間・別の契約の区間・別の日の同じ時刻の区間だけなら、これまでどおり提出できる', function () {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    overlapRecord($a, '2027-01-29', '09:00', '12:00');
    overlapRecord($a, '2027-01-29', '12:00', '13:00');
    overlapRecord($a, '2027-01-29', '10:00', '10:00');
    overlapRecord($a, '2027-01-28', '09:00', '12:00');
    overlapRecord(overlapContract($engineer, '案件B'), '2027-01-29', '09:00', '12:00');

    expectOverlapReportSubmitted($a, '2027-01', 420);
});

test('[U2-5] 重なりのある提出済みの報告は確認できて、エンジニア・エージェント・クライアント担当者のどの画面にも、重なりに触れる文が出ない', function (UserRole $confirmedBy) {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    overlapRecord($a, '2027-01-29', '09:00', '12:00');
    overlapRecord($a, '2027-01-29', '10:00', '13:00');
    $report = WorkReport::factory()->for($a)->createOne(['total_minutes' => 360]);
    WorkReportEvent::factory()->for($report)->createOne();
    $agent = User::factory()->createOne(['role' => UserRole::Agent]);
    $contact = User::factory()->clientContact()->createOne();
    ClientContact::factory()->for($a->project()->sole()->client()->sole())->for($contact)->createOne();
    [$agentUrl, $clientUrl] = [route('agent.clients.contracts.work-reports.show', [$a, '2027-01']), route('client.work-reports.show', $report)];
    $assertSilent = function () use ($engineer, $agent, $contact, $a, $agentUrl, $clientUrl): void {
        foreach ([[$engineer->user()->sole(), overlapReportUrl($a)], [$agent, $agentUrl], [$contact, $clientUrl], [$contact, route('client.dashboard')]] as [$user, $url]) {
            actingAs($user);
            expect((string) get($url)->assertOk()->getContent())->not->toContain('重な');
        }
    };

    $assertSilent();
    [$user, $url, $action] = $confirmedBy === UserRole::Agent ? [$agent, $agentUrl, 'agent.clients.work-reports.confirm'] : [$contact, $clientUrl, 'client.work-reports.confirm'];
    actingAs($user);
    $openedKey = overlapTexts((string) get($url)->getContent(), '//form//input[@name="opened_report"]/@value')[0] ?? '';
    $html = (string) followingRedirects()->from($url)->post(route($action, $report), ['opened_report' => $openedKey])->assertOk()->getContent();

    expect(overlapTexts($html, '//*[@role="alert"]'))->toBe([])
        ->and($report->refresh()->status)->toBe(WorkReportStatus::Confirmed)
        ->and($report->total_minutes)->toBe(360);
    $assertSilent();
})->with([UserRole::Agent, UserRole::ClientContact]);

test('[U2-5] エージェントの画面には、差し戻された月と下書きの月でも、重なりに触れる文が出ない', function (?WorkReportStatus $status) {
    $a = overlapContract(Engineer::factory()->for(User::factory()->engineerRoleOnly())->createOne());
    overlapRecord($a, '2027-01-29', '09:00', '12:00');
    overlapRecord($a, '2027-01-29', '10:00', '13:00');
    if ($status !== null) {
        WorkReport::factory()->for($a)->createOne(['status' => $status]);
    }
    actingAs(User::factory()->createOne(['role' => UserRole::Agent]));

    expect((string) get(route('agent.clients.contracts.work-reports.show', [$a, '2027-01']))->assertOk()->getContent())->not->toContain('重な');
})->with(['下書き' => [null], '差戻し' => [WorkReportStatus::Returned]]);

test('[U2-6] 重なりの残る報告の画面は、記録が増えても問い合わせの数が変わらず、全列で読まない。催促・警告の語も出ない', function () {
    $engineer = overlapLogin();
    $a = overlapContract($engineer);
    $counts = [];
    $count = 0;
    DB::listen(function () use (&$count): void {
        $count++;
    });
    foreach ([['2027-01-05'], ['2027-01-06', '2027-01-07', '2027-01-08']] as $dates) {
        foreach ($dates as $date) {
            overlapRecord($a, $date, '09:00', '12:00');
            overlapRecord($a, $date, '10:00', '13:00');
        }
        // 前の要求で読んだ関連を持ち越さないよう、ユーザーを読み直す
        actingAs($engineer->user()->sole());
        $count = 0;
        $html = NarrowSelect::assertNarrow(fn () => overlapReportHtml($a), ['contracts', 'projects', 'clients', 'work_records', 'work_reports']);
        $counts[] = $count;
        expect($html)->toContain(SubmitWorkReport::OVERLAPPING);
    }
    expect($counts[1])->toBe($counts[0]);
});

test('[U3-1] 記録を直す画面は、読み込み直したときにブラウザが直前の値を戻さないようにする。誤りで戻った画面でも同じで、入れた値は残る', function () {
    $a = overlapContract(overlapLogin());
    overlapRecord($a, '2027-02-09', '09:00', '12:00');
    $record = overlapRecord($a, '2027-02-09', '13:00', '14:00');

    // 直前の値だけが戻り、隠し欄が新しくなると、間に入った修正を見せないまま上書きできてしまう（Firefox で起きる）
    expect(overlapTexts((string) get(route('engineer.work-records.edit', $record))->assertOk()->getContent(), '//form/@autocomplete'))->toBe(['off']);
    // 入れた値が残ることは overlapCorrect が確かめる
    $html = overlapCorrect($record, ['start_time' => '11:00', 'reason' => '開始の誤り'], overlapMessage('2月9日（火） 9:00〜12:00'));
    expect(overlapTexts($html, '//form/@autocomplete'))->toBe(['off']);
});

test('[U3-3] 直す画面を2つ開き、片方で直した後にもう片方を読み込み直さずに送ると拒否され、先の修正が残る', function () {
    $a = overlapContract(overlapLogin());
    $record = overlapRecord($a, '2027-02-09', '09:00', '12:00');
    $openedKey = overlapTexts((string) get(route('engineer.work-records.edit', $record))->assertOk()->getContent(), '//input[@name="opened_values"]/@value')[0] ?? '';

    overlapCorrect($record, ['start_time' => '09:30']);
    overlapCorrect($record, ['opened_values' => $openedKey, 'start_time' => '10:00'], CorrectWorkRecord::STALE, returnsToForm: false);
    expect(overlapSegments($a))->toBe(['02-09 09:30-12:00']);
});

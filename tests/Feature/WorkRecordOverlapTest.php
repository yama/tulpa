<?php

use App\Actions\AddWorkRecord;
use App\Actions\CloseWorkRecord;
use App\Actions\CorrectWorkRecord;
use App\Actions\EndWork;
use App\Actions\StartWork;
use App\Actions\WorkRecordRules;
use App\Actions\WorkRecordValues;
use App\Enums\ContractPartyType;
use App\Enums\WorkReportStatus;
use App\Exceptions\WorkRecordRuleViolationException;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkRecord;
use App\Models\WorkReport;
use App\View\Notice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\followingRedirects;
use function Pest\Laravel\get;
use function Pest\Laravel\travelTo;

// 同じ契約の同じ日に、時間の重なる区間を作れないこと（ExecPlan 021 U1。work-record-and-report-design.md「3.7」、open-questions.md「2.6」）。
// テストの名前の先頭の [U1-n] は、ExecPlan の受け入れ条件の [U1] の n 行目。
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
 */
function overlapCorrect(WorkRecord $record, array $changes, ?string $error = null): string
{
    $form = (string) get(route('engineer.work-records.edit', $record))->assertOk()->getContent();
    $input = ['contract_id' => overlapTexts($form, '//select/option[@selected]/@value')[0] ?? '', 'reason' => '入力の誤り'];
    foreach (['opened_values', 'work_date', 'start_time', 'end_time'] as $name) {
        $input[$name] = overlapTexts($form, "//input[@name=\"{$name}\"]/@value")[0] ?? '';
    }
    $input = [...$input, ...$changes];
    $html = overlapSend('PUT', route('engineer.work-records.update', $record), $input, $error);
    if ($error !== null) {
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

    overlapPress($a, 'start', overlapMessage('2月10日（水） 9:00〜10:01'));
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

    expect($run)->toThrow(WorkRecordRuleViolationException::class, overlapMessage('2月10日（水） 9:15〜10:30'))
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

<?php

use App\Actions\OpenedRow;
use App\Enums\ContractPartyType;
use App\Enums\ProjectStatus;
use App\Exceptions\ChangedSinceOpenedException;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Engineer;
use App\Models\Project;
use App\Models\User;
use App\View\OpenedRowField;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\OldInputScreens;
use Tests\Support\OpenedRows;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\put;
use function Pest\Laravel\travelTo;

// 編集の画面を開いた後に、ほかの人が同じ行を変えていたら、上書きせずに断る（App\Actions\OpenedRow）

uses(RefreshDatabase::class);

const EDIT_OVERWRITE_TERMS = ['rate' => '700000', 'settlement_min' => '150', 'settlement_max' => '190', 'payment_terms_days' => '45'];

const EDIT_OVERWRITE_HEADING = '>今の内容</h2>';

beforeEach(function () {
    travelTo(CarbonImmutable::parse('2027-03-10 10:00:00', 'Asia/Tokyo'));
    actingAs(User::factory()->agent()->createOne());
});

/**
 * 画面の URL・行・先の人の保存（送り先と入力）・後の人の入力・戻った画面に出る先の人の値
 *
 * @return array{string, string, Client|Contract|Project, array{string, array<string, string>}, array<string, string>, list<string>}
 */
function editOverwriteCase(string $screen): array
{
    if ($screen === 'client') {
        $client = Client::factory()->createOne();
        $url = "/agent/clients/{$client->id}";

        return ["{$url}/edit", $url, $client, [$url, ['name' => '先の会社', 'address' => '先の住所', 'notes' => "先のメモ\n2行目"]],
            ['name' => '後の会社', 'address' => '後の住所', 'notes' => '後のメモ'], ['先の会社', '先の住所', '先のメモ']];
    }
    if ($screen === 'project') {
        $project = Project::factory()->createOne();
        $url = "/agent/projects/{$project->id}";
        $input = ['description' => '', 'skills' => '', 'rate_min' => '', 'rate_max' => '', 'location' => '', 'utilization_rate' => '', 'commercial_flow' => ''];

        return ["{$url}/edit", $url, $project, [$url, [...$input, 'title' => '先の案件', 'location' => '先の勤務地', 'commercial_flow' => '先の商流', 'status' => ProjectStatus::cases()[0]->value]],
            [...$input, 'title' => '後の案件', 'commercial_flow' => '後の商流', 'status' => ProjectStatus::cases()[1]->value], ['先の案件', '先の勤務地', '先の商流']];
    }

    $contract = Contract::factory()->createOne(['start_date' => '2027-05-01', 'end_date' => '2028-04-30', 'rate' => 500000]);
    $url = "/agent/contracts/{$contract->id}";
    $row = ['project_id' => (string) $contract->project_id, 'engineer_id' => (string) $contract->engineer_id, 'contract_party_type' => 'agent_engineer', 'start_date' => '2027-05-01', 'end_date' => '2028-03-31'];
    $correction = [$url, [...$row, ...EDIT_OVERWRITE_TERMS, 'rate' => '612345']];

    return match ($screen) {
        'correction' => ["{$url}/edit", $url, $contract, $correction, [...$row, ...EDIT_OVERWRITE_TERMS, 'end_date' => '2028-02-29'], ['612,345円', '2028年3月31日']],
        'terms' => ["{$url}/terms", "{$url}/terms", $contract, ["{$url}/early-end", ['end_date' => '2027-11-30']], [...EDIT_OVERWRITE_TERMS, 'start_date' => '2027-08-01', 'end_date' => '2028-04-30'], ['2027年11月30日']],
        default => ["{$url}/early-end", "{$url}/early-end", $contract, $correction, ['end_date' => '2027-10-31'], ['612,345円', '2028年3月31日']],
    };
}

dataset('edit overwrite screens', [
    '契約の登録内容の修正' => ['correction', '契約'],
    '契約の条件の変更' => ['terms', '契約'],
    '契約の途中終了' => ['early-end', '契約'],
    'クライアントの編集' => ['client', 'クライアント'],
    '案件の編集' => ['project', '案件'],
]);

function editOverwriteChanged(string $name): string
{
    return ChangedSinceOpenedException::of($name, wasOpenedKeySent: true)->getMessage();
}

/**
 * 契約・クライアント・案件の全部の行
 */
function editOverwriteRows(): string
{
    return json_encode(array_map(fn (string $table) => DB::table($table)->orderBy('id')->get(), ['contracts', 'clients', 'projects']), JSON_THROW_ON_ERROR);
}

/**
 * 断られて編集の画面へ戻り、どの行も変わらない。戻った画面を返す
 *
 * @param  array<string, mixed>  $input
 * @return TestResponse<Response>
 */
function expectEditRefused(string $screen, string $action, array $input, string $message): TestResponse
{
    $before = editOverwriteRows();
    put($action, $input)->assertRedirect(url($screen));
    expect(editOverwriteRows())->toBe($before);
    $response = get($screen)->assertOk();
    expect(OldInputScreens::read((string) $response->getContent())[1])->toBe([$message]);

    return $response;
}

test('2人が同じ画面を開き、先の人が保存した後に後の人が保存すると、断られて先の値が残り、今の内容と入力が出る。確かめて送り直せば保存できる', function (string $case, string $name) {
    [$screen, $action, $row, [$firstAction, $first], $second, $now] = editOverwriteCase($case);
    $opened = OldInputScreens::shown($screen)[0][OpenedRowField::NAME];
    expect($opened)->toBe(OpenedRows::key($row))
        ->and(OldInputScreens::shown($screen)[1])->toBe([]);

    put($firstAction, [...$first, OpenedRowField::NAME => $opened])->assertSessionHasNoErrors();
    expect(OpenedRows::key($row))->not->toBe($opened);

    actingAs(User::factory()->agent()->createOne());
    $response = expectEditRefused($screen, $action, [...$second, OpenedRowField::NAME => $opened], editOverwriteChanged($name));
    // 条件の変更と途中終了の画面は、今の契約をいつも出しているので、見出しを足さない
    in_array($case, ['terms', 'early-end'], true) ? $response->assertDontSee(EDIT_OVERWRITE_HEADING, false) : $response->assertSee(EDIT_OVERWRITE_HEADING, false);
    foreach ($now as $value) {
        $response->assertSeeText($value);
    }
    [$fields] = OldInputScreens::read((string) $response->getContent());
    expect(array_intersect_key($fields, $second))->toEqual($second)
        ->and($fields[OpenedRowField::NAME])->toBe(OpenedRows::key($row));

    $before = editOverwriteRows();
    put($action, [...$second, OpenedRowField::NAME => $fields[OpenedRowField::NAME]])->assertSessionHasNoErrors();
    expect(editOverwriteRows())->not->toBe($before);
})->with('edit overwrite screens');

test('開いた後に変わっていなければ、今までどおり保存できる。今の内容の欄は出ない', function (string $case) {
    [$screen, $action, , , $second] = editOverwriteCase($case);
    $html = (string) get($screen)->assertOk()->assertDontSee(EDIT_OVERWRITE_HEADING, false)->getContent();
    $before = editOverwriteRows();

    put($action, [...$second, OpenedRowField::NAME => OldInputScreens::read($html)[0][OpenedRowField::NAME]])->assertSessionHasNoErrors();

    expect(editOverwriteRows())->not->toBe($before);
})->with('edit overwrite screens');

test('内容の同じ別の行の値では保存できない', function (string $case, string $name) {
    [$screen, $action, $row, , $second] = editOverwriteCase($case);
    // 内容の同じ契約は2つ作れない（組み合わせと開始日が一意）ので、行を一度消して、同じ内容の行の値を作ってから戻す
    $foreign = (function () use ($row): string {
        DB::beginTransaction();
        $values = $row->newQuery()->findOrFail($row->id)->getAttributes();
        unset($values['id']);
        $row->newQuery()->whereKey($row->id)->delete();
        $same = $row->newQuery()->findOrFail(DB::table($row->getTable())->insertGetId($values));
        expect(Arr::except($same->getAttributes(), 'id'))->toBe($values)->and($same->id)->not->toBe($row->id);
        $key = OpenedRow::key($same);
        DB::rollBack();

        return $key;
    })();

    expectEditRefused($screen, $action, [...$second, OpenedRowField::NAME => $foreign], editOverwriteChanged($name));
})->with('edit overwrite screens');

test('画面を開いた時点の内容が無いか、文字列でない送信も断る', function (string $case, string $name) {
    [$screen, $action, , , $second] = editOverwriteCase($case);
    $missing = ChangedSinceOpenedException::of($name, wasOpenedKeySent: false)->getMessage();

    foreach ([[], [OpenedRowField::NAME => ''], [OpenedRowField::NAME => ['x']]] as $sent) {
        expectEditRefused($screen, $action, [...$second, ...$sent], $missing);
    }
})->with('edit overwrite screens');

test('入力の誤りで開き直した画面は、最初に開いた時点の値を送る。その間に変わっていれば断る', function (string $case, string $name) {
    [$screen, $action, $row, [$firstAction, $first], $second] = editOverwriteCase($case);
    $opened = OpenedRows::key($row);
    put($firstAction, [...$first, OpenedRowField::NAME => $opened])->assertSessionHasNoErrors();

    $required = array_key_exists('end_date', $second) ? 'end_date' : array_key_first(array_intersect_key($second, ['name' => '', 'title' => '']));
    put($action, [...$second, $required => '', OpenedRowField::NAME => $opened])->assertRedirect(url($screen));
    [$fields, $errors] = OldInputScreens::shown($screen);
    $sent = $fields[OpenedRowField::NAME];

    expect($errors)->toHaveCount(1)
        ->and($sent)->toBe($opened);
    expectEditRefused($screen, $action, [...$second, OpenedRowField::NAME => $sent], editOverwriteChanged($name));
})->with('edit overwrite screens');

test('開いた時点の値を送らずに入力の誤りで開き直した画面は、今の値で埋めず、次の送信も断る。断った後の画面からは保存できる', function (string $case, string $name) {
    [$screen, $action, $row, , $second] = editOverwriteCase($case);
    $required = array_key_exists('end_date', $second) ? 'end_date' : array_key_first(array_intersect_key($second, ['name' => '', 'title' => '']));
    put($action, [...$second, $required => ''])->assertRedirect(url($screen));
    $sent = OldInputScreens::shown($screen)[0][OpenedRowField::NAME];
    expect($sent)->toBe('');

    $response = expectEditRefused($screen, $action, [...$second, OpenedRowField::NAME => $sent], ChangedSinceOpenedException::of($name, wasOpenedKeySent: false)->getMessage());
    expect(OldInputScreens::read((string) $response->getContent())[0][OpenedRowField::NAME])->toBe(OpenedRows::key($row));
})->with('edit overwrite screens');

test('編集の画面の欄は、どれもブラウザの入力の補助を自分で指定しない（読み込み直しで前の値が戻ると、照合をすり抜ける）', function (string $case) {
    [$screen] = editOverwriteCase($case);
    preg_match_all('/autocomplete="([^"]*)"/', (string) get($screen)->assertOk()->getContent(), $found);
    expect(array_values(array_unique($found[1])))->toBe(['off']);
})->with('edit overwrite screens');

test('画面で変えられる列の全部を照らす。どの1つが変わっても、値が変わる', function (string $model, array $notEdited) {
    /** @var class-string<Client|Contract|Project> $model */
    /** @var list<string> $notEdited */
    $row = match ($model) {
        Contract::class => Contract::factory()->createOne(),
        Client::class => Client::factory()->createOne(),
        default => Project::factory()->createOne(),
    };
    $columns = OpenedRow::COLUMNS[$model];
    expect([...$columns, ...$notEdited])->toEqualCanonicalizing(Schema::getColumnListing($row->getTable()));

    $opened = OpenedRows::key($row);
    foreach ($columns as $column) {
        $value = match ($column) {
            'project_id' => Project::factory()->createOne()->id,
            'engineer_id' => Engineer::factory()->createOne()->id,
            'contract_party_type' => ContractPartyType::AgentClient,
            'start_date', 'end_date' => '2027-06-15',
            'status' => collect(ProjectStatus::cases())->first(fn (ProjectStatus $status): bool => $status->value !== DB::table('projects')->where('id', $row->id)->value('status')),
            default => 77,
        };
        $changed = $row->newQuery()->findOrFail($row->id)->forceFill([$column => $value]);
        expect(OpenedRow::key($changed))->not->toBe($opened, $column);
    }
})->with([
    '契約' => [Contract::class, ['id', 'created_at', 'updated_at']],
    'クライアント' => [Client::class, ['id', 'created_at', 'updated_at']],
    '案件' => [Project::class, ['id', 'client_id', 'created_at', 'updated_at']],
]);

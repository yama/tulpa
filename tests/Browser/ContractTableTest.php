<?php

use App\Enums\ContractPartyType;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Project;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\DevelopmentClientSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserMemory;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

use function Pest\Laravel\seed;
use function Pest\Laravel\travelTo;

// 契約の表が、狭い画面で1、2文字ずつの縦長に折れず、表だけを横に送って読めること（<x-table wide>）。
// 時刻は来年に固定する（今より前にすると、ログインのクッキーの期限が過ぎてブラウザが捨てる）

uses(RefreshDatabase::class);

/** 列の見出しが「期間」から始まる表の、日付でないセルの [文字, 行の数]（間の空白で折れる値は無い） */
const CONTRACT_TABLE_CELL_LINES = <<<'JS'
    [...document.querySelectorAll('main table')].filter((table) => table.querySelector('th').textContent.trim() === '期間')
        .flatMap((table) => [...table.querySelectorAll('tbody tr')].flatMap((tr) => [...tr.cells].slice(1, -1)))
        .map((cell) => {
            const range = document.createRange();
            range.selectNodeContents(cell);

            return [cell.textContent.trim(), new Set([...range.getClientRects()].map((rect) => rect.top)).size];
        })
    JS;

test('契約の表は、狭い画面でも案件名・クライアント名・氏名を途中で折らず、画面を横に広げない', function (string $email, string $path, string $columns) {
    travelTo(CarbonImmutable::create(CarbonImmutable::now('Asia/Tokyo')->year + 1, 2, 15, 9, 0, 0, 'Asia/Tokyo'));
    seed([DevelopmentUserSeeder::class, DevelopmentEngineerSeeder::class, DevelopmentClientSeeder::class]);
    $contract = Contract::query()->where('contract_party_type', ContractPartyType::AgentEngineer)->firstOrFail();
    $project = Project::query()->findOrFail($contract->project_id);
    $client = Client::query()->findOrFail($project->client_id);
    $values = ['案件' => $project->title, 'クライアント' => $client->name, 'エンジニア' => User::query()->where('email', DevelopmentEngineerSeeder::ENGINEER_EMAIL)->sole()->name];
    $path = str_replace(['{engineer}', '{client}', '{project}'], [(string) $contract->engineer_id, (string) $client->id, (string) $project->id], $path);

    $names = array_map(fn (string $column): array => [$values[$column], 1], explode('・', $columns));

    BrowserMemory::forget();
    $page = visit('/login')->inLightMode();
    $page->resize(390, 844);
    BrowserActions::enter($page, ['email' => $email, 'password' => DevelopmentUserSeeder::PASSWORD]);
    BrowserActions::press($page, 'ログイン');
    $page->assertPathIsNot('/login');
    $page->navigate($path);
    $page->assertPathIs($path)
        ->assertScript('document.readyState', 'complete')
        ->assertScript('getComputedStyle(document.documentElement).getPropertyValue("--color-base-100").trim() !== ""')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth')
        // 開発用のデータの契約は、どの表にも同じ案件・クライアント・エンジニアで並ぶ
        ->assertScript('(() => { const cells = '.CONTRACT_TABLE_CELL_LINES.'; return cells.length > 0 && cells.length % '.count($names).' === 0 ? cells.slice(0, '.count($names).') : cells; })()', $names)
        ->assertScript(CONTRACT_TABLE_CELL_LINES.'.every(([, lines]) => lines === 1)');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);
})->with([
    'エンジニアの契約の一覧' => [DevelopmentEngineerSeeder::ENGINEER_EMAIL, '/engineer/contracts', '案件・クライアント'],
    'エージェントのエンジニアの詳細' => ['agent@tulpa.test', '/agent/engineers/{engineer}', '案件・クライアント'],
    'エージェントのクライアントの詳細' => ['agent@tulpa.test', '/agent/clients/{client}', '案件・エンジニア'],
    'エージェントの案件の詳細' => ['agent@tulpa.test', '/agent/projects/{project}', 'エンジニア'],
]);

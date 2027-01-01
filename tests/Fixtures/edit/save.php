<?php

// 編集を1回保存する、別のプロセス（EditOverwriteCommitTest が、同時の編集のために動かす）。使い方は Tests\Support\ParallelProcesses。
// 行は「ready」の前に読み込む（画面から受け取った時点の行）。保存したら「saved 」と入れた値、断られたら「refused」を出す

use App\Actions\ChangeContractTerms;
use App\Actions\ContractTerms;
use App\Actions\CorrectContract;
use App\Actions\EndContractEarly;
use App\Actions\UpdateOpenedRow;
use App\Exceptions\ChangedSinceOpenedException;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Carbon;

require __DIR__.'/../../../vendor/autoload.php';

/** @var Application $app */
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{config: array<string, mixed>, now: string, screen: string, id: int, opened: string, value: string} $input */
$input = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
config($input['config']);
Carbon::setTestNow($input['now']);
CarbonImmutable::setTestNow($input['now']);
['screen' => $screen, 'id' => $id, 'opened' => $opened, 'value' => $value] = $input;
$row = match ($screen) {
    'client' => Client::query()->findOrFail($id),
    'project' => Project::query()->findOrFail($id),
    default => Contract::query()->findOrFail($id),
};
$terms = new ContractTerms((int) $value, 140, 180, 30);
echo "ready\n";
fgets(STDIN);

try {
    match (true) {
        $row instanceof Client => $app->make(UpdateOpenedRow::class)->handle($row, $opened, ['name' => $value]),
        $row instanceof Project => $app->make(UpdateOpenedRow::class)->handle($row, $opened, ['title' => $value]),
        $screen === 'terms' => $app->make(ChangeContractTerms::class)->handle($row, $opened, CarbonImmutable::parse('2027-08-01'), $row->end_date, $terms),
        $screen === 'early-end' => $app->make(EndContractEarly::class)->handle($row, $opened, CarbonImmutable::parse($value)),
        default => $app->make(CorrectContract::class)->handle(
            $row, $opened, $row->project()->sole(), $row->engineer()->sole(), $row->contract_party_type, $row->start_date, $row->end_date, $terms,
        ),
    };
    echo "saved {$value}";
} catch (ChangedSinceOpenedException) {
    echo 'refused';
}

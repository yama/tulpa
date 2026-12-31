<?php

// 別の人の要求の代わりに、別のプロセスで、補足を書くリンクから送る・リンクを出す・出し直す・取り消す（InterviewSupplementLinkRaceTest が起動する）。
// 標準入力の JSON（config・action・token・content・lead・stamp）を読み、見込みの行をロックしにいく直前に LOCKING、終わりに DONE と結果を出す

use App\Actions\CancelInterviewSupplementLink;
use App\Actions\IssueInterviewSupplementLink;
use App\Actions\ReissueInterviewSupplementLink;
use App\Exceptions\InterviewSupplementLinkNotIssuableException;
use App\Models\EngineerLead;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../../vendor/autoload.php';

/** @var array{config: array<string, mixed>, action: string, token: string, content: string, lead: int, stamp: string} $input */
$input = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

$app = require __DIR__.'/../../../bootstrap/app.php';
if (! $app instanceof Application) {
    exit(1);
}
$kernel = $app->make(Kernel::class);
$app->instance('request', Request::create('/'));
$kernel->bootstrap();
config($input['config']);
DB::connection()->beforeExecuting(function (string $query): void {
    if (str_contains($query, 'from `engineer_leads`') && str_ends_with($query, 'for update')) {
        fwrite(STDOUT, "LOCKING\n");
    }
});

if ($input['action'] === 'send') {
    $result = (string) $kernel->handle(Request::create('/interview-supplements/'.$input['token'], 'POST', ['content' => $input['content']]))->getStatusCode();
} else {
    try {
        $lead = EngineerLead::query()->findOrFail($input['lead']);
        $result = match ($input['action']) {
            'issue' => $app->make(IssueInterviewSupplementLink::class)->handle($lead)->token,
            'reissue' => $app->make(ReissueInterviewSupplementLink::class)->handle($lead, $input['stamp'])->token,
            'cancel' => $app->make(CancelInterviewSupplementLink::class)->handle($lead) ? 'cancelled' : 'gone',
            default => 'unknown',
        };
    } catch (InterviewSupplementLinkNotIssuableException) {
        $result = 'refused';
    }
}
fwrite(STDOUT, "DONE {$result}\n");

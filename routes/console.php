<?php

use App\Console\Commands\SendInterviewRemindersCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 面談のリマインダー（ExecPlan 038 U2。hosting-and-operations-constraints.md「3.4」）。送ってよい時刻かはコマンドが見る。1回逃しても、次の実行で送る。
// 重なりの防止は、途中で落ちても次が動くよう30分で切る（二重に送らない守りの本体は、DB の記録）。メンテナンス中は動かさない（既定のまま）
Schedule::command(SendInterviewRemindersCommand::class)->everyFifteenMinutes()->withoutOverlapping(30);

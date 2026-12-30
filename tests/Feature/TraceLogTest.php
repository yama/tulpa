<?php

use Illuminate\Support\Facades\Log;
use Tests\Support\TraceLog;

test('同じテストで2回集めても、それぞれの回に書いた普通のログと例外だけが、その回の結果に入る', function () {
    $write = function (string $name): void {
        Log::warning("{$name}の警告");
        report(new RuntimeException("{$name}の例外"));
    };

    [, $first] = TraceLog::capture(fn () => $write('1回目'));
    [, $second] = TraceLog::capture(fn () => $write('2回目'));

    expect($first)->toContain('1回目の警告')->toContain('1回目の例外')
        ->and($first)->not->toContain('2回目')
        ->and($second)->toContain('2回目の警告')->toContain('2回目の例外')
        ->and($second)->not->toContain('1回目');
});

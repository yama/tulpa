<?php

use App\Enums\EngineerLeadMailResult;
use App\Enums\InterviewReminderMode;
use App\Services\InterviewReminderRules;
use App\View\EngineerLeadDisplay;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\RepositoryFiles;

// 導入ガイドの「面談のリマインダー」が、実物と合い、要ることを落としていないこと（ExecPlan 038 U5）。PushGuideTest と同じ形

uses(RefreshDatabase::class);

function reminderGuide(): string
{
    return explode("\n## ", explode("\n## 面談のリマインダー\n", RepositoryFiles::contents('docs/setup/installation.md'))[1] ?? '')[0];
}

test('[038 U5-1] 導入する人に要ることが、すべて書いてある', function (string $heading, array $texts) {
    /** @var list<string> $texts */
    $section = explode("\n### ", explode("\n### {$heading}\n", reminderGuide())[1] ?? '')[0];

    foreach ($texts as $text) {
        expect($section)->toContain($text);
    }
})->with([
    'Cron の1行と、動かす人' => ['自動で送る', ["\n* * * * * cd /path/to/tulpa && /usr/bin/php artisan schedule:run ", 'Web サーバーの PHP と同じユーザー']],
    '確かめ方' => ['動いているかの確かめ方', ['php artisan schedule:list', 'storage/logs/schedule.log', 'No scheduled commands are ready to run.', '/dev/null']],
    '直接の登録' => ['1分ごとに登録できないとき', ["\n*/15 * * * * cd /path/to/tulpa && /usr/bin/php artisan tulpa:send-interview-reminders ", '日本時間']],
    'Cron なし' => ['Cron を使わないとき', ['毎日ダッシュボードを開く', '「今日の面談」', '「リマインダーを送る」']],
    '宛先' => ['誰に、いつ届くか', ['共有アドレス（`ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS`）', '当日の'.InterviewReminderRules::AUTOMATIC_FROM_HOUR.'時から']],
    'メンテナンスと復元' => ['メンテナンス中と、更新・復元のとき', ['`schedule:run` でも直接の登録でも送らない', '`php artisan up` の後の実行で、まだ面談の前の人に送る', '**DB を戻すときは、先に `php artisan down` にする。**']],
]);

test('[038 U5-1] 書いたコマンド・間隔・設定の名前が、実物と合う', function () {
    $guide = reminderGuide();
    preg_match_all('/artisan ([a-z][\w:-]*)/', $guide, $commands);
    preg_match_all('/ENGINEER_REGISTRATION_[A-Z_]+/', $guide, $keys);
    $events = array_values(array_filter(app(Schedule::class)->events(), fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'tulpa:send-interview-reminders')));

    expect(Artisan::all())->toHaveKeys($commands[1])
        ->and($commands[1])->toContain('schedule:run', 'schedule:list', 'tulpa:send-interview-reminders', 'down', 'up')
        ->and($events)->toHaveCount(1)
        ->and($guide)->toContain("`{$events[0]->expression}`")
        // 「定期の実行は、今はこのリマインダーだけ」。足したら、手引きの文を直す
        ->and(app(Schedule::class)->events())->toHaveCount(1);
    foreach (array_unique($keys[0]) as $key) {
        expect(RepositoryFiles::contents('.env.example'))->toContain("{$key}=");
    }
});

test('[038 U5-1] 先頭の「まず動かす」に Cron の手順は無く、「使いたくなったら」から、この節と、しないときの代わりへ進める', function () {
    $installation = RepositoryFiles::contents('docs/setup/installation.md');
    $first = explode("\n### 使いたくなったら\n", explode("\n## まず動かす\n", $installation)[1] ?? '');

    expect($first[0])->not->toContain('schedule:run')
        ->and($first[0])->not->toContain('* * *')
        ->and(explode("\n---\n", $first[1] ?? '')[0])->toMatch('/\| 「面談のリマインダー」 \| [^|\n]*「今日の面談」[^|\n]*手で送る/')
        ->and(explode("\n## ", explode("\n## バックアップ\n", $installation)[1] ?? '')[0])->toContain('先に `php artisan down` にする');
});

test('[038 U5-1] かぎかっこで書いた画面の名前と文が、どれも実物にある', function () {
    preg_match_all('/「\[?([^」\]]+)/u', reminderGuide(), $quoted);
    $screens = implode("\n", [
        EngineerLeadDisplay::TODAY_INTERVIEWS, EngineerLeadDisplay::INTERVIEW_REMINDER, EngineerLeadDisplay::REMINDER_NOT_SENT,
        ...array_map(fn (InterviewReminderMode $mode): string => $mode->label(), InterviewReminderMode::cases()),
        ...array_map(fn (EngineerLeadMailResult $result): string => $result->label(), EngineerLeadMailResult::cases()),
        RepositoryFiles::contents('resources/views/agent/engineers/leads/interview-reminder.blade.php'),
    ]);
    Artisan::call('tulpa:send-interview-reminders');
    // コマンドは DB を読むので、対象の居ない 0件 の行になる
    $screens .= Artisan::output();

    $names = array_values(array_unique($quoted[1]));
    expect(count($names))->toBeGreaterThan(8);
    foreach ($names as $name) {
        // このガイドの節の名前
        $isSection = str_contains(RepositoryFiles::contents('docs/setup/installation.md'), "\n### {$name}\n");
        expect($isSection || str_contains($screens, $name))->toBeTrue("「{$name}」が画面に無い");
    }
});

<?php

use App\Enums\PushFailureKind;
use App\Models\PushSubscription;
use App\Services\PushEndpoint;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\RepositoryFiles;

// 導入ガイドの「差戻しの通知」が、実物と合い、要ることを落としていないこと（ExecPlan 037 U5）

function pushGuide(): string
{
    return explode("\n## ", explode("\n## 差戻しの通知\n", RepositoryFiles::contents('docs/setup/installation.md'))[1] ?? '')[0];
}

test('導入する人に要ることが、すべて書いてある', function (string $heading, array $texts) {
    /** @var list<string> $texts */
    $section = explode("\n### ", explode("\n### {$heading}\n", pushGuide())[1] ?? '')[0];

    foreach ($texts as $text) {
        expect($section)->toContain($text);
    }
})->with([
    '始める前' => ['通知を始める前にすること', ['`APP_ENV` を `production`', '`gmp` か `bcmath`', '443', '`HTTPS_PROXY`', '`NO_PROXY`', 'PHP-FPM', '最長15秒待つ']],
    '鍵' => ['鍵を作る', ['`WEB_PUSH_PRIVATE_KEY`）は、誰にも渡さない', '`.env` に貼る', '`config:cache`', 'もう一度選び直すことになる']],
    '利用者' => ['利用者への案内', ['iOS 16.4', 'Firefox と Windows の Edge では使えない', '1人'.PushSubscription::MAX_PER_USER.'台まで', 'パスワードを決め直す', '後から出ることがある']],
    'ログ' => ['送れないときに見るログ', ['storage/logs', '`LOG_LEVEL`', '自動では送り直さない']],
    '止め方' => ['止め方', ['`WEB_PUSH_PUBLIC_KEY` と `WEB_PUSH_PRIVATE_KEY`', '`config:cache`', '送信も止まる']],
    '実際の端末' => ['リリースの前に、人が実際の端末で確かめること', ["\n1. ", "\n9. ", 'ログアウトした後']],
]);

test('書いたコマンド・設定の名前・配信先・失敗の種類が、実物と合う', function () {
    $guide = pushGuide();
    preg_match_all('/^php artisan (\S+)/m', $guide, $commands);
    preg_match_all('/WEB_PUSH_[A-Z_]+/', $guide, $keys);
    preg_match_all('/`((?:[a-z]+\.)+(?:googleapis|apple)\.com)`/', $guide, $hosts);
    preg_match_all('/^\| `([A-Z]\w+)` \|/m', $guide, $kinds);

    expect($commands[1])->toBe(['tulpa:web-push-keys'])->and(Artisan::all())->toHaveKeys($commands[1])
        ->and(array_values(array_unique($hosts[1])))->toBe(['fcm.googleapis.com', 'push.apple.com', 'web.push.apple.com'])
        ->and(PushEndpoint::isAllowed('https://fcm.googleapis.com/x'))->toBeTrue()
        ->and(PushEndpoint::isAllowed('https://web.push.apple.com/x'))->toBeTrue()
        ->and($kinds[1])->toEqualCanonicalizing(array_column(PushFailureKind::cases(), 'name'));
    foreach (array_unique($keys[0]) as $key) {
        expect(RepositoryFiles::contents('.env.example'))->toContain("\n{$key}=\n");
    }
});

test('ログに残る文が、漏れなく、実物のとおりに書いてある', function () {
    $messages = [];
    foreach (['app/Actions/SendReturnNotice.php', 'app/Actions/RemovePushDevice.php', 'app/Services/PushSubscriptionInput.php'] as $file) {
        preg_match_all("/Log::\w+\('([^']+)'/", RepositoryFiles::contents($file), $matches);
        array_push($messages, ...$matches[1]);
    }

    expect($messages)->toHaveCount(5);
    foreach ($messages as $message) {
        // 一部だけが合うものは数えない
        expect(pushGuide())->toMatch('/(?:^|`)'.preg_quote($message, '/').'(?:`| \{)/m');
    }
});

test('かぎかっこで書いた画面の名前と文が、どれも実物にある', function () {
    preg_match_all('/「([^」]+)」/u', pushGuide(), $quoted);
    $screens = RepositoryFiles::contents('public/push-worker.js');
    foreach (RepositoryFiles::files('resources/views/engineer') as $file) {
        // 注釈の中だけにある名前は、実物と数えない
        $screens .= preg_replace('/\{\{--.*?--\}\}/s', '', RepositoryFiles::contents($file));
    }

    $names = array_values(array_unique($quoted[1]));
    expect(count($names))->toBeGreaterThan(8);
    foreach ($names as $name) {
        // 「本番の環境変数」は、このガイドの節の名前
        expect($name === '本番の環境変数' || str_contains($screens, $name))->toBeTrue("「{$name}」が画面に無い");
    }
});

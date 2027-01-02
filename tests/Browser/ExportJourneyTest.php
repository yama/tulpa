<?php

use App\Services\Export\ExportCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Pest\Browser\Api\PendingAwaitablePage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserClock;
use Tests\Support\BrowserMemory;
use Tests\Support\BrowserUploads;
use Tests\Support\ExportFiles;
use Tests\Support\PageSmoke;
use Tests\Support\Readability;

// オーナーが「エージェント」の画面から「データの書き出し」へ進み、CSV を続けて取り出す（ExecPlan 042）。
// BrowserUploads::accept() は、流して返す応答を、テストの中のサーバーが返せる形にする

uses(RefreshDatabase::class);

/**
 * 今の画面のボタンのフォームを、画面が送るのと同じに送り、受け取ったバイト列を返す
 */
function exportJourneyBytes(PendingAwaitablePage $page, string $label): string
{
    $quoted = json_encode("書き出す（{$label}）", JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    BrowserMemory::forget();
    $result = $page->script(<<<JS
        (async () => {
            const form = document.querySelector(`button[aria-label="\${{$quoted}}"]`).form;
            const response = await fetch(form.action, { method: form.method, body: new URLSearchParams(new FormData(form)) });
            const bytes = new Uint8Array(await response.arrayBuffer());

            return btoa(String.fromCharCode(...bytes));
        })()
        JS);

    return is_string($result) ? (string) base64_decode($result, true) : throw new RuntimeException('CSV を受け取れない');
}

test('[U1] オーナーがログインし、「エージェント」から「データの書き出し」へ進み、契約と稼働記録を続けて取り出せる', function (bool $dark, int $width) {
    BrowserClock::freeze('2027-02-12 10:00');
    BrowserUploads::accept();
    ['owner' => $owner] = ExportFiles::example();
    BrowserMemory::forget();
    $page = $dark ? visit('/login')->inDarkMode() : visit('/login')->inLightMode();
    $page->resize($width, 812);
    BrowserActions::enter($page, ['email' => $owner->email, 'password' => 'password']);
    BrowserActions::press($page, 'ログイン');
    $page->assertPathIs('/agent');
    BrowserActions::press($page, 'header a:text-is("エージェント")');
    $page->assertPathIs('/owner/agents');
    BrowserActions::press($page, 'main a:text-is("データの書き出し")');
    $page->assertPathIs('/owner/exports')->assertScript('document.querySelector("h1").textContent.trim()', 'データの書き出し')
        ->assertScript('[...document.querySelectorAll("main tbody tr")].map((row) => [...row.querySelectorAll("p")].map((p) => p.textContent.trim()))',
            [['ユーザー', '2件'], ...array_map(fn (string $label): array => [$label, '1件'], array_slice(array_column(ExportCatalog::all(), 'label'), 1))])
        // 表を横に送らなくても、ボタンが見える
        ->assertScript('[...document.querySelectorAll("main tbody button")].every((button) => button.getBoundingClientRect().right <= innerWidth)')
        // ボタンの文字が、途中で折れない
        ->assertScript('[...document.querySelectorAll("main tbody button")].every((button) => { const range = document.createRange(); range.selectNodeContents(button); return range.getClientRects().length === 1; })')
        ->assertScript('document.documentElement.scrollWidth <= innerWidth');
    PageSmoke::assertClean($page);
    Readability::assertClean($page);

    $types = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$types): void {
        if ($event->message === 'データを書き出した') {
            $types[] = $event->context['type'];
        }
    });
    // 押しても画面は移らず、ボタンは続けて押せる
    foreach (['契約', '稼働記録', '契約'] as $label) {
        $button = "button[aria-label=\"書き出す（{$label}）\"]";
        BrowserActions::press($page, $button);
        $page->assertPathIs('/owner/exports')->assertVisible($button)->assertEnabled($button);
    }
    $contract = ExportFiles::parse(exportJourneyBytes($page, '契約'));
    $record = ExportFiles::parse(exportJourneyBytes($page, '稼働記録'));

    // 押した3回と、受け取って読んだ2回が、どれも CSV を渡す所まで進んだ
    expect($types)->toBe(['contracts', 'work-records', 'contracts', 'contracts', 'work-records'])
        ->and($contract)->toHaveCount(1)
        ->and($contract[0])->toMatchArray(['クライアント名' => '株式会社見本', '案件名' => '案件A', 'エンジニアの氏名' => '山田 花子', '開始日' => '2027-01-01', '単価（月額・税抜・円）' => '700000'])
        ->and($record)->toHaveCount(1)->and($record[0]['日付'])->toBe('2027-01-15');
})->with(['狭い・明るい' => [false, 375], '広い・暗い' => [true, 1280]]);

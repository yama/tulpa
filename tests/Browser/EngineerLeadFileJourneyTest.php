<?php

use App\Actions\EngineerLeadFileLimit;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BrowserActions;
use Tests\Support\BrowserUploads;
use Tests\Support\NarrowJourney;
use Tests\Support\RegistrationForm;
use Tests\Support\WorkReportUploads;

// 登録フォームでファイルを添えて登録し、エージェントが取り出し、見込みを消すまでを、狭い画面のブラウザで通す（ExecPlan 031 U5。
// access-control-and-roles.md「6.13」）。受け取り・上限・権限の細かい場合は tests/Feature の EngineerRegistrationFormFileTest・
// EngineerRegistrationFileLimitScreenTest・EngineerLeadFileTest が見る

uses(RefreshDatabase::class);

test('[U5-1][U5-2] 狭い画面で、未ログインで PDF を添えて登録し、エージェントが詳細から同じ中身を取り出し、見込みを消すと、ファイルも残らない', function (bool $dark, string $name) {
    BrowserUploads::accept();
    RegistrationForm::config();
    Storage::fake(EngineerLeadFile::DISK);
    // 動いている PHP の設定に左右されず、小さいファイルで上限ちょうどを通す
    app()->instance(EngineerLeadFileLimit::class, new EngineerLeadFileLimit('20K', '8M', '1', '20'));
    $content = WorkReportUploads::pdf(20 * 1024);
    User::factory()->agent()->createOne(['email' => 'agent@example.com']);

    // 登録する人
    $page = NarrowJourney::open('/engineer-registration', $dark);
    NarrowJourney::assertScreen($page, '/engineer-registration', 'エンジニアの登録');
    BrowserActions::enter($page, ['name' => '山田 花子', 'email' => 'hanako@example.com', 'skills' => 'PHP、Laravel']);
    BrowserUploads::choose($page, 'file', $name, $content);
    $page->assertVisible('[name="consent"]')->check('consent');
    NarrowJourney::press($page, '登録する', tabs: false);
    NarrowJourney::assertScreen($page, '/engineer-registration/received', '登録を受け付けました');
    $page->assertSee('ファイルを受け取りました')->assertDontSee($name);
    $lead = EngineerLead::query()->sole();
    expect(Storage::disk(EngineerLeadFile::DISK)->allFiles())->toBe([$lead->file()->sole()->path]);

    // エージェント
    $page = NarrowJourney::open('/login', $dark);
    NarrowJourney::assertScreen($page, '/login', 'Tulpa');
    BrowserActions::enter($page, ['email' => 'agent@example.com', 'password' => 'password']);
    NarrowJourney::press($page, 'ログイン', tabs: false);
    NarrowJourney::assertScreen($page, '/agent', 'ダッシュボード');
    NarrowJourney::press($page, '山田 花子', tabs: true, element: 'a');

    $detail = "/agent/engineer-leads/{$lead->id}";
    NarrowJourney::assertScreen($page, $detail, '山田 花子');
    BrowserUploads::assertDownload($page, $name, $content);
    // 押すと保存が始まり、画面は移らない
    NarrowJourney::press($page, $name, tabs: true, element: 'a');
    $page->assertPathIs($detail);
    NarrowJourney::press($page, 'この登録を消す画面へ進む', tabs: true, element: 'a');

    NarrowJourney::assertScreen($page, "{$detail}/deletion", '見込みエンジニアの削除');
    $page->assertSee('のファイルも消えます。');
    NarrowJourney::press($page, 'この登録を消す', tabs: true);
    NarrowJourney::assertScreen($page, '/agent/engineers', 'エンジニア');
    $page->assertSee('見込みエンジニアを消しました。')->assertDontSee('山田 花子');

    expect([EngineerLead::query()->count(), EngineerLeadFile::query()->count(), Storage::disk(EngineerLeadFile::DISK)->allFiles()])->toBe([0, 0, []]);
})->with([
    '明るい表示で、空白の無い長い名前' => [false, str_repeat('skillsheet', 24).'.pdf'],
    '暗い表示で、短い名前' => [true, '職務経歴書.pdf'],
]);

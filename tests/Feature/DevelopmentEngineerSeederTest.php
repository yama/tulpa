<?php

use App\Actions\EraseLinkedInterviewSupplement;
use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\InterviewSupplement;
use App\Models\SkillSheet;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

// 開発・テスト用のエンジニア・スキルシート・見込みエンジニア（ExecPlan 009 U2）

uses(RefreshDatabase::class);

beforeEach(fn () => Storage::fake(EngineerLeadFile::DISK));

/**
 * @return array<string, int> テーブルごとの件数
 */
function developmentDataCounts(): array
{
    return [
        'users' => User::query()->count(),
        'engineer_leads' => EngineerLead::query()->count(),
        'engineers' => Engineer::query()->count(),
        'skill_sheets' => SkillSheet::query()->count(),
        'engineer_lead_files' => EngineerLeadFile::query()->count(),
    ];
}

test('DatabaseSeeder を2回実行しても件数が変わらず、開発用のエンジニアのデータと、正式登録していない見込みがある', function () {
    $seed = fn (): int => Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]);

    expect($seed())->toBe(0);
    $counts = developmentDataCounts();
    expect($seed())->toBe(0)
        ->and(developmentDataCounts())->toBe($counts)
        ->and($counts)->toBe([
            'users' => count(DevelopmentUserSeeder::USERS),
            'engineer_leads' => 1 + count(DevelopmentEngineerSeeder::UNREGISTERED_LEADS),
            'engineers' => 1,
            'skill_sheets' => 1,
            'engineer_lead_files' => 1,
        ]);

    $engineer = User::query()->where('email', 'engineer@tulpa.test')->sole()->engineer;
    expect($engineer?->skillSheet)->not->toBeNull()
        ->and($engineer?->engineerLead?->email)->toBe('engineer@tulpa.test')
        ->and(EngineerLead::query()->doesntHave('engineer')->pluck('email')->all())
        ->toEqualCanonicalizing(['lead-sato@tulpa.test', 'lead-suzuki@tulpa.test']);
});

test('[031 U1] 見込みの1人にファイルが付き、2回実行してもファイルは1つで、PDF と見分けられ、保存した大きさと合う', function () {
    foreach ([1, 2] as $time) {
        Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]);
    }
    $file = EngineerLead::query()->where('email', 'lead-sato@tulpa.test')->sole()->file()->sole();
    $disk = Storage::disk(EngineerLeadFile::DISK);

    expect($disk->allFiles())->toBe([$file->path])
        ->and($disk->size($file->path))->toBe($file->size)
        ->and($disk->mimeType($file->path))->toBe($file->type->mimeType());
});

test('[036 U1] 正式登録の前の見込みの1人に、リンクから届いた補足が1通付き、2回実行しても増えず、消した跡も書き戻さない', function () {
    $seed = fn (): int => Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]);
    $seed();
    $supplement = InterviewSupplement::query()->sole();
    expect($supplement->isFromLink())->toBeTrue()
        ->and($supplement->content)->not->toBeEmpty()
        ->and($supplement->engineerLead()->sole()->email)->toBe('lead-sato@tulpa.test')
        ->and($supplement->engineerLead()->sole()->engineer()->exists())->toBeFalse();

    (new EraseLinkedInterviewSupplement)->handle(User::query()->where('role', UserRole::Agent)->firstOrFail(), $supplement);
    $seed();
    expect(InterviewSupplement::query()->sole()->isErased())->toBeTrue();
});

test('環境が local・testing 以外なら、直に実行しても例外になり、どのテーブルにも行が増えない', function (string $environment) {
    // 開発用のエンジニアのユーザーがいて、環境の制限だけが止める状態にする
    Artisan::call('db:seed', ['--class' => DevelopmentUserSeeder::class, '--no-interaction' => true]);
    $counts = developmentDataCounts();

    $original = app()->environment();
    app()->detectEnvironment(fn (): string => $environment);
    try {
        expect(fn () => Artisan::call('db:seed', ['--class' => DevelopmentEngineerSeeder::class, '--force' => true]))
            ->toThrow(RuntimeException::class, '開発用のエンジニアは、APP_ENV が local か testing のときだけ作る');
    } finally {
        app()->detectEnvironment(fn (): string => $original);
    }

    expect(developmentDataCounts())->toBe($counts);
})->with(['production', 'staging', '空文字' => '']);

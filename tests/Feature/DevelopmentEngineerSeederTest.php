<?php

use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\SkillSheet;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentEngineerSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

// 開発・テスト用のエンジニア・スキルシート・見込みエンジニア（ExecPlan 009 U2）

uses(RefreshDatabase::class);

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
        ]);

    $engineer = User::query()->where('email', 'engineer@tulpa.test')->sole()->engineer;
    expect($engineer?->skillSheet)->not->toBeNull()
        ->and($engineer?->engineerLead?->email)->toBe('engineer@tulpa.test')
        ->and(EngineerLead::query()->doesntHave('engineer')->pluck('email')->all())
        ->toEqualCanonicalizing(['lead-sato@tulpa.test', 'lead-suzuki@tulpa.test']);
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

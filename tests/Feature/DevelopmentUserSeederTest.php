<?php

use App\Enums\UserRole;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DevelopmentUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\SessionClient;

// 開発・テスト用の4ユーザー（ExecPlan 007 U5）

uses(RefreshDatabase::class);

test('docs/setup/development.md の表は、Seeder のメールアドレス・パスワード・ロールと一致し、4ロールを1人ずつ載せる', function () {
    $document = (string) file_get_contents(base_path('docs/setup/development.md'));
    $users = DevelopmentUserSeeder::USERS;

    expect(array_values($users))->toEqualCanonicalizing(UserRole::cases());
    foreach ($users as $email => $role) {
        expect($document)->toContain("| {$role->label()} | `{$email}` | `".DevelopmentUserSeeder::PASSWORD.'` |');
    }
});

test('DatabaseSeeder を2回実行しても4ロールが1人ずつで、development.md に書いたパスワードで全員が自分の入口に着く', function () {
    expect(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0)
        ->and(Artisan::call('db:seed', ['--class' => DatabaseSeeder::class, '--no-interaction' => true]))->toBe(0);

    expect(User::query()->count())->toBe(count(UserRole::cases()));
    foreach (DevelopmentUserSeeder::USERS as $email => $role) {
        expect(User::query()->where('role', $role)->sole()->email)->toBe($email);

        $client = new SessionClient;
        $client->post('/login', ['email' => $email, 'password' => DevelopmentUserSeeder::PASSWORD])->assertRedirect(route('home'));
        $client->get('/')->assertRedirect(route($role->homeRouteName()));
        $client->get(route($role->homeRouteName()))->assertOk();
    }
});

test('環境が local・testing 以外なら、どちらの Seeder から実行しても例外になり、ユーザーは0人のまま', function (string $environment, string $seeder) {
    $original = app()->environment();
    app()->detectEnvironment(fn (): string => $environment);
    try {
        // 本番で人が打つ形（--force で確認を飛ばす）で実行する
        expect(fn () => Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]))
            ->toThrow(RuntimeException::class, '開発用のユーザーは、APP_ENV が local か testing のときだけ作る');
    } finally {
        app()->detectEnvironment(fn (): string => $original);
    }

    expect(User::query()->count())->toBe(0);
})->with([
    'production' => 'production',
    'staging' => 'staging',
    '空文字' => '',
])->with([
    'DevelopmentUserSeeder' => DevelopmentUserSeeder::class,
    'DatabaseSeeder' => DatabaseSeeder::class,
]);

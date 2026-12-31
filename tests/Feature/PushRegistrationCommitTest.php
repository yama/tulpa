<?php

use App\Exceptions\PushSubscriptionRefusedException;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Tests\Support\ParallelProcesses;
use Tests\Support\PushDevices;

use function Pest\Laravel\actingAs;

// 通知を受け取る端末の登録と、パスワードの決め直しの重なり（ExecPlan 037）。別のプロセスから見えるよう本当に確定させるので、RefreshDatabase を使わない。
// 途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    PushDevices::configure();
});

afterEach(function () {
    RefreshDatabaseState::$migrated = false;
});

/**
 * 別々のプロセスで一斉に動かす
 *
 * @param  list<array<string, string>>  $inputs
 */
function passwordRace(User $user, array $inputs): ParallelProcesses
{
    return ParallelProcesses::start('../push/password-race.php', array_map(fn (array $input): array => ['email' => $user->email, ...$input], $inputs), [
        'app.key' => config('app.key'),
        'hashing.bcrypt.rounds' => 4,
    ]);
}

test('認証を通った登録が、本人の行のロックを取る直前に、パスワードの決め直しが確定したら、登録せずに断る。前からの登録も残らない', function (bool $isReset) {
    $user = User::factory()->engineerRoleOnly()->createOne();
    PushSubscription::factory()->createOne(['user_id' => $user->id]);
    $token = Password::createToken($user);
    $results = null;
    DB::beforeExecuting(function (string $sql) use (&$results, $isReset, $user, $token): void {
        if ($results === null && str_contains($sql, 'from `users`') && str_ends_with($sql, 'for update')) {
            $results = $isReset ? passwordRace($user, [['reset' => $token]])->finish() : [];
        }
    });
    actingAs($user);

    $response = PushDevices::register(PushDevices::input());

    expect($results)->toBe($isReset ? ['reset'] : [])->and(PushSubscription::query()->count())->toBe($isReset ? 0 : 2);
    $isReset
        ? $response->assertStatus(422)->assertExactJson(['refusal' => PushSubscriptionRefusedException::PASSWORD_CHANGED])->assertCookieMissing('push_device')
        : $response->assertStatus(201);
})->with(['決め直しあり' => true, '決め直しなし' => false]);

test('登録とパスワードの決め直しが同時に届いても、どちらが先でも、登録は残らない', function () {
    foreach (range(1, 5) as $round) {
        $user = User::factory()->engineerRoleOnly()->createOne();
        $input = PushDevices::input("https://fcm.googleapis.com/fcm/send/{$round}");

        $results = passwordRace($user, [
            ['register' => json_encode($input, JSON_THROW_ON_ERROR), 'serverKey' => $input['server_key']],
            ['reset' => Password::createToken($user)],
        ])->finish();

        expect($results[0])->toBeIn(['registered', 'refused'])->and($results[1])->toBe('reset')
            ->and(PushSubscription::query()->count())->toBe(0);
    }
});

<?php

use App\Actions\RegisterEngineerLead;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use App\Services\RegistrationAcknowledgementLimit;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\MailConfig;
use Tests\Support\RegistrationForm;
use Tests\Support\RegistrationMails;
use Tests\Support\RegistrationUploads;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

// 受付完了メールの上限のうち、本当に確定させないと確かめられないもの（ExecPlan 033 U2）。RefreshDatabase を使わない
// （RegistrationNoticeCommitTest と同じ）。途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

beforeEach(function () {
    expect(Artisan::call('migrate:fresh'))->toBe(0);
    RegistrationForm::config(['notification_address' => 'leads@example.com']);
    MailConfig::use('array', environment: 'testing', url: 'https://tulpa.example.com');
});

afterEach(function () {
    RegistrationUploads::otherConnection()->disconnect();
    RefreshDatabaseState::$migrated = false;
});

test('[U2-6] 回数は、登録が確定した後、登録のロックを持ったまま数える', function () {
    $seen = [];
    $store = new class(function (string $key) use (&$seen): void {
        if (str_starts_with($key, 'registration-acknowledgement')) {
            $seen[] = [RegistrationUploads::isLockFree(), DB::transactionLevel(), RegistrationUploads::otherConnection()->table('engineer_leads')->count()];
        }
    }) extends ArrayStore
    {
        /**
         * @param  Closure(string): void  $onIncrement
         */
        public function __construct(private readonly Closure $onIncrement)
        {
            parent::__construct();
        }

        public function increment($key, $value = 1)
        {
            ($this->onIncrement)($key);

            return parent::increment($key, $value);
        }
    };
    app()->instance(Limiter::class, new Limiter(Cache::repository($store)));
    RateLimiter::clearResolvedInstances();

    post('/engineer-registration', RegistrationForm::input())->assertRedirect(url('/engineer-registration/received'));

    expect($seen)->toBe([[false, 0, 1]])
        ->and(RegistrationUploads::isLockFree())->toBeTrue();
});

test('[U2-6] 既定の file のキャッシュで、別々のプロセスから同時に登録されても、受付完了メールは2通を越えない', function (int $before, int $together) {
    $directory = storage_path('framework/testing/ack-'.Str::random(8));
    $name = config()->string('database.default');
    $settings = [
        'database.default' => $name,
        "database.connections.{$name}" => config("database.connections.{$name}"),
        'cache.default' => 'file',
        'cache.limiter' => null,
        'cache.stores.file' => ['driver' => 'file', 'path' => $directory, 'lock_path' => $directory],
        'logging.default' => 'null',
    ];
    $run = function (int $count) use ($settings): array {
        $processes = [];
        foreach (range(1, $count) as $number) {
            $process = proc_open([PHP_BINARY, base_path('tests/Fixtures/registration/register.php')], [['pipe', 'r'], ['pipe', 'w']], $pipes);
            if ($process === false) {
                throw new RuntimeException('登録のプロセスを起動できない');
            }
            fwrite($pipes[0], json_encode(['config' => $settings, 'ip' => "192.0.2.{$number}"], JSON_THROW_ON_ERROR)."\n");
            $processes[] = [$process, $pipes];
        }
        // 全部の用意ができてから、一斉に始める
        foreach ($processes as [, $pipes]) {
            expect(fgets($pipes[1]))->toBe("ready\n");
        }
        foreach ($processes as [, $pipes]) {
            fwrite($pipes[0], "go\n");
        }
        $sent = [];
        foreach ($processes as [$process, $pipes]) {
            $sent[] = trim((string) stream_get_contents($pipes[1]));
            proc_close($process);
        }

        return $sent;
    };

    try {
        $sent = [...($before > 0 ? $run($before) : []), ...$run($together)];
    } finally {
        File::deleteDirectory($directory);
    }

    sort($sent);
    $results = RegistrationMails::results('registration_acknowledgement');
    sort($results);
    expect($sent)->toBe(['0', '1', '1'])
        ->and(EngineerLead::query()->count())->toBe(3)
        ->and($results)->toBe([['sent', null], ['sent', null], ['skipped', 'limit_reached']]);
})->with(['3つが同時' => [0, 3], '1通の後に2つが同時' => [1, 2]]);

test('[U2-13] 確定に失敗した登録は、受付完了メールの回数に数えない', function () {
    Mail::fake();
    Event::listen(TransactionCommitting::class, fn () => throw new RuntimeException('確定できない'));

    post('/engineer-registration', RegistrationForm::input())->assertInternalServerError();
    // 確定できなかった接続が切れると、DB は変更を捨てる
    DB::connection()->getPdo()->rollBack();

    Mail::assertNothingSent();
    expect(EngineerLead::query()->count())->toBe(0)
        ->and(RateLimiter::attempts(RegistrationAcknowledgementLimit::key('hanako@example.com')))->toBe(0)
        ->and(RegistrationUploads::otherConnection()->scalar('select is_free_lock(?)', [RegisterEngineerLead::mutexName()]))->toBeIn([1, '1']);
});

test('[U2-15] 同じ表に別の種類の記録があっても、詳細の「登録のメール」には登録の2種類だけが出る', function () {
    $lead = EngineerLead::factory()->createOne();
    EngineerLeadMail::factory()->for($lead)->createOne();
    EngineerLeadMail::factory()->for($lead)->acknowledgement()->failed()->createOne();
    // 後の計画が種類を足した状態の代わりに、許す値の制約を外して入れる
    DB::statement('ALTER TABLE engineer_lead_mails DROP CONSTRAINT engineer_lead_mails_type_check');
    DB::table('engineer_lead_mails')->insert(['engineer_lead_id' => $lead->id, 'type' => 'interview_reminder', 'result' => 'sent', 'recorded_at' => now()]);

    actingAs(User::factory()->agent()->createOne());
    expect(RegistrationMails::shown($lead))->toBe(['受付完了メール' => '送れなかった（送信サーバーへ渡せませんでした）', '新規登録の通知' => '送った']);
});

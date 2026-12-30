<?php

use App\Enums\UserRole;
use App\Models\ClientContact;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\post;

// 招待の種類にエージェントを足すマイグレーションの、行のある表での適用と取り消し（ExecPlan 030 U1）。
// DDL がトランザクションを確定させるので、RefreshDatabase を使わない（InvitationTypeMigrationTest と同じ）。行を残さないよう、最後に表を作り直す

/** このマイグレーションだけを動かす */
const AGENT_INVITATION_MIGRATIONS = ['--path' => [
    'database/migrations/2026_12_30_000400_restrict_engineer_lead_in_target_check_on_invitations_table.php',
    'database/migrations/2026_12_30_000401_allow_agent_in_type_check_on_invitations_table.php',
]];

test('行のある表で取り消すと、エージェントの招待だけが消え、ほかの招待と登録済みのユーザーは残る。もう一度適用しても行は変わらず、エージェントを招待できる', function () {
    $rows = fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => get_object_vars($row))->all();

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        $lead = EngineerLead::factory()->createOne();
        Invitation::factory()->createOne();
        Invitation::factory()->for($lead)->withToken(str_repeat('b', 40))->createOne();
        Invitation::factory()->forContact(ClientContact::factory()->createOne())->createOne();
        $kept = $rows('invitations');
        Invitation::factory()->forAgent()->withToken(str_repeat('a', 40))->createOne();
        Invitation::factory()->forAgent()->createOne(['expires_at' => now()->subDay()]);
        User::factory()->agent()->createOne();
        User::factory()->owner()->createOne();
        $people = [$rows('users'), $rows('client_contacts'), $rows('engineer_leads')];
        expect($kept)->toHaveCount(3);

        expect(Artisan::call('migrate:rollback', AGENT_INVITATION_MIGRATIONS))->toBe(0)
            ->and($rows('invitations'))->toBe($kept)
            ->and([$rows('users'), $rows('client_contacts'), $rows('engineer_leads')])->toBe($people)
            // 前の制約に戻っている
            ->and(fn () => Invitation::factory()->forAgent()->createOne())->toThrow(QueryException::class, 'invitations_type_check');

        expect(Artisan::call('migrate', AGENT_INVITATION_MIGRATIONS))->toBe(0)
            ->and($rows('invitations'))->toBe($kept)
            ->and(fn () => Invitation::factory()->forAgent()->createOne(['engineer_lead_id' => EngineerLead::factory()->createOne()->id]))
            ->toThrow(QueryException::class, 'invitations_target_check');
        $registration = ['name' => '高橋 さぶろう', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'];
        post('/invitations/'.str_repeat('a', 40), $registration)->assertNotFound();
        post('/invitations/'.str_repeat('b', 40), $registration)->assertRedirect('/login');
        expect(User::query()->latest('id')->firstOrFail()->role)->toBe(UserRole::Engineer);
        Invitation::factory()->forAgent()->createOne();
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

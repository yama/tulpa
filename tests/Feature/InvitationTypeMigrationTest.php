<?php

use App\Enums\UserRole;
use App\Models\ClientContact;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\post;

// 招待に種類と担当者の行を足すマイグレーションの、行のある表での適用と取り消し（ExecPlan 024 U1）。
// DDL がトランザクションを確定させるので、RefreshDatabase を使わない（MigrationRollbackTest と同じ）。行を残さないよう、最後に表を作り直す

/** このマイグレーションだけを動かす（後の計画がマイグレーションを足しても、動かす範囲が変わらないように、段数でなくファイルで選ぶ） */
const INVITATION_TYPE_MIGRATIONS = ['--path' => [
    'database/migrations/2026_12_29_000001_add_type_and_client_contact_id_to_invitations_table.php',
    'database/migrations/2026_12_29_000002_add_type_check_to_invitations_table.php',
    'database/migrations/2026_12_29_000003_add_target_check_to_invitations_table.php',
]];

test('前からある招待は、後でも同じリンクでエンジニアとして登録できる。取り消すと担当者の招待だけが消え、エンジニアの招待と担当者の行は残る', function () {
    $token = fn (string $letter): string => str_repeat($letter, 40);
    $old = fn (string $email, string $letter, ?int $leadId = null): array => [
        'uuid' => fake()->uuid(), 'name' => '山田 花子', 'email' => $email, 'engineer_lead_id' => $leadId, 'token_hash' => hash('sha256', $token($letter)),
        'expires_at' => now()->addDays(7)->toDateTimeString(), 'version' => 1, 'created_at' => now()->toDateTimeString(), 'updated_at' => now()->toDateTimeString(),
    ];
    $registration = ['name' => '山田 はなこ', 'password' => 'himitsu-no-aikotoba', 'password_confirmation' => 'himitsu-no-aikotoba'];

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0)
            ->and(Artisan::call('migrate:rollback', INVITATION_TYPE_MIGRATIONS))->toBe(0);
        $oldColumns = Schema::getColumnListing('invitations');
        expect(array_intersect(['type', 'client_contact_id'], $oldColumns))->toBe([]);
        DB::table('invitations')->insert($old('hanako@example.com', 'a'));
        DB::table('invitations')->insert($old('jiro@example.com', 'b', EngineerLead::factory()->createOne()->id));
        $before = DB::table('invitations')->orderBy('id')->get()->map(fn (object $row): array => get_object_vars($row))->all();

        expect(Artisan::call('migrate', INVITATION_TYPE_MIGRATIONS))->toBe(0)
            ->and(DB::table('invitations')->pluck('type')->all())->toBe(['engineer', 'engineer'])
            ->and(DB::table('invitations')->orderBy('id')->get($oldColumns)->map(fn (object $row): array => get_object_vars($row))->all())->toBe($before);
        post('/invitations/'.$token('a'), $registration)->assertRedirect('/login');
        expect(User::query()->sole()->role)->toBe(UserRole::Engineer)
            ->and(Engineer::query()->sole()->user_id)->toBe(User::query()->sole()->id);

        $contact = ClientContact::factory()->createOne()->refresh();
        Invitation::factory()->forContact($contact)->withToken($token('c'))->createOne();

        expect(Artisan::call('migrate:rollback', INVITATION_TYPE_MIGRATIONS))->toBe(0)
            ->and(Schema::getColumnListing('invitations'))->toBe($oldColumns)
            // 残ると、種類の無い前の作りでは、エンジニアの招待として登録できてしまう
            ->and(DB::table('invitations')->orderBy('id')->get()->map(fn (object $row): array => get_object_vars($row))->all())->toBe(array_slice($before, 1))
            ->and($contact->refresh()->exists)->toBeTrue();

        expect(Artisan::call('migrate', INVITATION_TYPE_MIGRATIONS))->toBe(0)
            ->and(DB::table('invitations')->pluck('type')->all())->toBe(['engineer']);
        post('/invitations/'.$token('c'), $registration)->assertNotFound();
        post('/invitations/'.$token('b'), $registration)->assertRedirect('/login');
        expect(Engineer::query()->count())->toBe(2)
            ->and(Engineer::query()->whereNotNull('engineer_lead_id')->count())->toBe(1);
    } finally {
        RefreshDatabaseState::$migrated = false;
        Artisan::call('migrate:fresh');
    }
});

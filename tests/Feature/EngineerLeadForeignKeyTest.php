<?php

use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;

// engineer_leads を指す外部キーの形と、画面の知らない外部キーに拒まれた削除（ExecPlan 028 U4 の受け入れ条件の [U4] の5行目）。
// MySQL・MariaDB では DDL がトランザクションを確定させるので、RefreshDatabase を使わない（EngineerLeadMigrationTest と同じ）。
// 途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

const LEAD_FOREIGN_KEY_PROBE = 'lead_foreign_key_probes';

/**
 * engineer_leads を指す、DB の外部キー（「表.列」 => 見込みを消したときの動き）
 *
 * @return array<string, string>
 */
function leadForeignKeys(): array
{
    $keys = [];
    foreach (Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false) as $table) {
        foreach (Schema::getForeignKeys($table) as $key) {
            if ($key['foreign_table'] === 'engineer_leads') {
                $keys[$table.'.'.implode(',', $key['columns'])] = $key['on_delete'] ?? '不明';
            }
        }
    }

    return $keys;
}

test('[U4-5] engineer_leads を指す外部キーは、どれも見込みの削除を拒否する。知らない外部キーに拒まれても、500 でなく消せない理由が出る', function () {
    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);

        $keys = leadForeignKeys();
        expect($keys)->toHaveKeys(['engineers.engineer_lead_id', 'invitations.engineer_lead_id', 'interview_notes.engineer_lead_id', 'interview_supplements.engineer_lead_id']);
        foreach ($keys as $name => $onDelete) {
            // MySQL と MariaDB では、restrict と no action はどちらもその場で拒否する
            expect($onDelete)->toBeIn(['restrict', 'no action'], "{$name} が、見込みの削除を拒否しない");
        }

        Schema::create(LEAD_FOREIGN_KEY_PROBE, function (Blueprint $table) {
            $table->foreignId('engineer_lead_id')->constrained()->cascadeOnDelete();
        });
        // 一緒に消す形が足されると、上の検査が見つける
        expect(leadForeignKeys()[LEAD_FOREIGN_KEY_PROBE.'.engineer_lead_id'])->toBe('cascade');
        Schema::drop(LEAD_FOREIGN_KEY_PROBE);

        Schema::create(LEAD_FOREIGN_KEY_PROBE, function (Blueprint $table) {
            $table->foreignId('engineer_lead_id')->constrained()->restrictOnDelete();
        });
        $lead = EngineerLead::factory()->createOne();
        DB::table(LEAD_FOREIGN_KEY_PROBE)->insert(['engineer_lead_id' => $lead->id]);
        actingAs(User::factory()->agent()->createOne());

        delete(route('agent.engineers.leads.deletion.destroy', $lead))
            ->assertRedirect(route('agent.engineers.leads.show', $lead))
            ->assertSessionHasErrors(['lead_deletion' => 'この見込みエンジニアは、ほかの記録から使われているので、消せません。']);
        expect(EngineerLead::query()->count())->toBe(1)
            ->and(DB::table(LEAD_FOREIGN_KEY_PROBE)->count())->toBe(1);
    } finally {
        Schema::dropIfExists(LEAD_FOREIGN_KEY_PROBE);
        RefreshDatabaseState::$migrated = false;
    }
});

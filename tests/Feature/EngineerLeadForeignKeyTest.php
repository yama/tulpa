<?php

use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use App\Models\EngineerLeadMail;
use App\Models\InterviewNote;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\EngineerLeadFiles;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;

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

test('[U4-5][031 U1][033 U1-13] engineer_leads を指す外部キーは、どれも見込みの削除を拒否する。知らない外部キーに拒まれても、500 でなく消せない理由が出て、面談メモも、メールの記録も、添えられたファイルとその行も残る', function () {
    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);

        $keys = leadForeignKeys();
        expect($keys)->toHaveKeys(['engineers.engineer_lead_id', 'invitations.engineer_lead_id', 'interview_notes.engineer_lead_id', 'interview_supplements.engineer_lead_id', 'interview_supplement_links.engineer_lead_id', 'engineer_lead_files.engineer_lead_id', 'engineer_lead_mails.engineer_lead_id']);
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
        InterviewNote::factory()->for($lead)->createOne();
        EngineerLeadMail::factory()->for($lead)->createOne();
        Storage::fake(EngineerLeadFile::DISK);
        $file = EngineerLeadFiles::attach($lead);
        actingAs(User::factory()->agent()->createOne());

        delete(route('agent.engineers.leads.deletion.destroy', $lead))
            ->assertRedirect(route('agent.engineers.leads.show', $lead))
            ->assertSessionHasErrors(['lead_deletion' => 'この見込みエンジニアは、ほかの記録から使われているので、消せません。']);
        expect(EngineerLead::query()->count())->toBe(1)
            ->and(InterviewNote::query()->count())->toBe(1)
            ->and(EngineerLeadMail::query()->count())->toBe(1)
            ->and(EngineerLeadFile::query()->count())->toBe(1)
            ->and(Storage::disk(EngineerLeadFile::DISK)->get($file->path))->toBe(EngineerLeadFiles::content())
            ->and(DB::table(LEAD_FOREIGN_KEY_PROBE)->count())->toBe(1);
    } finally {
        Schema::dropIfExists(LEAD_FOREIGN_KEY_PROBE);
        RefreshDatabaseState::$migrated = false;
    }
});

test('[031 U1] ファイルを消した後に確定が失敗すると、行は残って詳細が開け、もう一度消せる', function () {
    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        Storage::fake(EngineerLeadFile::DISK);
        $lead = EngineerLead::factory()->createOne();
        $file = EngineerLeadFiles::attach($lead);
        actingAs(User::factory()->agent()->createOne());
        $isBroken = true;
        Event::listen(TransactionCommitting::class, function () use (&$isBroken, $file): void {
            // ファイルを消した後の確定だけを失敗させる
            if ($isBroken && ! Storage::disk(EngineerLeadFile::DISK)->exists($file->path)) {
                $isBroken = false;
                throw new RuntimeException('確定できない');
            }
        });

        delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertStatus(500);
        // 確定できなかった接続が切れると、DB は変更を捨てる
        DB::connection()->getPdo()->rollBack();
        expect($isBroken)->toBeFalse()
            ->and(EngineerLead::query()->count())->toBe(1)
            ->and(EngineerLeadFile::query()->count())->toBe(1);

        get(route('agent.engineers.leads.show', $lead))->assertOk();
        delete(route('agent.engineers.leads.deletion.destroy', $lead))->assertRedirect(route('agent.engineers.index'));
        expect(EngineerLead::query()->count())->toBe(0)
            ->and(EngineerLeadFile::query()->count())->toBe(0);
    } finally {
        RefreshDatabaseState::$migrated = false;
    }
});

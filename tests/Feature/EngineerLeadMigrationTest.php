<?php

use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

// MySQL・MariaDB では DDL がトランザクションを確定させるので、RefreshDatabase を使わない（MigrationRollbackTest と同じ）。
// 途中で落ちても、次の RefreshDatabase のテストが表を作り直すよう、最後に目印を下ろす

test('[U1-5] 前からある見込みは、登録フォームの列を足しても戻しても値が変わらず、足した後は一覧と詳細が開けて「記録なし」と出る', function () {
    // 列の並びを揃えて、値と型を比べる
    $sorted = function (array $values): array {
        ksort($values);

        return $values;
    };
    $row = fn (): array => $sorted((array) DB::table('engineer_leads')->sole());

    try {
        expect(Artisan::call('migrate:fresh'))->toBe(0);
        $migration = require database_path('migrations/2026_12_29_000100_add_registration_columns_to_engineer_leads_table.php');
        if (! $migration instanceof Migration || ! method_exists($migration, 'up') || ! method_exists($migration, 'down')) {
            throw new UnexpectedValueException('マイグレーションのファイルが Migration を返さない');
        }

        // この単位より前の表と行にする
        $migration->down();
        $before = ['id' => 1, 'name' => '前からの 太郎', 'email' => 'before@example.com', 'profile_text' => '紹介', 'skills' => 'PHP', 'created_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-02 09:00:00'];
        expect(Schema::getColumnListing('engineer_leads'))->toEqualCanonicalizing(array_keys($before));
        DB::table('engineer_leads')->insert($before);

        $migration->up();
        $added = ['residence' => null, 'years_of_experience' => null, 'desired_work_style' => null, 'consented_at' => null, 'consent_text' => null];
        expect($row())->toBe($sorted([...$before, ...$added]));

        actingAs(User::factory()->agent()->createOne());
        get(route('agent.engineers.index'))->assertOk()->assertSeeInOrder(['前からの 太郎', '2026-12-01 09:00']);
        get(route('agent.engineers.leads.show', EngineerLead::query()->sole()))->assertOk()
            ->assertSeeInOrder(['居住地', '未登録', '同意の日時', '記録なし', '同意のときに示した文', '記録なし']);

        // 足した列に値がある行があっても戻せる
        DB::table('engineer_leads')->update(['residence' => '東京都', 'years_of_experience' => 8, 'desired_work_style' => '週4日', 'consented_at' => '2027-01-05 10:00:00', 'consent_text' => '文']);
        $migration->down();
        expect($row())->toBe($sorted($before));
        $migration->up();
        expect($row())->toBe($sorted([...$before, ...$added]));
    } finally {
        RefreshDatabaseState::$migrated = false;
    }
});

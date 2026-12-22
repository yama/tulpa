<?php

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Enum の値を変えるときの、CHECK 制約の張り替え（外すと張るを1つの ALTER TABLE 文で）が両方の DB で成り立つ
// （ExecPlan 014 U1 の (3)、data-model.md「7.1」）。張り替えが通ること、新しい制約に反する行があって失敗したときは
// 元の制約が残ることを、使い捨ての表で確かめる。
// MySQL・MariaDB では DDL がトランザクションを確定させるので、RefreshDatabase を使わない（MigrationRollbackTest と同じ）。
// アプリの表には触れず、使い捨ての表は finally で必ず消す。
// 制約名はスキーマ全体で一意（MySQL）なので、アプリの制約（<表>_<列>_check）と重ならない表の名前にする

const ENUM_CHECK_SWAP_TABLE = 'enum_check_swap_probes';
const ENUM_CHECK_SWAP_CONSTRAINT = 'enum_check_swap_probes_value_check';

$swapCheck = fn (string $values) => DB::statement(
    'ALTER TABLE '.ENUM_CHECK_SWAP_TABLE.' DROP CONSTRAINT '.ENUM_CHECK_SWAP_CONSTRAINT
    .', ADD CONSTRAINT '.ENUM_CHECK_SWAP_CONSTRAINT." CHECK (CAST(value AS BINARY) IN ({$values}))"
);

$insertValue = fn (string $value) => DB::table(ENUM_CHECK_SWAP_TABLE)->insert(['value' => $value]);

$expectCheckViolation = function (callable $write, string $what): void {
    try {
        $write();
    } catch (QueryException $e) {
        expect($e->errorInfo[1] ?? null)->toBeIn([3819, 4025], "CHECK 違反でない例外（{$what}）: {$e->getMessage()}")
            ->and($e->getMessage())->toContain(ENUM_CHECK_SWAP_CONSTRAINT);

        return;
    }

    throw new RuntimeException("{$what} が ".ENUM_CHECK_SWAP_CONSTRAINT.' に拒否されなかった');
};

// 名前が ENUM_CHECK_SWAP_CONSTRAINT の CHECK 制約の数（張り替えの後も1つだけ残ることを見る）
$constraintCount = fn (): int => DB::table('information_schema.CHECK_CONSTRAINTS')
    ->where('CONSTRAINT_SCHEMA', DB::connection()->getDatabaseName())
    ->where('CONSTRAINT_NAME', ENUM_CHECK_SWAP_CONSTRAINT)
    ->count();

test('1つの ALTER TABLE で張り替えられ、失敗すると元の制約が残る', function () use ($swapCheck, $insertValue, $expectCheckViolation, $constraintCount) {
    Schema::dropIfExists(ENUM_CHECK_SWAP_TABLE);

    try {
        Schema::create(ENUM_CHECK_SWAP_TABLE, function (Blueprint $table) {
            $table->id();
            $table->string('value')->nullable();
        });
        DB::statement('ALTER TABLE '.ENUM_CHECK_SWAP_TABLE.' ADD CONSTRAINT '.ENUM_CHECK_SWAP_CONSTRAINT." CHECK (CAST(value AS BINARY) IN ('old_a', 'old_b'))");
        $insertValue('old_a');
        $insertValue('old_b');
        $expectCheckViolation(fn () => $insertValue('new_c'), '張り替えの前の new_c');

        // 新旧両方を許す制約へ張り替える（既存の行は新しい制約を満たす）
        $swapCheck("'old_a', 'old_b', 'new_c'");
        expect($constraintCount())->toBe(1);
        $insertValue('new_c');
        $expectCheckViolation(fn () => $insertValue('other'), '張り替えの後の other');

        // old_b の行が残ったまま old_b を外そうとすると失敗し、元の制約（old_b・new_c を許す）が残る
        $expectCheckViolation(fn () => $swapCheck("'old_a', 'new_c'"), '反する行がある張り替え');
        expect($constraintCount())->toBe(1);
        $insertValue('old_b');
        $insertValue('new_c');
        $expectCheckViolation(fn () => $insertValue('other'), '失敗した張り替えの後の other');

        expect(DB::table(ENUM_CHECK_SWAP_TABLE)->orderBy('id')->pluck('value')->all())
            ->toBe(['old_a', 'old_b', 'new_c', 'old_b', 'new_c']);
    } finally {
        Schema::dropIfExists(ENUM_CHECK_SWAP_TABLE);
    }
});

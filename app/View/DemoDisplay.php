<?php

namespace App\View;

use App\Models\DemoRun;
use App\Services\DemoTables;

/**
 * デモの画面に出す件数（ExecPlan 040 U1。access-control-and-roles.md「6.21」）
 */
final class DemoDisplay
{
    /**
     * 種類ごとの、始めた直後の件数と今の件数。元になるもの（クライアントなど）が先。どちらも0件の種類は出さない
     *
     * @param  array<string, int>  $counts  今の件数（DemoTables::counts()）
     * @return list<array{string, int, int}> 名前・始めた直後・今
     */
    public static function rows(DemoRun $run, array $counts): array
    {
        $rows = [];
        foreach (array_reverse($counts) as $table => $count) {
            $initial = $run->initial_counts[$table] ?? 0;
            if ($initial !== 0 || $count !== 0) {
                $rows[] = [DemoTables::label($table), $initial, $count];
            }
        }

        return $rows;
    }

    /**
     * 始めた後に登録した人の数。ユーザーは1人ずつ消せないので、差が、そのまま増えた人数になる
     *
     * @param  array<string, int>  $counts
     */
    public static function addedUsers(DemoRun $run, array $counts): int
    {
        return max(0, $counts['users'] - ($run->initial_counts['users'] ?? 0));
    }
}

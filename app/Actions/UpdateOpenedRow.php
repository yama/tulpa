<?php

namespace App\Actions;

use App\Exceptions\ChangedSinceOpenedException;
use App\Models\Client;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * クライアントか案件を編集する。行をロックして読み直し、画面を開いた時点の内容と違えば、上書きしない（OpenedRow）。
 * 行ってよい人かと値の規則は、呼ぶ側が先に確かめる（ClientRequest・ProjectRequest）
 */
final class UpdateOpenedRow
{
    /**
     * @param  string  $openedKey  画面を開いた時点の OpenedRow::key()。送られなければ空文字
     * @param  array<string, mixed>  $values
     *
     * @throws ChangedSinceOpenedException
     */
    public function handle(Client|Project $row, string $openedKey, array $values): void
    {
        DB::transaction(function () use ($row, $openedKey, $values): void {
            $current = $row->newQuery()->whereKey($row->id)->lockForUpdate()->firstOrFail();
            OpenedRow::assertUnchanged($current, $openedKey);
            $current->update($values);
        });
    }
}

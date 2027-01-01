<?php

namespace Tests\Support;

use App\Actions\OpenedRow;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Project;
use App\View\OpenedRowField;

/**
 * 編集の画面を、今開いたときに送る値（App\Actions\OpenedRow）。渡された行は古いことがあるので、DB から読み直す
 */
final class OpenedRows
{
    public static function key(Contract|Client|Project $row): string
    {
        return OpenedRow::key($row->newQuery()->findOrFail($row->id));
    }

    /**
     * 送る入力に足す隠し欄
     *
     * @return array<string, string>
     */
    public static function field(Contract|Client|Project $row): array
    {
        return [OpenedRowField::NAME => self::key($row)];
    }
}

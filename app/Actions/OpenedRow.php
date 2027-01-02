<?php

namespace App\Actions;

use App\Exceptions\ChangedSinceOpenedException;
use App\Models\Client;
use App\Models\Contract;
use App\Models\Project;
use BackedEnum;
use Carbon\CarbonInterface;

/**
 * 編集の画面を開いた後に、ほかの人が同じ行を変えていたら、上書きせずに断る（契約・クライアント・案件）。
 * 画面は key() を隠し欄で送り（App\View\OpenedRowField）、操作は、ロックの中で読み直した行と assertUnchanged() で照らす
 */
final class OpenedRow
{
    /** 照らす列。画面で変えられる列の全部（列を足したら、ここにも足す） */
    public const COLUMNS = [
        Contract::class => [
            'project_id', 'engineer_id', 'contract_party_type', 'start_date', 'end_date',
            'rate', 'settlement_min', 'settlement_max', 'payment_terms_days',
        ],
        Client::class => ['name', 'address', 'notes'],
        Project::class => ['title', 'description', 'skills', 'rate_min', 'rate_max', 'location', 'utilization_rate', 'commercial_flow', 'status'],
    ];

    /**
     * 行の id と今の内容を表す文字列。id を入れて、内容の同じ別の行の画面の値も見分ける。メモは長いので、ハッシュにする
     */
    public static function key(Contract|Client|Project $row): string
    {
        $values = [$row->getTable(), $row->id];
        foreach (self::COLUMNS[$row::class] as $column) {
            $value = $row->getAttribute($column);
            $values[] = match (true) {
                $value instanceof CarbonInterface => $value->toDateString(),
                $value instanceof BackedEnum => $value->value,
                default => $value,
            };
        }

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    /**
     * @param  Contract|Client|Project  $current  ロックの中で読み直した行
     * @param  string  $openedKey  画面を開いた時点の key()。送られなければ空文字
     *
     * @throws ChangedSinceOpenedException
     */
    public static function assertUnchanged(Contract|Client|Project $current, string $openedKey): void
    {
        if ($openedKey !== self::key($current)) {
            $name = match (true) {
                $current instanceof Contract => '契約',
                $current instanceof Client => 'クライアント',
                $current instanceof Project => '案件',
            };

            throw ChangedSinceOpenedException::of($name, wasOpenedKeySent: $openedKey !== '');
        }
    }
}

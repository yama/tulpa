<?php

namespace App\Actions;

use App\Models\User;
use App\Services\DemoMode;
use App\Services\Export\CsvWriter;
use App\Services\Export\ExportSheet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * 1種類のデータを CSV に書き終え、取り出したことをログに残してから渡す（ExecPlan 042。access-control-and-roles.md「6.23」）。
 * 行ってよい人かは、呼ぶ側が先に確かめる（UserPolicy::exportData）
 *
 * - 応答を始める前に、全部を一時ファイルへ書き終える。途中で失敗したら例外になり、欠けた CSV は渡らない
 * - 一時ファイルは、閉じるか処理が終わると消える。PHP が強制終了すると残りうる
 * - 1つのトランザクションの中で読む。読んでいる間の更新は混ざらない
 * - ログに残すのは、番号・種類・件数だけ。書けなければ例外になり、渡らない。LOG_LEVEL を上げた環境でも残るよう warning にする
 *   （error 以上にした環境では残らず、渡る）
 */
final class ExportData
{
    public function __construct(private readonly DemoMode $demo) {}

    public function handle(User $actor, ExportSheet $sheet): ExportedCsv
    {
        $stream = tmpfile();
        if ($stream === false) {
            throw new RuntimeException('書き出しの一時ファイルを作れない');
        }

        // DB の既定の分離レベルが低くても、読み始めた時点のまま読む。この指定は、次のトランザクションだけに効き、中からは変えられない
        if (DB::transactionLevel() === 0) {
            DB::statement('set transaction isolation level repeatable read');
        }
        [$isDemo, $count] = DB::transaction(fn (): array => [$this->demo->isActive(), CsvWriter::write($stream, $sheet)]);

        $bytes = fstat($stream)['size'] ?? null;
        if ($bytes === null || ! rewind($stream)) {
            throw new RuntimeException('書き出しの一時ファイルを読めない');
        }

        Log::warning('データを書き出した', ['user_id' => $actor->id, 'type' => $sheet->type, 'row_count' => $count]);

        $date = CarbonImmutable::now()->toDateString();

        return new ExportedCsv(
            $stream,
            $bytes,
            'Tulpa_'.($isDemo ? 'デモ_' : '')."{$sheet->label}_{$date}.csv",
            'tulpa_'.($isDemo ? 'demo_' : '')."{$sheet->type}_{$date}.csv",
        );
    }
}

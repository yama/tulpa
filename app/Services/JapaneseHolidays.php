<?php

namespace App\Services;

use App\Exceptions\HolidayListException;
use Carbon\CarbonInterface;

/**
 * 国民の祝日・休日（work-record-and-report-design.md「6.3」）。日付から名前を引き、年が収録の範囲かを答える。
 * 祝日を使う処理は、ファイルを直接読まずにここを通す。
 *
 * - 内閣府の一覧をリポジトリに同梱して読む。出典・利用条件・更新の手順は resources/data/README.md
 * - 振替休日と国民の休日は、計算せずに一覧の行（名前は「休日」）をそのまま使う
 * - 収録の範囲は、一覧に行のある年で決める。範囲の外の年は nameOn() がいつも null なので、祝日の無い年と取り違えないよう
 *   coversYear() と合わせて使う
 * - 一覧が読めない・空・書式に合わない行があるときは、作るときに HolidayListException を投げる
 */
final class JapaneseHolidays
{
    private const FILE = __DIR__.'/../../resources/data/japanese-holidays.csv';

    private const HEADER = '国民の祝日・休日月日,国民の祝日・休日名称';

    /** @var array<string, string> 日付（例: 2027-03-22）=> 名前 */
    private readonly array $names;

    /** @var array<int, true> 一覧に行のある年 */
    private readonly array $years;

    public function __construct(string $path = self::FILE)
    {
        $names = [];
        $years = [];
        foreach (self::rows($path) as $number => $row) {
            [$date, $year, $name] = self::parse($row, "{$path} の{$number}行目");
            if (isset($names[$date])) {
                throw new HolidayListException("{$path} の{$number}行目: {$date} が2行ある");
            }
            $names[$date] = $name;
            $years[$year] = true;
        }

        $this->names = $names;
        $this->years = $years;
    }

    /**
     * その日の祝日・休日の名前（例: 成人の日。振替休日と国民の休日は「休日」）。祝日・休日でなければ null
     */
    public function nameOn(CarbonInterface $date): ?string
    {
        return $this->names[$date->toDateString()] ?? null;
    }

    /**
     * その年の祝日が一覧に載っているか
     */
    public function coversYear(int $year): bool
    {
        return isset($this->years[$year]);
    }

    /**
     * 見出しを除いた行（鍵は行の番号）
     *
     * @return non-empty-array<int, string>
     */
    private static function rows(string $path): array
    {
        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            throw new HolidayListException("{$path} を読めない");
        }
        if (! mb_check_encoding($contents, 'UTF-8')) {
            throw new HolidayListException("{$path} が UTF-8 でない");
        }

        // 最後の改行だけを除く。途中と末尾の空行は、書式に合わない行として失敗させる
        $lines = explode("\n", str_ends_with($contents, "\n") ? substr($contents, 0, -1) : $contents);
        if ($lines[0] !== self::HEADER) {
            throw new HolidayListException("{$path} の見出しの行が「".self::HEADER.'」でない');
        }
        unset($lines[0]);
        if ($lines === []) {
            throw new HolidayListException("{$path} に祝日の行が無い");
        }

        $rows = [];
        foreach ($lines as $index => $line) {
            $rows[$index + 1] = $line;
        }

        return $rows;
    }

    /**
     * 1行（例: 2027/3/22,休日）の日付・年・名前
     *
     * @return array{string, int, string}
     */
    private static function parse(string $row, string $place): array
    {
        $columns = explode(',', $row);
        if (count($columns) !== 2) {
            throw new HolidayListException("{$place}: 列の数が2でない（{$row}）");
        }

        [$date, $name] = $columns;
        if (preg_match('#\A([1-9]\d{3})/([1-9]\d?)/([1-9]\d?)\z#', $date, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new HolidayListException("{$place}: 日付が「年/月/日」の形の、ある日でない（{$row}）");
        }
        if (preg_match('/\A[\s\p{Z}]*\z/u', $name) === 1) {
            throw new HolidayListException("{$place}: 名前が空（{$row}）");
        }
        if (preg_match('/\A[\s\p{Z}]|[\s\p{Z}]\z|\p{C}/u', $name) === 1) {
            throw new HolidayListException("{$place}: 名前の前後に空白があるか、制御文字を含む（".json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).'）');
        }

        return [sprintf('%d-%02d-%02d', $parts[1], $parts[2], $parts[3]), (int) $parts[1], $name];
    }
}

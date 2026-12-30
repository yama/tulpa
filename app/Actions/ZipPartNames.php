<?php

namespace App\Actions;

use LogicException;

/**
 * zip（.xlsx の入れ物）の中の部品の名前を、末尾の目次（中央ディレクトリ）だけから読む（ExecPlan 025 U3）。
 *
 * 部品の中身は読まず、展開もしない。PHP の zip の拡張機能は使わない（導入先の必須の条件を増やさないため）。
 * 目次が壊れている・途中で終わる・数や場所が合わない・暗号化した部品がある、のどれかなら null を返す。読めた分だけを返すと、
 * 呼ぶ側が、確かめられなかった部品に気づけない
 */
final class ZipPartNames
{
    /** 目次の終わりの記録（コメントを除く）の長さと、コメントの長さの上限 */
    private const END_LENGTH = 22;

    private const COMMENT_MAX = 65535;

    /** 大きい zip の形式（ZIP64）の、記録の場所を指す部分と、記録の長さ。小さいファイルでも、この形式で書くソフトがある */
    private const LOCATOR_LENGTH = 20;

    private const RECORD_LENGTH = 56;

    /** 目次の1件の、名前より前の長さ */
    private const ENTRY_LENGTH = 46;

    /** 部品の印のうち、部品の暗号化（0ビット目）と、目次の暗号化（13ビット目。名前が隠れる） */
    private const ENCRYPTED = 0x2001;

    /**
     * @return list<string>|null 部品の名前（目次に書かれたまま）。確かめられなければ null
     */
    public static function read(string $path): ?array
    {
        $size = filesize($path);
        $handle = $size === false ? false : fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            $directory = self::directory($handle, (int) $size);

            return $directory === null ? null : self::names(self::bytes($handle, $directory['offset'], $directory['size']), $directory['count']);
        } finally {
            fclose($handle);
        }
    }

    /**
     * 目次の場所・長さ・件数。目次は、終わりの記録のすぐ前で終わるものだけを認める（間に余分なものがあると、読むソフトによって違う目次になりうる）
     *
     * @param  resource  $handle
     * @return array{offset: int, size: int, count: int}|null
     */
    private static function directory($handle, int $size): ?array
    {
        $tail = self::bytes($handle, max(0, $size - self::END_LENGTH - self::COMMENT_MAX), min($size, self::END_LENGTH + self::COMMENT_MAX));
        $position = strrpos($tail, "PK\x05\x06");

        if ($position === false || strlen($tail) - $position < self::END_LENGTH) {
            return null;
        }

        $end = self::fields('vdisk/vfirstDisk/vcountHere/vcount/Vsize/Voffset/vcomment', $tail, $position + 4);
        $endsAt = $size - strlen($tail) + $position;

        if ($position + self::END_LENGTH + $end['comment'] !== strlen($tail)) {
            return null;
        }

        $locator = $endsAt < self::LOCATOR_LENGTH ? '' : self::bytes($handle, $endsAt - self::LOCATOR_LENGTH, self::LOCATOR_LENGTH);

        if (str_starts_with($locator, "PK\x06\x07")) {
            $endsAt -= self::LOCATOR_LENGTH;
            $recordAt = self::fields('Pat', $locator, 8)['at'];
            $record = $recordAt < 0 || $recordAt > $endsAt - self::RECORD_LENGTH ? '' : self::bytes($handle, $recordAt, self::RECORD_LENGTH);

            if (! str_starts_with($record, "PK\x06\x06") || self::fields('Plength', $record, 4)['length'] !== $endsAt - $recordAt - 12) {
                return null;
            }

            $large = self::fields('Vdisk/VfirstDisk/PcountHere/Pcount/Psize/Poffset', $record, 16);

            // 2つの記録が食い違うと、読むソフトによって違う目次になる。小さいほうの記録は、値を書くか、上限の値（ZIP64 を見よ、の印）にする
            foreach (['disk' => 0xFFFF, 'firstDisk' => 0xFFFF, 'countHere' => 0xFFFF, 'count' => 0xFFFF, 'size' => 0xFFFFFFFF, 'offset' => 0xFFFFFFFF] as $field => $useLarge) {
                if ($end[$field] !== $useLarge && $end[$field] !== $large[$field]) {
                    return null;
                }
            }

            [$end, $endsAt] = [$large, $recordAt];
        }

        return $end['disk'] === 0 && $end['firstDisk'] === 0 && $end['countHere'] === $end['count']
            && $end['size'] >= 0 && $end['size'] <= $endsAt && $end['offset'] === $endsAt - $end['size']
                ? ['offset' => $end['offset'], 'size' => $end['size'], 'count' => $end['count']]
                : null;
    }

    /**
     * 目次に並ぶ名前。件数と長さの両方がちょうど合うときだけ返す
     *
     * @return list<string>|null
     */
    private static function names(string $directory, int $count): ?array
    {
        $names = [];
        $position = 0;

        while ($position < strlen($directory)) {
            if (strlen($directory) - $position < self::ENTRY_LENGTH || substr($directory, $position, 4) !== "PK\x01\x02") {
                return null;
            }

            $flags = self::fields('vflags', $directory, $position + 8)['flags'];
            $lengths = self::fields('vname/vextra/vcomment', $directory, $position + 28);
            $next = $position + self::ENTRY_LENGTH + $lengths['name'] + $lengths['extra'] + $lengths['comment'];

            if (($flags & self::ENCRYPTED) !== 0 || $next > strlen($directory)) {
                return null;
            }

            $names[] = substr($directory, $position + self::ENTRY_LENGTH, $lengths['name']);
            $position = $next;
        }

        return count($names) === $count ? $names : null;
    }

    /**
     * @param  resource  $handle
     */
    private static function bytes($handle, int $offset, int $length): string
    {
        return $length === 0 ? '' : (string) stream_get_contents($handle, $length, $offset);
    }

    /**
     * 決まった長さの数の並び。長さが足りることは、呼ぶ側が先に確かめる
     *
     * @return array<string, int>
     */
    private static function fields(string $format, string $bytes, int $offset): array
    {
        $fields = [];
        foreach (unpack($format, $bytes, $offset) ?: [] as $name => $value) {
            $fields[(string) $name] = is_int($value) ? $value : throw new LogicException("数でない欄を読もうとした: {$name}");
        }

        return $fields;
    }
}

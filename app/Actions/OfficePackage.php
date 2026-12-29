<?php

namespace App\Actions;

/**
 * Office の文書（.xlsx など。中身は zip）に入っている部品の名前。何の文書かを、決まった部品があるかで見分けるために使う。
 *
 * PHP の fileinfo には頼らない。前のほうの部品の名前しか見ないので、独自のプロパティ（docProps/custom.xml）やディレクトリの項目が先に並ぶだけで、
 * 正しい文書でも種類が分からない（application/octet-stream）と答える。
 * 名前の大文字と小文字・区切りの向き・先頭の区切りの違いは、Office が同じ部品として開きうるので、区別しない
 */
final readonly class OfficePackage
{
    /** どの Office の文書にもある、部品の種類の一覧 */
    private const CONTENT_TYPES = '[content_types].xml';

    /**
     * @param  list<string>  $parts  そろえた名前
     */
    private function __construct(private array $parts) {}

    /**
     * 先頭が zip でない・目次を確かめられない（ZipPartNames）・部品の種類の一覧が無い、のどれかなら null
     */
    public static function read(string $path): ?self
    {
        if (file_get_contents($path, length: 4) !== "PK\x03\x04") {
            return null;
        }

        $package = new self(array_map(self::normalize(...), ZipPartNames::read($path) ?? []));

        return $package->has(self::CONTENT_TYPES) ? $package : null;
    }

    public function has(string $part): bool
    {
        return in_array(self::normalize($part), $this->parts, true);
    }

    /**
     * ディレクトリ（末尾は /）の中に部品があるか。ディレクトリの項目だけなら false
     */
    public function hasInside(string $directory): bool
    {
        $directory = self::normalize($directory);

        return array_filter($this->parts, fn (string $part): bool => str_starts_with($part, $directory) && $part !== $directory) !== [];
    }

    private static function normalize(string $name): string
    {
        return ltrim(strtolower(str_replace('\\', '/', $name)), '/');
    }
}

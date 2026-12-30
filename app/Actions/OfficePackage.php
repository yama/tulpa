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

    /** Excel のブックの本体。Excel のほか、LibreOffice などの .xlsx もこの名前 */
    private const WORKBOOK = 'xl/workbook.xml';

    /** バイナリ形式の Excel（.xlsb）の本体 */
    private const BINARY_WORKBOOK = 'xl/workbook.bin';

    /** Excel のマクロの部品。VBA の本体と、Excel 4.0 のマクロのシートを入れるディレクトリ */
    private const WORKBOOK_VBA = 'xl/vbaProject.bin';

    private const MACRO_SHEETS = 'xl/macrosheets/';

    /** Word の文書の本体。ブラウザ版の Word などは、番号の付いた名前（document2.xml）で書くことがある */
    private const DOCUMENT = '#\Aword/document\d*\.xml\z#';

    /** Word のマクロの部品。VBA の本体と、その情報 */
    private const DOCUMENT_VBA = ['word/vbaProject.bin', 'word/vbaData.xml'];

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

    /**
     * Excel のブック（.xlsx の形）か。バイナリ形式の Excel（.xlsb）は除く
     */
    public function isWorkbook(): bool
    {
        return $this->has(self::WORKBOOK) && ! $this->has(self::BINARY_WORKBOOK) && ! $this->hasInside('word/') && ! $this->hasInside('ppt/');
    }

    /**
     * Excel のマクロの部品があるか
     */
    public function hasWorkbookMacro(): bool
    {
        return $this->has(self::WORKBOOK_VBA) || $this->hasInside(self::MACRO_SHEETS);
    }

    /**
     * Word の文書か（ExecPlan 031 U3）
     */
    public function isDocument(): bool
    {
        return preg_grep(self::DOCUMENT, $this->parts) !== [] && ! $this->hasInside('xl/') && ! $this->hasInside('ppt/');
    }

    /**
     * Word のマクロの部品があるか
     */
    public function hasDocumentMacro(): bool
    {
        return array_filter(self::DOCUMENT_VBA, $this->has(...)) !== [];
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

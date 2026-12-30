<?php

namespace Tests\Support;

use App\Models\WorkReportFile;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;

/**
 * 現場指定のファイルのテストで送るファイル（ExecPlan 022）。中身はテストの中で組み、実際の現場の様式も、PHP の zip の拡張機能も使わない。
 *
 * UploadedFile::fake() は使わない。種類を名前から答えるので、中身を見る検査（App\Actions\WorkReportUpload）が、確かめないまま通ってしまう
 */
final class WorkReportUploads
{
    /** .xlsx の部品の並び。種類を書いた部品（[Content_Types].xml）が先頭か末尾か */
    public const TYPES_FIRST = 'first';

    public const TYPES_LAST = 'last';

    /** zip の部品の圧縮の方法（無圧縮と、gzdeflate() の DEFLATE） */
    private const ZIP_STORED = 0;

    private const ZIP_DEFLATED = 8;

    /**
     * $claimedType と申告して送るファイル
     */
    public static function upload(string $name, string $content, string $claimedType = 'application/octet-stream'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'work-report-');
        if ($path === false || file_put_contents($path, $content) !== strlen($content)) {
            throw new RuntimeException('一時ファイルを作れない');
        }
        register_shutdown_function(fn (): bool => ! is_file($path) || unlink($path));

        return new UploadedFile($path, $name, $claimedType, null, true);
    }

    /**
     * PDF の中身。$bytes を渡すと、その大きさまで埋める
     */
    public static function pdf(int $bytes = 0): string
    {
        return str_pad("%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n", $bytes, "\n");
    }

    /**
     * Excel（.xlsx）の中身。シートの中身は空
     *
     * @param  self::TYPES_*  $types  種類を書いた部品の場所
     * @param  array<string, string>  $extra  足すか差し替える部品（マクロの部品や、セルに文字のあるシート。ExecPlan 025 U3）
     */
    public static function xlsx(string $types = self::TYPES_FIRST, array $extra = [], bool $compress = false): string
    {
        $contentTypes = ['[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>'];
        $parts = [
            '_rels/.rels' => '<Relationships/>',
            'docProps/app.xml' => '<Properties/>',
            'xl/workbook.xml' => '<workbook/>',
            'xl/worksheets/sheet1.xml' => '<worksheet/>',
            ...$extra,
        ];

        return self::zip($types === self::TYPES_FIRST ? [...$contentTypes, ...$parts] : [...$parts, ...$contentTypes], $compress);
    }

    /**
     * Word（.docx）の中身
     */
    public static function docx(): string
    {
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            '_rels/.rels' => '<Relationships/>',
            'word/document.xml' => '<document/>',
        ]);
    }

    /**
     * OLE の入れ物。パスワード付きの Excel と、古い形式の Excel（.xls）は、この形になる。最初の512バイトに、版・区画の大きさ・表の場所が並ぶ
     */
    public static function ole(): string
    {
        $header = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 16)
            .pack('vvvvv', 0x3E, 3, 0xFFFE, 9, 6).str_repeat("\0", 10)
            .pack('VVVVVVVV', 1, 1, 0, 4096, 0xFFFFFFFE, 0, 0xFFFFFFFE, 0);

        return str_pad(str_pad($header, 512, "\xFF"), 1536, "\0");
    }

    /**
     * 部品を渡した順に並べた zip。$compress を渡さなければ、圧縮しない
     *
     * @param  array<string, string>  $parts  部品の名前 => 中身
     */
    public static function zip(array $parts, bool $compress = false): string
    {
        $body = '';
        $directory = '';
        foreach ($parts as $name => $content) {
            // 版・印・圧縮の方法・時刻・日付・検査の値・圧縮後と前の大きさ・名前の長さ・追加の欄の長さ
            $data = $compress ? (string) gzdeflate($content) : $content;
            $header = pack('vvvvvVVVvv', 20, 0, $compress ? self::ZIP_DEFLATED : self::ZIP_STORED, 0, 0x5A21, crc32($content), strlen($data), strlen($content), strlen($name), 0);
            $directory .= "PK\x01\x02".pack('v', 20).$header.pack('vvvVV', 0, 0, 0, 0, strlen($body)).$name;
            $body .= "PK\x03\x04".$header.$name.$data;
        }

        return $body.$directory."PK\x05\x06".pack('vvvvVVv', 0, 0, count($parts), count($parts), strlen($directory), strlen($body), 0);
    }

    /**
     * 置き場所（現場指定のファイルと、登録フォームの添付で同じディスク）を、4バイトまでしか書けない状態にする。消すことはできる。
     * 残ったファイルを確かめるための、本物の置き場所を返す
     */
    public static function cutOffDisk(): Filesystem
    {
        $real = Storage::disk(WorkReportFile::DISK);
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturnUsing(fn (string $directory, UploadedFile $file, string $name): string|bool => $real->put("{$directory}/{$name}", '%PDF'));
        $disk->shouldReceive('size')->andReturn(4);
        $disk->shouldReceive('delete')->once()->andReturnUsing(fn (string $path): bool => $real->delete($path));
        $disk->shouldReceive('path')->andReturnUsing(fn (string $path): string => $real->path($path));
        Storage::set(WorkReportFile::DISK, $disk);

        return $real;
    }

    /**
     * ファイルのディスクのルートを、ファイルの下（ディレクトリを作れない場所）にし、次に使うときに作り直させる
     */
    public static function breakDisk(): void
    {
        config(['filesystems.disks.'.WorkReportFile::DISK.'.root' => base_path('composer.json').'/private']);
        Storage::forgetDisk(WorkReportFile::DISK);
    }
}

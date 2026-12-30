<?php

namespace Tests\Support;

use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * 見込みエンジニアに添えられたファイルを、行とディスクの両方に作る（ExecPlan 031 U1）。ディスクは、呼ぶ側が先に Storage::fake() にする
 */
final class EngineerLeadFiles
{
    /**
     * 300KB の PDF の中身。途中に HTML を含む
     */
    public static function content(): string
    {
        return str_pad("%PDF-1.4\n<html><script>alert(1)</script></html>\n%%EOF\n", 300 * 1024, "\n");
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function attach(EngineerLead $lead, array $attributes = [], ?string $content = null): EngineerLeadFile
    {
        $content ??= self::content();
        $file = EngineerLeadFile::factory()->for($lead)->createOne([...$attributes, 'size' => strlen($content)]);
        if (! Storage::disk(EngineerLeadFile::DISK)->put($file->path, $content)) {
            throw new RuntimeException('テストのファイルを置けない');
        }

        return $file;
    }
}

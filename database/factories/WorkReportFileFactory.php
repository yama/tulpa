<?php

namespace Database\Factories;

use App\Enums\WorkReportFileType;
use App\Models\WorkReportFile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * 操作（app/Actions）を通さずに行を作るテスト用の道具。ディスクにファイルは置かない
 *
 * @extends Factory<WorkReportFile>
 */
class WorkReportFileFactory extends Factory
{
    /**
     * モデルの既定の状態
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => '稼働報告.pdf',
            'path' => WorkReportFile::DIRECTORY.'/'.Str::random(40).'.pdf',
            'type' => WorkReportFileType::Pdf,
            'size' => 1024,
        ];
    }
}

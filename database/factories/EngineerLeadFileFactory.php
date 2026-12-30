<?php

namespace Database\Factories;

use App\Enums\EngineerLeadFileType;
use App\Models\EngineerLead;
use App\Models\EngineerLeadFile;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * 操作（app/Actions）を通さずに行を作るテスト用の道具。ディスクにファイルは置かない（置くのは tests/Support/EngineerLeadFiles）
 *
 * @extends Factory<EngineerLeadFile>
 */
class EngineerLeadFileFactory extends Factory
{
    /**
     * モデルの既定の状態
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'engineer_lead_id' => EngineerLead::factory(),
            'name' => '職務経歴書.pdf',
            'path' => EngineerLeadFile::DIRECTORY.'/'.Str::random(40).'.pdf',
            'type' => EngineerLeadFileType::Pdf,
            'size' => 1024,
        ];
    }
}

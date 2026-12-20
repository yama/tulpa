<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * 開発・テスト用のデータを作る Seeder の土台
 */
abstract class DevelopmentSeeder extends Seeder
{
    /**
     * local・testing 以外の環境なら例外で止める。何かを作る前に呼ぶ
     */
    protected function ensureDevelopmentEnvironment(string $subject): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException("{$subject}は、APP_ENV が local か testing のときだけ作る（今は「".app()->environment().'」）');
        }
    }
}

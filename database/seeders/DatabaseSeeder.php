<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * アプリの DB に初期データを入れる（開発・テスト用。本番ではどの Seeder も例外で止める）
     */
    public function run(): void
    {
        $this->call([
            DevelopmentUserSeeder::class,
            DevelopmentEngineerSeeder::class,
            DevelopmentClientSeeder::class,
        ]);
    }
}

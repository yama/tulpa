<?php

namespace Tests\Fixtures\Arch\Clean\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Tests\Fixtures\Arch\Clean\Enums\PostStatus;

/**
 * 対照: どの規則にも違反しないモデル（tests/Arch/ArchRulesFixtureTest.php が、同じコマンドで規則が通ることを確かめる）
 *
 * Model と SoftDeletes が持つ boot・$dispatchesEvents（空）は違反にしない。
 */
class Post extends Model
{
    use SoftDeletes;

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PostStatus::class,
        ];
    }
}

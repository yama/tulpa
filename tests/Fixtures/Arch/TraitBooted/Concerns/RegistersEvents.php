<?php

namespace Tests\Fixtures\Arch\TraitBooted\Concerns;

// トレイト経由の booted の違反のフィクスチャが使うトレイト
trait RegistersEvents
{
    protected static function booted(): void
    {
        //
    }
}

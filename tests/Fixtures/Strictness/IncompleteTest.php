<?php

use PHPUnit\Framework\Assert;

// 未完了のフィクスチャ（Feature の StrictnessTest が別プロセスで実行し、非ゼロで終わることを確かめる）

test('フィクスチャが未完了', function () {
    Assert::markTestIncomplete('fixture: incomplete');
});

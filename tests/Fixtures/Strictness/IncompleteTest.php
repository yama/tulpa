<?php

use PHPUnit\Framework\Assert;

// 未完了のフィクスチャ（Feature の StrictnessTest が別プロセスで実行し、非ゼロで終わることを確かめる）

test('fixture is incomplete', function () {
    Assert::markTestIncomplete('fixture: incomplete');
});

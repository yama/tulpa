<?php

// 対照: 同じコマンド・同じ phpunit.xml で通るフィクスチャ（Feature の StrictnessTest が別プロセスで実行する）

test('fixture passes', function () {
    expect(true)->toBeTrue();
});

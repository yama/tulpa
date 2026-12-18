<?php

// スキップするだけのフィクスチャ（Feature の StrictnessTest が別プロセスで実行し、非ゼロで終わることを確かめる）

test('fixture is skipped', function () {
    expect(true)->toBeTrue();
})->skip('fixture: skip');

<?php

// @ で抑えた E_USER_WARNING の警告のフィクスチャ（Feature の StrictnessTest が別プロセスで実行し、非ゼロで終わることを確かめる）

test('フィクスチャが抑えた警告を出す', function () {
    @trigger_error('フィクスチャの警告', E_USER_WARNING);

    expect(true)->toBeTrue();
});

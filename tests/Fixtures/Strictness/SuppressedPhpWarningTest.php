<?php

// @ で抑えた PHP の警告（E_WARNING。無いファイルの読み込み）のフィクスチャ（Feature の StrictnessTest が別プロセスで実行し、非ゼロで終わることを確かめる）

test('フィクスチャが抑えた PHP の警告を出す', function () {
    @file_get_contents(__DIR__.'/no-such-file');

    expect(true)->toBeTrue();
});

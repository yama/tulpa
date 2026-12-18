<?php

use function Pest\Laravel\get;

test('トップページが 200 を返す', function () {
    get('/')->assertStatus(200);
});

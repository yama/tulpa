<?php

use Tests\Support\HostingEnvDefaults;

// .env.example の既定値が共有ホスティングで動く値であること（Queue は sync・Cache は file・Session は file か database・
// Broadcast は log か null）を検査する。検査そのものが許可外を落とすことを tests/Fixtures/env/ で確かめる。

/**
 * @param  list<string>  $violations
 * @return list<string> 違反のあったキー（重複を除き、並べ替えたもの）
 */
function violatedKeys(array $violations): array
{
    $keys = array_values(array_unique(array_map(
        fn (string $v): string => explode(':', $v, 2)[0],
        $violations,
    )));
    sort($keys);

    return $keys;
}

test('.env.example has only allowed shared hosting defaults', function () {
    expect(HostingEnvDefaults::violations(base_path('.env.example')))->toBe([]);
});

test('the checker accepts the other allowed values', function () {
    expect(HostingEnvDefaults::violations(base_path('tests/Fixtures/env/allowed-alternatives.env')))->toBe([]);
});

test('the checker rejects a fixture for every target key', function (string $fixture, array $expectedKeys, int $expectedCount) {
    $violations = HostingEnvDefaults::violations(base_path("tests/Fixtures/env/{$fixture}"));

    expect(violatedKeys($violations))->toBe($expectedKeys)
        ->and($violations)->toHaveCount($expectedCount);
})->with([
    // 許可外の値（Laravel が知っているドライバ）
    'disallowed values' => ['disallowed-values.env', ['BROADCAST_CONNECTION', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'], 4],
    // キーが無い
    'missing keys' => ['missing-keys.env', ['BROADCAST_CONNECTION', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'], 4],
    // 未知の値・空・大文字小文字の違い・引用符付き
    'unknown values' => ['unknown-values.env', ['BROADCAST_CONNECTION', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'], 4],
    // export・= の前後の空白・行末コメント・2回目の定義・対象外のキーの redis
    'other forms' => ['other-forms.env', ['APP_MAINTENANCE_STORE', 'BROADCAST_CONNECTION', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'], 5],
]);

test('the checker reports each key once per reason', function () {
    $violations = HostingEnvDefaults::violations(base_path('tests/Fixtures/env/missing-keys.env'));

    expect($violations)->toBe([
        'QUEUE_CONNECTION: キーが無い',
        'CACHE_STORE: キーが無い',
        'SESSION_DRIVER: キーが無い',
        'BROADCAST_CONNECTION: キーが無い',
    ]);
});

test('the checker fails on a missing file', function () {
    expect(HostingEnvDefaults::violations(base_path('tests/Fixtures/env/no-such-file.env')))->toHaveCount(1);
});

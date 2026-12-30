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

test('.env.example の既定値が共有ホスティングで許可した値だけ', function () {
    expect(HostingEnvDefaults::violations(base_path('.env.example')))->toBe([]);
});

test('検査が他の許可した値も通す', function () {
    expect(HostingEnvDefaults::violations(base_path('tests/Fixtures/env/allowed-alternatives.env')))->toBe([]);
});

test('検査が対象のキーごとにフィクスチャの違反を落とす', function (string $fixture, array $expectedKeys, int $expectedCount) {
    $violations = HostingEnvDefaults::violations(base_path("tests/Fixtures/env/{$fixture}"));

    expect(violatedKeys($violations))->toBe($expectedKeys)
        ->and($violations)->toHaveCount($expectedCount);
})->with([
    // 許可外の値（Laravel が知っているドライバ）
    '許可外の値' => ['disallowed-values.env', ['BROADCAST_CONNECTION', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'], 4],
    // キーが無い
    'キーが無い' => ['missing-keys.env', ['BROADCAST_CONNECTION', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'], 4],
    // 未知の値・空・大文字小文字の違い・引用符付き
    '未知の値' => ['unknown-values.env', ['BROADCAST_CONNECTION', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'], 4],
    // export・= の前後の空白・行末コメント・2回目の定義・対象外のキーの redis
    'その他の書き方' => ['other-forms.env', ['APP_MAINTENANCE_STORE', 'BROADCAST_CONNECTION', 'CACHE_STORE', 'QUEUE_CONNECTION', 'SESSION_DRIVER'], 5],
]);

test('検査が違反をキーと理由ごとに1回だけ報告する', function () {
    $violations = HostingEnvDefaults::violations(base_path('tests/Fixtures/env/missing-keys.env'));

    expect($violations)->toBe([
        'QUEUE_CONNECTION: キーが無い',
        'CACHE_STORE: キーが無い',
        'SESSION_DRIVER: キーが無い',
        'BROADCAST_CONNECTION: キーが無い',
    ]);
});

test('ファイルが無ければ検査が違反にする', function () {
    expect(HostingEnvDefaults::violations(base_path('tests/Fixtures/env/no-such-file.env')))->toHaveCount(1);
});

test('.env.example の MAIL_MAILER は log で、1行だけ（写しただけの環境から、メールを外へ送らない）', function () {
    preg_match_all('/^[ \t]*(?:export[ \t]+)?MAIL_MAILER[ \t]*=.*$/m', (string) file_get_contents(base_path('.env.example')), $lines);

    expect($lines[0])->toBe(['MAIL_MAILER=log']);
});

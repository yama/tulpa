<?php

use App\Exceptions\FirstOwnerPassphraseUnavailableException;
use App\Http\Controllers\Auth\FirstOwnerController;
use App\Services\FirstOwnerPassphrase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\RepositoryFiles;

use function Pest\Laravel\get;

uses(RefreshDatabase::class);

// 導入ガイドの「最初のオーナーを作る」と「端末を使えないサーバーで始める」が、実物と合い、要ることを落としていないこと（ExecPlan 043 U2）

/**
 * 見出しから、同じ深さかそれより上の次の見出しまで。見出しがちょうど1つ無ければ失敗にする
 */
function firstOwnerGuide(string $heading): string
{
    $parts = explode("\n{$heading}\n", RepositoryFiles::contents('docs/setup/installation.md'));
    expect($parts)->toHaveCount(2, "「{$heading}」がちょうど1つ無い");
    $level = strspn($heading, '#');

    return preg_split("/\n#{1,{$level}} /", $parts[1])[0] ?? '';
}

/**
 * $texts が、この順に出る
 *
 * @param  list<string>  $texts
 */
function expectInOrder(string $section, array $texts): void
{
    $from = 0;
    foreach ($texts as $text) {
        $at = strpos($section, $text, $from);
        expect($at)->not->toBeFalse("「{$text}」が、この順に無い");
        $from = (int) $at + strlen($text);
    }
}

/**
 * 「画面から作れないとき」の表。困ったこと => すること
 *
 * @return array<string, string>
 */
function firstOwnerTroubles(): array
{
    preg_match_all('/^\| (.+?) \| (.+) \|$/m', firstOwnerGuide('#### 画面から作れないとき'), $rows);

    return array_combine($rows[1], $rows[2]);
}

test('[043 U2-1] 画面から作る手順が、転送の確かめ、https の URL、合言葉のファイル、写す、消える、の順にある', function () {
    $url = 'https://tulpa.example.com'.route('first-owner.create', absolute: false);

    expectInOrder(firstOwnerGuide('#### 画面から作る'), [
        "\n1. ", '`http://` で始まる自分の URL を開き、`https://` へ転送されることを見る',
        "\n2. ", "`{$url}` を開く", '必ず `https://` で開く',
        "\n3. ", FirstOwnerPassphrase::PATH, 'SFTP か FTPS', '`https://` で開く管理画面のファイルマネージャー', '**暗号化しない FTP は使わない。**',
        "\n4. ", '`合言葉: ` の後ろの英数字を写し、画面の「合言葉」に入れる',
        "\n5. ", '「オーナーを作る」を押す',
        'オーナーができると、合言葉のファイルは消え',
    ]);
    // 「最初のオーナーを作る」の中にある
    expect(firstOwnerGuide('### 最初のオーナーを作る'))->toContain(firstOwnerGuide('#### 画面から作る'));
});

test('[043 U2-1] ファイルの場所は、画面に出るものと、手順書に書いたものと、実際の置き場で同じ', function () {
    $find = function (string $text): array {
        preg_match_all('#[\w./-]*first-owner-passphrase[\w.]*#', $text, $paths);

        return array_values(array_unique($paths[0]));
    };

    $screen = $find((string) get('/first-owner')->assertOk()->getContent());
    $guide = $find(RepositoryFiles::contents('docs/setup/installation.md'));

    expect($screen)->toBe([FirstOwnerPassphrase::PATH])
        ->and($guide)->toBe($screen)
        ->and(base_path($guide[0]))->toBe(storage_path('app/first-owner-passphrase.php'));
});

test('[043 U2-2] 端末を使えないサーバーの節に、できないこと、代わりの手段、確かめていないことがある', function () {
    $section = firstOwnerGuide('## 端末を使えないサーバーで始める');

    expectInOrder($section, [
        'だけでは、端末なしで始められない。**',
        '| `vendor`', '手元の PC で作って、送る',
        '| `APP_KEY`', '手元の PC で `.env` に作って、送る',
        '| `migrate`', 'Cron で、1回だけ動かす',
        '**この手段は、実際のレンタルサーバーでは確かめていない。**',
        '### 始める手順',
        '### 端末を使わずに、新しい版にする', '新しい版にするときも、`migrate` が要る。',
    ]);
});

test('[043 U2-2] 始める手順は、公開の場所を先に確かめ、.env をその後に送り、表を作ってからオーナーを作る', function () {
    expectInOrder(firstOwnerGuide('### 始める手順'), [
        "\n1. ", '公開の場所を Tulpa の `public/` だけにする', '[公開する場所](#公開する場所)', 'この先へ進まない',
        "\n2. ", 'composer install --no-dev', 'php artisan key:generate',
        "\n3. ", 'チャットやメールで送らない',
        "\n4. ", '`.env` のほかを、全部サーバーへ送る',
        "\n5. ", '`/composer.json`', '`.env` を送らず、公開の場所を直す',
        "\n6. ", '`.env` を送り', '[公開する場所](#公開する場所)',
        "\n7. ", 'php artisan migrate --force > storage/logs/migrate.log 2>&1',
        "\n8. ", '`storage/logs/migrate.log` を開く', 'Cron の登録をすぐに外す',
        "\n9. ", '[画面から作る](#画面から作る)',
    ]);
});

test('[043 U2-2] 端末を使わない更新は、バックアップ、止める、送る、migrate と再開、の順', function () {
    expectInOrder(firstOwnerGuide('### 端末を使わずに、新しい版にする'), [
        '登録を外す', "\n1. ", '[バックアップ](#バックアップ)',
        "\n2. ", 'php artisan down --render="errors::503"',
        "\n3. ", 'composer install --no-dev', '[ファイルの入れ替え方](#ファイルの入れ替え方)',
        "\n4. ", 'php artisan migrate --force', '&& /usr/bin/php artisan view:clear ', '&& /usr/bin/php artisan up ',
        '同じ行をもう一度動かす', '[前の版に戻す](#前の版に戻す)',
        "\n5. ", 'Application is now live', '「サーバーのエラー」と出たら', '[新しい版にするとき](#新しい版にするとき)',
    ]);
    expect(firstOwnerGuide('## 新しい版にするとき'))->toContain('](#端末を使わずに新しい版にする)');
});

test('[043 U2-2] 端末で行う更新も、migrate の後、画面を開く前に、前の版の画面を消す', function () {
    // ファイルの日時が古いまま置かれると、Laravel は画面を作り直さない
    expectInOrder(firstOwnerGuide('## 新しい版にするとき'), ["\nphp artisan migrate --force\n", "php artisan view:clear\n", "php artisan up\n"]);
});

test('[043 U2-2] ファイルの入れ替えは、進むときも戻すときも、3つだけを残して消してから送る', function () {
    $swap = firstOwnerGuide('### ファイルの入れ替え方');
    preg_match_all('/^ +\| `([^`]+)` \|/m', $swap, $kept);

    expect($kept[1])->toBe(['storage', '.env', 'public']);
    expectInOrder($swap, ['バックアップを取ってあること', "\n1. ", 'の中のものを消す。**次の3つは消さない。**', "\n2. ", '`storage` と `.env` は送らない']);
    expectInOrder(firstOwnerGuide('## 新しい版にするとき'), ['php artisan down', '](#ファイルの入れ替え方)', 'composer install --no-dev', '「サーバーのエラー」と出たら']);
    expectInOrder(firstOwnerGuide('### 前の版に戻す'), [
        "\n1. ", 'php artisan down', "\n2. ", '](#ファイルの入れ替え方)', "\n3. ", '](#バックアップ)', '**DB は、空にしてから戻す。**', "\n4. ", '`Nothing to migrate`', '2 からやり直す',
    ]);
});

test('[043 U2-3] うまくいかないときの見方が、画面に出る文と合う', function () {
    $file = '（'.FirstOwnerPassphrase::PATH.'）';
    $shown = fn (FirstOwnerPassphraseUnavailableException $exception): string => '「'.str_replace($file, '（…）', $exception->getMessage()).'」';
    $expected = [
        '「'.__('Not Found').'」（404）' => ['オーナーが既にいる'],
        $shown(FirstOwnerPassphraseUnavailableException::notWritable()) => ['`storage` に書けない', '書ける権限に直し'],
        'SFTP や FTPS で読めない' => ['`https://` の管理画面のファイルマネージャーで読む', 'それでも読めない構成がある', '`php artisan tulpa:create-owner`', '端末も無ければ、画面からは作れない'],
        $shown(FirstOwnerPassphraseUnavailableException::unreadable()) => ['合言葉のファイルを消して、画面を開き直す'],
        '「'.FirstOwnerController::INSECURE.'」' => ['HTTPS で公開し', '`APP_URL`'],
        '「'.__('Server Error').'」' => ['DB の表がまだ無い', '`php artisan migrate --force`', 'オーナーはできていることがある。`/login` からログインを試す', '`storage/logs` に書けるようにする'],
    ];

    foreach ($expected as $trouble => $texts) {
        $found = array_filter(firstOwnerTroubles(), fn (string $key): bool => str_contains($key, $trouble), ARRAY_FILTER_USE_KEY);
        expect($found)->toHaveCount(1, "「{$trouble}」の行がちょうど1つ無い");
        foreach ($texts as $text) {
            expect((string) reset($found))->toContain($text);
        }
    }
});

test('[043 U2-4] 「まず動かす」のコマンドは増えず、番号の手順も無く、新しい節への案内は1行だけ', function () {
    $first = explode("\n### ", firstOwnerGuide('## まず動かす'))[0];
    preg_match_all('/^```bash\n(.*?)^```$/ms', $first, $blocks);

    expect(explode("\n", trim(implode('', $blocks[1]))))->toBe([
        'composer install --no-dev', 'cp .env.example .env',
        'php artisan key:generate', 'php artisan migrate --force', 'php artisan tulpa:create-owner',
    ]);
    expect($first)->not->toMatch('/^\d+\. /m');
    expect(preg_match_all('/^.*(?:端末を使えない|first-owner|画面から作る).*$/mu', $first))->toBe(1);
    expect($first)->toContain('](#端末を使えないサーバーで始める)');
    // この画面のための設定の項目は無い
    expect(RepositoryFiles::contents('.env.example'))->not->toMatch('/^#? ?\w*(?:OWNER|PASSPHRASE)\w*=/m');
});

test('[043 U2] 足した節のコマンドとリンクの先が、どれも実物にある', function () {
    $section = firstOwnerGuide('## 端末を使えないサーバーで始める').firstOwnerGuide('### 最初のオーナーを作る').firstOwnerGuide('## 新しい版にするとき');
    preg_match_all('/php artisan ([a-z:-]+)/', $section, $commands);
    preg_match_all('/\]\(#([^)]+)\)/', $section, $links);
    preg_match_all('/^#+ (.+)$/m', RepositoryFiles::contents('docs/setup/installation.md'), $headings);
    // GitHub の見出しのリンク: 記号を除き、空白を - にする
    $anchors = array_map(fn (string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N}ー _-]/u', '', mb_strtolower($heading))), $headings[1]);

    expect(array_values(array_unique($commands[1])))->toEqualCanonicalizing(['tulpa:create-owner', 'key:generate', 'migrate', 'down', 'view:clear', 'up']);
    expect(Artisan::all())->toHaveKeys($commands[1]);
    expect($links[1])->not->toBeEmpty();
    foreach ($links[1] as $link) {
        expect($anchors)->toContain($link);
    }
});

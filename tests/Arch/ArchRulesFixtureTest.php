<?php

use Tests\Support\ArchRules;
use Tests\Support\PestFixture;
use Tests\Support\PestFixtureResult;
use Tests\Support\RepositoryFiles;

// tests/Support/ArchRules.php の規則が、tests/Fixtures/Arch/ の違反のクラスで規則ごとに落ちることを確かめる（ExecPlan 006 U7）。
// 規則と名前空間を環境変数で渡し、tests/Fixtures/Arch/RuleTest.php を本番と同じ phpunit.xml の別プロセスの Pest で実行する。
// 対照として、同じコマンドで違反の無い名前空間（Clean）が 0 で終わることも確かめる（別の理由の失敗で通らないため）。
// 失敗は、終了コードに加えて、その規則のテストが落ちた行・その規則の失敗の文・違反のファイルの場所が出力にあることで確かめる。

const ARCH_FIXTURE_TEST = 'tests/Fixtures/Arch/RuleTest.php';

const ARCH_FIXTURE_CLEAN = 'Clean';

/**
 * 違反のフィクスチャ（tests/Fixtures/Arch/<名前>/）と、それが破る規則・規則の失敗の文。
 * 失敗の文は Pest が出力の幅で切り詰めることがあるので、先頭の短い部分だけを見る。
 */
const ARCH_VIOLATIONS = [
    'Redis のファサード' => ['RedisFacade', ArchRules::REDIS, 'not to use Redis directly'],
    'Redis のファサードの as の別名' => ['RedisImportAlias', ArchRules::REDIS, 'not to use Redis directly'],
    'use したグローバルの Redis' => ['RedisGlobalImport', ArchRules::REDIS, 'not to use Redis directly'],
    '完全修飾のグローバルの \\Redis' => ['RedisGlobalQualified', ArchRules::REDIS, 'not to use Redis directly'],
    'グローバルの \\RedisCluster' => ['RedisCluster', ArchRules::REDIS, 'not to use Redis directly'],
    'Redis の契約' => ['RedisContract', ArchRules::REDIS, 'not to use Redis directly'],
    'Illuminate\\Redis の名前空間' => ['RedisManager', ArchRules::REDIS, 'not to use Redis directly'],
    'キャッシュの RedisStore' => ['RedisStore', ArchRules::REDIS, 'not to use Redis directly'],
    'boot の上書き' => ['ModelBoot', ArchRules::MODEL_BOOT_HOOKS, 'not to declare model boot hooks'],
    'booting' => ['ModelBooting', ArchRules::MODEL_BOOT_HOOKS, 'not to declare model boot hooks'],
    'booted でのイベントの登録' => ['ModelBooted', ArchRules::MODEL_BOOT_HOOKS, 'not to declare model boot hooks'],
    'トレイトから取り込んだ booted' => ['TraitBooted', ArchRules::MODEL_BOOT_HOOKS, 'not to declare model boot hooks'],
    '$dispatchesEvents' => ['DispatchesEvents', ArchRules::MODEL_EVENT_PROPERTIES, 'not to fill model event properties'],
    '$observables' => ['Observables', ArchRules::MODEL_EVENT_PROPERTIES, 'not to fill model event properties'],
    '#[ObservedBy]' => ['ObservedBy', ArchRules::EVENT_ATTRIBUTES, 'not to use model event attributes'],
    '完全修飾の #[ObservedBy]' => ['ObservedByQualified', ArchRules::EVENT_ATTRIBUTES, 'not to use model event attributes'],
    '#[Boot]' => ['BootAttribute', ArchRules::EVENT_ATTRIBUTES, 'not to use model event attributes'],
    '#[Initialize]' => ['InitializeAttribute', ArchRules::EVENT_ATTRIBUTES, 'not to use model event attributes'],
    'observe でのオブザーバーの登録' => ['ObserverRegistration', ArchRules::EVENT_REGISTRATION, 'not to register model events or observers'],
    'モデルの外での静的なイベントの登録' => ['StaticEventRegistration', ArchRules::EVENT_REGISTRATION, 'not to register model events or observers'],
    'booted の中の静的なイベントの登録' => ['ModelBooted', ArchRules::EVENT_REGISTRATION, 'not to register model events or observers'],
    'whenBooted での起動後の処理の登録' => ['WhenBooted', ArchRules::EVENT_REGISTRATION, 'not to register model events or observers'],
    'Enums の外の Enum' => ['EnumOutside', ArchRules::ENUMS, 'not to be enum'],
    'Enums で始まる別の名前空間の Enum' => ['EnumNearEnums', ArchRules::ENUMS, 'not to be enum'],
];

/** 規則を1つ、フィクスチャの名前空間に適用する */
function runArchFixture(string $rule, string $fixture): PestFixtureResult
{
    // 名前空間の綴りの誤りで、規則が何も読まずに通ることが無いよう、ディレクトリに PHP のファイルがあることを先に確かめる
    $directory = RepositoryFiles::path("tests/Fixtures/Arch/{$fixture}");
    expect(glob("{$directory}/*/*.php"))->not->toBe([], "{$directory} に PHP のファイルが無い");

    return PestFixture::run(ARCH_FIXTURE_TEST, [
        'ARCH_FIXTURE_RULE' => $rule,
        'ARCH_FIXTURE_NAMESPACE' => "Tests\\Fixtures\\Arch\\{$fixture}",
    ]);
}

test('同じコマンドで、違反の無い名前空間ではどの規則も通る', function (string $rule) {
    $result = runArchFixture($rule, ARCH_FIXTURE_CLEAN);
    $output = $result->output().$result->errorOutput();

    expect($result->exitCode())->toBe(0, $output)
        ->and($output)->toMatch('/^\s*✓ '.preg_quote($rule, '/').'\s/mu')
        ->and($output)->toMatch('/^\s*Tests:\s+1 passed \(/m');
})->with(ArchRules::names());

test('違反のフィクスチャで、その規則が落ちる', function (string $fixture, string $rule, string $message) {
    $result = runArchFixture($rule, $fixture);
    $output = $result->output().$result->errorOutput();

    expect($result->exitCode())->not->toBe(0, $output)
        ->and($output)->toMatch('/^\s*⨯ '.preg_quote($rule, '/').'\s/mu')
        ->and($output)->toContain($message)
        // 違反の場所: Targeted の規則はファイルのパス、toUse の規則は名前空間を出す
        ->and($output)->toMatch('#tests/Fixtures/Arch/'.preg_quote($fixture, '#').'/|\'Tests\\\\Fixtures\\\\Arch\\\\'.preg_quote($fixture, '#').'\'#')
        ->and($output)->toMatch('/^\s*Tests:\s+1 failed \(/m');
})->with(ARCH_VIOLATIONS);

test('どの規則にも違反のフィクスチャがある', function () {
    $covered = array_unique(array_column(ARCH_VIOLATIONS, 1));
    sort($covered);
    $rules = ArchRules::names();
    sort($rules);

    expect($covered)->toBe($rules);
});

test('知らない規則の名前は失敗する', function () {
    $result = runArchFixture('存在しない規則', ARCH_FIXTURE_CLEAN);
    $output = $result->output().$result->errorOutput();

    expect($result->exitCode())->not->toBe(0, $output)
        ->and($output)->toContain('知らない規則: 存在しない規則');
});

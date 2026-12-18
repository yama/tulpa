<?php

use Tests\Support\ArchRules;

// 規則を1つ、名前空間を1つ受け取って適用する（tests/Arch/ArchRulesFixtureTest.php が別プロセスの Pest で実行する）。
// 受け取りは環境変数 ARCH_FIXTURE_RULE（ArchRules の規則の名前）と ARCH_FIXTURE_NAMESPACE。無ければ失敗する。

$rule = getenv('ARCH_FIXTURE_RULE');
$namespace = getenv('ARCH_FIXTURE_NAMESPACE');
if (! is_string($rule) || $rule === '' || ! is_string($namespace) || $namespace === '') {
    throw new RuntimeException('ARCH_FIXTURE_RULE と ARCH_FIXTURE_NAMESPACE を渡す');
}

arch($rule, function () use ($rule, $namespace) {
    ArchRules::apply($rule, $namespace);
});

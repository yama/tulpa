<?php

use Illuminate\Database\Eloquent\Casts\AsEnumArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Fixtures\EnumCheck\FixtureStatus;
use Tests\Fixtures\EnumCheck\IntBackedStatus;
use Tests\Fixtures\EnumCheck\MixedCaseStatus;
use Tests\Fixtures\EnumCheck\NumericLikeStatus;
use Tests\Fixtures\EnumCheck\OtherFixtureStatus;
use Tests\Fixtures\EnumCheck\PureStatus;
use Tests\Fixtures\EnumCheck\QuotedStatus;
use Tests\Support\EnumCheckGate;

// Enum の列と DB の CHECK 制約の食い違いを止める品質ゲート（ExecPlan 014 U2、docs/architecture/data-model.md「7.1」、
// 本体は tests/Support/EnumCheckGate.php）。
// - 今の migration と Enum で食い違いが0件
// - 食い違いの種類 1〜5 のそれぞれで落ち、文が「7.1」を指すこと。種類 1〜3 は実 DB の使い捨ての表に張った制約でも落とす
// - 値の並びだけが違う制約では落ちないこと
// MySQL・MariaDB では DDL がトランザクションを確定させるので、RefreshDatabase を使わない（MigrationRollbackTest と同じ）。
// 使い捨ての表は finally で必ず消す（残るとゲートの本体が「期待に無い CHECK」として落とす）。
// 制約名はスキーマ全体で一意（MySQL）なので、アプリの制約（<表>_<列>_check）と重ならない表の名前にする

// テストのための表と列を cast したモデル（表は DB に無くてよい）
$model = function (string $table, array $casts): Model {
    /** @var array<string, string> $casts */
    $model = new class extends Model {};
    $model->setTable($table);
    $model->mergeCasts($casts);

    return $model;
};

// 使い捨ての表（enum_check_gate_fixtures.value を FixtureStatus で cast したとみなす）
$fixtureTable = 'enum_check_gate_fixtures';
$fixtureConstraint = 'enum_check_gate_fixtures_value_check';

// 使い捨ての表を作り、$constraints（制約名 → CHECK から後の定義）を張って、ゲートが読んだ食い違いを返す。
// value 列は $enum（既定は FixtureStatus）で cast したとみなす。表は必ず消す
$judgeFixtureTable = function (array $constraints, string $enum = FixtureStatus::class) use ($model, $fixtureTable): array {
    /** @var array<string, string> $constraints */
    Schema::dropIfExists($fixtureTable);
    try {
        Schema::create($fixtureTable, function (Blueprint $table) {
            $table->id();
            $table->string('value')->nullable();
            $table->integer('amount')->nullable();
        });
        foreach ($constraints as $name => $definition) {
            DB::statement("ALTER TABLE {$fixtureTable} ADD CONSTRAINT {$name} {$definition}");
        }

        $inspected = EnumCheckGate::inspectModels([$model($fixtureTable, ['value' => $enum])]);
        expect($inspected['problems'])->toBe([])
            ->and($inspected['columns'])->toHaveCount(1);

        $actual = EnumCheckGate::readConstraints([$fixtureTable]);
        expect($actual)->toHaveCount(count($constraints));

        return EnumCheckGate::compare($inspected['columns'], $actual, EnumCheckGate::probeClause(...));
    } finally {
        Schema::dropIfExists($fixtureTable);
    }
};

// 食い違いが1件で、その種類の印・「7.1」・$parts のすべてを文に含む
$expectOneProblem = function (array $problems, int $kind, array $parts): void {
    /** @var list<string> $problems */
    /** @var list<string> $parts */
    expect($problems)->toHaveCount(1);
    expect($problems[0])->toStartWith("[種類{$kind}]")
        ->toContain('docs/architecture/data-model.md「7.1」');
    foreach ($parts as $part) {
        expect($problems[0])->toContain($part);
    }
};

test('今の migration と Enum で、Enum の列と CHECK 制約が食い違わない', function () {
    try {
        // ほかのテストの残した表や制約でなく、migration だけが作ったスキーマを読む。migrate:fresh は migrations の表が
        // 無いと表を消さないので、先に db:wipe で消す
        expect(Artisan::call('db:wipe'))->toBe(0)
            ->and(Artisan::call('migrate'))->toBe(0);

        $result = EnumCheckGate::run();

        expect($result['problems'])->toBe([])
            ->and(array_map(fn (array $column): string => "{$column['table']}.{$column['column']}", $result['columns']))
            ->not->toBe([]);
    } finally {
        RefreshDatabaseState::$migrated = false;
    }
});

describe('実 DB の使い捨ての表', function () use ($judgeFixtureTable, $expectOneProblem, $fixtureTable, $fixtureConstraint) {
    test('期待どおりの制約なら、値の並びが違っても食い違わない', function (string $values) use ($judgeFixtureTable, $fixtureConstraint) {
        expect($judgeFixtureTable([$fixtureConstraint => "CHECK (CAST(value AS BINARY) IN ({$values}))"]))->toBe([]);
    })->with([
        'Enum の順' => "'first', 'second', 'third'",
        '逆の順' => "'third', 'second', 'first'",
        '空白の無い書き方' => "'second','third','first'",
    ]);

    test('数として読むと同じになる値（\'1\' と \'01\'）を含む Enum でも、値の並びだけが違うなら食い違わない', function (string $values) use ($judgeFixtureTable, $fixtureConstraint) {
        expect($judgeFixtureTable([$fixtureConstraint => "CHECK (CAST(value AS BINARY) IN ({$values}))"], NumericLikeStatus::class))->toBe([]);
    })->with([
        'Enum の順' => "'1', '01', 'a'",
        '逆の順' => "'a', '01', '1'",
    ]);

    test('種類1: 規約どおりの名前の制約が無い', function () use ($judgeFixtureTable, $expectOneProblem, $fixtureTable, $fixtureConstraint) {
        $expectOneProblem($judgeFixtureTable([]), 1, ["{$fixtureTable}.value", $fixtureConstraint]);
    });

    test('種類2: 制約の中身が期待と違う', function (string $check) use ($judgeFixtureTable, $expectOneProblem, $fixtureTable, $fixtureConstraint) {
        $expectOneProblem($judgeFixtureTable([$fixtureConstraint => "CHECK ({$check})"]), 2, ["{$fixtureTable}.value", $fixtureConstraint, '読んだ文: ', 'first']);
    })->with([
        '値が少ない' => "CAST(value AS BINARY) IN ('first', 'second')",
        '値が多い' => "CAST(value AS BINARY) IN ('first', 'second', 'third', 'fourth')",
        '値が違う' => "CAST(value AS BINARY) IN ('first', 'second', 'THIRD')",
        '値が重なる' => "CAST(value AS BINARY) IN ('first', 'second', 'third', 'first')",
        'バイト単位で比べない' => "value IN ('first', 'second', 'third')",
        '照合順序で比べる' => "value COLLATE utf8mb4_bin IN ('first', 'second', 'third')",
        'ほかの条件が付く' => "CAST(value AS BINARY) IN ('first', 'second', 'third') OR value IS NOT NULL",
        // 許容値は first と「second','third」の2つ。MariaDB はリテラルの中の引用符を \' と保存する
        '引用符を含む値' => "CAST(value AS BINARY) IN ('first', 'second'',''third')",
    ]);

    test('種類2: 強制されていない制約（NOT ENFORCED を張れる DB だけ。張れない DB では構文が拒否される）', function () use ($judgeFixtureTable, $expectOneProblem, $fixtureTable, $fixtureConstraint) {
        $check = "CHECK (CAST(value AS BINARY) IN ('first', 'second', 'third')) NOT ENFORCED";
        if (EnumCheckGate::supportsNotEnforced()) {
            $expectOneProblem($judgeFixtureTable([$fixtureConstraint => $check]), 2, ["{$fixtureTable}.value", $fixtureConstraint, 'NOT ENFORCED']);

            return;
        }

        // MariaDB には NOT ENFORCED の構文が無く、強制されていない制約を張れない（表を残したまま、制約が無いことも読む）
        Schema::dropIfExists($fixtureTable);
        try {
            Schema::create($fixtureTable, function (Blueprint $table) {
                $table->string('value')->nullable();
            });
            expect(fn () => DB::statement("ALTER TABLE {$fixtureTable} ADD CONSTRAINT {$fixtureConstraint} {$check}"))->toThrow(QueryException::class);
            expect(EnumCheckGate::readConstraints([$fixtureTable]))->toBe([]);
        } finally {
            Schema::dropIfExists($fixtureTable);
        }
    });

    test('種類3: 期待に無い CHECK 制約がある', function (string $name, string $check) use ($judgeFixtureTable, $expectOneProblem, $fixtureTable, $fixtureConstraint) {
        $problems = $judgeFixtureTable([
            $fixtureConstraint => "CHECK (CAST(value AS BINARY) IN ('first', 'second', 'third'))",
            $name => "CHECK ({$check})",
        ]);

        $expectOneProblem($problems, 3, [$fixtureTable, $name, '読んだ文: ']);
    })->with([
        'cast の無い列の制約' => ['enum_check_gate_fixtures_amount_check', 'amount > 0'],
        '規約に合わない名前' => ['enum_check_gate_fixtures_value_check2', "CAST(value AS BINARY) IN ('first', 'second', 'third')"],
        'Enum 以外の CHECK' => ['enum_check_gate_fixtures_range', 'amount BETWEEN 0 AND 100'],
    ]);
});

describe('フィクスチャの入力', function () use ($model, $expectOneProblem) {
    // DB が保存する文の書式を、両方の DB の実物（ExecPlan 014 の Artifacts and Notes）に合わせて作る
    $mysqlClause = function (string $column, array $values): string {
        /** @var list<string> $values */
        return "(cast(`{$column}` as char charset binary) in ("
            .implode(',', array_map(fn (string $value): string => "_utf8mb4\\'{$value}\\'", $values)).'))';
    };
    $mariadbClause = function (string $column, array $values): string {
        /** @var list<string> $values */
        return "cast(`{$column}` as char charset binary) in ("
            .implode(',', array_map(fn (string $value): string => "'{$value}'", $values)).')';
    };

    $column = ['table' => 'items', 'column' => 'status', 'enum' => FixtureStatus::class, 'values' => ['first', 'second', 'third'], 'constraint' => 'items_status_check'];
    $constraint = fn (string $clause, string $name = 'items_status_check', string $table = 'items', bool $enforced = true): array => ['table' => $table, 'name' => $name, 'clause' => $clause, 'enforced' => $enforced];

    /** @var array<string, Closure(string, list<string>): string> $formats */
    $formats = ['mysql' => $mysqlClause, 'mariadb' => $mariadbClause];

    dataset('DB の書式', [
        'MySQL' => ['mysql'],
        'MariaDB' => ['mariadb'],
    ]);

    test('値の並びだけが違うなら食い違わない', function (string $db) use ($formats, $column, $constraint) {
        $format = $formats[$db];
        foreach ([['first', 'second', 'third'], ['third', 'first', 'second']] as $values) {
            expect(EnumCheckGate::compare([$column], [$constraint($format('status', $values))], $format))->toBe([]);
        }

        // 数として読むと同じになる値（'1' と '01'）も、文字列として並べ替えて比べる
        $numericLike = ['table' => 'items', 'column' => 'status', 'enum' => NumericLikeStatus::class, 'values' => ['1', '01', 'a'], 'constraint' => 'items_status_check'];
        foreach ([['1', '01', 'a'], ['a', '01', '1'], ['01', 'a', '1']] as $values) {
            expect(EnumCheckGate::compare([$numericLike], [$constraint($format('status', $values))], $format))->toBe([]);
        }
        // 並べ替えを文字列にしても、値の違い（'1' と '01' の片方だけ・重なり）は食い違いのまま
        foreach ([['1', '1', 'a'], ['01', '01', 'a'], ['1', 'a']] as $values) {
            expect(EnumCheckGate::compare([$numericLike], [$constraint($format('status', $values))], $format))->toHaveCount(1);
        }
    })->with('DB の書式');

    test('種類1: 制約が無い・別の表にある', function (string $db) use ($formats, $column, $constraint, $expectOneProblem) {
        $format = $formats[$db];
        $expectOneProblem(EnumCheckGate::compare([$column], [], $format), 1, ['items.status', 'items_status_check']);

        $problems = EnumCheckGate::compare([$column], [$constraint($format('status', $column['values']), table: 'others')], $format);
        expect($problems)->toHaveCount(2)
            ->and($problems[0])->toStartWith('[種類1]')
            ->and($problems[1])->toStartWith('[種類3]')->toContain('others');
    })->with('DB の書式');

    test('種類2: 値の過不足・バイト単位で比べない形・接頭辞の違い・引用符を含む値・区切りの混在・強制されていない', function (string $db) use ($formats, $column, $constraint, $expectOneProblem) {
        $format = $formats[$db];
        $clauses = [
            $format('status', ['first', 'second']),
            $format('status', ['first', 'second', 'third', 'fourth']),
            $format('status', ['first', 'second', 'Third']),
            $format('state', ['first', 'second', 'third']),
            str_replace(' as char charset binary', '', $format('status', ['first', 'second', 'third'])),
            // 接続の文字コードの違う接頭辞（MySQL）・付かない DB に付いた接頭辞（MariaDB）
            str_contains($format('status', ['first']), '_utf8mb4')
                ? (preg_replace('/_utf8mb4/', '_latin1', $format('status', ['first', 'second', 'third']), 1) ?? throw new RuntimeException('置き換えに失敗した'))
                : str_replace("'first'", "_latin1'first'", $format('status', ['first', 'second', 'third'])),
            '',
            // 引用符を含む値（許容値は first と「second','third」の2つ）と、リテラルの区切りの書き方を混ぜた文。
            // 書き方は両方の DB の実物に合わせる（MySQL は区切りを \' 、中の引用符を \\\' と保存する。MariaDB は区切りを '、中の引用符を \' と保存する）
            ...($db === 'mysql'
                ? [
                    "(cast(`status` as char charset binary) in (_utf8mb4\\'first\\',_utf8mb4\\'second\\\\\\',\\\\\\'third\\'))",
                    "(cast(`status` as char charset binary) in (_utf8mb4\\'first\\',_utf8mb4'second',_utf8mb4\\'third\\'))",
                ]
                : [
                    "cast(`status` as char charset binary) in ('first','second\\',\\'third')",
                    "cast(`status` as char charset binary) in ('first',\\'second\\','third')",
                ]),
        ];
        foreach ($clauses as $clause) {
            $expectOneProblem(EnumCheckGate::compare([$column], [$constraint($clause)], $format), 2, ['items.status', 'items_status_check', "読んだ文: {$clause}"]);
        }

        $expectOneProblem(
            EnumCheckGate::compare([$column], [$constraint($format('status', $column['values']), enforced: false)], $format),
            2,
            ['items.status', 'NOT ENFORCED'],
        );
    })->with('DB の書式');

    test('種類3: 期待に無い CHECK 制約', function (string $db) use ($formats, $column, $constraint, $expectOneProblem) {
        $format = $formats[$db];
        $expected = $constraint($format('status', $column['values']));
        foreach ([
            $constraint('json_valid(`payload`)', 'payload'),
            $constraint('`amount` > 0', 'items_chk_1'),
            $constraint($format('kind', ['a']), 'items_kind_check'),
        ] as $extra) {
            $expectOneProblem(EnumCheckGate::compare([$column], [$expected, $extra], $format), 3, ['items', $extra['name'], "読んだ文: {$extra['clause']}"]);
        }

        $expectOneProblem(EnumCheckGate::compare([], [$expected], $format), 3, ['items_status_check']);
    })->with('DB の書式');

    test('Enum 以外の期待の制約は、文が同じなら通り、無い・中身が違う・強制されていない・別の表にあるなら落ちる', function (string $db) use ($formats, $column, $constraint, $expectOneProblem) {
        $format = $formats[$db];
        $status = $constraint($format('status', $column['values']));
        $target = ['table' => 'items', 'name' => 'items_target_check', 'clause' => '`amount` > 0'];
        $same = $constraint('`amount` > 0', 'items_target_check');

        expect(EnumCheckGate::compare([$column], [$status, $same], $format, [$target]))->toBe([]);
        $expectOneProblem(EnumCheckGate::compare([$column], [$status], $format, [$target]), 1, ['items', 'items_target_check', '`amount` > 0']);
        $expectOneProblem(EnumCheckGate::compare([$column], [$status, $constraint('`amount` > 1', 'items_target_check')], $format, [$target]), 2, ['items_target_check', '読んだ文: `amount` > 1']);
        $expectOneProblem(EnumCheckGate::compare([$column], [$status, [...$same, 'enforced' => false]], $format, [$target]), 2, ['items_target_check', '強制されていない']);
        // 別の表にあれば、無いことと、期待に無い制約があることの2つ
        expect(EnumCheckGate::compare([$column], [$status, [...$same, 'table' => 'others']], $format, [$target]))->toHaveCount(2);
    })->with('DB の書式');

    test('期待の文から値を読めなければ、比べずに例外にする', function () use ($column, $constraint) {
        expect(fn () => EnumCheckGate::compare([$column], [$constraint('x')], fn (): string => 'cast(`status` as binary) in (first,second,third)'))
            ->toThrow(RuntimeException::class, 'data-model.md「7.1」');
    });

    test('種類4: 対象を決められない cast と Enum', function (string $cast, string $part) use ($model, $expectOneProblem) {
        $inspected = EnumCheckGate::inspectModels([$model('items', ['status' => $cast])]);

        expect($inspected['columns'])->toBe([]);
        $expectOneProblem($inspected['problems'], 4, ['items.status', $part]);
    })->with([
        'int の BackedEnum' => [IntBackedStatus::class, 'int の BackedEnum'],
        '値を持たない Enum' => [PureStatus::class, '値を持たない Enum'],
        '英小文字でない値' => [MixedCaseStatus::class, "'Second'"],
        '引用符を含む値' => [QuotedStatus::class, "'it's'"],
        'Enum のコレクション' => [AsEnumCollection::of(FixtureStatus::class), 'Enum のコレクション'],
        'Enum の ArrayObject' => [AsEnumArrayObject::of(FixtureStatus::class), 'Enum のコレクション'],
        '引数の付いた Enum' => [FixtureStatus::class.':x', '引数の付いた Enum'],
    ]);

    test('種類4: 2つのモデルが同じ列を別の Enum で cast する', function () use ($model, $expectOneProblem) {
        $inspected = EnumCheckGate::inspectModels([
            $model('items', ['status' => FixtureStatus::class]),
            $model('items', ['status' => OtherFixtureStatus::class]),
        ]);

        $expectOneProblem($inspected['problems'], 4, ['items.status', FixtureStatus::class, OtherFixtureStatus::class]);
    });

    test('種類5: モデルを1つも読めない・Enum の列が0件', function () use ($model, $expectOneProblem) {
        $expectOneProblem(EnumCheckGate::inspectModels([])['problems'], 5, ['モデルを1つも読めない']);
        $expectOneProblem(EnumCheckGate::inspectModels([$model('items', ['amount' => 'integer', 'payload' => 'array'])])['problems'], 5, ['Enum の列が0件']);
    });

    test('文字列の BackedEnum の cast を対象の列にし、同じ Enum の重複を1つにまとめる', function () use ($model) {
        $inspected = EnumCheckGate::inspectModels([
            $model('items', ['status' => FixtureStatus::class, 'amount' => 'integer']),
            $model('items', ['status' => FixtureStatus::class]),
        ]);

        expect($inspected)->toBe([
            'columns' => [['table' => 'items', 'column' => 'status', 'enum' => FixtureStatus::class, 'values' => ['first', 'second', 'third'], 'constraint' => 'items_status_check']],
            'problems' => [],
        ]);
    });

    test('app/Models/ のモデルをすべて読む', function () {
        $files = glob(app_path('Models/*.php')) ?: [];

        expect($files)->not->toBe([])
            ->and(EnumCheckGate::appModels())->toHaveCount(count($files));
    });
});

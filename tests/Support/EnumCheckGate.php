<?php

namespace Tests\Support;

use BackedEnum;
use Illuminate\Database\Eloquent\Casts\AsEnumArrayObject;
use Illuminate\Database\Eloquent\Casts\AsEnumCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use RuntimeException;

/**
 * Enum の列と DB の CHECK 制約の食い違いを見つける品質ゲート（ExecPlan 014 U2、docs/architecture/data-model.md「7.1」）。
 *
 * - 対象の列: app/Models/ の下のモデルの casts() にある、文字列の BackedEnum の列。列を並べた登録表は持たない
 * - 期待の制約: 名前は <表>_<列>_check、式は CAST(<列> AS BINARY) IN (<今の Enum の値>)
 * - 突き合わせ: 期待の式を使い捨ての表に同じ接続で張り、DB 自身が保存した文（MySQL と MariaDB で書式が違う）を読み、
 *   実 DB の制約の文と比べる。値の並びだけの違いで落ちないよう、文の中の文字列リテラルを外した骨組みと、
 *   リテラルの値の並べ替えた一覧とを比べる（重複した値も食い違いにする）
 * - 実 DB の CHECK 制約のすべてを見て、期待に無いものは落とす（許可リスト）。Enum 以外の CHECK は OTHER_CHECKS に式を持ち、同じに比べる
 *
 * 食い違いの種類（ExecPlan 014 の Plan of Work U2 の 1〜5）は、文の先頭の「[種類N]」で示す。
 * Laravel の DB を使うので、Feature のテストからだけ使う（Arch のテストからは使わない）。
 *
 * @phpstan-type EnumColumn array{table: string, column: string, enum: string, values: list<string>, constraint: string}
 * @phpstan-type CheckConstraint array{table: string, name: string, clause: string, enforced: bool}
 * @phpstan-type OtherCheck array{table: string, name: string, clause: string}
 */
final class EnumCheckGate
{
    /** 食い違いの文が指す規則の場所 */
    public const RULE = 'docs/architecture/data-model.md「7.1」';

    /** 制約に書ける Enum の値（SQL の文字列にそのまま書ける形） */
    public const VALUE_PATTERN = '/\A[a-z0-9_]+\z/';

    /** 期待の制約を DB に正規化させる使い捨ての表（MySQL の制約名はスキーマ全体で一意なので、アプリの名前と重ねない） */
    public const PROBE_TABLE = 'enum_check_gate_probes';

    public const PROBE_CONSTRAINT = 'enum_check_gate_probes_expected_check';

    /**
     * Enum 以外の CHECK 制約（名前は <表>_<中身>_check）。式と、式を読むための使い捨ての表の列（文字列と整数）を持つ
     *
     * @var list<array{table: string, name: string, strings: list<string>, integers: list<string>, expression: string}>
     */
    public const OTHER_CHECKS = [
        // 招待の種類と、招待する相手の列の組（ExecPlan 024 U1、030 U1）
        [
            'table' => 'invitations',
            'name' => 'invitations_target_check',
            'strings' => ['type'],
            'integers' => ['client_contact_id', 'engineer_lead_id'],
            'expression' => "(CAST(type AS BINARY) = 'client_contact') = (client_contact_id IS NOT NULL) AND (engineer_lead_id IS NULL OR CAST(type AS BINARY) = 'engineer')",
        ],
        // 無効にできるのは、エージェントの行だけ（ExecPlan 032 U1）
        [
            'table' => 'users',
            'name' => 'users_deactivation_check',
            'strings' => ['role'],
            'integers' => ['is_active'],
            'expression' => "is_active = 1 OR CAST(role AS BINARY) = 'agent'",
        ],
        // 本人の補足は、本文が空なのと、消した日時があるのが、いつも一緒（ExecPlan 034 U4）
        [
            'table' => 'interview_supplements',
            'name' => 'interview_supplements_erasure_check',
            'strings' => ['content'],
            'integers' => ['erased_at'],
            'expression' => '(content IS NULL) = (erased_at IS NOT NULL)',
        ],
        // 本文を消した人があるのは、リンクから届いた文の本文を消したときだけで、そのときはいつもある（ExecPlan 036 U4）
        [
            'table' => 'interview_supplements',
            'name' => 'interview_supplements_eraser_check',
            'strings' => ['source'],
            'integers' => ['erased_by_user_id', 'erased_at'],
            'expression' => "(erased_by_user_id IS NOT NULL) = (CAST(source AS BINARY) = 'link' AND erased_at IS NOT NULL)",
        ],
    ];

    /** 表と列の名前として受け付ける形（SQL に埋め込むため） */
    private const IDENTIFIER_PATTERN = '/\A[a-z0-9_]+\z/';

    /**
     * CHECK の文の中の文字列リテラル。区切りの形は DB ごとに1つ（MariaDB は 'v'、MySQL の information_schema は \'v\'）で、
     * どちらを使うかは期待の文（同じ DB が保存した文）から決める。2つの形を両方受け付けると、MariaDB が値の中の引用符を
     * \' と保存した文（'second\',\'third' は値1つ）を、区切りの \' と読み違えて値を割ってしまう
     */
    private const QUOTED_LITERAL_PATTERN = "/'([^'\\\\]*)'/";

    private const ESCAPED_LITERAL_PATTERN = "/\\\\'([^'\\\\]*)\\\\'/";

    /**
     * 今の app/Models/ と実 DB を突き合わせる。
     *
     * @return array{columns: list<EnumColumn>, problems: list<string>}
     */
    public static function run(): array
    {
        $inspected = self::inspectModels(self::appModels());
        // 実 DB の制約は、期待を作る使い捨ての表を張る前に読む
        $actual = self::readConstraints();
        $others = array_map(fn (array $check): array => [
            'table' => $check['table'],
            'name' => $check['name'],
            'clause' => self::storedClause($check['strings'], $check['integers'], $check['expression']),
        ], self::OTHER_CHECKS);

        return [
            'columns' => $inspected['columns'],
            'problems' => [
                ...$inspected['problems'],
                ...self::compare($inspected['columns'], $actual, self::probeClause(...), $others),
            ],
        ];
    }

    /**
     * app/Models/ の下の PHP ファイルから、具象の Eloquent モデルを作る（抽象クラスとモデルでないクラスは読まない）。
     * ファイルの置き場から決まるクラスが無ければ例外（読めないファイルを黙って飛ばさない）。
     *
     * @return list<Model>
     */
    public static function appModels(): array
    {
        $models = [];
        foreach (RepositoryFiles::files('app/Models') as $file) {
            if (! str_ends_with($file, '.php')) {
                continue;
            }
            $class = 'App\\'.str_replace('/', '\\', substr($file, strlen('app/'), -strlen('.php')));
            if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
                throw new RuntimeException("{$file} から {$class} を読めない（".self::RULE.'）');
            }
            if (! is_subclass_of($class, Model::class) || (new ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $models[] = new $class;
        }

        return $models;
    }

    /**
     * モデルの cast から、ゲートの対象の Enum の列を求める。対象を決められない cast（種類 4）と空振り（種類 5）を食い違いにする。
     *
     * @param  list<Model>  $models
     * @return array{columns: list<EnumColumn>, problems: list<string>}
     */
    public static function inspectModels(array $models): array
    {
        if ($models === []) {
            return ['columns' => [], 'problems' => [self::problem(5, 'モデルを1つも読めない（app/Models/ の下に具象の Eloquent モデルが無い）')]];
        }

        /** @var array<string, EnumColumn> $columns */
        $columns = [];
        $problems = [];
        foreach ($models as $model) {
            $table = $model->getTable();
            foreach ($model->getCasts() as $column => $cast) {
                $where = $table.'.'.$column.'（'.$model::class.' の cast）';
                $found = self::castColumn($table, (string) $column, $cast, $where);
                if (is_string($found)) {
                    $problems[] = $found;

                    continue;
                }
                if ($found === null) {
                    continue;
                }

                $key = $found['table'].'.'.$found['column'];
                if (isset($columns[$key]) && $columns[$key]['enum'] !== $found['enum']) {
                    $problems[] = self::problem(4, "{$key}: 2つのモデルが別の Enum を cast している（{$columns[$key]['enum']} と {$found['enum']}）");

                    continue;
                }
                $columns[$key] = $found;
            }
        }

        if ($columns === [] && $problems === []) {
            $problems[] = self::problem(5, 'Enum の列が0件（モデル '.count($models).' 件の cast に文字列の BackedEnum が無い）');
        }

        return ['columns' => array_values($columns), 'problems' => $problems];
    }

    /**
     * cast を1つ読む。対象の列なら列、対象を決められなければ食い違いの文、Enum に関わらない cast なら null。
     *
     * @return EnumColumn|string|null
     */
    private static function castColumn(string $table, string $column, mixed $cast, string $where): array|string|null
    {
        if (! is_string($cast)) {
            return self::problem(4, "{$where}: 文字列でない cast（".get_debug_type($cast).'）');
        }

        $parts = explode(':', $cast, 2);
        $class = $parts[0];
        $arguments = $parts[1] ?? null;

        if (! enum_exists($class)) {
            $argumentIsEnum = $arguments !== null
                && array_filter(explode(',', $arguments), fn (string $argument): bool => enum_exists($argument)) !== [];
            if ($argumentIsEnum || is_a($class, AsEnumCollection::class, true) || is_a($class, AsEnumArrayObject::class, true)) {
                return self::problem(4, "{$where}: Enum のコレクションの cast（{$cast}）は対象にできない");
            }

            return null;
        }

        if ($arguments !== null) {
            return self::problem(4, "{$where}: 引数の付いた Enum の cast（{$cast}）は対象にできない");
        }
        if (! is_subclass_of($class, BackedEnum::class)) {
            return self::problem(4, "{$where}: 値を持たない Enum（{$class}）は対象にできない");
        }

        $values = [];
        foreach ($class::cases() as $case) {
            if (! is_string($case->value)) {
                return self::problem(4, "{$where}: int の BackedEnum（{$class}）は対象にできない");
            }
            if (preg_match(self::VALUE_PATTERN, $case->value) !== 1) {
                return self::problem(4, "{$where}: {$class} の値 '{$case->value}' が英小文字・数字・下線だけでない");
            }
            $values[] = $case->value;
        }
        if ($values === []) {
            return self::problem(4, "{$where}: {$class} に case が無い");
        }
        if (preg_match(self::IDENTIFIER_PATTERN, $table) !== 1 || preg_match(self::IDENTIFIER_PATTERN, $column) !== 1) {
            return self::problem(4, "{$where}: 表か列の名前が英小文字・数字・下線だけでない");
        }

        return ['table' => $table, 'column' => $column, 'enum' => $class, 'values' => $values, 'constraint' => "{$table}_{$column}_check"];
    }

    /**
     * 期待の制約と実 DB の CHECK 制約を両方向に突き合わせる（種類 1〜3）。
     *
     * @param  list<EnumColumn>  $columns
     * @param  list<CheckConstraint>  $actual
     * @param  callable(string, list<string>): string  $expectedClause  列と値から、DB が保存する期待の制約の文を作る
     * @param  list<OtherCheck>  $others  Enum 以外の期待の制約（文は DB が保存する形）
     * @return list<string>
     */
    public static function compare(array $columns, array $actual, callable $expectedClause, array $others = []): array
    {
        $problems = [];
        $matched = [];
        foreach ($columns as $column) {
            $where = "{$column['table']}.{$column['column']}（{$column['enum']}）";
            $found = null;
            foreach ($actual as $index => $constraint) {
                if ($constraint['table'] === $column['table'] && $constraint['name'] === $column['constraint']) {
                    $found = $index;
                    break;
                }
            }
            if ($found === null) {
                $problems[] = self::problem(1, "{$where}: 制約 {$column['constraint']} が無い（期待の式: ".self::expression($column['column'], $column['values']).'）');

                continue;
            }

            $matched[$found] = true;
            $constraint = $actual[$found];
            if (! $constraint['enforced']) {
                $problems[] = self::problem(2, "{$where}: 制約 {$column['constraint']} が強制されていない（NOT ENFORCED）。読んだ文: {$constraint['clause']}");

                continue;
            }

            $expected = $expectedClause($column['column'], $column['values']);
            if (! self::sameClause($expected, $constraint['clause'], $column['values'])) {
                $problems[] = self::problem(2, "{$where}: 制約 {$column['constraint']} の中身が期待と違う。読んだ文: {$constraint['clause']} 期待の文: {$expected}");
            }
        }

        foreach ($others as $other) {
            $found = array_find_key($actual, fn (array $constraint): bool => $constraint['table'] === $other['table'] && $constraint['name'] === $other['name']);
            if ($found === null) {
                $problems[] = self::problem(1, "{$other['table']}: 制約 {$other['name']} が無い（期待の文: {$other['clause']}）");

                continue;
            }

            $matched[$found] = true;
            if (! $actual[$found]['enforced'] || $actual[$found]['clause'] !== $other['clause']) {
                $problems[] = self::problem(2, "{$other['table']}: 制約 {$other['name']} の中身が期待と違うか、強制されていない。読んだ文: {$actual[$found]['clause']} 期待の文: {$other['clause']}");
            }
        }

        foreach ($actual as $index => $constraint) {
            if (! isset($matched[$index])) {
                $problems[] = self::problem(3, "{$constraint['table']}: 期待に無い CHECK 制約 {$constraint['name']}（Enum の cast の無い列・規約に合わない名前・Enum 以外の CHECK）。読んだ文: {$constraint['clause']}");
            }
        }

        return $problems;
    }

    /**
     * 実 DB の CHECK 制約の文が、期待の文と値の並びのほかは同じか。期待の文から値を読めなければ例外（比べ方の前提が崩れた）。
     *
     * @param  list<string>  $values
     */
    public static function sameClause(string $expected, string $actual, array $values): bool
    {
        $pattern = str_contains($expected, "\\'") ? self::ESCAPED_LITERAL_PATTERN : self::QUOTED_LITERAL_PATTERN;
        $expectedParts = self::splitLiterals($pattern, $expected);
        if ($expectedParts['values'] !== $values || self::hasQuoteOrBackslash($expectedParts['skeleton'])) {
            throw new RuntimeException("期待の制約の文から値を読めない（読んだ文: {$expected}、値: ".implode(', ', $values).'）。'.self::RULE);
        }
        $actualParts = self::splitLiterals($pattern, $actual);
        // 外し残した引用符か逆斜線は、期待と違う区切りか、値の中の引用符（値は英小文字・数字・下線だけなので期待に無い）
        if (self::hasQuoteOrBackslash($actualParts['skeleton'])) {
            return false;
        }

        $sortedExpected = $expectedParts['values'];
        $sortedActual = $actualParts['values'];
        // 文字列として並べる（既定の比べ方は '1' と '01' を数として同じ順位にし、並びだけの違いを食い違いにしてしまう）
        sort($sortedExpected, SORT_STRING);
        sort($sortedActual, SORT_STRING);

        return $expectedParts['skeleton'] === $actualParts['skeleton'] && $sortedExpected === $sortedActual;
    }

    /**
     * CHECK の文を、文字列リテラルを外した骨組みとリテラルの値（現れた順）に分ける。
     *
     * @return array{skeleton: string, values: list<string>}
     */
    private static function splitLiterals(string $pattern, string $clause): array
    {
        $values = [];
        $skeleton = preg_replace_callback($pattern, function (array $match) use (&$values): string {
            $values[] = $match[1];

            return "\0";
        }, $clause);
        if ($skeleton === null) {
            throw new RuntimeException("CHECK の文を読めない: {$clause}");
        }

        return ['skeleton' => $skeleton, 'values' => $values];
    }

    private static function hasQuoteOrBackslash(string $skeleton): bool
    {
        return str_contains($skeleton, "'") || str_contains($skeleton, '\\');
    }

    /**
     * 期待の制約の式（制約の形の正本。migration はこの形を、その時点の値の写しで書く）。
     *
     * @param  list<string>  $values
     */
    public static function expression(string $column, array $values): string
    {
        return "CAST({$column} AS BINARY) IN ('".implode("', '", $values)."')";
    }

    /**
     * 期待の式を使い捨ての表に張り、DB が保存した文を返す。表は必ず消す。
     * DDL はトランザクションを確定させるので、RefreshDatabase のテストから呼ばない。
     *
     * @param  list<string>  $values
     */
    public static function probeClause(string $column, array $values): string
    {
        foreach ([$column, ...$values] as $name) {
            if (preg_match(self::IDENTIFIER_PATTERN, $name) !== 1) {
                throw new RuntimeException("SQL に書けない名前か値: {$name}");
            }
        }

        return self::storedClause([$column], [], self::expression($column, $values));
    }

    /**
     * 式を使い捨ての表に張り、DB が保存した文を返す。表は必ず消す
     *
     * @param  list<string>  $strings  文字列の列
     * @param  list<string>  $integers  整数の列
     */
    private static function storedClause(array $strings, array $integers, string $expression): string
    {
        Schema::dropIfExists(self::PROBE_TABLE);
        try {
            Schema::create(self::PROBE_TABLE, function (Blueprint $table) use ($strings, $integers) {
                foreach ($strings as $column) {
                    $table->string($column)->nullable();
                }
                foreach ($integers as $column) {
                    $table->unsignedBigInteger($column)->nullable();
                }
            });
            DB::statement('ALTER TABLE '.self::PROBE_TABLE.' ADD CONSTRAINT '.self::PROBE_CONSTRAINT.' CHECK ('.$expression.')');

            $probes = array_values(array_filter(
                self::readConstraints([self::PROBE_TABLE]),
                fn (array $constraint): bool => $constraint['name'] === self::PROBE_CONSTRAINT,
            ));
            if (count($probes) !== 1) {
                throw new RuntimeException('使い捨ての表の制約を読めない（'.count($probes).' 件）。'.self::RULE);
            }

            return $probes[0]['clause'];
        } finally {
            Schema::dropIfExists(self::PROBE_TABLE);
        }
    }

    /**
     * 今の DB（database()）の CHECK 制約のすべて。表との結び付けは TABLE_CONSTRAINTS から取る
     * （MySQL の CHECK_CONSTRAINTS には TABLE_NAME が無い。MariaDB の制約名は表ごとに一意なので、あれば TABLE_NAME でも結ぶ）。
     * 強制の有無は MySQL の TABLE_CONSTRAINTS.ENFORCED で見る（MariaDB にはその列も NOT ENFORCED の構文も無いので、常に強制）。
     *
     * @param  list<string>|null  $tables  絞る表（null ならすべて）
     * @return list<CheckConstraint>
     */
    public static function readConstraints(?array $tables = null): array
    {
        $hasTableName = self::informationSchemaHasColumn('CHECK_CONSTRAINTS', 'TABLE_NAME');
        $hasEnforced = self::informationSchemaHasColumn('TABLE_CONSTRAINTS', 'ENFORCED');

        $sql = 'SELECT tc.TABLE_NAME AS table_name, tc.CONSTRAINT_NAME AS constraint_name, cc.CHECK_CLAUSE AS check_clause, '
            .($hasEnforced ? 'tc.ENFORCED' : "'YES'").' AS enforced'
            .' FROM information_schema.TABLE_CONSTRAINTS tc'
            .' LEFT JOIN information_schema.CHECK_CONSTRAINTS cc'
            .' ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME'
            .($hasTableName ? ' AND cc.TABLE_NAME = tc.TABLE_NAME' : '')
            ." WHERE tc.CONSTRAINT_TYPE = 'CHECK' AND tc.TABLE_SCHEMA = database()";
        $bindings = [];
        if ($tables !== null) {
            if ($tables === []) {
                return [];
            }
            $sql .= ' AND tc.TABLE_NAME IN ('.implode(', ', array_fill(0, count($tables), '?')).')';
            $bindings = $tables;
        }
        $sql .= ' ORDER BY tc.TABLE_NAME, tc.CONSTRAINT_NAME';

        $constraints = [];
        foreach (DB::select($sql, $bindings) as $row) {
            $row = (array) $row;
            $constraints[] = [
                'table' => self::stringField($row, 'table_name'),
                'name' => self::stringField($row, 'constraint_name'),
                // CHECK_CONSTRAINTS に行が無ければ空の文にする（期待の文と一致しないので、黙って通らない）
                'clause' => $row['check_clause'] === null ? '' : self::stringField($row, 'check_clause'),
                'enforced' => self::stringField($row, 'enforced') === 'YES',
            ];
        }

        return $constraints;
    }

    /**
     * MySQL の NOT ENFORCED を張れる DB か（TABLE_CONSTRAINTS に ENFORCED の列があるか）
     */
    public static function supportsNotEnforced(): bool
    {
        return self::informationSchemaHasColumn('TABLE_CONSTRAINTS', 'ENFORCED');
    }

    private static function informationSchemaHasColumn(string $table, string $column): bool
    {
        return DB::table('information_schema.COLUMNS')
            ->where('TABLE_SCHEMA', 'information_schema')
            ->where('TABLE_NAME', $table)
            ->where('COLUMN_NAME', $column)
            ->exists();
    }

    /**
     * @param  array<mixed>  $row
     */
    private static function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (! is_string($value)) {
            throw new RuntimeException("information_schema の {$key} が文字列でない: ".get_debug_type($value));
        }

        return $value;
    }

    /** 食い違いの文（種類・中身・規則の場所） */
    public static function problem(int $kind, string $message): string
    {
        return "[種類{$kind}] {$message}。".self::RULE;
    }
}

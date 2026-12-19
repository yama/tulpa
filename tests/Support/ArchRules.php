<?php

namespace Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use InvalidArgumentException;
use Pest\Arch\Expectations\Targeted;
use Pest\Arch\Support\FileLineFinder;
use Pest\Expectation;
use PhpToken;
use PHPUnit\Architecture\Elements\ObjectDescription;
use ReflectionClass;
use RuntimeException;

/**
 * AGENTS.md の規約のうち、Pest Architecture Testing で機械的に確かめるもの（ExecPlan 006 U7）。
 *
 * 規則は対象の名前空間を引数に取る。tests/Arch/ArchitectureTest.php が App に、tests/Arch/ArchRulesFixtureTest.php が
 * tests/Fixtures/Arch/ の違反のクラスの名前空間に、同じ規則を適用する（違反のクラスで規則ごとに落ちることを確かめる）。
 *
 * Pest の toUse・toHaveMethod などはクラスの継承元まで見る（Model 自身が booted や $dispatchesEvents を持つ）ので、
 * 「そのクラスが自分で書いたか」を見る規則は Pest の Targeted（Pest 自身の Arch の期待もこれで作る）で書く。
 * Targeted の違反は、行に Pest の検査を外す注釈（@ に続く pest-arch-ignore で始まるもの）があると黙って外れる。この注釈は
 * tests/Arch/ArchitectureTest.php が禁止する。
 *
 * 原則: 名前の参照を見る規則（Redis・イベントを登録する属性・イベントの登録の呼び出し）は、実行環境（PHP の拡張の有無・
 * autoload・Pest の内部の既定値）に左右されない読み方として、ソースの字句（PhpToken）で判定する。Pest の uses は、
 * ext-redis があるとグローバルの Redis を PHP の内部クラスとして落とす（環境で結果が割れる）ので使わない。
 * モデルの boot の口とイベントのプロパティは、トレイトや継承から来るものまで見るためリフレクションで判定する（プロジェクトの
 * コードだけで決まり、拡張に左右されない）。
 */
final class ArchRules
{
    public const REDIS = 'Redis を直接使わない';

    public const MODEL_BOOT_HOOKS = 'モデルで boot・booted・booting を書かない';

    public const MODEL_EVENT_PROPERTIES = 'モデルで $dispatchesEvents・$observables を使わない';

    /** #[ObservedBy]・#[Boot]・#[Initialize]（EVENT_ATTRIBUTE_NAMES） */
    public const EVENT_ATTRIBUTES = 'イベントを登録する属性を使わない';

    public const EVENT_REGISTRATION = 'モデルのイベントとオブザーバーを登録しない';

    public const ENUMS = 'Enum は Enums の名前空間にだけ置く';

    /**
     * 使わない Redis の名前（大文字小文字を問わない）。末尾が \ のものは名前空間の前方一致、それ以外は完全一致。
     * グローバルの Redis は Facade のエイリアスか ext-redis のクラス、RedisCluster は ext-redis のクラス
     */
    public const REDIS_NAMES = [
        'Redis',
        'RedisCluster',
        'Illuminate\Support\Facades\Redis',
        'Illuminate\Cache\RedisStore',
        'Illuminate\Redis\\',
        'Illuminate\Contracts\Redis\\',
        'Predis\\',
    ];

    /** モデルのイベント・起動時の処理を登録する Eloquent の属性（完全一致、大文字小文字を問わない） */
    public const EVENT_ATTRIBUTE_NAMES = [
        'Illuminate\Database\Eloquent\Attributes\ObservedBy',
        'Illuminate\Database\Eloquent\Attributes\Boot',
        'Illuminate\Database\Eloquent\Attributes\Initialize',
    ];

    /** モデルのイベントを登録する boot の口（Model 自身のものを除き、継承の途中で書いたものも違反） */
    public const BOOT_HOOKS = ['boot', 'booting', 'booted'];

    /** 中身があればモデルのイベントを使う、モデルのプロパティ */
    public const EVENT_PROPERTIES = ['dispatchesEvents', 'observables'];

    /**
     * モデルのイベント・オブザーバー・起動後の処理を登録する Eloquent の静的メソッド（Concerns\HasEvents・SoftDeletes と
     * Model の whenBooted）。
     * 「::」の後に続く呼び出しを違反にする。observe はインスタンス経由（->observe）の呼び出しも違反にする。
     * tests/Arch/ArchitectureTest.php が、どれも Model か SoftDeletes の静的メソッドであることを確かめる（綴りの誤りで素通りしない）
     */
    public const EVENT_REGISTRATION_METHODS = [
        'retrieved', 'creating', 'created', 'updating', 'updated', 'saving', 'saved',
        'deleting', 'deleted', 'replicating', 'restoring', 'restored', 'forceDeleting', 'forceDeleted',
        'softDeleted', 'observe', 'registerModelEvent', 'whenBooted',
    ];

    /** EVENT_REGISTRATION_METHODS の静的メソッドを持つクラス */
    public const EVENT_REGISTRATION_SOURCES = [Model::class, SoftDeletes::class];

    /**
     * @return list<string> すべての規則の名前
     */
    public static function names(): array
    {
        return [
            self::REDIS,
            self::MODEL_BOOT_HOOKS,
            self::MODEL_EVENT_PROPERTIES,
            self::EVENT_ATTRIBUTES,
            self::EVENT_REGISTRATION,
            self::ENUMS,
        ];
    }

    /**
     * 規則を名前空間に適用する。違反があれば Pest の Arch の失敗（例外）になる。知らない規則の名前は例外。
     */
    public static function apply(string $rule, string $namespace): void
    {
        // Arch の期待は、作ったその場で（一時的な値が消えるときに）評価される
        match ($rule) {
            self::REDIS => self::targeted(
                $namespace,
                // 読めないファイルは違反に倒す（空として通さない）
                fn (ObjectDescription $object): bool => is_string($source = file_get_contents($object->path)) && self::matching(self::referencedNames($source), self::REDIS_NAMES) === [],
                'not to use Redis directly (ArchRules::REDIS_NAMES)',
                fn (string $line): bool => stripos($line, 'redis') !== false,
            ),
            self::MODEL_BOOT_HOOKS => self::targeted(
                $namespace,
                fn (ObjectDescription $object): bool => self::bootHooks($object) === [],
                'not to declare model boot hooks ('.implode(', ', self::BOOT_HOOKS).')',
                fn (string $line): bool => preg_match('/function\s+(boot|booting|booted)\b/', $line) === 1,
            ),
            self::MODEL_EVENT_PROPERTIES => self::targeted(
                $namespace,
                fn (ObjectDescription $object): bool => self::eventProperties($object) === [],
                'not to fill model event properties ($'.implode(', $', self::EVENT_PROPERTIES).')',
                fn (string $line): bool => preg_match('/\$(dispatchesEvents|observables)\b/', $line) === 1,
            ),
            self::EVENT_ATTRIBUTES => self::targeted(
                $namespace,
                fn (ObjectDescription $object): bool => is_string($source = file_get_contents($object->path)) && self::matching(self::referencedNames($source), self::EVENT_ATTRIBUTE_NAMES) === [],
                'not to use model event attributes (ArchRules::EVENT_ATTRIBUTE_NAMES)',
                fn (string $line): bool => preg_match('/ObservedBy|Boot|Initialize/i', $line) === 1,
            ),
            self::EVENT_REGISTRATION => self::targeted(
                $namespace,
                // 読めないファイルは違反に倒す（空として通さない）
                fn (ObjectDescription $object): bool => is_string($source = file_get_contents($object->path)) && self::eventRegistrations($source) === [],
                'not to register model events or observers (static calls of ArchRules::EVENT_REGISTRATION_METHODS, ->observe())',
                fn (string $line): bool => self::eventRegistrations("<?php {$line}") !== [],
            ),
            // 末尾の \ まで付けて外す（ignoring は前方一致なので、無いと Enums で始まる別の名前空間 EnumsLegacy なども外れる）
            self::ENUMS => expect($namespace)->not->toBeEnums()->ignoring("{$namespace}\\Enums\\"),
            default => throw new InvalidArgumentException("知らない規則: {$rule}"),
        };
    }

    /**
     * PHP のソースから、モデルのイベント・オブザーバーを登録する呼び出しを探す（文字列とコメントの中は読まない）。
     *
     * @return list<string> 見つけた呼び出し（「::created」「->observe」など）
     */
    public static function eventRegistrations(string $source): array
    {
        $tokens = self::codeTokens($source);

        $found = [];
        foreach ($tokens as $i => $token) {
            $operator = $token->text;
            if (! in_array($operator, ['::', '->', '?->'], true)) {
                continue;
            }

            $name = $tokens[$i + 1] ?? null;
            $paren = $tokens[$i + 2] ?? null;
            if ($name === null || $paren === null || $paren->text !== '(') {
                continue;
            }

            $method = $name->text;
            $isStaticRegistration = $operator === '::' && in_array(strtolower($method), array_map(strtolower(...), self::EVENT_REGISTRATION_METHODS), true);
            $isObserve = strtolower($method) === 'observe';
            if ($isStaticRegistration || $isObserve) {
                $found[] = $operator.$method;
            }
        }

        return $found;
    }

    /**
     * PHP のソースで名前を付けて宣言したクラス・インターフェース・トレイト・Enum の完全修飾名（::class と無名クラスは数えない）。
     *
     * Pest の Arch は1ファイルの最初の宣言だけを読み、宣言の無いファイル（関数だけのファイルなど）は読まない。PSR-4 の
     * 置き場と名前が食い違う宣言も、名前空間の層から外れて読まれない。tests/Arch/ArchitectureTest.php が、Arch の読む
     * ファイルの宣言が、置き場から決まる完全修飾名のちょうど1つであることをこれで確かめる。
     *
     * @return list<string> 宣言した完全修飾名（先頭の \ なし）
     */
    public static function declarations(string $source): array
    {
        $tokens = self::codeTokens($source);

        $namespace = '';
        $found = [];
        foreach ($tokens as $i => $token) {
            $previous = $tokens[$i - 1] ?? null;
            $name = $tokens[$i + 1] ?? null;
            if ($token->is(T_NAMESPACE) && $name !== null && $name->is([T_STRING, T_NAME_QUALIFIED])) {
                $namespace = $name->text;

                continue;
            }
            if (! $token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                continue;
            }
            if ($name !== null && $name->is(T_STRING) && ($previous === null || ! $previous->is(T_DOUBLE_COLON))) {
                $found[] = self::join($namespace, $name->text);
            }
        }

        return $found;
    }

    /**
     * PHP のソースが参照するクラスなどの名前を、名前空間と use 文（別名・グループ use を含む）で解決した完全修飾名で返す。
     *
     * 数えるもの: use 文で取り込んだ名前（クラスの外の use。トレイトの use も解決して数える）・完全修飾の名前・
     * namespace\ で始まる相対の名前・修飾した名前と修飾しない名前（->・?->・:: の後、function・const・宣言の後の名前は除く）。
     * 修飾しない名前は、取り込んだ別名に当たればその名前、当たらなければ今の名前空間の下の名前に解決する（関数の呼び出しなど
     * クラスでない名前も含むが、名前空間の下に解決されるので Redis などの照合には当たらない。迷う側は数える側に倒す）。
     * 文字列とコメントの中は読まない。use 文の形が読めなければ例外（素通りさせない）。
     *
     * @return list<string> 完全修飾名（先頭の \ なし、重複なし）
     */
    public static function referencedNames(string $source): array
    {
        $tokens = self::codeTokens($source);
        $count = count($tokens);

        $namespace = '';
        $aliases = [];
        $found = [];
        $depth = 0;
        $namespaceDepth = 0;
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;

                continue;
            }
            if ($token->text === '}') {
                $depth--;

                continue;
            }

            if ($token->is(T_NAMESPACE)) {
                $next = $tokens[$i + 1] ?? null;
                if ($next !== null && $next->is([T_STRING, T_NAME_QUALIFIED])) {
                    $namespace = $next->text;
                    $i++;
                    $next = $tokens[$i + 1] ?? null;
                } elseif ($next !== null && $next->text === '{') {
                    $namespace = '';
                }
                $namespaceDepth = $next !== null && $next->text === '{' ? $depth + 1 : $depth;
                $aliases = [];

                continue;
            }

            if ($token->is(T_USE) && $depth === $namespaceDepth) {
                $next = $tokens[$i + 1] ?? null;
                if ($next !== null && $next->text === '(') {
                    continue; // クロージャの use (...)
                }
                [$i, $imports] = self::parseUse($tokens, $i);
                foreach ($imports as $alias => $target) {
                    $aliases[strtolower($alias)] = $target;
                    $found[] = $target;
                }

                continue;
            }

            if ($token->is(T_NAME_FULLY_QUALIFIED)) {
                $found[] = ltrim($token->text, '\\');

                continue;
            }
            if ($token->is(T_NAME_RELATIVE)) {
                $found[] = self::join($namespace, substr($token->text, strlen('namespace\\')));

                continue;
            }
            if (! $token->is([T_NAME_QUALIFIED, T_STRING])) {
                continue;
            }

            $previous = $tokens[$i - 1] ?? null;
            if ($previous !== null && $previous->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_GOTO])) {
                continue;
            }
            $first = explode('\\', $token->text, 2)[0];
            $found[] = isset($aliases[strtolower($first)])
                ? $aliases[strtolower($first)].substr($token->text, strlen($first))
                : self::join($namespace, $token->text);
        }

        return array_values(array_unique($found));
    }

    /**
     * 名前の一覧のうち、照合の一覧に当たるもの（大文字小文字を問わない。照合の末尾が \ なら前方一致、それ以外は完全一致）
     *
     * @param  list<string>  $names
     * @param  list<string>  $patterns
     * @return list<string>
     */
    public static function matching(array $names, array $patterns): array
    {
        return array_values(array_filter($names, function (string $name) use ($patterns): bool {
            foreach ($patterns as $pattern) {
                $hit = str_ends_with($pattern, '\\')
                    ? str_starts_with(strtolower($name), strtolower($pattern))
                    : strtolower($name) === strtolower($pattern);
                if ($hit) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * use 文（$tokens[$i] が use）を読み、別名から完全修飾名への対応と、読み終えた位置（; の位置）を返す。
     * 関数・定数の取り込み（use function・use const。グループの中の function・const も）はクラスを指さないので返さない。
     *
     * @param  list<PhpToken>  $tokens
     * @return array{0: int, 1: array<string, string>}
     */
    private static function parseUse(array $tokens, int $i): array
    {
        $j = $i + 1;
        $kind = $tokens[$j] ?? null;
        $skipAll = $kind !== null && $kind->is([T_FUNCTION, T_CONST]);
        if ($skipAll) {
            $j++;
        }

        $imports = [];
        while (true) {
            $name = $tokens[$j] ?? null;
            if ($name === null || ! $name->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                throw new RuntimeException('use 文を読めない（'.($name->text ?? '終わり').'）');
            }
            $prefix = ltrim($name->text, '\\');
            $j++;

            if (($tokens[$j] ?? null)?->is(T_NS_SEPARATOR) && ($tokens[$j + 1] ?? null)?->text === '{') {
                // グループ use: use A\B\{C, D as E, function f};
                $j += 2;
                while (true) {
                    $innerSkip = false;
                    if (($tokens[$j] ?? null)?->is([T_FUNCTION, T_CONST])) {
                        $innerSkip = true;
                        $j++;
                    }
                    $inner = $tokens[$j] ?? null;
                    if ($inner === null || ! $inner->is([T_STRING, T_NAME_QUALIFIED])) {
                        throw new RuntimeException('グループ use を読めない（'.($inner->text ?? '終わり').'）');
                    }
                    $j++;
                    $alias = self::lastSegment($inner->text);
                    if (($tokens[$j] ?? null)?->is(T_AS)) {
                        $alias = ($tokens[$j + 1] ?? null)->text ?? throw new RuntimeException('use の as の後が無い');
                        $j += 2;
                    }
                    if (! $skipAll && ! $innerSkip) {
                        $imports[$alias] = $prefix.'\\'.$inner->text;
                    }
                    $separator = ($tokens[$j] ?? null)->text ?? '';
                    $j++;
                    if ($separator === '}') {
                        if (($tokens[$j] ?? null)?->text === ',') {
                            $j++; // 末尾のカンマ

                            continue;
                        }

                        break;
                    }
                    if ($separator !== ',') {
                        throw new RuntimeException("グループ use の区切りを読めない（{$separator}）");
                    }
                    if (($tokens[$j] ?? null)?->text === '}') {
                        $j++;

                        break;
                    }
                }
            } else {
                $alias = self::lastSegment($prefix);
                if (($tokens[$j] ?? null)?->is(T_AS)) {
                    $alias = ($tokens[$j + 1] ?? null)->text ?? throw new RuntimeException('use の as の後が無い');
                    $j += 2;
                }
                if (! $skipAll) {
                    $imports[$alias] = $prefix;
                }
            }

            $separator = ($tokens[$j] ?? null)->text ?? '';
            if ($separator === ';') {
                return [$j, $imports];
            }
            if ($separator !== ',') {
                throw new RuntimeException("use 文の区切りを読めない（{$separator}）");
            }
            $j++;
        }
    }

    private static function lastSegment(string $name): string
    {
        $position = strrpos($name, '\\');

        return $position === false ? $name : substr($name, $position + 1);
    }

    private static function join(string $namespace, string $name): string
    {
        return $namespace === '' ? $name : $namespace.'\\'.$name;
    }

    /**
     * @return list<PhpToken> 空白とコメントを除いたトークン
     */
    private static function codeTokens(string $source): array
    {
        return array_values(array_filter(
            PhpToken::tokenize($source),
            fn (PhpToken $token): bool => ! $token->isIgnorable(),
        ));
    }

    /**
     * @return list<string> Model 自身より下で書かれた boot の口
     */
    private static function bootHooks(ObjectDescription $object): array
    {
        $class = self::modelClass($object);
        if ($class === null) {
            return [];
        }

        return array_values(array_filter(
            self::BOOT_HOOKS,
            fn (string $method): bool => $class->hasMethod($method) && $class->getMethod($method)->getDeclaringClass()->getName() !== Model::class,
        ));
    }

    /**
     * @return list<string> 既定値に中身のあるイベントのプロパティ
     */
    private static function eventProperties(ObjectDescription $object): array
    {
        $class = self::modelClass($object);
        if ($class === null) {
            return [];
        }

        $defaults = $class->getDefaultProperties();

        return array_values(array_filter(
            self::EVENT_PROPERTIES,
            fn (string $property): bool => ($defaults[$property] ?? []) !== [],
        ));
    }

    /**
     * @return ReflectionClass<Model>|null 対象が Eloquent のモデル（の子孫）ならそのリフレクション
     */
    private static function modelClass(ObjectDescription $object): ?ReflectionClass
    {
        if (! isset($object->reflectionClass) || ! $object->reflectionClass->isSubclassOf(Model::class)) {
            return null;
        }

        /** @var ReflectionClass<Model> */
        return $object->reflectionClass;
    }

    /**
     * @param  callable(ObjectDescription): bool  $passes  違反が無ければ true
     * @param  callable(string): bool  $line  違反の行を見つける
     */
    private static function targeted(string $namespace, callable $passes, string $what, callable $line): mixed
    {
        return Targeted::make(self::target($namespace), $passes, $what, FileLineFinder::where($line));
    }

    /**
     * Targeted が受け取る型の期待（Pest の expect() は値の型に null を足すので使わない）
     *
     * @param  array<int, string>|string  $namespace
     * @return Expectation<array<int, string>|string>
     */
    private static function target(array|string $namespace): Expectation
    {
        return new Expectation($namespace);
    }
}

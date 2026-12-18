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
 */
final class ArchRules
{
    public const REDIS = 'Redis を直接使わない';

    public const MODEL_BOOT_HOOKS = 'モデルで boot・booted・booting を書かない';

    public const MODEL_EVENT_PROPERTIES = 'モデルで $dispatchesEvents・$observables を使わない';

    public const OBSERVED_BY = '#[ObservedBy] を使わない';

    public const EVENT_REGISTRATION = 'モデルのイベントとオブザーバーを登録しない';

    public const ENUMS = 'Enum は Enums の名前空間にだけ置く';

    /** 使わない Redis の名前。完全一致（global のエイリアス Redis と Facade）か、末尾の \ までの前方一致（名前空間） */
    public const REDIS_NAMES = [
        'Redis',
        'Illuminate\Support\Facades\Redis',
        'Illuminate\Redis\\',
        'Illuminate\Contracts\Redis\\',
    ];

    /** モデルのイベントを登録する boot の口（Model 自身のものを除き、継承の途中で書いたものも違反） */
    public const BOOT_HOOKS = ['boot', 'booting', 'booted'];

    /** 中身があればモデルのイベントを使う、モデルのプロパティ */
    public const EVENT_PROPERTIES = ['dispatchesEvents', 'observables'];

    /**
     * モデルのイベント・オブザーバーを登録する Eloquent の静的メソッド（Concerns\HasEvents と SoftDeletes）。
     * 「::」の後に続く呼び出しを違反にする。observe はインスタンス経由（->observe）の呼び出しも違反にする。
     * tests/Arch/ArchitectureTest.php が、どれも Model か SoftDeletes の静的メソッドであることを確かめる（綴りの誤りで素通りしない）
     */
    public const EVENT_REGISTRATION_METHODS = [
        'retrieved', 'creating', 'created', 'updating', 'updated', 'saving', 'saved',
        'deleting', 'deleted', 'replicating', 'restoring', 'restored', 'forceDeleting', 'forceDeleted',
        'softDeleted', 'observe', 'registerModelEvent',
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
            self::OBSERVED_BY,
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
                fn (ObjectDescription $object): bool => self::redisUses($object) === [],
                'not to use Redis directly ('.implode(', ', self::REDIS_NAMES).')',
                fn (string $line): bool => str_contains($line, 'Redis'),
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
            self::OBSERVED_BY => expect($namespace)->not->toUse('Illuminate\Database\Eloquent\Attributes\ObservedBy'),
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
     * PHP のソースで名前を付けて宣言したクラス・インターフェース・トレイト・Enum（::class と無名クラスは数えない）。
     *
     * Pest の Arch は1ファイルの最初の宣言だけを読み、宣言の無いファイル（関数だけのファイルなど）は読まない。
     * tests/Arch/ArchitectureTest.php が、Arch の読むファイルの宣言がちょうど1つであることをこれで確かめる。
     *
     * @return list<string> 宣言した名前
     */
    public static function declarations(string $source): array
    {
        $tokens = self::codeTokens($source);

        $found = [];
        foreach ($tokens as $i => $token) {
            if (! $token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM])) {
                continue;
            }

            $previous = $tokens[$i - 1] ?? null;
            $name = $tokens[$i + 1] ?? null;
            if ($name !== null && $name->is(T_STRING) && ($previous === null || ! $previous->is(T_DOUBLE_COLON))) {
                $found[] = $name->text;
            }
        }

        return $found;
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
     * @return list<string> 使っている Redis の名前
     */
    private static function redisUses(ObjectDescription $object): array
    {
        $uses = iterator_to_array($object->uses->getIterator(), false);

        return array_values(array_filter(
            array_map(fn (string $use): string => ltrim($use, '\\'), $uses),
            function (string $use): bool {
                foreach (self::REDIS_NAMES as $name) {
                    if (str_ends_with($name, '\\') ? str_starts_with($use, $name) : $use === $name) {
                        return true;
                    }
                }

                return false;
            },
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

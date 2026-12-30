<?php

namespace Tests\Support;

use Closure;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Support\Facades\Hash;

/**
 * ハッシュの照合の回数と重さを数える、本物の bcrypt（ExecPlan 026 U1）。照合の結果は変えない
 */
final class HashCheckSpy extends BcryptHasher
{
    /** @var list<int|null> 照合したハッシュの重さ（cost）。形の崩れたハッシュ（計算せずに終わる）は null */
    public array $costs = [];

    /** 照合のたびに呼ぶ */
    public ?Closure $onCheck = null;

    /**
     * 重さを $rounds にして、アプリのハッシュを置き換える
     */
    public static function install(int $rounds): self
    {
        config(['hashing.bcrypt.rounds' => $rounds]);
        $spy = new self(['rounds' => $rounds]);
        Hash::extend('bcrypt', fn (): HashCheckSpy => $spy);
        Hash::forgetDrivers();

        return $spy;
    }

    /**
     * @param  string  $value
     * @param  string|null  $hashedValue
     * @param  array<string, mixed>  $options
     */
    public function check($value, $hashedValue, array $options = []): bool
    {
        // crypt() は、塩が正しい形のときだけ計算し、崩れていれば * で始まる短い文を返す
        $isComputed = strlen(crypt('x', (string) $hashedValue)) === 60;
        $this->costs[] = $isComputed ? (int) substr((string) $hashedValue, 4, 2) : null;
        if ($this->onCheck !== null) {
            ($this->onCheck)();
        }

        return parent::check($value, $hashedValue, $options);
    }
}

<?php

namespace App\Providers;

use App\Http\Middleware\EnsureUserHasRole;
use Closure;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use LogicException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * パスワードの最小の文字数（access-control-and-roles.md「6.6」。記号や数字の混在は求めない）
     */
    public const PASSWORD_MIN_CHARACTERS = 12;

    /**
     * パスワードの最大のバイト数（bcrypt は72バイトより後を無視するため。文字数でなくバイト数で見る）
     */
    public const PASSWORD_MAX_BYTES = 72;

    /**
     * アプリのサービスを登録する
     */
    public function register(): void
    {
        //
    }

    /**
     * アプリのサービスを起動する
     */
    public function boot(): void
    {
        // Livewire の更新の通信は画面のルートと別の URL へ届き、ここに登録したミドルウェアだけが画面のルートから
        // もう一度かかる（標準の auth は Livewire が登録済み）。登録しないとロールの制限が素通りする（ExecPlan 007 U2）
        Livewire::addPersistentMiddleware([EnsureUserHasRole::class]);

        // パスワードの条件（ExecPlan 007 U4）。最初のオーナー・招待・再設定で同じものを使う（access-control-and-roles.md「6.6」）。
        // Password の max は文字数で数えるので、上限はバイト数で見る規則を足す
        Password::defaults(fn (): Password => Password::min(self::PASSWORD_MIN_CHARACTERS)->rules([
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > self::PASSWORD_MAX_BYTES) {
                    /** @var Closure(string): PotentiallyTranslatedString $fail */
                    $fail('validation.password_max_bytes')->translate(['max' => self::PASSWORD_MAX_BYTES]);
                }
            },
        ]));

        // 訳の書き漏れ（lang/ja/ と lang/ja.json に無いキー）を、本番以外では例外にする（ExecPlan 007 U3）。
        // 本番ではキーをそのまま出す。検査の規則が任意の上書きを探すキー（validation.custom・validation.values）は除く
        if (! $this->app->isProduction()) {
            Lang::handleMissingKeysUsing(function (string $key, array $replace, ?string $locale): string {
                if (preg_match('/\Avalidation\.(custom|values)(\.|\z)/', $key) === 1) {
                    return $key;
                }

                throw new LogicException("訳が無い: {$key}（ロケール: {$locale}。lang/ja/ か lang/ja.json に足す）");
            });
        }
    }
}

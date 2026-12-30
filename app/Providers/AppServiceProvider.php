<?php

namespace App\Providers;

use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use App\Services\OutboundMailManager;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Mail\MailManager;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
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
        // 本番以外では、設定によらずメールを外へ送らない（ExecPlan 026 U2）
        $this->app->extend('mail.manager', fn (MailManager $manager, Application $app): OutboundMailManager => new OutboundMailManager($app));
    }

    /**
     * アプリのサービスを起動する
     */
    public function boot(): void
    {
        // Livewire の更新の通信は画面のルートと別の URL へ届き、ここに登録したミドルウェアだけが画面のルートから
        // もう一度かかる（標準の auth は Livewire が登録済み）。登録しないと、ロールの制限と、無効の人を止める判定、
        // パスワードを決め直した人のほかのログインを切る確認（auth.session）が素通りする（ExecPlan 007 U2、024 U3、026 U1、032 U1）
        Livewire::addPersistentMiddleware([AuthenticateSession::class, EnsureContactIsActive::class, EnsureUserHasRole::class]);

        // パスワードの条件（ExecPlan 007 U4）。最初のオーナー・招待・再設定で同じものを使う（access-control-and-roles.md「6.6」）。
        // Password の max は文字数で数えるので、上限はバイト数で見る規則を足す。NUL は bcrypt が受け付けず例外になるので、ここで断る（ExecPlan 023 U1）
        Password::defaults(fn (): Password => Password::min(self::PASSWORD_MIN_CHARACTERS)->rules([
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > self::PASSWORD_MAX_BYTES) {
                    /** @var Closure(string): PotentiallyTranslatedString $fail */
                    $fail('validation.password_max_bytes')->translate(['max' => self::PASSWORD_MAX_BYTES]);
                }
            },
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && str_contains($value, "\0")) {
                    /** @var Closure(string): PotentiallyTranslatedString $fail */
                    $fail('validation.password_nul')->translate();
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

        $this->configureEloquentStrictness();
    }

    /**
     * Eloquent の厳格な設定（ExecPlan 009 U1）。N+1・一括代入できない属性の代入・取り出していない列へのアクセスを例外にする。
     * 本番では例外の代わりに警告のログを残して続ける。ログには名前だけを書き、値（氏名など）は書かない
     */
    private function configureEloquentStrictness(): void
    {
        Model::shouldBeStrict();

        $isProduction = $this->app->isProduction();
        $warn = function (string $message, Model $model, array $names): void {
            Log::warning($message, ['model' => $model::class, 'names' => array_values($names)]);
        };

        // 登録は Model の静的な値に残るので、本番以外では null に戻す
        Model::handleLazyLoadingViolationUsing($isProduction
            ? fn (Model $model, string $relation) => $warn('まとめて読んだモデルから、読み込んでいない関連を読んだ（N+1）', $model, [$relation])
            : null);
        Model::handleDiscardedAttributeViolationUsing($isProduction
            ? fn (Model $model, array $keys) => $warn('一括代入できない属性を捨てた', $model, $keys)
            : null);
        // 戻り値（null）が、読んだ列の値になる
        Model::handleMissingAttributeViolationUsing($isProduction
            ? fn (Model $model, string $key) => $warn('取り出していない列を読んだ', $model, [$key])
            : null);
    }
}

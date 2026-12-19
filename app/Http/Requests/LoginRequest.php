<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * ログインの入力の検査と照合（ExecPlan 007 U3。access-control-and-roles.md「6.6」）
 *
 * - メールアドレスは User::emailRules() で検査し、通らない入力は照合の前に拒否する（照合順序が同一視する綴りを通さない）
 * - 失敗は、小文字に揃えたメールアドレスと IP の組で数え、MAX_ATTEMPTS 回目の失敗の時点から DECAY_SECONDS 秒待たせる。
 *   待ちは回数とは別のキー（…|lock）で持つ。RateLimiter::hit() のタイマーは最初の失敗で置かれるので、回数のキーで
 *   待たせると「最初の失敗から1分の残り」しか待たせられないため。回数は最初の失敗から DECAY_SECONDS 秒で消える
 * - 成功したら回数を消す
 * - 登録の有無で、文言と回数を変えない（どちらも auth.failed で、同じく1回に数える）
 * - 照合に渡すのはメールアドレスとパスワードだけ（role などの入力は使わない）。パスワードは old input に残らない
 *   （Laravel の例外の処理が password を flash しない）
 */
final class LoginRequest extends FormRequest
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 60;

    /**
     * 検査に通らないときに戻す先（直前の URL に左右されない）
     *
     * @var string
     */
    protected $redirectRoute = 'login';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'email' => User::emailRules(),
            'password' => ['required', 'string'],
        ];
    }

    /**
     * 照合し、合えばログインする。合わない・待たせているときは検査の例外（メッセージはメールアドレスの欄に出す）
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $key = $this->throttleKey();
        $lockKey = $key.'|lock';

        if (RateLimiter::tooManyAttempts($lockKey, 1)) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($lockKey)]),
            ])->redirectTo(route('login'));
        }

        $credentials = [
            'email' => $this->string('email')->value(),
            'password' => $this->string('password')->value(),
        ];

        if (! Auth::attempt($credentials)) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            if (RateLimiter::attempts($key) >= self::MAX_ATTEMPTS) {
                RateLimiter::clear($key);
                RateLimiter::hit($lockKey, self::DECAY_SECONDS);
            }

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ])->redirectTo(route('login'));
        }

        RateLimiter::clear($key);
    }

    /**
     * 失敗を数えるキー。メールアドレスは ASCII に限っているので、strtolower で大文字の綴りが同じキーになる
     */
    private function throttleKey(): string
    {
        return 'login|'.strtolower($this->string('email')->value()).'|'.$this->ip();
    }
}

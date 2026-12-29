<?php

namespace App\Http\Requests;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * ログインの入力の検査と照合（ExecPlan 007 U3。access-control-and-roles.md「6.6」）
 *
 * - メールアドレスは User::emailRules() で検査し、通らない入力は照合の前に拒否する（照合順序が同一視する綴りを通さない）
 * - 失敗は、小文字に揃えたメールアドレスと IP の組で数え、MAX_ATTEMPTS 回目の失敗の時点から DECAY_SECONDS 秒待たせる。
 *   待ちは回数とは別のキー（…|lock）で持つ。RateLimiter::hit() のタイマーは最初の失敗で置かれるので、回数のキーで
 *   待たせると「最初の失敗から1分の残り」しか待たせられないため。回数は最初の失敗から DECAY_SECONDS 秒で消える
 * - 待ちの確認・照合・回数の加算は、同じ組では1件ずつ行う（…|mutex）。同時に送られると、どれも加算の前の回数を見て
 *   照合へ進み、MAX_ATTEMPTS 回を超えて試せるため。順番が MUTEX_WAIT_SECONDS 秒で来なければ、照合せずに断る
 * - 成功したら回数を消す
 * - 登録の有無で、文言と回数を変えない（どちらも auth.failed で、同じく1回に数える）
 * - 無効にされたクライアント担当者は、パスワードが合っていても、パスワードの誤りと同じ失敗にする（同「6.8」。ExecPlan 024 U3）。
 *   照合の途中（attemptWhen）で断るので、失敗の応答をそろえる待ち（Laravel の Timebox）も同じにかかる
 * - 照合に渡すのはメールアドレスとパスワードだけ（role などの入力は使わない）。パスワードは old input に残らない
 *   （Laravel の例外の処理が password を flash しない）
 */
final class LoginRequest extends FormRequest
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 60;

    /** 順番を待つ上限。待つあいだワーカーを占めるので短くする */
    private const MUTEX_WAIT_SECONDS = 3;

    /** 処理が途中で落ちたときに、排他が自然に外れるまで */
    private const MUTEX_TTL_SECONDS = 30;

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
        $key = self::throttleKey($this->string('email')->value(), (string) $this->ip());

        try {
            Cache::lock($key.'|mutex', self::MUTEX_TTL_SECONDS)
                ->block(self::MUTEX_WAIT_SECONDS, fn () => $this->attempt($key));
        } catch (LockTimeoutException) {
            throw $this->rejected(__('auth.busy'));
        }
    }

    /**
     * 待ちの確認・照合・回数の加算。authenticate() の排他の中で呼ぶ
     *
     * @throws ValidationException
     */
    private function attempt(string $key): void
    {
        $lockKey = $key.'|lock';

        if (RateLimiter::tooManyAttempts($lockKey, 1)) {
            throw $this->rejected(__('auth.throttle', ['seconds' => RateLimiter::availableIn($lockKey)]));
        }

        $credentials = [
            'email' => $this->string('email')->value(),
            'password' => $this->string('password')->value(),
        ];

        if (! Auth::attemptWhen($credentials, fn (User $user): bool => ! $user->isDeactivatedContact())) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            if (RateLimiter::attempts($key) >= self::MAX_ATTEMPTS) {
                RateLimiter::clear($key);
                RateLimiter::hit($lockKey, self::DECAY_SECONDS);
            }

            throw $this->rejected(__('auth.failed'));
        }

        RateLimiter::clear($key);
    }

    private function rejected(string $message): ValidationException
    {
        return ValidationException::withMessages(['email' => $message])->redirectTo(route('login'));
    }

    /**
     * 失敗を数えるキー。メールアドレスは ASCII に限っているので、strtolower で大文字の綴りが同じキーになる。
     * RateLimiter はキーの & や引用符を変換して縮め、a&b と aab を同じキーにするので、英数字だけのハッシュにして渡す
     */
    public static function throttleKey(string $email, string $ip): string
    {
        return 'login|'.hash('sha256', strtolower($email).'|'.$ip);
    }
}

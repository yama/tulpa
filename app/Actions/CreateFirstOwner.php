<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Exceptions\FirstOwnerBusyException;
use App\Exceptions\FirstOwnerExistsException;
use App\Exceptions\OwnerNotSavedException;
use App\Models\User;
use App\Services\FirstOwnerPassphrase;
use App\Services\FirstOwnerTurn;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * 最初のオーナーを作る（ExecPlan 007 U4・043。access-control-and-roles.md「6.5」「6.6」「6.24」）。コマンドと画面が、この1つを通す
 *
 * - オーナーが既にいれば、何も作らずに失敗する（コマンドと画面が先に確かめ、ここで、順番が来てから見直す）。同時に動いても1人しか作らない（FirstOwnerTurn）
 * - オーナーができたら、画面の合言葉のファイルを消す。消せなくてもオーナーは残し、ログに書く
 * - メールアドレスは User::emailRules()、パスワードは Password::defaults()（AppServiceProvider。12文字以上・72バイト以下）と、
 *   確認の入力との一致を見る。使用中のメールアドレスは users.email の一意制約で見る（照合順序のとおりに大文字の綴りも当たる）
 * - 失敗は ValidationException で返す。入力の値（パスワード）は文に含めない。パスワードの引数は #[SensitiveParameter] にし、
 *   ほかの例外のスタックトレースにも残さない。User へはハッシュにしてから渡す（平文を渡すと、#[SensitiveParameter] の無い
 *   Model::setAttribute() の枠がトレースに残る。bcrypt の形の文字列はハッシュ済みと見なされ、そのまま保存される）
 */
final class CreateFirstOwner
{
    public function __construct(private readonly FirstOwnerPassphrase $passphrase) {}

    /**
     * オーナーが既にいるか
     */
    public function ownerExists(): bool
    {
        return FirstOwnerTurn::ownerExists();
    }

    /**
     * コマンドから作る
     *
     * @throws ValidationException 入力の誤り・オーナーが既にいる・使用中のメールアドレス
     */
    public function handle(
        string $name,
        string $email,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $passwordConfirmation,
    ): User {
        return $this->create($name, $email, $password, $passwordConfirmation);
    }

    /**
     * 画面から作る。名前とメールアドレスも、例外の呼び出しの記録に残さない
     *
     * @throws FirstOwnerExistsException オーナーが既にいる
     * @throws FirstOwnerBusyException ほかの処理が終わるのを待ち切れない
     * @throws ValidationException 入力の誤り・使用中のメールアドレス
     * @throws OwnerNotSavedException
     */
    public function create(
        #[SensitiveParameter] string $name,
        #[SensitiveParameter] string $email,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $passwordConfirmation,
    ): User {
        $validated = Validator::make(
            [
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'password_confirmation' => $passwordConfirmation,
            ],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => User::emailRules(),
                'password' => ['required', Password::defaults(), 'confirmed'],
            ],
        )->validate();

        $user = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($password),
        ]);
        $user->role = UserRole::Owner;

        return FirstOwnerTurn::take(fn (): User => self::save($user), function (): void {
            if (! $this->passphrase->remove()) {
                Log::error('最初のオーナーを作ったが、合言葉のファイルを消せなかった。手で消してよい', ['path' => FirstOwnerPassphrase::PATH]);
            }
        });
    }

    private static function save(User $user): User
    {
        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            // 例外の文には SQL の値（パスワードのハッシュ）が入るので、検査の誤りに置き換えて出さない
            throw ValidationException::withMessages([
                'email' => __('validation.unique', ['attribute' => __('validation.attributes.email')]),
            ]);
        } catch (QueryException $exception) {
            throw OwnerNotSavedException::from($exception);
        }

        return $user;
    }
}

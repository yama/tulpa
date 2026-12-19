<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * 最初のオーナーを作る（ExecPlan 007 U4。access-control-and-roles.md「6.5」「6.6」）
 *
 * - オーナーが既にいれば、何も作らずに失敗する（コマンドが入力を聞く前と、ここで作る直前に確かめる）
 * - メールアドレスは User::emailRules()、パスワードは Password::defaults()（AppServiceProvider。12文字以上・72バイト以下）と、
 *   確認の入力との一致を見る。使用中のメールアドレスは users.email の一意制約で見る（照合順序のとおりに大文字の綴りも当たる）
 * - 失敗は ValidationException で返す。入力の値（パスワード）は文に含めない。パスワードの引数は #[SensitiveParameter] にし、
 *   ほかの例外のスタックトレースにも残さない。User へはハッシュにしてから渡す（平文を渡すと、#[SensitiveParameter] の無い
 *   Model::setAttribute() の枠がトレースに残る。bcrypt の形の文字列はハッシュ済みと見なされ、そのまま保存される）
 */
final class CreateFirstOwner
{
    /**
     * オーナーが既にいるか
     */
    public function ownerExists(): bool
    {
        return User::query()->where('role', UserRole::Owner)->exists();
    }

    /**
     * @throws ValidationException 入力の誤り・オーナーが既にいる・使用中のメールアドレス
     */
    public function handle(
        string $name,
        string $email,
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

        if ($this->ownerExists()) {
            throw ValidationException::withMessages([
                'owner' => 'オーナーは既にいます。このコマンドは最初のオーナーを作るときだけ使えます。',
            ]);
        }

        $user = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($password),
        ]);
        $user->role = UserRole::Owner;

        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            // 例外の文には SQL の値（パスワードのハッシュ）が入るので、検査の誤りに置き換えて出さない
            throw ValidationException::withMessages([
                'email' => __('validation.unique', ['attribute' => __('validation.attributes.email')]),
            ]);
        }

        return $user;
    }
}

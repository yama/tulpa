<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

// role は一括代入の対象にしない（リクエストの値でロールを変えられないようにする）。ロールは属性へ直接代入する
/**
 * @property UserRole $role キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * メールアドレスの検査（ログインと最初のオーナーを作るコマンドで使う。access-control-and-roles.md「6.6」）
     *
     * 形に加えて、空白と制御文字を除く ASCII（0x21〜0x7E）だけを通す。users.email の照合順序（utf8mb4_unicode_ci）は
     * アクセント記号・制御文字・末尾の空白を区別しないので、ASCII に限らないと別の綴りで同じ行に当たり、失敗の回数も
     * 別に数えられる。TrimStrings は前後の空白しか除かないので、途中の制御文字とタブはここで拒否する
     *
     * @return list<string>
     */
    public static function emailRules(): array
    {
        return ['bail', 'required', 'string', 'max:255', 'regex:/\A[\x21-\x7E]+\z/', 'email'];
    }

    /**
     * エンジニアとしてのプロフィール（エンジニアのロールのユーザーだけが持つ）
     *
     * @return HasOne<Engineer, $this>
     */
    public function engineer(): HasOne
    {
        return $this->hasOne(Engineer::class);
    }

    /**
     * クライアント担当者としての行（招待を受けたクライアント担当者のユーザーだけが持つ）
     *
     * @return HasOne<ClientContact, $this>
     */
    public function clientContact(): HasOne
    {
        return $this->hasOne(ClientContact::class);
    }

    /**
     * クライアント担当者として所属する会社（Client）の id。ClientContact の無いユーザーは null。
     * 氏名とメールアドレスは要らないので読まない（ExecPlan 017 U2）
     */
    public function contactClientId(): ?int
    {
        return $this->loadMissing('clientContact:id,user_id,client_id')->clientContact?->client_id;
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role' => UserRole::class,
        ];
    }
}

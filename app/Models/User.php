<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\UserRole;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

// role と is_active は一括代入の対象にしない（リクエストの値で、ロールや、ログインできるかを変えられないようにする）。属性へ直接代入する
/**
 * @property UserRole $role キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 * @property bool|null $is_active 無効にしたエージェントは false。取り出していなければ、本番では null。直に読まず isDeactivated() を使う
 *                                （クライアント担当者の無効は、ここには出ない。data-model.md「3.1」）
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /** @var array<string, mixed> 作ったばかりのモデルでも、DB の既定値と同じに読めるようにする */
    protected $attributes = ['is_active' => true];

    /** 会社と、無効かの判定に使う列だけを読む */
    private const CONTACT_COLUMNS = 'clientContact:id,user_id,client_id,is_active';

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
     * 担当している見込みエンジニア
     *
     * @return HasMany<EngineerLead, $this>
     */
    public function assignedLeads(): HasMany
    {
        return $this->hasMany(EngineerLead::class, 'assigned_agent_id');
    }

    /**
     * クライアント担当者として所属する会社（Client）の id。ClientContact の無いユーザーと、無効の担当者は null
     * （無効の人は EnsureContactIsActive が先に止める。かけ忘れたルートへの備え。ExecPlan 024 U3）。
     * 氏名とメールアドレスは要らないので読まない（ExecPlan 017 U2）
     */
    public function contactClientId(): ?int
    {
        $contact = $this->loadMissing(self::CONTACT_COLUMNS)->clientContact;

        return $contact?->is_active === true ? $contact->client_id : null;
    }

    /**
     * 無効にされた人か（ログインの可否を決める。access-control-and-roles.md「6.8」「6.14」）。無効かどうかの判定はここだけに置く
     *
     * - エージェント: is_active が true と読めたときだけ有効。列の取り忘れ（本番では null）で、無効の人を通さない
     * - クライアント担当者: ClientContact の行が無効なら無効。行の無い人は止めない。前に読んだ値を使わず、呼ぶたびに DB を読む
     * - オーナーとエンジニアは、無効にできない
     *
     * 列を絞って読むときは、role と is_active の両方を取り出す（role が無いと、本番では有効と扱う）。問い合わせで絞る条件は、下の withoutDeactivatedAgents()
     */
    public function isDeactivated(): bool
    {
        return match ($this->role) {
            UserRole::Agent => $this->is_active !== true,
            UserRole::ClientContact => $this->load(self::CONTACT_COLUMNS)->clientContact?->is_active === false,
            default => false,
        };
    }

    /**
     * 無効のエージェントを除く（isDeactivated() のエージェントの分と同じ条件）。無効のクライアント担当者は除かない
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withoutDeactivatedAgents(Builder $query): void
    {
        $query->where(fn (Builder $either) => $either->where('role', '!=', UserRole::Agent)->orWhere('is_active', true));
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
            'is_active' => 'boolean',
        ];
    }
}

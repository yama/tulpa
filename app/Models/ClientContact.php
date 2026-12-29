<?php

namespace App\Models;

use Database\Factories\ClientContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

// クライアント担当者。ユーザーは本人が登録してからできるので、無いこともある（requirements.md「3.4」）。
// client_id・user_id・is_active は一括代入の対象にしない（リクエストの値で、持ち主や、ログインできるかを変えられないようにする）
/**
 * @property bool $is_active 無効（false）の人はログインできない（access-control-and-roles.md「6.8」）
 */
#[Fillable(['name', 'email'])]
class ClientContact extends Model
{
    /** @use HasFactory<ClientContactFactory> */
    use HasFactory;

    /**
     * 新しい担当者は有効
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['is_active' => true];

    /**
     * 所属するクライアント
     *
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * ログインするユーザー（無いこともある）
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * この担当者への招待（登録も取り消しもされていないもの）
     *
     * @return HasOne<Invitation, $this>
     */
    public function invitation(): HasOne
    {
        return $this->hasOne(Invitation::class);
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}

<?php

namespace App\Models;

use Database\Factories\EngineerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

// 正式登録されたエンジニア。氏名とメールアドレスは User が持つ。
// user_id と engineer_lead_id は一括代入の対象にしない（リクエストの値で持ち主を変えられないようにする）
#[Fillable([])]
class Engineer extends Model
{
    /** @use HasFactory<EngineerFactory> */
    use HasFactory;

    /**
     * ログインするユーザー
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * 正式登録の元になった見込みエンジニア（無いこともある）
     *
     * @return BelongsTo<EngineerLead, $this>
     */
    public function engineerLead(): BelongsTo
    {
        return $this->belongsTo(EngineerLead::class);
    }

    /**
     * スキルシート（1人に1件で、上書きする）
     *
     * @return HasOne<SkillSheet, $this>
     */
    public function skillSheet(): HasOne
    {
        return $this->hasOne(SkillSheet::class);
    }

    /**
     * エンジニアの契約（案件・当事者の組み合わせ・期間ごと）
     *
     * @return HasMany<Contract, $this>
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }
}

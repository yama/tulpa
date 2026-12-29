<?php

namespace App\Models;

use Database\Factories\EngineerLeadFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

// 見込みエンジニア（登録フォームから入った、正式登録の前の人）。同意の日時と示した文はサーバーが決めるので、一括代入の対象にしない（ExecPlan 028）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property Carbon|null $consented_at
 */
#[Fillable(['name', 'email', 'residence', 'years_of_experience', 'skills', 'desired_work_style', 'profile_text'])]
class EngineerLead extends Model
{
    /** @use HasFactory<EngineerLeadFactory> */
    use HasFactory;

    /**
     * この見込みから正式登録されたエンジニア
     *
     * @return HasOne<Engineer, $this>
     */
    public function engineer(): HasOne
    {
        return $this->hasOne(Engineer::class);
    }

    /**
     * この見込みからの招待（登録も取り消しもされていないもの）
     *
     * @return HasOne<Invitation, $this>
     */
    public function invitation(): HasOne
    {
        return $this->hasOne(Invitation::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'years_of_experience' => 'integer',
            'consented_at' => 'datetime',
        ];
    }
}

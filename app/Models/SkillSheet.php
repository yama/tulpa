<?php

namespace App\Models;

use Database\Factories\SkillSheetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// スキルシート。engineer_id は一括代入の対象にしない（リクエストの値で持ち主を変えられないようにする）
#[Fillable(['skills', 'ai_skills', 'experience'])]
class SkillSheet extends Model
{
    /** @use HasFactory<SkillSheetFactory> */
    use HasFactory;

    /**
     * スキルシートの持ち主
     *
     * @return BelongsTo<Engineer, $this>
     */
    public function engineer(): BelongsTo
    {
        return $this->belongsTo(Engineer::class);
    }
}

<?php

namespace App\Models;

use App\Enums\ContractPartyType;
use Database\Factories\ContractFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// 契約（1エンジニア・1案件・1つの当事者の組み合わせの契約条件。project-contract-lifecycle.md「4」）。
// 登録・条件の変更・途中終了の操作（app/Actions）だけで作り変えるので、一括代入できる列を持たない（ExecPlan 010 の Decision Log）
/**
 * キャストした値（Larastan はマイグレーションから文字列と読むので、型を明示する）
 *
 * @property ContractPartyType $contract_party_type
 * @property Carbon $start_date
 * @property Carbon $end_date
 */
#[Fillable([])]
class Contract extends Model
{
    /** @use HasFactory<ContractFactory> */
    use HasFactory;

    /**
     * 契約の案件
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * 契約のエンジニア
     *
     * @return BelongsTo<Engineer, $this>
     */
    public function engineer(): BelongsTo
    {
        return $this->belongsTo(Engineer::class);
    }

    /**
     * 属性の型変換の定義
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'contract_party_type' => ContractPartyType::class,
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }
}

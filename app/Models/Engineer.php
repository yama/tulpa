<?php

namespace App\Models;

use App\Enums\ContractPartyType;
use Carbon\CarbonImmutable;
use Database\Factories\EngineerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

// 正式登録されたエンジニア。氏名とメールアドレスは User が持つ。
// user_id と engineer_lead_id は一括代入の対象にしない（リクエストの値で持ち主を変えられないようにする）
#[Fillable([])]
class Engineer extends Model
{
    /** @use HasFactory<EngineerFactory> */
    use HasFactory;

    /** 稼働中か（withActive() が足す列の名前。列は持たず、問い合わせのたびに契約から導く） */
    private const ACTIVE = 'is_active';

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

    /**
     * 稼働中か（ExecPlan 011 U7）を、問い合わせに足す。稼働中は、$today を期間に含む agent_engineer か client_engineer_direct の
     * 契約があること。agent_client の契約は数えない（project-contract-lifecycle.md「4.3」）。
     * $today は日本時間の今日で、呼ぶ側が求めて渡す。足した値は isActive() で読む
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withActive(Builder $query, CarbonImmutable $today): void
    {
        $date = $today->toDateString();

        $query->withExists([
            'contracts as '.self::ACTIVE => fn (Builder $contracts) => $contracts
                ->whereIn('contract_party_type', [ContractPartyType::AgentEngineer->value, ContractPartyType::ClientEngineerDirect->value])
                ->where('start_date', '<=', $date)
                ->where('end_date', '>=', $date),
        ]);
    }

    /**
     * 稼働中か（withActive() で取り出したエンジニアだけ。取り出していなければ例外）
     */
    public function isActive(): bool
    {
        $active = $this->getAttribute(self::ACTIVE);

        return is_bool($active) ? $active : throw new LogicException("エンジニア {$this->id} の稼働中かを取り出していない（withActive() を使う）");
    }
}

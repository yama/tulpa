<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * 見込みエンジニアの重複の候補（ExecPlan 028 U4。open-questions.md「2.14」）。メールアドレスが同じ、ほかの見込みと User。
 *
 * - 同じかは DB の照合順序で比べる（大文字と小文字を区別しない）。PHP では比べない
 * - その見込みから正式登録された本人の User は候補にしない
 * - エージェントとオーナーの画面にだけ出す
 */
final class EngineerLeadDuplicates
{
    /**
     * 正式登録の前の見込みのうち、重複の候補があるものの id（一覧用。人数によらず問い合わせは1回）
     *
     * @return list<int>
     */
    public function unregisteredLeadIds(): array
    {
        $ids = EngineerLead::query()
            ->whereDoesntHave('engineer')
            ->where(fn (Builder $query) => $query
                ->whereIn('email', EngineerLead::query()->select('email')->groupBy('email')->havingRaw('count(*) > 1'))
                ->orWhereIn('email', User::query()->select('email')))
            ->get(['id']);

        return array_values($ids->map(fn (EngineerLead $lead): int => $lead->id)->all());
    }

    /**
     * メールアドレスが同じ、ほかの見込み（正式登録済みも含む。登録の古い順）
     *
     * @return Collection<int, EngineerLead>
     */
    public function leads(EngineerLead $lead): Collection
    {
        return EngineerLead::query()->where('email', $lead->email)->whereKeyNot($lead->id)
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'name', 'created_at', 'status']);
    }

    /**
     * メールアドレスが同じ User（この見込みから正式登録された本人は除く。User のメールアドレスは一意なので1人まで）
     */
    public function account(EngineerLead $lead): ?User
    {
        return User::query()->where('email', $lead->email)
            ->whereDoesntHave('engineer', fn (Builder $query) => $query->where('engineer_lead_id', $lead->id))
            ->with(['engineer' => fn ($query) => $query->select(['id', 'user_id'])])
            ->first(['id', 'role']);
    }

    /**
     * account() の User の、エンジニアの詳細へ進める Engineer（ほかのロールなら null）
     */
    public static function engineerOf(User $account): ?Engineer
    {
        return $account->role === UserRole::Engineer ? $account->engineer : null;
    }
}

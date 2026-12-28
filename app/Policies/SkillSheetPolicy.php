<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\SkillSheet;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class SkillSheetPolicy extends EngineerDataPolicy
{
    /**
     * エンジニアには、自分のスキルシートだけを見せる
     */
    public function view(User $user, SkillSheet $skillSheet): Response
    {
        return $this->allowView($user, self::isOwn($user, $skillSheet));
    }

    /**
     * 登録は、Engineer のあるエンジニア本人だけ（access-control-and-roles.md「4」の補足。ExecPlan 018 U1）。オーナーとエージェントは閲覧だけ。
     * 誰のものを作るかはここでは分からないので、呼ぶ側がログインしている人を持ち主にする。
     * 削除は書かない（書かない操作は、Laravel がすべて拒否する）
     */
    public function create(User $user): bool
    {
        return $user->role === UserRole::Engineer && $user->engineer !== null;
    }

    /**
     * 編集は、エンジニア本人だけ（ExecPlan 018 U2）。ほかは、閲覧できるオーナーとエージェントも含めて 404（本人の記録だけを直せる
     * WorkRecordPolicy と揃える。「6.4」の「他人のデータは 404」）
     */
    public function update(User $user, SkillSheet $skillSheet): Response
    {
        return $user->role === UserRole::Engineer && self::isOwn($user, $skillSheet)
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    /**
     * ユーザーのスキルシートか。一覧から取り出したスキルシートでも N+1 にならないよう、スキルシートでなくユーザーの側の関連から比べる。
     * Engineer の無いユーザーと持ち主の無いスキルシートを、null どうしで一致させない
     */
    private static function isOwn(User $user, SkillSheet $skillSheet): bool
    {
        $engineer = $user->engineer;

        return $engineer !== null && $engineer->id === $skillSheet->engineer_id;
    }
}

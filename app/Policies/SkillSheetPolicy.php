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
        // 一覧から取り出したスキルシートでも N+1 にならないよう、スキルシートでなくユーザーの側の関連から比べる。
        // Engineer の無いユーザーと持ち主の無いスキルシートを、null どうしで一致させない
        $engineer = $user->engineer;

        return $this->allowView($user, $engineer !== null && $engineer->id === $skillSheet->engineer_id);
    }

    /**
     * 登録は、Engineer のあるエンジニア本人だけ（access-control-and-roles.md「4」の補足。ExecPlan 018 U1）。オーナーとエージェントは閲覧だけ。
     * 誰のものを作るかはここでは分からないので、呼ぶ側がログインしている人を持ち主にする。
     * 編集と削除は書かない（書かない操作は、Laravel がすべて拒否する）
     */
    public function create(User $user): bool
    {
        return $user->role === UserRole::Engineer && $user->engineer !== null;
    }
}

<?php

namespace App\Policies;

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
}

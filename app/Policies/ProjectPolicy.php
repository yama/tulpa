<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ProjectPolicy extends EngineerDataPolicy
{
    /**
     * エンジニアにもクライアント担当者にも、自分の契約の案件・自社の案件でも見せない。行に単価レンジが入るため。
     * 契約の画面に出す案件名は、契約の閲覧に含める（access-control-and-roles.md「4」の補足）
     */
    public function view(User $user, Project $project): Response
    {
        return $this->allowView($user, isOwn: false);
    }
}

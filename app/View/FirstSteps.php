<?php

namespace App\View;

use App\Enums\InvitationType;
use App\Models\Client;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Models\User;

/**
 * 導入した直後のダッシュボードの「はじめに」（ExecPlan 039 U2。ui-and-screen-design.md「3.2」、open-questions.md「2.26」）。
 * クライアント・エンジニア・見込みエンジニアが1件も無く、対応も無い間だけ、登録と招待の画面へのリンクを出す。招待しただけでは消えない。
 * 進み具合や残りの数は持たない。その人が使えない画面へのリンクは出さない。
 * オーナーには、画面がデモを始めるボタンも添える（ExecPlan 040 U1。招待があると、ボタンは出るが、始めるときに断る）
 */
final class FirstSteps
{
    /**
     * 出すリンク（行き先と文）。出さないときは空
     *
     * @param  list<DashboardTask>  $tasks  今ある対応
     * @return array<string, string>
     */
    public static function links(User $user, array $tasks): array
    {
        if ($tasks !== [] || Client::query()->exists() || Engineer::query()->exists() || EngineerLead::query()->exists()) {
            return [];
        }

        return array_filter([
            route('agent.clients.create') => $user->can('create', Client::class) ? 'クライアントを登録する' : null,
            route('agent.engineers.invitations.create') => $user->can('create', [Invitation::class, InvitationType::Engineer]) ? 'エンジニアを招待する' : null,
            route('owner.agents.invitations.create') => $user->can('create', [Invitation::class, InvitationType::Agent]) ? 'エージェントを招待する' : null,
        ]);
    }
}

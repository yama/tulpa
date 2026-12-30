<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * エージェントを無効にする・有効に戻す（ExecPlan 032 U1。access-control-and-roles.md「6.14」）
 *
 * - 変えるのは有効かどうかだけ。担当の見込みエンジニア・確認の履歴・面談メモ・渡した登録リンクは変えない。
 *   ログイン中の人は、次の要求で EnsureContactIsActive が止める
 * - 最後の1人のエージェントも無効にできる。既に同じ状態なら、そのまま
 * - エージェントでない人（オーナーを含む）は断る。画面からは UserPolicy が先に 404 にするので、ここへ来るのは呼び方の誤り。DB の CHECK 制約も拒む
 * - 行をロックして読み直し、同時に届いた操作を1つずつ済ませる
 */
final class ChangeAgentActivation
{
    public function handle(User $found, bool $isActive): void
    {
        DB::transaction(function () use ($found, $isActive): void {
            $agent = User::query()->whereKey($found->id)->where('role', UserRole::Agent)->lockForUpdate()->first(['id'])
                ?? throw new LogicException("ユーザー {$found->id} は登録済みのエージェントでない");
            $agent->is_active = $isActive;
            $agent->save();
        });
    }
}

<?php

namespace App\Actions;

use App\Exceptions\InvitationGoneException;
use App\Models\Invitation;
use Illuminate\Support\Facades\DB;

/**
 * 招待を取り消す（行を消す。ExecPlan 023 U2。access-control-and-roles.md「6.7」）。登録リンクは使えなくなる
 *
 * - 版は見ない。古い画面からでも、その人を招待しないという意図は変わらないため（ExecPlan 023 の Decision Log）
 * - 招待の後に同じメールアドレスの User ができていても取り消せる（その User は変えない）
 * - 招待の行をロックしてから読む。外側のトランザクションの中から呼ばない（ContractRules）
 */
final class CancelInvitation
{
    /**
     * @throws InvitationGoneException 登録か取り消しが先に済んだ
     */
    public function handle(Invitation $found): void
    {
        DB::transaction(fn (): ?bool => InvitationRules::lockListed($found)->delete());
    }
}

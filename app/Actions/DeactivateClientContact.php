<?php

namespace App\Actions;

use App\Models\ClientContact;
use App\Models\Invitation;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * クライアント担当者を無効にする。招待が残っていれば一緒に消し、渡した登録リンクを使えなくする（ExecPlan 024 U3。access-control-and-roles.md「6.8」）
 *
 * - User・担当者の行・確認と差戻しの履歴は変えない。ログイン中の人は、次の要求で EnsureContactIsActive が止める
 * - 会社で最後の有効な担当者でも無効にできる。既に無効なら、無効のまま
 * - 担当者の行をロックしてから、招待を読んで消す。招待を作る・変える操作は、どれも先に担当者の行をロックするので、間に割り込まない。
 *   外側のトランザクションの中から呼ばない（ContractRules）
 */
final class DeactivateClientContact
{
    public function handle(ClientContact $found): void
    {
        DB::transaction(function () use ($found): void {
            $contact = InvitationRules::lockContact($found->id) ?? throw new LogicException("担当者 {$found->id} の行が無い");

            // 主キーで消す（InvitationRules のデッドロックの説明）
            $invitationId = Invitation::query()->where('client_contact_id', $contact->id)->value('id');
            if ($invitationId !== null) {
                Invitation::query()->whereKey($invitationId)->delete();
            }

            $contact->is_active = false;
            $contact->save();
        });
    }
}

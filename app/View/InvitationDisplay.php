<?php

namespace App\View;

use App\Enums\InvitationType;
use App\Models\Invitation;
use LogicException;

/**
 * 登録リンクを出す画面の、招待の種類で変わる値（ExecPlan 024 U1・U2）
 */
final class InvitationDisplay
{
    /**
     * リンクを見失ったときにすること
     */
    public static function lostLinkGuide(Invitation $invitation): string
    {
        return match ($invitation->type) {
            InvitationType::Engineer => '見失ったときは、エンジニアの一覧の「招待中」から再発行できます。',
            InvitationType::ClientContact => '見失ったときは、クライアントの詳細の「クライアント担当者」から再発行できます。',
        };
    }

    /**
     * 招待した人の載る画面（戻り先）の URL
     */
    public static function backUrl(Invitation $invitation): string
    {
        return match ($invitation->type) {
            InvitationType::Engineer => route('agent.engineers.index'),
            InvitationType::ClientContact => route('agent.clients.show', $invitation->clientContact->client_id
                ?? throw new LogicException("招待 {$invitation->id} の担当者の行が無い")),
        };
    }

    public static function backLabel(Invitation $invitation): string
    {
        return match ($invitation->type) {
            InvitationType::Engineer => 'エンジニアの一覧へ戻る',
            InvitationType::ClientContact => 'クライアントの詳細へ戻る',
        };
    }
}

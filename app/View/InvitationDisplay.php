<?php

namespace App\View;

use App\Enums\InvitationType;
use App\Models\Invitation;
use LogicException;

/**
 * 登録リンクを出す画面の、招待の種類で変わる値（ExecPlan 024 U1・U2、030 U1）
 */
final class InvitationDisplay
{
    /** エージェントの招待で、登録した人ができること（access-control-and-roles.md「6.12」） */
    public const AGENT_SCOPE = '登録した人は、エージェントとして、すべてのクライアント・案件・契約・エンジニアを見て、扱えます。';

    /**
     * 登録した人が扱える範囲の注意（無ければ null。担当者の分は、招待の入力の画面に出す）
     */
    public static function scopeNotice(Invitation $invitation): ?string
    {
        return match ($invitation->type) {
            InvitationType::Agent => self::AGENT_SCOPE,
            InvitationType::Engineer, InvitationType::ClientContact => null,
        };
    }

    /**
     * リンクを見失ったときにすること
     */
    public static function lostLinkGuide(Invitation $invitation): string
    {
        return match ($invitation->type) {
            InvitationType::Engineer => '見失ったときは、エンジニアの一覧の「招待中」から再発行できます。',
            InvitationType::ClientContact => '見失ったときは、クライアントの詳細の「クライアント担当者」から再発行できます。',
            // 再発行の画面は ExecPlan 030 U2 で作る
            InvitationType::Agent => '見失うと、もう一度出すことはできません。',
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
            InvitationType::Agent => route('owner.agents.invitations.create'),
        };
    }

    public static function backLabel(Invitation $invitation): string
    {
        return match ($invitation->type) {
            InvitationType::Engineer => 'エンジニアの一覧へ戻る',
            InvitationType::ClientContact => 'クライアントの詳細へ戻る',
            InvitationType::Agent => 'エージェントの招待へ戻る',
        };
    }
}

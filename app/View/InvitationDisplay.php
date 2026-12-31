<?php

namespace App\View;

use App\Enums\InvitationType;
use App\Models\Invitation;
use LogicException;

/**
 * 登録リンクを出す画面の、招待の種類で変わる値（ExecPlan 024 U1・U2、030 U1・U2）と、メールの結果の表記（035 U3）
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
            InvitationType::Agent => '見失ったときは、エージェントの一覧の「招待中」から再発行できます。',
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
            InvitationType::Agent => route('owner.agents.index'),
        };
    }

    public static function backLabel(Invitation $invitation): string
    {
        return match ($invitation->type) {
            InvitationType::Engineer => 'エンジニアの一覧へ戻る',
            InvitationType::ClientContact => 'クライアントの詳細へ戻る',
            InvitationType::Agent => 'エージェントの一覧へ戻る',
        };
    }

    /**
     * 登録リンクのメールの結果の表記（例: 送れなかった（2027-01-05 10:00）。送信サーバーが断りました。）
     */
    public static function mailResult(Invitation $invitation): string
    {
        $result = $invitation->mail_result;
        if ($result === null) {
            return '記録なし';
        }
        if ($invitation->isMailUnknown()) {
            return '送れたか分からない（'.$invitation->mail_recorded_at?->format('Y-m-d H:i').'）。'.Invitation::MAIL_UNKNOWN_AFTER_MINUTES.'分たっても結果が付いていません。本人に届いていなければ、再発行できます。';
        }

        return "{$result->label()}（{$invitation->mail_recorded_at?->format('Y-m-d H:i')}）"
            .($invitation->mail_reason === null ? '' : "。{$invitation->mail_reason->label()}。");
    }
}

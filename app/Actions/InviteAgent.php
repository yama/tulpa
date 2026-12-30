<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Models\Invitation;

/**
 * エージェントを招待し、登録リンクを発行する（ExecPlan 030 U1。access-control-and-roles.md「6.12」）。発行の規則は IssueInvitation。
 * 呼べるのはオーナーだけ（InvitationPolicy。呼ぶ側が確かめる）
 *
 * - 見込みエンジニアや、未招待のクライアント担当者と同じメールアドレスでも招待する。それらの行とは結ばない
 * - 確かめた後に、同じメールアドレスの招待と登録がどちらも済んでいたときは、登録のときに使えないリンクになる（InviteEngineer と同じ）
 */
final class InviteAgent
{
    /** エージェントがエンジニアか担当者を招待しようとしたときにも出る。オーナーの画面へは案内しない */
    public const INVITED = 'このメールアドレスの人は、既に招待されています。';

    public function __construct(private readonly IssueInvitation $issue) {}

    /**
     * @throws LinkNotIssuableException 登録リンクを出せない設定
     * @throws InvitationRefusedException 登録済みか招待中のメールアドレス
     */
    public function handle(string $name, string $email): IssuedInvitation
    {
        return $this->issue->handle(InvitationType::Agent, $name, $email, fn (Invitation $invitation): bool => $invitation->save());
    }
}

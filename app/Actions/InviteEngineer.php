<?php

namespace App\Actions;

use App\Exceptions\InvitationRefusedException;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * エンジニアを招待し、登録リンクを発行する（ExecPlan 023 U1。access-control-and-roles.md「6.7」）
 *
 * - 登録済みと招待中（期限切れも含む）のメールアドレスには作らない。大文字の綴りの違いは、照合順序のとおり同じと見なす
 * - 確かめた後に同じメールアドレスの招待が割り込んだら、招待の表の一意制約が止め、同じ理由の拒否にする。登録済みのほうが割り込んだ
 *   招待は、登録のときに使えないリンクになる（RegisterInvitedEngineer）
 */
final class InviteEngineer
{
    public const REGISTERED = 'このメールアドレスは既に登録されています。';

    public const INVITED = 'このメールアドレスの人は、既に招待しています。新しい登録リンクが要るときは、エンジニアの一覧の「招待中」から再発行してください。';

    /**
     * @throws InvitationRefusedException 登録済みか招待中のメールアドレス
     */
    public function handle(string $name, string $email): IssuedInvitation
    {
        if (User::query()->where('email', $email)->exists()) {
            throw new InvitationRefusedException(self::REGISTERED);
        }
        if (Invitation::query()->where('email', $email)->exists()) {
            throw new InvitationRefusedException(self::INVITED);
        }

        $token = InvitationRules::newToken();
        $invitation = new Invitation(['name' => $name, 'email' => $email]);
        $invitation->uuid = InvitationRules::newUuid();
        $invitation->token_hash = InvitationRules::hash($token);
        $invitation->expires_at = InvitationRules::newExpiry();
        $invitation->version = 1;

        try {
            $invitation->save();
        } catch (UniqueConstraintViolationException) {
            throw new InvitationRefusedException(self::INVITED);
        }

        return new IssuedInvitation($invitation, $token);
    }
}

<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\InvitationRefusedException;
use App\Models\Invitation;
use App\Models\User;

/**
 * 招待するメールアドレスの確かめ。招待の種類をまたいで、登録済みと招待中（期限切れも含む）を断る（access-control-and-roles.md「6.7」）。
 * 大文字の綴りの違いは、照合順序のとおり同じと見なす
 */
final class InvitationEmail
{
    /** 招待が割り込んで保存できなかったのに、断る文を選ぶときには、その招待がもう無かった */
    public const CHANGED = 'このメールアドレスの招待が、同時に操作されました。招待は作っていません。もう一度送ってください。';

    /**
     * 招待中かを、登録済みかより先に読む。逆だと、間に登録が済んで招待が消えたとき、どちらでもないと見なす
     *
     * @throws InvitationRefusedException 登録済みか招待中のメールアドレス
     */
    public static function assertAvailable(string $email): void
    {
        $invitation = self::invitation($email);

        if (User::query()->where('email', $email)->exists()) {
            throw new InvitationRefusedException(InviteEngineer::REGISTERED);
        }
        if ($invitation !== null) {
            throw self::invited($invitation);
        }
    }

    /**
     * 確かめた後に、同じメールアドレスの招待が割り込み、招待の表の一意制約が保存を止めたときの例外。保存のトランザクションが終わってから呼ぶ
     */
    public static function interrupted(string $email): InvitationRefusedException
    {
        $invitation = self::invitation($email);

        return $invitation === null ? new InvitationRefusedException(self::CHANGED) : self::invited($invitation);
    }

    private static function invitation(string $email): ?Invitation
    {
        return Invitation::query()->where('email', $email)->first(['id', 'type']);
    }

    private static function invited(Invitation $invitation): InvitationRefusedException
    {
        return new InvitationRefusedException(match ($invitation->type) {
            InvitationType::Engineer => InviteEngineer::INVITED,
            InvitationType::ClientContact => InviteClientContact::INVITED,
        });
    }
}

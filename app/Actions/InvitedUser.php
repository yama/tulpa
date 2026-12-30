<?php

namespace App\Actions;

use App\Exceptions\UnusableInvitationException;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * 招待から User を作る。どの種類の登録も使う（RegisterInvitedEngineer・RegisterInvitedClientContact。access-control-and-roles.md「6.7」）。
 *
 * ロールは招待の種類、メールアドレスは招待の値で決まる。ロックした招待を渡し、トランザクションの中で呼ぶ
 */
final class InvitedUser
{
    /**
     * @param  string  $passwordHash  ハッシュにしたパスワード（平文を渡すと、トレースの引数に残る。CreateFirstOwner と同じ）
     *
     * @throws UnusableInvitationException 招待の後に、同じメールアドレスの User ができていた
     */
    public static function create(Invitation $invitation, string $name, #[SensitiveParameter] string $passwordHash): User
    {
        $user = new User(['name' => $name, 'email' => $invitation->email, 'password' => $passwordHash]);
        $user->role = $invitation->type->role();

        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            // 例外の文にはメールアドレスとパスワードのハッシュが入るので、つながない
            Log::warning('招待のメールアドレスのユーザーが既にいるので、登録を断った', ['invitation_id' => $invitation->id]);

            throw new UnusableInvitationException;
        }

        return $user;
    }
}

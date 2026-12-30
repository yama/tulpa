<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\UnusableInvitationException;
use App\Models\Invitation;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * 招待から User を作る。どの種類の登録も使う（RegisterInvitedEngineer・RegisterInvitedClientContact・RegisterInvitedAgent。access-control-and-roles.md「6.7」）。
 *
 * ロールは招待の種類、メールアドレスは招待の値で決まる
 */
final class InvitedUser
{
    /**
     * 招待された本人の登録。User を作り、$attach で User に結ぶ行を作り、招待を消す。担当者の行もロックする担当者の登録は、これを使わない
     * （RegisterInvitedClientContact）
     *
     * - 受け取るのは氏名とパスワードだけ。$type と違う種類の招待は受け付けない
     * - 招待の行をロックしてから読む。同じリンクの2つ目は、1つ目が行を消した後に読むので、使えないリンクになる。
     *   ロックを待つ間に再発行か取り消しが済んだときも同じ。
     *   外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に決まらないように。ContractRules）
     * - 途中で失敗したら、User も招待の消し込みも残らない
     *
     * @param  (Closure(User, Invitation): mixed)|null  $attach
     *
     * @param-immediately-invoked-callable $attach
     *
     * @throws UnusableInvitationException 使えないリンク。招待の後に、同じメールアドレスの User ができていたときも含む
     */
    public static function register(
        InvitationType $type,
        #[SensitiveParameter] string $token,
        string $name,
        #[SensitiveParameter] string $password,
        ?Closure $attach = null,
    ): void {
        $found = InvitationRules::usable($token);
        InvitationRules::assertType($found, $type);

        // 時間のかかるハッシュは、ロックの前に済ませる
        $passwordHash = Hash::make($password);

        DB::transaction(function () use ($found, $token, $name, $passwordHash, $attach): void {
            $invitation = InvitationRules::lockUsable($found, $token);
            $user = self::create($invitation, $name, $passwordHash);
            if ($attach !== null) {
                $attach($user, $invitation);
            }

            $invitation->delete();
        });
    }

    /**
     * User だけを作る。ロックした招待を渡し、トランザクションの中で呼ぶ
     *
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

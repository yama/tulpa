<?php

namespace App\Actions;

use App\Enums\UserRole;
use App\Exceptions\UnusableInvitationException;
use App\Models\Engineer;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * 招待された本人が登録する。エンジニアの User と Engineer を作り、招待を消す（ExecPlan 023 U1・U3。access-control-and-roles.md「6.7」）
 *
 * - 受け取るのは氏名とパスワードだけ。ロールは招待の種類（エンジニア）、メールアドレスと元の見込みは招待の値で決まる
 * - 招待の行をロックしてから読む。同じリンクの2つ目は、1つ目が行を消した後に読むので、使えないリンクになる。
 *   ロックを待つ間に再発行か取り消しが済んだときも同じ。
 *   外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に決まらないように。ContractRules）
 * - 途中で失敗したら、User も招待の消し込みも残らない
 * - パスワードはハッシュにしてから User に渡す（平文を渡すと、トレースの引数に残る。CreateFirstOwner と同じ）
 */
final class RegisterInvitedEngineer
{
    /**
     * @throws UnusableInvitationException 使えないリンク。招待の後に、同じメールアドレスの User ができていたときと、見込みが別の Engineer に結ばれていたときも含む
     */
    public function handle(#[SensitiveParameter] string $token, string $name, #[SensitiveParameter] string $password): void
    {
        $found = InvitationRules::usable($token);

        // 時間のかかるハッシュは、ロックの前に済ませる
        $passwordHash = Hash::make($password);

        DB::transaction(function () use ($found, $token, $name, $passwordHash): void {
            $invitation = InvitationRules::lockUsable($found, $token);

            $user = new User(['name' => $name, 'email' => $invitation->email, 'password' => $passwordHash]);
            $user->role = UserRole::Engineer;

            try {
                $user->save();
            } catch (UniqueConstraintViolationException) {
                // 例外の文にはメールアドレスとパスワードのハッシュが入るので、つながない
                Log::warning('招待のメールアドレスのユーザーが既にいるので、登録を断った', ['invitation_id' => $invitation->id]);

                throw new UnusableInvitationException;
            }

            $engineer = new Engineer;
            $engineer->user_id = $user->id;
            $engineer->engineer_lead_id = $invitation->engineer_lead_id;

            try {
                $engineer->save();
            } catch (UniqueConstraintViolationException) {
                Log::warning('招待の見込みエンジニアが既に正式登録されているので、登録を断った', ['invitation_id' => $invitation->id]);

                throw new UnusableInvitationException;
            }

            $invitation->delete();
        });
    }
}

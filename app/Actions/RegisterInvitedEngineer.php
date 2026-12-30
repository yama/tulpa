<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\UnusableInvitationException;
use App\Models\Engineer;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * 招待された本人が登録する。エンジニアの User と Engineer を作り、招待を消す（ExecPlan 023 U1・U3。access-control-and-roles.md「6.7」）
 * 登録の規則は InvitedUser::register()。元の見込みは招待の値で決まる。ほかの種類の招待は受け付けない
 */
final class RegisterInvitedEngineer
{
    /**
     * @throws UnusableInvitationException 使えないリンク。招待の後に、同じメールアドレスの User ができていたときと、見込みが別の Engineer に結ばれていたときも含む
     */
    public function handle(#[SensitiveParameter] string $token, string $name, #[SensitiveParameter] string $password): void
    {
        InvitedUser::register(InvitationType::Engineer, $token, $name, $password, function (User $user, Invitation $invitation): void {
            $engineer = new Engineer;
            $engineer->user_id = $user->id;
            $engineer->engineer_lead_id = $invitation->engineer_lead_id;

            try {
                $engineer->save();
            } catch (UniqueConstraintViolationException) {
                Log::warning('招待の見込みエンジニアが既に正式登録されているので、登録を断った', ['invitation_id' => $invitation->id]);

                throw new UnusableInvitationException;
            }
        });
    }
}

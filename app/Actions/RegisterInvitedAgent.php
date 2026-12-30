<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\UnusableInvitationException;
use SensitiveParameter;

/**
 * 招待された本人が、エージェントとして登録する（ExecPlan 030 U1。access-control-and-roles.md「6.12」）。登録の規則は InvitedUser::register()。
 * エージェントは User だけで表すので、ほかの行は作らず、同じメールアドレスの見込みエンジニアや担当者の行も変えない
 */
final class RegisterInvitedAgent
{
    /**
     * @throws UnusableInvitationException 使えないリンク。招待の後に、同じメールアドレスの User ができていたときも含む
     */
    public function handle(#[SensitiveParameter] string $token, string $name, #[SensitiveParameter] string $password): void
    {
        InvitedUser::register(InvitationType::Agent, $token, $name, $password);
    }
}

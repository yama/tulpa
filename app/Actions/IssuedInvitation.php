<?php

namespace App\Actions;

use App\Models\Invitation;
use SensitiveParameter;

/**
 * 発行した招待と、登録リンクの元の値（ExecPlan 023）。元の値は応答の画面に出すだけで、保存・ログ・セッションへ渡さない
 */
final readonly class IssuedInvitation
{
    public function __construct(
        public Invitation $invitation,
        #[SensitiveParameter] public string $token,
    ) {}
}

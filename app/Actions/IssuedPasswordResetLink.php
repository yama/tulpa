<?php

namespace App\Actions;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * 出した再設定リンクと期限（ExecPlan 026 U1）。URL は人に見せるだけで、保存・ログ・セッションへ渡さない
 */
final readonly class IssuedPasswordResetLink
{
    public function __construct(
        #[SensitiveParameter] public string $url,
        public CarbonImmutable $expiresAt,
    ) {}
}

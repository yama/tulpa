<?php

namespace App\Actions;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * 出したばかりの、面談の補足を書くリンク（ExecPlan 036 U2）。元の値は応答の画面に出すだけで、保存・ログ・セッションへ渡さない
 */
final readonly class IssuedInterviewSupplementLink
{
    public function __construct(
        #[SensitiveParameter] public string $token,
        public CarbonImmutable $expiresAt,
    ) {}
}

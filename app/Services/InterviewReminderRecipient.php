<?php

namespace App\Services;

use App\Enums\InterviewReminderFallback;
use App\Enums\InterviewReminderMode;
use App\Enums\InterviewReminderRefusal;
use App\Models\User;

/**
 * 1つの送り方での、面談のリマインダーの宛先（ExecPlan 038 U3）。作るのは InterviewReminderRules
 */
final readonly class InterviewReminderRecipient
{
    /**
     * @param  string  $address  宛先のメールアドレス（知らせる相手が居なければ空）
     * @param  User|null  $agent  知らせる担当者（本人か共有アドレスへ送るなら null）
     * @param  InterviewReminderFallback|null  $fallback  担当者でなく共有アドレスへ送る理由
     * @param  InterviewReminderRefusal|null  $refusal  この送り方で送れない理由（宛先か、文に書く設定が足りないとき）
     * @param  list<string>  $problems  足りない設定と直し方
     */
    public function __construct(
        public InterviewReminderMode $mode,
        public string $address,
        public ?User $agent = null,
        public ?InterviewReminderFallback $fallback = null,
        public ?InterviewReminderRefusal $refusal = null,
        public array $problems = [],
    ) {}
}

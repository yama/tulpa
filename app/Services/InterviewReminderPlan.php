<?php

namespace App\Services;

use App\Enums\InterviewReminderRefusal;

/**
 * 面談のリマインダーを今送ると、誰へ送ることになるかと、送れない理由（ExecPlan 038 U1）。作るのは InterviewReminderRules
 */
final readonly class InterviewReminderPlan
{
    /**
     * @param  InterviewReminderRefusal|null  $refusal  送れない理由（送れるなら null）
     * @param  list<string>  $problems  足りない設定と直し方（設定で送れないときだけ）
     * @param  InterviewReminderRecipient  $recipient  今の送り方での宛先
     * @param  bool  $isDueAutomatically  自動で知らせる番か（当日の時刻になり、まだ知らせていない）。設定か相手が足りないだけなら true で、理由は $refusal に入る
     * @param  string  $openedKey  どの見込みかと、判定に使った値を表す文字列。画面が隠し欄に入れて送り、変わっていれば送らない
     */
    public function __construct(
        public ?InterviewReminderRefusal $refusal,
        public array $problems,
        public InterviewReminderRecipient $recipient,
        public bool $isDueAutomatically,
        public string $openedKey,
    ) {}
}

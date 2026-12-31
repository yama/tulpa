<?php

namespace App\Actions;

use App\Enums\EngineerLeadMailResult;
use App\Enums\EngineerLeadMailType;
use App\Exceptions\AcknowledgementNotResentException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\EngineerLeadMail;
use App\Models\User;
use App\Services\EngineerRegistrationSettings;
use App\Services\MailSettings;
use Illuminate\Support\Facades\DB;

/**
 * 受付完了メールを、エージェントかオーナーが手で送り直す（ExecPlan 033 U3。access-control-and-roles.md「6.15」）。行ってよい人かは、呼ぶ側が先に
 * 確かめる（EngineerLeadPolicy::update）
 *
 * - 見込みの行をロックしてから、送り直せるかを確かめ、「送信前」の行を足す。外側のトランザクションの中から呼ばない（読み取りの時点がロックの前に
 *   決まらないように。DeleteEngineerLead と同じ）
 * - 画面を開いたときに見えていた、いちばん新しい受付完了メールの記録の id を受け取り、今と違えば断る。2回押しても、2人が同時に押しても、届くのは1通になる
 * - 送るのは、確定してロックを外した後。送信サーバーを待つ間、見込みの削除とほかの人の操作を待たせない
 * - 前の行は変えない。24時間に2通の上限（RegistrationAcknowledgementLimit）には数えず、達していても送る
 */
final class ResendRegistrationAcknowledgement
{
    public const REGISTERED = 'この見込みエンジニアは正式登録済みなので、受付完了メールを送り直せません。';

    public const NOT_RECORDED = 'この見込みエンジニアには受付完了メールの記録が無いので、送り直せません。';

    public const ALREADY_RESENT = 'この画面を開いた後に、受付完了メールが送り直されました。今回は送っていません。下の「登録のメール」で結果を確かめ、まだ要るときは、もう一度送り直してください。';

    public const SENDING = '受付完了メールを送っている途中です。'.EngineerLeadMail::UNKNOWN_AFTER_MINUTES.'分たっても結果が付かなければ、送り直せます。';

    public const UNSENDABLE = 'メールを送れない設定なので、受付完了メールを送り直せません。';

    public function __construct(
        private readonly MailSettings $mail,
        private readonly EngineerRegistrationSettings $settings,
        private readonly SendRegistrationAcknowledgement $send,
    ) {}

    /**
     * @param  int|null  $seenMailId  画面を開いたときの、いちばん新しい受付完了メールの記録の id（無いか、形が違えば null）
     * @return EngineerLeadMail|null 結果の付いた記録。送っている間に見込みが消されていれば null
     *
     * @throws AcknowledgementNotResentException
     */
    public function handle(User $actor, EngineerLead $lead, ?int $seenMailId): ?EngineerLeadMail
    {
        if ($this->settingsProblems() !== []) {
            throw new AcknowledgementNotResentException(self::UNSENDABLE);
        }

        [$record, $registeredAt] = DB::transaction(function () use ($actor, $lead, $seenMailId): array {
            $current = EngineerLead::query()->whereKey($lead->id)->lockForUpdate()->firstOrFail(['id', 'created_at']);
            if (Engineer::query()->where('engineer_lead_id', $current->id)->exists()) {
                throw new AcknowledgementNotResentException(self::REGISTERED);
            }

            $latest = $current->latestAcknowledgement()->first() ?? throw new AcknowledgementNotResentException(self::NOT_RECORDED);
            if ($latest->id !== $seenMailId) {
                throw new AcknowledgementNotResentException(self::ALREADY_RESENT);
            }
            if (self::isSending($latest)) {
                throw new AcknowledgementNotResentException(self::SENDING);
            }

            return [EngineerLeadMail::recordPending($current, EngineerLeadMailType::RegistrationAcknowledgement, $actor), $current->created_at ?? $latest->recorded_at];
        });

        $this->send->resend($record, $registeredAt);

        return $record->fresh();
    }

    /**
     * まだ結果が付かず、送っている途中と見なすか
     */
    public static function isSending(EngineerLeadMail $mail): bool
    {
        return $mail->result === EngineerLeadMailResult::Pending && ! $mail->isUnknown();
    }

    /**
     * 送れない設定の理由と直し方のすべて（送れるなら空）。会社名と問い合わせ先は、登録フォームを閉じた後に消されていることがある
     *
     * @return list<string>
     */
    public function settingsProblems(): array
    {
        return array_values(array_filter([
            ...$this->mail->refusals(),
            $this->settings->companyName() === '' ? '会社名（ENGINEER_REGISTRATION_COMPANY_NAME）がありません。' : '',
            $this->settings->contact() === '' ? '問い合わせ先（ENGINEER_REGISTRATION_CONTACT）がありません。' : '',
        ], fn (string $problem): bool => $problem !== ''));
    }
}

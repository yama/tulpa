<?php

namespace App\Services;

use App\Enums\EngineerLeadMailReason;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * 新規登録の通知の設定（ExecPlan 033 U1。access-control-and-roles.md「6.15」）。共有アドレスと、通知を送らない理由を返す。
 * メールを送れる設定かの判定は MailSettings に任せ、ここには作らない。通知を送れなくても、登録フォームは開く
 */
final class RegistrationNoticeSettings
{
    private const ENV = 'ENGINEER_REGISTRATION_NOTIFICATION_ADDRESS';

    public function __construct(private readonly MailSettings $mail) {}

    /**
     * 通知を送らない理由の種類（送るなら null）。共有アドレスとメールの設定の両方が足りないときは、共有アドレスのほうを返す
     */
    public function skipReason(): ?EngineerLeadMailReason
    {
        return $this->addressProblem() ?? ($this->mail->isSendable() ? null : EngineerLeadMailReason::MailUnsendable);
    }

    /**
     * 通知を送らない理由と直し方のすべて（送るなら空）
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return [...$this->addressProblems(), ...$this->mail->refusals()];
    }

    /**
     * 共有アドレスだけの、使えない理由と直し方（使えるなら空）。面談のリマインダーの、代わりの宛先にも使う（ExecPlan 038 U1）
     *
     * @return list<string>
     */
    public function addressProblems(): array
    {
        return match ($this->addressProblem()) {
            null => [],
            EngineerLeadMailReason::AddressMissing => ['共有アドレス（'.self::ENV.'）がありません。'],
            default => ['共有アドレス（'.self::ENV.'）の形が違います。メールアドレスを1つだけ書きます。'],
        };
    }

    /**
     * 共有アドレス（前後の空白を除く。設定が無ければ空文字）。形が正しいかは skipReason() と addressProblems() が見る
     */
    public function address(): string
    {
        $value = config('engineer_registration.notification_address');

        return is_string($value) ? Str::trim($value) : '';
    }

    /**
     * 形の検査は、ほかの画面のメールアドレスと同じ。空白・改行・読点を含む値（2つ以上を並べたものなど）は通らない
     */
    private function addressProblem(): ?EngineerLeadMailReason
    {
        $address = $this->address();

        return match (true) {
            $address === '' => EngineerLeadMailReason::AddressMissing,
            Validator::make(['address' => $address], ['address' => User::emailRules()])->fails() => EngineerLeadMailReason::AddressInvalid,
            default => null,
        };
    }
}

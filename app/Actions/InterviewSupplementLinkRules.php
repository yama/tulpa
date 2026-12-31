<?php

namespace App\Actions;

use App\Exceptions\UnusableInterviewSupplementLinkException;
use App\Models\Engineer;
use App\Models\EngineerLead;
use App\Models\InterviewSupplementLink;
use App\Services\EngineerRegistrationSettings;
use App\Services\LinkIssuance;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use SensitiveParameter;

/**
 * 面談の補足を書くリンクの、値・期限・使えるかの規則（ExecPlan 036 U2。access-control-and-roles.md「6.18」）。
 * 出す・開く・送るのどれも、ここを通す。招待の規則（InvitationRules）とは分け、値の作り方・ハッシュ・期限の境目だけをそろえる
 *
 * - 元の値は、発行の応答の画面に出すだけで、どこにも保存しない。引数に取るメソッドは #[SensitiveParameter] を付ける
 * - ロックの順は、見込み → リンク。見込みを消す操作（DeleteEngineerLead）も、最初に見込みをロックする。正式登録は、engineers の外部キーの検査が
 *   見込みの行をロックするので、これと直列になる
 * - ハッシュから探す読み取りはロックを取らず、トランザクションの外で行う（読み取りの時点を、ロックの前に決めない。InvitationRules と同じ）
 */
final class InterviewSupplementLinkRules
{
    /** 発行から使える日数 */
    public const VALID_DAYS = 7;

    /** 1つのリンクで送れる通数 */
    public const MAX_SUPPLEMENTS = 3;

    /** リンクの値の長さ。英数字（62種類）なので約238ビットになる */
    private const TOKEN_LENGTH = 40;

    private const COLUMNS = ['id', 'engineer_lead_id', 'token_hash', 'expires_at', 'received_count'];

    public function __construct(private readonly LinkIssuance $issuance, private readonly EngineerRegistrationSettings $settings) {}

    /**
     * 新しいリンクの値（暗号用の乱数）
     */
    public static function newToken(): string
    {
        return Str::random(self::TOKEN_LENGTH);
    }

    /**
     * 表に残す値
     */
    public static function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * リンクを出せず、渡したリンクも使えない間の、設定の足りない所（無ければ空）。登録フォームを閉じているかは見ない
     *
     * @return list<string>
     */
    public function problems(): array
    {
        $refusal = $this->issuance->refusal();

        return [...($refusal === null ? [] : [$refusal]), ...$this->settings->disclosureProblems()];
    }

    /**
     * 設定が足りなければ、リンクは1つも使えない
     *
     * @throws UnusableInterviewSupplementLinkException
     */
    public function assertConfigured(): void
    {
        if ($this->problems() !== []) {
            throw new UnusableInterviewSupplementLinkException;
        }
    }

    /**
     * リンクの値に当たる、使えるリンク（ロックしない）
     *
     * @throws UnusableInterviewSupplementLinkException 使えない（理由は分けない）
     */
    public function usable(#[SensitiveParameter] string $token): InterviewSupplementLink
    {
        $this->assertConfigured();
        $link = InterviewSupplementLink::query()->where('token_hash', self::hash($token))->first(self::COLUMNS);
        $isRegistered = $link !== null && self::isRegistered($link->engineer_lead_id);

        return self::assertUsable($link, $token, $isRegistered);
    }

    /**
     * usable() で探したリンクを、見込み → リンクの順にロックしてから読み直す。トランザクションの中で、最初に呼ぶ
     *
     * @throws UnusableInterviewSupplementLinkException 探した後に、見込みが消えた・正式登録された・通数か期限に達した・リンクが替わった
     */
    public static function lockUsable(InterviewSupplementLink $found, #[SensitiveParameter] string $token): InterviewSupplementLink
    {
        if (self::lockLead($found->engineer_lead_id) === null) {
            throw new UnusableInterviewSupplementLinkException;
        }
        $link = InterviewSupplementLink::query()->whereKey($found->id)->lockForUpdate()->first(self::COLUMNS);

        return self::assertUsable($link, $token, self::isRegistered($found->engineer_lead_id));
    }

    /**
     * 見込みの行をロックする（消えていれば null）。リンクを出す・使う操作が、リンクより先に呼ぶ
     */
    public static function lockLead(int $leadId): ?EngineerLead
    {
        return EngineerLead::query()->whereKey($leadId)->lockForUpdate()->first(['id']);
    }

    /**
     * その見込みのリンクの行をロックする（無ければ null）。lockLead() の後に呼ぶ
     */
    public static function lockLinkOf(int $leadId): ?InterviewSupplementLink
    {
        return InterviewSupplementLink::query()->where('engineer_lead_id', $leadId)->lockForUpdate()->first(self::COLUMNS);
    }

    /**
     * 新しい値・期限・通数にして保存する。新しく出すときも、出し直すときも同じ
     */
    public static function renew(InterviewSupplementLink $link): IssuedInterviewSupplementLink
    {
        $token = self::newToken();
        $expiresAt = CarbonImmutable::now()->addDays(self::VALID_DAYS);
        $link->forceFill(['token_hash' => self::hash($token), 'expires_at' => $expiresAt, 'received_count' => 0])->save();

        return new IssuedInterviewSupplementLink($token, $expiresAt);
    }

    /**
     * その見込みが、正式登録されているか
     */
    public static function isRegistered(int $leadId): bool
    {
        return Engineer::query()->where('engineer_lead_id', $leadId)->exists();
    }

    private static function assertUsable(?InterviewSupplementLink $link, #[SensitiveParameter] string $token, bool $isRegistered): InterviewSupplementLink
    {
        // 期限は、ロックを待った後の時刻で見る
        if ($link === null || $isRegistered || ! hash_equals($link->token_hash, self::hash($token))
            || $link->isExpired() || $link->isFull()) {
            throw new UnusableInterviewSupplementLinkException;
        }

        return $link;
    }
}

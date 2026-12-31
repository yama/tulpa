<?php

namespace App\Actions;

use App\Enums\InvitationMailOutcome;
use App\Enums\InvitationMailResult;
use App\Exceptions\MailSendFailedException;
use App\Mail\InvitationLinkMail;
use App\Services\LinkIssuance;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;
use Throwable;

/**
 * 発行か再発行した登録リンクを、招待したメールアドレスへ送り、結果を招待の行に残して返す（ExecPlan 035 U1〜U3。access-control-and-roles.md「6.17」）。
 *
 * - 発行か再発行が確定した後に、トランザクションとロックの外で呼ぶ（送信を待つ間、行をロックし続けないように。確定に失敗した招待のリンクを送らないように）
 * - 送れなくても、結果を残せなくても、例外を投げない。登録リンクを見せられるのは、この後の応答の1回だけのため
 * - ログには、招待の id・種類・番号だけを残す。リンク・宛先・送信サーバーの応答は残さない
 */
final class SendInvitationMail
{
    /** 同じメールアドレスへ1時間に送る数。招待の種類と発行した人を問わず、送れなかった分も数える */
    public const MAILS_PER_HOUR = 5;

    /** 1通を数えておく秒数。ちょうど1時間後はまだ数える（パスワードの再設定のメールと同じ境目） */
    private const COUNTED_SECONDS = 3601;

    public function __construct(
        private readonly InvitationMailRecord $record,
        private readonly LinkIssuance $links,
        private readonly MailFactory $mail,
        private readonly CacheFactory $cache,
    ) {}

    public function handle(IssuedInvitation $issued): InvitationMailOutcome
    {
        // 送れる設定かは、招待と一緒に保存した記録に従う。送れない設定なら「送らなかった」が済んでいる
        if ($issued->invitation->mail_result !== InvitationMailResult::Pending) {
            return InvitationMailOutcome::Unsendable;
        }

        $outcome = $this->send($issued);
        try {
            $this->record->finish($issued->invitation, $outcome);
        } catch (Throwable $exception) {
            // 一覧では「送信前」のまま残り、時間がたつと、送れたか分からないと出る
            self::log('登録リンクのメールの結果を記録できなかった', ['invitation_id' => $issued->invitation->id, 'exception_type' => $exception::class, 'code' => $exception->getCode()]);
        }

        return $outcome;
    }

    private function send(IssuedInvitation $issued): InvitationMailOutcome
    {
        $invitation = $issued->invitation;

        try {
            $refusal = $this->count($invitation->email);
        } catch (Throwable $exception) {
            // 例外の文には、キャッシュの置き場所などが入りうるので、種類だけを残す
            self::log('登録リンクのメールの回数を数えられなかった', ['invitation_id' => $invitation->id, 'exception_type' => $exception::class]);

            return InvitationMailOutcome::Uncountable;
        }
        if ($refusal !== null) {
            return $refusal;
        }

        try {
            MailSendFailedException::guard(fn () => $this->mail->mailer()->to($invitation->email)->sendNow(new InvitationLinkMail(
                $this->links->publicUrl('invitations.show', ['token' => $issued->token]),
                $invitation->expires_at,
            )));
        } catch (MailSendFailedException $exception) {
            self::log('登録リンクのメールを送れなかった', ['invitation_id' => $invitation->id, 'kind' => $exception->kind->name, 'code' => $exception->number]);

            return InvitationMailOutcome::fromFailure($exception->kind);
        }

        return InvitationMailOutcome::Sent;
    }

    /**
     * これから送る1通を数える。1時間で空く枠を上限の数だけ持ち、空いている枠を1つ取る（どの1時間を見ても、上限を超えない。
     * 枠を取る操作が原子的なキャッシュでは、同時に送っても超えない）
     *
     * @return InvitationMailOutcome|null 送らない理由。送ってよければ null
     */
    private function count(#[SensitiveParameter] string $email): ?InvitationMailOutcome
    {
        $cache = $this->cache->store();
        // キャッシュを読める人に宛先が分からないよう、アプリの鍵を混ぜる。大文字と小文字は、招待の表の照合順序と同じく区別しない
        $key = 'invitation-mail:'.hash_hmac('sha256', strtolower($email), config()->string('app.key'));
        $slots = array_map(fn (int $slot): string => "{$key}:{$slot}", range(1, self::MAILS_PER_HOUR));

        foreach ($slots as $slot) {
            if ($cache->add($slot, true, self::COUNTED_SECONDS)) {
                return null;
            }
        }

        return self::areTaken($cache, $slots) ? InvitationMailOutcome::LimitReached : InvitationMailOutcome::Uncountable;
    }

    /**
     * 枠がどれも埋まっているか。つながらないキャッシュは、例外を投げずに「取れない」とだけ答えることがある
     *
     * @param  list<string>  $slots
     */
    private static function areTaken(Repository $cache, array $slots): bool
    {
        return array_filter($slots, fn (string $slot): bool => ! $cache->has($slot)) === [];
    }

    /**
     * ログを書けなくても（ディスクの空きが無いなど）、登録リンクの画面は出す。結果は、その画面で分かる
     *
     * @param  array<string, int|string|null>  $context
     */
    private static function log(string $message, array $context): void
    {
        try {
            Log::warning($message, $context);
        } catch (Throwable) {
        }
    }
}

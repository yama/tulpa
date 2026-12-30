<?php

namespace App\View;

use App\Enums\PasswordResetEventType as Type;
use App\Enums\UserRole;
use App\Models\PasswordResetEvent;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * オーナーに見せる、パスワードの再設定の記録の表記（ExecPlan 026 U4。access-control-and-roles.md「6.9」）。
 * どれも、1人の、種類ごとの最後の記録（PasswordResetEvent::latestOfEachType()）から作る
 */
final class PasswordResetDisplay
{
    private const DATE_TIME = 'Y-m-d H:i';

    private const LINK_MAIL = [Type::LinkMailSent, Type::LinkMailRefused, Type::LinkMailUndelivered, Type::LinkMailUnencrypted, Type::LinkMailError];

    private const NOTICE_MAIL = [Type::NoticeMailSent, Type::NoticeMailRefused, Type::NoticeMailUndelivered, Type::NoticeMailUnencrypted, Type::NoticeMailError];

    /**
     * 氏名。無効の人には、ほかの画面と同じ言葉で、そのことを添える。User::isDeactivated() は、クライアント担当者では呼ぶたびに DB を読むので、
     * 担当者は、先にまとめて読んだ行（clientContact）から同じ判定をする
     */
    public static function name(User $user): string
    {
        if ($user->role !== UserRole::ClientContact) {
            return AgentDisplay::name($user);
        }
        $deactivated = $user->clientContact !== null && ClientContactDisplay::stateLabel($user->clientContact) === ClientContactDisplay::DEACTIVATED;

        return $user->name.($deactivated ? '（'.ClientContactDisplay::DEACTIVATED.'）' : '');
    }

    /**
     * 画面に隠して出す版。まだ代わりに出していなければ空
     *
     * @param  Collection<int, PasswordResetEvent>  $events
     */
    public static function version(Collection $events): string
    {
        return (string) self::last($events, [Type::LinkIssued])?->id;
    }

    /**
     * 記録の、項目の名前と値。メールの結果は、それより後に頼んだか済んだなら、古いものを出さない
     *
     * @param  Collection<int, PasswordResetEvent>  $events
     * @return array<string, string>
     */
    public static function rows(Collection $events): array
    {
        $issued = self::last($events, [Type::LinkIssued]);
        $requested = self::last($events, [Type::LinkRequested]);
        $completed = self::last($events, [Type::Completed]);
        $rows = [];

        if ($issued !== null) {
            $rows['代わりに出したリンク'] = self::at($issued).'（'.($issued->issuedBy === null ? 'サーバーの端末から' : '出した人: '.$issued->issuedBy->name).'）';
        }
        if ($requested !== null) {
            $rows['本人が頼んだリンク'] = self::at($requested);
            $rows['リンクのメール'] = self::mail(self::last($events, self::LINK_MAIL, $requested->id), '送った記録がありません（送っている途中か、途中で止まりました）');
        }
        if ($completed !== null) {
            $rows['再設定が済んだ日時'] = self::at($completed);
            $rows['済んだことの知らせ'] = self::mail(self::last($events, self::NOTICE_MAIL, $completed->id), '送った記録がありません（メールを送れない設定だったか、途中で止まりました）');
        }

        return $rows;
    }

    /**
     * @param  Collection<int, PasswordResetEvent>  $events
     * @param  list<Type>  $types
     * @param  int  $after  この番号より後の記録だけを見る
     */
    private static function last(Collection $events, array $types, int $after = 0): ?PasswordResetEvent
    {
        return $events->filter(fn (PasswordResetEvent $event): bool => $event->id > $after && in_array($event->type, $types, true))->sortByDesc('id')->first();
    }

    private static function at(PasswordResetEvent $event): string
    {
        return $event->occurred_at->format(self::DATE_TIME);
    }

    private static function mail(?PasswordResetEvent $event, string $none): string
    {
        return match ($event?->type) {
            null => $none,
            Type::LinkMailSent, Type::NoticeMailSent => self::at($event).' 送れました',
            Type::LinkMailRefused, Type::NoticeMailRefused => self::at($event).' 送れませんでした（送信サーバーが断りました）',
            Type::LinkMailUndelivered, Type::NoticeMailUndelivered => self::at($event).' 送れませんでした（送信サーバーへ渡せませんでした）',
            Type::LinkMailUnencrypted, Type::NoticeMailUnencrypted => self::at($event).' 送れませんでした（送信サーバーと、暗号化した通信を始められませんでした）',
            default => self::at($event).' 送れませんでした（メールを作れないなど、ほかの理由です）',
        };
    }
}

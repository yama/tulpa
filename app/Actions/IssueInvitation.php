<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * 招待を1件作り、登録リンクを発行する。どの種類の招待も使う（InviteEngineer・InviteClientContact・ReinviteClientContact・InviteAgent。
 * access-control-and-roles.md「6.7」）。画面からは呼ばず、種類ごとの操作から呼ぶ
 *
 * - 登録リンクを出せない設定（LinkIssuance）なら、作らない
 * - 登録済みと招待中のメールアドレス（どの種類の招待も）には作らない（InvitationEmail）
 * - メールの記録（InvitationMailRecord）を、招待と一緒に保存する
 * - 確かめた後に同じメールアドレスの招待が割り込んだら、招待の表の一意制約が止め、招待中という理由の拒否にする
 */
final class IssueInvitation
{
    public function __construct(private readonly LinkIssuance $links, private readonly InvitationMailRecord $mail) {}

    /**
     * @param  Closure(Invitation): mixed  $save  招待を保存する（相手の列を入れ、相手の行も一緒に変えるなら、ここでトランザクションにする）
     * @param  (Closure(): mixed)|null  $assertTarget  招待する相手を招待できるかの確かめ。メールアドレスの確かめより先に見る
     *
     * @param-immediately-invoked-callable $save
     * @param-immediately-invoked-callable $assertTarget
     *
     * @throws LinkNotIssuableException 登録リンクを出せない設定
     * @throws InvitationRefusedException 登録済みか招待中のメールアドレス
     */
    public function handle(InvitationType $type, string $name, string $email, Closure $save, ?Closure $assertTarget = null): IssuedInvitation
    {
        $this->links->assertIssuable();
        if ($assertTarget !== null) {
            $assertTarget();
        }
        InvitationEmail::assertAvailable($email);

        $token = InvitationRules::newToken();
        $invitation = InvitationRules::newInvitation($type, $name, $email, $token);
        $this->mail->start($invitation);

        try {
            $save($invitation);
        } catch (UniqueConstraintViolationException) {
            throw InvitationEmail::interrupted($email);
        }

        return new IssuedInvitation($invitation, $token);
    }
}

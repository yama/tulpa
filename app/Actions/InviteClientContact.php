<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * クライアント担当者を招待し、登録リンクを発行する。担当者の行も一緒に作る（ExecPlan 024 U1。access-control-and-roles.md「6.7」「6.8」）。
 * 既にいる担当者の招待は ReinviteClientContact
 *
 * - 登録リンクを出せない設定（LinkIssuance）なら、作らない
 * - 登録済みと招待中のメールアドレス（どの種類の招待も）と、その会社に既にいる担当者のメールアドレスには作らない
 * - 同じ会社の担当者かは、会社の行をロックしてから読む（client_contacts.email に一意制約が無いので、同時の招待で同じ人の行が並ばないように）
 * - 確かめた後に同じメールアドレスの招待が割り込んだら、招待の表の一意制約が止める。その招待の登録まで済んでいたら、最後の確かめが止める。
 *   どちらも、担当者の行も残らない
 */
final class InviteClientContact
{
    public const INVITED = 'このメールアドレスの人は、既にクライアント担当者として招待しています。新しい登録リンクが要るときは、クライアントの詳細の「クライアント担当者」から再発行してください。';

    public const CONTACT_EXISTS = 'このメールアドレスの担当者は、このクライアントに既にいます。招待するときは、クライアントの詳細の「クライアント担当者」から、その人を選んでください。';

    public const DEACTIVATED_CONTACT_EXISTS = 'このメールアドレスの担当者は、このクライアントで無効になっています。招待するときは、クライアントの詳細の「クライアント担当者」から、その人を有効に戻してください。';

    public function __construct(private readonly LinkIssuance $links) {}

    /**
     * @throws LinkNotIssuableException 登録リンクを出せない設定
     * @throws InvitationRefusedException 登録済み・招待中・その会社に既にいる担当者のメールアドレス
     */
    public function handle(Client $client, string $name, string $email): IssuedInvitation
    {
        $this->links->assertIssuable();
        InvitationEmail::assertAvailable($email);

        $token = InvitationRules::newToken();
        $invitation = InvitationRules::newInvitation(InvitationType::ClientContact, $name, $email, $token);

        try {
            DB::transaction(fn () => self::save($client, $invitation));
        } catch (UniqueConstraintViolationException) {
            throw InvitationEmail::interrupted($email);
        }

        return new IssuedInvitation($invitation, $token);
    }

    private static function save(Client $client, Invitation $invitation): void
    {
        self::lockClient($client->id);
        self::assertNoContact($client->id, $invitation->email);

        $contact = new ClientContact(['name' => $invitation->name, 'email' => $invitation->email]);
        $contact->client_id = $client->id;
        $contact->save();

        $invitation->clientContact()->associate($contact);
        $invitation->save();
        InvitationEmail::assertStillUnregistered($invitation->email);
    }

    /**
     * 会社の行をロックする。同じ会社の担当者のメールアドレスを確かめる操作が、トランザクションの最初に呼ぶ
     */
    public static function lockClient(int $clientId): void
    {
        Client::query()->whereKey($clientId)->lockForUpdate()->firstOrFail(['id']);
    }

    /**
     * @param  ClientContact|null  $except  メールアドレスを直す本人の行
     *
     * @throws InvitationRefusedException その会社に既にいる（ほかの）担当者のメールアドレス。無効の人も含む
     */
    public static function assertNoContact(int $clientId, string $email, ?ClientContact $except = null): void
    {
        $contacts = ClientContact::query()->where('client_id', $clientId)->where('email', $email)->orderByDesc('is_active');
        $contact = ($except === null ? $contacts : $contacts->whereKeyNot($except->id))->first(['id', 'is_active']);

        if ($contact !== null) {
            throw new InvitationRefusedException($contact->is_active ? self::CONTACT_EXISTS : self::DEACTIVATED_CONTACT_EXISTS);
        }
    }
}

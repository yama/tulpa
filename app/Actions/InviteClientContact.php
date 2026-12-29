<?php

namespace App\Actions;

use App\Enums\InvitationType;
use App\Exceptions\InvitationRefusedException;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Invitation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * クライアント担当者を招待し、登録リンクを発行する。担当者の行も一緒に作る（ExecPlan 024 U1。access-control-and-roles.md「6.7」「6.8」）
 *
 * - 登録済みと招待中のメールアドレス（どの種類の招待も）と、その会社に既にいる担当者のメールアドレスには作らない
 * - 同じ会社の担当者かは、会社の行をロックしてから読む（client_contacts.email に一意制約が無いので、同時の招待で同じ人の行が並ばないように）
 * - 確かめた後に同じメールアドレスの招待が割り込んだら、招待の表の一意制約が止める。担当者の行も残らない
 */
final class InviteClientContact
{
    public const INVITED = 'このメールアドレスの人は、既にクライアント担当者として招待しています。';

    public const CONTACT_EXISTS = 'このメールアドレスの担当者は、このクライアントに既にいます。';

    /**
     * @throws InvitationRefusedException 登録済み・招待中・その会社に既にいる担当者のメールアドレス
     */
    public function handle(Client $client, string $name, string $email): IssuedInvitation
    {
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
        Client::query()->whereKey($client->id)->lockForUpdate()->firstOrFail(['id']);
        if (ClientContact::query()->where('client_id', $client->id)->where('email', $invitation->email)->exists()) {
            throw new InvitationRefusedException(self::CONTACT_EXISTS);
        }

        $contact = new ClientContact(['name' => $invitation->name, 'email' => $invitation->email]);
        $contact->client_id = $client->id;
        $contact->save();

        $invitation->clientContact()->associate($contact);
        $invitation->save();
    }
}

<?php

namespace App\Http\Controllers\Agent;

use App\Actions\ActivateClientContact;
use App\Actions\DeactivateClientContact;
use App\Http\Controllers\Controller;
use App\Models\ClientContact;
use App\View\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * クライアント担当者を無効にする・有効に戻す（ExecPlan 024 U3。access-control-and-roles.md「6.8」）。どちらも2回送っても結果は同じ
 */
final class ClientContactDeactivationController extends Controller
{
    /**
     * 無効にする
     */
    public function store(ClientContact $clientContact, DeactivateClientContact $deactivate): RedirectResponse
    {
        Gate::authorize('update', $clientContact);
        $deactivate->handle($clientContact);

        return self::backToClient($clientContact, '担当者を無効にしました。有効に戻すまで、ログインも登録もできません。');
    }

    /**
     * 有効に戻す
     */
    public function destroy(ClientContact $clientContact, ActivateClientContact $activate): RedirectResponse
    {
        Gate::authorize('update', $clientContact);
        $activate->handle($clientContact);

        return self::backToClient($clientContact, $clientContact->user_id === null
            ? '担当者を有効に戻しました。登録してもらうには、招待してください。'
            : '担当者を有効に戻しました。前と同じパスワードでログインできます。');
    }

    private static function backToClient(ClientContact $contact, string $notice): RedirectResponse
    {
        return redirect()->route('agent.clients.show', $contact->client_id)->with(Notice::SESSION_KEY, $notice);
    }
}

<?php

namespace App\Http\Controllers\Agent;

use App\Actions\CancelInvitation;
use App\Actions\InvitationRules;
use App\Actions\InviteEngineer;
use App\Exceptions\EngineerLeadExistsException;
use App\Exceptions\InvitationGoneException;
use App\Exceptions\InvitationRefusedException;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\InviteEngineerRequest;
use App\Models\EngineerLead;
use App\Models\Invitation;
use App\Services\LinkIssuance;
use App\View\Notice;
use App\View\OldInputScreen;
use App\View\OneTimeForm;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * エンジニアの招待と取り消し（ExecPlan 023 U1・U2。access-control-and-roles.md「6.7」）。招待中の一覧は、エンジニアの一覧の画面に並べる。
 *
 * - 登録リンクは、送信への応答の画面にそのまま出す。ほかの画面のように保存の後に別の画面へ送ると、元の値をセッションに入れることになり、
 *   セッションを DB に置く構成では DB に残る（ExecPlan 023 の Decision Log）
 * - 応答の画面を読み込み直すと同じ送信がもう一度届くので、送信は画面を開くたびに1回だけ受け付ける（OneTimeForm）。招待の有無では
 *   見分けられない（取り消した後だと、取り消したはずの招待がもう一度できる）
 * - 登録リンクを出せない設定では、入力欄の代わりに理由を出す（LinkIssuance）
 * - 見込みエンジニアからの招待は EngineerLeadInvitationController
 */
final class EngineerInvitationController extends Controller
{
    /** 送り直しを断ったときの誤りの名前（欄に結び付かない） */
    public const RESENT_ERROR = 'resent';

    /** 一覧から選んだ招待を、再発行も取り消しもできなかったときの誤りの名前。一覧の画面に出す */
    public const ACTION_ERROR = 'invitation';

    /** 同じメールアドレスの見込みがいて断ったときの誤りの名前と、その見込みの id を次の画面へ渡すキー */
    public const LEAD_ERROR = 'lead';

    private const LEAD_IDS = 'invitation_lead_ids';

    /** 招待が残っていても、取り消されていても、登録が済んでいても合う文にする */
    public const RESENT = 'この送信は既に受け付けたか、画面が古くなっているので、招待は作っていません。前に作った登録リンクが要るときは、エンジニアの一覧の「招待中」を確かめてください。もう一度招待するなら、入力し直してください。';

    public function create(Request $request, LinkIssuance $links): Response
    {
        Gate::authorize('create', Invitation::class);
        OldInputScreen::keepOnlyFor($request, route('agent.engineers.invitations.create'));

        // 「戻る」で、使い終えた印の入った画面が出ないよう、残させない
        return response()->view('agent.engineers.invitations.create', [
            // 直前の送信を、同じメールアドレスの見込みがいて断ったときの、その見込み
            'leads' => EngineerLead::query()->whereKey($request->session()->get(self::LEAD_IDS, []))->orderBy('id')->get(['id', 'name', 'created_at']),
            'linkRefusal' => $links->refusal(),
            'formKey' => OneTimeForm::open($request->session()),
        ], headers: ['Cache-Control' => 'no-store']);
    }

    public function store(InviteEngineerRequest $request, InviteEngineer $invite): Response|RedirectResponse
    {
        $formKey = $request->input(OneTimeForm::FIELD);

        if (! OneTimeForm::isOpen($request->session(), $formKey)) {
            return redirect()->route('agent.engineers.invitations.create')->withErrors([self::RESENT_ERROR => self::RESENT]);
        }

        try {
            $issued = $invite->handle($request->string('name')->value(), $request->string('email')->value());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の画面に出る
            return redirect()->route('agent.engineers.invitations.create');
        } catch (EngineerLeadExistsException $exception) {
            return redirect()->route('agent.engineers.invitations.create')->withInput($request->safe(['name', 'email']))
                ->withErrors([self::LEAD_ERROR => $exception->getMessage()])->with(self::LEAD_IDS, $exception->leadIds);
        } catch (InvitationRefusedException $exception) {
            throw ValidationException::withMessages(['email' => $exception->getMessage()])
                ->redirectTo(route('agent.engineers.invitations.create'));
        }

        OneTimeForm::close($request->session(), $formKey);

        return response()->view('agent.engineers.invitations.issued', ['issued' => $issued], headers: ['Cache-Control' => 'no-store']);
    }

    public function destroy(string $invitation, CancelInvitation $cancel): RedirectResponse
    {
        try {
            $found = InvitationRules::byUuid($invitation);
            Gate::authorize('delete', $found);
            $cancel->handle($found);
        } catch (InvitationGoneException $exception) {
            return redirect()->route('agent.engineers.index')->withErrors([self::ACTION_ERROR => $exception->getMessage()]);
        }

        return redirect()->route('agent.engineers.index')->with(Notice::SESSION_KEY, '招待を取り消しました。渡した登録リンクは、もう使えません。');
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\RegisterEngineerLead;
use App\Exceptions\RegistrationRefusedException;
use App\Http\Requests\EngineerRegistrationRequest;
use App\Services\EngineerRegistrationGuard;
use App\Services\EngineerRegistrationSettings;
use App\View\FrameDenial;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * エンジニアの登録フォーム（ExecPlan 028 U2。access-control-and-roles.md「6.10」）。ログインしていなくても開ける。
 *
 * - 閉じている間は、どの画面も送信も 404（送信は EngineerRegistrationRequest が見る）
 * - 送った後に移る先は EngineerRegistrationSettings::url() で作る。本番では要求のホスト名でなく APP_URL から決まる
 */
final class EngineerRegistrationController extends Controller
{
    public function __construct(
        private readonly EngineerRegistrationSettings $settings,
        private readonly EngineerRegistrationGuard $guard,
    ) {}

    public function create(): Response
    {
        $this->guard->ensureOpen();

        return $this->form();
    }

    public function store(EngineerRegistrationRequest $request, RegisterEngineerLead $register): RedirectResponse|Response
    {
        try {
            $register->handle($request->content(), (string) $request->ip());
        } catch (RegistrationRefusedException $exception) {
            $this->guard->warn($exception->reason);

            // 入力はこの応答でだけ使い、次の画面までセッションに残さない
            $request->session()->now('_old_input', $request->input());

            // ルートの no-store の指定は、GET で成功した応答にしか付かない（ui-and-screen-design.md「5.4」）
            return $this->form(refused: true)->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS)->header('Cache-Control', 'no-store, private');
        }

        return redirect()->to($this->settings->url('engineer-registration.received'))->with(EngineerRegistrationReceivedController::ACCEPTED, true);
    }

    private function form(bool $refused = false): Response
    {
        return response()->view('engineer-registration.create', ['settings' => $this->settings, 'refused' => $refused], headers: FrameDenial::HEADERS);
    }
}

<?php

namespace App\Http\Controllers;

use App\Actions\EngineerLeadFileLimit;
use App\Actions\RegisterEngineerLead;
use App\Actions\SendRegistrationAcknowledgement;
use App\Actions\SendRegistrationNotice;
use App\Enums\RegistrationRefusal;
use App\Exceptions\EngineerLeadFileNotStoredException;
use App\Exceptions\RegistrationRefusedException;
use App\Http\Requests\EngineerRegistrationRequest;
use App\Services\EngineerRegistrationGuard;
use App\Services\EngineerRegistrationSettings;
use App\View\FrameDenial;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/**
 * エンジニアの登録フォーム（ExecPlan 028 U2。access-control-and-roles.md「6.10」）。ログインしていなくても開ける。
 *
 * - 閉じている間は、どの画面も送信も 404（送信は EngineerRegistrationRequest が見る）
 * - ファイルを受け取れない間（PHP の設定か、合計の上限）は、欄の代わりに、ファイルなしで登録できることを出す（ExecPlan 031 U3。同「6.13」）
 * - 送った後に移る先は EngineerRegistrationSettings::url() で作る。本番では要求のホスト名でなく APP_URL から決まる
 * - 登録があったことの通知と、登録した人への受付完了メールは、応答を返した後に、この順で送る（ExecPlan 033。同「6.15」）。途中で止まったときに、
 *   担当者が気づけるほうを残す。送れたか・上限に達したかで、応答は変わらない
 */
final class EngineerRegistrationController extends Controller
{
    public function __construct(
        private readonly EngineerRegistrationSettings $settings,
        private readonly EngineerRegistrationGuard $guard,
        private readonly EngineerLeadFileLimit $fileLimit,
    ) {}

    public function create(): Response
    {
        $this->guard->ensureOpen();

        return $this->form();
    }

    public function store(EngineerRegistrationRequest $request, RegisterEngineerLead $register, SendRegistrationNotice $sendNotice, SendRegistrationAcknowledgement $sendAcknowledgement): RedirectResponse|Response
    {
        $upload = $request->upload();
        try {
            $mails = $register->handle($request->content(), (string) $request->ip(), $upload);
        } catch (EngineerLeadFileNotStoredException) {
            throw $this->fileError($request, EngineerRegistrationRequest::FILE_NOT_STORED);
        } catch (RegistrationRefusedException $exception) {
            $this->guard->warn($exception->reason);

            // 欄を出した後に合計の上限に達した。ファイルなしなら登録できるので、件数の上限や混雑と分けて伝える
            if ($exception->reason === RegistrationRefusal::FileTotalLimit) {
                throw $this->fileError($request, '登録していません。'.EngineerRegistrationRequest::FILE_UNAVAILABLE);
            }

            // 入力はこの応答でだけ使い、次の画面までセッションに残さない
            $request->session()->now('_old_input', $request->input());
            if ($upload !== null) {
                $request->session()->now(EngineerRegistrationRequest::FILE_CHOSEN, true);
            }

            // ルートの no-store の指定は、GET で成功した応答にしか付かない（ui-and-screen-design.md「5.4」）
            return $this->form(refused: true)->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS)->header('Cache-Control', 'no-store, private');
        }

        defer(fn () => $sendNotice->handle($mails->notice));
        defer(fn () => $sendAcknowledgement->handle($mails->acknowledgement, $mails->acknowledgementCount));

        return redirect()->to($this->settings->url('engineer-registration.received'))->with(EngineerRegistrationReceivedController::ACCEPTED,
            $upload === null ? EngineerRegistrationReceivedController::WITHOUT_FILE : EngineerRegistrationReceivedController::WITH_FILE);
    }

    /**
     * ファイルの誤りで、入力を残してフォームへ戻す（入力の検査の誤りと同じ形）
     */
    private function fileError(EngineerRegistrationRequest $request, string $message): ValidationException
    {
        $request->session()->flash(EngineerRegistrationRequest::FILE_CHOSEN, true);

        return ValidationException::withMessages([EngineerRegistrationRequest::FILE => $message])->redirectTo($this->settings->url('engineer-registration.create'));
    }

    private function form(bool $refused = false): Response
    {
        return response()->view('engineer-registration.create', [
            'settings' => $this->settings,
            'refused' => $refused,
            'fileLimit' => $this->fileLimit->kilobytes > 0 && ! RegisterEngineerLead::hasReachedFileTotalLimit() ? $this->fileLimit : null,
        ], headers: FrameDenial::HEADERS);
    }
}

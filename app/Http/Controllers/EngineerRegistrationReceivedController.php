<?php

namespace App\Http\Controllers;

use App\Services\EngineerRegistrationGuard;
use App\Services\EngineerRegistrationSettings;
use App\View\FrameDenial;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * エンジニアの登録を受け付けたことの画面（ExecPlan 028 U2）。受け付けていない人が URL を直に開いたら、受け付けたと読めないよう、フォームへ送る
 */
final class EngineerRegistrationReceivedController extends Controller
{
    /** 直前の送信を受け付けたことを伝えるセッションのキー（EngineerRegistrationController が入れる）。値は、ファイルを受け取ったか（名前は入れない） */
    public const ACCEPTED = 'engineer_registration_accepted';

    public const WITH_FILE = 'with_file';

    public const WITHOUT_FILE = 'without_file';

    public function __invoke(Request $request, EngineerRegistrationSettings $settings, EngineerRegistrationGuard $guard): Response|RedirectResponse
    {
        $guard->ensureOpen();

        if (! $request->session()->has(self::ACCEPTED)) {
            return redirect()->to($settings->url('engineer-registration.create'));
        }

        // 読み込み直しても、受け付けた画面のままにする
        $request->session()->keep([self::ACCEPTED]);

        return response()->view('engineer-registration.received', ['settings' => $settings, 'hasFile' => $request->session()->get(self::ACCEPTED) === self::WITH_FILE], headers: FrameDenial::HEADERS);
    }
}

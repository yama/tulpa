<?php

namespace App\Http\Controllers;

use App\Services\EngineerRegistrationGuard;
use App\Services\EngineerRegistrationSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * エンジニアの登録を受け付けたことの画面（ExecPlan 028 U2）。受け付けていない人が URL を直に開いたら、受け付けたと読めないよう、フォームへ送る
 */
final class EngineerRegistrationReceivedController extends Controller
{
    /** 直前の送信を受け付けたことを伝えるセッションのキー（EngineerRegistrationController が入れる） */
    public const ACCEPTED = 'engineer_registration_accepted';

    public function __invoke(Request $request, EngineerRegistrationSettings $settings, EngineerRegistrationGuard $guard): View|RedirectResponse
    {
        $guard->ensureOpen();

        if (! $request->session()->has(self::ACCEPTED)) {
            return redirect()->to($settings->url('engineer-registration.create'));
        }

        // 読み込み直しても、受け付けた画面のままにする
        $request->session()->keep([self::ACCEPTED]);

        return view('engineer-registration.received', ['settings' => $settings]);
    }
}

<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\RegisterPushSubscription;
use App\Exceptions\PushSubscriptionRefusedException;
use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushDevice;
use App\Services\PushSubscriptionInput;
use App\Services\WebPushSettings;
use App\View\Notice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 差戻しの通知を、この端末で受け取る・やめる（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。どの操作も、ログインしている本人の登録だけを変える。
 *
 * - 登録は画面の JavaScript が JSON で送る。断ったときも、送られた値を応答とセッションに残さない
 * - やめる操作は、鍵が使えない設定になった後でも通す。もう無い登録をやめても、同じ応答になる
 */
final class PushSubscriptionController extends Controller
{
    public function store(Request $request, WebPushSettings $settings, RegisterPushSubscription $register, PushDevice $device, #[CurrentUser] User $user): JsonResponse
    {
        $publicKey = $settings->usablePublicKey() ?? abort(Response::HTTP_NOT_FOUND);

        try {
            $input = PushSubscriptionInput::fromJson($request->getContent(), $publicKey);
        } catch (PushSubscriptionRefusedException $exception) {
            return response()->json(['refusal' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $token = PushDevice::token($request) ?? PushDevice::newToken();
        $isOldestRemoved = $register->handle($user, $input, $token);
        // 画面を開き直したときに出す
        $request->session()->flash(Notice::SESSION_KEY, 'この端末で、差戻しの通知を受け取るようにしました。'.($isOldestRemoved
            ? '受け取れるのは '.PushSubscription::MAX_PER_USER.' 台までなので、登録がいちばん古い端末を外しました。'
            : ''));

        return response()->json([], Response::HTTP_CREATED)->withCookie($device->cookie($request, $token));
    }

    /**
     * この端末でやめる
     */
    public function destroy(Request $request, PushDevice $device, #[CurrentUser] User $user): RedirectResponse
    {
        $deviceHash = PushDevice::hash($request);
        if ($deviceHash !== null) {
            PushSubscription::query()->where('user_id', $user->id)->where('device_hash', $deviceHash)->delete();
        }

        return redirect()->route('engineer.profile.index')
            ->with(Notice::SESSION_KEY, 'この端末で、差戻しの通知を受け取るのをやめました。')
            ->withCookie($device->forget());
    }
}

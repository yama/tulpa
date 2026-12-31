<?php

namespace App\Http\Controllers\Engineer;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushDevice;
use App\View\Notice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 差戻しの通知を、本人のすべての端末でやめる（ExecPlan 037 U2。access-control-and-roles.md「6.19」）。鍵が使えない設定になった後でも通す
 */
final class AllPushSubscriptionsController extends Controller
{
    public function destroy(Request $request, PushDevice $device, #[CurrentUser] User $user): RedirectResponse
    {
        PushSubscription::query()->where('user_id', $user->id)->delete();

        return $device->release($request, redirect()->route('engineer.profile.index')
            ->with(Notice::SESSION_KEY, 'すべての端末で、差戻しの通知を受け取るのをやめました。'));
    }
}

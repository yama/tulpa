<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * トップページ（/）。ログインしているユーザーを、ロールの入口（UserRole::homeRouteName()）へ送る（ExecPlan 007 U3）
 */
final class HomeController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return redirect()->route($user->role->homeRouteName());
    }
}

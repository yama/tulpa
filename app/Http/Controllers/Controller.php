<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\View\WorkRecordDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;

abstract class Controller
{
    /**
     * ログインしているユーザー
     */
    protected static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new AuthenticationException;
    }

    /**
     * 'Y-m' の年月の1日。年月の形でない値（空・配列・null を含む）は 404
     */
    protected static function monthOf(mixed $value): CarbonImmutable
    {
        return WorkRecordDisplay::parseMonth($value) ?? abort(404);
    }
}

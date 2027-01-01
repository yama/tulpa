<?php

namespace App\Http\Controllers\Owner;

use App\Actions\ResetDemo;
use App\Actions\StartDemo;
use App\Exceptions\DemoNotResetException;
use App\Exceptions\DemoNotStartedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ResetDemoRequest;
use App\Models\DemoRun;
use App\Models\User;
use App\Services\DemoMode;
use App\Services\DemoTables;
use App\View\DemoDisplay;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * デモモード（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。始める・デモの画面・リセット。オーナーだけが使える。
 * 始めるボタンは、ダッシュボードの「はじめに」（App\View\FirstSteps）にある
 */
final class DemoController extends Controller
{
    /** 始められなかった・リセットしなかった理由の、誤りの名前（欄に結び付かない） */
    public const ERROR = 'demo';

    public const STARTED = 'デモを始めました。サンプルのデータが入っています。';

    public const RESET = 'デモをリセットしました。始める前の状態に戻っています。';

    public function show(Request $request, #[CurrentUser] User $owner, DemoMode $mode): View|RedirectResponse
    {
        Gate::authorize('viewAny', DemoRun::class);
        $run = $mode->current();
        if ($run === null) {
            return redirect()->route('agent.dashboard');
        }
        OldInputScreen::keepOnlyFor($request, route('owner.demo.show'));
        $counts = DemoTables::counts($owner->id);

        return view('owner.demo.show', ['run' => $run, 'rows' => DemoDisplay::rows($run, $counts), 'addedUsers' => DemoDisplay::addedUsers($run, $counts), 'seen' => $run->seenKey($counts)]);
    }

    public function store(#[CurrentUser] User $owner, StartDemo $start): RedirectResponse
    {
        Gate::authorize('create', DemoRun::class);

        try {
            $start->handle($owner);
        } catch (DemoNotStartedException $exception) {
            return $exception->isRunning
                ? redirect()->route('owner.demo.show')->with(Notice::SESSION_KEY, $exception->getMessage())
                : redirect()->route('agent.dashboard')->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return redirect()->route('owner.demo.show')->with(Notice::SESSION_KEY, self::STARTED);
    }

    public function destroy(ResetDemoRequest $request, #[CurrentUser] User $owner, ResetDemo $reset): RedirectResponse
    {
        try {
            $reset->handle($owner, $request->seen());
        } catch (DemoNotResetException $exception) {
            return $exception->isOver
                ? redirect()->route('agent.dashboard')->with(Notice::SESSION_KEY, $exception->getMessage())
                : redirect()->route('owner.demo.show')->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return redirect()->route('agent.dashboard')->with(Notice::SESSION_KEY, self::RESET);
    }
}

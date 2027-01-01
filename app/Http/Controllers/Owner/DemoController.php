<?php

namespace App\Http\Controllers\Owner;

use App\Actions\IssuePasswordResetLink;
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
use App\View\DemoGuide;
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

    public function show(Request $request, #[CurrentUser] User $owner, DemoMode $mode, IssuePasswordResetLink $links): View|RedirectResponse
    {
        Gate::authorize('viewAny', DemoRun::class);
        $run = $mode->current();
        if ($run === null) {
            return redirect()->route('agent.dashboard');
        }
        OldInputScreen::keepOnlyFor($request, route('owner.demo.show'));
        $counts = DemoTables::counts($owner->id);

        return view('owner.demo.show', [
            'run' => $run,
            'rows' => DemoDisplay::rows($run, $counts),
            'addedUsers' => DemoDisplay::addedUsers($run, $counts),
            'seen' => $run->seenKey($counts),
            'guides' => DemoGuide::all(),
            // 再設定リンクを画面から出せない理由（ExecPlan 026 U4）
            'linkRefusal' => $links->screenRefusal(),
        ]);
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
            if ($exception->isOver) {
                return redirect()->route('agent.dashboard')->with(Notice::SESSION_KEY, $exception->getMessage());
            }

            // 済んだか分からないときは、デモ中でなくても開ける画面へ送る（デモの画面は、もう一度移る間に文が消える）
            return redirect()->route($exception->isUncertain ? 'agent.dashboard' : 'owner.demo.show')->withErrors([self::ERROR => $exception->getMessage()]);
        }

        return redirect()->route('agent.dashboard')->with(Notice::SESSION_KEY, self::RESET);
    }
}

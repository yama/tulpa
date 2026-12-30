<?php

namespace App\Http\Controllers\Owner;

use App\Actions\ChangeAgentActivation;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\View\Notice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * エージェントを無効にする・有効に戻す（ExecPlan 032 U1。access-control-and-roles.md「6.14」）。オーナーだけができる。どちらも2回送っても結果は同じ
 */
final class AgentDeactivationController extends Controller
{
    public const DEACTIVATED = 'エージェントを無効にしました。有効に戻すまで、ログインできません。この人が渡した登録リンクは止まりません。';

    /** 無効にした直後の一覧に、招待中の人を確かめる場所を出すためのセッション（1回だけの値）のキー。登録リンクは止まらないため（open-questions.md「2.19」） */
    public const GUIDE_KEY = 'invited_people_guide';

    public const ACTIVATED = 'エージェントを有効に戻しました。無効にする前と同じように、ログインできます。';

    /**
     * 無効にする
     */
    public function store(User $agent, ChangeAgentActivation $change): RedirectResponse
    {
        Gate::authorize('changeActivation', $agent);
        $change->handle($agent, isActive: false);

        return self::backToList(self::DEACTIVATED)->with(self::GUIDE_KEY, true);
    }

    /**
     * 有効に戻す
     */
    public function destroy(User $agent, ChangeAgentActivation $change): RedirectResponse
    {
        Gate::authorize('changeActivation', $agent);
        $change->handle($agent, isActive: true);

        return self::backToList(self::ACTIVATED);
    }

    private static function backToList(string $notice): RedirectResponse
    {
        return redirect()->route('owner.agents.index')->with(Notice::SESSION_KEY, $notice);
    }
}

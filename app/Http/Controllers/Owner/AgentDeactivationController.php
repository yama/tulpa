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
    /** 無効にした人が渡した登録リンクは止まらないので、招待中の人を確かめる場所も伝える（open-questions.md「2.19」） */
    public const DEACTIVATED = 'エージェントを無効にしました。有効に戻すまで、ログインできません。この人が渡した登録リンクは止まりません。'
        .'招待中の人は、エンジニアの一覧・クライアントの詳細・エージェントの一覧の「招待中」で確かめて、取り消せます。';

    public const ACTIVATED = 'エージェントを有効に戻しました。無効にする前と同じように、ログインできます。';

    /**
     * 無効にする
     */
    public function store(User $agent, ChangeAgentActivation $change): RedirectResponse
    {
        Gate::authorize('changeActivation', $agent);
        $change->handle($agent, isActive: false);

        return self::backToList(self::DEACTIVATED);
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

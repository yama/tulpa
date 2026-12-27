<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\RegisterSkillSheet;
use App\Exceptions\StaleSkillSheetException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SkillSheetRequest;
use App\Models\SkillSheet;
use App\Models\User;
use App\View\Notice;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LogicException;

/**
 * エンジニア本人の「プロフィール」。自分のスキルシートを見て、まだ無ければ登録する（ExecPlan 018 U1。ui-and-screen-design.md「3.1」）。
 *
 * どのスキルシートかは、送られた値でなくログインしている人から決める。Engineer の無いエンジニアのロールのユーザーは、見られるが登録できない
 */
final class ProfileController extends Controller
{
    /** 別の画面の変更が先に入っていたときの誤りのキー（欄に結び付かない） */
    public const STALE_ERROR = 'skill_sheet';

    public function show(#[CurrentUser] User $user): View
    {
        return view('engineer.profile.show', ['skillSheet' => self::skillSheet($user)]);
    }

    /**
     * 登録済みなら「プロフィール」へ送る。ただし送り直し（拒否された入力がある）なら、入力した文を失わないよう、今の内容と並べて出す
     */
    public function create(Request $request, #[CurrentUser] User $user): View|RedirectResponse
    {
        Gate::authorize('create', SkillSheet::class);
        $skillSheet = self::skillSheet($user);

        if ($skillSheet !== null && ! $request->session()->hasOldInput()) {
            return redirect()->route('engineer.profile.index');
        }

        return view('engineer.profile.create', ['skillSheet' => $skillSheet]);
    }

    public function store(SkillSheetRequest $request, RegisterSkillSheet $register, #[CurrentUser] User $user): RedirectResponse
    {
        $engineer = $user->engineer ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');

        try {
            $register->handle($engineer, $request->content());
        } catch (StaleSkillSheetException $exception) {
            return redirect()->route('engineer.profile.create')
                ->withInput()
                ->withErrors([self::STALE_ERROR => $exception->getMessage()]);
        }

        return redirect()->route('engineer.profile.index')->with(Notice::SESSION_KEY, 'スキルシートを登録しました。');
    }

    /**
     * ログインしているエンジニアの今のスキルシート（無ければ null）
     */
    private static function skillSheet(User $user): ?SkillSheet
    {
        $skillSheet = $user->engineer === null ? null : RegisterSkillSheet::current($user->engineer);

        if ($skillSheet !== null) {
            Gate::authorize('view', $skillSheet);
        }

        return $skillSheet;
    }
}

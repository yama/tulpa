<?php

namespace App\Http\Controllers\Owner;

use App\Actions\IssuePasswordResetLink;
use App\Exceptions\LinkNotIssuableException;
use App\Http\Controllers\Controller;
use App\Http\Requests\IssuePasswordResetLinkRequest;
use App\Models\PasswordResetEvent;
use App\Models\User;
use App\View\AgentDisplay;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * オーナーが、全員のパスワードの再設定の記録を見て、代わりに再設定リンクを出す（ExecPlan 026 U4。access-control-and-roles.md「6.9」）。
 * 無効の人も並べ、リンクも出せる（決め直しても、無効の間はログインできない）
 */
final class PasswordResetLinkController extends Controller
{
    /** リンクを出せなかった理由の、誤りのキー */
    public const ACTION_ERROR = 'password_reset_link';

    /** 自分の送り直しでも、ほかの人が先に出した後でも合う文にする */
    public const ALREADY_ISSUED = 'この人の再設定リンクは、既に出しています。今の操作では、新しいリンクを作っていません。手元のリンクが使えなければ、この一覧から、もう一度出してください。';

    public function index(IssuePasswordResetLink $issue): View
    {
        Gate::authorize('viewPasswordResets', User::class);

        return view('owner.password-resets.index', [
            'users' => User::query()->with(['clientContact' => fn ($query) => $query->select(['id', 'user_id', 'is_active'])])
                ->orderBy('id')->get([...AgentDisplay::NAME_COLUMNS, 'email']),
            'events' => PasswordResetEvent::latestOfEachType()->groupBy('user_id'),
            'linkRefusal' => $issue->screenRefusal(),
        ]);
    }

    /**
     * 応答の画面の URL を開き直したとき。送信ではないので何も変えず、一覧へ送る
     */
    public function show(string $user): RedirectResponse
    {
        Gate::authorize('viewPasswordResets', User::class);
        self::find($user);

        return redirect()->route('owner.password-resets.index');
    }

    /**
     * リンクは、この応答の画面にだけ出す（セッションと移り先の URL に入れない）
     */
    public function store(IssuePasswordResetLinkRequest $request, string $user, IssuePasswordResetLink $issue, #[CurrentUser] User $owner): Response|RedirectResponse
    {
        Gate::authorize('viewPasswordResets', User::class);
        $target = self::find($user);
        Gate::authorize('issuePasswordResetLink', $target);
        $list = redirect()->route('owner.password-resets.index');

        try {
            $issued = $issue->forOwner($target, $owner, $request->version());
        } catch (LinkNotIssuableException) {
            // 理由は、移った先の一覧に出る
            return $list;
        }

        return $issued === null
            ? $list->withErrors([self::ACTION_ERROR => self::ALREADY_ISSUED])
            : response()->view('owner.password-resets.issued', ['issued' => $issued, 'target' => $target], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * 要る列だけを読む（ルートのモデルの結び付けは、全列を読む）
     */
    private static function find(string $id): User
    {
        return User::query()->findOrFail($id, ['id', 'name', 'email', 'role']);
    }
}

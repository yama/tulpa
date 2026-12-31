<?php

namespace App\Http\Controllers\Engineer;

use App\Actions\SaveSkillSheet;
use App\Exceptions\StaleSkillSheetException;
use App\Http\Controllers\Controller;
use App\Http\Requests\SkillSheetRequest;
use App\Models\EngineerLead;
use App\Models\InterviewSupplement;
use App\Models\SkillSheet;
use App\Models\User;
use App\Services\OwnEngineerLead;
use App\Services\WebPushSettings;
use App\View\Notice;
use App\View\PushSetting;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LogicException;

/**
 * エンジニア本人の「プロフィール」。自分のスキルシートを見て、まだ無ければ登録し、あれば直す（ExecPlan 018 U1・U2。ui-and-screen-design.md「3.1」）。
 *
 * - どのスキルシートかは、送られた値でなくログインしている人から決める。Engineer の無いエンジニアのロールのユーザーは、見られるが登録・編集できない
 * - 別の画面の変更が先に入っていて拒否したら、登録からでも編集の画面へ送り、今の内容と、入力した文の入った入力欄を並べる。
 *   拒否された画面を読み込み直すと、入力した文の無い、ふつうの編集の画面になる（ほかの入力の誤りの画面と同じ）
 * - 登録フォームで送った内容と、自分が書いた面談の補足も読める（ExecPlan 034 U1・U3。書くのは InterviewSupplementController）。どの登録かは、ログインしている人から決める（OwnEngineerLead）
 */
final class ProfileController extends Controller
{
    /** 別の画面の変更が先に入っていたときの誤りの名前（欄に結び付かない） */
    public const STALE_ERROR = 'skill_sheet';

    public function show(Request $request, WebPushSettings $pushSettings, #[CurrentUser] User $user): View
    {
        $submitted = self::submitted($user);

        return view('engineer.profile.show', [
            'skillSheet' => self::skillSheet($user),
            'submitted' => $submitted,
            'supplements' => $submitted === null ? null : self::supplements($submitted),
            'pushSetting' => PushSetting::for($pushSettings, $request, $user),
        ]);
    }

    /**
     * 自分の登録があれば、フォームで送ったスキルを最初の値として入れ、送った内容を並べる（ExecPlan 034 U2。access-control-and-roles.md「6.16」）。
     * 入力を持って戻ったときは、空にした欄も含めて、送った値を出す（最初の値に戻さない）。
     *
     * 登録済みなら「プロフィール」へ送る。ただし、登録の入力の誤りで戻る間に別の画面で登録されていたら、入力した文を持ったまま編集へ送る
     */
    public function create(Request $request, #[CurrentUser] User $user): View|RedirectResponse
    {
        Gate::authorize('create', SkillSheet::class);

        if (self::skillSheet($user) === null) {
            $isFresh = self::forgetInputOfOtherScreen($request);
            $submitted = self::submitted($user);

            return view('engineer.profile.create', ['submitted' => $submitted, 'initialSkills' => $isFresh ? $submitted?->skills : null]);
        }

        if (self::resubmittedKey($request) === null) {
            return redirect()->route('engineer.profile.index');
        }

        $request->session()->reflash();

        return redirect()->route('engineer.profile.edit');
    }

    public function store(SkillSheetRequest $request, SaveSkillSheet $save, #[CurrentUser] User $user): RedirectResponse
    {
        // 登録の画面が見せるのは、いつも未登録の状態
        return self::save($request, $save, $user, SaveSkillSheet::openedKey(null), 'スキルシートを登録しました。');
    }

    /**
     * まだ無ければ、登録への入口のある「プロフィール」へ送る。
     *
     * 入力した文を持って戻ったときは、送った時点の「画面に見せた内容」と今の内容を比べ、違えば今の内容を並べて見せる。
     * どちらの場合も画面が見せているのは今の内容なので、次に送る「画面に見せた内容」は今の内容から作る
     */
    public function edit(Request $request, #[CurrentUser] User $user): View|RedirectResponse
    {
        $skillSheet = self::skillSheet($user);

        if ($skillSheet === null) {
            Gate::authorize('create', SkillSheet::class);

            return redirect()->route('engineer.profile.index');
        }

        Gate::authorize('update', $skillSheet);
        $openedKey = SaveSkillSheet::openedKey($skillSheet);
        $resubmittedKey = self::resubmittedKey($request);

        if ($resubmittedKey === null) {
            // ほかの画面の直前の入力が残っていると、入力欄が今の内容でなく空になる（App\View\FieldValue）。この要求で消える値なので、先に消す
            $request->session()->forget('_old_input');
        }

        return view('engineer.profile.edit', [
            'skillSheet' => $skillSheet,
            'openedKey' => $openedKey,
            'isStale' => $resubmittedKey !== null && $resubmittedKey !== $openedKey,
        ]);
    }

    public function update(SkillSheetRequest $request, SaveSkillSheet $save, #[CurrentUser] User $user): RedirectResponse
    {
        return self::save($request, $save, $user, $request->openedKey(), 'スキルシートを保存しました。');
    }

    private static function save(SkillSheetRequest $request, SaveSkillSheet $save, User $user, string $openedKey, string $notice): RedirectResponse
    {
        $engineer = $user->engineer ?? throw new LogicException('Policy を通ったのに、ログインしているユーザーの Engineer が無い');
        $content = $request->content();

        try {
            $save->handle($engineer, $openedKey, $content);
        } catch (StaleSkillSheetException) {
            // 「画面に見せた内容」を空にして、編集の画面が必ず「変更が先に入った」と見なすようにする（移る間に内容が元へ戻っても、保存しなかったことを伝える）
            return redirect()->route('engineer.profile.edit')->withInput([...$content, SkillSheetRequest::OPENED_KEY => '']);
        }

        return redirect()->route('engineer.profile.index')->with(Notice::SESSION_KEY, $notice);
    }

    /**
     * スキルシートの入力を持って戻ってきたとき、その入力が送った「画面に見せた内容」（文字列でなければ空文字）。
     * 入力が無いか、ほかの画面の入力なら null
     */
    private static function resubmittedKey(Request $request): ?string
    {
        $old = $request->session()->getOldInput();

        if (! is_array($old) || ! array_key_exists(SkillSheetRequest::OPENED_KEY, $old)) {
            return null;
        }

        return is_string($old[SkillSheetRequest::OPENED_KEY]) ? $old[SkillSheetRequest::OPENED_KEY] : '';
    }

    /**
     * 登録の画面を、送り直しでなく開いたか。ほかの画面の直前の入力が残っていれば捨てる（残すと、最初の値が入らず、空の欄になる。App\View\FieldValue）。
     * 欄が1つも無い送信も、送り直しとして扱う。スキルの欄はほかの画面（登録フォーム）にもあるので、見分けに使わない
     */
    private static function forgetInputOfOtherScreen(Request $request): bool
    {
        $old = $request->session()->get('_old_input');

        if ($old === null) {
            return true;
        }
        if ($old === [] || (is_array($old) && array_intersect_key($old, [SkillSheetRequest::OPENED_KEY => true, 'ai_skills' => true, 'experience' => true]) !== [])) {
            return false;
        }

        $request->session()->forget('_old_input');

        return true;
    }

    /**
     * ログインしているエンジニアの今のスキルシート（無ければ null）
     */
    private static function skillSheet(User $user): ?SkillSheet
    {
        $skillSheet = $user->engineer === null ? null : SaveSkillSheet::current($user->engineer);

        if ($skillSheet !== null) {
            Gate::authorize('view', $skillSheet);
        }

        return $skillSheet;
    }

    /**
     * ログインしているエンジニアが登録フォームで送った内容（自分の登録が無ければ null）
     */
    private static function submitted(User $user): ?EngineerLead
    {
        $lead = OwnEngineerLead::find($user);

        if ($lead !== null) {
            Gate::authorize('viewSubmitted', $lead);
        }

        return $lead;
    }

    /**
     * 自分の登録に、ログインして書いた面談の補足（新しい順）。リンクから届いた文は出さない（ExecPlan 036 U1。access-control-and-roles.md「6.18」）
     *
     * @return Collection<int, InterviewSupplement>
     */
    private static function supplements(EngineerLead $lead): Collection
    {
        Gate::authorize('viewOwn', [InterviewSupplement::class, $lead]);

        return $lead->interviewSupplements()->writtenByEngineer()->newestFirst()->get();
    }
}

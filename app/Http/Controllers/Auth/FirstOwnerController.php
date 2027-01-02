<?php

namespace App\Http\Controllers\Auth;

use App\Actions\CreateFirstOwner;
use App\Exceptions\FirstOwnerBusyException;
use App\Exceptions\FirstOwnerExistsException;
use App\Exceptions\FirstOwnerPassphraseUnavailableException;
use App\Http\Controllers\Controller;
use App\Services\FirstOwnerPassphrase;
use App\Services\LinkIssuance;
use App\View\Notice;
use App\View\OldInputScreen;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * オーナーがいない間だけ開ける、最初のオーナーを作る画面（ExecPlan 043。access-control-and-roles.md「6.24」）
 *
 * - オーナーがいれば、開いても送っても 404。作る順番が来たときにも見直す（FirstOwnerTurn）
 * - 合言葉が合うまでは、ほかの欄を見ない。送れない状態（https:// でない・合言葉を読み取れない）では、理由を出す画面へ戻す
 * - 入力の規則は、コマンドと同じく CreateFirstOwner が持つ
 */
final class FirstOwnerController extends Controller
{
    public const CREATED = '最初のオーナーを作りました。メールアドレスと、決めたパスワードでログインしてください。';

    public const WRONG_PASSPHRASE = '合言葉が違います。サーバーのファイルに書いてある合言葉を、そのまま写してください。';

    public const INSECURE = '本番の URL が https:// で始まる設定になっていないので、この画面からは作れません。';

    /** INSECURE の直し方 */
    private const INSECURE_STEPS = ['HTTPS で公開し、.env の APP_URL を https:// で始まる URL に直してから、この画面を開き直してください。'];

    public function __construct(
        private readonly CreateFirstOwner $createFirstOwner,
        private readonly FirstOwnerPassphrase $passphrase,
        private readonly LinkIssuance $links,
    ) {}

    public function create(Request $request): View
    {
        $this->ensureNoOwner();
        OldInputScreen::keepOnlyFor($request, route('first-owner.create'));
        if ($this->isInsecure()) {
            return self::unavailable(self::INSECURE, self::INSECURE_STEPS);
        }

        try {
            $this->passphrase->prepare();
        } catch (FirstOwnerExistsException) {
            throw new NotFoundHttpException;
        } catch (FirstOwnerBusyException $exception) {
            return self::unavailable($exception->getMessage(), []);
        } catch (FirstOwnerPassphraseUnavailableException $exception) {
            return self::unavailable($exception->getMessage(), $exception->steps);
        }

        return view('auth.first-owner');
    }

    /**
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        $this->ensureNoOwner();
        $screen = route('first-owner.create');
        if ($this->isInsecure()) {
            return redirect()->to($screen);
        }
        OldInputScreen::remember($request, $screen);

        try {
            if (! $this->passphrase->matches(self::text($request, 'passphrase'))) {
                throw ValidationException::withMessages(['passphrase' => self::WRONG_PASSPHRASE]);
            }
            $owner = $this->createFirstOwner->create(
                self::text($request, 'name'),
                self::text($request, 'email'),
                self::text($request, 'password'),
                self::text($request, 'password_confirmation'),
            );
        } catch (FirstOwnerPassphraseUnavailableException) {
            return redirect()->to($screen);
        } catch (FirstOwnerExistsException) {
            throw new NotFoundHttpException;
        } catch (ValidationException $exception) {
            throw $exception->redirectTo($screen);
        }

        // LOG_LEVEL を上げた環境でも残るよう warning にする
        Log::warning('最初のオーナーを画面から作った', ['user_id' => $owner->id, 'ip' => $request->ip()]);

        return redirect()->route('login')->with(Notice::SESSION_KEY, self::CREATED);
    }

    /**
     * @throws NotFoundHttpException
     */
    private function ensureNoOwner(): void
    {
        if ($this->createFirstOwner->ownerExists()) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * 登録リンクを出せない本番か（判定だけを使う。文はリンクの話なので使わない）
     */
    private function isInsecure(): bool
    {
        return $this->links->refusal() !== null;
    }

    /**
     * @param  list<string>  $steps
     */
    private static function unavailable(string $reason, array $steps): View
    {
        return view('auth.first-owner-unavailable', ['reason' => $reason, 'steps' => $steps]);
    }

    /**
     * 空の欄（null で届く）と、文字列でない値は、空として扱う
     */
    private static function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
}

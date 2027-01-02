<?php

namespace Tests\Support;

use App\Enums\UserRole;
use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\RedirectIfAuthenticated;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\SetCacheHeaders;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\AuthenticateSession;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleRequests\EndpointResolver;
use LogicException;

/**
 * 全ルートの「誰が開けるか」の表と、実際のルートとの照合（ExecPlan 007 U2）。
 *
 * 後の ExecPlan は、ルートを足す変更と同じ変更でここの表に行を足す。表と実物が食い違うと tests/Feature/RouteAccessTest.php が落ちる。
 *
 * - 行はメソッドと URI の組（ルート名は見ない。名前の無いルートも、パッケージが足すルートも同じに扱う）
 * - 見るのは、ルーターが別名・グループ・withoutMiddleware の除外・コントローラーのミドルウェアを解決した後のミドルウェア
 *   （Router::gatherRouteMiddleware。リクエストの処理で実際にかかるものと同じ）
 * - 読み取り以外のメソッド（POST など）は、CSRF の検査（PreventRequestForgery）がかかっていなければ違反。
 *   CSRF の除外の一覧（bootstrap/app.php の preventRequestForgery(except:) など）は空でなければ違反
 * - ログインの要るルートに、無効の人を止める判定（EnsureContactIsActive）がかかっていなければ違反。どのロールの行でも同じ（ExecPlan 024 U3、032 U1）
 * - ログインの要るルートに、パスワードが変わった人のほかのログインを切る確認（auth.session）がかかっていなければ違反（ExecPlan 026 U1）
 * - Livewire の更新の通信は画面のルートとは別の URL に届くので、auth・auth.session・ロールの制限・無効の人を止める判定が Livewire の persistent middleware に
 *   登録されていなければ違反（登録されていれば、画面のルートのものがもう一度かかる）
 */
final class RouteAccess
{
    /** 表の URI で、Livewire の内部のルートの接頭辞（APP_KEY から作られ、環境ごとに変わる）を置き換える文字列 */
    public const LIVEWIRE_PREFIX = '/livewire-*';

    private const PUBLIC = 'public';

    private const GUEST = 'guest';

    private const AUTHENTICATED = 'authenticated';

    private const ROLES = 'roles';

    /**
     * @param  list<UserRole>  $roles
     */
    private function __construct(
        public readonly string $kind,
        public readonly string $reason,
        public readonly array $roles,
    ) {}

    /** 誰でも開ける。開けてよい理由を書く */
    public static function public(string $reason): self
    {
        if (trim($reason) === '') {
            throw new LogicException('公開のルートには理由を書く');
        }

        return new self(self::PUBLIC, $reason, []);
    }

    /** 未ログインのときだけ開ける（guest。ログイン済みなら入口へ送る） */
    public static function guestOnly(): self
    {
        return new self(self::GUEST, '', []);
    }

    /** ログインしていれば、ロールを問わず開ける */
    public static function authenticated(): self
    {
        return new self(self::AUTHENTICATED, '', []);
    }

    /** ログインしていて、並べたロールのときだけ開ける */
    public static function roles(UserRole ...$roles): self
    {
        if ($roles === []) {
            throw new LogicException('開けるロールを1つ以上並べる');
        }

        return new self(self::ROLES, '', array_values($roles));
    }

    /**
     * 全ルートの表。キーは「メソッド（| 区切り） URI」（URI は / で始め、ドメインがあれば前に付ける）
     *
     * @return array<string, self>
     */
    public static function table(): array
    {
        $livewire = self::LIVEWIRE_PREFIX;
        // Livewire はスクリプトのルートを APP_DEBUG で切り替える（FrontendAssets::boot）
        $livewireScript = config('app.debug') === true ? 'livewire.js' : 'livewire.min.js';

        return [
            'GET|HEAD /' => self::authenticated(),
            'GET|HEAD /login' => self::guestOnly(),
            'POST /login' => self::guestOnly(),
            'GET|HEAD /first-owner' => self::guestOnly(),
            'POST /first-owner' => self::guestOnly(),
            'GET|HEAD /invitations/{token}' => self::guestOnly(),
            'POST /invitations/{token}' => self::guestOnly(),
            'GET|HEAD /interview-supplements/received' => self::guestOnly(),
            'GET|HEAD /interview-supplements/{token}' => self::guestOnly(),
            'POST /interview-supplements/{token}' => self::guestOnly(),
            'GET|HEAD /forgot-password' => self::guestOnly(),
            'POST /forgot-password' => self::guestOnly(),
            'GET|HEAD /reset-password/{token}' => self::guestOnly(),
            'POST /reset-password/{token}' => self::guestOnly(),
            'POST /logout' => self::public('ログアウト（ExecPlan 037 U3）。セッションが切れた後でも、その端末の通知の登録を消してログイン画面へ送る。変わるのは、送ったブラウザのセッションと端末の登録だけ'),
            'GET|HEAD /up' => self::public('ヘルスチェック（Laravel）。死活監視が未ログインで開く。業務のデータを出さない'),
            'GET|HEAD /manifest.webmanifest' => self::public('ホーム画面に追加するためのアプリの情報（マニフェスト）。ブラウザがクッキー無しで取りに来る。導入先ごとに変わる値は APP_NAME だけ'),
            'GET|HEAD /engineer-registration' => self::public('エンジニアの登録フォーム（ExecPlan 028）。まだアカウントの無い人が開く。設定で閉じている間は 404。登録済みの情報を出さない'),
            'POST /engineer-registration' => self::public('エンジニアの登録フォームの送信。新しい見込みエンジニアを足すだけで、前の登録を読まず変えない。件数の上限と見えない欄で、迷惑な送信を抑える'),
            'GET|HEAD /engineer-registration/received' => self::public('エンジニアの登録を受け付けた画面。受け付けたことと問い合わせ先だけを出し、送った内容を出さない'),

            'GET|HEAD /agent' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/clients' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/clients/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/clients' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/clients/{client}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/clients/{client}/edit' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/clients/{client}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/clients/{client}/contacts/invitations/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/clients/{client}/contacts/invitations/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/client-contacts/{clientContact}/invitations/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/client-contacts/{clientContact}/invitations/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/client-contacts/{clientContact}/invitations/{invitation}/reissue' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/client-contacts/{clientContact}/invitations/{invitation}/reissue' => self::roles(UserRole::Agent, UserRole::Owner),
            'DELETE /agent/client-contacts/{clientContact}/invitations/{invitation}' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/client-contacts/{clientContact}/deactivation' => self::roles(UserRole::Agent, UserRole::Owner),
            'DELETE /agent/client-contacts/{clientContact}/deactivation' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/clients/{client}/projects/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/clients/{client}/projects' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/projects/{project}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/projects/{project}/edit' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/projects/{project}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/projects/{project}/contracts/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/projects/{project}/contracts' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/contracts/{contract}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/contracts/{contract}/edit' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/contracts/{contract}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/contracts/{contract}/terms' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/contracts/{contract}/terms' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/contracts/{contract}/early-end' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/contracts/{contract}/early-end' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/contracts/{contract}/work-reports/{month}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/contracts/{contract}/work-reports/{month}/files/{file}' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/work-reports/{workReport}/confirm' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/work-reports/{workReport}/return' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineers' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineers/{engineer}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineers/invitations/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/engineers/invitations/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineers/invitations/{invitation}/reissue' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/engineers/invitations/{invitation}/reissue' => self::roles(UserRole::Agent, UserRole::Owner),
            'DELETE /agent/engineers/invitations/{invitation}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/file' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/engineer-leads/{engineerLead}/assignee' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/first-contact' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/engineer-leads/{engineerLead}/first-contact' => self::roles(UserRole::Agent, UserRole::Owner),
            'DELETE /agent/engineer-leads/{engineerLead}/first-contact' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/state' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/engineer-leads/{engineerLead}/state' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/interview' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/engineer-leads/{engineerLead}/interview' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/next-action' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/engineer-leads/{engineerLead}/next-action' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/interview-notes/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/engineer-leads/{engineerLead}/interview-notes' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/interview-notes/{interviewNote}/erasure' => self::roles(UserRole::Agent, UserRole::Owner),
            'DELETE /agent/engineer-leads/{engineerLead}/interview-notes/{interviewNote}/erasure' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/engineer-leads/{engineerLead}/interview-reminder' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/interview-reminder/mode' => self::roles(UserRole::Agent, UserRole::Owner),
            'PUT /agent/engineer-leads/{engineerLead}/interview-reminder/mode' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/engineer-leads/{engineerLead}/acknowledgement' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/deletion' => self::roles(UserRole::Agent, UserRole::Owner),
            'DELETE /agent/engineer-leads/{engineerLead}/deletion' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/invitations/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/engineer-leads/{engineerLead}/invitations/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/interview-supplements/{interviewSupplement}/erasure' => self::roles(UserRole::Agent, UserRole::Owner),
            'DELETE /agent/engineer-leads/{engineerLead}/interview-supplements/{interviewSupplement}/erasure' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/supplement-link/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/engineer-leads/{engineerLead}/supplement-link/create' => self::roles(UserRole::Agent, UserRole::Owner),
            'GET|HEAD /agent/engineer-leads/{engineerLead}/supplement-link/reissue' => self::roles(UserRole::Agent, UserRole::Owner),
            'POST /agent/engineer-leads/{engineerLead}/supplement-link/reissue' => self::roles(UserRole::Agent, UserRole::Owner),
            'DELETE /agent/engineer-leads/{engineerLead}/supplement-link' => self::roles(UserRole::Agent, UserRole::Owner),

            'GET|HEAD /owner/agents' => self::roles(UserRole::Owner),
            'GET|HEAD /owner/agents/invitations/create' => self::roles(UserRole::Owner),
            'POST /owner/agents/invitations/create' => self::roles(UserRole::Owner),
            'GET|HEAD /owner/agents/invitations/{invitation}/reissue' => self::roles(UserRole::Owner),
            'POST /owner/agents/invitations/{invitation}/reissue' => self::roles(UserRole::Owner),
            'DELETE /owner/agents/invitations/{invitation}' => self::roles(UserRole::Owner),
            'POST /owner/agents/{agent}/deactivation' => self::roles(UserRole::Owner),
            'DELETE /owner/agents/{agent}/deactivation' => self::roles(UserRole::Owner),
            'GET|HEAD /owner/password-resets' => self::roles(UserRole::Owner),
            'GET|HEAD /owner/password-resets/{user}' => self::roles(UserRole::Owner),
            'POST /owner/password-resets/{user}' => self::roles(UserRole::Owner),
            'GET|HEAD /owner/demo' => self::roles(UserRole::Owner),
            'POST /owner/demo' => self::roles(UserRole::Owner),
            'DELETE /owner/demo' => self::roles(UserRole::Owner),
            'GET|HEAD /owner/exports' => self::roles(UserRole::Owner),
            'POST /owner/exports/{type}' => self::roles(UserRole::Owner),
            'GET|HEAD /engineer' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/work-records' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/work-records/create' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/work-records/calendar' => self::roles(UserRole::Engineer),
            'POST /engineer/work-records' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/work-records/{workRecord}/close' => self::roles(UserRole::Engineer),
            'PUT /engineer/work-records/{workRecord}/close' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/work-records/{workRecord}' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/work-records/{workRecord}/edit' => self::roles(UserRole::Engineer),
            'PUT /engineer/work-records/{workRecord}' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/contracts' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/contracts/{contract}' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/contracts/{contract}/work-reports/{month}' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/contracts/{contract}/work-reports/{month}/file' => self::roles(UserRole::Engineer),
            'POST /engineer/contracts/{contract}/work-reports/{month}' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/contracts/{contract}/work-report-files' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/contracts/{contract}/work-report-files/{month}' => self::roles(UserRole::Engineer),
            'POST /engineer/contracts/{contract}/work-report-files/{month}' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/work-start' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/work-end' => self::roles(UserRole::Engineer),
            'POST /engineer/contracts/{contract}/work-start' => self::roles(UserRole::Engineer),
            'POST /engineer/contracts/{contract}/work-end' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/profile' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/profile/skill-sheet/create' => self::roles(UserRole::Engineer),
            'POST /engineer/profile/skill-sheet' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/profile/skill-sheet/edit' => self::roles(UserRole::Engineer),
            'PUT /engineer/profile/skill-sheet' => self::roles(UserRole::Engineer),
            'POST /engineer/profile/push-subscription' => self::roles(UserRole::Engineer),
            'DELETE /engineer/profile/push-subscription' => self::roles(UserRole::Engineer),
            'DELETE /engineer/profile/push-subscriptions' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/profile/interview-supplements/create' => self::roles(UserRole::Engineer),
            'POST /engineer/profile/interview-supplements' => self::roles(UserRole::Engineer),
            'GET|HEAD /engineer/profile/interview-supplements/{interviewSupplement}/erasure' => self::roles(UserRole::Engineer),
            'DELETE /engineer/profile/interview-supplements/{interviewSupplement}/erasure' => self::roles(UserRole::Engineer),
            'GET|HEAD /client' => self::roles(UserRole::ClientContact),
            'GET|HEAD /client/work-reports/{workReport}' => self::roles(UserRole::ClientContact),
            'GET|HEAD /client/work-reports/{workReport}/file' => self::roles(UserRole::ClientContact),
            'POST /client/work-reports/{workReport}/confirm' => self::roles(UserRole::ClientContact),
            'POST /client/work-reports/{workReport}/return' => self::roles(UserRole::ClientContact),

            "GET|HEAD {$livewire}/{$livewireScript}" => self::public('Livewire のスクリプト。ログイン画面でも読む。パッケージに同梱のファイルで、データを含まない'),
            "GET|HEAD {$livewire}/livewire.min.js.map" => self::public('Livewire のスクリプトのソースマップ。パッケージに同梱のファイルで、データを含まない'),
            "GET|HEAD {$livewire}/livewire.csp.min.js.map" => self::public('Livewire の CSP 版スクリプトのソースマップ。パッケージに同梱のファイルで、データを含まない'),
            "GET|HEAD {$livewire}/js/{component}.js" => self::public('Livewire のコンポーネントのスクリプト。コンポーネントのソースの一部で、データを含まない'),
            "GET|HEAD {$livewire}/css/{component}.css" => self::public('Livewire のコンポーネントの CSS。コンポーネントのソースの一部で、データを含まない'),
            "GET|HEAD {$livewire}/css/{component}.global.css" => self::public('Livewire のコンポーネントの全体の CSS。コンポーネントのソースの一部で、データを含まない'),
            "POST {$livewire}/update" => self::public('Livewire の更新の通信。画面のルートの auth とロールの制限を、Livewire の persistent middleware がもう一度かける（この検査が登録を確かめる）'),
            "POST {$livewire}/upload-file" => self::public('Livewire のファイルの送信。コンポーネントが発行する署名付き URL でなければ 401（FileUploadController）'),
            "GET|HEAD {$livewire}/preview-file/{filename}" => self::public('Livewire の送信中のファイルの表示。コンポーネントが発行する署名付き URL でなければ 401（FilePreviewController）'),
        ];
    }

    /**
     * 名前のルートの行（ロールの入口の期待を表から作るため）
     */
    public static function forRouteName(string $name, ?Router $router = null): self
    {
        $router ??= app('router');
        $route = $router->getRoutes()->getByName($name) ?? throw new LogicException("ルート {$name} が無い");

        return self::table()[self::key($route)] ?? throw new LogicException("ルート {$name} が表に無い");
    }

    /** このロールが開けるか（ロールの制限の行だけ。ほかの種類は対象外） */
    public function allows(UserRole $role): bool
    {
        if ($this->kind !== self::ROLES) {
            throw new LogicException('ロールの制限の行でない');
        }

        return in_array($role, $this->roles, true);
    }

    /**
     * ルートの表のキー（メソッド（| 区切り） [ドメイン]/URI。Livewire の接頭辞は LIVEWIRE_PREFIX に揃える）
     */
    public static function key(Route $route): string
    {
        $uri = '/'.ltrim($route->uri(), '/');
        $livewire = EndpointResolver::prefix();
        if ($uri === $livewire || str_starts_with($uri, $livewire.'/')) {
            $uri = self::LIVEWIRE_PREFIX.substr($uri, strlen($livewire));
        }

        return implode('|', $route->methods()).' '.($route->getDomain() ?? '').$uri;
    }

    /**
     * 表と実物の食い違いの一覧（無ければ空）
     *
     * @param  array<string, self>|null  $table  省略すると table()
     * @return list<string>
     */
    public static function violations(?Router $router = null, ?array $table = null): array
    {
        $router ??= app('router');
        $table ??= self::table();
        $violations = [];

        $seen = [];
        foreach ($router->getRoutes()->getRoutes() as $route) {
            // RouteCollection は同じメソッド（| 区切り）とドメインと URI のルートを後のもので上書きするので、キーは重ならない
            $key = self::key($route);
            $seen[$key] = true;

            $middleware = array_values(array_filter($router->gatherRouteMiddleware($route), 'is_string'));
            $expected = $table[$key] ?? null;
            if ($expected === null) {
                $violations[] = "{$key}: 表に無い（tests/Support/RouteAccess.php に誰が開けるかの行を足す）";

                continue;
            }

            foreach (self::routeViolations($middleware, $expected) as $violation) {
                $violations[] = "{$key}: {$violation}";
            }

            $writes = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']);
            if ($writes !== [] && ! self::has($middleware, PreventRequestForgery::class)) {
                $violations[] = "{$key}: 読み取り以外のメソッドに CSRF の検査（PreventRequestForgery）がかかっていない";
            }
        }

        foreach (array_keys($table) as $key) {
            if (! isset($seen[$key])) {
                $violations[] = "{$key}: 表にあるが、ルートが無い";
            }
        }

        $excluded = app(PreventRequestForgery::class)->getExcludedPaths();
        if ($excluded !== []) {
            $violations[] = 'CSRF の検査の除外の一覧が空でない: '.json_encode($excluded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        $persistent = Livewire::getPersistentMiddleware();
        foreach ([Authenticate::class, AuthenticateSession::class, EnsureUserHasRole::class, EnsureContactIsActive::class] as $required) {
            if (! in_array($required, $persistent, true)) {
                $violations[] = "Livewire の persistent middleware に {$required} が無い（Livewire の更新の通信で素通りする）";
            }
        }

        return $violations;
    }

    /**
     * 画面をブラウザに残させない指定（SetCacheHeaders の no_store と private）がかかっていない、表の GET のルートの一覧（無ければ空。
     * ExecPlan 027 U2。ui-and-screen-design.md「5.4」）。公開の行は対象外。表に無いルートは violations() が報告する
     *
     * @param  array<string, self>|null  $table  省略すると table()
     * @return list<string>
     */
    public static function storableViolations(?Router $router = null, ?array $table = null): array
    {
        $router ??= app('router');
        $table ??= self::table();
        $violations = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            $key = self::key($route);
            $expected = $table[$key] ?? null;
            if ($expected === null || $expected->kind === self::PUBLIC || ! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $middleware = array_values(array_filter($router->gatherRouteMiddleware($route), 'is_string'));
            foreach (self::parameters($middleware, SetCacheHeaders::class) as $options) {
                if (array_diff(['no_store', 'private'], explode(';', $options)) === []) {
                    continue 2;
                }
            }
            $violations[] = "{$key}: ブラウザに残させない指定（cache.headers の no_store と private）がかかっていない（routes/web.php の guest か auth のグループの中に置く）";
        }

        return $violations;
    }

    /**
     * @param  list<string>  $middleware  解決済みのミドルウェア
     * @return list<string>
     */
    private static function routeViolations(array $middleware, self $expected): array
    {
        $hasAuth = self::has($middleware, Authenticate::class);
        $hasGuest = self::has($middleware, RedirectIfAuthenticated::class);
        $roleSpecs = self::parameters($middleware, EnsureUserHasRole::class);

        $violations = [];
        if (count($roleSpecs) > 1) {
            $violations[] = 'ロールの制限が2つ以上かかっている（1つにまとめる）';
        }

        switch ($expected->kind) {
            case self::PUBLIC:
                if ($hasAuth || $hasGuest || $roleSpecs !== []) {
                    $violations[] = '表では公開だが、auth・guest・ロールの制限のどれかがかかっている';
                }
                break;
            case self::GUEST:
                if (! $hasGuest) {
                    $violations[] = '表では未ログインだけだが、guest がかかっていない';
                }
                if ($hasAuth || $roleSpecs !== []) {
                    $violations[] = '表では未ログインだけだが、auth かロールの制限がかかっている';
                }
                break;
            case self::AUTHENTICATED:
                if (! $hasAuth) {
                    $violations[] = 'auth がかかっていない';
                }
                if ($hasGuest || $roleSpecs !== []) {
                    $violations[] = '表ではログインだけだが、guest かロールの制限がかかっている';
                }
                break;
            case self::ROLES:
                if (! $hasAuth) {
                    $violations[] = 'auth がかかっていない';
                }
                if ($hasGuest) {
                    $violations[] = '表ではロールの制限だが、guest がかかっている';
                }
                if ($roleSpecs === []) {
                    $violations[] = 'ロールの制限（EnsureUserHasRole）がかかっていない';
                } elseif (count($roleSpecs) === 1) {
                    $actual = self::roleValues(explode(',', $roleSpecs[0]));
                    $wanted = self::roleValues(array_map(fn (UserRole $role): string => $role->value, $expected->roles));
                    if ($actual !== $wanted) {
                        $violations[] = 'ロールが表と違う（表: '.implode(',', $wanted).'、ルート: '.implode(',', $actual).'）';
                    }
                }
                break;
            default:
                throw new LogicException("知らない種類: {$expected->kind}");
        }

        // auth が無いルートは、上でそのことだけを伝える
        if ($hasAuth && $expected->requiresLogin() && ! self::has($middleware, AuthenticateSession::class)) {
            $violations[] = 'ログインが要るが、パスワードが変わった人のほかのログインを切る確認（auth.session）がかかっていない（routes/web.php の auth のグループの中に置く）';
        }
        if ($hasAuth && $expected->requiresLogin() && ! self::has($middleware, EnsureContactIsActive::class)) {
            $violations[] = 'ログインの要るルートだが、無効の人を止める判定（EnsureContactIsActive）がかかっていない（routes/web.php の auth のグループの中に置く）';
        }

        return $violations;
    }

    /**
     * ログインの要る行か（ログインだけの行と、ロールの制限の行）
     */
    private function requiresLogin(): bool
    {
        return $this->kind === self::AUTHENTICATED || $this->kind === self::ROLES;
    }

    /**
     * @param  list<string>  $middleware
     */
    private static function has(array $middleware, string $class): bool
    {
        foreach ($middleware as $name) {
            if (self::className($name) === $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * そのクラスのミドルウェアの引数（: の後ろ）の一覧
     *
     * @param  list<string>  $middleware
     * @return list<string>
     */
    private static function parameters(array $middleware, string $class): array
    {
        $parameters = [];
        foreach ($middleware as $name) {
            if (self::className($name) === $class) {
                $parameters[] = str_contains($name, ':') ? substr($name, strpos($name, ':') + 1) : '';
            }
        }

        return $parameters;
    }

    private static function className(string $middleware): string
    {
        return explode(':', $middleware, 2)[0];
    }

    /**
     * 並びと重複を揃えたロールの値
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function roleValues(array $values): array
    {
        $values = array_values(array_unique($values));
        sort($values);

        return $values;
    }
}

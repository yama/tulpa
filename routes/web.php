<?php

use App\Enums\UserRole;
use App\Http\Controllers\Agent\ClientContactDeactivationController;
use App\Http\Controllers\Agent\ClientContactInvitationController;
use App\Http\Controllers\Agent\ClientContactReinvitationController;
use App\Http\Controllers\Agent\ClientContactReissueController;
use App\Http\Controllers\Agent\ClientController;
use App\Http\Controllers\Agent\ContractController;
use App\Http\Controllers\Agent\ContractEarlyEndController;
use App\Http\Controllers\Agent\ContractTermsController;
use App\Http\Controllers\Agent\DashboardController;
use App\Http\Controllers\Agent\EngineerController;
use App\Http\Controllers\Agent\EngineerInvitationController;
use App\Http\Controllers\Agent\EngineerLeadAcknowledgementController;
use App\Http\Controllers\Agent\EngineerLeadAssigneeController;
use App\Http\Controllers\Agent\EngineerLeadController;
use App\Http\Controllers\Agent\EngineerLeadDeletionController;
use App\Http\Controllers\Agent\EngineerLeadFileController;
use App\Http\Controllers\Agent\EngineerLeadFirstContactController;
use App\Http\Controllers\Agent\EngineerLeadInterviewController;
use App\Http\Controllers\Agent\EngineerLeadInterviewReminderController;
use App\Http\Controllers\Agent\EngineerLeadInvitationController;
use App\Http\Controllers\Agent\EngineerLeadNextActionController;
use App\Http\Controllers\Agent\EngineerLeadStatusController;
use App\Http\Controllers\Agent\InterviewNoteController;
use App\Http\Controllers\Agent\InterviewNoteErasureController;
use App\Http\Controllers\Agent\InterviewReminderModeController;
use App\Http\Controllers\Agent\InterviewSupplementErasureController as AgentInterviewSupplementErasureController;
use App\Http\Controllers\Agent\InterviewSupplementLinkController as AgentInterviewSupplementLinkController;
use App\Http\Controllers\Agent\InterviewSupplementLinkReissueController;
use App\Http\Controllers\Agent\InvitationReissueController;
use App\Http\Controllers\Agent\ProjectController;
use App\Http\Controllers\Agent\WorkReportConfirmController as AgentWorkReportConfirmController;
use App\Http\Controllers\Agent\WorkReportController as AgentWorkReportController;
use App\Http\Controllers\Agent\WorkReportFileController as AgentWorkReportFileController;
use App\Http\Controllers\Agent\WorkReportReturnController as AgentWorkReportReturnController;
use App\Http\Controllers\Auth\FirstOwnerController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Client\WorkReportConfirmController;
use App\Http\Controllers\Client\WorkReportController as ClientWorkReportController;
use App\Http\Controllers\Client\WorkReportDownloadController as ClientWorkReportDownloadController;
use App\Http\Controllers\Client\WorkReportReturnController;
use App\Http\Controllers\Engineer\AllPushSubscriptionsController;
use App\Http\Controllers\Engineer\AnnualCalendarController;
use App\Http\Controllers\Engineer\ContractController as EngineerContractController;
use App\Http\Controllers\Engineer\HomeController as EngineerHomeController;
use App\Http\Controllers\Engineer\InterviewSupplementController;
use App\Http\Controllers\Engineer\InterviewSupplementErasureController;
use App\Http\Controllers\Engineer\ManualWorkRecordController;
use App\Http\Controllers\Engineer\ProfileController;
use App\Http\Controllers\Engineer\PushSubscriptionController;
use App\Http\Controllers\Engineer\WorkEndController;
use App\Http\Controllers\Engineer\WorkRecordCloseController;
use App\Http\Controllers\Engineer\WorkRecordDetailController;
use App\Http\Controllers\Engineer\WorkRecordMonthController;
use App\Http\Controllers\Engineer\WorkReportController;
use App\Http\Controllers\Engineer\WorkReportDownloadController;
use App\Http\Controllers\Engineer\WorkReportFileController;
use App\Http\Controllers\Engineer\WorkStartController;
use App\Http\Controllers\EngineerRegistrationController;
use App\Http\Controllers\EngineerRegistrationReceivedController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InterviewSupplementLinkController;
use App\Http\Controllers\InterviewSupplementReceivedController;
use App\Http\Controllers\Owner\AgentController;
use App\Http\Controllers\Owner\AgentDeactivationController;
use App\Http\Controllers\Owner\AgentInvitationController;
use App\Http\Controllers\Owner\AgentInvitationReissueController;
use App\Http\Controllers\Owner\DemoController;
use App\Http\Controllers\Owner\ExportController;
use App\Http\Controllers\Owner\PasswordResetLinkController;
use App\Http\Controllers\WebAppManifestController;
use App\Http\Middleware\EnsureContactIsActive;
use App\Http\Middleware\EnsureUserHasRole;
use Illuminate\Support\Facades\Route;

// ルートを足したら、tests/Support/RouteAccess.php の表に「誰が開けるか」の行を同じ変更で足す（表と違うとテストが落ちる）

// ホーム画面に追加するためのアプリの情報（ExecPlan 027 U1）。誰でも開ける。ブラウザがクッキー無しで取りに来るので、web のグループを外して
// 空のセッションを作らない。URL は公開した後に変えない
Route::get('/manifest.webmanifest', WebAppManifestController::class)->withoutMiddleware('web')->name('manifest');

// 画面をブラウザに残させない指定（ExecPlan 027 U2。ui-and-screen-design.md「5.4」）。ログアウトした後の「戻る」で、前の人の画面を出さないため、
// ログイン前と後の2つのグループにかける。付くのは GET で成功した応答だけ。private は、ファイルを返す応答が既定で付ける public を外すため
$doNotStore = 'cache.headers:no_store;private';

// ログイン（ExecPlan 007 U3）。ログイン済みなら guest が home へ送る（bootstrap/app.php の redirectUsersTo）
Route::middleware([
    'guest',
    $doNotStore,
])->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');

    // 最初のオーナーを作る（ExecPlan 043）。オーナーがいれば 404。開くことと送ることを合わせて、同じ IP から1分に30回まで。登録リンクとは別に数える
    // （access-control-and-roles.md「6.24」）。URL は手順書に書くので、公開した後に変えない
    Route::middleware('throttle:30,1,first-owner')->group(function () {
        Route::get('/first-owner', [FirstOwnerController::class, 'create'])->name('first-owner.create');
        Route::post('/first-owner', [FirstOwnerController::class, 'store'])->name('first-owner.store');
    });

    // 登録リンク（ExecPlan 023 U1、024 U1、030 U1）。どの種類の招待も同じ URI を使う。{token} は招待に結び付けず、使えない値の応答をどれも同じにする（UnusableInvitationException）。
    // 開くことと送ることを合わせて、同じ IP から1分に30回まで（access-control-and-roles.md「6.7」）
    Route::middleware('throttle:30,1,invitations')->group(function () {
        Route::get('/invitations/{token}', [InvitationController::class, 'show'])->name('invitations.show');
        Route::post('/invitations/{token}', [InvitationController::class, 'store'])->name('invitations.store');
    });

    // 面談の補足を書くリンク（ExecPlan 036 U2）。{token} は行に結び付けず、使えない値の応答をどれも同じにする（UnusableInterviewSupplementLinkException）。
    // 開くことと送ることを合わせて、同じ IP から1分に30回まで。登録リンクとは別に数える（access-control-and-roles.md「6.18」）
    Route::get('/interview-supplements/received', [InterviewSupplementReceivedController::class, 'show'])->name('interview-supplement-links.received');
    Route::middleware('throttle:30,1,interview-supplement-links')->group(function () {
        Route::get('/interview-supplements/{token}', [InterviewSupplementLinkController::class, 'show'])->name('interview-supplement-links.show');
        Route::post('/interview-supplements/{token}', [InterviewSupplementLinkController::class, 'store'])->name('interview-supplement-links.store');
    });

    // 再設定リンクをメールで頼む（ExecPlan 026 U3）。登録の有無が分かる制限を置かない（同じ人への間隔と上限は、応答の後に数える）
    Route::get('/forgot-password', [ForgotPasswordController::class, 'show'])->name('password.request');
    Route::post('/forgot-password', [ForgotPasswordController::class, 'store'])->name('password.email');
    // 再設定リンク（ExecPlan 026 U1）。開いただけでは、使えるリンクかを示さない。回数の制限は置かない（open-questions.md「2.12」）
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'show'])->name('password.reset');
    Route::post('/reset-password/{token}', [PasswordResetController::class, 'store'])->name('password.update');
});

// エンジニアの登録フォーム（ExecPlan 028 U2。access-control-and-roles.md「6.10」）。ログインの有無を問わず開け、設定で閉じている間は 404。
// 入力の誤りで戻った画面に本人の入力が出るので、残させない指定をかける。URL は導入者が公開サイトに貼るので、公開した後に変えない
Route::middleware($doNotStore)->group(function () {
    Route::get('/engineer-registration', [EngineerRegistrationController::class, 'create'])->name('engineer-registration.create');
    Route::post('/engineer-registration', [EngineerRegistrationController::class, 'store'])->name('engineer-registration.store');
    Route::get('/engineer-registration/received', EngineerRegistrationReceivedController::class)->name('engineer-registration.received');
});

// ログアウト。ログインの有無を問わず動く。セッションが切れた後に押したときも、その端末の通知の登録を消すため（ExecPlan 037 U3。
// access-control-and-roles.md「6.19」）。CSRF の検査（web）は外さない。誰が押しても、することは自分のセッションを捨ててログイン画面へ送ることだけ
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

// ログインの後にパスワードが変わった人（auth.session。ExecPlan 026 U1）と、無効にしたクライアント担当者とエージェント（ExecPlan 024 U3、032 U1）は、ログイン中でもここで止める。
// ログインの要るルートは、どれもこのまとまりの中に置く
Route::middleware([
    'auth',
    'auth.session',
    EnsureContactIsActive::class,
    $doNotStore,
])->group(function () {
    // トップページ。ロールの入口へ送る
    Route::get('/', HomeController::class)->name('home');

    // ロールごとの入口と、ナビゲーション（App\View\Navigation）の行き先。オーナーはエージェント用を使う（UserRole::homeRouteName()）。
    Route::middleware(EnsureUserHasRole::any(UserRole::Agent, UserRole::Owner))->group(function () {
        // 確認待ちの稼働報告を出す（ExecPlan 017 U3）
        Route::get('/agent', DashboardController::class)->name('agent.dashboard');

        // クライアント（ExecPlan 011 U2）。削除のルートは作らない。create は {client} より前に置く
        Route::get('/agent/clients', [ClientController::class, 'index'])->name('agent.clients.index');
        Route::get('/agent/clients/create', [ClientController::class, 'create'])->name('agent.clients.create');
        Route::post('/agent/clients', [ClientController::class, 'store'])->name('agent.clients.store');
        Route::get('/agent/clients/{client}', [ClientController::class, 'show'])->name('agent.clients.show');
        Route::get('/agent/clients/{client}/edit', [ClientController::class, 'edit'])->name('agent.clients.edit');
        Route::put('/agent/clients/{client}', [ClientController::class, 'update'])->name('agent.clients.update');

        // クライアント担当者の招待（ExecPlan 024 U1）。どの会社かは URL で決める。入力の画面と送信を同じ URI にする理由は、エンジニアの招待と同じ
        Route::get('/agent/clients/{client}/contacts/invitations/create', [ClientContactInvitationController::class, 'create'])->name('agent.clients.contacts.invitations.create');
        Route::post('/agent/clients/{client}/contacts/invitations/create', [ClientContactInvitationController::class, 'store'])->name('agent.clients.contacts.invitations.store');
        // 既にいる担当者の招待・再発行・取り消し（ExecPlan 024 U2）。{invitation} は uuid で、モデルに結び付けない（もう無い招待は、クライアントの詳細へ戻して伝える）。
        // その担当者の招待でなければ 404
        Route::get('/agent/client-contacts/{clientContact}/invitations/create', [ClientContactReinvitationController::class, 'create'])->whereNumber('clientContact')->name('agent.clients.contacts.reinvitations.create');
        Route::post('/agent/client-contacts/{clientContact}/invitations/create', [ClientContactReinvitationController::class, 'store'])->whereNumber('clientContact')->name('agent.clients.contacts.reinvitations.store');
        Route::get('/agent/client-contacts/{clientContact}/invitations/{invitation}/reissue', [ClientContactReissueController::class, 'show'])->whereNumber('clientContact')->whereUuid('invitation')->name('agent.clients.contacts.invitations.reissue.show');
        Route::post('/agent/client-contacts/{clientContact}/invitations/{invitation}/reissue', [ClientContactReissueController::class, 'store'])->whereNumber('clientContact')->whereUuid('invitation')->name('agent.clients.contacts.invitations.reissue.store');
        Route::delete('/agent/client-contacts/{clientContact}/invitations/{invitation}', [ClientContactInvitationController::class, 'destroy'])->whereNumber('clientContact')->whereUuid('invitation')->name('agent.clients.contacts.invitations.destroy');
        // 担当者を無効にする・有効に戻す（ExecPlan 024 U3）。担当者の行は消さない
        Route::post('/agent/client-contacts/{clientContact}/deactivation', [ClientContactDeactivationController::class, 'store'])->whereNumber('clientContact')->name('agent.clients.contacts.deactivation.store');
        Route::delete('/agent/client-contacts/{clientContact}/deactivation', [ClientContactDeactivationController::class, 'destroy'])->whereNumber('clientContact')->name('agent.clients.contacts.deactivation.destroy');

        // 案件（ExecPlan 011 U3）。登録はクライアントの下、詳細と編集は浅い URI。名前はナビゲーションの「クライアント」に付くよう
        // agent.clients. で始める（ExecPlan 011 の Decision Log）。削除のルートは作らない
        Route::get('/agent/clients/{client}/projects/create', [ProjectController::class, 'create'])->name('agent.clients.projects.create');
        Route::post('/agent/clients/{client}/projects', [ProjectController::class, 'store'])->name('agent.clients.projects.store');
        Route::get('/agent/projects/{project}', [ProjectController::class, 'show'])->name('agent.clients.projects.show');
        Route::get('/agent/projects/{project}/edit', [ProjectController::class, 'edit'])->name('agent.clients.projects.edit');
        Route::put('/agent/projects/{project}', [ProjectController::class, 'update'])->name('agent.clients.projects.update');

        // 契約（ExecPlan 011 U4）。登録は案件の下、詳細は浅い URI。名前は案件と同じく agent.clients. で始める。
        // 契約は消さない（project-contract-lifecycle.md「8.2」）ので、削除のルートは作らない
        Route::get('/agent/projects/{project}/contracts/create', [ContractController::class, 'create'])->name('agent.clients.contracts.create');
        Route::post('/agent/projects/{project}/contracts', [ContractController::class, 'store'])->name('agent.clients.contracts.store');
        Route::get('/agent/contracts/{contract}', [ContractController::class, 'show'])->name('agent.clients.contracts.show');

        // 契約の開始前の修正（登録内容の修正。ExecPlan 011 U6）。契約の update で判定し、開始日より前かは操作が決める
        Route::get('/agent/contracts/{contract}/edit', [ContractController::class, 'edit'])->name('agent.clients.contracts.edit');
        Route::put('/agent/contracts/{contract}', [ContractController::class, 'update'])->name('agent.clients.contracts.update');

        // 契約の条件の変更と途中終了（ExecPlan 011 U5）。どちらも契約の update で判定する
        Route::get('/agent/contracts/{contract}/terms', [ContractTermsController::class, 'edit'])->name('agent.clients.contracts.terms.edit');
        Route::put('/agent/contracts/{contract}/terms', [ContractTermsController::class, 'update'])->name('agent.clients.contracts.terms.update');
        Route::get('/agent/contracts/{contract}/early-end', [ContractEarlyEndController::class, 'edit'])->name('agent.clients.contracts.early-end.edit');
        Route::put('/agent/contracts/{contract}/early-end', [ContractEarlyEndController::class, 'update'])->name('agent.clients.contracts.early-end.update');

        // 契約の月ごとの稼働記録と稼働報告、確認・差戻し（ExecPlan 017 U3）。{month} は 2027-01 の形（ほかは 404）。agent_client の契約は 404（WorkReportPolicy）。
        // 記録を足す・直す・提出するルートは作らない
        Route::get('/agent/contracts/{contract}/work-reports/{month}', [AgentWorkReportController::class, 'show'])->whereNumber('contract')->name('agent.clients.contracts.work-reports.show');
        // その月の提出に使った現場指定のファイルの取り出し（ExecPlan 022 U3）。差し替える前のものも含む
        Route::get('/agent/contracts/{contract}/work-reports/{month}/files/{file}', [AgentWorkReportFileController::class, 'show'])->whereNumber(['contract', 'file'])->name('agent.clients.contracts.work-reports.files.show');
        Route::post('/agent/work-reports/{workReport}/confirm', AgentWorkReportConfirmController::class)->whereNumber('workReport')->name('agent.clients.work-reports.confirm');
        Route::post('/agent/work-reports/{workReport}/return', AgentWorkReportReturnController::class)->whereNumber('workReport')->name('agent.clients.work-reports.return');

        // エンジニアと見込みエンジニア（ExecPlan 011 U7）。見込みエンジニアの一覧はエンジニアの一覧に並べ、詳細の名前は
        // ナビゲーションの「エンジニア」に付くよう agent.engineers. で始める。エンジニアは招待で作り（下）、編集は作らない
        Route::get('/agent/engineers', [EngineerController::class, 'index'])->name('agent.engineers.index');
        Route::get('/agent/engineers/{engineer}', [EngineerController::class, 'show'])->name('agent.engineers.show');
        Route::get('/agent/engineer-leads/{engineerLead}', [EngineerLeadController::class, 'show'])->name('agent.engineers.leads.show');
        // 登録フォームで添えられたファイルの取り出し（ExecPlan 031 U1）。見込みの view で判定する。ファイルは1件までなので、番号は受け取らない
        Route::get('/agent/engineer-leads/{engineerLead}/file', EngineerLeadFileController::class)->name('agent.engineers.leads.file');
        // 見込みエンジニアの担当者と、初回連絡の記録・修正・取り消し（ExecPlan 028 U3）。どれも見込みの update で判定する
        Route::put('/agent/engineer-leads/{engineerLead}/assignee', [EngineerLeadAssigneeController::class, 'update'])->name('agent.engineers.leads.assignee.update');
        Route::get('/agent/engineer-leads/{engineerLead}/first-contact', [EngineerLeadFirstContactController::class, 'edit'])->name('agent.engineers.leads.first-contact.edit');
        Route::put('/agent/engineer-leads/{engineerLead}/first-contact', [EngineerLeadFirstContactController::class, 'update'])->name('agent.engineers.leads.first-contact.update');
        Route::delete('/agent/engineer-leads/{engineerLead}/first-contact', [EngineerLeadFirstContactController::class, 'destroy'])->name('agent.engineers.leads.first-contact.destroy');
        // 見込みエンジニアの状態（ExecPlan 029 U1）。どちらも見込みの update で判定する
        Route::get('/agent/engineer-leads/{engineerLead}/state', [EngineerLeadStatusController::class, 'edit'])->name('agent.engineers.leads.state.edit');
        Route::put('/agent/engineer-leads/{engineerLead}/state', [EngineerLeadStatusController::class, 'update'])->name('agent.engineers.leads.state.update');
        // 初回面談の候補日時・確定日時と、次のアクション期日（ExecPlan 029 U2）。どれも見込みの update で判定する
        Route::get('/agent/engineer-leads/{engineerLead}/interview', [EngineerLeadInterviewController::class, 'edit'])->name('agent.engineers.leads.interview.edit');
        Route::put('/agent/engineer-leads/{engineerLead}/interview', [EngineerLeadInterviewController::class, 'update'])->name('agent.engineers.leads.interview.update');
        // 面談のリマインダーを手で送る（ExecPlan 038 U1）。見込みの update で判定する。宛先と文は受け取らない
        Route::post('/agent/engineer-leads/{engineerLead}/interview-reminder', [EngineerLeadInterviewReminderController::class, 'store'])->name('agent.engineers.leads.interview-reminder.store');
        Route::get('/agent/engineer-leads/{engineerLead}/interview-reminder/mode', [InterviewReminderModeController::class, 'edit'])->name('agent.engineers.leads.interview-reminder.mode.edit');
        Route::put('/agent/engineer-leads/{engineerLead}/interview-reminder/mode', [InterviewReminderModeController::class, 'update'])->name('agent.engineers.leads.interview-reminder.mode.update');
        Route::get('/agent/engineer-leads/{engineerLead}/next-action', [EngineerLeadNextActionController::class, 'edit'])->name('agent.engineers.leads.next-action.edit');
        Route::put('/agent/engineer-leads/{engineerLead}/next-action', [EngineerLeadNextActionController::class, 'update'])->name('agent.engineers.leads.next-action.update');
        // 面談メモを書くことと、本文を消すこと（ExecPlan 029 U3）。読むのは詳細で、直すルートは作らない。ほかの見込みの面談メモは 404（scopeBindings）
        Route::get('/agent/engineer-leads/{engineerLead}/interview-notes/create', [InterviewNoteController::class, 'create'])->name('agent.engineers.leads.interview-notes.create');
        Route::post('/agent/engineer-leads/{engineerLead}/interview-notes', [InterviewNoteController::class, 'store'])->name('agent.engineers.leads.interview-notes.store');
        Route::get('/agent/engineer-leads/{engineerLead}/interview-notes/{interviewNote}/erasure', [InterviewNoteErasureController::class, 'show'])->scopeBindings()->name('agent.engineers.leads.interview-notes.erasure.show');
        Route::delete('/agent/engineer-leads/{engineerLead}/interview-notes/{interviewNote}/erasure', [InterviewNoteErasureController::class, 'destroy'])->scopeBindings()->name('agent.engineers.leads.interview-notes.erasure.destroy');
        // リンクから届いた面談の補足の本文を、確認の画面を挟んで消す（ExecPlan 036 U4）
        Route::get('/agent/engineer-leads/{engineerLead}/interview-supplements/{interviewSupplement}/erasure', [AgentInterviewSupplementErasureController::class, 'show'])->scopeBindings()->name('agent.engineers.leads.interview-supplements.erasure.show');
        Route::delete('/agent/engineer-leads/{engineerLead}/interview-supplements/{interviewSupplement}/erasure', [AgentInterviewSupplementErasureController::class, 'destroy'])->scopeBindings()->name('agent.engineers.leads.interview-supplements.erasure.destroy');
        // 正式登録の前の人に渡す、面談の補足を書くリンクを出す（ExecPlan 036 U2）。入力の画面と送信を同じ URI にする理由は、エンジニアの招待と同じ
        Route::get('/agent/engineer-leads/{engineerLead}/supplement-link/create', [AgentInterviewSupplementLinkController::class, 'create'])->name('agent.engineers.leads.supplement-link.create');
        Route::post('/agent/engineer-leads/{engineerLead}/supplement-link/create', [AgentInterviewSupplementLinkController::class, 'store'])->name('agent.engineers.leads.supplement-link.store');
        // 出し直すと、応答の画面にリンクを出す。その URL を開き直したときのために、GET も置く。取り消しは確認を挟まない（ExecPlan 036 U3）
        Route::get('/agent/engineer-leads/{engineerLead}/supplement-link/reissue', [InterviewSupplementLinkReissueController::class, 'show'])->name('agent.engineers.leads.supplement-link.reissue.show');
        Route::post('/agent/engineer-leads/{engineerLead}/supplement-link/reissue', [InterviewSupplementLinkReissueController::class, 'store'])->name('agent.engineers.leads.supplement-link.reissue.store');
        Route::delete('/agent/engineer-leads/{engineerLead}/supplement-link', [AgentInterviewSupplementLinkController::class, 'destroy'])->name('agent.engineers.leads.supplement-link.destroy');
        // 受付完了メールの送り直し（ExecPlan 033 U3）。見込みの update で判定する。宛先と文は受け取らない
        Route::post('/agent/engineer-leads/{engineerLead}/acknowledgement', [EngineerLeadAcknowledgementController::class, 'store'])->name('agent.engineers.leads.acknowledgement.store');
        // 見込みエンジニアの削除（ExecPlan 028 U4）。確認の画面を挟む。どちらも見込みの delete で判定する
        Route::get('/agent/engineer-leads/{engineerLead}/deletion', [EngineerLeadDeletionController::class, 'show'])->name('agent.engineers.leads.deletion.show');
        Route::delete('/agent/engineer-leads/{engineerLead}/deletion', [EngineerLeadDeletionController::class, 'destroy'])->name('agent.engineers.leads.deletion.destroy');

        // エンジニアの招待（ExecPlan 023 U1）。登録リンクを送信への応答の画面に出すので、その URL を開き直しても入力の画面になるよう、同じ URI にする
        Route::get('/agent/engineers/invitations/create', [EngineerInvitationController::class, 'create'])->name('agent.engineers.invitations.create');
        Route::post('/agent/engineers/invitations/create', [EngineerInvitationController::class, 'store'])->name('agent.engineers.invitations.store');
        // 再発行と取り消し（ExecPlan 023 U2）。{invitation} は uuid で、モデルに結び付けない（もう無い招待は 404 でなく、一覧へ戻して伝える）
        Route::get('/agent/engineers/invitations/{invitation}/reissue', [InvitationReissueController::class, 'show'])->whereUuid('invitation')->name('agent.engineers.invitations.reissue.show');
        Route::post('/agent/engineers/invitations/{invitation}/reissue', [InvitationReissueController::class, 'store'])->whereUuid('invitation')->name('agent.engineers.invitations.reissue.store');
        Route::delete('/agent/engineers/invitations/{invitation}', [EngineerInvitationController::class, 'destroy'])->whereUuid('invitation')->name('agent.engineers.invitations.destroy');
        // 見込みエンジニアからの招待（ExecPlan 023 U3）。どの見込みかは URL で決める
        Route::get('/agent/engineer-leads/{engineerLead}/invitations/create', [EngineerLeadInvitationController::class, 'create'])->name('agent.engineers.leads.invitations.create');
        Route::post('/agent/engineer-leads/{engineerLead}/invitations/create', [EngineerLeadInvitationController::class, 'store'])->name('agent.engineers.leads.invitations.store');
    });

    // オーナーだけの画面。エージェントには 403（access-control-and-roles.md「6.4」「6.12」）。URI は /owner、名前は owner. で始める
    Route::middleware(EnsureUserHasRole::any(UserRole::Owner))->group(function () {
        Route::get('/owner/agents', [AgentController::class, 'index'])->name('owner.agents.index');
        // エージェントの招待（ExecPlan 030 U1）。入力の画面と送信を同じ URI にする理由は、エンジニアの招待と同じ
        Route::get('/owner/agents/invitations/create', [AgentInvitationController::class, 'create'])->name('owner.agents.invitations.create');
        Route::post('/owner/agents/invitations/create', [AgentInvitationController::class, 'store'])->name('owner.agents.invitations.store');
        // 再発行と取り消し（ExecPlan 030 U2）。{invitation} の扱いは、エンジニアの招待と同じ
        Route::get('/owner/agents/invitations/{invitation}/reissue', [AgentInvitationReissueController::class, 'show'])->whereUuid('invitation')->name('owner.agents.invitations.reissue.show');
        Route::post('/owner/agents/invitations/{invitation}/reissue', [AgentInvitationReissueController::class, 'store'])->whereUuid('invitation')->name('owner.agents.invitations.reissue.store');
        Route::delete('/owner/agents/invitations/{invitation}', [AgentInvitationController::class, 'destroy'])->whereUuid('invitation')->name('owner.agents.invitations.destroy');
        // 登録済みのエージェントを無効にする・有効に戻す（ExecPlan 032 U1）。エージェントでない人の id は 404（UserPolicy）
        Route::post('/owner/agents/{agent}/deactivation', [AgentDeactivationController::class, 'store'])->whereNumber('agent')->name('owner.agents.deactivation.store');
        Route::delete('/owner/agents/{agent}/deactivation', [AgentDeactivationController::class, 'destroy'])->whereNumber('agent')->name('owner.agents.deactivation.destroy');
        // 全員のパスワードの再設定の記録と、代わりに出す再設定リンク（ExecPlan 026 U4）。オーナー宛ては 403（UserPolicy）
        Route::get('/owner/password-resets', [PasswordResetLinkController::class, 'index'])->name('owner.password-resets.index');
        Route::get('/owner/password-resets/{user}', [PasswordResetLinkController::class, 'show'])->whereNumber('user')->name('owner.password-resets.show');
        Route::post('/owner/password-resets/{user}', [PasswordResetLinkController::class, 'store'])->whereNumber('user')->name('owner.password-resets.store');
        // デモモード（ExecPlan 040 U1。access-control-and-roles.md「6.21」）。デモ中でないときに画面を開くと、ダッシュボードへ送る
        Route::get('/owner/demo', [DemoController::class, 'show'])->name('owner.demo.show');
        Route::post('/owner/demo', [DemoController::class, 'store'])->name('owner.demo.store');
        Route::delete('/owner/demo', [DemoController::class, 'destroy'])->name('owner.demo.destroy');
        // データの書き出し（ExecPlan 042。access-control-and-roles.md「6.23」）。CSV は、リンクを開いただけで動かないよう POST で受け取る
        Route::get('/owner/exports', [ExportController::class, 'index'])->name('owner.exports.index');
        Route::post('/owner/exports/{type}', [ExportController::class, 'store'])->name('owner.exports.store');
    });

    Route::middleware(EnsureUserHasRole::any(UserRole::Engineer))->group(function () {
        // ホームと、作業開始・作業終了の記録（ExecPlan 013 U3・U4）。create は契約を選ぶ画面。記録できない契約（agent_client・ほかのエンジニア）は 404（ContractPolicy::view）
        Route::get('/engineer', EngineerHomeController::class)->name('engineer.dashboard');
        Route::get('/engineer/work-start', [WorkStartController::class, 'create'])->name('engineer.work-records.start.create');
        Route::get('/engineer/work-end', [WorkEndController::class, 'create'])->name('engineer.work-records.end.create');
        Route::post('/engineer/contracts/{contract}/work-start', [WorkStartController::class, 'store'])->name('engineer.work-records.start.store');
        Route::post('/engineer/contracts/{contract}/work-end', [WorkEndController::class, 'store'])->name('engineer.work-records.end.store');
        // 月ごとの稼働記録と手動入力（ExecPlan 015 U1）。本人の契約かは、一覧は問い合わせ、手動入力は操作（AddWorkRecord）が確かめる
        Route::get('/engineer/work-records', WorkRecordMonthController::class)->name('engineer.work-records.index');
        Route::get('/engineer/work-records/create', [ManualWorkRecordController::class, 'create'])->name('engineer.work-records.create');
        Route::post('/engineer/work-records', [ManualWorkRecordController::class, 'store'])->name('engineer.work-records.store');
        // 年間カレンダー（ExecPlan 019 U1）。year は4桁の年（ほかは 404。無ければ今年）
        Route::get('/engineer/work-records/calendar', AnnualCalendarController::class)->name('engineer.work-records.calendar');
        // 作業終了の無い区間を、作業終了だけを入れて閉じる（ExecPlan 015 U2）。本人の記録でなければ 404（WorkRecordPolicy::update）
        Route::get('/engineer/work-records/{workRecord}/close', [WorkRecordCloseController::class, 'edit'])->whereNumber('workRecord')->name('engineer.work-records.close.edit');
        Route::put('/engineer/work-records/{workRecord}/close', [WorkRecordCloseController::class, 'update'])->whereNumber('workRecord')->name('engineer.work-records.close.update');
        // 1件の記録と修正履歴を見て、記録済みの値を理由付きで直す（ExecPlan 015 U3）。本人の記録でなければ 404（WorkRecordPolicy）。
        // 記録は消さない（work-record-and-report-design.md「8.2」）ので、削除のルートは作らない。修正履歴を変えるルートも作らない
        Route::get('/engineer/work-records/{workRecord}', [WorkRecordDetailController::class, 'show'])->whereNumber('workRecord')->name('engineer.work-records.show');
        Route::get('/engineer/work-records/{workRecord}/edit', [WorkRecordDetailController::class, 'edit'])->whereNumber('workRecord')->name('engineer.work-records.edit');
        Route::put('/engineer/work-records/{workRecord}', [WorkRecordDetailController::class, 'update'])->whereNumber('workRecord')->name('engineer.work-records.update');
        // 本人の契約（ExecPlan 011 U8）。agent_client とほかのエンジニアの契約は、詳細で 404（ContractPolicy::view）
        Route::get('/engineer/contracts', [EngineerContractController::class, 'index'])->name('engineer.contracts.index');
        Route::get('/engineer/contracts/{contract}', [EngineerContractController::class, 'show'])->name('engineer.contracts.show');
        // 契約の1か月分の稼働報告を確かめて提出する（ExecPlan 016 U1）。{month} は 2027-01 の形（ほかは 404）。本人の契約でなければ 404（WorkReportPolicy）
        Route::get('/engineer/contracts/{contract}/work-reports/{month}', [WorkReportController::class, 'show'])->whereNumber('contract')->name('engineer.contracts.work-reports.show');
        Route::post('/engineer/contracts/{contract}/work-reports/{month}', [WorkReportController::class, 'store'])->whereNumber('contract')->name('engineer.contracts.work-reports.store');
        // 今の提出の現場指定のファイルの取り出し（ExecPlan 022 U3）
        Route::get('/engineer/contracts/{contract}/work-reports/{month}/file', WorkReportDownloadController::class)->whereNumber('contract')->name('engineer.contracts.work-reports.file');
        // 現場指定のファイルと、手で入れた合計での提出（ExecPlan 022 U1）。月を選んでから入力する。判定は上の2つと同じ
        Route::get('/engineer/contracts/{contract}/work-report-files', [WorkReportFileController::class, 'index'])->whereNumber('contract')->name('engineer.contracts.work-report-files.index');
        Route::get('/engineer/contracts/{contract}/work-report-files/{month}', [WorkReportFileController::class, 'create'])->whereNumber('contract')->name('engineer.contracts.work-report-files.create');
        Route::post('/engineer/contracts/{contract}/work-report-files/{month}', [WorkReportFileController::class, 'store'])->whereNumber('contract')->name('engineer.contracts.work-report-files.store');
        // 本人のプロフィールと、スキルシートの登録・編集（ExecPlan 018 U1・U2）。スキルシートは1人1件なので URI に id を持たず、ログインしている人から決める
        Route::get('/engineer/profile', [ProfileController::class, 'show'])->name('engineer.profile.index');
        Route::get('/engineer/profile/skill-sheet/create', [ProfileController::class, 'create'])->name('engineer.profile.create');
        Route::post('/engineer/profile/skill-sheet', [ProfileController::class, 'store'])->name('engineer.profile.store');
        Route::get('/engineer/profile/skill-sheet/edit', [ProfileController::class, 'edit'])->name('engineer.profile.edit');
        Route::put('/engineer/profile/skill-sheet', [ProfileController::class, 'update'])->name('engineer.profile.update');
        // 差戻しの通知を、この端末で受け取る・やめる（ExecPlan 037 U2）。変わるのは本人の登録だけで、番号は受けない
        Route::post('/engineer/profile/push-subscription', [PushSubscriptionController::class, 'store'])->name('engineer.profile.push.store');
        Route::delete('/engineer/profile/push-subscription', [PushSubscriptionController::class, 'destroy'])->name('engineer.profile.push.destroy');
        Route::delete('/engineer/profile/push-subscriptions', [AllPushSubscriptionsController::class, 'destroy'])->name('engineer.profile.push.destroy-all');
        // 本人の面談の補足（ExecPlan 034 U3・U4）。どの見込みへの補足かは、ログインしている人から決める。自分の登録の無い人は 404。直すルートは作らない。本文は消せる
        Route::get('/engineer/profile/interview-supplements/create', [InterviewSupplementController::class, 'create'])->name('engineer.profile.interview-supplements.create');
        Route::post('/engineer/profile/interview-supplements', [InterviewSupplementController::class, 'store'])->name('engineer.profile.interview-supplements.store');
        Route::get('/engineer/profile/interview-supplements/{interviewSupplement}/erasure', [InterviewSupplementErasureController::class, 'show'])->name('engineer.profile.interview-supplements.erasure.show');
        Route::delete('/engineer/profile/interview-supplements/{interviewSupplement}/erasure', [InterviewSupplementErasureController::class, 'destroy'])->name('engineer.profile.interview-supplements.erasure.destroy');
    });

    Route::middleware(EnsureUserHasRole::any(UserRole::ClientContact))->group(function () {
        // 自社の案件の稼働報告の一覧・詳細と、確認・差戻し（ExecPlan 017 U1）。他社の報告は 404（WorkReportPolicy）
        Route::get('/client', [ClientWorkReportController::class, 'index'])->name('client.dashboard');
        Route::get('/client/work-reports/{workReport}', [ClientWorkReportController::class, 'show'])->whereNumber('workReport')->name('client.work-reports.show');
        // 今の提出の現場指定のファイルの取り出し（ExecPlan 025 U1）。提出済みか確認済みの間だけ。どのファイルかは受け取らない
        Route::get('/client/work-reports/{workReport}/file', ClientWorkReportDownloadController::class)->whereNumber('workReport')->name('client.work-reports.file');
        Route::post('/client/work-reports/{workReport}/confirm', WorkReportConfirmController::class)->whereNumber('workReport')->name('client.work-reports.confirm');
        Route::post('/client/work-reports/{workReport}/return', WorkReportReturnController::class)->whereNumber('workReport')->name('client.work-reports.return');
    });
});
